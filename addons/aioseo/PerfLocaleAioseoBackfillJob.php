<?php
/**
 * One-time fill of AIOSEO rows of existing translations.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

use PerfLocale\Background\AbstractJob;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\OneTimeDispatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the SEO text of translations made before PerfLocale wrote AIOSEO's rows, once per blog: until then AIOSEO's
 * next save of such a post empties it. With `again` it tries only the posts whose read or write failed, and leaves the
 * state alone.
 */
final class PerfLocaleAioseoBackfillJob extends AbstractJob {

	/**
	 * The blog's state (OneTimeDispatch forms). A failed read is never done.
	 */
	public const OPTION = 'perflocale_aioseo_text_backfill';

	/**
	 * Job type.
	 */
	public const TYPE = 'aioseo_text_backfill';

	/**
	 * Capability of a user who may run it.
	 */
	private const CAPABILITY = 'manage_options';

	/**
	 * Translations read per page.
	 */
	private const PAGE = 50;

	/**
	 * Seconds of work per slice.
	 */
	private const SLICE_SECONDS = 10;

	/** {@inheritDoc} */
	public function get_type(): string {
		return self::TYPE;
	}

	/** {@inheritDoc} */
	public function get_required_capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * {@inheritDoc}
	 *
	 * `system`: queued by the plugin's update or the daily jobs GC, whoever the user is; 'exist' is what user 0 holds.
	 */
	public function required_capability_for( array $args ): string {
		return empty( $args['system'] ) ? self::CAPABILITY : 'exist';
	}

	/** {@inheritDoc} */
	public function runs_without_user(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function get_default_threshold(): int {
		return 0;
	}

	/** {@inheritDoc} */
	public function supports_continuation(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Result: `read`, `updated` and `failed` counts, and `after` (the resume point). A post that fails does not stop the
	 * others and is noted for another try.
	 *
	 * @param array<string, mixed> $args     Worker args (`__perflocale_slice` from the worker).
	 * @param callable             $progress Progress reporter.
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException When translations could not be read.
	 */
	public function execute( array $args, callable $progress ): array {
		require_once __DIR__ . '/PerfLocaleAioseoRows.php';

		$slice  = is_array( $args['__perflocale_slice'] ?? null ) ? $args['__perflocale_slice'] : [];
		$resume = is_array( $slice['resume'] ?? null ) ? $slice['resume'] : [];
		$count  = static fn( string $key ): int => is_numeric( $resume[ $key ] ?? null ) ? (int) $resume[ $key ] : 0;
		$result = [
			'read'    => $count( 'read' ),
			'updated' => $count( 'updated' ),
			'failed'  => $count( 'failed' ),
			'after'   => $count( 'after' ),
		];
		$sliced = [] !== $slice;
		$again  = ! empty( $args['again'] );
		$until  = microtime( true ) + self::SLICE_SECONDS;

		do {
			$page = $again ? \PerfLocaleAioseoRows::waiting( $result['after'], self::PAGE ) : \PerfLocaleAioseoRows::candidates( $result['after'], self::PAGE );

			if ( null === $page ) {
				throw new \RuntimeException( esc_html__( 'The SEO texts of the translations could not be read. The update runs again from a later admin page view.', 'perflocale' ) );
			}

			foreach ( $page as $post_id ) {
				$filled = \PerfLocaleAioseoRows::backfill( $post_id, $again );

				++$result['read'];
				$result['after']    = $post_id;
				$result['updated'] += true === $filled ? 1 : 0;
				$result['failed']  += null === $filled ? 1 : 0;

				if ( $sliced && microtime( true ) >= $until ) {
					break 2;
				}
			}

			$more = count( $page ) === self::PAGE;
			$progress( $result['read'], $result['read'] + ( $more ? self::PAGE : 0 ) );

			if ( ! $more ) {
				if ( ! $again ) {
					update_option( self::OPTION, 'done:' . time(), true );
				}

				return $result;
			}
		} while ( ! $sliced || microtime( true ) < $until );

		$result['__perflocale_continue'] = true;

		return $result;
	}

	/**
	 * The update, `admin_init` or the daily jobs GC: queue the pass once per blog, and again when its job was canceled, is gone or failed a day ago.
	 *
	 * @param string $state  Stored state.
	 * @param bool   $system Queued by the plugin's update or the daily jobs GC, whoever the user is.
	 * @return void
	 */
	public static function maybe_dispatch( string $state, bool $system = false ): void {
		OneTimeDispatch::maybe_dispatch(
			self::OPTION,
			$state,
			$system ? 'exist' : self::CAPABILITY,
			DAY_IN_SECONDS,
			false,
			static function ( string $claim ) use ( $system ): void {
				$queued = Dispatcher::enqueue( new self(), $system ? [ 'system' => true ] : [] );

				// Not queued (a veto filter, a refused dispatch): the next admin request tries again.
				OneTimeDispatch::publish( self::OPTION, $claim, $queued['job_id'] ?? '' );
			}
		);
	}
}
