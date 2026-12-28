<?php
/**
 * PerfLocale Pods addon: support for Pods' Pages component.
 *
 * Loaded by PerfLocalePods on a front-end request for which Pods' Pages component found no Pod Page, never before.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the Pod Page of the object that is served, by its own and its original's address as the default language builds
 * them; a Pod Page found this way answers through Pods' own precode().
 */
final class PerfLocalePodsPageRule {

	/** Most parents followed. */
	private const DEPTH = 16;

	/** Most terms asked: each address is a Pods lookup of its own. */
	private const TERMS = 50;

	/**
	 * `template_redirect`, first of all: the current request.
	 *
	 * @param \PerfLocale\Plugin $plugin Plugin.
	 * @return void
	 */
	public static function check( \PerfLocale\Plugin $plugin ): void {
		/** @var \PerfLocale\Router\LanguageRouter $router */
		$router  = $plugin->get( 'router' );
		$default = $router->get_default_language();
		$slug    = $default->slug ?? null;
		$slug    = is_string( $slug ) ? $slug : '';
		/** @var \PerfLocale\Router\UrlConverter $converter */
		$converter = $plugin->get( 'url_converter' );
		$endpoint  = $converter->current_endpoint();
		$prefix    = '';

		if ( null !== $default ) {
			/** @var \PerfLocale\Settings $settings */
			$settings = $plugin->get( 'settings' );
			$prefix   = $settings->get_url_prefix( $default );
		}

		self::apply(
			static fn(): array => self::addresses(
				static fn( string $url ): string => $converter->convert( $url, $slug ),
				self::originals( ... ),
				static fn( string $url ): string => null === $endpoint ? $url : $converter->append_endpoint( $url, $endpoint )
			),
			$prefix
		);
	}

	/**
	 * The addresses of what is served, in the default language, and the request's own without its language.
	 *
	 * @param \Closure(string): string                     $convert   A URL in the default language.
	 * @param \Closure(list<int>, string): array<int, int> $originals Objects' originals in the default language, by object.
	 * @param \Closure(string): string                     $endpoint  A page's address with the request's endpoint.
	 * @return list<string>
	 */
	public static function addresses( \Closure $convert, \Closure $originals, \Closure $endpoint ): array {
		/** @var \WP_Query|null $wp_query */
		global $wp_query;

		/** @var string|false $home */
		$home    = get_option( 'home' );
		$home    = (string) $home;
		$request = $convert( (string) preg_replace( '#^(https?://[^/]+).*$#', '$1', $home ) . preg_replace( '#/+#', '/', '/' . self::request_path() . '/' ) );
		$asked   = [ $request ];
		$urls    = [];
		$ids     = [];
		$root    = rtrim( $convert( $home . '/' ), '/' );
		$front   = [];

		// Every object the query serves or is narrowed by is asked: core sets several flags at once, none rules another out.
		if ( is_singular() || is_single() ) {
			// Core can show other posts than the queried page: a POST with page_id, or one post through the posts page, below sticky ones.
			/** @var list<int|string> $ids */
			$ids = [ ...array_column( (array) ( $wp_query->posts ?? [] ), 'ID' ), $wp_query->post->ID ?? 0, get_queried_object_id() ];
		}

		if ( ! empty( $wp_query->is_posts_page ) ) {
			$ids[] = self::page_option( 'page_for_posts' );
		}

		if ( is_post_type_archive( 'product' ) ) {
			$ids[] = self::page_option( 'woocommerce_shop_page_id' );
		}

		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$bare = self::post_addresses( $id, $originals );

			// The front page is asked under "/", as Pods does, and by its name only where the request has that address.
			if ( [] !== $bare && rtrim( $convert( $bare[0] ), '/' ) === $root ) {
				$front[] = $id;

				$name = self::path( $convert( $home . '/' . get_page_uri( $id ) . '/' ) );

				// A draft can have no name: that is not the name of "/".
				if ( self::path( $root ) !== $name && self::path( $request ) === $name ) {
					$bare[] = $home . '/' . get_page_uri( $originals( [ $id ], 'post' )[ $id ] ?? $id ) . '/';
				}
			}

			$with = array_map( static fn( string $url ): string => $convert( $endpoint( $url ) ), $bare );

			// An endpoint counts only on this post's own address: a request can bring one with another path.
			$asked = array_merge( $asked, in_array( self::path( $request ), array_map( self::path( ... ), $with ), true ) ? $with : array_map( $convert, $bare ) );
		}

