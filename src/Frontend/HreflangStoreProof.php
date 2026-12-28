<?php
/**
 * Whether a request may fill the shared hreflang and found-rows caches.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Frontend;

use PerfLocale\Router\UrlConverter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A listing's set follows the request path and the viewer, its key only the parsed query: a public view at the context's own URL stores it.
 *
 * Loaded on a cache miss only.
 */
final class HreflangStoreProof {

	/**
	 * Whether this request may store: logged out (what every visitor sees), at the queried context's own URL, and with the SEO
	 * opt-outs read (a cancelled read leaves no database error).
	 *
	 * Logged in, a listing's page probes count private posts (read_private_posts, or the user's own).
	 *
	 * @param UrlConverter $converter   URL converter.
	 * @param string       $slug        Current language slug.
	 * @param string       $request_url Request URL without its query string.
	 * @return bool
	 */
	public static function may_store( UrlConverter $converter, string $slug, string $request_url ): bool {
		$unread = class_exists( \PerfLocale\Util\SeoExclusion::class, false ) && \PerfLocale\Util\SeoExclusion::unread();

		return ! $unread && function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() && self::request_is_canonical( $converter, $slug, $request_url );
	}

	/**
	 * Whether this request may store a listing's found-rows counts: a logged-out GET of the context's own URL, query string included.
	 * A count key follows every query var, so an extra arg (author=-N, cat=-a,-b) would store one entry per value.
	 *
	 * @param UrlConverter $converter URL converter.
	 * @param string       $slug      Current language slug.
	 * @return bool
	 */
	public static function may_store_counts( UrlConverter $converter, string $slug ): bool {
		$method = self::server_var( 'REQUEST_METHOD' );

		if ( ( 'GET' !== $method && 'HEAD' !== $method ) || ! function_exists( 'is_user_logged_in' ) || is_user_logged_in()
			|| is_singular() || is_feed() || '' !== get_query_var( 'sitemap' ) ) {
			return false;
		}

		$link    = self::context_link();
		$request = self::request_url();

		if ( '' === $link || '' === $slug || '' === $request ) {
			return false;
		}

		return self::url_parts( $converter->convert( $request, $slug ) ) === self::url_parts( $converter->convert( self::page_link( $link, self::query_int( 'paged' ) ), $slug ) );
	}

	/**
	 * This request's URL with its query string, on the home URL's authority; '' when unknown.
	 *
	 * @return string
	 */
	private static function request_url(): string {
		$home = wp_parse_url( home_url() );

		if ( '' === self::server_var( 'HTTP_HOST' ) || ! is_array( $home ) || empty( $home['host'] ) ) {
			return '';
		}

		$uri = esc_url_raw( self::server_var( 'REQUEST_URI' ) );

		return ( is_ssl() ? 'https' : 'http' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) . $uri;
	}

	/**
	 * A $_SERVER string, unslashed, else ''.
	 *
	 * @param string $name Key.
	 * @return string
	 */
	private static function server_var( string $name ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, or passed to esc_url_raw() by the caller.
		$value = isset( $_SERVER[ $name ] ) ? wp_unslash( $_SERVER[ $name ] ) : '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * A URL as [ address without the query, its query args sorted by name ].
	 *
	 * @param string $url URL.
	 * @return array{0: string, 1: array<mixed>}
	 */
	private static function url_parts( string $url ): array {
		$qpos = strpos( $url, '?' );
		$args = [];

		if ( false !== $qpos ) {
			parse_str( substr( $url, $qpos + 1 ), $args );
			ksort( $args );
		}

		return [ false === $qpos ? $url : substr( $url, 0, $qpos ), $args ];
	}

	/**
	 * Whether the request URL is the queried context's own URL in the current language.
	 *
	 * @param UrlConverter $converter   URL converter.
	 * @param string       $slug        Current language slug.
	 * @param string       $request_url Request URL without its query string.
	 * @return bool
	 */
	public static function request_is_canonical( UrlConverter $converter, string $slug, string $request_url ): bool {
		// A singular set comes from the permalinks, not from the request.
		if ( is_singular() ) {
			return true;
		}

		$link = self::context_link();

		if ( $link === '' || $slug === '' ) {
			return false;
		}

		return $converter->convert( $request_url, $slug ) === $converter->convert( self::page_link( $link, self::query_int( 'paged' ) ), $slug );
	}

	/**
	 * The queried listing's page-1 URL, in build_cache_key()'s branch order; '' when unknown.
	 *
	 * @return string
	 */
	private static function context_link(): string {
		$link = false;

		if ( is_home() && ! is_front_page() ) {
			$page = get_queried_object();
			$link = $page instanceof \WP_Post ? get_permalink( $page ) : false;
		} elseif ( is_front_page() || is_home() ) {
			$link = home_url( '/' );
		} elseif ( is_tax() || is_category() || is_tag() ) {
			$term = get_queried_object();
			$link = $term instanceof \WP_Term ? get_term_link( $term ) : false;
		} elseif ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$link = is_string( $type ) && $type !== '' ? get_post_type_archive_link( $type ) : false;
		} elseif ( is_date() ) {
			$link = self::date_link( self::query_int( 'year' ), self::query_int( 'monthnum' ), self::query_int( 'day' ) );
		} elseif ( is_author() ) {
			$author = (int) get_queried_object_id();
			$link   = $author > 0 ? get_author_posts_url( $author ) : false;
		}

		return is_string( $link ) ? $link : '';
	}

	/**
	 * A numeric query var, else 0.
	 *
	 * @param string $name Query var.
	 * @return int
	 */
	private static function query_int( string $name ): int {
		$value = get_query_var( $name );

		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * The date archive link for exactly the vars the cache key holds (`?m=` sets none).
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @param int $day   Day.
	 * @return string|false
	 */
	private static function date_link( int $year, int $month, int $day ): string|false {
		if ( $year <= 0 ) {
			return false;
		}

		if ( is_day() ) {
			return $month > 0 && $day > 0 ? get_day_link( $year, $month, $day ) : false;
		}

		if ( is_month() ) {
			return $month > 0 && $day === 0 ? get_month_link( $year, $month ) : false;
		}

		return is_year() && $month === 0 && $day === 0 ? get_year_link( $year ) : false;
	}

	/**
	 * Page $paged of a listing, as core paginates it.
	 *
	 * @param string $link  Page-1 URL.
	 * @param int    $paged Page number.
	 * @return string
	 */
	private static function page_link( string $link, int $paged ): string {
		global $wp_rewrite;

		if ( $paged < 2 ) {
			return $link;
		}

		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_rewrite->using_permalinks() ) {
			return add_query_arg( 'paged', $paged, $link );
		}

		$query = '';
		$qpos  = strpos( $link, '?' );

		if ( $qpos !== false ) {
			$query = substr( $link, $qpos );
			$link  = substr( $link, 0, $qpos );
		}

		return user_trailingslashit( trailingslashit( $link ) . $wp_rewrite->pagination_base . '/' . $paged, 'paged' ) . $query;
	}
}
