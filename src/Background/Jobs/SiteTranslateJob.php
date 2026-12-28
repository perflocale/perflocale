<?php
/**
 * Site-wide machine translation as a chain of bounded chunks.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background\Jobs;

use PerfLocale\Background\AbstractJob;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translates every selected post as a chain of chunks: args are the selection query (`post_types`, `target_lang_ids`,
 * `include_meta`, `after_id` cursor, `trigger`), never id lists (100 KB args cap). A chunk runs BulkTranslateJob's
 * pipeline in slices with its checkpoint (a stopped chunk resumes at its pair), then queues the next.
 */
final class SiteTranslateJob extends AbstractJob {

	/**
	 * Checkpoint key of the chunk's source ids (comma-separated): a resumed slice runs exactly these, so a post published,
	 * unpublished or relinked meanwhile cannot shift the pair the checkpoint names.
	 */
	private const CHUNK_IDS = 'chunk_ids';

	/**
	 * Most source ids fetched per execution: a fetch cap, not the work bound (CHUNK_SECONDS).
	 */
	private const CHUNK_SIZE = 100;

	/**
	 * Wall-clock budget of one execution, in seconds: soft and source-atomic (checked after a source, so it can
	 * overshoot by one source). Time, not a count, bounds the work; 20 s fits a stock 30 s limit. Why:
	 * docs-ai/11-code-rationale.md, "SiteTranslateJob: the time budget".
	 */
	private const CHUNK_SECONDS = 20;

	/**
	 * Hard ceiling on pairs per execution, for work so fast that the clock never binds (stubs on a warm local
	 * database).
	 */
	private const CHUNK_MAX_PAIRS = 500;

	/**
	 * A chunk's result keys this job's result carries as they are: notes about pairs an earlier stopped run left.
	 */
	private const NOTE_KEYS = [
		'redo_notes'      => true,
		'redo_notes_more' => true,
	];

	/**
	 * The bulk job a chunk runs; null for BulkTranslateJob.
	 *
	 * @var AbstractJob|null
	 */
	private ?AbstractJob $bulk;

	/**
	 * How the next chunk is dispatched; null for Dispatcher::dispatch().
	 *
	 * @var (\Closure(AbstractJob, array<string, mixed>): array<string, mixed>)|null
	 */
	private ?\Closure $dispatch;

	/**
	 * The job; a test may hand it the bulk job its chunks run and its dispatcher.
	 *
	 * @param AbstractJob|null $bulk     The bulk job a chunk runs; null for BulkTranslateJob.
	 * @param \Closure|null    $dispatch Dispatches the next chunk; null for Dispatcher::dispatch().
	 */
	public function __construct( ?AbstractJob $bulk = null, ?\Closure $dispatch = null ) {
		$this->bulk     = $bulk;
		$this->dispatch = $dispatch;
	}

	/**
	 * Job type id.
	 *
	 * @return string
	 */
	public function get_type(): string {
		return 'site_translate';
	}

