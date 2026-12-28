<?php
/**
 * A server's own call to admin-ajax.php goes to the address core built, without the page's language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background jobs (WP_Async_Request and the like) build their address on a shopper's page but work for the whole site: in the
 * page's language they would read prices in its currency. Loaded by the first HTTP request after such an address was built.
 *
 * WP_Http::request()'s arguments, as core documents them.
 *
 * @phpstan-type HttpArgs array{method?: string, timeout?: float, redirection?: int, httpversion?: string, user-agent?: string, reject_unsafe_urls?: bool, blocking?: bool, headers?: string|array<mixed>, cookies?: array<mixed>, body?: string|array<mixed>, compress?: bool, decompress?: bool, sslverify?: bool, sslcertificates?: string, stream?: bool, filename?: string, limit_response_size?: int}
 *
 * @internal
 * @since 1.0.8.3
 */
final class OwnCall {

	/**
	 * Requests being prepared: address => the address core built and the arguments before other callbacks.
	 *
	 * @var array<string, array{0: string, 1: array<mixed>}>
	 * @phpstan-var array<string, array{0: string, 1: HttpArgs}>
	 */
	private static array $asked = [];

	/**
	 * `http_request_args`, first: note a request to an address that carries the page's language.
	 *
	 * @param mixed $args Request arguments.
	 * @param mixed $url  Request address.
	 * @return mixed The arguments as given.
	 */
	public static function ask( mixed $args, mixed $url = '' ): mixed {
		if ( ! is_string( $url ) || ! is_array( $args ) ) {
			return $args;
		}

		/** @phpstan-var HttpArgs $args Core passes its own request's arguments here. */
		$released = self::released( $url );

		if ( null !== $released ) {
			self::$asked[ $url ] = [ $released, $args ];
			add_filter( 'pre_http_request', [ self::class, 'send' ], PHP_INT_MIN, 3 );
		}

		return $args;
	}

	/**
	 * `pre_http_request`, first: core cannot change an address here, so the request is made to the other one. It starts from
	 * the untouched arguments: callbacks that sign or extend a request run once on what is sent.
	 *
	 * @param mixed $pre  Another plugin's answer, or false.
	 * @param mixed $args Request arguments.
	 * @param mixed $url  Request address.
	 * @return mixed
	 */
	public static function send( mixed $pre, mixed $args, mixed $url ): mixed {
		$call = is_string( $url ) ? self::$asked[ $url ] ?? null : null;

		if ( null === $call ) {
			return $pre;
		}

		unset( self::$asked[ $url ] );

		return false === $pre ? wp_remote_request( $call[0], $call[1] ) : $pre;
	}

	/**
	 * The address core built for one that carries the page's language; null for any other, another language's included.
	 *
	 * @param string $url Request address, the caller's own arguments in any order.
	 * @return string|null
	 */
	private static function released( string $url ): ?string {
		// A fragment is never sent; `&#038;` is esc_url()'s separator.
		[ $base, $query ] = explode( '?', (string) preg_replace( '/(?<!&)#.*$/s', '', $url ), 2 ) + [ 1 => '' ];

		foreach ( UrlConverter::$ajax_calls as $tagged => $core ) {
			if ( self::place( $tagged ) !== self::place( $url ) ) {
				continue;
			}

			$pair  = self::language( $tagged );
			$glued = explode( '?', $query, 2 );
			// A query glued onto the address: `lang=ja?action=x`.
			$rest = isset( $glued[1] ) && urldecode( $glued[0] ) === $pair ? $glued[1] : self::without( $query, $pair );

			if ( $rest !== $query ) {
				return substr( $base, 0, -strlen( self::place( $url ) ) ) . self::place( $core ) . ( '' === $rest ? '' : '?' . $rest );
			}
		}

		return null;
	}

	/**
	 * A query without one argument. esc_url() writes its separators as `&#038;`: the one that joined our argument to the next
	 * goes with it, all others stay as the caller wrote them.
	 *
	 * @param string $query Query.
	 * @param string $pair  Argument, decoded.
	 * @return string
	 */
	private static function without( string $query, string $pair ): string {
		$tokens = (array) preg_split( '/(&(?:#0?38;|amp;)?)/', $query, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out    = '';

		foreach ( $tokens as $i => $token ) {
			if ( 0 === $i % 2 && urldecode( (string) $token ) !== $pair ) {
				$out .= ( '' === $out ? '' : $tokens[ $i - 1 ] ) . $token;
			}
		}

		return $out;
	}

	/**
	 * An address without its scheme, query and fragment.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function place( string $url ): string {
		return (string) preg_replace( '#^https?:|[?\#].*$#is', '', $url );
	}

	/**
	 * The language argument of an address, decoded: `lang=ja`.
	 *
	 * @param string $url Address with the page's language.
	 * @return string
	 */
	private static function language( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$var = UrlConverter::query_var();

		return $var . '=' . \PerfLocale\Util\Scalar::str( $args[ $var ] ?? '' );
	}
}
