<?php
/**
 * Action Scheduler job runner.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runner used when Action Scheduler is loaded (WooCommerce, the AS plugin or another bundling): AS claims each
 * action once and retries on uncaught exceptions. Created only when
 * JobRunnerFactory::action_scheduler_available() is true, so the as_* functions exist.
 */
final class ActionSchedulerRunner implements JobRunnerInterface {

	/**
	 * AS group of PerfLocale's actions (filterable in Tools > Scheduled Actions).
	 */
	public const GROUP = 'perflocale';

	/**
	 * Statuses of an action that is still to run or running (one store query; Action Scheduler 3.3+ takes a list).
	 */
	private const LIVE = [ 'in-progress', 'pending' ];

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When Action Scheduler refuses the enqueue.
	 */
	public function enqueue( string $hook, array $args, string $job_id ): string {
		// 0 means AS reported no action: throw, so the caller logs it or fails the row instead of trusting an action
		// that may not exist (WpCronRunner does the same).
		$action_id = as_enqueue_async_action( $hook, [ $job_id, $args ], self::GROUP );

		if ( (int) $action_id <= 0 ) {
			throw new \RuntimeException(
				esc_html( 'Action Scheduler refused the async action for hook ' . $hook )
			);
		}

		return $job_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When Action Scheduler refuses the scheduled action.
	 */
	public function schedule( int $timestamp, string $hook, array $args, string $job_id ): string {
		// Same as enqueue(): the retry, resume and busy-reschedule path must not lose the job silently.
		$action_id = as_schedule_single_action( max( time(), $timestamp ), $hook, [ $job_id, $args ], self::GROUP );

		if ( (int) $action_id <= 0 ) {
			throw new \RuntimeException(
				esc_html( 'Action Scheduler refused the scheduled action for hook ' . $hook )
			);
		}

		return $job_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * AS matches (hook, args, group) exactly: every args shape is unscheduled, then any action left for the job id.
	 */
	public function cancel( string $job_id ): bool {
		$state = JobState::get( $job_id );

		if ( ! $state || empty( $state['hook'] ) ) {
			return false;
		}

		$hook      = (string) $state['hook'];
		$base_args = (array) ( $state['args'] ?? [] );
		$cancelled = false;

		// Single-site shape first.
		foreach ( $this->candidate_arg_shapes( $job_id, $base_args, $state ) as $args ) {
			// Removes every matching action, not only the next one.
			as_unschedule_all_actions( $hook, $args, self::GROUP );
			$cancelled = true;
		}

		// The enumeration cannot predict every arg shape: also clear each pending action of this hook and group whose
		// first arg is this job id, so a cancel leaves no live action.
		foreach ( $this->pending_args_for_job( $hook, $job_id ) as $action_args ) {
			as_unschedule_all_actions( $hook, $action_args, self::GROUP );
			$cancelled = true;
		}

		return $cancelled;
	}

	/**
	 * Cancel the job's pending actions under $hook from one scan (every arg shape), without the shape enumeration.
	 *
	 * @param string $hook   Worker hook.
	 * @param string $job_id Job UUID.
	 * @return void
	 */
	public function cancel_pending( string $hook, string $job_id ): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			$this->cancel( $job_id );
			return;
		}

		$seen = [];

		foreach ( $this->pending_args_for_job( $hook, $job_id ) as $action_args ) {
			$key = serialize( $action_args ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A set key; one unschedule per arg shape.

			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				as_unschedule_all_actions( $hook, $action_args, self::GROUP );
			}
		}
	}

	/**
	 * The distinct args of pending actions under $hook and the group whose first argument is $job_id.
	 * The store is searched for the id first, so only this job's actions are read.
	 *
	 * @param string $hook   Worker hook.
	 * @param string $job_id Job UUID (always args[0] per enqueue()).
	 * @return array<int, array<int, mixed>>
	 */
	private function pending_args_for_job( string $hook, string $job_id ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return [];
		}

		$actions = self::scheduled_actions(
			[
				'hook'     => $hook,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'search'   => $job_id,
				'per_page' => -1,
			],
			'OBJECT'
		);

		$out = [];

		foreach ( (array) $actions as $action ) {
			if ( ! is_object( $action ) || ! method_exists( $action, 'get_args' ) ) {
				continue;
			}

			$action_args = (array) $action->get_args();

			if ( ( $action_args[0] ?? null ) === $job_id ) {
				$out[] = $action_args;
			}
		}

		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * A failed row or store read answers true: the caller leaves the job to the watchdog.
	 */
	public function is_scheduled( string $job_id ): bool {
		$state = JobState::get( $job_id );

		if ( ! is_array( $state ) ) {
			return JobState::last_read_failed();
		}

		return false !== $this->probe( $job_id, $state );
	}

