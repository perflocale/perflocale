<?php
/**
 * Language domain values: one canonical spelling per host, loaded only by settings writes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical form host[:port]: a lower-case A-label name, a canonical dotted quad, or [ipv6] as a browser serialises it.
 * Core, standard and pcre only (no ext-filter, intl or mbstring): it must never fatal on a stripped PHP.
 *
 * @since 1.0.8.1
 * @internal
 */
final class DomainHost {

	/**
	 * The canonical value and '', or null and why the text is refused. Pure, total and idempotent.
	 *
	 * @param string $raw Typed value.
	 * @return array{0: string|null, 1: string}
	 */
	public static function parse( string $raw ): array {
		$v = trim( $raw, " \t\n\r\0\x0B" );

		if ( strlen( $v ) > 1024 ) {
			return [ null, 'length' ];
		}

		if ( 1 === preg_match( '#^([a-z][a-z0-9+.\-]*:)?//#i', $v, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ?? '' ), [ 'http:', 'https:' ], true ) ) {
				return [ null, 'scheme' ];
			}

			$v = substr( $v, strlen( $m[0] ) );
		}

		$v = str_ends_with( $v, '/' ) ? substr( $v, 0, -1 ) : $v;

		$refused = match ( true ) {
			'' === $v => 'empty',
			1 !== preg_match( '//u', $v ) => 'name',
			str_contains( $v, '@' ) => 'userinfo',
			1 === preg_match( '#[/\\\\]#', $v ) => 'path',
			1 === preg_match( '/[?#]/', $v ) => 'query',
			str_contains( $v, '%' ) => 'percent',
			1 === preg_match( '/[\s\x00-\x1F\x7F]/u', $v ) => 'space',
			default => '',
		};

		if ( '' !== $refused ) {
			return [ null, $refused ];
		}

		[ $host, $port, $refused ] = self::split( $v );

		if ( '' !== $refused ) {
			return [ null, $refused ];
		}

		if ( str_starts_with( $host, '[' ) ) {
			$ip = self::ipv6( substr( $host, 1, -1 ) );

			return null === $ip ? [ null, 'ipv6' ] : [ '[' . $ip . ']' . $port, '' ];
		}

		[ $name, $refused ] = self::name( $host );

		return '' === $refused ? [ $name . $port, '' ] : [ null, $refused ];
	}

	/**
	 * The sharing identity of a canonical value: the host without its port.
	 *
	 * @param string $canonical A value parse() returned.
	 * @return string
	 */
	public static function identity( string $canonical ): string {
		if ( str_starts_with( $canonical, '[' ) ) {
			$end = strpos( $canonical, ']' );

			return false === $end ? $canonical : substr( $canonical, 0, $end + 1 );
		}

		return (string) preg_replace( '/:\d+$/D', '', $canonical );
	}

	/**
	 * Whether a host (no port) is an IP literal: bracketed IPv6 or a last label a browser reads as a number.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_ip( string $host ): bool {
		$labels = explode( '.', $host );

		return str_starts_with( $host, '[' ) || 1 === preg_match( '/^(0x[0-9a-f]*|[0-9]+)$/iD', (string) end( $labels ) );
	}

	/**
	 * Host and ':port' (or ''), or the refusal: a port is 1-65535 and never the default one.
	 *
	 * @param string $v Authority without scheme or path.
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function split( string $v ): array {
		if ( str_starts_with( $v, '[' ) ) {
			$end  = strpos( $v, ']' );
			$host = false === $end ? '' : substr( $v, 0, $end + 1 );
			$rest = false === $end ? '' : substr( $v, $end + 1 );

			if ( '' === $host || ( '' !== $rest && ! str_starts_with( $rest, ':' ) ) ) {
				return [ '', '', 'ipv6' ];
			}
		} else {
			$colons = substr_count( $v, ':' );

			if ( $colons > 1 ) {
				return [ '', '', 'ipv6' ];
			}

			$at   = 1 === $colons ? (int) strpos( $v, ':' ) : strlen( $v );
			$host = substr( $v, 0, $at );
			$rest = substr( $v, $at );
		}

		if ( '' === $rest ) {
			return [ $host, '', '' ];
		}

		$digits = substr( $rest, 1 );
		$port   = 1 === preg_match( '/^[0-9]{1,5}$/D', $digits ) ? (int) $digits : 0;

		if ( 80 === $port || 443 === $port ) {
			return [ '', '', 'default_port' ];
		}

		return $port < 1 || $port > 65535 ? [ '', '', 'port' ] : [ $host, ':' . $port, '' ];
	}

	/**
	 * A host name as lower-case A-labels, or the refusal.
	 *
	 * @param string $host Host without port.
	 * @return array{0: string, 1: string}
	 */
	private static function name( string $host ): array {
		if ( str_ends_with( $host, '.' ) ) {
			return [ '', 'trailing_dot' ];
		}

		// strtr, not strtolower: ASCII only, whatever the locale (PHP 8.1).
		$host = strtr( $host, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );

		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			// Core's encoder does no case mapping, so an upper-case letter would give a second spelling.
			if ( 1 === preg_match( '/[\p{Lu}\p{Lt}]/u', $host ) ) {
				return [ '', 'upper' ];
			}

			try {
				$host = class_exists( '\WpOrg\Requests\IdnaEncoder' ) ? strtolower( \WpOrg\Requests\IdnaEncoder::encode( $host ) ) : '';
			} catch ( \Throwable $e ) {
				unset( $e );
				$host = '';
			}
		}

		foreach ( explode( '.', $host ) as $label ) {
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?$/D', $label ) ) {
				return [ '', 'label' ];
			}
		}

		if ( strlen( $host ) > 253 ) {
			return [ '', 'length' ];
		}

		if ( self::is_ip( $host ) && 1 !== preg_match( '/^(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$/D', $host ) ) {
			return [ '', 'ipv4' ];
		}

		return [ $host, '' ];
	}

	/**
	 * An IPv6 address in the browser's (WHATWG) form, or null.
	 *
	 * @param string $s Text between the brackets.
	 * @return string|null
	 */
	private static function ipv6( string $s ): ?string {
		if ( strlen( $s ) > 64 || 1 !== preg_match( '/^[0-9a-fA-F:.]+$/D', $s ) ) {
			return null;
		}

		$halves = explode( '::', $s );

		if ( count( $halves ) > 2 ) {
			return null;
		}

		$head = self::groups( $halves[0], 1 === count( $halves ) );
		$tail = 2 === count( $halves ) ? self::groups( $halves[1], true ) : [];

		if ( null === $head || null === $tail ) {
			return null;
		}

		$fill = 8 - count( $head ) - count( $tail );

		if ( ( 1 === count( $halves ) && 0 !== $fill ) || ( 2 === count( $halves ) && $fill < 1 ) ) {
			return null;
		}

		$g = array_merge( $head, array_fill( 0, $fill, 0 ), $tail );

		// The first longest run of two or more zero groups becomes '::'.
		[ $at, $len ] = [ -1, 1 ];

		for ( $i = 0; $i < 8; ) {
			$j = $i;

			while ( $j < 8 && 0 === $g[ $j ] ) {
				++$j;
			}

			if ( $j - $i > $len ) {
				[ $at, $len ] = [ $i, $j - $i ];
			}

			$i = max( $j, $i + 1 );
		}

		$hex = array_map( 'dechex', $g );

		return -1 === $at ? implode( ':', $hex ) : implode( ':', array_slice( $hex, 0, $at ) ) . '::' . implode( ':', array_slice( $hex, $at + $len ) );
	}

	/**
	 * The 16-bit groups of one side of '::' (an IPv4 tail only on the last side), or null.
	 *
	 * @param string $side Groups separated by ':'.
	 * @param bool   $last Whether this side ends the address.
	 * @return array<int, int>|null
	 */
	private static function groups( string $side, bool $last ): ?array {
		if ( '' === $side ) {
			return [];
		}

		$items = explode( ':', $side );
		$out   = [];

		foreach ( $items as $i => $group ) {
			if ( $last && count( $items ) - 1 === $i && str_contains( $group, '.' ) ) {
				if ( 1 !== preg_match( '/^(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$/D', $group ) ) {
					return null;
				}

				$q     = array_map( 'intval', explode( '.', $group ) );
				$out[] = ( $q[0] << 8 ) | $q[1];
				$out[] = ( $q[2] << 8 ) | $q[3];
				continue;
			}

			if ( 1 !== preg_match( '/^[0-9a-fA-F]{1,4}$/D', $group ) ) {
				return null;
			}

			$out[] = intval( $group, 16 );
		}

		return $out;
	}
}
