<?php
/**
 * Language of background requests: REST entry prefix, admin-ajax query var, cookie and Accept-Language rules.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by REST requests, admin-ajax, other background calls, prefetches and entry scripts other than
 * index.php; never by a plain page view.
 * Out of the always-loaded classmap (tools/build-classmap.php).
 *
 * @internal
 */
final class EndpointLanguage {

	/**
	 * Entry prefix of this REST request ('' none) and the pattern that puts it back; null until read.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private static ?array $entry = null;

	/**
	 * Whether a REST URL built during a REST request to a wp/ or wc/ API stays in it: the root, or the same first two segments
	 * (wp/v2, wc/v3), so pagination and `_embed` keep the entry language. Any other API may be a gateway's, which hands
	 * its webhook to an outside server: as released. WooCommerce's PayPal callback goes outside too: only
	 * language_route() names a language there, or PayPal Buttons (wc/v3 as well) would bring back a folder the shop hides.
	 * The webhook route only for other callers: WooCommerce gives PayPal's webhook home_url(), not a REST URL.
	 *
	 * @param mixed $path Route being built.
	 * @return bool
	 */
	public static function same_api( mixed $path ): bool {
		$wp    = $GLOBALS['wp'] ?? null;
		$route = $wp instanceof \WP ? ( $wp->query_vars['rest_route'] ?? '' ) : '';
		$api   = static fn( mixed $r ): array => is_string( $r ) ? array_slice( explode( '/', strtolower( trim( explode( '?', $r, 2 )[0], '/' ) ) ), 0, 2 ) : [];
		$entry = $api( $route );

		if ( is_string( $path ) && 1 === preg_match( '#^/?wc/v3/paypal-(?:standard|webhooks)(?:[/?]|$)#i', $path ) ) {
			return false;
		}

		return in_array( $entry[0] ?? '', [ 'wp', 'wc' ], true ) && ( '/' === $path || $entry === $api( $path ) );
	}

	/**
	 * A rest_url() during a REST request keeps the language prefix the request entered through (also under index.php/, plain
	 * permalinks' `?rest_route=` with or without index.php, a relative URL), for URLs to the blog serving the request only.
	 *
	 * @param string         $url      REST URL being built.
	 * @param mixed          $blog_id  Blog the URL was requested for, or null for the current blog.
	 * @param LanguageRouter $router   Router.
	 * @return string
	 */
	public static function rest_entry( string $url, mixed $blog_id, LanguageRouter $router ): string {
		// Only a URL to the serving blog (empty: the current one) carries its entry language; the memo reads that blog's home.
		if ( is_multisite() ) {
			$served = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $GLOBALS['current_blog'] ?? null, 'blog_id' ) );