		if ( is_post_type_archive() ) {
			foreach ( (array) get_query_var( 'post_type' ) as $type ) {
				// WooCommerce names the archive after the shop page, also where that is the front page.
				if ( is_string( $type ) && ( 'product' !== $type || ! in_array( self::page_option( 'woocommerce_shop_page_id' ), $front, true ) ) ) {
					$urls[] = (string) get_post_type_archive_link( $type );
				}
			}
		}

		$terms = is_category() || is_tag() || is_tax() ? [ (int) get_queried_object_id() ] : [];

		if ( ! is_singular() && ! is_404() ) {
			$terms = array_merge( $terms, self::request_terms() );
		}

		$terms = array_values( array_unique( array_filter( $terms ) ) );

		// A request can list any number: those that exist are read at once, and too many are refused, never skipped.
		if ( count( $terms ) > 1 ) {
			// Not get_terms(): plugins filter it to hide terms whose posts core still serves.
			_prime_term_caches( $terms, false );
			$terms = array_values( array_diff( $terms, _get_non_cached_ids( $terms, 'terms' ) ) );
		}

		if ( count( $terms ) > self::TERMS ) {
			self::deny();
		}

		$terms = array_values( array_unique( [ ...$terms, ...array_values( $originals( $terms, 'term' ) ) ] ) );
		_prime_term_caches( $terms, false );

		foreach ( $terms as $term ) {
			$link   = get_term_link( $term );
			$urls[] = is_string( $link ) ? $link : '';
		}

