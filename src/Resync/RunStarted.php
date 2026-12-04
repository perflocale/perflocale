<?php
/**
 * The public action of a ReSync run that begins.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when `perflocale/resync/started` has a listener.
 *
 * @internal
 */
final class RunStarted {

	/**
	 * Runs announced in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $fired = [];

	/**
	 * Fire the action once for a run that begins its first pair batch (not a dry run).
	 *
	 * @param string               $run_id The run's id.
	 * @param array<string, mixed> $args   Its normalised arguments.
	 * @return void
	 */
	public static function fire( string $run_id, array $args ): void {
		$key = get_current_blog_id() . ':' . $run_id;

		if ( '' === $run_id || isset( self::$fired[ $key ] ) ) {
			return;
		}

		self::$fired[ $key ] = true;

		// A listener that throws does not stop the run.
		try {
			/**
			 * Fires once when a Content ReSync run begins, after its start checks: in the press's request for an inline
			 * run, or in the first slice of a background run. `perflocale/resync/finished` reports its end.
			 *
			 * @hook perflocale/resync/started
			 * @since 1.0.8.1
			 *
			 * @param string               $run_id  The job id of a background run, the run id of an inline one.
			 * @param array<string, mixed> $args    The run's arguments (mode, language_ids, source_ids or query, trigger).
			 * @param int                  $user_id Who started it.
			 */
			do_action( 'perflocale/resync/started', $run_id, $args, get_current_user_id() );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( sprintf( 'PerfLocale: a perflocale/resync/started listener failed for run %s: %s', $run_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log; the run is unchanged.
			}
		}
	}
}
