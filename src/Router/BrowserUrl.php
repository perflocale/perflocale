<?php
/**
 * Stored language domains read as a browser reads them, required only by host-mode writers.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one authority a stored language domain may be written as.
 *
 * @since 1.0.8.3
 * @internal
 */
final class BrowserUrl {

	/**
	 * Stored value => authority. Pure, so no reset per blog.
	 *
	 * @var array<string, string>
	 */
	private static array $memo = [];

	/**
	 * Lower-case host[:port] that PHP and a browser read alike, or '' (a blank row). DomainHost::parse()'s set plus the
	 * '_' and one trailing dot released saves stored; the value is never decoded, any other byte is refused.
	 *
	 * @param mixed $stored Stored domain.
	 * @return string
	 */
	public static function authority( mixed $stored ): string {
		return is_string( $stored ) ? ( self::$memo[ $stored ] ?? ( self::$memo[ $stored ] = self::read( $stored ) ) ) : '';
	}

	/**
	 * Uncached authority().
	 *
	 * @param string $v Stored domain.
	 * @return string
	 */
	private static function read( string $v ): string {
		if ( strlen( $v ) > 1024 ) {
			return '';
		}

		$v = strtr( $v, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );

		if ( 1 === preg_match( '/[\x80-\xFF]/', $v ) ) {
			// Core's encoder does no case or width mapping: upper-case, U+3002 and fullwidth/halfwidth forms would give a host
			// the browser does not reach.
			if ( 1 !== preg_match( '//u', $v ) || 1 === preg_match( '/[\p{Lu}\p{Lt}\x{3002}\x{FF00}-\x{FFEF}]/u', $v ) || ! class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
				return '';
			}

			// The host alone, as core's Requests encodes it; the port goes back unchanged and is judged below.
			$port = 1 === preg_match( '/:[0-9]+$/D', $v, $p ) ? $p[0] : '';

			try {
				$v = strtolower( \WpOrg\Requests\IdnaEncoder::encode( substr( $v, 0, strlen( $v ) - strlen( $port ) ) ) ) . $port;
			} catch ( \Throwable $e ) {
				return '';
			}
		}

		$label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';

		if ( 1 !== preg_match( '/^(?:(' . $label . '(?:\.' . $label . ')*)(\.?)|\[[0-9a-f:.]{2,45}\])(?::([1-9][0-9]{0,4}))?$/D', $v, $m ) ) {
			return '';
		}

		$host = $m[1] ?? '';

		// A numeric last label is an IPv4 address to a browser: only the exact dotted quad reads the same.
		if ( '' !== $host && ( strlen( $host ) > 253 || ( 1 === preg_match( '/(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)$/D', $host )
			&& ( '' !== ( $m[2] ?? '' ) || 1 !== preg_match( '/^(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$/D', $host ) ) ) ) ) {
			return '';
		}

		$port = (int) ( $m[3] ?? 0 );

		return $port > 65535 || 80 === $port || 443 === $port ? '' : $v;
	}
}
