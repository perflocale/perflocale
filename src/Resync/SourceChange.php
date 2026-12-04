<?php
/**
 * The public action of a source change that made ReSync pairs Outdated.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Admin\ResyncLinks;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when `perflocale/resync/source_changed` has a listener.
 *
 * @internal
 */
final class SourceChange {

	/**
	 * Fire the action for a source whose translations were just marked Outdated, while ReSync is on and covers it.
	 *
	 * @param int    $source_id The default-language post.
	 * @param string $reason    Why: `content`.
	 * @return void
	 */
	public static function fire( int $source_id, string $reason ): void {
		if ( ! ResyncSwitch::on() ) {
			return;
		}

		$languages = [];

		foreach ( GroupLinks::of( $source_id ) as $slug => $post_id ) {
			if ( $post_id !== $source_id ) {
				$languages[] = $slug;
			}
		}

		sort( $languages );
		self::emit( $source_id, $languages, $reason );
	}

	/**
	 * Fire the action for one translation a Sync Fields check just marked Outdated (reason `sync_fields`).
	 *
	 * @param int    $translation_id The translation marked.
	 * @param string $reason         Why: `sync_fields`.
	 * @return void
	 */
	public static function fire_for_translation( int $translation_id, string $reason ): void {
		if ( ! ResyncSwitch::on() ) {
			return;
		}

		$map    = GroupLinks::of( $translation_id );
		$dslug  = Scalar::str( Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->get_default(), 'slug' ) );
		$source = '' === $dslug ? 0 : Scalar::int( $map[ $dslug ] ?? 0 );
		$slug   = Scalar::str( array_search( $translation_id, $map, true ) );

		if ( $source > 0 && $source !== $translation_id && '' !== $slug ) {
			self::emit( $source, [ $slug ], $reason );
		}
	}

	/**
	 * Fire `perflocale/resync/source_changed` when the source is covered and languages were marked.
	 *
	 * @param int          $source_id The default-language post.
	 * @param list<string> $languages Marked translations' slugs, sorted.
	 * @param string       $reason    Why.
	 * @return void
	 */
	private static function emit( int $source_id, array $languages, string $reason ): void {
		$source = [] === $languages ? null : get_post( $source_id );

		if ( ! $source instanceof \WP_Post || ! ResyncLinks::covers( $source ) ) {
			return;
		}

		// The flags are written: a listener that throws changes nothing.
		try {
			/**
			 * Fires after a source's translations were marked Outdated, while Content ReSync is on and covers the source
			 * (admin, REST and WP-CLI saves): a save of the source that changed its text (`content`, every marked
			 * language at once), or a Sync Fields value a save could not copy (`sync_fields`, one call per translation).
			 * Code or other plugins can start a run with \PerfLocale\Resync\Runs::start().
			 *
			 * @hook perflocale/resync/source_changed
			 * @since 1.0.8.1
			 *
			 * @param int          $source_id   The default-language post.
			 * @param string       $object_type `post`.
			 * @param list<string> $languages   Slugs of the translations marked Outdated, sorted.
			 * @param string       $reason      `content` or `sync_fields` (compare: more may follow).
			 */
			do_action( 'perflocale/resync/source_changed', $source_id, 'post', $languages, $reason );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( sprintf( 'PerfLocale: a perflocale/resync/source_changed listener failed for post %d: %s', $source_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log; the save is unchanged.
			}
		}
	}
}