	/** {@inheritDoc} */
	public function supports_continuation(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Its pairs are BulkTranslateJob's: a translated pair is skipped without a provider call when redone.
	 */
	public function resumes_after_kill(): bool {
		return true;
	}

	/**
	 * Site-wide machine translation is an operator action.
	 *
	 * @return string
	 */
	public function get_required_capability(): string {
		return 'perflocale_manage_translations';
	}

	/**
	 * Always async: a site-wide run never belongs in a web request (args_size() is pinned above any threshold).
	 *
	 * @return int
	 */
	public function get_default_threshold(): int {
		return 1;
	}

	/**
	 * Pinned high so should_run_async() always says async.
	 *
	 * @param array<string, mixed> $args Dispatch args.
	 * @return int
	 */
	public function args_size( array $args ): int {
		return PHP_INT_MAX;
	}

	/**
	 * Always async, even with the `never` setting: inline, the chain would run the whole site in the triggering request
	 * and time out (no row, no cancel, cursor lost). The override is needed because AbstractJob::should_run_async()
	 * returns inline for `never` before the size comparison.
	 *
	 * @param array<string, mixed> $args     Unused - the decision is unconditional.
	 * @param Settings             $settings Unused.
	 * @return bool
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Unconditional async; signature fixed by AbstractJob.
	public function should_run_async( array $args, Settings $settings ): bool {
		return true;
	}

	/**
	 * Execute one chunk, then re-enqueue with the advanced cursor. A failed read of the default language or the page
	 * throws (page()): the worker retries the chunk.
	 *
	 * @param array<string, mixed> $args     Job args (see class docblock).
	 * @param callable             $progress Progress callback (throws on cancel).
	 * @return array<string, mixed>
	 * @throws \PerfLocale\Background\JobCanceledException When the operator cancels or pauses mid-chunk.
	 * @throws \PerfLocale\Background\ProgressNotSavedException When a checkpoint could not be stored; the run fails.
	 */
	public function execute( array $args, callable $progress ): array {
		$post_types = array_values( array_filter( array_map( 'sanitize_key', (array) ( $args['post_types'] ?? [ 'post', 'page' ] ) ) ) );
		$lang_ids   = array_values( array_filter( array_map( 'intval', (array) ( $args['target_lang_ids'] ?? [] ) ) ) );
		$after_id   = max( 0, (int) ( $args['after_id'] ?? 0 ) );
		$trigger    = 'cli_all' === ( $args['trigger'] ?? null ) ? 'cli_all' : 'site_translate';
		$slice      = is_array( $args['__perflocale_slice'] ?? null ) ? $args['__perflocale_slice'] : null;
		$resume     = is_array( $slice['resume'] ?? null ) ? $slice['resume'] : [];

		if ( $post_types === [] || $lang_ids === [] ) {
			return [
				'created' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'done'    => true,
				'error'   => __( 'Empty selection.', 'perflocale' ),
			];
		}

		// One source costs one pair per target language, so fewer sources are worth fetching as languages rise; capped
		// at CHUNK_SIZE so a single-language run still pages sanely.
		$budget = (float) apply_filters( 'perflocale/jobs/chunk_seconds', self::CHUNK_SECONDS );
		/**
		 * Filter the most post/language pairs one chunk of a site translation runs.
		 * A value that is not a whole number of 1 or more keeps the default.
		 *
		 * @hook perflocale/jobs/chunk_max_pairs
		 * @param int $pairs Default 500.
		 */
		$max_pairs   = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/jobs/chunk_max_pairs', self::CHUNK_MAX_PAIRS ), self::CHUNK_MAX_PAIRS, false );
		$per_source  = max( 1, count( $lang_ids ) );
		$fetch_limit = max( 1, min( self::CHUNK_SIZE, (int) ceil( $max_pairs / $per_source ) ) );

		$default_id = self::default_language_id();
		$ids        = self::stored_ids( $resume, $after_id );

		if ( null === $ids ) {
			$ids = $this->page( $post_types, $after_id, $fetch_limit );

			// Selection ran dry: the chain is complete.
			if ( $ids === [] ) {
				return [
					'created' => 0,
					'skipped' => 0,
					'failed'  => 0,
					'done'    => true,
				];
			}
		}

		// One bulk call per chunk, stopped by the budget at a source boundary: the cursor passes only fully attempted
		// sources, and one source always advances. A worker slice may also stop inside a source and continue there.
		$started     = microtime( true );
		$chunk_total = count( $ids ) * $per_source;
		$processed   = 0;

		$yield = static function ( int $source_id, int $done ) use ( $started, $budget, $max_pairs, &$processed ): bool {
			unset( $source_id );
			$processed = $done;

			return ( microtime( true ) - $started ) >= $budget || $done >= $max_pairs;
		};

		// An operator disabling machine translation mid-chunk is a resumable stop that keeps the checkpoint and counts;
		// JobCanceledException (a RuntimeException) still propagates, because cancel must cancel.
		$last_done = $after_id;

		$track = static function ( int $source_id, int $done ) use ( $yield, &$last_done ): bool {
			$last_done = $source_id;

			return $yield( $source_id, $done );
		};

		// `trigger` names the path for a password-protected source (TranslationService::may_send_post()): 'cli_all' for
		// `wp perflocale translate --all --async`, else 'site_translate'.
		$bulk_args = [
			'source_ids'         => $ids,
			'target_lang_ids'    => $lang_ids,
			'include_meta'       => ! empty( $args['include_meta'] ),
			'yield_after_source' => $track,
			'trigger'            => $trigger,
			// Read again before every send: a source withdrawn, retyped or moved to another language since is skipped.
			'source_ok'          => static fn( int $id ): ?string => self::not_sendable( $id, $post_types, $default_id, $trigger ),
		];

		// A worker slice runs the bulk job's slice: its checkpoints carry this chunk's range.
		$report = $progress;

		if ( null !== $slice ) {
			$bulk_args['__perflocale_slice'] = $slice;

			$chunk_ids = implode( ',', $ids );
			$report    = static function ( int $done, int $total, array $detail = [] ) use ( $progress, $chunk_ids ): void {
				if ( is_array( $detail['checkpoint'] ?? null ) ) {
					$detail['checkpoint'][ self::CHUNK_IDS ] = $chunk_ids;
				}

				$progress( $done, $total, $detail );
			};
		}

		try {
			$chunk_result = ( $this->bulk ?? new BulkTranslateJob() )->execute( $bulk_args, $report );
		} catch ( \PerfLocale\Background\JobCanceledException | \PerfLocale\Background\ProgressNotSavedException $e ) {
			// A cancel cancels; a refused checkpoint fails the run (retried), never a done chunk.
			throw $e;
		} catch ( \RuntimeException $e ) {
			\PerfLocale\Background\MigrationCacheHelper::release_batch_memory();

			return [
				'created' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'cursor'  => (int) $last_done,
				'done'    => true,
				'error'   => sprintf(
					/* translators: %s: reason the run stopped. */
					__( 'Stopped: %s Re-run to resume from this cursor; translations already created are kept and skipped.', 'perflocale' ),
					$e->getMessage()
				),
			];
		}

		// A slice that stopped (or stopped the job for good) keeps this chunk: the next run resumes at its pair.
		if ( ! empty( $chunk_result['__perflocale_continue'] ) || ! empty( $chunk_result['run_failed'] ) ) {
			$chunk_result[ self::CHUNK_IDS ] = implode( ',', $ids );

			return $chunk_result;
		}

		// Bound worker memory across the chain (runtime cache and SAVEQUERIES log only; persistent cache untouched).
		\PerfLocale\Background\MigrationCacheHelper::release_batch_memory();

		// The bulk loop's cursor passed only fully attempted sources; the fallback is $after_id, not end($ids), so a
		// chunk that completed nothing never leaps over unattempted sources.
		$cursor = (int) ( $chunk_result['cursor'] ?? 0 );

		if ( $cursor <= 0 ) {
			$cursor = $after_id;
		}

		$first_error = (string) ( $chunk_result['first_error'] ?? '' );

		// The total is what was attempted, not every fetched source: a budget stop would otherwise finish the row at
		// "100%, 10/500". The chain's remaining work is in the cursor.
		$attempted = (int) ( $chunk_result['processed'] ?? 0 );

		if ( $attempted > 0 && $attempted < $chunk_total ) {
			$progress( $attempted, $attempted );
		}

		unset( $chunk_total, $processed );

		// A budget stop is not signalled: the chain always re-queues and ends when the next keyset page is empty, so
		// short and full executions look the same downstream.

		// Nothing but failures means every pair hits the same wall (bad language id, provider outage, open breaker):
		// stop with a resumable cursor instead of grinding through the site.
		if ( (int) ( $chunk_result['failed'] ?? 0 ) > 0
			&& (int) ( $chunk_result['created'] ?? 0 ) === 0
			&& (int) ( $chunk_result['skipped'] ?? 0 ) === 0 ) {
			return [
				'created' => 0,
				'skipped' => 0,
				'failed'  => (int) $chunk_result['failed'],
				'cursor'  => $cursor,
				'done'    => true,
				'error'   => sprintf(
					/* translators: %s: first error message from the failed chunk. */
					__( 'Stopped: an entire chunk failed (%s). Fix the cause and re-run to resume from this cursor.', 'perflocale' ),
					(string) ( $chunk_result['first_error'] ?? '' )
				),
			];
		}

		// An exhausted monthly cap stops the chain explicitly (every translate_post would throw before the API anyway);
		// a re-dispatch after raising the limit resumes at this cursor.
		$settings = new Settings();
		$service  = new \PerfLocale\MachineTranslation\TranslationService( $settings, \PerfLocale\Plugin::get_instance()->get( 'cache' ) );
		if ( $service->would_exceed_limit( 1, '', $unread ) ) {
			return [
				'created'       => (int) ( $chunk_result['created'] ?? 0 ),
				'skipped'       => (int) ( $chunk_result['skipped'] ?? 0 ),
				'failed'        => (int) ( $chunk_result['failed'] ?? 0 ),
				'kept'          => (int) ( $chunk_result['kept'] ?? 0 ),
				'first_warning' => (string) ( $chunk_result['first_warning'] ?? '' ),
				'first_error'   => $first_error,
				'cursor'        => $cursor,
				'done'          => true,
				'error'         => $unread
					? __( 'Could not read monthly machine translation usage. Re-run to resume from this cursor.', 'perflocale' )
					: __( 'Stopped: monthly machine-translation character limit reached. Re-run after raising the limit to resume from this cursor.', 'perflocale' ),
			] + array_intersect_key( $chunk_result, self::NOTE_KEYS );
		}

		// Chain the next chunk. A cancel after the last tick reaches here: the worker then cancels the chunk queued
		// here through `next_job` (`next_duplicate`: folded into a job in flight, not this chunk's to cancel). A failed
		// dispatch is reported in the result.
		$next_args = [
			'post_types'      => $post_types,
			'target_lang_ids' => $lang_ids,
			'include_meta'    => ! empty( $args['include_meta'] ),
			'after_id'        => $cursor,
		];

		if ( 'cli_all' === $trigger ) {
			$next_args['trigger'] = 'cli_all';
		}

		$next = null === $this->dispatch ? Dispatcher::dispatch( $this, $next_args, unattended: true ) : ( $this->dispatch )( $this, $next_args );

		// The chain goes on only through a queued successor (or an identical one in flight): else this chunk fails, so
		// Retry runs it again (done pairs skip without a provider call) and queues the next one, never a cut chain.
		if ( ! ( 'async' === $next['mode'] && ( '' !== ( $next['job_id'] ?? '' ) || ! empty( $next['duplicate'] ) ) ) && empty( $next['busy'] ) ) {
			$reason = sprintf(
				/* translators: %s: why the next part could not be queued. */
				__( 'The next part of this site translation could not be queued (%s), so this part was marked failed. Retry it to continue; translations already created are skipped.', 'perflocale' ),
				(string) ( $next['error'] ?? $next['mode'] )
			);

			return [
				'created'       => (int) ( $chunk_result['created'] ?? 0 ),
				'skipped'       => (int) ( $chunk_result['skipped'] ?? 0 ),
				'failed'        => (int) ( $chunk_result['failed'] ?? 0 ),
				'kept'          => (int) ( $chunk_result['kept'] ?? 0 ),
				'first_warning' => \PerfLocale\Util\Scalar::str( $chunk_result['first_warning'] ?? '' ),
				'cursor'        => $cursor,
				'run_failed'    => true,
				'first_error'   => $reason,
			] + array_intersect_key( $chunk_result, self::NOTE_KEYS );
		}

		return [
			'created'        => \PerfLocale\Util\Scalar::int( $chunk_result['created'] ?? 0 ),
			'skipped'        => \PerfLocale\Util\Scalar::int( $chunk_result['skipped'] ?? 0 ),
			'failed'         => \PerfLocale\Util\Scalar::int( $chunk_result['failed'] ?? 0 ),
			'kept'           => \PerfLocale\Util\Scalar::int( $chunk_result['kept'] ?? 0 ),
			'first_warning'  => \PerfLocale\Util\Scalar::str( $chunk_result['first_warning'] ?? '' ),
			'first_error'    => $first_error,
			'cursor'         => $cursor,
			'done'           => false,
			'next_job'       => $next['job_id'] ?? null,
			'next_duplicate' => ! empty( $next['duplicate'] ),
			'next'           => $next['mode'],
		] + array_intersect_key( $chunk_result, self::NOTE_KEYS );
	}

	/**
	 * The chunk's sources a checkpoint stored; null when it stored none or they do not fit this chunk.
	 *
	 * @param array<mixed> $resume   The stored checkpoint.
	 * @param int          $after_id The chunk's cursor.
	 * @return list<int>|null
	 */
	private static function stored_ids( array $resume, int $after_id ): ?array {
		$raw = $resume[ self::CHUNK_IDS ] ?? null;

		if ( ! is_string( $raw ) || 1 !== preg_match( '/^[1-9][0-9]*(,[1-9][0-9]*)*$/', $raw ) ) {
			return null;
		}

		$ids  = array_map( 'intval', explode( ',', $raw ) );
		$prev = $after_id;

		foreach ( $ids as $id ) {
			if ( $id <= $prev ) {
				return null;
			}

			$prev = $id;
		}

		return count( $ids ) <= self::CHUNK_SIZE ? $ids : null;
	}

	/**
	 * The next keyset page of published sources after $after_id (increasing ids, so a retry never re-reads earlier
	 * pages). A post in a non-default language is a translation, never a source (as CLI --all); the NOT EXISTS probe
	 * uses translation_links' (type, object_id, language_id) unique key.
	 *
	 * @param string[] $post_types Post types.
	 * @param int      $after_id   Cursor.
	 * @param int      $limit      Most ids.
	 * @return list<int>
	 * @throws \RuntimeException When the default language or the page could not be read: the worker retries the chunk.
	 */
	private function page( array $post_types, int $after_id, int $limit ): array {
		global $wpdb;

		$default_id = self::default_language_id();

		$tph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 WHERE p.post_type IN ({$tph}) AND p.post_status = 'publish' AND p.ID > %d
					 AND NOT EXISTS ( SELECT 1 FROM %i pl_sl WHERE pl_sl.type = %s AND pl_sl.object_id = p.ID AND pl_sl.language_id <> %d )
					 ORDER BY p.ID ASC
					 LIMIT %d",
					array_merge( $post_types, [ $after_id, \PerfLocale\Database\Schema::table( 'translation_links' ), \PerfLocale\Enum\ObjectType::Post->value, $default_id, $limit ] )
				)
			)
		);
		// phpcs:enable

		// get_col() also answers [] when the SELECT failed: only an empty last_error (this SELECT's) means the selection
		// ran dry. The worker fails this chunk and retries it from the same after_id.
		if ( $ids === [] && $wpdb instanceof \wpdb && '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'Could not read the next batch of posts from the database. Nothing was skipped; a retry resumes from the same point.', 'perflocale' ) );
		}

		return array_values( $ids );
	}

	/**
	 * The default language's id. A failed read never widens the selection: without it translations would count as
	 * sources.
	 *
	 * @return int
	 * @throws \RuntimeException When it could not be read: the worker retries the chunk.
	 */
	private static function default_language_id(): int {
		$lang_repo  = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$default    = method_exists( $lang_repo, 'get_default' ) ? $lang_repo->get_default() : null;
		$default_id = is_object( $default ) && is_numeric( get_object_vars( $default )['id'] ?? null ) ? (int) get_object_vars( $default )['id'] : 0;

		if ( $default_id <= 0 ) {
			throw new \RuntimeException( esc_html__( 'Could not read the default language, so no post was selected. Nothing was skipped; a retry resumes from the same point.', 'perflocale' ) );
		}

		return $default_id;
	}

	/**
	 * Why a source may not be sent now (null when it may): read again, it must still be a published post of the run's types,
	 * not a translation (the page's own rules) and not password-protected unless the trigger sends those ('' then: skipped
	 * silently, as everywhere). A failed read sends nothing.
	 *
	 * @param int      $id         Source post.
	 * @param string[] $post_types The run's post types.
	 * @param int      $default_id Default language id.
	 * @param string   $trigger    site_translate or cli_all (TranslationService::may_send_post()).
	 * @return string|null
	 */
	private static function not_sendable( int $id, array $post_types, int $default_id, string $trigger ): ?string {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			/* translators: %d: post id. */
			return sprintf( __( 'Post %d could not be checked before translating, so it was not translated. Try again later.', 'perflocale' ), $id );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.*, EXISTS ( SELECT 1 FROM %i l WHERE l.type = %s AND l.object_id = p.ID AND l.language_id <> %d ) AS pfl_moved
				 FROM %i p WHERE p.ID = %d',
				\PerfLocale\Database\Schema::table( 'translation_links' ),
				\PerfLocale\Enum\ObjectType::Post->value,
				$default_id,
				$wpdb->posts,
				$id
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( '' !== (string) $wpdb->last_error ) {
			/* translators: %d: post id. */
			return sprintf( __( 'Post %d could not be checked before translating, so it was not translated. Try again later.', 'perflocale' ), $id );
		}

		if ( ! is_array( $row ) || 'publish' !== ( $row['post_status'] ?? '' ) || ! in_array( $row['post_type'] ?? '', $post_types, true ) ) {
			/* translators: %d: post id. */
			return sprintf( __( 'Post %d is no longer published, so it was not translated.', 'perflocale' ), $id );
		}

		if ( ! empty( $row['pfl_moved'] ) ) {
			/* translators: %d: post id. */
			return sprintf( __( 'Post %d is no longer in the default language, so it was not translated.', 'perflocale' ), $id );
		}

		$password = is_string( $row['post_password'] ?? null ) ? $row['post_password'] : '';

		if ( '' !== $password ) {
			// The post as read now (author and every field), through the same policy and filter as every MT path.
			unset( $row['pfl_moved'] );

			return \PerfLocale\MachineTranslation\TranslationService::may_send_post( new \WP_Post( (object) $row ), $trigger ) ? null : '';
		}

		return null;
	}
}
