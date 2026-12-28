<?php
/**
 * A Store API request whose language came from the cookie: no-store headers, and the home URL core matches it on.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Marks a cookie-language Store API GET/HEAD uncacheable; loaded only when the request path names /wc/store/.
 *
 * @since 1.0.7.5
 */
final class StoreApiNoStore {

	/**
	 * Whether mark() ran on this request.
	 *
	 * @var bool
	 */
	private static bool $marked = false;

	/**
	 * Send core's no-cache headers, with no-store and private, on this response if it serves a Store API route.
	 *
	 * The route is judged when the response is sent: a REST prefix filtered after this plugin loads is known only then.
	 *
	 * @since 1.0.7.5
	 */
	public static function mark(): void {
		self::$marked = true;

		// PHP page caches (LiteSpeed Cache) skip the headers and read only this, as in CacheHeaders::require_no_store().
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches read.
		}

		add_filter( 'rest_send_nocache_headers', [ self::class, 'send_nocache' ] );
		add_filter( 'nocache_headers', [ self::class, 'cache_control' ], PHP_INT_MAX );
		add_filter( 'rest_pre_serve_request', [ self::class, 'seal' ], PHP_INT_MAX );
	}

	/**
	 * Keep home_url() plain while core parses this request: WP::parse_request() strips its path, and `/shop/fr` is not in
	 * `/shop/wp-json/`, so the REST route would be a 404. A root install strips nothing and needs none of this.
	 *
	 * @since 1.0.8.3
	 */
	public static function parse_on_plain_home(): void {
		if ( '' !== LanguageRouter::home_path() ) {
			add_filter( 'do_parse_request', [ self::class, 'plain_home' ], PHP_INT_MAX );
		}
	}

	/**
	 * Take the language filter off home_url() until core has parsed the request (parse_request, before any other callback).
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $parse Whether core parses the request.
	 * @return mixed $parse, unchanged.
	 */
	public static function plain_home( mixed $parse ): mixed {
		$filter = [ \PerfLocale\Plugin::get_instance()->url_converter(), 'filter_home_url' ];

		if ( $parse && remove_filter( 'home_url', $filter ) ) {
			add_action(
				'parse_request',
				static function () use ( $filter ): void {
					add_filter( 'home_url', $filter, 10, 4 );
				},
				PHP_INT_MIN
			);
		}

		return $parse;
	}

	/**
	 * Merge no-store into every cache header queued for a Store API response (CDN, surrogate, nginx included).
	 *
	 * Runs after the REST server queued its own and the response's headers, before the body.
	 *
	 * @since 1.0.8
	 *
	 * @param mixed $served Whether the request has already been served.
	 * @return mixed $served, unchanged.
	 */
	public static function seal( mixed $served ): mixed {
		// Core sent its no-cache headers on this route already (send_nocache()): merge only, no second filter pass.
		if ( ! $served && ( self::$marked || self::store_route() ) ) {
			Redirect\CacheHeaders::seal();
		}

		return $served;
	}

	/**
	 * True on a Store API route or for a response whose language came from the cookie (marked), else core's value.
	 *
	 * @since 1.0.7.5
	 *
	 * @param mixed $send Whether core sends no-cache headers.
	 * @return mixed
	 */
	public static function send_nocache( mixed $send ): mixed {
		return self::$marked || self::store_route() ? true : $send;
	}

	/**
	 * Whether the request addresses the Store API: a rest_route form or query value first, as core's request parsing, else
	 * the path (store_path()).
	 *
	 * @param string $path Request path as core matches it.
	 */
	public static function store_request( string $path ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- Read-only routing evidence, as core reads it.
		foreach ( [ $_POST, $_GET ] as $source ) {
			if ( isset( $source['rest_route'] ) ) {
				return is_string( $source['rest_route'] ) && 0 === strncasecmp( '/' . ltrim( wp_unslash( $source['rest_route'] ), '/' ), '/wc/store/', 10 );
			}
		}

		return self::store_path( $path );
	}

	/**
	 * Whether a request path addresses the Store API: optional index.php/, the REST prefix, then wc/store/.
	 *
	 * Read at plugin load, so a REST prefix filtered later is not known here (store_route() judges the response).
	 *
	 * @param string $path Request path as core matches it (CorePath::request_path()).
	 */
	public static function store_path( string $path ): bool {
		$prefix = trim( (string) rest_get_url_prefix(), '/' );

		if ( '' === $prefix ) {
			return false;
		}

		// Core also matches the decoded path; the namespace in any case, as the REST server.
		foreach ( [ $path, urldecode( $path ) ] as $candidate ) {
			foreach ( [ $prefix . '/', 'index.php/' . $prefix . '/' ] as $base ) {
				if ( str_starts_with( $candidate, $base ) && 0 === strncasecmp( substr( $candidate, strlen( $base ) ), 'wc/store/', 9 ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the REST route core resolved for this request is in the wc/store namespace (any case, as the REST server).
	 */
	private static function store_route(): bool {
		$wp    = $GLOBALS['wp'] ?? null;
		$route = $wp instanceof \WP ? ( $wp->query_vars['rest_route'] ?? null ) : null;

		return is_string( $route ) && 0 === strncasecmp( '/' . ltrim( $route, '/' ), '/wc/store/', 10 );
	}

	/**
	 * Send `Vary: Cookie` on a Store API response that may follow the language cookie (opt-in).
	 *
	 * Priority 20: after WooCommerce's CORS callback, which replaces `Vary`; it appends so `Vary: Origin`
	 * survives. Responses already `no-store` (cart, checkout, a cookie-language GET) are skipped.
	 *
	 * @param mixed $served  Whether the request has already been served.
	 * @param mixed $result  Response about to be sent.
	 * @param mixed $request Request being served.
	 * @return mixed $served, unchanged.
	 */
	public static function vary_store_api_response_on_cookie( mixed $served, mixed $result = null, mixed $request = null ): mixed {
		if ( $served || ! $request instanceof \WP_REST_Request || ! str_starts_with( $request->get_route(), '/wc/store/' ) || self::already_no_store( $result ) ) {
			return $served;
		}

		/**
		 * Whether to send `Vary: Cookie` on Store API responses whose language may come from the cookie.
		 *
		 * Turn it on only when your page or edge cache honours `Vary`; otherwise key that path on `perflocale_lang`.
		 *
		 * @hook perflocale/router/store_api_vary_cookie
		 * @param bool             $vary    Whether to send the header. Default false.
		 * @param \WP_REST_Request $request Store API request being served.
		 */
		if ( ! (bool) apply_filters( 'perflocale/router/store_api_vary_cookie', false, $request ) || headers_sent() ) {
			return $served;
		}

		header( 'Vary: Cookie', false );

		return $served;
	}

	/**
	 * Whether a Store API response already goes out no-store: marked here, or its own Cache-Control says so.
	 *
	 * @since 1.0.7.5
	 *
	 * @param mixed $result Response about to be sent.
	 */
	public static function already_no_store( mixed $result ): bool {
		if ( self::$marked ) {
			return true;
		}

		if ( $result instanceof \WP_HTTP_Response ) {
			foreach ( $result->get_headers() as $name => $value ) {
				if ( is_string( $value ) && 'cache-control' === strtolower( (string) $name ) && str_contains( strtolower( $value ), 'no-store' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Add no-store and private to Cache-Control when missing.
	 *
	 * WordPress below 6.8 sends them only to logged-in users, and this body follows the cookie.
	 *
	 * @since 1.0.7.5
	 *
	 * @param mixed $headers Header names and values from wp_get_nocache_headers().
	 * @return mixed
	 */
	public static function cache_control( mixed $headers ): mixed {
		if ( ! is_array( $headers ) || ! ( self::$marked || self::store_route() ) ) {
			return $headers;
		}

		$value  = is_string( $headers['Cache-Control'] ?? null ) ? trim( $headers['Cache-Control'] ) : '';
		$tokens = array_map( 'trim', explode( ',', strtolower( $value ) ) );

		foreach ( [ 'no-store', 'private' ] as $directive ) {
			if ( ! in_array( $directive, $tokens, true ) ) {
				$value .= ( '' === $value ? '' : ', ' ) . $directive;
			}
		}

		$headers['Cache-Control'] = $value;

		return $headers;
	}
}