			if ( ( is_numeric( $blog_id ) && (int) $blog_id > 0 ? (int) $blog_id : get_current_blog_id() ) !== $served || ( null === self::$entry && get_current_blog_id() !== $served ) ) {
				return $url;
			}
		}

		if ( null === self::$entry ) {
			self::$entry = [ '', '' ];
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Prefix-matched against the active-language slug set only.

			// The raw option: our own home_url filter must not add a prefix here.
			$home_path = rtrim( \PerfLocale\Util\Scalar::str( wp_parse_url( \PerfLocale\Util\Scalar::str( get_option( 'home' ) ), PHP_URL_PATH ) ), '/' );
			$to_match  = '' !== $home_path && str_starts_with( $request_uri, $home_path . '/' ) ? substr( $request_uri, strlen( $home_path ) ) : $request_uri;
			$rest_base = '(?:((?:index\.php/)?' . preg_quote( trim( (string) rest_get_url_prefix(), '/' ), '#' ) . ')|(?:index\.php)?(?=\?(?:[^\#]*&)?rest_route=))';

			// Any first segment the router reads as a language prefix (locale forms like sr-rs@latin, percent-encoded); the
			// form that appeared goes back in.
			if ( preg_match( '#^/([^/?\#]+)/' . $rest_base . '(?:/|\?|$)#i', $to_match, $m ) && null !== $router->slug_for_path_prefix( $m[1] ) ) {
				self::$entry = [ $m[1], '#^((?:https?:)?(?://[^/]+)?' . preg_quote( $home_path, '#' ) . ')/' . $rest_base . '(/|\?|$)#' ];
			}
		}

		return '' === self::$entry[0] ? $url : (string) preg_replace( self::$entry[1], '$1/' . addcslashes( self::$entry[0], '\\$' ) . '/$2$3', $url, 1 );
	}

	/**
	 * Put back a query a caller concatenated onto the admin-ajax URL (`lang=ja?action=x`), for keys not already present.
	 *
	 * Read from the raw query once, so values are decoded once, as PHP decodes them; any other shape (no raw query, an
	 * encoded `?`, two such parts) is left as it is. Runs at plugin load, before wp_magic_quotes() rebuilds $_REQUEST.
	 *
	 * @return void
	 */
	public static function repair_ajax_query(): void {
		$var = UrlConverter::query_var();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Restores the request's own query; admin-ajax checks nonces.
		$raw = $_SERVER['QUERY_STRING'] ?? null;

		if ( ! is_string( $raw ) || ! isset( $_GET[ $var ] ) || ! is_string( $_GET[ $var ] ) || ! str_contains( $_GET[ $var ], '?' ) ) {
			return;
		}

		$found = [];

		foreach ( explode( '&', $raw ) as $pair ) {
			$kv = explode( '=', $pair, 2 );

			if ( 2 === count( $kv ) && urldecode( $kv[0] ) === $var && str_contains( $kv[1], '?' ) ) {
				$found[] = $kv[1];
			}
		}

		if ( 1 !== count( $found ) ) {
			return;
		}

		[ $lang, $rest ] = explode( '?', $found[0], 2 );
		$_GET[ $var ]    = urldecode( $lang );
		parse_str( $rest, $more );
		$_GET += $more;
		// phpcs:enable
	}

	/** Entry scripts that never run WP::main(), so no parse_request detection follows the early one. */
	private const NO_MAIN_ENTRIES = [
		'wp-login.php'         => true,
		'wp-comments-post.php' => true,
		'wp-cron.php'          => true,
		'xmlrpc.php'           => true,
	];

	/**
	 * Entry scripts that never reach WP::main(), filtered once: the default language unless the URL names another.
	 *
	 * @var array<string, true>|null
	 */
	private static ?array $no_main_entries = null;

	/**
	 * NO_MAIN_ENTRIES after perflocale/router/default_language_entries; wp-cron.php always stays.
	 *
	 * @return array<string, true>
	 */
	private static function no_main_entries(): array {
		if ( null === self::$no_main_entries ) {
			/**
			 * Entry scripts that run in the default language in subdirectory mode (visible default prefix) unless the URL
			 * names a language. Narrowing only: a removed entry keeps no early language; names outside the default
			 * four are ignored; wp-cron.php cannot be removed. Register from a plugin or mu-plugin: this runs while plugins load.
			 *
			 * @hook perflocale/router/default_language_entries
			 * @since 1.0.8.3
			 * @param string[] $entries Script file names. Default wp-login.php, wp-comments-post.php, wp-cron.php, xmlrpc.php.
			 */
			$list                  = (array) apply_filters( 'perflocale/router/default_language_entries', array_keys( self::NO_MAIN_ENTRIES ) );
			self::$no_main_entries = array_intersect_key( self::NO_MAIN_ENTRIES, array_flip( array_filter( $list, 'is_string' ) ) ) + [ 'wp-cron.php' => true ];
		}

		return self::$no_main_entries;
	}

	/**
	 * Whether this request runs in the default language unless the URL names one: admin-ajax, or an entry script that
	 * never reaches WP::main().
	 *
	 * @return bool
	 */
	public static function default_entry(): bool {
		return is_admin() || isset( self::no_main_entries()[ LanguageRouter::front_script() ] );
	}

	/**
	 * Whether the default language of this request, which its query var did not name, is only assumed: behind a visible default
	 * prefix the address names none, and in any mode wp-admin's background requests show every language, as its pages do.
	 * The referer is a hint for lists, not a right; HTTP_REFERER itself, as a form's `_wp_http_referer` can be another page.
	 *
	 * @param \PerfLocale\Settings $settings Settings.
	 * @return bool
	 */
	public static function assumed( \PerfLocale\Settings $settings ): bool {
		if ( 'subdirectory' === $settings->get_url_mode() && ! $settings->hide_default_prefix() ) {
			return ! LanguageRouter::url_named();
		}

		$sender = $_SERVER['HTTP_REFERER'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.

		if ( ! is_admin() || ! is_string( $sender ) ) {
			return false;
		}

		$place = static function ( string $url ): string {
			$parts = wp_parse_url( $url );

			return is_array( $parts ) ? strtolower( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' ) : '';
		};
		$admin = $place( admin_url() );

		return '' !== $admin && str_starts_with( $place( $sender ), $admin );
	}
}
