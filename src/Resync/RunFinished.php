<?php
/**
 * The public action of a finished or stopped ReSync run.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when `perflocale/resync/finished` has a listener.
 *
 * @internal
 */
final class RunFinished {

	/** The counts the summary carries. */
	private const COUNTS = [ 'pairs', 'applied', 'held', 'unchanged', 'outdated', 'confirmed', 'filled', 'created', 'skipped', 'skipped_permission', 'busy', 'failed', 'not_processed', 'needs_mt', 'needs_estimate' ];

	/**
	 * Runs announced in this request, so a second end of one run fires nothing.
	 *
	 * @var array<string, true>
	 */
	private static array $fired = [];

	/**
	 * Fire the action for a run's end (not a dry run).
	 *
	 * @param array<string, mixed> $result The run's result.
	 * @param array<string, mixed> $args   Its normalised arguments.
	 * @return void
	 */
	public static function fire( array $result, array $args ): void {
		$run_id = Scalar::str( $result['run_id'] ?? '' );
		$key    = get_current_blog_id() . ':' . $run_id;

		if ( '' === $run_id || isset( self::$fired[ $key ] ) ) {
			return;
		}

		self::$fired[ $key ] = true;
		$summary             = [];

		foreach ( self::COUNTS as $count ) {
			$summary[ $count ] = Scalar::int( $result[ $count ] ?? 0 );
		}

		$summary += [
			'stopped'     => Scalar::str( $result['stopped'] ?? '' ),
			'run_failed'  => ! empty( $result['run_failed'] ),
			'first_error' => Scalar::str( $result['first_error'] ?? '' ),
			'trigger'     => Scalar::str( $args['trigger'] ?? '' ),
			'user_id'     => get_current_user_id(),
		];

		// The run is over: a listener that throws changes nothing.
		try {
			/**
			 * Fires once when a Content ReSync run ends: finished, canceled, stopped early (monthly limit, provider
			 * unavailable or without credit, an import) or refused at its start. An inline run, or the last slice of a background run; a press
			 * whose rest went to the background is reported there, with that part's counts.
			 *
			 * @hook perflocale/resync/finished
			 * @since 1.0.8.1
			 *
			 * @param string               $run_id  The job id of a background run, the run id of an inline one.
			 * @param array<string, mixed> $summary Counts (applied, held, failed, not_processed, ...), `stopped` ('', limit,
			 *                                      provider_unavailable, provider_no_credit, provider_quota_used, budget, import, db_error,
			 *                                      canceled), `run_failed`, `first_error`, `trigger` and `user_id` (who started
			 *                                      it).
			 * @param array<string, mixed> $args    The run's arguments (mode, language_ids, source_ids or query).
			 */
			do_action( 'perflocale/resync/finished', $run_id, $summary, $args );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( sprintf( 'PerfLocale: a perflocale/resync/finished listener failed for run %s: %s', $run_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log; the run is unchanged.
			}
		}
	}
}
