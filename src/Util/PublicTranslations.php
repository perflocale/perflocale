<?php
/**
 * The $public_only filter of perflocale()->translations() and translations_many(), loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the translation-group members every visitor can see.
 */
final class PublicTranslations {

	/**
	 * Keep is_post_publicly_viewable() members (published, viewable post type) in an active language, reading every
	 * such member in one query. A failed language read keeps none.
	 *
	 * Not read_post: core denies it to logged-out visitors.
	 *
	 * @param array<int, array<string, int>> $maps Maps of language slug => post id.
	 * @return array<int, array<string, int>>
	 */
	public static function filter( array $maps ): array {
		$plugin = \PerfLocale\Plugin::get_instance();
		$active = $plugin->has( 'lang_repo' ) ? $plugin->lang_repo()->get_slug_map() : [];
		$maps   = array_map( static fn( array $map ): array => array_intersect_key( $map, $active ), $maps );

		_prime_post_caches( array_unique( array_merge( [], ...array_map( 'array_values', array_values( $maps ) ) ) ), false, false );

		return array_map( static fn( array $map ): array => array_filter( $map, 'is_post_publicly_viewable' ), $maps );
	}
}
