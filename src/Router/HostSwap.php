<?php
/**
 * Host swap for subdomain and domain mode, required only there.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces a URL's own host (and port in domain mode) with a language host.
 *
 * @since 1.0.8.2
 */
final class HostSwap {

	/**
	 * The ltrim() ranges of the bytes of a host wp_parse_url() returns unchanged (letters, digits, dot, hyphen, raw UTF-8
	 * 0x80-0xFF: PHP's C locale is not a control byte there); any other authority (port, IPv6, control bytes) is parsed.
	 */
	private const PLAIN_HOST = "a..zA..Z0..9\x80..\xFF.-";

	/**
	 * Stored domain => target() value. Pure, so no reset per blog.
	 *
	 * @var array<string, string>
	 */
	private static array $targets = [];

	/**
	 * The URL with its released source (wp_parse_url()'s host, with $port its integer port) replaced by $target where
	 * its own host begins (after "//" and any user info), only when the bytes there start with it: the released
	 * str_replace( '://' . $source ) without the query's URLs. A plain host skips the parse (once per converted link).
	 *
	 * @param string $url    Absolute or scheme-relative URL.
	 * @param string $target A target() value, or an authority parsed from the home URL.
	 * @param bool   $port   Whether the source carries the port (domain mode).
	 * @return string
	 */
	public static function swap( string $url, string $target, bool $port ): string {
		if ( str_starts_with( $url, 'https://' ) ) {
			$start = 8;
		} elseif ( str_starts_with( $url, 'http://' ) ) {
			$start = 7;
		} elseif ( 1 === preg_match( '#^(?:[a-z][a-z0-9+.\-]*:)?//#i', $url, $m ) ) {
			$start = strlen( $m[0] );
		} else {
			return $url;
		}

		$auth    = substr( $url, $start, strcspn( $url, '/?#', $start ) );
		$at      = strrpos( $auth, '@' );
		$host_at = false === $at ? 0 : $at + 1;
		$source  = substr( $auth, $host_at );

		if ( '' === $source || '' !== ltrim( $source, self::PLAIN_HOST ) ) {
			$parsed = wp_parse_url( $url );
			$host   = is_array( $parsed ) && isset( $parsed['host'] ) ? $parsed['host'] : '';
			$source = '' === $host ? '' : $host . ( $port && isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '' );
		}

		if ( '' === $source || $source === $target ) {
			return $url;
		}

		return str_starts_with( substr( $auth, $host_at ), $source ) ? substr_replace( $url, $target, $start + $host_at, strlen( $source ) ) : $url;
	}

	/**
	 * The authority a stored language domain is written as, or '' (read as a blank row).
	 *
	 * @param mixed $stored Stored domain.
	 * @return string
	 */
	public static function target( mixed $stored ): string {
		if ( ! is_string( $stored ) ) {
			return '';
		}

		// Once per stored value: later links of the request pay one isset.
		if ( ! isset( self::$targets[ $stored ] ) ) {
			require_once __DIR__ . '/BrowserUrl.php';

			// With the first language host of the request: no address carries one before. Last; the mode is asked at each call, as a
			// job may switch sites.
			if ( [] === self::$targets && is_multisite() ) {
				add_filter( 'woocommerce_get_endpoint_url', static fn( $url, $endpoint = '' ) => self::is_lost_password( $endpoint ) && ( require_once __DIR__ . '/AccountAddress.php' ) ? AccountAddress::checked( $url, 'lost-password' ) : $url, PHP_INT_MAX, 2 );

				// This request's mail links to the account page itself.
				if ( isset( $_GET['wc_send_verification'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only.
					add_filter( 'woocommerce_get_myaccount_page_permalink', static fn( $url ) => ( require_once __DIR__ . '/AccountAddress.php' ) ? AccountAddress::checked( $url ) : $url, PHP_INT_MAX );
				}
			}

			self::$targets[ $stored ] = BrowserUrl::authority( $stored );
		}

		return self::$targets[ $stored ];
	}

	/**
	 * Whether WooCommerce builds its lost-password address. It asks by the key or by the stored name, and looks each up in its endpoints once.
	 *
	 * @param mixed $endpoint Name it uses in the address.
	 * @return bool
	 */
	private static function is_lost_password( mixed $endpoint ): bool {
		if ( 'lost-password' === $endpoint ) {
			return true;
		}

		$name  = get_option( 'woocommerce_myaccount_lost_password_endpoint' );
		$wc    = function_exists( 'WC' ) ? WC() : null;
		$query = is_object( $wc ) ? ( $wc->query ?? null ) : null;
		$vars  = is_object( $query ) && method_exists( $query, 'get_query_vars' ) ? $query->get_query_vars() : null;
		$vars  = is_array( $vars ) ? $vars : [];

		return in_array( $endpoint, [ $name, $vars['lost-password'] ?? null, is_string( $name ) ? $vars[ $name ] ?? null : null ], true );
	}
}
