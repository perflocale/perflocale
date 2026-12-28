<?php
/**
 * WP-Cron job runner.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runner used without Action Scheduler or when `background_engine` forces WP-Cron.
 *
 * WP-Cron has no claim, lock or retry: JobLock and the worker's backoff cover those.
 */
final class WpCronRunner implements JobRunnerInterface {

	/**
	 * {@inheritDoc}
	 */
	public function enqueue( string $hook, array $args, string $job_id ): string {
		// Runs on the next cron tick, which on a quiet site can be minutes away.
		self::schedule_or_throw( time() + 1, $hook, [ $job_id, JobRunnerFactory::queued_args( $args, $hook ) ] );
		return $job_id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function schedule( int $timestamp, string $hook, array $args, string $job_id ): string {
		self::schedule_or_throw( max( time(), $timestamp ), $hook, [ $job_id, JobRunnerFactory::queued_args( $args, $hook ) ] );
		return $job_id;
	}

	/**
	 * Schedule one cron event and throw when scheduling fails, so the caller logs it or fails the row (the event may
	 * still be stored). A duplicate-event error counts as success (double resume, busy reschedule).
	 *
	 * @param int               $timestamp When to run.
	 * @param string            $hook      Cron hook.
	 * @param array<int, mixed> $args      Hook args.
	 * @return void
	 * @throws \RuntimeException When scheduling genuinely fails.
	 */
	private static function schedule_or_throw( int $timestamp, string $hook, array $args ): void {
		$scheduled = wp_schedule_single_event( $timestamp, $hook, $args, true );

		if ( $scheduled === true ) {
			return;
		}

		if ( is_wp_error( $scheduled ) && $scheduled->get_error_code() === 'duplicate_event' ) {
			return;
		}

		$message = is_wp_error( $scheduled ) ? $scheduled->get_error_message() : 'wp_schedule_single_event returned false';

		throw new \RuntimeException( esc_html( 'Failed to schedule cron event: ' . $message ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Clears every queued occurrence of the job's event (pause, busy and retry reschedules can queue several).
	 */
	public function cancel( string $job_id ): bool {
		$state = JobState::get( $job_id );

		if ( ! $state || empty( $state['hook'] ) ) {
			return false;
		}

		$hook    = (string) $state['hook'];
		$cleared = false;

		// Found by the job id: an event queued before 1.0.8.3 holds the full args.
		foreach ( $this->scheduled_events_for_job( $hook, $job_id ) as $event ) {
			wp_unschedule_event( $event['ts'], $hook, $event['args'] );
			$cleared = true;
		}

		return $cleared;
	}

	/**
	 * Every pending cron event under $hook whose first argument is $job_id, as a flat list: one timestamp can hold
	 * several arg shapes of the same job, which a timestamp-keyed map would collapse.
	 *
	 * @param string $hook   Worker hook.
	 * @param string $job_id Job UUID (always args[0] per schedule()).
	 * @return array<int, array{ts:int, args:array<int, mixed>}>
	 */
	private function scheduled_events_for_job( string $hook, string $job_id ): array {
		$cron = _get_cron_array();
		$out  = [];

		if ( ! is_array( $cron ) ) {
			return $out;
		}

		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}

			foreach ( $hooks[ $hook ] as $event ) {
				$event_args = ( isset( $event['args'] ) && is_array( $event['args'] ) ) ? $event['args'] : [];

				if ( ( $event_args[0] ?? null ) === $job_id ) {
					$out[] = [
						'ts'   => (int) $timestamp,
						'args' => $event_args,
					];
				}
			}
		}

		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * A failed row read or an unreadable cron option answers true: the caller leaves the job to the watchdog.
	 */
	public function is_scheduled( string $job_id ): bool {
		$state = JobState::get( $job_id );

		if ( ! is_array( $state ) ) {
			return JobState::last_read_failed();
		}

		return false !== $this->probe( $job_id, $state );
	}

	/**
	 * Whether the job has an event, from a row the caller read; null when the cron array gives no answer (empty: a
	 * site always has core events).
	 *
	 * @param string               $job_id Job UUID.
	 * @param array<string, mixed> $state  The job row.
	 * @return bool|null
	 */
	public function probe( string $job_id, array $state ): ?bool {
		$cron = _get_cron_array();

		if ( empty( $state['hook'] ) || empty( $cron ) ) {
			return null;
		}

		return [] !== $this->scheduled_events_for_job( (string) $state['hook'], $job_id );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_engine_name(): string {
		return 'wp_cron';
	}
}
