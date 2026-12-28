<?php
/**
 * Domain-mode host map, required only on domain-mode requests.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one host => language map every host reader uses, and the languages it serves.
 *
 * @since 1.0.8.1
 */
final class HostMap {

	/**
	 * Per blog: the inputs the map was built from (default, home, domains, active slug map), and the map.
	 *
	 * @var array<int, array{0: array<int, mixed>, 1: array<string, string>}>
	 */
	private static array $memo = [];

	/**
	 * Host => slug: default first, then language order, first claim wins; the home host serves the default unless a row
	 * claims it. Port-stripped, lower case. Built once per request; a changed default, home, domain or language rebuilds it
	 * (no hooks).
	 *
	 * @return array<string, string>
	 */
	public static function hosts(): array {
		$plugin  = Plugin::get_instance();
		$default = $plugin->router()->get_default_language();
		$default = isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';
		$home    = get_option( 'home' );
		$domains = $plugin->settings()->get_language_domains();
		$map     = $plugin->lang_repo()->get_slug_map();
		$in      = [ $default, $home, $domains, $map ];
		$blog    = get_current_blog_id();

		// The slug map as cached: an unchanged one is the same array, so the warm check copies nothing.
		if ( isset( self::$memo[ $blog ] ) && self::$memo[ $blog ][0] === $in ) {
			return self::$memo[ $blog ][1];
		}

		$hosts               = self::build( $default, is_string( $home ) ? (string) wp_parse_url( $home, PHP_URL_HOST ) : '', $domains, array_keys( $map ) );
		self::$memo[ $blog ] = [ $in, $hosts ];

		return $hosts;
	}

	/**
	 * The language of the host a request asked for: the exact one, else the same host with www. added or removed (as core's
	 * canonical redirect treats them). Not after a switch to another site: the request's host is not that site's.
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $host Normalised host.
	 * @return string|null
	 */
	public static function slug( string $host ): ?string {
		$hosts = self::hosts();

		if ( isset( $hosts[ $host ] ) || ( is_multisite() && ms_is_switched() ) ) {
			return $hosts[ $host ] ?? null;
		}

		return $hosts[ str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host ] ?? null;
	}

	/**
	 * The host map of these inputs: default first, then these slugs in order, first claim wins; the home host serves the
	 * default unless a row claims it. The settings save judges a map with this same function.
	 *
	 * @param string                 $default_slug Default language slug.
	 * @param string                 $home_host    Host of the home URL.
	 * @param array<string, mixed>   $domains      Slug => stored domain.
	 * @param array<int, string|int> $slugs        Active slugs in language order.
	 * @return array<string, string>
	 */
	public static function build( string $default_slug, string $home_host, array $domains, array $slugs ): array {
		require_once __DIR__ . '/BrowserUrl.php';

		// A row is read as the links write it: one they would write blank claims no host.
		$hosts = [ LanguageRouter::normalize_host( BrowserUrl::authority( $domains[ $default_slug ] ?? '' ) ) => $default_slug ];

		// The default is already in: each slug is normalised once (this runs on every domain-mode request).
		foreach ( $slugs as $slug ) {
			$slug = (string) $slug;

			if ( $slug !== $default_slug ) {
				$hosts += [ LanguageRouter::normalize_host( BrowserUrl::authority( $domains[ $slug ] ?? '' ) ) => $slug ];
			}
		}

		$hosts += [ LanguageRouter::normalize_host( $home_host ) => $default_slug ];

		// A blank domain or home claims no host.
		unset( $hosts[''] );

		return $hosts;
	}

	/**
	 * These languages without those no host serves.
	 *
	 * @param array<int, object> $languages Language rows.
	 * @return array<int, object>
	 */
	public static function routable( array $languages ): array {
		$served = array_flip( self::hosts() );

		return array_values( array_filter( $languages, static fn( object $lang ): bool => is_string( $lang->slug ?? null ) && isset( $served[ $lang->slug ] ) ) );
	}
}
