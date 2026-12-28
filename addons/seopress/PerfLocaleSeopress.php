<?php
/**
 * PerfLocale SEOPress addon.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEOPress integration: translatable SEO meta, sitemap alternates and schema.
 *
 * No hreflang suppression: SEOPress leaves hreflang to multilingual plugins.
 */
final class PerfLocaleSeopress implements \PerfLocale\Addon\AddonInterface {

	/**
	 * Minimum tested SEOPress version.
	 */
	private const MIN_VERSION = '6.0';

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'seopress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'SEOPress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_version(): string {
		return '1.0.0';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_required_plugins(): array {
		return [ 'wp-seopress/seopress.php' ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		if ( ! function_exists( 'seopress_get_service' ) && ! class_exists( 'SEOPRESS_Functions' ) ) {
			return false;
		}

		if ( defined( 'SEOPRESS_VERSION' ) && version_compare( SEOPRESS_VERSION, self::MIN_VERSION, '<' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * The sitemap code, loaded at the first sitemap hook.
	 *
	 * @var \PerfLocaleSeopressSitemap|null
	 */
	private ?\PerfLocaleSeopressSitemap $sitemap = null;

	/**
	 * The sitemap code; it reads the hreflang service through this add-on.
	 *
	 * @return \PerfLocaleSeopressSitemap
	 */
	private function sitemap(): \PerfLocaleSeopressSitemap {
		if ( null === $this->sitemap ) {
			require_once __DIR__ . '/PerfLocaleSeopressSitemap.php';
			$this->sitemap = new \PerfLocaleSeopressSitemap( fn(): ?\PerfLocale\Frontend\HreflangTags => $this->hreflang() );
		}

		return $this->sitemap;
	}

	/**
	 * Lazily resolve PerfLocale's hreflang service.
	 *
	 * Null in admin (non-AJAX): the service is front-end only.
	 *
	 * @return \PerfLocale\Frontend\HreflangTags|null
	 */
	private function hreflang(): ?\PerfLocale\Frontend\HreflangTags {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'hreflang' ) ) {
			return null;
		}

		$service = $plugin->get( 'hreflang' );

		return $service instanceof \PerfLocale\Frontend\HreflangTags ? $service : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( \PerfLocale\Plugin $plugin ): void {
		// Register SEOPress meta keys as translatable.
		add_filter( 'perflocale/translatable_meta_keys', [ $this, 'add_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/translatable_meta_keys', [ $this, 'add_mt_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/meta_key_format', [ $this, 'mt_meta_key_format' ], 10, 3 );

		// A field a person empties stays empty: the clear is recorded in the
		// post's seed-cleared marker, which machine translation and the seed honour.
		\PerfLocale\Translation\SyncMeta::track_seed_clears( $this->add_meta_keys( [], '' ) );

		// A custom canonical or redirect names one address: a new translation does not take it. A term's noindex it does.
		add_filter( 'perflocale/translation/excluded_meta_keys', [ \PerfLocale\Seo\NewTranslationSeo::class, 'exclude_seopress' ] );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'term_noindex_seopress' ], 10, 5 );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'map_primary_terms' ], 10, 3 );

		// og:locale needs no handling: PerfLocale filters WordPress's `locale`,
		// so SEOPress's own og:locale already reflects the current language.

		// SEOPress removes core's rel_canonical, so the missing-translation canonical guard
		// rides SEOPress's filter; HreflangTags leaves a `_seopress_robots_canonical` override alone.
		add_filter( 'seopress_titles_canonical', [ $this, 'pin_fallback_canonical' ] );

		// Query mode: og:url comes from the clean home URL too, and follows the canonical.
		if ( 'query' === $plugin->settings()->get_url_mode() ) {
			add_filter( 'seopress_social_og_url', [ $this, 'pin_fallback_canonical' ] );
		}

		if ( $plugin->settings()->get( 'seo_sitemap_enabled', true ) ) {
			// PHP_INT_MAX: capture after every URL rewriter, so the map key is the final URL
			// add_sitemap_alternates() looks up.
			add_filter( 'seopress_sitemaps_single_url', [ $this, 'capture_sitemap_entry' ], PHP_INT_MAX, 2 );
			add_filter( 'seopress_sitemaps_term_single_url', [ $this, 'capture_sitemap_entry' ], PHP_INT_MAX, 2 );

			// Inject alternate language URLs into SEOPress sitemap entries.
			add_filter( 'seopress_sitemaps_url', [ $this, 'add_sitemap_alternates' ], 10, 2 );

			// Add xhtml namespace to SEOPress sitemap urlset.
			add_filter( 'seopress_sitemaps_urlset', [ $this, 'add_urlset_xhtml_namespace' ] );

			// All languages' terms in taxonomy sitemaps; registered on sitemap requests only,
			// because get_terms_args runs on every term query.
			if ( $this->is_sitemap_request() ) {
				add_filter( 'get_terms_args', [ $this, 'include_all_languages_in_sitemap' ] );

				// Last, so the arguments are final: the alternates follow them.
				add_filter( 'seopress_sitemaps_single_term_query', [ $this, 'note_term_query' ], PHP_INT_MAX );

				// The posts of a page, and their count in the index.
				add_filter( 'seopress_sitemaps_single_query', [ $this, 'exclude_inactive_language_posts' ] );
				add_filter( 'seopress_sitemaps_single_query', [ $this, 'expect_page_posts' ], PHP_INT_MAX );
				add_filter( 'seopress_sitemaps_index_post_types_query', [ $this, 'exclude_inactive_language_posts' ] );
			}
		}

		// Schema enrichment, only when on. SEOPress has no `seopress_schema_graph` filter:
		// its decoded JSON-LD passes through `seopress_json_schema_generator_get_jsons`.
		if ( $plugin->has( 'settings' ) && $plugin->get( 'settings' )->seo_schema_enrichment_enabled() ) {
			add_filter( 'seopress_json_schema_generator_get_jsons', [ $this, 'filter_schema_graph' ] );
		}
	}

	/**
	 * Pin SEOPress's canonical on a missing-translation fallback render.
	 *
	 * SEOPress passes the whole `<link>` element, its href htmlspecialchars( urldecode() ):
	 * the guard gets the href still percent-decoded (re-encoding is lossy; HreflangTags
	 * decodes both sides). An unchanged href returns the tag byte for byte. The og:url `<meta>` comes here in query
	 * mode; for a post it holds the request path, so the post's address is offered in its place.
	 *
	 * @param mixed $canonical_tag Canonical `<link>` or og:url `<meta>` element SEOPress built.
	 * @return mixed
	 */
	public function pin_fallback_canonical( $canonical_tag ) {
		if ( ! is_string( $canonical_tag ) || $canonical_tag === '' ) {
			return $canonical_tag;
		}

		$hreflang = $this->hreflang();

		if ( ! $hreflang ) {
			return $canonical_tag;
		}

		if ( ! preg_match( '/(href|content)="([^"]*)"/', $canonical_tag, $matches ) ) {
			return $canonical_tag;
		}

		$current = wp_specialchars_decode( $matches[2], ENT_QUOTES );
		$offered = $current;

		if ( 'content' === $matches[1] && is_singular() ) {
			$link    = (string) get_permalink( get_queried_object_id() );
			$offered = urldecode( untrailingslashit( (string) strtok( $link, '?' ) ) ) === untrailingslashit( $current ) ? $link : $current;
		}

		$pinned = $hreflang->filter_seo_plugin_canonical( $offered );

		if ( ! is_string( $pinned ) || in_array( $current, [ $pinned, urldecode( $pinned ) ], true ) ) {
			return $canonical_tag;
		}

		return str_replace(
			$matches[0],
			$matches[1] . '="' . esc_attr( $pinned ) . '"',
			$canonical_tag
		);
	}

	/**
	 * On sitemap requests, make PerfLocale's term-query filter include every language's terms.
	 *
	 * @param array<string, mixed> $args get_terms() query args.
	 * @return array<string, mixed>
	 */
	public function include_all_languages_in_sitemap( array $args ): array {
		$sitemap = $this->is_sitemap_request() ? \PerfLocale\Plugin::get_instance()->get( 'seo_sitemap' ) : null;

		return $sitemap instanceof \PerfLocale\Seo\SitemapIntegration ? $sitemap->include_all_languages_taxonomies( $args ) : $args;
	}

	/**
	 * Note the arguments SEOPress lists a taxonomy sitemap's terms with.
	 *
	 * @param mixed $args Term query arguments.
	 * @return mixed Unchanged.
	 */
	public function note_term_query( $args ) {
		if ( is_array( $args ) ) {
			$this->sitemap()->note_term_query( $args );
		}

		return $args;
	}

	/**
	 * SEOPress is about to query a page's posts.
	 *
	 * @param mixed $args Post query arguments.
	 * @return mixed Unchanged.
	 */
	public function expect_page_posts( $args ) {
		if ( is_array( $args ) ) {
			$this->sitemap()->expect_page_posts( $args );
		}

		return $args;
	}

	/**
	 * Leave the posts of an inactive language out of SEOPress's post sitemap and its page count.
	 *
	 * @param mixed $args Post query arguments.
	 * @return mixed
	 */
	public function exclude_inactive_language_posts( $args ) {
		return is_array( $args ) ? $this->sitemap()->exclude_inactive_language_posts( $args ) : $args;
	}

	/**
	 * Whether the current request renders an XML sitemap.
	 *
	 * Memoised: REQUEST_URI is fixed before plugins_loaded.
	 *
	 * @return bool
	 */
	private function is_sitemap_request(): bool {
		static $is_sitemap = null;

		if ( $is_sitemap === null ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
				: '';
			$is_sitemap  = \PerfLocale\Helper::is_sitemap_uri( $request_uri );
		}

		return $is_sitemap;
	}

	/**
	 * Enrich SEOPress's schema graph via the shared SchemaEnricher.
	 *
	 * A map keyed by schema slug (null for an empty schema): enrich entity by entity, keep the keys.
	 *
	 * @param array<string, array<string, mixed>|null>|mixed $graph SEOPress schema map.
	 * @return array<string, array<string, mixed>|null>|mixed
	 */
	public function filter_schema_graph( $graph ) {
		if ( ! is_array( $graph ) ) {
			return $graph;
		}

		$enriched = [];

		foreach ( $graph as $key => $entity ) {
			$enriched[ $key ] = is_array( $entity )
				? \PerfLocale\Seo\SchemaEnricher::enrich_single( $entity )
				: $entity;
		}

		return $enriched;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_fields(): array {
		return [];
	}

	/**
	 * Add SEOPress meta keys as translatable.
	 *
	 * @param array<int, string> $keys Meta keys.
	 * @param string             $post_type Post type.
	 * @return array<int, string>
	 */
	public function add_meta_keys( array $keys, string $post_type ): array {
		$keys[] = '_seopress_titles_title';
		$keys[] = '_seopress_titles_desc';
		$keys[] = '_seopress_social_fb_title';
		$keys[] = '_seopress_social_fb_desc';
		$keys[] = '_seopress_social_twitter_title';
		$keys[] = '_seopress_social_twitter_desc';

		return $keys;
	}

	/**
	 * Machine-translatable SEO meta (titles, descriptions, social), gated by mt_meta_seo.
	 *
	 * @param array<int, string> $keys      Meta keys.
	 * @param string             $post_type Post type.
	 * @return array<int, string>
	 */
	/**
	 * SEOPress meta keys this addon machine-translates, all plain text (text mode).
	 */
	private const MT_TEXT_KEYS = [
		'_seopress_titles_title',
		'_seopress_titles_desc',
		'_seopress_social_fb_title',
		'_seopress_social_fb_desc',
		'_seopress_social_twitter_title',
		'_seopress_social_twitter_desc',
	];

	public function add_mt_meta_keys( array $keys, string $post_type ): array {
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );

		if ( ! (bool) $settings->get( 'mt_meta_seo', true ) ) {
			return $keys;
		}

		return array_merge( $keys, self::MT_TEXT_KEYS );
	}

	/**
	 * Route SEOPress's plain-text SEO meta to the provider's text mode so the
	 * stored translation keeps a literal '&' instead of an entity-escaped one.
	 *
	 * @param string $format    Inherited format ('html' default).
	 * @param string $key       Meta key.
	 * @param string $post_type Source post type.
	 * @return string 'text' for this addon's SEO keys, else $format.
	 */
	public function mt_meta_key_format( string $format, string $key, string $post_type ): string {
		return 'copy' !== $format && in_array( $key, self::MT_TEXT_KEYS, true ) ? 'text' : $format;
	}


	/**
	 * Add xhtml namespace declaration to the SEOPress sitemap urlset tag.
	 *
	 * @param string $urlset Urlset opening tag.
	 * @return string
	 */
	public function add_urlset_xhtml_namespace( string $urlset ): string {
		if ( strpos( $urlset, 'xmlns:xhtml' ) === false ) {
			$urlset = str_replace(
				'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"',
				'xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml"',
				$urlset
			);
		}

		return $urlset;
	}

	/**
	 * Map a post or term entry's loc to the object behind it.
	 *
	 * @param mixed $url    Sitemap entry data; null or false for an entry another callback dropped.
	 * @param mixed $object The post or term.
	 * @return mixed Entry data, unchanged.
	 */
	public function capture_sitemap_entry( $url, $object ) {
		return $this->sitemap()->capture_sitemap_entry( $url, $object );
	}

	/**
	 * Add xhtml:link alternates to a SEOPress sitemap entry's rendered XML.
	 *
	 * Untyped: SEOPress passes ( '', null ) for a post its own noindex rule dropped.
	 *
	 * @param string|mixed              $output Sitemap URL entry XML.
	 * @param array<string,mixed>|mixed $url    URL data array with 'loc', 'mod', 'images' keys.
	 * @return string|mixed
	 */
	public function add_sitemap_alternates( $output, $url ) {
		if ( ! is_string( $output ) || ! is_array( $url ) ) {
			return $output;
		}

		return $this->sitemap()->add_sitemap_alternates( $output, $url );
	}

}
