<?php
/**
 * Job dispatch entry point.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

use PerfLocale\Plugin;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single entry point for heavy work: runs a job inline or enqueues it for a background worker.
 *
 * Result `mode` and its keys:
 *   - 'sync':   `result`, or `error` when execute() threw.
 *   - 'async':  `job_id`; `duplicate`, `status` and `updated_at` when an identical job was joined; or `replaced`.
 *   - 'denied': `error` (missing capability or a should_dispatch veto).
 *   - 'error':  `error` (args too large or too deep, no job id, or the runner failed).
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class Dispatcher {

	/**
	 * Compose the worker hook name from a job type slug (shared with WorkerRegistry).
	 *
	 * @param string $type Job type slug.
	 * @return string Hook name, e.g. 'perflocale_job_run_data_import'.
	 */
	public static function worker_hook( string $type ): string {
		return WorkerRegistry::worker_hook( $type );
	}

	/**
	 * Dispatch the given job.
	 *
	 * @param AbstractJob          $job  Job descriptor.
	 * @param array<string, mixed> $args Worker args.
	 * @param bool                 $async_only The caller already chose the queue and owns the synchronous response.
	 * @param bool                 $unattended No person waits for the answer ({@see enqueue()}).
	 * @return array{mode: string, job_id?: string, duplicate?: bool, status?: string, updated_at?: int, replaced?: string, result?: array<string,mixed>, error?: string, busy?: bool, retry?: bool, elsewhere?: bool, unconfirmed?: bool}
	 */
	public static function dispatch( AbstractJob $job, array $args, bool $async_only = false, bool $unattended = false ): array {
		// The worker re-checks as the stored `created_by`; failing here returns a clean error without enqueueing.
		if ( ! current_user_can( $job->required_capability_for( $args ) ) || ! $job->holds_also_required() ) {
			return [
				'mode'  => 'denied',
				'error' => __( 'You do not have permission to run this job.', 'perflocale' ),
			];
		}

		$args = $job->stamp_payload( $args );

		// Fixed steps, not on the filter: a later callback returning true cannot clear a cost refusal.
		$budget = \PerfLocale\BootstrapMaintenance::mt_budget_gate( true, $job, $args );

		if ( true !== $budget ) {
			return self::denied( $budget );
		}

		/**
		 * Veto a job dispatch before it runs.
		 *
		 * False vetoes it (mode 'denied'); a string vetoes it with that message. Distinct from
		 * `perflocale/jobs/threshold/<type>`, which only picks sync or async. The monthly budget and hourly rate checks
		 * of bulk machine translation run before and after it, not on it.
		 *
		 * @hook  perflocale/jobs/should_dispatch
		 * @since 1.0.0
		 *
		 * @param bool                 $proceed Default true.
		 * @param AbstractJob          $job     The job instance about to dispatch.
		 * @param array<string, mixed> $args    The dispatch args.
		 * @return bool|string Return false to veto; return a string to veto
		 *                     with a custom error message.
		 */
		$proceed = apply_filters( 'perflocale/jobs/should_dispatch', true, $job, $args );

		if ( $proceed === false || is_string( $proceed ) ) {
			return self::denied( $proceed );
		}

		// Last, so a dispatch another check refused is not counted.
		$rate = \PerfLocale\BootstrapMaintenance::mt_rate_gate( true, $job, $args );

		if ( true !== $rate ) {
			return self::denied( $rate );
		}

		if ( $async_only ) {
			return self::enqueue( $job, $args, unattended: $unattended );
		}

		$settings = self::settings();

		if ( ! $settings instanceof Settings || ! $job->should_run_async( $args, $settings ) ) {
			return self::execute_inline( $job, $args );
		}

		return self::enqueue( $job, $args, unattended: $unattended );
	}

	/**
	 * A person's retry of a bulk machine translation job is a new start: asked for the limits a dispatch is, before the
	 * row is reset. A run part-way done skips the monthly estimate (of the whole selection); each send asks that limit.
	 *
	 * @since 1.0.8.3
	 * @param array<string, mixed> $state The job row.
	 * @return \WP_Error|null The refusal (403, 429 or 503; `retry_after` when known), null when admitted.
	 */
	public static function retry_admission( array $state ): ?\WP_Error {
		/** @var array<string, mixed> $args */
		$args = is_array( $state['args'] ?? null ) ? $state['args'] : [];
		$job  = match ( $state['type'] ?? '' ) {
			'bulk_translate' => new Jobs\BulkTranslateJob(),
			'bulk_string_translate' => new Jobs\BulkStringTranslateJob(),
			'site_translate' => new Jobs\SiteTranslateJob(),
			default => null,
		};

		if ( null === $job ) {
			return null;
		}

		$budget = empty( $state['result'] ) ? \PerfLocale\BootstrapMaintenance::mt_budget_gate( true, $job, $args ) : true;

		if ( true !== $budget ) {
			$error = self::denied( $budget )['error'];

			return new \WP_Error( 'perflocale_job_retry_refused', $error, [ 'status' => \PerfLocale\MachineTranslation\CostEstimator::chars_unread_text() === $error ? 503 : 403 ] );
		}

		return \PerfLocale\Translation\MtRateLimiter::admit( get_current_user_id() );
	}

	/**
	 * A person retries a job: a breaker opened because the provider account had no credit is closed, so credit added
	 * since is used at once (one unpaid call if not).
	 *
	 * @since 1.0.8.3
	 * @param string               $type Job type.
	 * @param array<string, mixed> $args Job args.
	 * @return void
	 */
	public static function before_retry( string $type, array $args ): void {
		if ( ! in_array( $type, JobSite::TYPES, true ) ) {
			return;
		}

		$provider = sanitize_key( \PerfLocale\Util\Scalar::str( $args['provider_id'] ?? '' ) );
		$settings = self::settings();
		$provider = '' !== $provider ? $provider : ( $settings?->get_mt_provider() ?? '' );
		$key      = 'wp_ai_client' === $provider && null !== $settings ? ( new \PerfLocale\MachineTranslation\Provider\WpAiClientProvider( $settings ) )->breaker_key() : 'mt_' . $provider;

		if ( \PerfLocale\MachineTranslation\AbstractProvider::out_of_credit( $key ) ) {
			\PerfLocale\Concurrency\Breaker::reset( $key );
		}
	}

	/**
	 * The `denied` result of a veto: its message, or the generic one.
	 *
	 * @param mixed $veto False or a message.
	 * @return array{mode: string, error: string}
	 */
	private static function denied( mixed $veto ): array {
		return [
			'mode'  => 'denied',
			'error' => is_string( $veto ) && $veto !== '' ? $veto : __( 'Job dispatch vetoed by filter.', 'perflocale' ),
		];
	}

	/**
	 * Maximum JSON size of `$args` for an async dispatch, so the job row does not become a data sink.
	 *
	 * Filterable via `perflocale/jobs/max_args_bytes`.
	 */
	public const MAX_ARGS_BYTES = 102400;

	/**
	 * Force-enqueue a job for async execution, bypassing the sync/async decision.
	 *
	 * An identical job still queued or running on this blog is returned instead (`duplicate`), unless its worker is gone
	 * ({@see JobState::fail_if_worker_gone()}): then that job is marked failed and the result names it in `replaced`.
	 * Another user's twin the caller may not handle is never named: `busy`, or `elsewhere` (joins_hidden_twin()); beside
	 * a data export they may not join (may_join()) the caller gets their own job. No admission lock, an unread twin lookup,
	 * a lost admission or a database error is `retry`: nothing is dispatched.
	 *
	 * @param AbstractJob          $job    Job descriptor.
	 * @param array<string, mixed> $args   Worker args.
	 * @param array<string, mixed> $result A new job's first checkpoint, in its row from the INSERT (a joined twin keeps its own).
	 * @param bool                 $unattended No person waits for the answer: a refused schedule keeps the job for the watchdog.
	 * @return array{mode: string, job_id: string, duplicate?: bool, status?: string, updated_at?: int, replaced?: string, elsewhere?: bool}|array{mode: string, error: string, busy?: bool, retry?: bool, unconfirmed?: bool}
	 */
	public static function enqueue( AbstractJob $job, array $args, array $result = [], bool $unattended = false ): array {
		if ( ! current_user_can( $job->required_capability_for( $args ) ) || ! $job->holds_also_required() ) {
			return [
				'mode'  => 'denied',
				'error' => __( 'You do not have permission to run this job.', 'perflocale' ),
			];
		}

		$args = $job->stamp_payload( $args );
		$site = JobSite::can_pay( $job->get_type(), $args ) ? JobSite::stamp() : null;

		// Unread, the job could not say where it may run.
		if ( '' === $site ) {
			return self::db_failed();
		}

		// The args are stored in the job row, which must not grow by megabytes per call.
		$encoded = wp_json_encode( $args );
		$limit   = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/jobs/max_args_bytes', self::MAX_ARGS_BYTES ), self::MAX_ARGS_BYTES, false );

		if ( $encoded === false || strlen( $encoded ) > max( 1024, $limit ) ) {
			return [
				'mode'  => 'error',
				'error' => sprintf(
					/* translators: %d: maximum allowed args size in bytes */
					__( 'Job args exceed the maximum allowed size (%d bytes).', 'perflocale' ),
					$limit
				),
			];
		}

		// Deep nesting fits the size cap but can trip xdebug.max_nesting_level and slows every encode and decode.
		$max_depth = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/jobs/max_args_depth', 20 ), 20, false );
		if ( self::array_depth( $args ) > max( 4, $max_depth ) ) {
			return [
				'mode'  => 'error',
				'error' => sprintf(
					/* translators: %d: maximum allowed args nesting depth */
					__( 'Job args exceed the maximum allowed nesting depth (%d).', 'perflocale' ),
					$max_depth
				),
			];
		}

		// Idempotent admission: an identical dispatch (double click, retried REST call) joins the in-flight job; with a
		// raised max_concurrent both would run and pay the provider twice. Scoped to type + args + blog, never global.
		/**
		 * Filter whether an identical in-flight job blocks a new dispatch.
		 *
		 * Return false to admit identical jobs side by side.
		 *
		 * @hook perflocale/jobs/deduplicate_admission
		 * @param bool        $enabled Default true.
		 * @param string      $type    Job type slug.
		 * @param array       $args    Worker args.
		 */
		$dedupe = (bool) apply_filters( 'perflocale/jobs/deduplicate_admission', true, $job->get_type(), $args );

		// Check-then-insert under a short lock, so two identical dispatches in the same second cannot miss each other.
		$identity  = $job->admission_args( $args );
		$match     = $identity === $args ? null : $job->admission_args( ... );
		$match     = null === $match || null === $site ? $match : static fn( array $stored ): array => $job->admission_args( JobSite::without( $stored, $site ) );
		$admission = $dedupe ? self::acquire_admission( $job->get_type(), $identity ) : '';
		$replaced  = '';

		if ( $dedupe && '' === $admission ) {
			return match ( JobLock::last_refusal() ) {
				'holder' => self::still_starting(),
				'gone'   => self::not_started(),
				default  => self::db_failed(),
			};
		}

		try {
			if ( $dedupe ) {
				// A job narrowed to its requester's rights (an MT hand-off) joins only that user's twin.
				$owner     = $job->required_capability_for( $args ) === $job->get_required_capability() ? -1 : (int) get_current_user_id();
				$in_flight = JobState::find_active_duplicate( $job->get_type(), $args, $owner, $match, $site ?? '' );

				if ( false === $in_flight ) {
					return self::twin_unread();
				}

				// A twin the caller may not handle is never joined, named or changed (a dead one is the watchdog's,
				// JobState::watchdog()): the caller's own twin is joined, else the dispatch is refused.
				$twin = null !== $in_flight && $owner < 0 ? JobState::get( $in_flight ) : null;

				if ( null !== $in_flight && $owner < 0 && ! self::may_join( $twin ) ) {
					// A data export the caller may not join is not refused either: they get their own.
					$own_export = is_array( $twin ) && 'data_export' === ( $twin['type'] ?? '' );
					$in_flight  = JobState::find_active_duplicate( $job->get_type(), $args, (int) get_current_user_id(), $match, $site ?? '' );

					if ( false === $in_flight ) {
						return self::twin_unread();
					}

					if ( null === $in_flight && ! $own_export ) {
						// A job whose twin does the same work for the caller (translate on save) reads as queued.
						if ( $job->joins_hidden_twin() ) {
							return [
								'mode'      => 'async',
								'job_id'    => '',
								'duplicate' => true,
								'elsewhere' => true,
							];
						}

						return [
							'mode'  => 'error',
							'busy'  => true,
							'error' => __( 'An identical job is already queued or running.', 'perflocale' ),
						];
					}
				}

				// A twin whose worker was killed is failed, not joined: nothing would ever run it.
				if ( $in_flight !== null && JobState::fail_if_worker_gone( $in_flight ) ) {
					$replaced  = $in_flight;
					$in_flight = null;
				}

				if ( $in_flight !== null ) {
					JobState::append_log(
						$in_flight,
						__( 'An identical dispatch arrived while this job was still in flight; it was folded into this job instead of starting a second one.', 'perflocale' )
					);

					$twin = JobState::get( $in_flight );

					return [
						'mode'       => 'async',
						'job_id'     => $in_flight,
						'duplicate'  => true,
						'status'     => (string) ( $twin['status'] ?? 'queued' ),
						'updated_at' => (int) ( $twin['updated_at'] ?? 0 ),
					];
				}
			}

			$runner = JobRunnerFactory::pick();
			$hook   = self::worker_hook( $job->get_type() );
			$fence  = '' === $admission ? null : JobLock::type_fence( $admission );

			// The lock was lost since it was taken: nothing may be admitted under it.
			if ( '' !== $admission && null === $fence ) {
				return self::still_starting();
			}

			// INSERT IGNORE on the UNIQUE uuid fails on a collision: three fresh UUIDs, then a hard error, never a reused row.
			// An unread outcome stops: a fresh uuid could leave this one's row queued with no worker. Fenced on the
			// admission lock: a lock taken over meanwhile ('lost') inserts nothing.
			$job_id  = '';
			$created = false;
			$outcome = 'taken';
			for ( $attempt = 0; $attempt < 3 && 'taken' === $outcome; $attempt++ ) {
				$job_id  = wp_generate_uuid4();
				$outcome = JobState::insert(
					$job_id,
					$job->get_type(),
					null === $site ? $args : array_merge( $args, [ JobSite::KEY => $site ] ),
					(int) get_current_user_id(),
					$hook,
					$runner->get_engine_name(),
					$result,
					$fence
				);
				$created = 'created' === $outcome;
			}

			if ( 'lost' === $outcome ) {
				return self::still_starting();
			}

			if ( 'failed' === $outcome ) {
				return self::db_failed();
			}
		} finally {
			if ( $admission !== '' ) {
				JobLock::release_type( $admission );
			}
		}

		// `unconfirmed`: a row may exist (its INSERT ran, the read back failed), so the caller deletes nothing it names.
		if ( ! $created ) {
			return 'unknown' === $outcome ? self::unconfirmed() : [
				'mode'  => 'error',
				'error' => __( 'Could not allocate a unique job id after 3 attempts; please retry the operation.', 'perflocale' ),
			];
		}

		// The job's own state before any worker can run; unconfirmed, the job fails and nothing runs. A row not proven
		// failed may still be scheduled (watchdog), so that reply is `unconfirmed`, not retry.
		if ( ! $job->admitted( $job_id, $args ) ) {
			if ( ! JobState::mark_failed( $job_id, \PerfLocale\Resync\RunBudget::unread_text() ) ) {
				return self::unconfirmed();
			}

			return [
				'mode'  => 'error',
				'retry' => true,
				'error' => \PerfLocale\Resync\RunBudget::unread_text(),
			];
		}

		// The worker switches to this blog before reading its job row; single site adds no sentinel.
		$blog_id     = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$worker_args = WorkerRegistry::with_blog_sentinel( $args, $blog_id );

		// A runner error can follow a stored event (a lost reply) that WP-Cron may already have run: only a row still queued
		// without an event is failed, which also stops a late event. The row stays for Retry; `unconfirmed` tells the caller to
		// keep the file it names.
		try {
			$runner->enqueue( $hook, $worker_args, $job_id );
		} catch ( \Throwable $e ) {
			$message = sprintf(
				/* translators: %s is the runner's error message. */
				__( 'Failed to enqueue background job: %s', 'perflocale' ),
				\PerfLocale\Util\PathRedactor::redact( $e->getMessage() )
			);

			if ( $unattended ) {
				JobState::append_log( $job_id, __( 'The scheduler reported an error while this job was queued, but its event may be stored, so the job was kept. If it has no event, the hourly watchdog schedules it again.', 'perflocale' ) );
			} elseif ( JobState::fail_queued_unless_stored( $job_id, $message, [ 'hook' => $hook, 'args' => $args, 'blog_id' => $blog_id ] ) ) {
				JobState::fire_failed( $job_id, $message );

				return [
					'mode'        => 'error',
					'error'       => $message,
					'unconfirmed' => true,
				];
			}
		}

		// With DISABLE_WP_CRON the WP-Cron runner needs an external cron, which cannot be probed: say so in the job log.
		if ( $runner->get_engine_name() === 'wp_cron'
			&& defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
		) {
			JobState::append_log(
				$job_id,
				__( 'DISABLE_WP_CRON is set - this job needs an external cron trigger (system cron hitting wp-cron.php) to run.', 'perflocale' )
			);
		}

		/**
		 * Fires after a background job has been enqueued.
		 *
		 * @hook perflocale/jobs/enqueued
		 * @param string $job_id   Identifier of the newly-queued job.
		 * @param string $type     Job type slug.
		 * @param string $engine   Runner engine ('action_scheduler' | 'wp_cron').
		 * @param array  $args     Worker args.
		 */
		do_action( 'perflocale/jobs/enqueued', $job_id, $job->get_type(), $runner->get_engine_name(), $args );

		if ( $replaced !== '' ) {
			JobState::append_log(
				$job_id,
				sprintf(
					/* translators: %s: id of the earlier job */
					__( 'An identical job (%s) had stopped without finishing; it was marked failed and this job replaces it.', 'perflocale' ),
					$replaced
				)
			);

			return [
				'mode'     => 'async',
				'job_id'   => $job_id,
				'replaced' => $replaced,
			];
		}

		return [
			'mode'   => 'async',
			'job_id' => $job_id,
		];
	}

	/**
	 * Whether the current user may join this in-flight job: their own (also a system job for a system dispatch) or one
	 * JobAccess lets them handle; another user's data export also needs JobAccess::may_download(). A failed read joins
	 * nothing.
	 *
	 * @param array<string, mixed>|null $twin Twin's row (null: the read failed).
	 * @return bool
	 */
	private static function may_join( ?array $twin ): bool {
		if ( ! is_array( $twin ) ) {
			return false;
		}

		$created_by = $twin['created_by'] ?? null;

		// Not may_download() for their own: an in-flight export has no result yet, and its file will be theirs.
		if ( is_int( $created_by ) && $created_by === (int) get_current_user_id() ) {
			return true;
		}

		return JobAccess::may_handle( $twin ) && ( 'data_export' !== ( $twin['type'] ?? '' ) || JobAccess::may_download( $twin ) );
	}

	/**
	 * The refusal when the twin lookup could not be read: an unread lookup is never "no twin".
	 *
	 * @return array{mode: string, error: string, retry: bool}
	 */
	private static function twin_unread(): array {
		return [
			'mode'  => 'error',
			'retry' => true,
			'error' => __( 'The job list could not be read to check for an identical job, so this job was not started. Try again.', 'perflocale' ),
		];
	}

	/**
	 * The refusal when the admission lock was released by another request between this one's write and read-back:
	 * nothing was queued, no cause is proven.
	 *
	 * @return array{mode: string, error: string, retry: bool}
	 */
	private static function not_started(): array {
		return [
			'mode'  => 'error',
			'retry' => true,
			'error' => __( 'This job was not started. Try again in a moment.', 'perflocale' ),
		];
	}

	/**
	 * The refusal when the admission lock or the job row could not be written for a database error: nothing was queued.
	 *
	 * @return array{mode: string, error: string, retry: bool}
	 */
	private static function db_failed(): array {
		return [
			'mode'  => 'error',
			'retry' => true,
			'error' => __( 'This job was not started because of a database error. Try again, and check the database if this repeats.', 'perflocale' ),
		];
	}

	/**
	 * The reply for a job row that may exist but could not be confirmed: the caller deletes nothing it names.
	 *
	 * @return array{mode: string, error: string, unconfirmed: true}
	 */
	private static function unconfirmed(): array {
		return [
			'mode'        => 'error',
			'error'       => __( 'The background job could not be confirmed in the database; please check the Jobs list before you retry.', 'perflocale' ),
			'unconfirmed' => true,
		];
	}

	/**
	 * The refusal when the admission lock was not taken or was lost before the insert: nothing was queued.
	 *
	 * @return array{mode: string, error: string, retry: bool}
	 */
	private static function still_starting(): array {
		return [
			'mode'  => 'error',
			'retry' => true,
			'error' => __( 'This job was not started because an identical request is still starting. Try again in a moment.', 'perflocale' ),
		];
	}

	/**
	 * Take the short lock that makes admission of one operation atomic.
	 *
	 * Keyed by type, args and blog. Waits up to five seconds; a dead holder's lock expires after 30 seconds; without
	 * the lock the caller refuses.
	 *
	 * @param string       $type Job type slug.
	 * @param array<mixed> $args Worker args.
	 * @return string The JobLock type key to release, or '' when not taken.
	 */
	private static function acquire_admission( string $type, array $args ): string {
		$key = 'admit_' . md5( $type . '|' . (int) get_current_blog_id() . '|' . (string) wp_json_encode( $args ) );

		for ( $attempt = 0; $attempt < 25; $attempt++ ) {
			if ( JobLock::acquire_type( $key, 30 ) ) {
				return $key;
			}

			usleep( 200000 );
		}

		return '';
	}

	/**
	 * Run the job inline and capture the result; sync mode reports no progress.
	 *
	 * @param AbstractJob          $job  Job descriptor.
	 * @param array<string, mixed> $args Worker args.
	 * @return array{mode: string, result?: array<string,mixed>, error?: string}
	 */
	private static function execute_inline( AbstractJob $job, array $args ): array {
		// A closure, not an arrow fn: an arrow fn's expression body clashes with the void return type.
		$noop = static function ( int $processed, int $total ): void {};

		try {
			$result = $job->execute( $args, $noop );
			return [
				'mode'   => 'sync',
				'result' => $result,
			];
		} catch ( \Throwable $e ) {
			return [
				'mode'  => 'sync',
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Depth of the deepest nested array in `$value`, capped so the probe itself cannot exhaust the stack.
	 *
	 * @param mixed $value  Value to measure.
	 * @param int   $cap    Hard recursion ceiling.
	 * @return int Depth of the deepest nested array (1 for a flat array).
	 */
	private static function array_depth( $value, int $cap = 64 ): int {
		if ( ! is_array( $value ) || $cap <= 0 ) {
			return 0;
		}
		$max = 1;
		foreach ( $value as $v ) {
			if ( is_array( $v ) ) {
				$d = 1 + self::array_depth( $v, $cap - 1 );
				if ( $d > $max ) {
					$max = $d;
				}
			}
		}
		return $max;
	}

	/**
	 * Resolve the Settings service, or null when it is not registered yet (early bootstrap).
	 *
	 * @return Settings|null
	 */
	private static function settings(): ?Settings {
		try {
			$plugin = Plugin::get_instance();
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( ! $plugin->has( 'settings' ) ) {
			return null;
		}

		$settings = $plugin->get( 'settings' );
		return $settings instanceof Settings ? $settings : null;
	}
}
