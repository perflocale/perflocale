<?php
/**
 * PerfLocale Yoast SEO addon.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Yoast SEO integration: translatable SEO meta, sitemap alternates, breadcrumbs and schema.
 *
 * No hreflang suppression: Yoast emits no hreflang of its own.
 */
final class PerfLocaleYoast implements \PerfLocale\Addon\AddonInterface {

	/**
	 * Minimum tested Yoast SEO version (its sitemap and breadcrumb hooks).
	 */
	private const MIN_VERSION = '14.0';

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'yoast';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'Yoast SEO';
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
		return [ 'wordpress-seo/wp-seo.php' ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return false;
		}

		return version_compare( WPSEO_VERSION, self::MIN_VERSION, '>=' );
	}

	/**
	 * The sitemap code, loaded at the first sitemap hook.
	 *
	 * @var \PerfLocaleYoastSitemap|null
	 */
	private ?\PerfLocaleYoastSitemap $sitemap = null;

	/**
	 * The sitemap code; it reads the hreflang service through this add-on.
	 *
	 * @return \PerfLocaleYoastSitemap
	 */
	private function sitemap(): \PerfLocaleYoastSitemap {
		if ( null === $this->sitemap ) {
			require_once __DIR__ . '/PerfLocaleYoastSitemap.php';
			$this->sitemap = new \PerfLocaleYoastSitemap( fn(): ?\PerfLocale\Frontend\HreflangTags => $this->hreflang() );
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
		// Register Yoast meta keys as translatable.
		add_filter( 'perflocale/translatable_meta_keys', [ $this, 'add_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/translatable_meta_keys', [ $this, 'add_mt_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/meta_key_format', [ $this, 'mt_meta_key_format' ], 10, 3 );

		// A field a person empties stays empty: the clear is recorded in the
		// post's seed-cleared marker, which machine translation and the seed honour.
		\PerfLocale\Translation\SyncMeta::track_seed_clears( $this->add_meta_keys( [], '' ) );

		// A custom canonical or redirect names one address: a new translation does not take it. A term's noindex it does.
		add_filter( 'perflocale/translation/excluded_meta_keys', [ \PerfLocale\Seo\NewTranslationSeo::class, 'exclude_yoast' ] );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'term_noindex_yoast' ], 10, 5 );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'map_primary_terms' ], 10, 3 );

		// og:locale needs no handling: PerfLocale filters WordPress's `locale`,
		// so Yoast's own og:locale already reflects the current language.

		// Yoast removes core's rel_canonical, so the missing-translation canonical guard
		// rides Yoast's filter; HreflangTags leaves a `_yoast_wpseo_canonical` override alone.
		add_filter( 'wpseo_canonical', [ $this, 'pin_fallback_canonical' ] );

		// Query mode: og:url comes from the clean home URL too, and follows the canonical.
		if ( 'query' === $plugin->settings()->get_url_mode() ) {
			add_filter( 'wpseo_opengraph_url', [ $this, 'pin_fallback_canonical' ] );
		}

		// Yoast stores one address per page, built in the language of the request that wrote it: use the address of now.
		add_filter( 'wpseo_dynamic_permalinks_enabled', [ $this, 'use_live_address' ] );
		add_filter( 'wpseo_breadcrumb_indexables', [ $this, 'refresh_breadcrumb_addresses' ] );
		add_filter( 'wpseo_frontend_presentation', [ $this, 'use_live_tagline' ] );

		if ( $plugin->settings()->get( 'seo_sitemap_enabled', true ) ) {
			// PHP_INT_MAX: capture after every URL rewriter, so the map key is the final URL
			// add_sitemap_alternates() looks up (its url_to_postid() fallback misses terms).
			add_filter( 'wpseo_sitemap_entry', [ $this, 'capture_sitemap_entry' ], PHP_INT_MAX, 3 );

			// Add alternate URLs to Yoast's sitemap entries.
			add_filter( 'wpseo_sitemap_url', [ $this, 'add_sitemap_alternates' ], 10, 2 );

			// All languages' terms in taxonomy sitemaps; registered on sitemap requests only,
			// because get_terms_args runs on every term query.
			if ( $this->is_sitemap_request() ) {
				add_filter( 'get_terms_args', [ $this, 'include_all_languages_in_sitemap' ] );
				add_filter( 'get_terms', [ \PerfLocale\Seo\SitemapPage::class, 'prime_term_links' ], 20, 3 );

				// Yoast lists and counts posts with its own statements.
				add_filter( 'wpseo_posts_where', [ $this, 'exclude_inactive_language_posts' ], 10, 2 );
				add_filter( 'update_post_metadata_cache', [ $this, 'prime_links' ], PHP_INT_MAX, 2 );
				add_filter( 'wpseo_typecount_where', [ $this, 'exclude_inactive_language_posts' ], 10, 2 );
			}

			// Add xhtml namespace to Yoast sitemap urlset.
			add_filter( 'wpseo_sitemap_urlset', [ $this, 'add_urlset_xhtml_namespace' ] );
		}

		// Translate breadcrumb links.
		add_filter( 'wpseo_breadcrumb_links', [ $this, 'translate_breadcrumbs' ] );

		// Schema inLanguage and translation siblings, registered only when enrichment is on.
		if ( $plugin->has( 'settings' ) && $plugin->get( 'settings' )->seo_schema_enrichment_enabled() ) {
			add_filter( 'wpseo_schema_graph', [ $this, 'filter_schema_graph' ] );
		}
	}

	/**
	 * Pin Yoast's canonical on a missing-translation fallback render.
	 *
	 * @param mixed $canonical Canonical URL Yoast computed.
	 * @return mixed
	 */
	public function pin_fallback_canonical( $canonical ) {
		$hreflang = $this->hreflang();

		return $hreflang ? $hreflang->filter_seo_plugin_canonical( $canonical ) : $canonical;
	}

	/**
	 * Let Yoast build the page's address live, except where it cannot: null on a date archive, the file on an attachment page.
	 *
	 * @param mixed $enabled Yoast's own option.
	 * @return bool
	 */
	public function use_live_address( $enabled ): bool {
		return $enabled || ! ( is_date() || is_attachment() );
	}

	/**
	 * Give each breadcrumb row its address of now; a row without one keeps the stored address.
	 *
	 * @param mixed $rows Yoast's rows for the trail.
	 * @return mixed
	 */
	public function refresh_breadcrumb_addresses( $rows ) {
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( ! is_object( $row ) || 'attachment' === $row->object_sub_type ) {
				continue;
			}

			$url = match ( $row->object_type ) {
				'home-page'         => home_url( '/' ),
				'post'              => get_permalink( (int) $row->object_id ),
				'term'              => get_term_link( (int) $row->object_id ),
				'post-type-archive' => get_post_type_archive_link( (string) $row->object_sub_type ),
				'user'              => get_author_posts_url( (int) $row->object_id ),
				default             => '',
			};

			if ( is_string( $url ) && '' !== $url ) {
				$row->permalink = $url;
			}
		}

		return $rows;
	}

	/**
	 * Describe the latest-posts home page by the tagline of now, where Yoast stored the tagline because its own field is empty.
	 *
	 * @param mixed $presentation Yoast's data for the page's meta tags.
	 * @return mixed
	 */
	public function use_live_tagline( $presentation ) {
		$row = is_object( $presentation ) ? $presentation->model ?? null : null;

		if ( is_object( $row ) && 'home-page' === $row->object_type && ! \WPSEO_Options::get( 'metadesc-home-wpseo' ) ) {
			$row->description = get_bloginfo( 'description' );
		}

		return $presentation;
	}

	/**
	 * Enrich Yoast's schema graph via the shared SchemaEnricher.
	 *
	 * @param array<int, array<string, mixed>>|mixed $graph Yoast schema graph (list of entities).
	 * @return array<int, array<string, mixed>>|mixed
	 */
	public function filter_schema_graph( $graph ) {
		if ( ! is_array( $graph ) ) {
			return $graph;
		}

		return \PerfLocale\Seo\SchemaEnricher::enrich_graph( $graph );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_fields(): array {
		return [];
	}

	/**
	 * Add Yoast meta keys as translatable.
	 *
	 * @param array<int, string> $keys Meta keys.
	 * @param string             $post_type Post type.
	 * @return array<int, string>
	 */
	public function add_meta_keys( array $keys, string $post_type ): array {
		$keys[] = '_yoast_wpseo_title';
		$keys[] = '_yoast_wpseo_metadesc';
		$keys[] = '_yoast_wpseo_focuskw';
		$keys[] = '_yoast_wpseo_opengraph-title';
		$keys[] = '_yoast_wpseo_opengraph-description';
		$keys[] = '_yoast_wpseo_twitter-title';
		$keys[] = '_yoast_wpseo_twitter-description';

		return $keys;
	}

	/**
	 * Yoast meta keys this addon machine-translates, all plain text (text mode).
	 */
	private const MT_TEXT_KEYS = [
		'_yoast_wpseo_title',
		'_yoast_wpseo_metadesc',
		'_yoast_wpseo_opengraph-title',
		'_yoast_wpseo_opengraph-description',
		'_yoast_wpseo_twitter-title',
		'_yoast_wpseo_twitter-description',
	];

	/** The focus keyphrase: one phrase, text mode. */
	private const MT_KEYWORD_KEY = '_yoast_wpseo_focuskw';

	/**
	 * Machine-translatable SEO meta (titles, descriptions, social), gated by mt_meta_seo; the focus keyphrase also by mt_meta_seo_keywords.
	 *
	 * @param array<int, string> $keys      Meta keys.
	 * @param string             $post_type Post type.
	 * @return array<int, string>
	 */
	public function add_mt_meta_keys( array $keys, string $post_type ): array {
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );

		if ( ! (bool) $settings->get( 'mt_meta_seo', true ) ) {
			return $keys;
		}

		return array_merge( $keys, self::MT_TEXT_KEYS, (bool) $settings->get( 'mt_meta_seo_keywords', false ) ? [ self::MT_KEYWORD_KEY ] : [] );
	}

	/**
	 * Route Yoast's plain-text SEO meta to the provider's text mode so the
	 * stored translation keeps a literal '&' instead of an entity-escaped one.
	 *
	 * @param string $format    Inherited format ('html' default).
	 * @param string $key       Meta key.
	 * @param string $post_type Source post type.
	 * @return string 'text' for this addon's SEO keys, else $format.
	 */
	public function mt_meta_key_format( string $format, string $key, string $post_type ): string {
		return 'copy' !== $format && ( self::MT_KEYWORD_KEY === $key || in_array( $key, self::MT_TEXT_KEYS, true ) ) ? 'text' : $format;
	}


	/**
	 * Include all language terms in get_terms() during Yoast sitemap generation.
	 *
	 * @param array<string, mixed> $args Term query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages_in_sitemap( array $args ): array {
		$sitemap = $this->is_sitemap_request() ? \PerfLocale\Plugin::get_instance()->get( 'seo_sitemap' ) : null;

		return $sitemap instanceof \PerfLocale\Seo\SitemapIntegration ? $sitemap->include_all_languages_taxonomies( $args ) : $args;
	}

	/**
	 * Leave the posts of an inactive language out of Yoast's post sitemap and its page count.
	 *
	 * @param mixed $where     Conditions so far: '' or false, or a string starting with AND.
	 * @param mixed $post_type Post type listed.
	 * @return mixed
	 */
	public function exclude_inactive_language_posts( $where, $post_type = '' ) {
		return $this->sitemap()->exclude_inactive_language_posts( $where, $post_type );
	}

	/**
	 * Load the links of a batch of sitemap posts at once: Yoast asks for each one's address next.
	 *
	 * @param mixed $check Another callback's answer, or null.
	 * @param mixed $ids   Post IDs.
	 * @return mixed Unchanged.
	 */
	public function prime_links( $check, $ids = [] ) {
		if ( null === $check && is_array( $ids ) && \PerfLocale\Seo\SitemapPage::loads_page_of( 'WPSEO_Post_Type_Sitemap_Provider' ) ) {
			$this->sitemap()->prime_links( $ids );
		}

		return $check;
	}

	/**
	 * Whether the current request renders an XML sitemap.
	 *
	 * Memoised: the request is fixed before plugins_loaded.
	 *
	 * @return bool
	 */
	private function is_sitemap_request(): bool {
		static $is_sitemap = null;

		if ( $is_sitemap === null ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
				: '';
			// Yoast reads the type from the query var alone, as with plain permalinks. Core takes it from either array.
			$type        = $_GET['sitemap'] ?? $_POST['sitemap'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Compared only.
			$is_sitemap  = \PerfLocale\Helper::is_sitemap_uri( $request_uri )
				|| ( is_string( $type ) && '' !== $type && ! is_admin() && ! \PerfLocale\Helper::is_rest_request() );
		}

		return $is_sitemap;
	}

	/**
	 * Pin an untranslated entry's loc, then map that loc to the post or term behind it.
	 *
	 * @param array<string, mixed> $url_data Sitemap entry data array.
	 * @param string               $type Object type ('post' or 'term').
	 * @param object               $object The post or term object.
	 * @return array<string, mixed> Entry data.
	 */
	public function capture_sitemap_entry( $url_data, string $type, $object ) {
		// Untyped on purpose (a typed parameter would fatal): see the helper's capture_sitemap_entry().
		return $this->sitemap()->capture_sitemap_entry( $url_data, $type, $object );
	}

	/**
	 * Add xhtml namespace declaration to the Yoast sitemap urlset tag.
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
	 * Add xhtml:link alternates to a Yoast sitemap entry's rendered XML.
	 *
	 * @param string              $output Sitemap URL entry XML.
	 * @param array<string,mixed> $url URL data array with 'loc', 'mod', 'images' keys.
	 * @return string
	 */
	public function add_sitemap_alternates( string $output, array $url ): string {
		return $this->sitemap()->add_sitemap_alternates( $output, $url );
	}

	/**
	 * Translate breadcrumb links to use translated post titles and URLs.
	 *
	 * @param array<int, array<string, string>>|mixed $links Breadcrumb links.
	 * @return array<int, array<string, string>>|mixed Links, unchanged when
	 *                                                they are not a crumb array.
	 */
	public function translate_breadcrumbs( $links ) {
		// Untyped on purpose: Yoast keeps its own crumbs when a callback returns a
		// non-array, so a typed parameter would turn its notice into a fatal.
		if ( ! is_array( $links ) ) {
			return $links;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return $links;
		}

		$slug = $plugin->get( 'router' )->get_current_slug();

		if ( $slug === '' ) {
			return $links;
		}

		// Per request: Yoast can render breadcrumbs several times in one request.
		static $manager = null;

		if ( $manager === null ) {
			$manager = new \PerfLocale\Translation\PostTranslationManager(
				$plugin->get( 'cache' ),
				$plugin->get( 'settings' )
			);
		}

		foreach ( $links as &$link ) {
			if ( empty( $link['id'] ) ) {
				continue;
			}

			$translated_id = $manager->get_translation_id( (int) $link['id'], $slug );

			if ( $translated_id && $translated_id !== (int) $link['id'] ) {
				$translated_post = get_post( $translated_id );

				// Publicly viewable siblings only: Yoast emits BreadcrumbList JSON-LD even
				// when no trail is shown, and every translation starts as a draft.
				if ( $translated_post instanceof \WP_Post && $this->is_publicly_viewable_translation( $translated_id ) ) {
					// The stored title without tags, as Yoast makes the text of
					// its own crumbs: its presenter prints crumb text as is.
					$link['text'] = wp_strip_all_tags( $translated_post->post_title, true );
					$link['url']  = get_permalink( $translated_id );
					$link['id']   = $translated_id;
				}
			}
		}

		unset( $link );

		return $links;
	}

	/**
	 * Whether a translated post may be shown to the current visitor.
	 *
	 * Same rule as the ACF, Meta Box and Pods addons: core's rule (WP 5.7+), else a public status.
	 *
	 * @param int $post_id Translated post ID.
	 * @return bool
	 */
	private function is_publicly_viewable_translation( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return (bool) is_post_publicly_viewable( $post_id );
		}

		$status = get_post_status( $post_id );

		return is_string( $status ) && in_array( $status, get_post_stati( [ 'public' => true ] ), true );
	}

}
