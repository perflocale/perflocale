<?php
/**
 * The SEO Framework's stored sitemaps.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when The SEO Framework (TSF) clears its sitemap cache.
 */
final class TsfSitemapCache {

	/**
	 * `the_seo_framework_cleared_sitemap_transients`: TSF stores one sitemap per locale and cleared the current one's; clear
	 * every active language's, as its own multilingual integrations do.
	 *
	 * @return void
	 */
	public static function clear_all_languages(): void {
		$list   = [ 'The_SEO_Framework\\Sitemap\\Registry', 'get_sitemap_endpoint_list' ];
		$prefix = [ 'The_SEO_Framework\\Sitemap\\Cache', 'get_transient_prefix' ];

		$prefix = is_callable( $prefix ) ? call_user_func( $prefix ) : null;

		if ( ! is_string( $prefix ) || ! is_callable( $list ) ) {
			return;
		}

		$blog   = get_current_blog_id();
		$caches = [];

		foreach ( (array) call_user_func( $list ) as $id => $endpoint ) {
			$cache = is_array( $endpoint ) ? $endpoint['cache_id'] ?? $id : $id;

			if ( is_string( $cache ) && '' !== $cache ) {
				$caches[ $cache ] = true;
			}
		}

		foreach ( Plugin::get_instance()->lang_repo()->get_active() as $language ) {
			$locale = $language->locale ?? '';

			foreach ( is_string( $locale ) && '' !== $locale ? array_keys( $caches ) : [] as $cache ) {
				/** @var string $locale Else the list is empty. */
				delete_transient( "{$prefix}{$cache}_{$blog}_{$locale}" );
			}
		}
	}
}
