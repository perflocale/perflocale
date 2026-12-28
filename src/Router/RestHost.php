<?php
/**
 * Host-mode REST base, script modules and form addresses on the page's language host, required only in subdomain and domain mode.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Helper;
use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Puts a front-end page's rest_url(), script module and three form addresses on the page's language host.
 *
 * @since 1.0.8.1
 */
final class RestHost {

	/**
	 * True while url() runs: a nested rest_url() from a callback below keeps the URL as built.
	 *
	 * @var bool
	 */
	private static bool $busy = false;

	/**
	 * A script module's address on the page's language host: browsers fetch modules with CORS. Hooked in host modes only.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $src Module address (tag, preload or import map entry).
	 * @return mixed
	 */
	public static function script_module_src( mixed $src ): mixed {
		return self::url( Plugin::get_instance()->url_converter(), $src, null );
	}

	/**
	 * The REST URL on the current language's host and port when core built it on the home authority and the request is
	 * served on that host and port; else as built.
	 *
	 * @param UrlConverter $converter Converter (host-mode language host).
	 * @param mixed        $url       REST URL from get_rest_url().
	 * @param mixed        $blog_id   Blog the URL was built for, or null for the current blog.
	 * @param bool         $in_rest   Also in a REST request (a language route): PayPal's shipping callback asks the shop back
	 *                                there, and the host is the language and the currency. admin-ajax never passes it.
	 * @return mixed
	 */
	public static function url( UrlConverter $converter, $url, $blog_id, bool $in_rest = false ) {
		// Not a string, nested, another blog, admin, cron or CLI: as built.
		if ( ! is_string( $url ) || self::$busy || ( is_numeric( $blog_id ) && (int) $blog_id > 0 && (int) $blog_id !== get_current_blog_id() && is_multisite() )
			|| is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $url;
		}

		self::$busy = true;

		try {
			$home = $converter->home_authority();

			// A REST request (also before core defines REST_REQUEST), or another origin or port (as get_rest_url() compares hosts): as built.
			if ( '' === $home || ( ! $in_rest && Helper::is_rest_request() ) || 1 !== preg_match( '#^((?:[a-z][a-z0-9+.-]*:)?//)([^/?\#]*)#i', $url, $m ) || 0 !== strcasecmp( $m[2], $home ) ) {
				return $url;
			}

			$base = $converter->add_language_prefix( 'http://' . $home . '/' );
			$host = (string) wp_parse_url( $base, PHP_URL_HOST );
			$port = wp_parse_url( $base, PHP_URL_PORT );

			require_once __DIR__ . '/BrowserUrl.php';

			// The authority checked is the one written ('' = as built).
			$target = BrowserUrl::authority( $host . ( null === $port ? '' : ':' . $port ) );

			// Only onto the host and port this page is served on: on another host the page's wp_rest nonce goes cross-origin.
			$served = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';

			if ( '' === $target || LanguageRouter::normalize_host( $served ) !== LanguageRouter::normalize_host( $target )
				|| ( 1 === preg_match( '/:(\d+)$/', $served, $p ) ? (int) $p[1] : null ) !== $port ) {
				return $url;
			}

			return $m[1] . $target . substr( $url, strlen( $m[0] ) );
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * A form address on the host the page is served on; LanguageRouter::register_hooks() names the three.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $url     Address as WordPress built it.
	 * @param mixed $blog_id Blog it was built for, or null for the current one.
	 * @return mixed
	 */
	public static function form( mixed $url, mixed $blog_id ): mixed {
		return self::url( \PerfLocale\Plugin::get_instance()->url_converter(), $url, $blog_id );
	}
}
