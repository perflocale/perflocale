<?php
/**
 * Starting points recorded when Content ReSync is turned on.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\Jobs\ContentResyncJob;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A settings save that turns ReSync on queues the record-only run of "Also record translations that are up to date"
 * for every type and language, as the person who saved: only queued (a background job), never run in the request,
 * and a failure never fails the save. Loaded only by that save.
 *
 * @since 1.0.8.1
 */
final class StartPoints {

	/** The run was queued (or joined an identical one). */
	public const QUEUED = 'queued';

	/** The run could not be queued (rights, tables, queue). */
	public const FAILED = 'failed';

	/** The `perflocale/resync/record_on_enable` filter said no: the site records by hand. */
	public const SKIPPED = 'skipped';

	/** Time of the last switch-on whose run could not be queued (not autoloaded); a queued or finished run deletes it. */
	public const FAILED_OPTION = 'perflocale_resync_start_failed';

	/**
	 * The last save's answer, '' when it did not turn ReSync on or there was nothing to record.
	 *
	 * @var string
	 */
	private static string $last = '';

	/**
	 * After a settings write that stored `resync_enabled` on: queue the run when ReSync was off before and is on now.
	 *
	 * @param array<mixed> $before The row before the write.
	 * @return void
	 */
	public static function after_switch_on( array $before ): void {
		self::$last = '';

		// The filter may have kept ReSync on before, or keep it off now: only a real off-to-on queues.
		if ( ResyncSwitch::decide( $before ) ) {
			return;
		}

		ResyncSwitch::reset();

		if ( ! ResyncSwitch::on() ) {
			return;
		}

		/**
		 * Filters whether turning Content ReSync on records, in a background job, the translations that are up to date
		 * as starting points. False leaves it to "Also record translations that are up to date" (Translations > Update
		 * translations), for a large site that runs it at a quiet time.
		 *
		 * @hook perflocale/resync/record_on_enable
		 * @since 1.0.8.1
		 *
		 * @param bool $record Whether to queue the run. Default true; only false turns it off.
		 */
		if ( false === apply_filters( 'perflocale/resync/record_on_enable', true ) ) {
			self::$last = self::SKIPPED;

			return;
		}

		try {
			self::$last = self::queue();
		} catch ( \Throwable $e ) {
			self::$last = self::FAILED;
		}

		// Kept until a run is queued or finishes, so Site Health names a loss the notice of this request may not reach.
		if ( self::FAILED === self::$last ) {
			update_option( self::FAILED_OPTION, time(), false );
		} elseif ( self::QUEUED === self::$last && false !== get_option( self::FAILED_OPTION, false ) ) {
			delete_option( self::FAILED_OPTION );
		}
	}

	/**
	 * The last save's answer ({@see QUEUED}, {@see FAILED}, {@see SKIPPED} or '').
	 *
	 * @return string
	 */
	public static function last(): string {
		return self::$last;
	}

	/**
	 * The line a screen shows for an answer; '' for none.
	 *
	 * @param string $answer {@see last()}.
	 * @return string
	 */
	public static function text( string $answer ): string {
		if ( self::QUEUED === $answer ) {
			return __( 'Content ReSync is on. Translations that are up to date are now recorded in the background, so later changes to their sources can be resynced. Translations marked Outdated are left for you to update.', 'perflocale' );
		}

		if ( self::FAILED === $answer ) {
			return __( 'Content ReSync is on, but recording the translations that are up to date did not start. Run Translations > Update translations with "Also record translations that are up to date".', 'perflocale' );
		}

		if ( self::SKIPPED === $answer ) {
			return __( 'Content ReSync is on. This site records the translations that are up to date by hand: run Translations > Update translations with "Also record translations that are up to date".', 'perflocale' );
		}

		return '';
	}

	/**
	 * The Site Health result while FAILED_OPTION is set (SiteHealth registers it only then).
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health(): array {
		$at = Scalar::int( get_option( self::FAILED_OPTION, 0 ) );

		return [
			'label'       => __( 'Content ReSync could not record the translations that are up to date', 'perflocale' ),
			'status'      => 'recommended',
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time Content ReSync was turned on. */
					__( 'Content ReSync was turned on (%s), but the background job that records up-to-date translations did not start. Until it runs, later changes to their sources cannot be resynced.', 'perflocale' ),
					$at > 0 ? (string) wp_date( Scalar::str( get_option( 'date_format' ) ) . ' ' . Scalar::str( get_option( 'time_format' ) ), $at ) : __( 'unknown time', 'perflocale' )
				)
			) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-translations&perflocale_update=open' ) ) . '">' . esc_html__( 'Run Update translations with "Also record translations that are up to date"', 'perflocale' ) . '</a></p>',
			'test'        => 'perflocale_resync_start_points',
		];
	}

	/**
	 * Queue the record-only run over every type and active language in scope: always a background job (enqueue, never
	 * the inline run dispatch() may choose).
	 *
	 * @return string
	 */
	private static function queue(): string {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = Scalar::int( Scalar::prop( $plugin->lang_repo()->get_default(), 'id' ) );
		$langs   = [];

		foreach ( $plugin->lang_repo()->get_active() as $language ) {
			$id = Scalar::int( Scalar::prop( $language, 'id' ) );

			if ( $id > 0 && $id !== $default ) {
				$langs[] = $id;
			}
		}

		$types = \PerfLocale\Admin\ResyncLinks::scope_types();

		if ( [] === $langs || [] === $types ) {
			return '';
		}

		if ( ! Store::available() ) {
			return self::FAILED;
		}

		$args = ContentResyncJob::normalize_args(
			[
				'mode'         => ContentResyncJob::MODE_QUERY,
				'language_ids' => $langs,
				'query'        => [
					'post_types'     => $types,
					'outdated'       => false,
					'missing'        => false,
					'record_in_sync' => true,
				],
				'fill'         => '',
				'machine'      => false,
				'trigger'      => 'resync_bulk',
			]
		);

		$r = Dispatcher::enqueue( new ContentResyncJob(), $args );

		return in_array( $r['mode'], [ 'async', 'sync' ], true ) && ! isset( $r['error'] ) ? self::QUEUED : self::FAILED;
	}
}