	/**
	 * Whether the job has a pending or running action, from a row the caller read; null when a store query failed.
	 *
	 * @param string               $job_id  Job UUID.
	 * @param array<string, mixed> $state   The job row.
	 * @param bool                 $own_run The caller is the job's own run: the action this process runs is skipped.
	 * @return bool|null
	 */
	public function probe( string $job_id, array $state, bool $own_run = false ): ?bool {
		if ( empty( $state['hook'] ) ) {
			return null;
		}

		$hook      = (string) $state['hook'];
		$base_args = (array) ( $state['args'] ?? [] );
		$own       = $own_run ? self::running_action() : 0;

		foreach ( $this->candidate_arg_shapes( $job_id, $base_args, $state ) as $args ) {
			$found = $this->has_action( $hook, $args, $own );

			if ( false !== $found ) {
				return $found;
			}
		}

		// Arg shapes the enumeration cannot predict (see cancel()): every live action whose first argument is the job id.
		$actions = self::scheduled_actions(
			[
				'hook'     => $hook,
				'group'    => self::GROUP,
				'status'   => self::LIVE,
				'search'   => $job_id,
				'per_page' => -1,
			],
			'OBJECT'
		);

		if ( null === $actions || JobState::last_read_failed() ) {
			return null;
		}

		foreach ( $actions as $id => $action ) {
			if ( (int) $id === $own ) {
				continue;
			}

			// A null action (fetch_action() could not read the row) or another hook's proves nothing: no answer.
			if ( ! is_object( $action ) || is_a( $action, 'ActionScheduler_NullAction' ) || ! method_exists( $action, 'get_hook' ) || $hook !== $action->get_hook() ) {
				return null;
			}

			if ( method_exists( $action, 'get_args' ) && ( ( (array) $action->get_args() )[0] ?? null ) === $job_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a running or pending action other than this process's own has exactly these args; null when a store query failed.
	 * Both statuses in one query: an action that starts between two reads is seen in one of them.
	 *
	 * @param string            $hook Worker hook.
	 * @param array<int, mixed> $args Action args.
	 * @param int               $own  The action this process runs ({@see running_action()}).
	 * @return bool|null
	 */
	private function has_action( string $hook, array $args, int $own ): ?bool {
		$ids = self::scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => self::LIVE,
				'per_page' => 2,
			],
			'ids'
		);

		if ( null === $ids || JobState::last_read_failed() ) {
			return null;
		}

		return [] !== array_diff( array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ), [ $own ] );
	}

	/**
	 * The id of the action this process runs (0: none, or another site's store is active), from Action Scheduler's
	 * process_action() frame, which every runner calls: no listener loads on other requests. Probes skip it, as
	 * wp-cron.php unschedules an event before running it.
	 *
	 * @return int
	 */
	private static function running_action(): int {
		if ( is_multisite() && ms_is_switched() ) {
			return 0;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads the runner's action id; no output.
		foreach ( debug_backtrace( 0 ) as $frame ) {
			if ( 'process_action' === $frame['function'] && isset( $frame['class'] ) && is_a( $frame['class'], 'ActionScheduler_Abstract_QueueRunner', true ) ) {
				return is_numeric( $frame['args'][0] ?? null ) ? (int) $frame['args'][0] : 0;
			}
		}

		return 0;
	}

	/**
	 * The store's actions for a query (one store query for 'ids'): ids, or objects keyed by id; null without the store API.
	 *
	 * @param array<string, mixed> $query  as_get_scheduled_actions() query.
	 * @param string               $format 'ids' or 'OBJECT'.
	 * @return array<int|string, mixed>|null
	 */
	private static function scheduled_actions( array $query, string $format ): ?array {
		return function_exists( 'as_get_scheduled_actions' ) ? (array) as_get_scheduled_actions( $query, $format ) : null;
	}

	/**
	 * Each args shape the job could be scheduled under: single-site, blog-id sentinel, busy-count sentinels.
	 *
	 * @param string               $job_id
	 * @param array<string, mixed> $base_args
	 * @param array<string, mixed> $state
	 * @return iterable<array<int, mixed>>
	 */
	private function candidate_arg_shapes( string $job_id, array $base_args, array $state ): iterable {
		yield [ $job_id, $base_args ];

		$has_blog = ! empty( $state['blog_id'] );

		if ( $has_blog ) {
			$with_blog                         = $base_args;
			$with_blog['__perflocale_blog_id'] = (int) $state['blog_id'];
			yield [ $job_id, $with_blog ];
		}

		// Type-busy retries add `__perflocale_type_busy_count`; 1..10 covers any chain (its delay saturates sooner).
		for ( $n = 1; $n <= 10; $n++ ) {
			$with_busy                                 = $base_args;
			$with_busy['__perflocale_type_busy_count'] = $n;
			yield [ $job_id, $with_busy ];

			if ( $has_blog ) {
				$with_busy_blog                         = $with_busy;
				$with_busy_blog['__perflocale_blog_id'] = (int) $state['blog_id'];
				yield [ $job_id, $with_busy_blog ];
			}
		}

		// Lock-busy retries add `__perflocale_lock_busy_count`; 1..20 matches the lock_busy_max_retries cap.
		for ( $n = 1; $n <= 20; $n++ ) {
			$with_lock_busy                                 = $base_args;
			$with_lock_busy['__perflocale_lock_busy_count'] = $n;
			yield [ $job_id, $with_lock_busy ];

			if ( $has_blog ) {
				$with_lock_busy_blog                         = $with_lock_busy;
				$with_lock_busy_blog['__perflocale_blog_id'] = (int) $state['blog_id'];
				yield [ $job_id, $with_lock_busy_blog ];
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_engine_name(): string {
		return 'action_scheduler';
	}
}
