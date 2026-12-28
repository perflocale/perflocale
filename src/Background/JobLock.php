<?php
/**
 * Per-job and per-type locks: an atomic INSERT IGNORE plus a compare-and-set reclaim.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

use PerfLocale\Database\NotOptions;
use PerfLocale\Database\Readback;
use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps two workers from running the same job (or, per type, the same job type) at once, under both runners.
 *
 * Value `"<expiry>|<token>"` in a non-autoloaded option; never add_option(), which is not race-safe here.
 * Design: docs-ai/11-code-rationale.md, "JobLock: atomic acquire and lost leases".
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class JobLock {

	/**
	 * Option name prefix of a job lock (+ job id).
	 */
	public const PREFIX = 'perflocale_job_lock_';

	/**
	 * Option name prefix of a type lock (one job of a type at a time); apart from PREFIX so the two never collide.
	 */
	public const TYPE_PREFIX = 'perflocale_type_lock_';

	/**
	 * Default lock TTL (30 minutes). Too low lets a live but blocked worker lose its lock to a second one; a longer
	 * blocking job overrides AbstractJob::get_lock_ttl() or calls refresh().
	 */
	public const DEFAULT_TTL = 1800;

	/**
	 * Seconds a WP-CLI hold on a job lasts without a refresh (hold_cli_lane()).
	 *
	 * @since 1.0.7.5
	 */
	public const CLI_LANE_TTL = 300;

	/**
	 * Name part of a WP-CLI hold after PREFIX; no job uuid starts with it (l and i are not hex).
	 */
	private const CLI_LANE = 'cli-';

	/**
	 * Separator between expiry and token in the stored value.
	 */
	private const DELIMITER = '|';

	/**
	 * Lock key (namespaced by blog id) => the exact value this process wrote at acquire: the compare value of
	 * release() and refresh(), so a late holder never clobbers a takeover.
	 *
	 * @var array<string, string>
	 */
	private static array $owned = [];

	/**
	 * Keys whose lease this process held and provably lost; keeps refresh() and release() off the ownerless paths,
	 * which would overwrite or delete the new owner's lease. Cleared by cas_acquire() and release().
	 *
	 * @var array<string, true>
	 */
	private static array $lost = [];

	/**
	 * Why this process's last acquire failed: 'holder' (another holder's row read back, no write error), 'gone' (no
	 * row read back, no write error: a holder released it meanwhile) or 'error' (a write or the read-back failed).
	 *
	 * @var string
	 */
	private static string $refusal = 'error';

	/**
	 * The blog-namespaced key of the $owned map.
	 *
	 * @param string $key Lock option name (already prefixed).
	 * @return string
	 */
	private static function owned_key( string $key ): string {
		return ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . ':' . $key;
	}

	/**
	 * Acquire the job's lock: INSERT IGNORE, else take an expired row with one conditional UPDATE (cas_acquire()).
	 *
	 * @param string $job_id Job identifier (must match {@see JobState::is_safe_id()}).
	 * @param int    $ttl    Seconds before the lock auto-expires. Default DEFAULT_TTL.
	 * @return bool True if the lock was acquired; false if another holder owns it.
	 */
	public static function acquire( string $job_id, int $ttl = self::DEFAULT_TTL ): bool {
		if ( ! JobState::is_safe_id( $job_id ) ) {
			return false;
		}

		$key     = self::PREFIX . $job_id;
		$expires = time() + max( 30, $ttl );

		return self::cas_acquire( $key, $expires );
	}

	/**
	 * Extend the lock of a long-running worker, keeping its token. False when this request does not hold it (lost to a
	 * takeover, lapsed, or never acquired here): the caller must stop acting as its owner and write nothing more.
	 *
	 * @param string $job_id Job identifier.
	 * @param int    $ttl    New TTL window from now.
	 * @return bool
	 */
	public static function refresh( string $job_id, int $ttl = self::DEFAULT_TTL ): bool {
		if ( ! JobState::is_safe_id( $job_id ) ) {
			return false;
		}

		$key         = self::PREFIX . $job_id;
		$owned_key   = self::owned_key( $key );
		$owned_value = self::$owned[ $owned_key ] ?? null;
		$wpdb        = $GLOBALS['wpdb'] ?? null;

		// Not acquired in this request: nothing to compare, so no write could be proven ours (an overwrite could take a live lease).
		if ( $owned_value === null || ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// Keep the token and update only while the stored value is ours.
		$token       = self::parse_token( $owned_value );
		$new_expires = time() + max( 30, $ttl );
		$new_value   = self::format_value( $new_expires, $token );

		$sql = $wpdb->prepare(
			"UPDATE {$wpdb->options}
				 SET option_value = %s
				 WHERE option_name = %s
				 AND option_value = %s",
			$new_value,
			$key,
			$owned_value
		);

		// 0 affected rows is also an UPDATE to identical bytes (refresh in the acquire's second, equal TTL): settle() reads
		// it back, or release() would stop matching and the lock would leak for its TTL.
		if ( self::settle( $wpdb, $key, $new_value, $new_expires, $sql, self::write( $wpdb, $sql ) )['held'] ) {
			self::$owned[ $owned_key ] = $new_value;
			return true;
		}

		// Lost: error_log only. The job row may be the new owner's now, so nothing is written to it.
		if ( function_exists( 'error_log' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on lock-loss path.
			error_log( '[perflocale][job-lock] refresh() lost ownership of ' . $key . ' (another worker took over after TTL expiry)' );
		}

		unset( self::$owned[ $owned_key ] );
		// Lost, not merely absent: keeps the next refresh() and the finally release() off the new owner's lease.
		self::$lost[ $owned_key ] = true;

		return false;
	}

	/**
	 * A lock row's value read past the options cache (lock rows are written with raw SQL).
	 *
	 * @param string $key Full option name (already prefixed).
	 * @return string|false|null Stored value, null when the row is gone, false when it could not be read.
	 */
	private static function current_value( string $key ): string|false|null {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$rows = Readback::select( $wpdb, self::read_sql( $wpdb, $key ) );

		if ( null === $rows || count( $rows ) > 1 ) {
			return false;
		}

		$value = $rows[0]['option_value'] ?? null;

		return [] === $rows ? null : ( is_string( $value ) ? $value : false );
	}

	/**
	 * The lock row's read.
	 *
	 * @param \wpdb  $wpdb Database.
	 * @param string $key  Full option name.
	 * @return string|null
	 */
	private static function read_sql( \wpdb $wpdb, string $key ): ?string {
		$sql = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key );

		return is_string( $sql ) ? $sql : null;
	}

	/**
	 * Run one guarded lock write.
	 *
	 * @param \wpdb       $wpdb Database.
	 * @param string|null $sql  What prepare() returned, passed on as is.
	 * @return int|bool|null What wpdb::query() returned; null when prepare() refused it.
	 */
	private static function write( \wpdb $wpdb, $sql ): int|bool|null {
		if ( null === $sql || '' === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller.
		return $wpdb->query( $sql );
	}

	/**
	 * Whether a lock write of $value holds: the cache is dropped first (the one step that may block), then its own
	 * answer, else one read-back, judged by the clock after both (a resent write counts 0 rows, as does an UPDATE to
	 * identical bytes). A value of ours that lapsed before the verdict is deleted again (CAS on our value).
	 *
	 * @param \wpdb         $wpdb    Database.
	 * @param string        $key     Full option name.
	 * @param string        $value   Value this call wrote.
	 * @param int           $expires Its expiry.
	 * @param mixed         $sql     The write as prepared.
	 * @param int|bool|null $rows    The write's answer.
	 * @return array{held: bool, reason: string, row: array<string, mixed>|null, read_at: int}
	 */
	private static function settle( \wpdb $wpdb, string $key, string $value, int $expires, $sql, int|bool|null $rows ): array {
		self::forget_cached( $key );

		$proof = Readback::written( $wpdb, is_string( $sql ) ? $sql : null, $rows, $expires );

		if ( 'unknown' === $proof['reason'] ) {
			$proof = Readback::row(
				$wpdb,
				self::read_sql( $wpdb, $key ),
				static fn( array $row ): bool => ( $row['option_value'] ?? null ) === $value,
				static fn( array $row ): int => self::parse_expiry( is_string( $row['option_value'] ?? null ) ? $row['option_value'] : '' )
			);
		}

		if ( 'expired' === $proof['reason'] ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's own table name.
			self::write( $wpdb, $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $value ) );
			self::forget_cached( $key );
		}

		return $proof;
	}

	/**
	 * Release the lock (call it in a finally block). The DELETE matches only the value written at acquire, so a
	 * takeover's lock survives.
	 *
	 * @param string $job_id Job identifier.
	 * @return void
	 */
	public static function release( string $job_id ): void {
		if ( ! JobState::is_safe_id( $job_id ) ) {
			return;
		}

		$key         = self::PREFIX . $job_id;
		$owned_key   = self::owned_key( $key );
		$owned_value = self::$owned[ $owned_key ] ?? null;
		$was_lost    = isset( self::$lost[ $owned_key ] );
		unset( self::$owned[ $owned_key ], self::$lost[ $owned_key ] );

		if ( $owned_value === null && $was_lost ) {
			// Held, lost to a takeover, and unwinding through the worker's finally: the row is another worker's live lease.
			// An operator cancel never recorded a loss and still takes the forced path.
			return;
		}

		// A cancel from another request (REST, CLI) has no owned value; the key names this job only, so deleting it is
		// safe. release_type() never forces: its key is shared by the type.
		self::release_key( $key, $owned_value, true );
	}

	/**
	 * Whether a live lock exists for the job (read only).
	 *
	 * @param string $job_id Job identifier.
	 * @return bool
	 */
	public static function is_held( string $job_id ): bool {
		return self::expires_at( $job_id ) > time();
	}

	/**
	 * Whether the job's lock is held and unexpired, read past the options cache.
	 *
	 * @param string $job_id Job identifier.
	 * @return bool
	 */
	public static function is_held_now( string $job_id ): bool {
		if ( ! JobState::is_safe_id( $job_id ) ) {
			return false;
		}

		$value = self::current_value( self::PREFIX . $job_id );

		// An unread row is held: the callers then leave the job alone (rule A).
		return false === $value || self::parse_expiry( (string) $value ) > time();
	}

	/**
	 * Whether a job of the type runs now, read past the options cache; an unread row is held.
	 *
	 * @since 1.0.8.3
	 * @param string $type Job type slug.
	 * @return bool
	 */
	public static function type_held_now( string $type ): bool {
		$value = self::current_value( self::TYPE_PREFIX . self::sanitize_type( $type ) );

		return false === $value || self::parse_expiry( (string) $value ) > time();
	}

	/**
	 * When the job's lock expires (or expired); read only.
	 *
	 * @param string $job_id Job identifier.
	 * @return int Expiry timestamp, or 0 when there is no lock or its value
	 *             cannot be parsed.
	 */
	public static function expires_at( string $job_id ): int {
		if ( ! JobState::is_safe_id( $job_id ) ) {
			return 0;
		}

		return self::parse_expiry( (string) get_option( self::PREFIX . $job_id, '' ) );
	}

	/**
	 * Acquire the type lock so one job of $type runs at a time (WorkerRunner re-queues the others with a backoff).
	 * Its TTL should be at least the job lock's.
	 *
	 * @param string $type Job type slug (sanitize_key sanitized; only
	 *                     `[a-z0-9_-]` is expected from registered types).
	 * @param int    $ttl  Seconds before the lock auto-expires.
	 * @return bool True if the lock was acquired; false if another holder owns it.
	 */
	public static function acquire_type( string $type, int $ttl = self::DEFAULT_TTL ): bool {
		$type = self::sanitize_type( $type );

		if ( $type === '' ) {
			return false;
		}

		$key     = self::TYPE_PREFIX . $type;
		$expires = time() + max( 30, $ttl );

		return self::cas_acquire( $key, $expires );
	}

	/**
	 * Acquire with INSERT IGNORE, else reclaim an expired row with one conditional UPDATE (one racer wins); the
	 * reclaim also drops the cached copy, as raw SQL bypasses the options API.
	 *
	 * @param string $key     Full option name (already prefixed).
	 * @param int    $expires Unix expiry timestamp.
	 * @return bool True when this process holds the lock.
	 */
	private static function cas_acquire( string $key, int $expires ): bool {
		$value = self::format_value( $expires, self::generate_token() );

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// Raw INSERT IGNORE, atomic through the UNIQUE option_name key; add_option() reports success to every racer.
		$insert = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $key, $value, 'no' );
		$rows   = self::write( $wpdb, $insert );
		// Captured right after the write: the read-back resets last_error.
		$failed = false === $rows && '' !== $wpdb->last_error;
		$proof  = self::settle( $wpdb, $key, $value, $expires, $insert, $rows );

		if ( 'other_owner' === $proof['reason'] ) {
			// Take the row once its stored expiry is reached (<=, as the read-back calls a lease at its expiry expired);
			// INSTR()/SUBSTR() so SQLite reclaims too.
			$reclaim = $wpdb->prepare(
				"UPDATE {$wpdb->options}
				 SET option_value = %s
				 WHERE option_name = %s
				 AND CAST(CASE WHEN INSTR(option_value, '|') > 0 THEN SUBSTR(option_value, 1, INSTR(option_value, '|') - 1) ELSE option_value END AS UNSIGNED) <= %d",
				$value,
				$key,
				time()
			);
			$rows    = self::write( $wpdb, $reclaim );
			$failed  = $failed || ( false === $rows && '' !== $wpdb->last_error );
			$proof   = self::settle( $wpdb, $key, $value, $expires, $reclaim, $rows );
		}

		if ( ! $proof['held'] ) {
			// A holder only while its row is live at the read; an expired lease (a foreign one, or this call's own after a
			// slow write) and a row gone are a handoff.
			$foreign_live  = 'other_owner' === $proof['reason'] && self::parse_expiry( is_string( $proof['row']['option_value'] ?? null ) ? $proof['row']['option_value'] : '' ) > $proof['read_at'];
			self::$refusal = match ( true ) {
				$failed                                                       => 'error',
				$foreign_live                                                 => 'holder',
				in_array( $proof['reason'], [ 'other_owner', 'no_row', 'expired' ], true ) => 'gone',
				default                                                       => 'error',
			};

			return false;
		}

		// Only assignments between the verdict and the return (the cache was dropped before the verdict).
		self::$owned[ self::owned_key( $key ) ] = $value;
		// A fresh acquire or reclaim ends any recorded loss.
		unset( self::$lost[ self::owned_key( $key ) ] );
		return true;
	}

	/**
	 * Extend the type lock, keeping its token; called with the job's real TTL after the job is built, then from the
	 * progress callback, or a long job's type lock expires and a second job of the type runs.
	 *
	 * @param string $type Job type slug.
	 * @param int    $ttl  New TTL in seconds.
	 * @return bool False when the lock is gone or another holder has it (this
	 *              process lost it); true when this process still holds it.
	 */
	public static function refresh_type( string $type, int $ttl = self::DEFAULT_TTL ): bool {
		$type = self::sanitize_type( $type );

		if ( $type === '' ) {
			return false;
		}

		$key         = self::TYPE_PREFIX . $type;
		$owned_key   = self::owned_key( $key );
		$owned_value = self::$owned[ $owned_key ] ?? null;

		// Lost, or not acquired in this request: nothing to compare, so no write could be proven ours.
		if ( $owned_value === null ) {
			return false;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$token       = self::parse_token( $owned_value );
		$new_expires = time() + max( 30, $ttl );
		$new_value   = self::format_value( $new_expires, $token );
		$sql         = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $key, $owned_value );

		// 0 affected can be an identical-bytes UPDATE (acquire_type then refresh_type in one second, equal TTLs): settle()
		// reads it back, or the type lock leaks and defers every job of the type as busy.
		if ( self::settle( $wpdb, $key, $new_value, $new_expires, $sql, self::write( $wpdb, $sql ) )['held'] ) {
			self::$owned[ $owned_key ] = $new_value;
			return true;
		}

		// Lost: forget it and mark it lost so the ownerless overwrite stays off for this key.
		unset( self::$owned[ $owned_key ] );
		self::$lost[ $owned_key ] = true;

		return false;
	}

	/**
	 * Why the last acquire that failed in this process failed: 'holder' (another holder's row, read back after writes
	 * that raised no error), 'gone' (no row read back: released meanwhile) or 'error' (a write or the read-back failed).
	 *
	 * @since 1.0.8.3
	 *
	 * @return string
	 */
	public static function last_refusal(): string {
		return self::$refusal;
	}

	/**
	 * This process's option name and value of a type lock it holds, so a write can be fenced on the lock still holding
	 * exactly that value (a takeover after expiry changes it); null when not held here.
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $type Job type slug.
	 * @return array{0: string, 1: string}|null
	 */
	public static function type_fence( string $type ): ?array {
		$type = self::sanitize_type( $type );
		$key  = self::TYPE_PREFIX . $type;
		$held = '' === $type ? null : ( self::$owned[ self::owned_key( $key ) ] ?? null );

		return null === $held ? null : [ $key, $held ];
	}

	/**
	 * type_fence() for the job's own lock. The lock and not `attempts`: a slice that continues a running row keeps its attempts.
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $job_id Job identifier.
	 * @return array{0: string, 1: string}|null
	 */
	public static function job_fence( string $job_id ): ?array {
		$key  = self::PREFIX . $job_id;
		$held = self::$owned[ self::owned_key( $key ) ] ?? null;

		return null === $held ? null : [ $key, $held ];
	}

	/**
	 * Whether the job's lock still holds this process's value, read from the table; false when unread or never held here.
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $job_id Job identifier.
	 * @return bool
	 */
	public static function owns( string $job_id ): bool {
		$held = self::job_fence( $job_id );

		return null !== $held && self::current_value( $held[0] ) === $held[1];
	}

	/**
	 * Release the type lock (call it in a finally block).
	 *
	 * @param string $type
	 * @return void
	 */
	public static function release_type( string $type ): void {
		$type = self::sanitize_type( $type );

		if ( $type === '' ) {
			return;
		}

		$key         = self::TYPE_PREFIX . $type;
		$owned_key   = self::owned_key( $key );
		$owned_value = self::$owned[ $owned_key ] ?? null;
		unset( self::$owned[ $owned_key ] );

		self::release_key( $key, $owned_value );
	}

	/**
	 * Take or extend this process's WP-CLI hold on a job (`wp perflocale jobs run`); false while another process holds it.
	 *
	 * Workers that do not hold it leave the job alone (WorkerRunner), so a dead WP-CLI run frees it within the TTL.
	 * Only a CLI process (the site operator) takes one: a web request never chooses a job's lane.
	 *
	 * @since 1.0.7.5
	 *
	 * @param string $job_id Job identifier.
	 * @param int    $ttl    Seconds; at least CLI_LANE_TTL.
	 * @return bool
	 */
	public static function hold_cli_lane( string $job_id, int $ttl = self::CLI_LANE_TTL ): bool {
		if ( 'cli' !== PHP_SAPI || ! JobState::is_safe_id( $job_id ) ) {
			return false;
		}

		global $wpdb;

		$key       = self::PREFIX . self::CLI_LANE . $job_id;
		$owned_key = self::owned_key( $key );
		$owned     = self::$owned[ $owned_key ] ?? null;
		$expires   = time() + max( self::CLI_LANE_TTL, $ttl );

		if ( null !== $owned && $wpdb instanceof \wpdb ) {
			$value = self::format_value( $expires, self::parse_token( $owned ) );

			$sql = $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, $key, $owned );

			if ( self::settle( $wpdb, $key, $value, $expires, $sql, self::write( $wpdb, $sql ) )['held'] ) {
				self::$owned[ $owned_key ] = $value;

				return true;
			}

			unset( self::$owned[ $owned_key ] );
		}

		// Swept after expiry, or never held: taken again unless another process holds it now.
		return self::cas_acquire( $key, $expires );
	}

	/**
	 * Extend this process's WP-CLI hold on a job, if it has one, to $ttl: a slice keeps it as long as its job lock.
	 *
	 * @since 1.0.7.5
	 *
	 * @param string $job_id Job identifier.
	 * @param int    $ttl    Seconds.
	 * @return bool False when this process held the hold and lost it.
	 */
	public static function extend_cli_lane( string $job_id, int $ttl ): bool {
		$owned_key = self::owned_key( self::PREFIX . self::CLI_LANE . $job_id );

		// Lost once: stays lost for this run (the hold is another process's now).
		if ( isset( self::$lost[ $owned_key ] ) ) {
			return false;
		}

		if ( ! isset( self::$owned[ $owned_key ] ) ) {
			return true;
		}

		if ( self::hold_cli_lane( $job_id, $ttl ) ) {
			return true;
		}

		self::$lost[ $owned_key ] = true;

		return false;
	}

	/**
	 * Whether this process holds the WP-CLI hold on a job: the job runs in the foreground (`wp perflocale jobs run`),
	 * not as a scheduler's action, which may be a CLI process too.
	 *
	 * @since 1.0.8.1
	 *
	 * @param string $job_id Job identifier.
	 * @return bool
	 */
	public static function holds_cli_lane( string $job_id ): bool {
		return isset( self::$owned[ self::owned_key( self::PREFIX . self::CLI_LANE . $job_id ) ] );
	}

	/**
	 * Release this process's WP-CLI hold on a job; another process's hold is left alone.
	 *
	 * @since 1.0.7.5
	 *
	 * @param string $job_id Job identifier.
	 * @return void
	 */
	public static function release_cli_lane( string $job_id ): void {
		$key       = self::PREFIX . self::CLI_LANE . $job_id;
		$owned_key = self::owned_key( $key );
		$owned     = self::$owned[ $owned_key ] ?? null;
		unset( self::$owned[ $owned_key ], self::$lost[ $owned_key ] );

		if ( null !== $owned ) {
			self::release_key( $key, $owned );
		}
	}

	/**
	 * When another process's live WP-CLI hold on a job expires, read past the options cache; 0 when there is none.
	 *
	 * @since 1.0.7.5
	 *
	 * @param string $job_id Job identifier.
	 * @return int
	 */
	public static function cli_lane_elsewhere( string $job_id ): int {
		$key = self::PREFIX . self::CLI_LANE . $job_id;

		if ( ! JobState::is_safe_id( $job_id ) || isset( self::$owned[ self::owned_key( $key ) ] ) ) {
			return 0;
		}

		$value = self::current_value( $key );

		// An unread row counts as held for a minute: this event waits rather than run beside a CLI run (rule A).
		if ( false === $value ) {
			return time() + MINUTE_IN_SECONDS;
		}

		$expires = self::parse_expiry( (string) $value );

		return $expires > time() ? $expires : 0;
	}

	/**
	 * Release path of release() and release_type().
	 *
	 * @param string      $key         Full option name (already prefixed).
	 * @param string|null $owned_value Value we wrote at acquire time, or
	 *                                 null when called without prior acquire
	 *                                 in this request.
	 * @param bool        $force       Delete even without a recorded owner.
	 *                                 Only safe for keys namespaced to a
	 *                                 single job (see {@see self::release()}).
	 * @return void
	 */
	private static function release_key( string $key, ?string $owned_value, bool $force = false ): void {
		global $wpdb;

		if ( $owned_value === null && ! $force ) {
			return;
		}

		if ( $owned_value === null ) {
			// Forced, ownerless: delete the row.
			delete_option( $key );
			self::forget_cached( $key );
			return;
		}

		if ( ! $wpdb instanceof \wpdb ) {
			// No $wpdb: delete_option() always deletes the row.
			delete_option( $key );
			return;
		}

		// Delete only while the stored value is the one written at acquire.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$key,
				$owned_value
			)
		);
		self::forget_cached( $key );
	}

	/**
	 * Drop the cached copy of a lock row written with raw SQL and take its name out of `notoptions`.
	 * Only the name: dropping the whole list makes the blog's next request re-read every absent option.
	 *
	 * @param string $key Full option name (already prefixed).
	 * @return void
	 */
	private static function forget_cached( string $key ): void {
		wp_cache_delete( $key, 'options' );
		NotOptions::unlist( [ $key ] );
	}

	/**
	 * Keep a type slug to `[a-z0-9_-]` so a malformed call cannot reach another option key.
	 *
	 * @param string $type
	 * @return string Sanitized type slug, or empty string if invalid.
	 */
	private static function sanitize_type( string $type ): string {
		if ( $type === '' || strlen( $type ) > 64 ) {
			return '';
		}

		return (string) preg_replace( '/[^a-z0-9_-]/', '', $type );
	}

	/**
	 * Build the stored value: `"<expiry>|<token>"`.
	 *
	 * @param int    $expires Unix timestamp at which the lock auto-expires.
	 * @param string $token   Per-acquire random hex string.
	 * @return string
	 */
	private static function format_value( int $expires, string $token ): string {
		return $expires . self::DELIMITER . $token;
	}

	/**
	 * A random per-acquire token (as Concurrency\Lock::generate_token(), without depending on it).
	 *
	 * @return string Lowercase hex; never contains {@see DELIMITER}.
	 */
	private static function generate_token(): string {
		try {
			return bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			return uniqid( '', true ) . dechex( (int) ( microtime( true ) * 1e6 ) );
		}
	}

	/**
	 * Parse the integer expiry timestamp out of either storage format.
	 *
	 * @param string $stored Raw option_value.
	 * @return int Unix timestamp, or 0 if unparseable.
	 */
	private static function parse_expiry( string $stored ): int {
		$delim_pos = strpos( $stored, self::DELIMITER );

		if ( $delim_pos === false ) {
			return 0;
		}

		$prefix = substr( $stored, 0, $delim_pos );

		if ( $prefix === '' || ! Helper::is_ascii_digits( $prefix ) ) {
			return 0;
		}

		return (int) $prefix;
	}

	/**
	 * Extract the token portion from a stored value.
	 *
	 * @param string $stored Raw option_value.
	 * @return string
	 */
	private static function parse_token( string $stored ): string {
		$delim_pos = strpos( $stored, self::DELIMITER );

		if ( $delim_pos === false ) {
			return '';
		}

		return substr( $stored, $delim_pos + 1 );
	}
}
