<?php
/**
 * The request path as core's router matches it.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only on a PATH_INFO request or when the query-stripped path names the REST prefix or wc/store/ (callers' prefilters).
 *
 * @since 1.0.8.1
 */
final class CorePath {

	/**
	 * Last kept input and path: REQUEST_URI, PATH_INFO, blog id, path. Home is read once per input, as
	 * WP::parse_request() reads it once per request.
	 *
	 * @var array{0: string, 1: string, 2: int, 3: string}|null
	 */
	private static ?array $memo = null;

	/**
	 * The prefix of the kept is_rest() answer for $memo; null = none.
	 *
	 * @var string|null
	 */
	private static ?string $rest_prefix = null;

	/**
	 * The kept is_rest() answer.
	 *
	 * @var bool
	 */
	private static bool $rest = false;

	/**
	 * The requested path as WP::parse_request() selects it: PATH_INFO unless empty or ending in index.php, else REQUEST_URI.
	 *
	 * Query cut, PATH_INFO trimmed off the URI, home path stripped from both. The raw `home` option: a language filter on
	 * home_url() is not the install path.
	 */
	public static function request_path(): string {
		return self::path();
	}

	/**
	 * request_path(), kept per input only when home was read (a failed read is read again).
	 *
	 * @param bool $kept Set: whether the answer is the kept one.
	 */
	private static function path( bool &$kept = false ): string {
		$uri  = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, never output.
		$info = $_SERVER['PATH_INFO'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, never output.
		$kept = false;

		if ( ! is_string( $uri ) || ! is_string( $info ) ) {
			return '';
		}

		$memo = self::$memo;

		// Cheapest first; kept strings are $_SERVER's own, so === mostly ends at the pointer check.
		if ( null !== $memo && $uri === $memo[0] && $info === $memo[1] && get_current_blog_id() === $memo[2] ) {
			$kept = true;

			return $memo[3];
		}

		$pathinfo = str_replace( '%', '%25', explode( '?', $info )[0] );
		// Not wp_parse_url(): it reads '//wp-json/...' as a host.
		$req_uri  = trim( str_replace( $pathinfo, '', explode( '?', $uri )[0] ), '/' );
		$pathinfo = trim( $pathinfo, '/' );
		$home     = get_option( 'home' );
		$kept     = is_string( $home );
		$home     = $kept ? trim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' ) : '';

		// Case-blind and unbounded, as core's |^home|i.
		if ( '' !== $home ) {
			$re       = '|^' . preg_quote( $home, '|' ) . '|i';
			$req_uri  = trim( (string) preg_replace( $re, '', $req_uri ), '/' );
			$pathinfo = trim( (string) preg_replace( $re, '', $pathinfo ), '/' );
		}

		if ( '' !== $pathinfo && '0' !== $pathinfo && ! preg_match( '|^.*index.php$|', $pathinfo ) ) {
			$path = $pathinfo;
		} else {
			$path = 'index.php' === $req_uri ? '' : $req_uri;
		}

		if ( $kept ) {
			self::$memo        = [ $uri, $info, get_current_blog_id(), $path ];
			self::$rest_prefix = null;
		}

		return $path;
	}

	/**
	 * Whether the requested path starts as one of core's REST rewrite rules, raw or decoded (core also matches urldecode()).
	 *
	 * Core's rest_api_register_rewrites(): the prefix alone or then '/', also under index.php/; RewriteManager copies each
	 * rule under one active language prefix. Language list not read (failed read): possibly REST, so the write hooks boot.
	 * Kept for one prefix only when the language list was not asked: that list can change later in the request.
	 *
	 * @param string $prefix REST prefix, slashes trimmed, not empty.
	 */
	public static function is_rest( string $prefix ): bool {
		$kept = false;
		$path = self::path( $kept );

		if ( $kept && $prefix === self::$rest_prefix ) {
			return self::$rest;
		}

		$q    = preg_quote( $prefix, '#' );
		$rest = false;
		$dec  = urldecode( $path );

		foreach ( '' === $path ? [] : ( $dec === $path ? [ $path ] : [ $path, $dec ] ) as $candidate ) {
			if ( preg_match( '#^(index\.php/)?' . $q . '(/|$)#', $candidate ) ) {
				$rest = true;
				break;
			}

			if ( preg_match( '#^([^/]+)/(index\.php/)?' . $q . '(/|$)#', $candidate, $m ) ) {
				$langs = \PerfLocale\Util\RestRead::language_prefixes();
				$kept  = false;

				if ( null === $langs || in_array( $m[1], $langs, true ) ) {
					return true;
				}
			}
		}

		if ( $kept ) {
			self::$rest_prefix = $prefix;
			self::$rest        = $rest;
		}

		return $rest;
	}
}
