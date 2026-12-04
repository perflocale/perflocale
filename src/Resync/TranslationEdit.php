<?php
/**
 * The public action of a person's edit of a translation's text.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Admin\ResyncLinks;
use PerfLocale\Automation\ChangeService;
use PerfLocale\Translation\SaveScope;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when `perflocale/resync/translation_edited` has a listener.
 *
 * @internal
 */
final class TranslationEdit {

	/**
	 * Edits announced in this request ("blog:post:hash"), so a save that runs twice fires once.
	 *
	 * @var array<string, true>
	 */
	private static array $fired = [];

	/**
	 * Fire the action for a save that changed a translation's title, content or excerpt, unless ReSync, machine
	 * translation or a copy update wrote it; only while ReSync is on and covers its source.
	 *
	 * @param \WP_Post $after  The translation after the save.
	 * @param \WP_Post $before The translation before it.
	 * @return void
	 */
	public static function fire( \WP_Post $after, \WP_Post $before ): void {
		$id   = (int) $after->ID;
		$hash = Store::content_hash( $after->post_title, $after->post_content, $after->post_excerpt );

		if ( $id <= 0 || $hash === Store::content_hash( $before->post_title, $before->post_content, $before->post_excerpt )
			|| in_array( $after->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) || wp_is_post_revision( $id ) ) {
			return;
		}

		// ReSync's writes run inside ChangeService::writing(); machine translation and copy updates claim the save.
		if ( ( class_exists( ChangeService::class, false ) && ChangeService::is_writing_post( $id ) )
			|| ( class_exists( SaveScope::class, false ) && SaveScope::claimed( $id ) ) ) {
			return;
		}

		$key = get_current_blog_id() . ':' . $id . ':' . $hash;

		if ( isset( self::$fired[ $key ] ) || ! ResyncSwitch::on() ) {
			return;
		}

		$map    = GroupLinks::of( $id );
		$dslug  = Scalar::str( Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->get_default(), 'slug' ) );
		$source = '' === $dslug ? 0 : Scalar::int( $map[ $dslug ] ?? 0 );
		$lang   = Scalar::str( array_search( $id, $map, true ) );
		$spost  = $source > 0 && $source !== $id ? get_post( $source ) : null;

		if ( '' === $lang || ! $spost instanceof \WP_Post || ! ResyncLinks::covers( $spost ) ) {
			return;
		}

		self::$fired[ $key ] = true;

		// The save is done: a listener that throws changes nothing.
		try {
			/**
			 * Fires after a person's save changed a translation's title, content or excerpt (admin, block editor, REST,
			 * WP-CLI), while Content ReSync is on and covers its source. Not for ReSync's own writes, machine translation
			 * or a copy update. Once per edit.
			 *
			 * @hook perflocale/resync/translation_edited
			 * @since 1.0.8.1
			 *
			 * @param int    $translation_id The translation.
			 * @param int    $source_id      Its default-language source.
			 * @param string $language       The translation's language slug.
			 * @param int    $user_id        Who saved it (0 without a logged-in user, for example WP-CLI without --user).
			 */
			do_action( 'perflocale/resync/translation_edited', $id, $source, $lang, get_current_user_id() );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( sprintf( 'PerfLocale: a perflocale/resync/translation_edited listener failed for post %d: %s', $id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only log; the save is unchanged.
			}
		}
	}
}
