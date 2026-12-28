<?php
/**
 * The language of a post named by a request.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One rule for add-ons that read the language of a posted post ID (a form's AJAX submit). Loaded on such a submit only.
 */
final class ActivePostLanguage {

	/**
	 * The post's language while it is active and the visitor may read the post, else null.
	 *
	 * @param int $post_id Post ID from the request.
	 * @return object|null Language row.
	 */
	public static function of( int $post_id ): ?object {
		if ( $post_id <= 0 || ( ! is_post_publicly_viewable( $post_id ) && ! current_user_can( 'read_post', $post_id ) ) ) {
			return null;
		}

		$plugin   = Plugin::get_instance();
		$language = ( new PostTranslationManager( $plugin->cache(), $plugin->settings() ) )->detect_post_language( $post_id );

		if ( ! is_object( $language ) || ! isset( $language->slug, $language->id ) || ! is_string( $language->slug ) || ! is_numeric( $language->id ) ) {
			return null;
		}

		// The link outlives the activation, and a slug can move to another language: the same row must be active.
		$active = $plugin->lang_repo()->get_slug_map()[ $language->slug ] ?? null;

		return null !== $active && isset( $active->id ) && is_numeric( $active->id ) && (int) $active->id === (int) $language->id ? $language : null;
	}
}
