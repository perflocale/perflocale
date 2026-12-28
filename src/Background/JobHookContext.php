<?php
/**
 * The context array the job end actions pass as their last argument.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the job end actions' context from the job row. Loaded only when such an action has a listener; never carries
 * args, results, errors or log text, which can hold content or keys.
 *
 * @internal
 */
final class JobHookContext {

	/**
	 * Log key prefix JobState::cancel() stores with the acting user's id.
	 */
	public const CANCELED_BY = 'canceled_by:';

	/**
	 * The context for a job's end action: one row read when $row is null.
	 *
	 * @param string                       $job_id Job identifier.
	 * @param array<string, mixed>|null    $row    The hydrated row (JobState::get()) when in memory.
	 * @param array<string, int|null>|null $counts Counts in memory; null takes the row's `processed`.
	 * @return array{engine: string, blog_id: int, created_by: int, attempts: int, started_at: int, ended_at: int, duration_s: int, counts: array{processed: int|null, failed: int|null}, canceled_by?: int}
	 */
	public static function for( string $job_id, ?array $row = null, ?array $counts = null ): array {
		if ( null === $row ) {
			$row = JobState::get( $job_id ) ?? [];
		}

		$int     = static fn ( string $key ): int => is_int( $row[ $key ] ?? null ) ? $row[ $key ] : 0;
		$started = $int( 'started_at' );
		$ended   = $int( 'completed_at' ) > 0 ? $int( 'completed_at' ) : time();
		$counts ??= [ 'processed' => is_int( $row['processed'] ?? null ) ? $row['processed'] : null ];

		$context = [
			'engine'     => 'action_scheduler' === ( $row['engine'] ?? null ) ? 'action_scheduler' : 'wp_cron',
			'blog_id'    => $int( 'blog_id' ),
			'created_by' => $int( 'created_by' ),
			'attempts'   => $int( 'attempts' ),
			'started_at' => $started,
			'ended_at'   => $ended,
			'duration_s' => $started > 0 ? max( 0, $ended - $started ) : 0,
			'counts'     => [
				'processed' => $counts['processed'] ?? null,
				'failed'    => $counts['failed'] ?? null,
			],
		];

		if ( 'canceled' === ( $row['status'] ?? null ) ) {
			$context['canceled_by'] = self::canceled_by( is_array( $row['log'] ?? null ) ? $row['log'] : [], $int( 'completed_at' ) );
		}

		return $context;
	}

	/**
	 * When a user canceled a job, from its stored log.
	 *
	 * @param string $log  The log column.
	 * @param int    $user User id.
	 * @return list<int> Unix times.
	 */
	public static function canceled_at( string $log, int $user ): array {
		$entries = json_decode( $log, true );
		$times   = [];

		foreach ( is_array( $entries ) ? $entries : [] as $entry ) {
			if ( is_array( $entry ) && self::CANCELED_BY . $user === ( $entry['k'] ?? null ) && is_int( $entry['t'] ?? null ) ) {
				$times[] = $entry['t'];
			}
		}

		return $times;
	}

	/**
	 * The user id JobState::cancel() logged (0: system or unknown).
	 *
	 * @param array<int|string, mixed> $log   The decoded log.
	 * @param int                      $ended When this cancel ended the job: an older line is of a run retried since.
	 * @return int
	 */
	private static function canceled_by( array $log, int $ended ): int {
		foreach ( array_reverse( $log ) as $entry ) {
			$key = is_array( $entry ) && is_string( $entry['k'] ?? null ) ? $entry['k'] : '';

			if ( str_starts_with( $key, self::CANCELED_BY ) ) {
				if ( $ended > ( is_int( $entry['t'] ?? null ) ? $entry['t'] : 0 ) ) {
					return 0;
				}

				return max( 0, (int) substr( $key, strlen( self::CANCELED_BY ) ) );
			}
		}

		return 0;
	}
}
