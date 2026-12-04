<?php
/**
 * Host-mode REST base on the page's language host, required only in subdomain and domain mode.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Puts a front-end page's rest_url() on the page's language host.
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
	 * The REST URL on the current language's host and port when core built it on the home authority and the request is
	 * served on that host and port; else as built.
	 *
	 * @param UrlConverter $converter Converter (host-mode language host).
	 * @param mixed        $url       REST URL from get_rest_url().
	 * @param mixed        $blog_id   Blog the URL was built for, or null for the current blog.
	 * @return mixed
	 */
	public static function url( UrlConverter $converter, $url, $blog_id ) {
		// Not a string, nested, another blog, admin, cron or CLI: as built.
		if ( ! is_string( $url ) || self::$busy || ( is_numeric( $blog_id ) && (int) $blog_id > 0 && (int) $blog_id !== get_current_blog_id() && is_multisite() )
			|| is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $url;
		}

		self::$busy = true;

		try {
			$home = $converter->home_authority();

			// A REST request (also before core defines REST_REQUEST), or another origin or port (as get_rest_url() compares hosts): as built.
			if ( '' === $home || Helper::is_rest_request() || 1 !== preg_match( '#^((?:[a-z][a-z0-9+.-]*:)?//)([^/?\#]*)#i', $url, $m ) || 0 !== strcasecmp( $m[2], $home ) ) {
				return $url;
			}

			$base = $converter->add_language_prefix( 'http://' . $home . '/' );
			$host = (string) wp_parse_url( $base, PHP_URL_HOST );
			$port = wp_parse_url( $base, PHP_URL_PORT );

			// Only onto the host and port this page is served on: on another host the page's wp_rest nonce goes cross-origin.
			$served = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';

			if ( '' === $host || LanguageRouter::normalize_host( $served ) !== LanguageRouter::normalize_host( $host )
				|| ( 1 === preg_match( '/:(\d+)$/', $served, $p ) ? (int) $p[1] : null ) !== $port ) {
				return $url;
			}

			return $m[1] . $host . ( null === $port ? '' : ':' . $port ) . substr( $url, strlen( $m[0] ) );
		} finally {
			self::$busy = false;
		}
	}
}
