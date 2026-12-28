<?php
/**
 * Background job state in the `wp_perflocale_jobs` table.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// File-level: the table is %i-quoted; $wpdb->options, IN() placeholder lists and reset_for_retry()'s hardcoded
// status list; per-call phpcs:ignore comments don't cover the multi-line SQL
// strings. No caching: the jobs table is concurrently mutated, and a stale read would mis-route a worker.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * State store for background jobs, in the per-blog `perflocale_jobs` table. Every mutating write is one UPDATE
 * guarded by the row's status or `version` (compare-and-set), so concurrent progress, cancel and mark calls never
 * overwrite each other; a loser sees 0 affected rows. Rows are returned as `['id' => uuid, 'type', 'status', ...]`.
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class JobState {

	/** Rows per page of the admission-args twin lookup. */
	private const TWIN_PAGE = 100;

	/**
	 * Default cap on the active-jobs list of the Jobs page (`perflocale/jobs/active_index_max`, floor 10).
	 */
	public const MAX_ACTIVE = 50;

	/**
	 * Default age after which the daily GC prunes complete and canceled rows (`perflocale/jobs/history_ttl`).
	 */
	public const HISTORY_TTL = DAY_IN_SECONDS;

	/**
	 * Default age after which the daily GC prunes failed rows (`perflocale/jobs/failed_ttl`): a failure stays on the Jobs
	 * page over a weekend.
	 *
	 * @since 1.0.8.1
	 */
	public const FAILED_TTL = 7 * DAY_IN_SECONDS;

	/**
	 * How long a queued or running job may go without an `updated_at` bump before the GC declares it stuck.
	 */
	public const STUCK_TIMEOUT = 6 * HOUR_IN_SECONDS;

	/**
	 * Job types whose every action ends within its slice budget: a live one does not raise Action Scheduler's failure
	 * period (has_live_job_in_flight()). Any other type, an add-on's too, may run a whole job in one action.
	 *
	 * @since 1.0.8.1
	 */
	public const SLICED_TYPES = [
		'aioseo_text_backfill',
		'auto_translate',
		'bulk_string_translate',
		'bulk_translate',
		'content_resync',
		'site_translate',
		'sqlite_group_repair',
		'template_refs_backfill',
		'template_refs_fanout',
		'wc_stock_align',
		'wc_stock_check',
		'xliff_import',
	];

	/**
	 * Seconds a running job must go without a status update before worker_gone() considers it: covers the moment
	 * between a scheduled event starting and its worker taking the job lock.
	 */
	public const WORKER_GONE_GRACE = 300;

	/**
	 * Times the watchdog schedules a queued job without a worker event again (watchdog()).
	 */
	private const REQUEUE_MAX = 3;

	/**
	 * Cap on the JSON-encoded `result` payload before truncation.
	 */
	public const MAX_RESULT_BYTES = 65536;

	/**
	 * Key in `result` of the resume state of a job that resumes after a kill (AbstractJob::resumes_after_kill()); it
	 * marks the result as a checkpoint to keep on a retry or a requeue.
	 */
	public const RESUME_KEY = '__perflocale_resume';

	/**
	 * Key in a queued row's `result` counting the watchdog's reschedules (REQUEUE_MAX); not part of any job's result.
	 */
	public const REQUEUES_KEY = '__perflocale_requeues';

	/**
	 * Cap on the `error` field length.
	 */
	public const MAX_ERROR_BYTES = 2000;

	/**
	 * Ring-buffer size for `log` entries.
	 */
	public const MAX_LOG_ENTRIES = 20;

	/**
	 * Compare-and-set retries of a read-modify-write (append_log()).
	 */
	private const CAS_MAX_RETRIES = 5;

	/**
	 * Rows one GC delete removes at most.
	 */
	private const GC_BATCH = 1000;

	/**
	 * Most delete batches per retention in one GC run.
	 */
	private const GC_BATCHES = 50;

	/**
	 * How far back the GC looks for files of kept export and XLIFF rows; older files are the age sweep's
	 * (Util\Uploads::gc_stale_upload_files(), 7 days).
	 */
	private const KEPT_FILES_WINDOW = 7 * DAY_IN_SECONDS;

	/**
	 * Statuses no later write downgrades.
	 */
	private const TERMINAL_STATUSES = [ 'complete', 'failed', 'canceled' ];

	/**
	 * Why the last reset_for_retry() of a data import was refused ('' otherwise).
	 */
	private static string $retry_refused = '';

	/**
	 * Job type => step for a run that ends outside its execute() (cancel, failure, dead worker).
	 *
	 * @var array<string, callable>
	 */
	private static array $run_end = [
		'bulk_string_translate' => [ Jobs\BulkStringTranslateJob::class, 'publish_after_run' ],
		'auto_translate'        => [ Jobs\AutoTranslateJob::class, 'run_ended' ],
		'bulk_translate'        => [ Jobs\BulkTranslateJob::class, 'run_ended' ],
	];

	/**
	 * Whether a status is terminal (the job is done and must not run again); shared with the dispatch and worker
	 * guards.
	 *
	 * @param string $status Job status.
	 * @return bool
	 */
	public static function is_terminal( string $status ): bool {
		return in_array( $status, self::TERMINAL_STATUSES, true );
	}

	/**
	 * The active-jobs cap from its filter, clamped to a floor.
	 *
	 * @return int
	 */
	public static function active_index_max(): int {
		/**
		 * Cap on the active-jobs list. Default 50.
		 * A value that is not a whole number of 1 or more keeps the default.
		 *
		 * @hook perflocale/jobs/active_index_max
		 * @param int $max Default 50.
		 */
		$max = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/jobs/active_index_max', self::MAX_ACTIVE ), self::MAX_ACTIVE, false );
		return max( 10, $max );
	}

	/**
	 * Create a new job row.
	 *
	 * @param string               $job_id     UUID v4.
	 * @param string               $type       Type slug.
	 * @param array<string, mixed> $args       Worker args (JSON-encoded).
	 * @param int                  $created_by Dispatcher user ID.
	 * @param string               $hook       Worker hook name.
	 * @param string               $engine     'action_scheduler' | 'wp_cron'.
	 * @return bool True on insert; false on UUID collision or when the write could not be proven.
	 */
	public static function create( string $job_id, string $type, array $args, int $created_by, string $hook, string $engine ): bool {
		return 'created' === self::insert( $job_id, $type, $args, $created_by, $hook, $engine );
	}

	/**
	 * Insert a queued job row. A 0-row INSERT IGNORE is read back once (wpdb resends a write after a lost reply): the
	 * row is ours only when it holds this uuid and exactly this call's columns.
	 *
	 * @since 1.0.8.1
	 *
	 * @param string                           $job_id     UUID v4.
	 * @param string                           $type       Type slug.
	 * @param array<string, mixed>             $args       Worker args (JSON-encoded).
	 * @param int                              $created_by Dispatcher user ID.
	 * @param string                           $hook       Worker hook name.
	 * @param string                           $engine     'action_scheduler' | 'wp_cron'.
	 * @param array<string, mixed>             $result     First checkpoint (result column), [] for none.
	 * @param array{0: string, 1: string}|null $fence      Option name and value (JobLock::type_fence()): the row is
	 *                                                     created only while that option holds exactly that value.
	 * @return string 'created'; 'taken' (another job's uuid: try a fresh one); 'lost' (fenced, no row: the lock moved on);
	 *                'failed' (fenced, no row after a database error); 'unknown' (unread: stop, rule A). Unfenced, no
	 *                row is 'taken'.
	 */
	public static function insert( string $job_id, string $type, array $args, int $created_by, string $hook, string $engine, array $result = [], ?array $fence = null ): string {
		if ( ! self::is_safe_id( $job_id ) ) {
			return 'taken';
		}

		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return 'unknown';
		}

		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );
		$blog  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$json  = wp_json_encode( $args ) ?: '[]';
		$first = [] === $result ? '[]' : ( wp_json_encode( $result ) ?: '[]' );

		// Fenced: one statement that inserts only while the admission lock holds this call's value; a stale holder inserts
		// nothing. option_name is unique, so 0 or 1 source row and correct data; MySQL still logs INSERT IGNORE ... SELECT
		// as unsafe under binlog_format=STATEMENT. Under READ COMMITTED the SELECT is a snapshot: a takeover inside this
		// one statement can admit a second job, inside the monthly cap (accepted: FIX-DESIGN-r3 D4, ADVISOR-r3 item 3).
		// Each value named after its column, without AS, as in RowCas::insert(): SQLite names the sixth equal value at
		// random and the AST driver fails on it (created_by 0).
		if ( null === $fence ) {
			$insert = $wpdb->prepare(
				"INSERT IGNORE INTO %i
				(uuid, type, hook, engine, status, progress, total, processed,
				 attempts, created_by, blog_id, version, created_at, updated_at,
				 args, result, error, log)
				 VALUES (%s, %s, %s, %s, 'queued', 0, 0, 0, 0, %d, %d, 0, %s, %s, %s, %s, '', '[]')",
				$table,
				$job_id,
				$type,
				$hook,
				$engine,
				$created_by,
				$blog,
				$now,
				$now,
				$json,
				$first
			);
		} else {
			$insert = $wpdb->prepare(
				"INSERT IGNORE INTO %i
				(uuid, type, hook, engine, status, progress, total, processed,
				 attempts, created_by, blog_id, version, created_at, updated_at,
				 args, result, error, log)
				 SELECT %s uuid, %s type, %s hook, %s engine, 'queued' status, 0 progress, 0 total, 0 processed,
				 0 attempts, %d created_by, %d blog_id, 0 version, %s created_at, %s updated_at,
				 %s args, %s result, '' error, '[]' log
				 FROM %i WHERE option_name = %s AND option_value = %s",
				$table,
				$job_id,
				$type,
				$hook,
				$engine,
				$created_by,
				$blog,
				$now,
				$now,
				$json,
				$first,
				$wpdb->options,
				$fence[0],
				$fence[1]
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $table is Schema::table('jobs'), class-controlled, bound via %i above.
		$inserted = null !== $insert && '' !== $insert ? $wpdb->query( $insert ) : false;
		$errored  = false === $inserted && '' !== $wpdb->last_error;

		// One row from this very INSERT (a filter's rewrite to another statement is read back below).
		if ( Readback::written( $wpdb, is_string( $insert ) ? $insert : null, $inserted, PHP_INT_MAX )['held'] ) {
			return 'created';
		}

		$mine  = [ $job_id, $type, $hook, $engine, (string) $created_by, (string) $blog, $now, $json ];
		$sql   = $wpdb->prepare( 'SELECT uuid, type, hook, engine, created_by, blog_id, created_at, args FROM %i WHERE uuid = %s LIMIT 2', $table, $job_id );
		$proof = Readback::row(
			$wpdb,
			is_string( $sql ) ? $sql : null,
			static fn( array $row ): bool => array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', array_values( $row ) ) === $mine
		);

		if ( $proof['held'] ) {
			return 'created';
		}

		if ( 'no_row' !== $proof['reason'] && 'other_owner' !== $proof['reason'] ) {
			return 'unknown';
		}

		// Fenced and proven absent: nothing was created; a database error is `failed`, anything else (a takeover, a
		// cancelled write) `lost`. Both: retry later.
		if ( null !== $fence && 'no_row' === $proof['reason'] ) {
			return $errored ? 'failed' : 'lost';
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic for UUID collision; rare error path.
		error_log(
			sprintf(
				'[PerfLocale] JobState::create UUID collision for %s - dispatcher should retry with a fresh ID',
				$job_id
			)
		);

		return 'taken';
	}

	/**
	 * Fetch a full job row by UUID, or null if unknown.
	 *
	 * @param string $job_id UUID.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $job_id ): ?array {
		if ( ! self::is_safe_id( $job_id ) ) {
			return null;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s LIMIT 1', $table, $job_id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * A job row read through Readback::select(): null when there is none, false when the read did not run as sent.
	 *
	 * @internal For the job deletes, their confirm page and delete_finished(), where a failed read must not read as gone.
	 *
	 * @param string $job_id UUID.
	 * @return array<string, mixed>|false|null
	 */
	public static function read( string $job_id ): array|false|null {
		if ( ! self::is_safe_id( $job_id ) ) {
			return null;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$rows = Readback::select( $wpdb, $wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s LIMIT 1', Schema::table( 'jobs' ), $job_id ) );

		if ( null === $rows ) {
			return false;
		}

		return [] === $rows ? null : self::hydrate( (array) $rows[0] );
	}

	/**
	 * Alias of get(), kept for the API: reads are from the database, with no cache to bust.
	 *
	 * @param string $job_id
	 * @return array<string, mixed>|null
	 */
	public static function get_fresh( string $job_id ): ?array {
		return self::get( $job_id );
	}

	/**
	 * A job's status and attempts, read past every cache: the worker's ownership check.
	 *
	 * @param string $job_id UUID.
	 * @return array{status: string, attempts: int}|null Null when the row is gone or the read failed.
	 * @phpstan-impure
	 */
	public static function owner( string $job_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || ! self::is_safe_id( $job_id ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$row = $wpdb->get_row(
			(string) $wpdb->prepare( 'SELECT status, attempts FROM %i WHERE uuid = %s LIMIT 1', Schema::table( 'jobs' ), $job_id ),
			ARRAY_A
		);

		$status   = is_array( $row ) ? ( $row['status'] ?? null ) : null;
		$attempts = is_array( $row ) ? ( $row['attempts'] ?? null ) : null;

		// wpdb returns strings: attempts is compared by type with the run's generation.
		return is_string( $status ) && is_numeric( $attempts ) ? [
			'status'   => $status,
			'attempts' => (int) $attempts,
		] : null;
	}

	/**
	 * The decoded `result` of each given job, keyed by UUID: reads `uuid` and `result` only, at most 50 ids per
	 * statement; an unsafe or unknown id has no entry.
	 *
	 * @internal For the admin Jobs page; not part of the add-on API.
	 *
	 * @param array<int|string> $job_ids UUIDs.
	 * @return array<string, array<int|string, mixed>> UUID => result; [] when a read fails.
	 */
	public static function results( array $job_ids ): array {
		return self::json_column( $job_ids, 'result' );
	}

	/**
	 * The decoded `args` of each given job, keyed by UUID, as results().
	 *
	 * @internal For the admin Jobs page; not part of the add-on API.
	 *
	 * @param array<int|string> $job_ids UUIDs.
	 * @return array<string, array<int|string, mixed>> UUID => args; [] when a read fails.
	 */
	public static function args( array $job_ids ): array {
		return self::json_column( $job_ids, 'args' );
	}

	/**
	 * One decoded JSON column of each given job, keyed by UUID, at most 50 ids per statement.
	 *
	 * @param array<int|string> $job_ids UUIDs.
	 * @param string            $column  'result' or 'args'.
	 * @return array<string, array<int|string, mixed>>
	 */
	private static function json_column( array $job_ids, string $column ): array {
		$column = 'args' === $column ? 'args' : 'result';

		$ids = array_values( array_unique( array_filter( array_map( 'strval', $job_ids ), [ self::class, 'is_safe_id' ] ) ) );

		if ( [] === $ids ) {
			return [];
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return [];
		}

		$table = Schema::table( 'jobs' );
		$out   = [];

		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders -- $table is Schema::table('jobs'), bound via %i; $placeholders is one %s per id; $column is 'result' or 'args'.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT uuid, {$column} FROM %i WHERE uuid IN ({$placeholders})",
					array_merge( [ $table ], $chunk )
				),
				ARRAY_A
			);

			if ( ! is_array( $rows ) || self::last_read_failed() ) {
				return [];
			}

			foreach ( $rows as $row ) {
				if ( isset( $row['uuid'] ) && is_string( $row['uuid'] ) ) {
					$out[ $row['uuid'] ] = self::decode_json_array( $row[ $column ] ?? '[]' );
				}
			}
		}

		return $out;
	}

	/**
	 * An identical job still queued or running on this blog: same type and byte-identical stored args, so other work of
	 * the type runs in parallel and a chain whose cursor advances is never its own repeat. Uses `type_status`.
	 *
	 * @param string              $type       Job type slug.
	 * @param array<mixed, mixed> $args       Worker args as passed to create().
	 * @param int                 $created_by Only this user's job; -1 for anyone's.
	 * @param \Closure|null       $identity   AbstractJob::admission_args() when it leaves args out: the twin's equal
	 *                                        those of $args; null for byte-identical args.
	 * @phpstan-param (\Closure(array<mixed>): array<mixed>)|null $identity
	 * @param string              $site       JobSite::stamp() of a paid type, whose stored args end with it ('': no stamp).
	 * @return string|null|false UUID of the in-flight twin, null for none, false when the read failed or did not run as sent.
	 */
	public static function find_active_duplicate( string $type, array $args, int $created_by = -1, ?\Closure $identity = null, string $site = '' ): string|null|false {
		global $wpdb;

		$encoded = wp_json_encode( null === $identity ? $args : $identity( $args ) );

		if ( ! is_string( $encoded ) ) {
			return null;
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		if ( null !== $identity ) {
			return self::find_identity_twin( $type, $encoded, $created_by, $identity );
		}

		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		if ( '' === $site ) {
			$sql = $wpdb->prepare(
				"SELECT uuid FROM %i
				 WHERE type = %s
				   AND status IN ('queued', 'running')
				   AND blog_id = %d
				   AND args = %s
				   AND ( %d < 0 OR created_by = %d )
				 ORDER BY id ASC
				 LIMIT 1",
				Schema::table( 'jobs' ),
				$type,
				$blog,
				$encoded,
				$created_by,
				$created_by
			);
		} else {
			// A job from before the stamp too. SUBSTR(), not LIKE: SQLite caps a pattern at 50,000 bytes.
			$stamped = JobSite::twin_prefix( $encoded, $site );
			$sql     = $wpdb->prepare(
				"SELECT uuid, args FROM %i
				 WHERE type = %s
				   AND status IN ('queued', 'running')
				   AND blog_id = %d
				   AND ( args = %s OR SUBSTR( args, 1, %d ) = %s )
				   AND ( %d < 0 OR created_by = %d )
				 ORDER BY id ASC
				 LIMIT 20",
				Schema::table( 'jobs' ),
				$type,
				$blog,
				$encoded,
				strlen( $stamped ),
				$stamped,
				$created_by,
				$created_by
			);
		}

		// Only this statement's rows: get_var() gives a cancelled read's previous rows (another statement's value).
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return false;
		}

		// A copy that keeps the stored address: the original's job is no twin of one started here.
		if ( '' !== $site ) {
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => ! isset( JobSite::without( self::decode_json_array( $row['args'] ?? null ), $site )[ JobSite::KEY ] ) ) );
		}

		if ( [] === $rows ) {
			return null;
		}

		$uuid = $rows[0]['uuid'] ?? null;

		return is_string( $uuid ) && self::is_safe_id( $uuid ) ? $uuid : false;
	}

	/**
	 * find_active_duplicate() by admission args: every active row of the type, in id pages, each page a checked read.
	 *
	 * @param string                               $type       Job type slug.
	 * @param string                               $encoded    JSON of the caller's admission args.
	 * @param int                                  $created_by Only this user's job; -1 for anyone's.
	 * @param \Closure(array<mixed>): array<mixed> $identity   AbstractJob::admission_args().
	 * @return string|null|false As find_active_duplicate().
	 */
	private static function find_identity_twin( string $type, string $encoded, int $created_by, \Closure $identity ): string|null|false {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$after = 0;

		do {
			$sql  = $wpdb->prepare(
				"SELECT id, uuid, args FROM %i
				 WHERE type = %s
				   AND status IN ('queued', 'running')
				   AND blog_id = %d
				   AND ( %d < 0 OR created_by = %d )
				   AND id > %d
				 ORDER BY id ASC
				 LIMIT %d",
				Schema::table( 'jobs' ),
				$type,
				function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
				$created_by,
				$created_by,
				$after,
				self::TWIN_PAGE
			);
			$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

			if ( null === $rows ) {
				return false;
			}

			foreach ( $rows as $row ) {
				$id = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;

				// Ids only grow: one that does not would read the same page again.
				if ( $id <= $after ) {
					return false;
				}

				$after  = $id;
				$stored = is_string( $row['args'] ?? null ) ? json_decode( $row['args'], true ) : null;

				// An active row it cannot read may be this twin: unread, never "no twin" (a second paid dispatch).
				if ( ! is_array( $stored ) ) {
					return false;
				}

				if ( wp_json_encode( $identity( $stored ) ) === $encoded ) {
					$uuid = $row['uuid'] ?? null;

					return is_string( $uuid ) && self::is_safe_id( $uuid ) ? $uuid : false;
				}
			}
		} while ( self::TWIN_PAGE === count( $rows ) );

		return null;
	}

	/**
	 * The oldest queued job of a type on this blog that never ran (the `type_status` index), or null.
	 *
	 * @param string $type   Job type slug.
	 * @param string $except A job left out.
	 * @return array<string, mixed>|null Fresh row.
	 */
	public static function oldest_queued( string $type, string $except = '' ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$uuid = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT uuid FROM %i WHERE type = %s AND status = %s AND attempts = %d AND blog_id = %d AND uuid != %s ORDER BY id ASC LIMIT 1',
				Schema::table( 'jobs' ),
				$type,
				'queued',
				0,
				function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
				$except
			)
		);

		return is_string( $uuid ) && '' !== $uuid ? self::get_fresh( $uuid ) : null;
	}

	/**
	 * Move a queued job to `running` (started_at, attempts + 1). False when this call did not: the write failed or the
	 * row was not queued (canceled, claimed by another worker, gone), and the caller must not run the job, or it would
	 * spend the provider and write while the row still says queued.
	 *
	 * @param string $job_id UUID.
	 * @param int    $owner    The dispatcher (`created_by`) the caller authorized: only their row is claimed (-1: any).
	 * @param int    $version  The row version the caller read: claimed only while unchanged (-1: any).
	 * @param bool   $refused  Set true when the statement failed (not merely matched no row).
	 * @return bool True when the row moved queued -> running.
	 */
	public static function mark_running( string $job_id, int $owner = -1, int $version = -1, bool &$refused = false ): bool {
		$refused = false;

		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		// Only from queued: a running row keeps the attempts its lock-owning worker set.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'running',
			     started_at = %s,
			     updated_at = %s,
			     attempts = attempts + 1,
			     version = version + 1
			 WHERE uuid = %s AND status = 'queued' AND ( %d < 0 OR created_by = %d ) AND ( %d < 0 OR version = %d )",
				$table,
				$now,
				$now,
				$job_id,
				$owner,
				$owner,
				$version,
				$version
			)
		);

		// `false` is a query error; 0 is "no row was queued". Either way the caller does not own the job.
		$refused = false === $affected;

		return 1 === (int) $affected;
	}

	/**
	 * Whether the worker of a running job is gone: no status update for WORKER_GONE_GRACE seconds and its JobLock row
	 * expired, or no lock row (swept) and nothing scheduled. A killed worker (SIGKILL, out of memory, an FPM restart)
	 * never releases its lock. Reads the lock row from the database, not the options cache.
	 *
	 * @param array<string, mixed> $state A row from get().
	 * @return bool
	 */
	public static function worker_gone( array $state ): bool {
		$job_id = (string) ( $state['id'] ?? '' );

		if ( 'running' !== (string) ( $state['status'] ?? '' ) || ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		if ( (int) ( $state['updated_at'] ?? 0 ) > time() - self::WORKER_GONE_GRACE ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is read past the options cache, like JobLock's own compare-and-swap.
		$stored  = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, JobLock::PREFIX . $job_id )
		);
		$expires = (int) strtok( $stored, '|' );

		// A failed lock read is no free lock.
		if ( self::last_read_failed() ) {
			return false;
		}

		if ( $stored !== '' ) {
			return $expires > 0 && $expires <= time();
		}

		// Gone only when the store is proven to hold no event.
		return false === JobRunnerFactory::probe( $state );
	}

	/**
	 * Mark a running job failed when its worker is gone (worker_gone()): the Jobs page offers Retry and an identical
	 * dispatch is not folded into it. The write lands only while the row is running with no newer status update.
	 *
	 * @param string $job_id UUID.
	 * @return bool True when this call marked the job failed.
	 */
	public static function fail_if_worker_gone( string $job_id ): bool {
		$state = self::get( $job_id );

		if ( ! $state || ! self::worker_gone( $state ) ) {
			return false;
		}

		if ( self::resumes( $state ) ) {
			self::requeue_gone( $state );
			return false;
		}

		global $wpdb;
		$now = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'failed',
			     completed_at = %s,
			     updated_at = %s,
			     error = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'running' AND updated_at <= %s",
				Schema::table( 'jobs' ),
				$now,
				$now,
				self::truncate_error( __( 'The worker stopped without finishing: its lock expired and nothing continued the job. The job was marked failed; run it again or retry it from the Jobs page.', 'perflocale' ) ),
				$job_id,
				gmdate( 'Y-m-d H:i:s', time() - self::WORKER_GONE_GRACE )
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		self::run_ended( $job_id );
		self::fire_failed( $job_id, __( 'The worker stopped without finishing: its lock expired and nothing continued the job. The job was marked failed; run it again or retry it from the Jobs page.', 'perflocale' ) );

		return true;
	}

	/**
	 * The failure actions for a job this request moved to failed outside a run (JobFailedHooks); nothing loads unhooked.
	 *
	 * @param string $job_id Job identifier.
	 * @param string $error  The stored error.
	 * @return void
	 */
	public static function fire_failed( string $job_id, string $error ): void {
		if ( has_action( 'perflocale/jobs/failed' ) || has_action( 'perflocale/jobs/ended_failed' ) ) {
			JobFailedHooks::both( $job_id, $error );
		}
	}

	/**
	 * Whether a row's result is a checkpoint of a job that resumes after a kill.
	 *
	 * @param array<string, mixed> $state A row from get().
	 * @return bool
	 */
	private static function resumes( array $state ): bool {
		$result = $state['result'] ?? null;

		return is_array( $result ) && is_array( $result[ self::RESUME_KEY ] ?? null );
	}

	/**
	 * Put a running job whose worker is gone back in the queue with its checkpoint, and schedule it now. The claim
	 * counts the attempt and the worker counts the kill (JobResume::open()).
	 *
	 * @param array<string, mixed> $state A row from get().
	 * @return bool True when this call requeued the job.
	 */
	private static function requeue_gone( array $state ): bool {
		global $wpdb;
		$job_id = is_string( $state['id'] ?? null ) ? $state['id'] : '';
		$hook   = is_string( $state['hook'] ?? null ) ? $state['hook'] : '';
		$args   = is_array( $state['args'] ?? null ) ? JobResume::keyed( $state['args'] ) : [];
		$blog   = is_int( $state['blog_id'] ?? null ) ? $state['blog_id'] : 0;

		if ( ! $wpdb instanceof \wpdb || ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i
			 SET status = 'queued',
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'running' AND updated_at <= %s",
				Schema::table( 'jobs' ),
				current_time( 'mysql', true ),
				$job_id,
				gmdate( 'Y-m-d H:i:s', time() - self::WORKER_GONE_GRACE )
			)
		);

		if ( 1 !== $affected ) {
			return false;
		}

		self::append_log( $job_id, __( 'The background worker stopped; the job was queued again and continues from its last checkpoint.', 'perflocale' ), 'requeued' );

		if ( ! JobResume::reschedule( $job_id, $hook, WorkerRegistry::with_blog_sentinel( $args, $blog ), time(), is_string( $state['engine'] ?? null ) ? $state['engine'] : '' ) && self::fail_queued_unless_stored( $job_id, __( 'The worker stopped before finishing.', 'perflocale' ), $state ) ) {
			self::fire_failed( $job_id, __( 'The worker stopped before finishing.', 'perflocale' ) );
		}

		return true;
	}

	/**
	 * Store the result of a running job at the start of a slice, counting an attempt when asked. A result over the cap
	 * is left out, the attempt still counted (the generation must move).
	 *
	 * @param string               $job_id        UUID.
	 * @param array<string, mixed> $result        Result (a checkpoint with its resume state).
	 * @param bool                 $count_attempt Add one to `attempts`.
	 * @param int                  $generation    The writing run's `attempts`, or -1 for any.
	 * @return bool True when the row was updated.
	 */
	public static function store_resume( string $job_id, array $result, bool $count_attempt, int $generation = -1 ): bool {
		global $wpdb;
		$json = wp_json_encode( self::plain_result( $result ) );

		if ( ! $wpdb instanceof \wpdb || ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		$store = is_string( $json ) && strlen( $json ) <= self::MAX_RESULT_BYTES;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i
			 SET result = CASE WHEN %d = 1 THEN %s ELSE result END,
			     attempts = attempts + %d,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'running' AND ( %d < 0 OR attempts = %d )",
				Schema::table( 'jobs' ),
				$store ? 1 : 0,
				$store ? $json : '',
				$count_attempt ? 1 : 0,
				current_time( 'mysql', true ),
				$job_id,
				$generation,
				$generation
			)
		);

		return 1 === $affected;
	}

	/**
	 * Update progress counters, status-guarded so a tick cannot resurrect a terminal row. The percent is
	 * `processed / total`, or `$percent` from a job whose counters cover one stage; below 100 until the job completes.
	 *
	 * @param string                    $job_id     UUID.
	 * @param int                       $processed  Items processed.
	 * @param int                       $total      Total items (0 = indeterminate).
	 * @param int                       $percent    Overall percent, or -1 to compute it from the counters.
	 * @param array<string, mixed>|null $checkpoint Stored as `result` in the same UPDATE; one over MAX_RESULT_BYTES is left out.
	 * @param int                       $generation The writing run's `attempts`, or -1 for any.
	 * @return bool True when the row was updated.
	 * @phpstan-impure
	 */
	public static function update_progress( string $job_id, int $processed, int $total, int $percent = -1, ?array $checkpoint = null, int $generation = -1 ): bool {
		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		$processed = max( 0, $processed );
		$total     = max( 0, $total );

		if ( $percent >= 0 ) {
			$progress = min( 99, $percent );
		} else {
			$progress = ( $total > 0 ) ? (int) min( 99, floor( $processed * 100 / $total ) ) : 0;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );
		$json  = null !== $checkpoint ? wp_json_encode( self::plain_result( $checkpoint ) ) : false;

		// The checkpoint rides in the progress write; one over the cap is left out (the previous one stays).
		$store = is_string( $json ) && strlen( $json ) <= self::MAX_RESULT_BYTES;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET processed = %d,
			     total = %d,
			     progress = %d,
			     result = CASE WHEN %d = 1 THEN %s ELSE result END,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'running' AND ( %d < 0 OR attempts = %d )",
				$table,
				$processed,
				$total,
				$progress,
				$store ? 1 : 0,
				$store ? $json : '',
				$now,
				$job_id,
				$generation,
				$generation
			)
		);

		return 1 === $affected;
	}

	/**
	 * Mark a running job complete (progress 100, completed_at). False when this call did not: the write failed or the
	 * row was not running (canceled, finished, failed by the watchdog, gone); the worker fires
	 * `perflocale/jobs/completed` only on true.
	 *
	 * @param string               $job_id UUID.
	 * @param array<string, mixed> $result     Worker output (truncated to MAX_RESULT_BYTES).
	 * @param int                  $generation The writing run's `attempts`, or -1 for any.
	 * @return bool True when the row moved running -> complete.
	 */
	public static function mark_complete( string $job_id, array $result = [], int $generation = -1 ): bool {
		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		$result_json = wp_json_encode( self::truncate_result( self::plain_result( $result ) ) );
		if ( $result_json === false ) {
			$result_json = '[]';
		}

		// Only from `running`: a row canceled mid-flight stays canceled.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'complete',
			     progress = 100,
			     completed_at = %s,
			     updated_at = %s,
			     result = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'running' AND ( %d < 0 OR attempts = %d )",
				$table,
				$now,
				$now,
				$result_json,
				$job_id,
				$generation,
				$generation
			)
		);

		// `false` is a query error; 0 is "the row was not running".
		return 1 === (int) $affected;
	}

	/**
	 * Store a result on a job that ended without completing (a cancel's or a failed run's counts). Complete and queued
	 * rows are left alone: a retry resets the row, and mark_complete() owns a finished job's result.
	 *
	 * @param string               $job_id UUID.
	 * @param array<string, mixed> $result     Result payload (truncated like mark_complete()).
	 * @param int                  $generation The writing run's `attempts`, or -1 for any.
	 * @return bool True when a row was updated.
	 */
	public static function record_result( string $job_id, array $result, int $generation = -1 ): bool {
		if ( ! self::is_safe_id( $job_id ) || $result === [] ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		$result_json = wp_json_encode( self::truncate_result( self::plain_result( $result ) ) );
		if ( $result_json === false ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET result = %s,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status IN ('canceled', 'running', 'failed') AND ( %d < 0 OR attempts = %d )",
				$table,
				$result_json,
				current_time( 'mysql', true ),
				$job_id,
				$generation,
				$generation
			)
		);

		return 1 === (int) $affected;
	}

	/**
	 * Mark a queued/running job failed.
	 *
	 * @param string $job_id     UUID.
	 * @param string $error      Human-readable error message (truncated).
	 * @param int    $generation The failing run's `attempts` (then only its running row), or -1 for any.
	 * @return bool True when this call moved the row to `failed`. False when
	 *              the write failed or the row was not queued/running (a
	 *              cancel or a completion won, or the row is gone).
	 */
	public static function mark_failed( string $job_id, string $error, int $generation = -1 ): bool {
		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		// From queued or running only: a cancel or completion, also terminal, wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'failed',
			     completed_at = %s,
			     updated_at = %s,
			     error = %s,
			     version = version + 1
			 WHERE uuid = %s AND status IN ('queued', 'running') AND ( %d < 0 OR attempts = %d ) AND ( %d < 0 OR status = 'running' )",
				$table,
				$now,
				$now,
				self::truncate_error( $error ),
				$job_id,
				$generation,
				$generation,
				$generation
			)
		);

		if ( 1 !== $affected ) {
			return false;
		}

		self::run_ended( $job_id );

		return true;
	}

	/**
	 * Fail a stuck queued or running job (GC, watchdog) only when it is proven dead: its job lock free and taken here,
	 * then the store of its recorded engine proven to hold no event (JobRunnerFactory::probe(): no answer keeps the
	 * job), then a write fenced on the version read and the cutoff: every write to the row (a scheduling, a new engine)
	 * moves both, so the write is the check under the lock.
	 *
	 * @param string               $uuid   Job id.
	 * @param array<string, mixed> $state  The row read (get()).
	 * @param string               $cutoff GMT datetime the row's last update must be before.
	 * @param string               $error  Stored error.
	 * @return bool True when this call failed the job.
	 */
	private static function fail_stuck( string $uuid, array $state, string $cutoff, string $error ): bool {
		global $wpdb;
		$version = $state['version'] ?? null;

		if ( ! $wpdb instanceof \wpdb || ! is_int( $version ) || ! JobLock::acquire( $uuid, 60 ) ) {
			return false;
		}

		try {
			if ( false !== JobRunnerFactory::probe( $state ) ) {
				return false;
			}

			$now = current_time( 'mysql', true );
			$sql = $wpdb->prepare(
				"UPDATE %i
			 SET status = 'failed',
			     completed_at = %s,
			     updated_at = %s,
			     error = %s,
			     version = version + 1
			 WHERE uuid = %s AND status IN ('queued', 'running') AND version = %d AND updated_at < %s",
				Schema::table( 'jobs' ),
				$now,
				$now,
				self::truncate_error( $error ),
				$uuid,
				$version,
				$cutoff
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; the table is Schema::table('jobs'), bound via %i.
			$affected = is_string( $sql ) ? $wpdb->query( $sql ) : false;
		} finally {
			JobLock::release( $uuid );
		}

		if ( 1 !== $affected ) {
			return false;
		}

		self::run_ended( $uuid );
		self::fire_failed( $uuid, $error );

		return true;
	}

	/**
	 * Run a Cancel or Retry of this job (status write plus its event and lock cleanup) under the job's control lock, so
	 * one cannot land inside the other. Null when another request holds it or the lock could not be written (busy).
	 *
	 * @internal
	 * @since 1.0.8
	 *
	 * @template T
	 * @param string        $job_id UUID.
	 * @param callable(): T $fn     The transition; never returns null.
	 * @return T|null
	 */
	public static function control( string $job_id, callable $fn ): mixed {
		$name = 'job_ctl_' . $job_id;

		if ( ! self::is_safe_id( $job_id ) || ! \PerfLocale\Concurrency\Lock::acquire( $name, 60 ) ) {
			return null;
		}

		try {
			return $fn();
		} finally {
			\PerfLocale\Concurrency\Lock::release( $name );
		}
	}

	/**
	 * Cancel a job: the worker sees it in its progress callback and stops. Unscheduling is the runner's job
	 * (JobRunnerInterface::cancel()).
	 *
	 * @param string   $job_id UUID.
	 * @param int|null $actor  Who canceled it, for `perflocale/jobs/canceled`: null the current user, 0 the system.
	 * @return bool True when this call moved the row to `canceled`. False
	 *              when the write failed or the row was not queued/running.
	 */
	public static function cancel( string $job_id, ?int $actor = null ): bool {
		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		// A queued row fires `perflocale/jobs/canceled` here, no worker will; a claimed one's worker does.
		$before = has_action( 'perflocale/jobs/canceled' ) ? self::owner( $job_id ) : null;

		// Only queued or running rows can be canceled; a terminal row is a no-op.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'canceled',
			     completed_at = %s,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status IN ('queued', 'running')",
				$table,
				$now,
				$now,
				$job_id
			)
		);

		if ( 1 !== (int) $affected ) {
			return false;
		}

		$actor ??= get_current_user_id();

		if ( $actor > 0 ) {
			self::append_log( $job_id, __( 'Canceled by a user.', 'perflocale' ), JobHookContext::CANCELED_BY . $actor );
		}

		$row = self::get( $job_id );
		self::run_ended( $job_id, $row );

		// A claim counts an attempt.
		if ( null !== $before && 'queued' === $before['status'] && is_array( $row ) && $before['attempts'] === ( $row['attempts'] ?? null ) ) {
			/** This action is documented in src/Background/WorkerRunner.php */
			do_action( 'perflocale/jobs/canceled', $job_id, is_string( $row['type'] ?? null ) ? $row['type'] : '', JobHookContext::for( $job_id, $row ) );
		}

		// An import no worker took keeps a full export in the temp folder; no worker will delete it. A failed read asks.
		if ( null === $row || 'data_import' === ( $row['type'] ?? null ) ) {
			Jobs\DataImportJob::canceled_unstarted( $job_id );
		}

		return true;
	}

	/**
	 * Fail a job an operator retry reset to queued when its worker event could not be scheduled, so it is retryable at
	 * once. Only a still-queued row (a row a worker claimed meanwhile keeps running), and with `$version` only that
	 * version of it.
	 *
	 * @param string $job_id  UUID.
	 * @param string $error   Human-readable error message (truncated).
	 * @param int    $version Row version the caller read, or -1 for any.
	 * @return bool True when the row moved queued -> failed.
	 */
	public static function fail_queued( string $job_id, string $error, int $version = -1 ): bool {
		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
			 SET status = 'failed',
			     completed_at = %s,
			     updated_at = %s,
			     error = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'queued' AND ( %d < 0 OR version = %d )",
				$table,
				$now,
				$now,
				self::truncate_error( $error ),
				$job_id,
				$version,
				$version
			)
		);

		if ( 1 === (int) $affected ) {
			return true;
		}

		// wpdb runs a statement again after a lost reply: the second run matches no queued row.
		$row = self::get_fresh( $job_id );

		return 'failed' === ( $row['status'] ?? null ) && self::truncate_error( $error ) === $row['error'];
	}

	/**
	 * As fail_queued() after a scheduling call that threw or was not confirmed: only when the current runner's store is
	 * proven to hold no event of the job (a lost reply can follow a stored one); else the row stays queued, logged, and
	 * the watchdog schedules a queued row that has none.
	 *
	 * @param string               $job_id  UUID.
	 * @param string               $error   Human-readable error message (truncated).
	 * @param array<string, mixed> $state   The job's hook, args and blog_id.
	 * @param bool                 $own_run The caller runs inside the job's own action (its running action is not a stored event).
	 * @return bool True when the row moved queued -> failed.
	 */
	public static function fail_queued_unless_stored( string $job_id, string $error, array $state, bool $own_run = false ): bool {
		if ( false !== JobRunnerFactory::probe_with( JobRunnerFactory::pick(), $job_id, $state, $own_run ) ) {
			self::append_log( $job_id, __( 'The scheduler reported an error while this job was queued, but its event may be stored, so the job was kept. If it has no event, the hourly watchdog schedules it again.', 'perflocale' ) );

			return false;
		}

		return self::fail_queued( $job_id, $error );
	}

	/**
	 * Reset a failed/canceled job to queued so the caller can re-enqueue.
	 *
	 * @param string $job_id         UUID.
	 * @param bool   $allow_canceled Whether a canceled job may be reset. Only
	 *                               operator-initiated retries (CLI/REST) pass
	 *                               true; automatic callers leave it false.
	 * @param int    $generation     The failed run's `attempts` (automatic retry), or -1 for any.
	 * @param int    $owner          User who becomes the job's dispatcher (`created_by`), or -1 to keep it.
	 * @param int    $version        Row version the caller checked (only that failed/canceled row is reset), or -1.
	 * @return bool True if the row existed and was reset.
	 */
	public static function reset_for_retry( string $job_id, bool $allow_canceled = false, int $generation = -1, int $owner = -1, int $version = -1 ): bool {
		self::$retry_refused = '';

		if ( ! self::is_safe_id( $job_id ) ) {
			return false;
		}

		// A running row reset here lost its worker: read it first for its end-of-run step. A failed read resets nothing.
		$before = self::get( $job_id );

		if ( null === $before ) {
			return false;
		}

		// Nobody's: an update's run, or one whose user was erased. A Retry needs a person, whose rights it then has.
		if ( $allow_canceled && $owner <= 0 && 'content_resync' === ( $before['type'] ?? null ) && 0 === ( $before['created_by'] ?? null ) ) {
			self::$retry_refused = __( 'This run has no user, so only a person can retry it, on the Jobs page.', 'perflocale' );

			return false;
		}

		$args = null;

		// A person's Retry of a paid job stamps it as this site's (JobSite); unread args stay as they are.
		if ( $allow_canceled && is_string( $before['type'] ?? null ) && is_array( $before['args'] ?? null ) && empty( $before['args_unreadable'] ) && JobSite::can_pay( $before['type'], $before['args'] ) ) {
			$site = JobSite::stamp();
			$args = '' === $site ? false : wp_json_encode( array_merge( $before['args'], [ JobSite::KEY => $site ] ) );

			if ( ! is_string( $args ) ) {
				self::$retry_refused = __( 'This job was not started because of a database error. Try again, and check the database if this repeats.', 'perflocale' );

				return false;
			}
		}

		$reset = static fn(): bool => self::reset_row( $job_id, $before, $allow_canceled, $generation, $owner, $version, $args );

		// A data import no worker holds goes back to queued under the import lock, only with its staged file there.
		if ( 'data_import' === ( $before['type'] ?? null ) && 'running' !== ( $before['status'] ?? null ) ) {
			return Jobs\DataImportJob::requeue( $before, $reset, self::$retry_refused );
		}

		// A person's Retry of an import whose file the clean-up took would only fail in the background.
		if ( $allow_canceled && 'xliff_import' === ( $before['type'] ?? null ) && is_array( $before['args'] ?? null ) && empty( $before['args_unreadable'] ) ) {
			self::$retry_refused = Jobs\XliffImportJob::retry_refusal( $before['args']['file'] ?? null );

			if ( '' !== self::$retry_refused ) {
				return false;
			}
		}

		return $reset();
	}

	/**
	 * Why the last reset_for_retry() was refused ('' otherwise), for the caller's message.
	 *
	 * @return string
	 */
	public static function retry_refused(): string {
		return self::$retry_refused;
	}

	/**
	 * The reset of reset_for_retry().
	 *
	 * @param string               $job_id         UUID.
	 * @param array<string, mixed> $before         The row read before the reset.
	 * @param bool                 $allow_canceled See reset_for_retry().
	 * @param int                  $generation     See reset_for_retry().
	 * @param int                  $owner          See reset_for_retry().
	 * @param int                  $version        See reset_for_retry().
	 * @param string|null          $args           New args JSON; null keeps them.
	 * @return bool
	 */
	private static function reset_row( string $job_id, array $before, bool $allow_canceled, int $generation, int $owner, int $version, ?string $args = null ): bool {
		global $wpdb;
		$table = Schema::table( 'jobs' );
		$now   = current_time( 'mysql', true );

		// Allow-list of source statuses, so two concurrent retries cannot both win: 'running' (Resumer), 'failed'
		// (WorkerRunner's auto-retry), 'canceled' (operator only); never 'complete' or 'queued'.
		// Why: docs-ai/11-code-rationale.md, "JobState: retry sources".
		$allowed_statuses = $allow_canceled ? "'failed', 'running', 'canceled'" : "'failed', 'running'";

		// A retry checked against one row version never resets a newer state of it, a running one least of all.
		if ( $version >= 0 ) {
			$allowed_statuses = $allow_canceled ? "'failed', 'canceled'" : "'failed'";
		}

		// The new owner is written with the reset, so the worker never runs the job as the old dispatcher.
		$owner_set = $owner > 0 ? ', created_by = ' . $owner : '';
		$args_set  = null === $args ? '' : ', args = %s';

		// A checkpoint of a job that resumes after a kill is kept, closed and with no kills counted.
		$result = '[]';

		if ( self::resumes( $before ) && is_array( $before['result'] ?? null ) ) {
			$kept = $before['result'];
			unset( $kept[ self::REQUEUES_KEY ] );
			$kept[ self::RESUME_KEY ] = [
				'open'  => false,
				'kills' => 0,
				'at'    => -1,
				'unit'  => '',
			];
			$result                   = wp_json_encode( $kept );
			$result                   = is_string( $result ) && strlen( $result ) <= self::MAX_RESULT_BYTES ? $result : '[]';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'); $allowed_statuses is a hardcoded literal list, $owner_set an int column write, never user input.
		$affected = $wpdb->query(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Spread arguments: one value per placeholder.
				"UPDATE %i
			 SET status = 'queued'{$owner_set}{$args_set},
			     started_at = NULL,
			     completed_at = NULL,
			     progress = 0,
			     processed = 0,
			     total = 0,
			     error = '',
			     result = %s,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status IN ({$allowed_statuses}) AND ( %d < 0 OR attempts = %d ) AND ( %d < 0 OR version = %d )",
				$table,
				...( null === $args ? [] : [ $args ] ),
				...[ $result, $now, $job_id, $generation, $generation, $version, $version ]
			)
		);

		if ( (int) $affected !== 1 && ! ( 0 === $affected && self::reset_landed( $job_id, $version, $owner ) ) ) {
			return false;
		}

		if ( 'running' === ( $before['status'] ?? '' ) ) {
			self::run_ended( $job_id, $before );
		}

		return true;
	}

	/**
	 * Whether a versioned reset that matched 0 rows had already landed: wpdb resends a statement after a lost reply, and
	 * the resend finds the row it wrote (queued, the next version, the new owner).
	 *
	 * @param string $job_id  UUID.
	 * @param int    $version The version the reset expected; -1 for an unversioned reset (never counted as landed).
	 * @param int    $owner   New owner, or -1.
	 * @return bool
	 */
	private static function reset_landed( string $job_id, int $version, int $owner ): bool {
		if ( $version < 0 ) {
			return false;
		}

		$row = self::get( $job_id );

		return is_array( $row ) && 'queued' === ( $row['status'] ?? null ) && $version + 1 === ( $row['version'] ?? null )
			&& ( $owner <= 0 || $owner === \PerfLocale\Util\Scalar::int( $row['created_by'] ?? 0 ) );
	}

	/**
	 * Append a log entry to the job's ring buffer (last 20), in a compare-and-set loop on `log` and `version` so
	 * concurrent appends never lose each other.
	 *
	 * @param string $job_id  UUID.
	 * @param string $message Log message (truncated to 500 chars).
	 * @param string $key     Optional fixed key stored as `k`, so code recognizes its own line in any language.
	 * @return void
	 */
	public static function append_log( string $job_id, string $message, string $key = '' ): void {
		if ( ! self::is_safe_id( $job_id ) ) {
			return;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		$entry = [
			't' => time(),
			// mb_substr(): a byte cut can split a multibyte character, which wp_json_encode() then mangles or, without
			// mbstring, drops the whole message.
			'm' => mb_substr( self::plain( $message ), 0, 500 ),
		];

		if ( '' !== $key ) {
			$entry['k'] = $key;
		}

		for ( $attempt = 0; $attempt < self::CAS_MAX_RETRIES; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT log, version FROM %i WHERE uuid = %s LIMIT 1',
					$table,
					$job_id
				),
				ARRAY_A
			);

			if ( ! is_array( $row ) ) {
				return;
			}

			$log_raw = is_string( $row['log'] ?? null ) ? $row['log'] : '[]';
			$log     = json_decode( $log_raw, true );
			if ( ! is_array( $log ) ) {
				$log = [];
			}
			$log[] = $entry;
			if ( count( $log ) > self::MAX_LOG_ENTRIES ) {
				$log = array_slice( $log, -self::MAX_LOG_ENTRIES );
			}

			$encoded = wp_json_encode( array_values( $log ) );
			if ( $encoded === false ) {
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
			$affected = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i
				 SET log = %s,
				     updated_at = %s,
				     version = version + 1
				 WHERE uuid = %s AND version = %d',
					$table,
					$encoded,
					current_time( 'mysql', true ),
					$job_id,
					(int) $row['version']
				)
			);

			if ( (int) $affected === 1 ) {
				return;
			}

			// Another writer won: back off (exponential plus jitter) before re-reading, so workers fan out instead of
			// spinning on the row; no sleep after the last attempt.
			if ( $attempt < self::CAS_MAX_RETRIES - 1 ) {
				usleep( random_int( 1000, 5000 ) * ( $attempt + 1 ) );
			}
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic for CAS-loop exhaustion; rare error path.
		error_log(
			sprintf(
				'[PerfLocale] JobState::append_log CAS retries exhausted for job %s',
				$job_id
			)
		);
	}

	/**
	 * Whether any job row on the current blog is running, worker alive or gone (the failure-period filter uses
	 * has_live_job_in_flight()). Not memoized: the answer changes over time and across blogs, and a call costs 0.04 ms.
	 * Why: docs-ai/11-code-rationale.md, "JobState: the in-flight answers".
	 *
	 * @return bool True when at least one job row on the CURRENT blog is `running`.
	 */
	public static function has_long_job_in_flight(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Job state is not cacheable: a cached answer is exactly the bug this replaced.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE status = %s LIMIT 1',
				Schema::table( 'jobs' ),
				'running'
			)
		);

		return null !== $found;
	}

	/**
	 * Whether a job of a type outside SLICED_TYPES runs with a live worker (a status update within WORKER_GONE_GRACE, or
	 * an unexpired JobLock): scopes the store-wide `action_scheduler_failure_period` filter, so other plugins keep Action
	 * Scheduler's cadence. A failed read answers true. Why: docs-ai/11-code-rationale.md, "JobState: the in-flight answers".
	 *
	 * @return bool True when such a job on the CURRENT blog is running with a live worker.
	 */
	public static function has_live_job_in_flight(): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return true;
		}

		$sliced = implode( ',', array_fill( 0, count( self::SLICED_TYPES ), '%s' ) );

		// The same range on `status_updated`; the type test runs on those rows only. $sliced is one %s per type.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The array holds one value per placeholder.
				"SELECT uuid, updated_at FROM %i WHERE status = %s AND type NOT IN ({$sliced}) ORDER BY updated_at DESC LIMIT 50",
				array_merge( [ Schema::table( 'jobs' ), 'running' ], self::SLICED_TYPES )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || self::last_read_failed() ) {
			return true;
		}

		// `Y-m-d H:i:s` UTC strings compare in time order.
		$fresh_after = gmdate( 'Y-m-d H:i:s', time() - self::WORKER_GONE_GRACE );
		$lock_names  = [];

		foreach ( $rows as $row ) {
			$updated = $row['updated_at'] ?? null;
			$uuid    = $row['uuid'] ?? null;

			if ( is_string( $updated ) && $updated > $fresh_after ) {
				return true;
			}

			if ( is_string( $uuid ) ) {
				$lock_names[] = JobLock::PREFIX . $uuid;
			}
		}

		if ( [] === $lock_names ) {
			return false;
		}

		$placeholders = implode( ',', array_fill( 0, count( $lock_names ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders -- Lock rows are read past the options cache, like JobLock's own compare-and-swap; $placeholders is one %s per name.
		$values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_value FROM %i WHERE option_name IN ({$placeholders})",
				array_merge( [ $wpdb->options ], $lock_names )
			)
		);

		if ( self::last_read_failed() ) {
			return true;
		}

		$now = time();

		foreach ( $values as $value ) {
			if ( is_string( $value ) && (int) strtok( $value, '|' ) > $now ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The active-jobs list newest-first, capped at active_index_max() (`status_updated` covers the ORDER BY). $status
	 * filters in SQL before the cap, so a status found only beyond the newest rows is still returned.
	 *
	 * @param string $status Optional exact status filter ('' = no filter).
	 * @return array<string, array<string, mixed>>  uuid → row
	 */
	public static function list_active( string $status = '' ): array {
		global $wpdb;
		$table = Schema::table( 'jobs' );
		$cap   = self::active_index_max();

		if ( $status !== '' ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i
				 WHERE status = %s
				 ORDER BY updated_at DESC, id DESC
				 LIMIT %d',
					$table,
					$status,
					$cap
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i
				 ORDER BY updated_at DESC, id DESC
				 LIMIT %d',
					$table,
					$cap
				),
				ARRAY_A
			);
		}

		$out = [];
		foreach ( (array) $rows as $row ) {
			$h               = self::hydrate( $row );
			$out[ $h['id'] ] = $h;
		}
		return $out;
	}

	/**
	 * Number of jobs in each given status on the current blog: one grouped COUNT on `status_updated`, 0 for a status no
	 * row has.
	 *
	 * @internal For the network Jobs overview and Site Health; not part of the add-on API.
	 *
	 * @param array<int, string> $statuses Statuses to count.
	 * @return array<string, int>|null Status => count; null when the read fails.
	 */
	public static function count_by_status( array $statuses ): ?array {
		$statuses = array_values( array_unique( array_map( 'strval', $statuses ) ) );
		$out      = array_fill_keys( $statuses, 0 );

		if ( [] === $statuses ) {
			return $out;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders -- $table is Schema::table('jobs'), bound via %i; $placeholders is one %s per status.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS n FROM %i WHERE status IN ({$placeholders}) GROUP BY status",
				array_merge( [ Schema::table( 'jobs' ) ], $statuses )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || self::last_read_failed() ) {
			return null;
		}

		foreach ( $rows as $row ) {
			$status = $row['status'] ?? null;
			$count  = $row['n'] ?? null;

			if ( is_string( $status ) && isset( $out[ $status ] ) && is_numeric( $count ) ) {
				$out[ $status ] = (int) $count;
			}
		}

		return $out;
	}

	/**
	 * Every queued or running job, oldest update first, for the Resumer: list_active() caps at the display window, so
	 * an old pending job beyond it would be dropped after a deactivate and reactivate.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function list_resumable(): array {
		global $wpdb;
		$table = Schema::table( 'jobs' );

		/**
		 * Most jobs resumed in one sweep: far above the display cap, bounded so a runaway table cannot exhaust memory.
		 * A value that is not a whole number of 1 or more keeps the default.
		 *
		 * @hook perflocale/jobs/resume_max
		 * @param int $max Default 1000.
		 */
		$cap = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/jobs/resume_max', 1000 ), 1000, false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
			 WHERE status IN ('queued', 'running')
			 ORDER BY updated_at ASC, id ASC
			 LIMIT %d",
				$table,
				$cap
			),
			ARRAY_A
		);

		$out = [];
		foreach ( (array) $rows as $row ) {
			$h               = self::hydrate( $row );
			$out[ $h['id'] ] = $h;
		}
		return $out;
	}

	/**
	 * The list_active() rows without the args, result and log columns (`error` is kept, shown beside the status), for
	 * the polled REST endpoint and the Jobs page. A running row also carries `stage`, the key of its worker's last
	 * `stage:<key>` log line (WorkerRunner). Callers that need full rows use list_active().
	 *
	 * @param array<int, string> $ids Only these job uuids (the Jobs screen's running rows); [] for the newest window.
	 * @return array<string, array<string, mixed>>  uuid → row (without args/result/log)
	 */
	public static function list_active_summary( array $ids = [] ): array {
		global $wpdb;
		$table = Schema::table( 'jobs' );
		$cap   = self::active_index_max();
		$where = [] === $ids ? '' : 'WHERE uuid IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')';

		// $table bound via %i; $where holds only %s placeholders, one per id.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, uuid, type, hook, engine, status, progress, total, processed,
				        attempts, created_by, blog_id, version, created_at, started_at,
				        completed_at, updated_at, error,
				        CASE WHEN status = %s THEN log ELSE %s END AS stage_log
				 FROM %i ' . $where . '
				 ORDER BY updated_at DESC, id DESC
				 LIMIT %d',
				...array_merge( [ 'running', '', $table ], array_values( $ids ), [ $cap ] )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = [];
		foreach ( (array) $rows as $row ) {
			$stage_log = (string) ( $row['stage_log'] ?? '' );
			unset( $row['stage_log'] );

			// The omitted columns as empty placeholders, so every row has hydrate()'s keys.
			$row['args']   = '[]';
			$row['result'] = '';
			$row['log']    = '';

			$h               = self::hydrate( $row );
			$h['stage']      = self::current_stage( $stage_log );
			$out[ $h['id'] ] = $h;
		}
		return $out;
	}

	/**
	 * The key of the last stage a job's log records, or ''.
	 *
	 * @param string $log_json The job's `log` column.
	 * @return string
	 */
	private static function current_stage( string $log_json ): string {
		if ( $log_json === '' ) {
			return '';
		}

		$log = json_decode( $log_json, true );

		if ( ! is_array( $log ) ) {
			return '';
		}

		foreach ( array_reverse( $log ) as $entry ) {
			$key = is_array( $entry ) && isset( $entry['k'] ) ? (string) $entry['k'] : '';

			if ( str_starts_with( $key, 'stage:' ) ) {
				return sanitize_key( substr( $key, 6 ) );
			}
		}

		return '';
	}

	/**
	 * Permanently remove a job row.
	 *
	 * @param string $job_id UUID.
	 * @return void
	 */
	public static function delete( string $job_id ): void {
		if ( ! self::is_safe_id( $job_id ) ) {
			return;
		}

		// The artifact goes before the row, the only record of its path; the row goes even when the unlink fails (the
		// orphan is logged, and the 7-day sweep removes it). Why: docs-ai/11-code-rationale.md, "JobState: export
		// cleanup".
		if ( ! self::delete_owned_artifact( $job_id ) ) {
			self::log_orphan_artifact( $job_id, self::get( $job_id ) );
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled.
		$wpdb->delete( $table, [ 'uuid' => $job_id ], [ '%s' ] );
	}

	/**
	 * Delete a job only while it is still finished (complete, failed or canceled) at the DELETE. The row goes first, by
	 * its read version, so a Retry or a worker claim after the read keeps it; the artifact then goes from that read.
	 *
	 * @param string        $job_id UUID.
	 * @param callable|null $may    Asked about each row read before it goes; false keeps it.
	 * @phpstan-param (callable(array<string, mixed>): bool)|null $may
	 * @return bool|null False when the job is not finished or $may refused it; true when it was deleted or is gone;
	 *                   null when a read or the last DELETE failed (busy: nothing known deleted).
	 */
	public static function delete_finished( string $job_id, ?callable $may = null ): ?bool {
		/** @var \wpdb $wpdb */
		global $wpdb;
		$table        = Schema::table( 'jobs' );
		$write_failed = false;

		for ( $try = 0; $try < 3; $try++ ) {
			$state = self::read( $job_id );

			if ( false === $state ) {
				return null;
			}

			if ( null === $state ) {
				return true;
			}

			$status  = $state['status'] ?? '';
			$version = $state['version'] ?? 0;

			if ( ! is_string( $status ) || ! self::is_terminal( $status ) || ! is_int( $version ) || ( null !== $may && ! $may( $state ) ) ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
			$deleted = $wpdb->query(
				(string) $wpdb->prepare(
					"DELETE FROM %i WHERE uuid = %s AND status IN ('complete', 'failed', 'canceled') AND version = %d",
					$table,
					$job_id,
					$version
				)
			);

			if ( 1 === $deleted ) {
				// A failed XLIFF import keeps its staged file for Retry until its job goes.
				$file = is_array( $state['args'] ?? null ) ? ( $state['args']['file'] ?? null ) : null;

				if ( 'xliff_import' === ( $state['type'] ?? '' ) && is_string( $file ) ) {
					Jobs\XliffImportJob::discard( $file );
				}

				if ( ! self::delete_owned_artifact( $job_id, $state ) ) {
					self::log_orphan_artifact( $job_id, $state );
				}
				return true;
			}

			$write_failed = false === $deleted;
		}

		// A DELETE that failed is busy, not "not finished" (which tells the user to cancel first).
		return $write_failed ? null : false;
	}

	/**
	 * Log a deleted job's export file that could not be removed.
	 *
	 * @param string                    $job_id       UUID.
	 * @param array<string, mixed>|null $orphan_state The job's row as read before the delete.
	 * @return void
	 */
	private static function log_orphan_artifact( string $job_id, ?array $orphan_state ): void {
		$orphan_result = is_array( $orphan_state ) ? (array) ( $orphan_state['result'] ?? [] ) : [];
		$orphan_path   = (string) ( $orphan_result['path'] ?? '' );

		if ( '' !== $orphan_path && file_exists( $orphan_path ) ) {
			// Never the path or its name: the random suffix keeps the export private and logs are widely read.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log(
				sprintf(
					'PerfLocale JobState: job %s deleted but its export artifact was NOT removed (path digest %s). It is now unowned and will be swept by age. Check directory permissions, or whether the file at that path was replaced.',
					$job_id,
					substr( hash( 'sha256', $orphan_path ), 0, 12 )
				)
			);
		}
	}

	/**
	 * Delete the export file a finished job owns, if it still exists: only a path the job recorded, inside the plugin's
	 * exports dir, never a hardening file, and only the file it created. Anything unproven is left to the age sweep.
	 *
	 * @internal Also used after a complete download.
	 * @param string                    $job_id Job UUID.
	 * @param array<string, mixed>|null $state  The job's row when the caller already read it, else null.
	 * @return bool True when a file was removed.
	 */
	public static function delete_owned_artifact( string $job_id, ?array $state = null ): bool {
		$state = $state ?? self::get( $job_id );

		if ( ! is_array( $state ) ) {
			return false;
		}

		$result = (array) ( $state['result'] ?? [] );
		$path   = (string) ( $result['path'] ?? '' );

		if ( '' === $path || str_contains( $path, "\0" ) ) {
			return false;
		}

		$exports = \PerfLocale\Helper::uploads_exports_dir();

		if ( '' === $exports ) {
			return false;
		}

		$real_dir = realpath( $exports );

		if ( false === $real_dir ) {
			return false;
		}

		// Resolve the parent directory, never the file: realpath() of the file could follow a symlink to another
		// export.
		$real_parent = realpath( dirname( $path ) );
		$base        = basename( $path );

		if ( false === $real_parent || $real_parent !== $real_dir || '' === $base ) {
			return false;
		}

		// The exporter never writes these names, and unlinking one would strip the directory's access controls.
		if ( in_array( $base, [ '.htaccess', 'index.php', 'web.config' ], true ) ) {
			return false;
		}

		$target = $real_parent . DIRECTORY_SEPARATOR . $base;

		// lstat(), not is_file() (which follows links): only a plain file, never a symlink, FIFO, socket, device or
		// dir.
		clearstatcache( true, $target );
		$st = @lstat( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing artifact is the normal already-cleaned case, not an error.

		if ( ! is_array( $st ) || ! isset( $st['mode'] ) ) {
			return false;
		}

		// S_IFMT / S_IFREG. PHP exposes no portable constants for these.
		if ( 0100000 !== ( ( (int) $st['mode'] ) & 0170000 ) ) {
			return false;
		}

		// Identity binding: the entry at this path must still be the file the job created (inode and device), so a
		// newcomer at a reused path is never deleted.
		$want_ino = (string) ( $result['ino'] ?? '' );
		$want_dev = (string) ( $result['dev'] ?? '' );

		// A row with no recorded identity cannot prove it owns the file there now, so it never unlinks: the age sweep,
		// the unlink-failure backstop, removes the export later.
		if ( '' === $want_ino || '' === $want_dev ) {
			return false;
		}

		if ( (string) ( $st['ino'] ?? '' ) !== $want_ino || (string) ( $st['dev'] ?? '' ) !== $want_dev ) {
			return false;
		}

		wp_delete_file( $target );

		return ! file_exists( $target );
	}
	/**
	 * Zero `created_by` on every job the user dispatched (privacy erasure and user delete): one indexed UPDATE.
	 *
	 * @param int $user_id
	 * @return int Number of rows affected; 0 when the UPDATE fails.
	 */
	public static function anonymize_for_user( int $user_id ): int {
		return (int) self::try_anonymize_for_user( $user_id );
	}

	/**
	 * As anonymize_for_user(), but a failed UPDATE returns null, so the privacy eraser can tell "nothing to anonymize"
	 * from "could not anonymize".
	 *
	 * @internal
	 *
	 * @param int $user_id User whose jobs lose their `created_by`.
	 * @return int|null Number of rows affected, or null when the UPDATE, the log scrub or the auto-translate stop failed.
	 */
	public static function try_anonymize_for_user( int $user_id ): ?int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		// An auto-translate run left without its user would spend as the post author; a failed stop anonymizes nothing.
		if ( ! Jobs\AutoTranslateJob::stop_for_user( $user_id ) ) {
			return null;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
			 SET created_by = 0,
			     version = version + 1
			 WHERE created_by = %d',
				$table,
				$user_id
			)
		);

		// wpdb returns false on an error and when a `query` filter empties the statement (last_error untouched): the
		// return value is the only reliable signal.
		if ( false === $affected || ! self::scrub_log( 'Retried by user ' . $user_id . ';', 'Retried by another user;' ) || ! self::scrub_log( '"' . JobHookContext::CANCELED_BY . $user_id . '"', '"' . JobHookContext::CANCELED_BY . '0"' ) ) {
			return null;
		}

		return max( 0, (int) $affected );
	}

	/**
	 * Replace a text that names a user in the stored log of every job, whoever owns it now: the Retry line 1.0.7.4 and
	 * 1.0.7.5 wrote, and the key of who canceled it. 100 rows per read, a row changed meanwhile read again.
	 *
	 * @param string $line The text as stored; it ends after the id, so user 42 never matches user 421.
	 * @param string $by   What takes its place.
	 * @return bool False when a read or write failed, or rows are left after 20 reads.
	 */
	private static function scrub_log( string $line, string $by ): bool {
		$wpdb  = \PerfLocale\Admin\Typed::wpdb();
		$table = Schema::table( 'jobs' );

		for ( $read = 0; $read < 20; $read++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), bound via %i; erasure only.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT uuid, log, version FROM %i WHERE log LIKE %s LIMIT 100', $table, '%' . $wpdb->esc_like( $line ) . '%' ), ARRAY_A );

			if ( ! is_array( $rows ) || self::last_read_failed() ) {
				return false;
			}

			if ( [] === $rows ) {
				return true;
			}

			foreach ( $rows as $row ) {
				$row = (array) $row;
				$log = str_replace( $line, $by, \PerfLocale\Util\Scalar::str( $row['log'] ?? '' ) );

				$sql = $wpdb->prepare( 'UPDATE %i SET log = %s, version = version + 1 WHERE uuid = %s AND version = %d', $table, $log, \PerfLocale\Util\Scalar::str( $row['uuid'] ?? '' ), \PerfLocale\Util\Scalar::int( $row['version'] ?? 0 ) );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() result.
				if ( ! is_string( $sql ) || false === $wpdb->query( $sql ) ) {
					return false;
				}
			}
		}

		return false;
	}

	/**
	 * Daily GC: prune terminal rows older than JobHistory::history_ttl() (failed ones: failed_ttl(); 0 keeps them) in bounded batches
	 * and force-fail queued or running rows idle past STUCK_TIMEOUT (range scans on `status_updated`). Finished
	 * `data_export` and `xliff_import` rows go first, one by one with their files; a kept row's file still goes at the
	 * default age.
	 *
	 * @return int Rows removed.
	 */
	public static function gc(): int {
		if ( \PerfLocale\Plugin::is_uninstalling() ) {
			return 0;
		}

		$started = microtime( true );

		global $wpdb;
		$table = Schema::table( 'jobs' );

		$now           = time();
		$stuck_cutoff  = $now - (int) apply_filters( 'perflocale/jobs/stuck_timeout_seconds', self::STUCK_TIMEOUT );
		$stuck_mysql   = gmdate( 'Y-m-d H:i:s', $stuck_cutoff );
		$ttls          = [
			'history' => JobHistory::history_ttl(),
			'failed'  => JobHistory::failed_ttl(),
		];
		$cutoffs       = array_map( static fn( int $ttl ): int => 0 === $ttl ? 0 : $now - $ttl, $ttls );
		$history_mysql = gmdate( 'Y-m-d H:i:s', $cutoffs['history'] );
		$failed_mysql  = gmdate( 'Y-m-d H:i:s', $cutoffs['failed'] );

		// Stuck jobs: each is probed against the runner of its own stored engine, so a long backoff event is not stuck
		// and the wrong runner never fails a job.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$stuck_ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i
			 WHERE status IN ('queued', 'running') AND updated_at < %s
			 LIMIT 500",
				$table,
				$stuck_mysql
			)
		);

		foreach ( $stuck_ids as $uuid ) {
			$uuid = (string) $uuid;

			$state = self::get( $uuid );
			if ( ! $state ) {
				continue;
			}

			// A killed job that resumes is requeued, as the watchdog does.
			if ( 'running' === ( $state['status'] ?? null ) && self::resumes( $state ) ) {
				self::fail_if_worker_gone( $uuid );
				continue;
			}

			$updated = (int) ( $state['updated_at'] ?? 0 );
			$stale_h = (int) ceil( ( $now - $updated ) / HOUR_IN_SECONDS );

			$stalled = sprintf(
				/* translators: %d is hours since last status update. */
				__( '[daily GC] Worker stalled or never ran (no status update in %d hours). Job was force-failed.', 'perflocale' ),
				$stale_h
			);

			if ( ! self::fail_stuck( $uuid, $state, $stuck_mysql, $stalled ) ) {
				continue;
			}

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-mode-gated diagnostic.
				error_log(
					sprintf(
						'[PerfLocale] daily GC force-failed stuck job %s (%dh stale)',
						$uuid,
						$stale_h
					)
				);
			}
		}

		// Rows that name a file first (exports, XLIFF imports): only a row this call deleted has its file removed; a row
		// changed since the read stays, with its file.
		$pruned = [
			'complete' => 0,
			'canceled' => 0,
			'failed'   => 0,
		];

		// A retention of 0 keeps that status until deleted.
		$kept = static fn( string $status ): bool => 0 === $cutoffs[ 'failed' === $status ? 'failed' : 'history' ];

		foreach ( array_keys( $pruned ) as $status ) {
			if ( ! $kept( $status ) ) {
				$pruned[ $status ] = self::gc_file_jobs( [ $status ], 'failed' === $status ? $failed_mysql : $history_mysql );
			} else {
				// 0 keeps the row, not its file (site data): as core's wp_privacy_delete_old_export_files().
				self::gc_kept_files( $status, $now - ( 'failed' === $status ? self::FAILED_TTL : self::HISTORY_TTL ) );
			}
		}

		// Terminal-row pruning in batches of ids from a range on the (status, updated_at) index, so a long history never
		// makes one huge DELETE; past GC_BATCHES batches the rest waits for the next GC. File owners go only through
		// gc_file_jobs() (a row whose read failed, or past its 500, waits for the next GC with its file). One status per
		// pass, for `perflocale/jobs/pruned`'s counts.
		foreach ( array_keys( $pruned ) as $status ) {
			if ( $kept( $status ) ) {
				continue;
			}

			$in     = self::terminal_in( [ $status ] );
			$cutoff = 'failed' === $status ? $failed_mysql : $history_mysql;

			for ( $batch = 0; $batch < self::GC_BATCHES; $batch++ ) {
				$ids = self::gc_batch_ids( $table, $status, $cutoff );

				if ( [] === $ids || self::last_read_failed() ) {
					break;
				}

				// The same conditions again: a row changed since the read stays.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $table is Schema::table('jobs'), bound via %i; $in is terminal_in()'s fixed literals; $ids_in one %d per id.
				$ids_in             = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$pruned[ $status ] += (int) $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i
					 WHERE id IN ({$ids_in}) AND status IN ({$in}) AND updated_at < %s AND type NOT IN (%s, %s)",
						$table,
						...array_merge( $ids, [ $cutoff, 'data_export', 'xliff_import' ] )
					)
				);
				// phpcs:enable

				if ( count( $ids ) < self::GC_BATCH ) {
					break;
				}
			}
		}

		$removed = array_sum( $pruned );

		if ( $removed > 0 ) {
			/**
			 * Fires once per daily GC that deleted finished job rows.
			 *
			 * @hook perflocale/jobs/pruned
			 * @since 1.0.8.3
			 * @param array $counts  Rows deleted: `complete`, `canceled` and `failed` (int).
			 * @param array $cutoffs Unix times rows were last updated before: `history` (complete and canceled), `failed`;
			 *                       0 when that status is kept until deleted.
			 */
			do_action( 'perflocale/jobs/pruned', $pruned, $cutoffs );
		}

		// Stale lock sweep - keeps wp_options clean of dead JobLock rows.
		self::sweep_expired_locks();

		\PerfLocale\Background\BackgroundEvents::record_run( 'perflocale_jobs_gc', $started );

		return $removed;
	}

	/**
	 * One GC batch of ids of $status rows (not exports or XLIFF imports) last updated before $cutoff.
	 *
	 * @param string $table  Schema::table('jobs').
	 * @param string $status A terminal status.
	 * @param string $cutoff MySQL datetime.
	 * @return int[]
	 */
	private static function gc_batch_ids( string $table, string $status, string $cutoff ): array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via %i.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE status IN (%s) AND updated_at < %s AND type NOT IN (%s, %s) LIMIT %d',
				$table,
				$status,
				$cutoff,
				'data_export',
				'xliff_import',
				self::GC_BATCH
			)
		);

		return array_values( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
	}

	/**
	 * Delete finished export and XLIFF import jobs older than the cutoff, with their files: at most 500 per call; the
	 * rest wait for the next GC (gc()'s bulk prune skips these types).
	 *
	 * @param string[] $statuses Terminal statuses.
	 * @param string   $cutoff   GMT datetime; rows last updated before it are deleted.
	 * @return int Rows deleted.
	 */
	private static function gc_file_jobs( array $statuses, string $cutoff ): int {
		global $wpdb;
		$table = Schema::table( 'jobs' );
		$in    = self::terminal_in( $statuses );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is Schema::table('jobs'), bound via %i; $in is terminal_in()'s fixed literals.
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i
			 WHERE type IN (%s, %s) AND status IN ({$in}) AND updated_at < %s
			 LIMIT 500",
				$table,
				'data_export',
				'xliff_import',
				$cutoff
			)
		);
		// phpcs:enable

		$removed = 0;

		foreach ( $ids as $uuid ) {
			$uuid  = (string) $uuid;
			$state = self::is_safe_id( $uuid ) ? self::get_fresh( $uuid ) : null;

			if ( ! is_array( $state ) ) {
				continue;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is Schema::table('jobs'), bound via %i; $in is terminal_in()'s fixed literals.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i
				 WHERE uuid = %s AND status IN ({$in}) AND updated_at < %s",
					$table,
					$uuid,
					$cutoff
				)
			);
			// phpcs:enable

			if ( 1 !== (int) $deleted ) {
				continue;
			}

			++$removed;

			// A failed XLIFF import keeps its staged file for Retry until its job goes.
			$file = is_array( $state['args'] ?? null ) ? ( $state['args']['file'] ?? null ) : null;

			if ( 'xliff_import' === ( $state['type'] ?? '' ) && is_string( $file ) ) {
				Jobs\XliffImportJob::discard( $file );
			} else {
				self::delete_owned_artifact( $uuid, $state );
			}
		}

		return $removed;
	}

	/**
	 * Delete the files of kept (retention 0) export and XLIFF import rows of $status last updated before $cutoff,
	 * keeping the rows: at most 500 per call, within KEPT_FILES_WINDOW. Each row is read again first: a row changed
	 * since (a Retry) keeps its file.
	 *
	 * @param string $status A terminal status.
	 * @param int    $cutoff Unix time.
	 * @return void
	 */
	private static function gc_kept_files( string $status, int $cutoff ): void {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via %i.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT uuid FROM %i WHERE type IN (%s, %s) AND status = %s AND updated_at < %s AND updated_at >= %s LIMIT 500',
				Schema::table( 'jobs' ),
				'data_export',
				'xliff_import',
				$status,
				gmdate( 'Y-m-d H:i:s', $cutoff ),
				gmdate( 'Y-m-d H:i:s', $cutoff - self::KEPT_FILES_WINDOW )
			)
		);

		// Under the job's control lock, as a Retry: one is never accepted between the read and the delete. Busy: the next day's.
		foreach ( \PerfLocale\Util\Scalar::strings( $ids ) as $uuid ) {
			self::control( $uuid, static fn(): bool => self::drop_kept_file( $uuid, $status, $cutoff ) );
		}
	}

	/**
	 * Delete a kept row's file while the row, read now, is still $status and older than $cutoff (control() held).
	 *
	 * @param string $uuid   Job uuid.
	 * @param string $status Terminal status.
	 * @param int    $cutoff Unix time.
	 * @return bool Whether the file was the row's to delete.
	 */
	private static function drop_kept_file( string $uuid, string $status, int $cutoff ): bool {
		$state   = self::get_fresh( $uuid );
		$updated = is_array( $state ) ? \PerfLocale\Util\Scalar::int( $state['updated_at'] ?? 0 ) : 0;

		// An unreadable time keeps the file.
		if ( ! is_array( $state ) || $status !== ( $state['status'] ?? null ) || $updated <= 0 || $updated >= $cutoff ) {
			return false;
		}

		$file = is_array( $state['args'] ?? null ) ? ( $state['args']['file'] ?? null ) : null;

		if ( 'xliff_import' === ( $state['type'] ?? '' ) && is_string( $file ) ) {
			Jobs\XliffImportJob::discard( $file );
		} else {
			self::delete_owned_artifact( $uuid, $state );
		}

		return true;
	}

	/**
	 * SQL list of the given terminal statuses; any other value is dropped.
	 *
	 * @param string[] $statuses Statuses.
	 * @return string
	 */
	private static function terminal_in( array $statuses ): string {
		$known = array_values( array_intersect( $statuses, [ 'complete', 'canceled', 'failed' ] ) );

		return [] === $known ? "''" : "'" . implode( "', '", $known ) . "'";
	}

	/**
	 * Switch into the target blog and run a recurring callback (Bootstrap's `gc` and `watchdog` actions).
	 *
	 * @param int      $target_blog Target blog id (0 = current blog).
	 * @param callable $callback    Handler.
	 * @return mixed
	 */
	public static function run_recurring_for_blog( int $target_blog, callable $callback ) {
		$switched = false;
		if ( $target_blog > 0
			&& function_exists( 'is_multisite' ) && is_multisite()
			&& function_exists( 'get_current_blog_id' ) && $target_blog !== (int) get_current_blog_id()
		) {
			switch_to_blog( $target_blog );
			$switched = true;
		}

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Hourly watchdog: the GC's stuck-job pass 24 times a day, so dead workers do not look running until midnight.
	 *
	 * @return int Number of jobs surfaced as failed.
	 */
	public static function watchdog(): int {
		if ( \PerfLocale\Plugin::is_uninstalling() ) {
			return 0;
		}

		$started = microtime( true );

		global $wpdb;
		$table = Schema::table( 'jobs' );

		$now          = time();
		$stuck_cutoff = $now - (int) apply_filters( 'perflocale/jobs/stuck_timeout_seconds', self::STUCK_TIMEOUT );
		$stuck_mysql  = gmdate( 'Y-m-d H:i:s', $stuck_cutoff );

		self::reschedule_idle_queued( $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i
			 WHERE status IN ('queued', 'running') AND updated_at < %s
			 LIMIT 500",
				$table,
				$stuck_mysql
			)
		);

		$surfaced = 0;
		foreach ( $ids as $uuid ) {
			$uuid = (string) $uuid;

			$state = self::get( $uuid );
			if ( ! $state ) {
				continue;
			}
			if ( in_array( (string) ( $state['status'] ?? '' ), self::TERMINAL_STATUSES, true ) ) {
				continue;
			}

			// A job that resumes after a kill is requeued by the pass below, not failed here.
			if ( 'running' === ( $state['status'] ?? null ) && self::resumes( $state ) ) {
				continue;
			}

			$updated = (int) ( $state['updated_at'] ?? 0 );
			$stale_h = (int) ceil( ( $now - $updated ) / HOUR_IN_SECONDS );

			$stalled = sprintf(
				/* translators: %d is hours since last status update. */
				__( '[watchdog] Worker stalled (no status update in %d hours). Job was force-failed by hourly watchdog.', 'perflocale' ),
				$stale_h
			);

			if ( ! self::fail_stuck( $uuid, $state, $stuck_mysql, $stalled ) ) {
				continue;
			}

			++$surfaced;

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-mode-gated diagnostic.
				error_log(
					sprintf(
						'[PerfLocale] hourly watchdog force-failed stuck job %s (%dh stale)',
						$uuid,
						$stale_h
					)
				);
			}
		}

		// Running jobs whose worker is gone (worker_gone()): found within an hour of their lock expiring, not
		// STUCK_TIMEOUT.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$running = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i
			 WHERE status = 'running' AND updated_at <= %s
			 LIMIT 500",
				$table,
				gmdate( 'Y-m-d H:i:s', $now - self::WORKER_GONE_GRACE )
			)
		);

		foreach ( $running as $uuid ) {
			if ( self::fail_if_worker_gone( (string) $uuid ) ) {
				++$surfaced;
			}
		}

		\PerfLocale\Background\BackgroundEvents::record_run( 'perflocale_jobs_watchdog', $started );

		return $surfaced;
	}

	/**
	 * Schedule again each queued job idle past WORKER_GONE_GRACE with no worker event (killed between its row and
	 * its event, or a lost cron write). At most REQUEUE_MAX times per job; then the stuck rule applies.
	 *
	 * @param int $now Unix time.
	 * @return void
	 */
	private static function reschedule_idle_queued( int $now ): void {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i
			 WHERE status = 'queued' AND updated_at <= %s
			 LIMIT 500",
				Schema::table( 'jobs' ),
				gmdate( 'Y-m-d H:i:s', $now - self::WORKER_GONE_GRACE )
			)
		);

		foreach ( $ids as $uuid ) {
			$state  = is_string( $uuid ) ? self::get( $uuid ) : null;
			$job_id = is_string( $state['id'] ?? null ) ? $state['id'] : '';
			$hook   = is_string( $state['hook'] ?? null ) ? $state['hook'] : '';
			$log    = is_array( $state['log'] ?? null ) ? $state['log'] : [];
			$result = is_array( $state['result'] ?? null ) ? $state['result'] : [];
			$count  = max( count( array_keys( array_column( $log, 'k' ), 'rescheduled', true ) ), is_int( $result[ self::REQUEUES_KEY ] ?? null ) ? $result[ self::REQUEUES_KEY ] : 0 );

			if ( '' === $job_id || '' === $hook || 'queued' !== ( $state['status'] ?? null ) || $count >= self::REQUEUE_MAX ) {
				continue;
			}

			try {
				if ( JobRunnerFactory::for_engine( is_string( $state['engine'] ?? null ) ? $state['engine'] : '' )->is_scheduled( $job_id ) ) {
					continue;
				}

				if ( ! self::take_requeue( $job_id, $result, $count + 1, is_int( $state['version'] ?? null ) ? $state['version'] : -1 ) ) {
					continue;
				}

				$args   = is_array( $state['args'] ?? null ) ? JobResume::keyed( $state['args'] ) : [];
				$runner = JobRunnerFactory::pick();
				$runner->schedule( $now, $hook, WorkerRegistry::with_blog_sentinel( $args, is_int( $state['blog_id'] ?? null ) ? $state['blog_id'] : 0 ), $job_id );
				self::set_engine( $job_id, $runner->get_engine_name() );
			} catch ( \Throwable $e ) {
				continue;
			}

			self::append_log( $job_id, __( 'This queued job had no worker event; it was scheduled again.', 'perflocale' ), 'rescheduled' );
		}
	}

	/**
	 * Store a queued row's reschedule count before its event is written: false when another process changed the row
	 * since it was read (a second watchdog took this reschedule). A count that would push the result over the cap is
	 * not stored (the log count still applies), never truncating a checkpoint.
	 *
	 * @param string       $job_id  UUID.
	 * @param array<mixed> $result  The row's result as read.
	 * @param int          $count   The new count.
	 * @param int          $version The row's version as read.
	 * @return bool Whether this process may schedule the job.
	 */
	private static function take_requeue( string $job_id, array $result, int $count, int $version ): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$result[ self::REQUEUES_KEY ] = $count;
		$json                         = wp_json_encode( $result );

		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_RESULT_BYTES ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$affected = $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i
			 SET result = %s,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s AND status = 'queued' AND version = %d",
				Schema::table( 'jobs' ),
				$json,
				current_time( 'mysql', true ),
				$job_id,
				$version
			)
		);

		return 1 === $affected;
	}

	/**
	 * Update the engine recorded on a job row.
	 *
	 * @param string $job_id UUID.
	 * @param string $engine 'wp_cron' | 'action_scheduler'.
	 * @return void
	 */
	public static function set_engine( string $job_id, string $engine ): void {
		if ( ! self::is_safe_id( $job_id ) ) {
			return;
		}
		if ( ! in_array( $engine, [ 'wp_cron', 'action_scheduler' ], true ) ) {
			return;
		}

		global $wpdb;
		$table = Schema::table( 'jobs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
			 SET engine = %s,
			     updated_at = %s,
			     version = version + 1
			 WHERE uuid = %s',
				$table,
				$engine,
				current_time( 'mysql', true ),
				$job_id
			)
		);
	}

	/**
	 * Job-id shape check, for the option-keyed code (JobLock keys per-job locks by UUID in `wp_options`) against
	 * malformed REST ids.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public static function is_safe_id( string $job_id ): bool {
		return (bool) preg_match( '/^[a-z0-9-]{8,64}$/', $job_id );
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	/**
	 * A raw row in the consumers' shape: `id` (the UUID), timestamps as Unix seconds, `args`, `result` and `log`
	 * decoded, `error` a string.
	 *
	 * @param array<string, mixed> $row Raw row from the DB.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$datetime_to_ts = static function ( $v ): int {
			if ( $v === null || $v === '' || $v === '0000-00-00 00:00:00' ) {
				return 0;
			}
			// DATETIME columns store UTC (written with gmdate() / current_time( 'mysql', true )).
			$ts = strtotime( (string) $v . ' UTC' );
			return $ts === false ? 0 : (int) $ts;
		};
		$args = $row['args'] ?? null;
		$args = is_string( $args ) ? json_decode( $args, true ) : $args;

		return [
			'id'           => (string) ( $row['uuid'] ?? '' ),
			'type'         => (string) ( $row['type'] ?? '' ),
			'hook'         => (string) ( $row['hook'] ?? '' ),
			'engine'       => (string) ( $row['engine'] ?? 'wp_cron' ),
			'status'       => (string) ( $row['status'] ?? 'queued' ),
			'progress'     => (int) ( $row['progress'] ?? 0 ),
			'total'        => (int) ( $row['total'] ?? 0 ),
			'processed'    => (int) ( $row['processed'] ?? 0 ),
			'attempts'     => (int) ( $row['attempts'] ?? 0 ),
			'created_by'   => (int) ( $row['created_by'] ?? 0 ),
			'blog_id'      => (int) ( $row['blog_id'] ?? 0 ),
			'version'      => (int) ( $row['version'] ?? 0 ),
			'created_at'   => $datetime_to_ts( $row['created_at'] ?? null ),
			'started_at'   => $datetime_to_ts( $row['started_at'] ?? null ),
			'completed_at' => $datetime_to_ts( $row['completed_at'] ?? null ),
			'updated_at'   => $datetime_to_ts( $row['updated_at'] ?? null ),
			'args'         => is_array( $args ) ? $args : [],
			'result'       => self::decode_json_array( $row['result'] ?? '[]' ),
			'error'        => (string) ( $row['error'] ?? '' ),
			'log'          => self::decode_json_array( $row['log'] ?? '[]' ),
		] + ( is_array( $args ) ? [] : [ 'args_unreadable' => true ] );
	}

	/**
	 * Decode a stored JSON column, returning an empty array on failure.
	 *
	 * @param mixed $value
	 * @return array<int|string, mixed>
	 */
	private static function decode_json_array( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Delete expired JobLock option rows. A per-job lock row stays while its job is running: worker_gone() reads it to
	 * tell a killed worker from a live one (the watchdog or the bridge fails the job, the next sweep the row). Type
	 * locks are swept whatever their jobs' state.
	 *
	 * @return int Number of stale locks removed.
	 */
	private static function sweep_expired_locks(): int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		$now    = time();
		$pruned = 0;

		foreach ( [ JobLock::PREFIX, JobLock::TYPE_PREFIX ] as $prefix ) {
			// Every row that is not a live lock: an expired `<expiry>|<token>` row or a malformed one (a bare CAST
			// would skip it forever and block that lock name), as Lock::reap_expired(). `\\\\` here is MySQL `\\`,
			// REGEXP `\`.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table is $wpdb->options (WP core); LIKE value bound via prepare() below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options}
					 WHERE option_name LIKE %s
					 AND NOT (
						option_value REGEXP '^[0-9]+\\\\|'
						AND CAST(CASE WHEN INSTR(option_value, '|') > 0 THEN SUBSTR(option_value, 1, INSTR(option_value, '|') - 1) ELSE option_value END AS UNSIGNED) >= %d
					 )",
					$wpdb->esc_like( $prefix ) . '%',
					$now
				),
				ARRAY_A
			);

			$names = array_map( static fn( $r ) => (string) $r['option_name'], (array) $rows );

			if ( empty( $names ) ) {
				continue;
			}

			if ( JobLock::PREFIX === $prefix ) {
				// Keep the lock rows of running jobs; when they cannot be read, no per-job row is swept.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table is Schema::table('jobs'), class-controlled, and bound via the %i identifier placeholder.
				$running = $wpdb->get_col(
					$wpdb->prepare( 'SELECT uuid FROM %i WHERE status = %s', Schema::table( 'jobs' ), 'running' )
				);

				if ( self::last_read_failed() ) {
					continue;
				}

				$keep  = array_map( static fn( string $uuid ): string => JobLock::PREFIX . $uuid, array_filter( $running, 'is_string' ) );
				$names = array_values( array_diff( $names, $keep ) );

				if ( empty( $names ) ) {
					continue;
				}
			}

			$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );

			// The DELETE re-asserts the SELECT's predicate against the same $now: a lease refreshed or reclaimed in
			// between has a later expiry and stays, so a live lock is never deleted and $pruned counts what was.
			$sql = "DELETE FROM {$wpdb->options}
					 WHERE option_name IN ({$placeholders})
					 AND NOT (
						option_value REGEXP '^[0-9]+\\\\|'
						AND CAST(CASE WHEN INSTR(option_value, '|') > 0 THEN SUBSTR(option_value, 1, INSTR(option_value, '|') - 1) ELSE option_value END AS UNSIGNED) >= %d
					 )";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql: core's options table and one %s per name for IN().
			$deleted = $wpdb->query( $wpdb->prepare( $sql, array_merge( $names, [ $now ] ) ) );

			$pruned += (int) $deleted;

			foreach ( $names as $name ) {
				wp_cache_delete( $name, 'options' );
			}
			\PerfLocale\Database\NotOptions::unlist( $names );
		}

		return $pruned;
	}

	/**
	 * Whether the database read that just ran failed: wpdb clears last_error at every query, so a non-empty one belongs
	 * to that read.
	 *
	 * @phpstan-impure
	 * @since 1.0.8.1
	 *
	 * @return bool
	 */
	public static function last_read_failed(): bool {
		global $wpdb;

		return $wpdb instanceof \wpdb && '' !== $wpdb->last_error;
	}

	/**
	 * Run the end-of-run step of the job's type (self::$run_end).
	 *
	 * @param string                    $job_id Job id.
	 * @param array<string, mixed>|null $row    Row read before the transition (null: read it now).
	 * @return void
	 */
	private static function run_ended( string $job_id, ?array $row = null ): void {
		$row  = $row ?? self::get( $job_id );
		$type = is_array( $row ) && is_string( $row['type'] ?? null ) ? $row['type'] : '';

		if ( ! is_array( $row ) || ! isset( self::$run_end[ $type ] ) ) {
			return;
		}

		try {
			( self::$run_end[ $type ] )( $row );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: a failing step must not break the transition that called it.
			error_log( '[PerfLocale] Job ' . $job_id . ': the end-of-run step failed: ' . \PerfLocale\Util\PathRedactor::redact( $e->getMessage() ) );
		}
	}

	/**
	 * Truncate the result payload when its JSON is over MAX_RESULT_BYTES.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private static function truncate_result( array $result ): array {
		$json = wp_json_encode( $result );
		if ( $json === false || strlen( $json ) <= self::MAX_RESULT_BYTES ) {
			return $result;
		}
		return [
			'_truncated' => true,
			'_size'      => strlen( $json ),
			'_message'   => sprintf(
				/* translators: %d is a byte count. */
				__( 'Result payload exceeded %d bytes and was dropped. Inspect the job log for details.', 'perflocale' ),
				self::MAX_RESULT_BYTES
			),
		];
	}

	/**
	 * Cap error messages so a stack trace can't bloat the row; stored plain (plain()).
	 *
	 * @param string $error
	 * @return string
	 */
	private static function truncate_error( string $error ): string {
		return mb_substr( self::plain( $error ), 0, self::MAX_ERROR_BYTES );
	}

	/**
	 * A job text as plain text: exception messages come escaped from where they were thrown, and every output (Jobs
	 * screen, REST client, notice) escapes it again, so a stored entity would show as one.
	 *
	 * @param string $text Message.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return str_contains( $text, '&' ) ? wp_specialchars_decode( $text, ENT_QUOTES ) : $text;
	}

	/**
	 * A result with its messages plain (plain()): first_error, first_warning, errors and failure reasons; other values,
	 * such as kept translations, stay as they are.
	 *
	 * @param array<string, mixed> $result Result.
	 * @return array<string, mixed>
	 */
	private static function plain_result( array $result ): array {
		foreach ( [ 'first_error', 'first_warning' ] as $key ) {
			if ( is_string( $result[ $key ] ?? null ) ) {
				$result[ $key ] = self::plain( $result[ $key ] );
			}
		}

		foreach ( [ 'errors', 'failures' ] as $key ) {
			if ( ! is_array( $result[ $key ] ?? null ) ) {
				continue;
			}

			$list = $result[ $key ];

			foreach ( $list as $i => $item ) {
				if ( is_string( $item ) ) {
					$list[ $i ] = self::plain( $item );
				} elseif ( is_array( $item ) && is_string( $item['reason'] ?? null ) ) {
					$item['reason'] = self::plain( $item['reason'] );
					$list[ $i ]     = $item;
				}
			}

			$result[ $key ] = $list;
		}

		return $result;
	}
}
