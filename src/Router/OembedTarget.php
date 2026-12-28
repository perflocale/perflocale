<?php
/**
 * The oEmbed target of a URL the request language could not resolve.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by UrlConverter::resolve_oembed_post_id() (oEmbed requests and same-site embeds only).
 * Out of the always-loaded classmap (tools/build-classmap.php).
 *
 * @internal
 */
final class OembedTarget {

	/**
	 * Resolve a URL WordPress could not resolve to its post ID for oEmbed.
	 *
	 * WordPress's url_to_postid() is scoped to the request language, so retry with scoping suspended (removed in finally,
	 * or a caught exception leaves the request unscoped), then try a language root.
	 *
	 * @param string         $url      The requested URL.
	 * @param LanguageRouter $router   Router.
	 * @param Settings       $settings Settings.
	 * @param string         $home_url Home URL without PerfLocale's filter.
	 * @return int Post ID, or 0.
	 */
	public static function resolve( string $url, LanguageRouter $router, Settings $settings, string $home_url ): int {
		$suspend = static fn(): bool => true;
		add_filter( 'perflocale/query/include_all_languages', $suspend, 99 );

		try {
			$resolved = url_to_postid( $url );
		} finally {
			remove_filter( 'perflocale/query/include_all_languages', $suspend, 99 );
		}

		if ( $resolved > 0 ) {
			return (int) $resolved;
		}

		return self::front_page_for_language_root( $url, $router, $settings, $home_url );
	}

	/**
	 * Static front page shown at the language root a URL addresses.
	 *
	 * The default language gives page_on_front; another gives its published, publicly viewable group member
	 * (the stored link status is not read). Anything else gives 0.
	 *
	 * @param string         $url      URL to resolve.
	 * @param LanguageRouter $router   Router.
	 * @param Settings       $settings Settings.
	 * @param string         $home_url Home URL without PerfLocale's filter.
	 * @return int Post ID, or 0.
	 */
	private static function front_page_for_language_root( string $url, LanguageRouter $router, Settings $settings, string $home_url ): int {
		if ( get_option( 'show_on_front' ) !== 'page' ) {
			return 0;
		}

		$front_id = get_option( 'page_on_front' );
		$front_id = is_numeric( $front_id ) ? (int) $front_id : 0;

		if ( $front_id <= 0 ) {
			return 0;
		}

		$languages = [];

		foreach ( $router->get_active_languages() as $language ) {
			if ( isset( $language->slug, $language->id ) && is_string( $language->slug ) && is_numeric( $language->id ) ) {
				$languages[ $language->slug ] = (int) $language->id;
			}
		}

		$slug = self::language_of_root_url( $url, $languages, $router, $settings, $home_url );

		if ( $slug === null ) {
			return 0;
		}

		$default = $router->get_default_language();

		if ( $default !== null && isset( $default->slug ) && $slug === $default->slug ) {
			return get_post( $front_id ) instanceof \WP_Post ? $front_id : 0;
		}

		$repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );

		if ( ! $repo instanceof TranslationGroupRepository ) {
			return 0;
		}

		foreach ( $repo->get_translations( $front_id, ObjectType::Post ) as $link ) {
			if ( ! is_object( $link ) || ! isset( $link->language_id, $link->object_id ) || ! is_numeric( $link->language_id ) || (int) $link->language_id !== ( $languages[ $slug ] ?? 0 ) ) {
				continue;
			}

			$target_id = is_numeric( $link->object_id ) ? (int) $link->object_id : 0;

			if ( $target_id > 0 && get_post_status( $target_id ) === 'publish' && is_post_publicly_viewable( $target_id ) ) {
				return $target_id;
			}

			return 0;
		}

		return 0;
	}

	/**
	 * Slug of the active language whose root a URL is, by the URL mode's routing rules.
	 *
	 * Query mode has none: url_to_postid() already resolves the bare home URL. Another host or port is
	 * rejected here, independently of url_to_postid()'s own checks.
	 *
	 * @param string             $url       URL to check.
	 * @param array<string, int> $languages Active languages, slug => id.
	 * @param LanguageRouter     $router    Router.
	 * @param Settings           $settings  Settings.
	 * @param string             $home_url  Home URL without PerfLocale's filter.
	 * @return string|null Language slug, or null when the URL is no language root.
	 */
	private static function language_of_root_url( string $url, array $languages, LanguageRouter $router, Settings $settings, string $home_url ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || isset( $parts['query'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] ?? '' );
		$host   = LanguageRouter::normalize_host( $parts['host'] ?? '' );

		if ( ( $scheme !== 'http' && $scheme !== 'https' ) || $host === '' ) {
			return null;
		}

		$port = $parts['port'] ?? null;
		$path = $parts['path'] ?? '';

		$home = wp_parse_url( $home_url );

		if ( ! is_array( $home ) ) {
			return null;
		}

		$home_host = LanguageRouter::normalize_host( $home['host'] ?? '' );

		if ( $home_host === '' ) {
			return null;
		}

		$home_port = $home['port'] ?? null;
		$home_path = trailingslashit( $home['path'] ?? '' );

		// The home path without its trailing slash is the same root.
		if ( $path === rtrim( $home_path, '/' ) ) {
			$path = $home_path;
		}

		$cfg     = [
			'url_mode'     => $settings->get_url_mode(),
			'hide_default' => $settings->hide_default_prefix(),
		];
		$dlang   = $router->get_default_language();
		$default = null !== $dlang && isset( $dlang->slug ) && is_string( $dlang->slug ) ? $dlang->slug : null;

		if ( $cfg['url_mode'] === 'subdirectory' ) {
			if ( $host !== $home_host || $port !== $home_port || ! str_starts_with( $path, $home_path ) ) {
				return null;
			}

			$segment = substr( $path, strlen( $home_path ) );

			if ( $segment === '' ) {
				return $cfg['hide_default'] ? $default : null;
			}

			if ( str_ends_with( $segment, '/' ) ) {
				$segment = substr( $segment, 0, -1 );
			}

			if ( $segment === '' || str_contains( $segment, '/' ) ) {
				return null;
			}

			$slug = $router->slug_for_path_prefix( $segment );

			return $slug !== null && isset( $languages[ $slug ] ) ? $slug : null;
		}

		if ( $path !== $home_path ) {
			return null;
		}

		if ( $cfg['url_mode'] === 'subdomain' ) {
			if ( $port !== $home_port ) {
				return null;
			}

			if ( $host === $home_host ) {
				return $default;
			}

			if ( ! str_ends_with( $host, '.' . $home_host ) ) {
				return null;
			}

			$slug = substr( $host, 0, -strlen( '.' . $home_host ) );

			return isset( $languages[ $slug ] ) ? $slug : null;
		}

		if ( $cfg['url_mode'] === 'domain' ) {
			// The host map request detection reads picks the language; the port must be the one it is served on.
			require_once __DIR__ . '/HostMap.php';
			$slug = HostMap::hosts()[ $host ] ?? '';

			if ( ! isset( $languages[ $slug ] ) ) {
				return null;
			}

			// The row as the links write it (HostSwap::target(), memoised): one read as blank is served on the home authority.
			require_once __DIR__ . '/HostSwap.php';
			$domain = HostSwap::target( $settings->get_language_domain( $slug ) );
			$want   = LanguageRouter::normalize_host( $domain ) === $host ? ( preg_match( '/:(\d+)$/', $domain, $m ) ? (int) $m[1] : null ) : $home_port;

			return $port === $want ? $slug : null;
		}

		return null;
	}
}
