<?php
/**
 * Per-name edits of WordPress's `notoptions` cache.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's only writer of WordPress's `notoptions` list.
 *
 * Without a persistent cache the list is request-local and is edited per name. With one it is never written (the cache
 * has no compare-and-set, so a written copy can restore a stale entry): unlist() only deletes it.
 */
final class NotOptions {

	/**
	 * Take $names out of `notoptions`. With a persistent cache: delete the list when the shared read lists one of them
	 * or is not a list (unknown is not absent).
	 *
	 * @since 1.0.8.1 Never writes the list with a persistent cache.
	 * @param string[] $names Option names.
	 * @return void
	 */
	public static function unlist( array $names ): void {
		$names = array_fill_keys( $names, true );

		if ( ! wp_using_ext_object_cache() ) {
			$list = wp_cache_get( 'notoptions', 'options', true );

			if ( is_array( $list ) && [] !== array_intersect_key( $list, $names ) ) {
				wp_cache_set( 'notoptions', array_diff_key( $list, $names ), 'options' );
			}

			return;
		}

		$shared = wp_cache_get( 'notoptions', 'options', true );

		if ( ! is_array( $shared ) || [] !== array_intersect_key( $shared, $names ) ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Add $names to this request's `notoptions`, as delete_option() does; nothing with a persistent cache (core lists
	 * them on its next miss).
	 *
	 * @since 1.0.8.1
	 * @param string[] $names Option names.
	 * @return void
	 */
	public static function list_local( array $names ): void {
		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$list = wp_cache_get( 'notoptions', 'options' );

		wp_cache_set( 'notoptions', array_fill_keys( $names, true ) + ( is_array( $list ) ? $list : [] ), 'options' );
	}
}
