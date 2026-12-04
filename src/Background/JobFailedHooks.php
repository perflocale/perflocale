<?php
/**
 * The actions a background job's failure fires.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `perflocale/jobs/failed` on the failure paths without their own fire point, and `perflocale/jobs/ended_failed`, which
 * only the call that moved a job to failed for good fires. Loaded on a failure path only; nothing is read unless a
 * listener is hooked.
 *
 * @internal
 */
final class JobFailedHooks {

	/**
	 * Fire `perflocale/jobs/failed` for a failure that ended a run (or a queued job) outside WorkerRunner's fire points.
	 *
	 * @param string                       $job_id  Job identifier.
	 * @param string                       $type    Job type slug.
	 * @param \Throwable|string            $error   The failure, or its stored message.
	 * @param int                          $attempt The run's attempt (-1: unknown).
	 * @param array<string, int|null>|null $counts  Counts in memory; null reads the row.
	 * @return void
	 */
	public static function attempt( string $job_id, string $type, \Throwable|string $error, int $attempt = -1, ?array $counts = null ): void {
		if ( ! has_action( 'perflocale/jobs/failed' ) ) {
			return;
		}

		/** This action is documented in src/Background/WorkerRunner.php */
		do_action( 'perflocale/jobs/failed', $job_id, $type, self::error( $error ), $attempt, self::counts( $job_id, $counts ) );
	}

	/**
	 * Fire `perflocale/jobs/ended_failed`: called only by the call that made the job's final transition to failed.
	 *
	 * @param string                       $job_id  Job identifier.
	 * @param string                       $type    Job type slug.
	 * @param \Throwable|string            $error   The failure, or its stored message.
	 * @param int                          $attempt The last attempt (-1: unknown).
	 * @param array<string, int|null>|null $counts  Counts in memory; null reads the row.
	 * @return void
	 */
	public static function ended( string $job_id, string $type, \Throwable|string $error, int $attempt = -1, ?array $counts = null ): void {
		if ( ! has_action( 'perflocale/jobs/ended_failed' ) ) {
			return;
		}

		/**
		 * Fires once when a background job ends failed and no automatic retry follows (a Retry from the Jobs page starts
		 * again). `perflocale/jobs/failed` fires for every failed attempt.
		 *
		 * @hook perflocale/jobs/ended_failed
		 * @since 1.0.8.1
		 *
		 * @param string     $job_id  Identifier of the failed job.
		 * @param string     $type    Job type slug.
		 * @param \Throwable $error   The failure: its message, and its code when the cause set one.
		 * @param array      $context `attempt` (int, -1 unknown), `processed` and `failed` (int, or null when unknown).
		 */
		do_action( 'perflocale/jobs/ended_failed', $job_id, $type, self::error( $error ), [ 'attempt' => $attempt ] + self::counts( $job_id, $counts ) );
	}

	/**
	 * Both actions, for a failure that ended a job outside a run (a queued job, a gone worker, the stuck sweep); the
	 * type and the count are read from the row. Callers check has_action() first.
	 *
	 * @param string            $job_id Job identifier.
	 * @param \Throwable|string $error  The failure, or its stored message.
	 * @return void
	 */
	public static function both( string $job_id, \Throwable|string $error ): void {
		$row    = JobState::get( $job_id );
		$type   = is_string( $row['type'] ?? null ) ? $row['type'] : '';
		$counts = [ 'processed' => is_int( $row['processed'] ?? null ) ? $row['processed'] : null ];
		$error  = self::error( $error );

		self::attempt( $job_id, $type, $error, -1, $counts );
		self::ended( $job_id, $type, $error, -1, $counts );
	}

	/**
	 * The failure as a Throwable (the actions' third argument).
	 *
	 * @param \Throwable|string $error The failure, or its stored message.
	 * @return \Throwable
	 */
	private static function error( \Throwable|string $error ): \Throwable {
		return $error instanceof \Throwable ? $error : new \RuntimeException( $error );
	}

	/**
	 * The counts: those given, else the row's `processed` (failed items are not stored apart).
	 *
	 * @param string                       $job_id Job identifier.
	 * @param array<string, int|null>|null $counts Counts in memory.
	 * @return array{processed: int|null, failed: int|null}
	 */
	private static function counts( string $job_id, ?array $counts ): array {
		if ( null === $counts ) {
			$row    = JobState::get( $job_id );
			$counts = [ 'processed' => is_int( $row['processed'] ?? null ) ? $row['processed'] : null ];
		}

		return [
			'processed' => $counts['processed'] ?? null,
			'failed'    => $counts['failed'] ?? null,
		];
	}
}
