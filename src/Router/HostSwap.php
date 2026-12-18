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
	 * The URL with its released source (wp_parse_url()'s host, with $port its integer port) replaced by $target where
	 * its own host begins (after "//" and any user info), only when the bytes there start with it: the released
	 * str_replace( '://' . $source ) without the query's URLs. A plain host skips the parse (once per converted link).
	 *
	 * @param string $url    Absolute or scheme-relative URL.
	 * @param string $target Target authority.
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
}
