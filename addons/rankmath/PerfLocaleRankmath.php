<?php
/**
 * PerfLocale Rank Math addon.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rank Math integration: translatable SEO meta, sitemap alternates and schema.
 *
 * No hreflang suppression: Rank Math emits hreflang only through a multilingual integration.
 */
final class PerfLocaleRankmath implements \PerfLocale\Addon\AddonInterface {

	/**
	 * Minimum tested Rank Math version (its sitemap filters).
	 */
	private const MIN_VERSION = '1.0.46';

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'rankmath';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'Rank Math';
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
		return [ 'seo-by-rank-math/rank-math.php' ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		if ( ! class_exists( 'RankMath' ) ) {
			return false;
		}

		if ( defined( 'RANK_MATH_VERSION' ) && version_compare( RANK_MATH_VERSION, self::MIN_VERSION, '<' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * The sitemap code, loaded at the first sitemap hook.
	 *
	 * @var \PerfLocaleRankmathSitemap|null
	 */
	private ?\PerfLocaleRankmathSitemap $sitemap = null;

	/**
	 * The sitemap code; it reads the hreflang service through this add-on.
	 *
	 * @return \PerfLocaleRankmathSitemap
	 */
	private function sitemap(): \PerfLocaleRankmathSitemap {
		if ( null !== $this->sitemap ) {
			return $this->sitemap;
		}

		require_once __DIR__ . '/PerfLocaleRankmathSitemap.php';
		$sitemap       = new \PerfLocaleRankmathSitemap( fn(): ?\PerfLocale\Frontend\HreflangTags => $this->hreflang() );
		$this->sitemap = $sitemap;

		// Rank Math builds a sitemap's entries before its urlset.
		$this->register_sitemap_namespace();

		return $sitemap;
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
		// Register Rank Math meta keys as translatable.
		add_filter( 'perflocale/translatable_meta_keys', [ $this, 'add_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/translatable_meta_keys', [ $this, 'add_mt_meta_keys' ], 10, 2 );
		add_filter( 'perflocale/mt/meta_key_format', [ $this, 'mt_meta_key_format' ], 10, 3 );

		// A field a person empties stays empty: the clear is recorded in the
		// post's seed-cleared marker, which machine translation and the seed honour.
		\PerfLocale\Translation\SyncMeta::track_seed_clears( $this->add_meta_keys( [], '' ) );

		// A custom canonical or redirect names one address: a new translation does not take it. A term's noindex it does.
		add_filter( 'perflocale/translation/excluded_meta_keys', [ \PerfLocale\Seo\NewTranslationSeo::class, 'exclude_rankmath' ] );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'term_noindex_rankmath' ], 10, 5 );
		add_action( 'perflocale/translation/created', [ \PerfLocale\Seo\NewTranslationSeo::class, 'map_primary_terms' ], 10, 3 );

		add_action( 'perflocale/translation/created', [ $this, 'map_social_images' ], 10, 4 );

		// og:locale needs no handling: PerfLocale filters WordPress's `locale`,
		// so Rank Math's own og:locale already reflects the current language.

		// Rank Math removes core's rel_canonical, so the missing-translation canonical guard
		// rides Rank Math's filter; HreflangTags leaves an owner-set canonical alone.
		add_filter( 'rank_math/frontend/canonical', [ $this, 'pin_fallback_canonical' ] );

		if ( $plugin->settings()->get( 'seo_sitemap_enabled', true ) ) {
			// PHP_INT_MAX: capture after every URL rewriter, so the map key is the final URL
			// add_sitemap_alternates() looks up.
			add_filter( 'rank_math/sitemap/entry', [ $this, 'capture_sitemap_entry' ], PHP_INT_MAX, 3 );

			// Each sitemap page, on a request or from WP-CLI.
			add_filter( 'rank_math/sitemap/build_type', [ $this, 'begin_page' ] );

			// Add alternate URLs to Rank Math's rendered sitemap entries.
			add_filter( 'rank_math/sitemap/url', [ $this, 'add_sitemap_alternates' ], 10, 2 );

			// All languages' terms in taxonomy sitemaps; registered on sitemap requests only,
			// because get_terms_args runs on every term query.
			if ( $this->is_sitemap_request() ) {
				add_filter( 'get_terms_args', [ $this, 'include_all_languages_in_sitemap' ] );

				// Rank Math lists and counts posts with its own statements.
				add_filter( 'rank_math/sitemap/get_posts/where', [ $this, 'exclude_inactive_language_posts' ], 10, 2 );
				add_filter( 'rank_math/sitemap/post_count/where', [ $this, 'exclude_inactive_language_posts' ], 10, 2 );
			}
		}

		// Schema enrichment, only when on. Rank Math builds its graph on `rank_math/json_ld`
		// (there is no `rank_math/schema/data` filter); priority 100 runs after its own
		// add_schema (10) and connect_schema_entities (99), on the assembled graph.
		if ( $plugin->has( 'settings' ) && $plugin->get( 'settings' )->seo_schema_enrichment_enabled() ) {
			add_filter( 'rank_math/json_ld', [ $this, 'filter_schema_graph' ], 100, 1 );
		}
	}

	/**
	 * Point a new post translation's social images at the target language's attachment copies.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $object_type 'post' or 'term'.
	 * @param mixed $target_slug Target language slug.
	 * @param mixed $source_id   Source object ID.
	 * @return void
	 */
	public function map_social_images( $new_id, $object_type = '', $target_slug = '', $source_id = 0 ): void {
		if ( 'post' === $object_type && is_numeric( $new_id ) && is_string( $target_slug ) && '' !== $target_slug ) {
			require_once __DIR__ . '/PerfLocaleRankmathImages.php';
			\PerfLocaleRankmathImages::map( (int) $new_id, $target_slug, is_numeric( $source_id ) ? (int) $source_id : 0 );
		}
	}

	/**
	 * Pin Rank Math's canonical on a missing-translation fallback render.
	 *
	 * @param mixed $canonical Canonical URL Rank Math computed.
	 * @return mixed
	 */
	public function pin_fallback_canonical( $canonical ) {
		$hreflang = $this->hreflang();

		return $hreflang ? $hreflang->filter_seo_plugin_canonical( $canonical ) : $canonical;
	}

	/**
	 * Enrich Rank Math's schema graph via the shared SchemaEnricher.
	 *
	 * Rank Math passes a map keyed by snippet name, which enrich_graph() leaves untouched:
	 * enrich entity by entity and keep the keys. Never replace this loop with enrich_graph().
	 *
	 * @param array<string, array<string, mixed>>|mixed $graph Rank Math schema graph.
	 * @return array<string, array<string, mixed>>|mixed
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
	 * Add Rank Math meta keys as translatable.
	 *
	 * @param array<int, string> $keys Meta keys.
	 * @param string             $post_type Post type.
	 * @return array<int, string>
	 */
	public function add_meta_keys( array $keys, string $post_type ): array {
		$keys[] = 'rank_math_title';
		$keys[] = 'rank_math_description';
		$keys[] = 'rank_math_focus_keyword';
		$keys[] = 'rank_math_facebook_title';
		$keys[] = 'rank_math_facebook_description';
		$keys[] = 'rank_math_twitter_title';
		$keys[] = 'rank_math_twitter_description';

		return $keys;
	}

	/**
	 * Rank Math meta keys this addon machine-translates as plain text (text mode).
	 */
	private const MT_TEXT_KEYS = [
		'rank_math_title',
		'rank_math_description',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
	];

	/** The focus keywords: a "kw1,kw2" list, translated one keyword at a time. */
	private const MT_KEYWORD_KEY = 'rank_math_focus_keyword';

	/**
	 * Machine-translatable SEO meta (titles, descriptions, social), gated by mt_meta_seo; the focus keywords also by mt_meta_seo_keywords.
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
	 * Route Rank Math's plain-text SEO meta to the provider's text mode so the
	 * stored translation keeps a literal '&' instead of an entity-escaped one.
	 *
	 * @param string $format    Inherited format ('html' default).
	 * @param string $key       Meta key.
	 * @param string $post_type Source post type.
	 * @return string 'text' for this addon's SEO keys, 'keywords' for the focus keywords, else $format.
	 */
	public function mt_meta_key_format( string $format, string $key, string $post_type ): string {
		if ( 'copy' === $format ) {
			return $format;
		}

		if ( self::MT_KEYWORD_KEY === $key ) {
			return \PerfLocale\MachineTranslation\KeywordList::FORMAT;
		}

		return in_array( $key, self::MT_TEXT_KEYS, true ) ? 'text' : $format;
	}


	/**
	 * Include all language terms in get_terms() during Rank Math sitemap generation.
	 *
	 * @param array<string, mixed> $args Term query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages_in_sitemap( array $args ): array {
		$sitemap = $this->is_sitemap_request() ? \PerfLocale\Plugin::get_instance()->get( 'seo_sitemap' ) : null;

		return $sitemap instanceof \PerfLocale\Seo\SitemapIntegration ? $sitemap->include_all_languages_taxonomies( $args ) : $args;
	}

	/**
	 * Rank Math starts a sitemap page. It hands over a page's terms in get_terms() only; after UrlConverter's preload (5).
	 *
	 * @param mixed $type Sitemap type.
	 * @return mixed Unchanged.
	 */
	public function begin_page( $type ) {
		$this->sitemap()->begin_page();
		add_filter( 'get_terms', [ $this, 'prime_page_terms' ], 20, 3 );
		add_filter( 'update_post_metadata_cache', [ $this, 'prime_page_posts' ], PHP_INT_MAX, 2 );

		// Rank Math asks for the content of a page without entries.
		if ( is_string( $type ) ) {
			add_filter( "rank_math/sitemap/{$type}/content", [ $this, 'end_listing' ] );
		}

		return $type;
	}

	/**
	 * The page's entries are listed: its queries have run.
	 *
	 * @param mixed $content Content of a page without entries.
	 * @return mixed Unchanged.
	 */
	public function end_listing( $content = '' ) {
		remove_filter( 'get_terms', [ $this, 'prime_page_terms' ], 20 );
		remove_filter( 'update_post_metadata_cache', [ $this, 'prime_page_posts' ], PHP_INT_MAX );

		return $content;
	}

	/**
	 * Load what a post sitemap page reads of its posts at once. Rank Math hands over their IDs nowhere, but its get_posts()
	 * loads their meta: only that call counts, not another plugin's.
	 *
	 * @param mixed $check Another callback's answer, or null.
	 * @param mixed $ids   Post IDs.
	 * @return mixed Unchanged.
	 */
	public function prime_page_posts( $check, $ids = [] ) {
		if ( null === $check && is_array( $ids ) && \PerfLocale\Seo\SitemapPage::loads_page_of( 'RankMath\Sitemap\Providers\Post_Type' ) ) {
			$this->sitemap()->prime_page_posts( $ids );
		}

		return $check;
	}

	/**
	 * Load what a taxonomy sitemap page reads of its terms at once, when Rank Math's page query is answered: whole terms in
	 * term order, a page of them, without their meta. Its count query (number 0) is every term of the site.
	 *
	 * @param mixed $terms      Terms found.
	 * @param mixed $taxonomies Taxonomies (unused).
	 * @param mixed $args       Term query arguments.
	 * @return mixed Unchanged.
	 */
	public function prime_page_terms( $terms, $taxonomies = null, $args = [] ) {
		if ( is_array( $terms ) && is_array( $args ) && 'term_order' === ( $args['orderby'] ?? '' ) && 'all' === ( $args['fields'] ?? '' )
			&& false === ( $args['update_term_meta_cache'] ?? true ) && \PerfLocale\Util\Scalar::int( $args['number'] ?? 0 ) > 0
			&& \PerfLocale\Seo\SitemapPage::loads_page_of( 'RankMath\Sitemap\Providers\Taxonomy', 'get_terms', 'get_terms' ) ) {
			$this->sitemap()->prime_page_terms( $terms );
		}

		return $terms;
	}

	/**
	 * Leave the posts of an inactive language out of Rank Math's post sitemap and its page count.
	 *
	 * @param mixed $where     Conditions so far: '' or a string starting with AND.
	 * @param mixed $post_type Post type listed.
	 * @return mixed
	 */
	public function exclude_inactive_language_posts( $where, $post_type = '' ) {
		return $this->sitemap()->exclude_inactive_language_posts( $where, $post_type );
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
			// Rank Math reads the type from the query var alone, and stores that answer for the .xml URL. Core takes it from either array.
			$type        = $_GET['sitemap'] ?? $_POST['sitemap'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Compared only.
			$is_sitemap  = \PerfLocale\Helper::is_sitemap_uri( $request_uri )
				|| ( is_string( $type ) && '' !== $type && ! is_admin() && ! \PerfLocale\Helper::is_rest_request() );
		}

		return $is_sitemap;
	}

	/**
	 * Pin an untranslated entry's loc, then map that loc to the post or term behind it.
	 *
	 * @param array<string, mixed>|mixed $url_data Sitemap entry data, or what an earlier callback returned.
	 * @param string                     $type Object type ('post', 'term', 'user' or 'local').
	 * @param object|mixed               $object The post or term object.
	 * @return array<string, mixed>|mixed Entry data; anything else unchanged.
	 */
	public function capture_sitemap_entry( $url_data, string $type, $object ) {
		// Untyped on purpose (a typed parameter would fatal): see the helper's capture_sitemap_entry().
		return $this->sitemap()->capture_sitemap_entry( $url_data, $type, $object );
	}

	/**
	 * Register xhtml namespace filter on sitemap urlsets for all public types.
	 */
	public function register_sitemap_namespace(): void {
		foreach ( get_post_types( [ 'public' => true ] ) as $type ) {
			add_filter( "rank_math/sitemap/{$type}_urlset", [ $this, 'add_urlset_xhtml_namespace' ] );
		}
		foreach ( get_taxonomies( [ 'public' => true ] ) as $taxonomy ) {
			add_filter( "rank_math/sitemap/{$taxonomy}_urlset", [ $this, 'add_urlset_xhtml_namespace' ] );
		}
	}

	/**
	 * Add xhtml namespace declaration to a sitemap urlset tag.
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
	 * Add xhtml:link alternates to a Rank Math sitemap entry's rendered XML.
	 *
	 * @param string              $output Sitemap URL entry XML.
	 * @param array<string,mixed> $url URL data array with 'loc', 'mod', 'images' keys.
	 * @return string
	 */
	public function add_sitemap_alternates( string $output, array $url ): string {
		$this->end_listing();

		return $this->sitemap()->add_sitemap_alternates( $output, $url );
	}

}