		return array_merge( $asked, array_values( array_map( $convert, array_filter( $urls ) ) ) );
	}

	/**
	 * The terms the request narrows the list by, read by core's own parser: the posts page has no term flag, and the main
	 * query also holds what a theme adds to its lists.
	 *
	 * @return list<int> Term IDs, without those the request leaves out.
	 */
	private static function request_terms(): array {
		/** @var \WP|null $wp */
		global $wp;
		/** @var \WP_Query|null $wp_query */
		global $wp_query;

		$query = new \WP_Query();
		$vars  = (array) ( $wp_query->query ?? [] );
		$ids   = [];

		// Only what core lets a visitor set: a theme adds the rest by the `request` filter.
		$vars = $query->fill_query_vars( array_intersect_key( $vars, array_flip( $wp->public_query_vars ?? array_keys( $vars ) ) ) );

		// As parse_query() cleans it first, a list too; the only step before the terms that changes them.
		/** @var string|array<string> $cat */
		$cat         = $vars['cat'];
		$vars['cat'] = preg_replace( '|[^0-9,-]|', '', $cat );
		$query->parse_tax_query( $vars );

		/** @var \WP_Tax_Query $tax_query */
		$tax_query = $query->tax_query;

		foreach ( $tax_query->queries as $clause ) {
			if ( is_array( $clause ) && 'NOT IN' !== ( $clause['operator'] ?? 'NOT IN' ) ) {
				$tax_query->transform_query( $clause, 'term_id' );

				/** @var array{terms: array<int|string>}|\WP_Error $named */
				$named = $clause;
				$ids   = array_merge( $ids, is_array( $named ) ? array_map( 'intval', $named['terms'] ) : [] );
			}
		}

		return array_values( $ids );
	}

	/**
	 * An option that holds a page's ID.
	 *
	 * @param string $name Option.
	 * @return int 0 for none.
	 */
	private static function page_option( string $name ): int {
		/** @var int|string|false $id */
		$id = get_option( $name );

		return (int) $id;
	}

	/**
	 * A post's address and its original's, in any status; without one, a child also below its nearest parent's original.
	 *
	 * @param int                                          $id        Post ID.
	 * @param \Closure(list<int>, string): array<int, int> $originals See addresses().
	 * @return list<string>
	 */
	private static function post_addresses( int $id, \Closure $originals ): array {
		$source = $originals( [ $id ], 'post' )[ $id ] ?? 0;
		$urls   = [ self::post_address( $id ), $source > 0 ? self::post_address( $source ) : '' ];
		$post   = get_post( $id );

		// A link to a post that is gone is no original; a file that is its own can still be below a translated page.
		if ( '' !== $urls[1] && ( $source !== $id || 'attachment' !== ( $post->post_type ?? '' ) ) ) {
			return array_values( array_unique( array_filter( $urls ) ) );
		}

		$below = '';
		/** @var string|false $structure */
		$structure = get_option( 'permalink_structure' );

		for ( $i = 0; $i < self::DEPTH && $post instanceof \WP_Post && $post->post_parent > 0 && ( 'attachment' === $post->post_type || is_post_type_hierarchical( $post->post_type ) ); $i++ ) {
			// As get_attachment_link() builds it.
			$mark   = 'attachment' === $post->post_type && ( is_numeric( $post->post_name ) || str_contains( (string) $structure, '%category%' ) ) ? 'attachment/' : '';
			$below  = '/' . $mark . self::name( $post ) . $below;
			$post   = get_post( $post->post_parent );
			$source = $post instanceof \WP_Post ? $originals( [ $post->ID ], 'post' )[ $post->ID ] ?? 0 : 0;
			$above  = $source > 0 ? self::post_address( $source ) : '';

			// Core builds these below the front page's own name, not below "/"; $sample gives that name in any status.
			if ( '' !== $above && self::page_option( 'page_on_front' ) === $source ) {
				$above = _get_page_link( $source, false, true );
			}

			if ( '' !== $above ) {
				$urls[] = rtrim( $above, '/' ) . $below . '/';
				break;
			}
		}

		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * A post's name; a trashed one's as before core renamed it.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function name( \WP_Post $post ): string {
		if ( 'trash' !== $post->post_status ) {
			return $post->post_name;
		}

		$name = get_post_meta( $post->ID, '_wp_desired_post_slug', true );

		return is_string( $name ) && '' !== $name ? $name : (string) preg_replace( '/__trashed\z/', '', $post->post_name );
	}

	/**
	 * A post's pretty address, as if it were published.
	 *
	 * @param int $id Post ID.
	 * @return string '' when there is no such post; a failed read is seen by apply().
	 */
	private static function post_address( int $id ): string {
		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		$sample = clone $post;

		if ( 'publish' !== $post->post_status ) {
			$sample->post_status = 'publish';
			$sample->filter      = 'sample';
		}

		$link = (string) get_permalink( $sample );

		// Core builds the path from the stored rows, so a trashed name is replaced in the address.
		foreach ( [ $id, ...get_post_ancestors( $post ) ] as $part ) {
			$part = get_post( $part );

			if ( $part instanceof \WP_Post && 'trash' === $part->post_status ) {
				$link = str_replace( '/' . $part->post_name . '/', '/' . self::name( $part ) . '/', trailingslashit( $link ) );
			}
		}

		return $link;
	}

	/**
	 * Objects' originals in the default language, read from the tables: the per-request copies do not tell a failed read.
	 *
	 * @param list<int> $ids  Object IDs.
	 * @param string    $type post or term.
	 * @return array<int, int> By object, those that have one; a failed read is seen by apply().
	 */
	private static function originals( array $ids, string $type ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- See above; one %d per ID.
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		/** @var list<object{id: string, source: string}>|null $rows */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.object_id AS id, o.object_id AS source FROM %i l INNER JOIN %i g ON g.id = l.group_id AND g.type = %s INNER JOIN %i o ON o.group_id = l.group_id INNER JOIN %i n ON n.id = o.language_id AND n.is_default = 1 WHERE l.object_id IN ( $in )",
				\PerfLocale\Database\Schema::table( 'translation_links' ),
				\PerfLocale\Database\Schema::table( 'translation_groups' ),
				$type,
				\PerfLocale\Database\Schema::table( 'translation_links' ),
				\PerfLocale\Database\Schema::table( 'languages' ),
				...$ids
			)
		);
		// phpcs:enable

		$originals = [];

		foreach ( $rows ?? [] as $row ) {
			$originals[ (int) $row->id ] = (int) $row->source;
		}

		return $originals;
	}

	/**
	 * The request's path as core and Pods cut it. Not wp_parse_url(): it takes the first name after "//" for a host.
	 *
	 * @return string Without slashes at the ends.
	 */
	private static function request_path(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.
		$uri = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? $_SERVER['REQUEST_URI'] : '';

		return trim( substr( $uri, 0, strcspn( $uri, '?#' ) ), '/' );
	}

	/**
	 * End the request where a Pod Page of the same page refuses this user; else return.
	 *
	 * @param \Closure(): array<int, string> $addresses The page's addresses to compare, as full URLs.
	 * @param string                         $prefix    The default language's path prefix, '' when it has none.
	 * @return void
	 */
	public static function apply( \Closure $addresses, string $prefix ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$failed = false;
		$sent   = 0;
		$page   = null;
		$paths  = [];

		// `query` runs before wpdb drops the last statement's error; the first one still shows an older error.
		$watch = static function ( mixed $query ) use ( &$failed, &$sent, $wpdb ): mixed {
			$failed = $failed || ( $sent++ > 0 && '' !== $wpdb->last_error );

			return $query;
		};

		add_filter( 'query', $watch, PHP_INT_MIN );

		try {
			$paths  = self::paths( $addresses(), $prefix );
			$page   = self::refusing_page( $paths );
			$failed = $failed || ( $sent > 0 && '' !== $wpdb->last_error );
		} finally {
			remove_filter( 'query', $watch, PHP_INT_MIN );
		}

		if ( null !== $page ) {
			self::refuse( ...$page );
		} elseif ( $failed && self::may_have_rules() ) {
			// Pods keeps a page it found for an hour, also one whose rule it could not read.
			foreach ( $paths as $path ) {
				pods_cache_clear( $path, 'pods_object_page_wildcard' );
			}

			nocache_headers();
			// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's own text.
			wp_die( esc_html( __( 'Error establishing a database connection' ) ), '', [ 'response' => 503 ] );
		}
	}

	/**
	 * The addresses as Pods names pages: below the site's folder, without slashes at the ends. The request's own path is
	 * left out, Pods has compared it.
	 *
	 * @param array<int, string> $addresses Full URLs.
	 * @param string             $prefix    The default language's path prefix.
	 * @return list<string>
	 */
	private static function paths( array $addresses, string $prefix ): array {
		$paths = [];

		foreach ( $addresses as $address ) {
			$path    = self::path( $address );
			$paths[] = $path;

			if ( '' !== $prefix && str_starts_with( $path, $prefix . '/' ) ) {
				$paths[] = substr( $path, strlen( $prefix ) + 1 );
			}
		}

		return array_values( array_diff( array_unique( $paths ), [ '', self::path( '/' . self::request_path() ) ] ) );
	}

	/**
	 * A URL's path below the site's folder.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	private static function path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = is_string( $path ) ? $path : '';
		$home = get_option( 'home' );
		$home = is_string( $home ) ? rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' ) : '';

		return trim( '' !== $home && str_starts_with( $path . '/', $home . '/' ) ? substr( $path, strlen( $home ) ) : $path, '/' );
	}

	/**
	 * The first Pod Page of these paths that refuses this user and sends visitors elsewhere, with the paths.
	 *
	 * @param list<string> $paths Paths.
	 * @return array{0: array<array-key, mixed>, 1: list<string>}|null
	 */
	private static function refusing_page( array $paths ): ?array {
		// Pods cuts the path of get_home_url() off, which is this language's by now.
		$home = (string) wp_parse_url( get_home_url(), PHP_URL_PATH );
		$home = '/' === $home ? '' : $home;

		foreach ( $paths as $path ) {
			$page = \Pods_Pages::exists( $home . '/' . $path );

			$rule = is_array( $page ) && is_array( $page['options'] ?? null ) ? $page['options'] : [];

			// Without the redirect option, or a target for it, Pods itself leaves WordPress' content open.
			if ( empty( $rule['restrict_redirect'] ) || ( empty( $rule['restrict_redirect_login'] ) && empty( $rule['restrict_redirect_url'] ) ) ) {
				continue;
			}

			/** This filter is Pods' own (components/Pages.php). */
			if ( ! apply_filters( 'pods_pages_permission', pods_permission( $page ), $page ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Pods' filter.
				return [ $page, $paths ];
			}
		}

		return null;
	}

	/**
	 * Let Pods send the visitor where the Pod Page says; 403 where that would come back here or Pods does not.
	 *
	 * @param array<array-key, mixed> $page The Pod Page.
	 * @param list<string>            $paths This page's paths.
	 * @return void
	 */
	private static function refuse( array $page, array $paths ): void {
		$options = (array) $page['options'];
		$login   = ! empty( $options['restrict_redirect_login'] );
		$target  = is_string( $options['restrict_redirect_url'] ?? null ) ? $options['restrict_redirect_url'] : '';

		nocache_headers();

		$paths[] = self::path( '/' . self::request_path() );
		/** @var object{components: array<string, array{object?: object}>}|null $components */
		$components = \PodsInit::$components ?? null;
		$pages      = $components->components['pages']['object'] ?? null;

		// wp-login.php sends a logged-in user straight back.
		if ( $pages instanceof \Pods_Pages && ! ( $login ? is_user_logged_in() : in_array( self::path( $target ), $paths, true ) ) ) {
			\Pods_Pages::$exists = $page;
			$pages->precode();
		}

		self::deny();
	}

	/**
	 * Core's answer to a page this user may not see.
	 *
	 * @return never
	 */
	private static function deny(): never {
		nocache_headers();
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's own text.
		wp_die( esc_html( __( 'Sorry, you are not allowed to access this page.' ) ), '', [ 'response' => 403 ] );
	}

	/**
	 * Whether a Pod Page sends visitors elsewhere; true also when that cannot be read.
	 *
	 * @return bool
	 */
	private static function may_have_rules(): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only after a failed read.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT EXISTS( SELECT 1 FROM %i WHERE meta_key = 'restrict_redirect' AND meta_value NOT IN ( '', '0' ) )", $wpdb->postmeta ) );

		return '' !== $wpdb->last_error || '0' !== (string) $found;
	}
}
