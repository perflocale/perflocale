<?php
/**
 * Hreflang tag output.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Frontend;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Router\LanguageRouter;
use PerfLocale\Router\UrlConverter;
use PerfLocale\Settings;
use PerfLocale\Translation\PostQueryFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outputs hreflang alternates for every language version of the current page, plus x-default.
 */
final class HreflangTags {

	/**
	 * @var LanguageRouter
	 */
	private readonly LanguageRouter $router;

	/**
	 * @var UrlConverter
	 */
	private readonly UrlConverter $url_converter;

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * The only markup the tags may hold: wp_kses_post() does not allow `<link>`.
	 */
	private const LINK_TAG = [
		'link' => [
			'rel'      => true,
			'hreflang' => true,
			'href'     => true,
		],
	];

	/**
	 * Whether the head tags were printed: wp_head and perflocale_hreflang_tags() print them once per request.
	 *
	 * @var bool
	 */
	private bool $printed = false;

	/**
	 * Blogs on which a query failed while this request built the alternates (a damaged table): nothing is cached. Kept
	 * for the request: UrlConverter's per-blog memo may hold the failed read.
	 *
	 * @var array<int, true>
	 */
	private array $read_failed = [];

	/**
	 * Constructor.
	 *
	 * @param LanguageRouter $router Language router.
	 * @param UrlConverter   $url_converter URL converter.
	 * @param Settings       $settings Plugin settings.
	 */
	public function __construct( LanguageRouter $router, UrlConverter $url_converter, Settings $settings ) {
		$this->router        = $router;
		$this->url_converter = $url_converter;
		$this->settings      = $settings;
	}

	/**
	 * Lazily resolve the CacheManager from the plugin container.
	 *
	 * Null means compute on every request; rendering never depends on the cache.
	 *
	 * @return CacheManager|null
	 */
	private function cache(): ?CacheManager {
		try {
			$plugin = \PerfLocale\Plugin::get_instance();
			if ( $plugin->has( 'cache' ) ) {
				$resolved = $plugin->get( 'cache' );
				return $resolved instanceof CacheManager ? $resolved : null;
			}
		} catch ( \Throwable $e ) {
			// Container not ready: fall back to an uncached path.
			unset( $e );
		}
		return null;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Fallback canonical guard: before the hreflang gate, because without it a fallback render
		// is self-canonical on every language host (cross-host duplicate content).
		add_filter( 'get_canonical_url', [ $this, 'filter_fallback_canonical' ], 10, 2 );

		if ( ! $this->settings->hreflang_enabled() ) {
			return;
		}

		$placement = (string) $this->settings->get( 'seo_hreflang_placement', 'head' );

		if ( $placement === 'head' || $placement === 'both' ) {
			add_action( 'wp_head', [ $this, 'output_hreflang' ], 1 );
		}

		if ( $placement === 'http_header' || $placement === 'both' ) {
			// Priority 1: PerfLocale's Link headers land before any SEO plugin's.
			add_action( 'send_headers', [ $this, 'send_hreflang_headers' ], 1 );
		}
	}

	/**
	 * Point a missing-translation fallback render's canonical at the post's own-language URL.
	 *
	 * Core's canonical inherits the request language, so a fallback render on a language host
	 * would be a self-canonical duplicate; in the post's own language this is a no-op.
	 *
	 * @param mixed $canonical_url Canonical URL core computed.
	 * @param mixed $post          Queried post.
	 * @return mixed
	 */
	public function filter_fallback_canonical( $canonical_url, $post ) {
		if ( ! $post instanceof \WP_Post || ! is_string( $canonical_url ) || $canonical_url === '' ) {
			return $canonical_url;
		}

		$own = $this->address_language( (int) $post->ID, ObjectType::Post );

		// Not a fallback render: own language, or a current-language translation owns this URL.
		if ( $own === '' || $own === $this->router->get_current_slug() ) {
			return $canonical_url;
		}

		return $this->url_converter->convert( $canonical_url, $own ) ?: $canonical_url;
	}

	/**
	 * Pin an SEO plugin's canonical for a missing-translation fallback render.
	 *
	 * SEO addons hook this on their plugin's canonical filter. Only the plugin's own default value
	 * is pinned, because a manual canonical override arrives here too and must stay; see
	 * docs-ai/11-code-rationale.md, "HreflangTags: SEO plugin canonical guard".
	 *
	 * @param mixed $canonical_url Canonical URL the SEO plugin computed.
	 * @return mixed Pinned canonical, or the input unchanged.
	 */
	public function filter_seo_plugin_canonical( $canonical_url ) {
		if ( ! is_string( $canonical_url ) || $canonical_url === '' ) {
			return $canonical_url;
		}

		// Core prints no archive canonical, so archives are pinned only here.
		if ( ! is_singular() ) {
			return $this->archive_canonical( $canonical_url );
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post ) {
			return $canonical_url;
		}

		$permalink = get_permalink( $post );

		if ( ! is_string( $permalink ) || $permalink === '' ) {
			return $canonical_url;
		}

		// Compared decoded and untrailingslashed: plugins re-slash the permalink and SEOPress decodes it.
		$defaults = [ $permalink ];

		// Plugins build a static front page's canonical from home_url(), which is language-mapped
		// where its permalink is not.
		if ( is_front_page() && (int) $post->ID === (int) get_option( 'page_on_front' ) ) {
			$defaults[] = home_url( '/' );
		}

		$offered = urldecode( untrailingslashit( $canonical_url ) );
		$matched = false;

		foreach ( $defaults as $default ) {
			if ( $offered === urldecode( untrailingslashit( $default ) ) ) {
				$matched = true;
				break;
			}
		}

		if ( ! $matched ) {
			return $canonical_url;
		}

		return $this->filter_fallback_canonical( $canonical_url, $post );
	}

	/**
	 * The language an object's page is named in: its own, else the default (an unlinked object is default-language content).
	 *
	 * @param int        $id   Post or term ID.
	 * @param ObjectType $type Object type.
	 * @return string Language slug; '' without a current language, or when a translation in it owns the page.
	 */
	private function address_language( int $id, ObjectType $type ): string {
		$current       = $this->router->get_current_slug();
		$cache_manager = $this->cache();

		if ( $current === '' || ! $cache_manager instanceof CacheManager ) {
			return '';
		}

		$own         = '';
		$has_current = false;

		foreach ( ( new TranslationGroupRepository( $cache_manager ) )->get_translations( $id, $type ) as $link ) {
			if ( empty( $link->language_slug ) ) {
				continue;
			}

			if ( (int) $link->object_id === $id ) {
				$own = (string) $link->language_slug;
			}

			$has_current = $has_current || (string) $link->language_slug === $current;
		}

		$own = $own !== '' ? $own : (string) ( $this->router->get_default_language()->slug ?? '' );

		return $has_current && $own !== $current ? '' : $own;
	}

	/**
	 * Name an archive's own language in the canonical an SEO plugin computed for it.
	 *
	 * Touched: the plugin's own default for a translated term or the posts page, and in query mode (home_url() is clean
	 * there) any canonical that names the requested page. Terms of untranslatable taxonomies are shared: left alone.
	 *
	 * @param string $canonical_url Canonical URL the SEO plugin computed.
	 * @return string
	 */
	private function archive_canonical( string $canonical_url ): string {
		if ( is_404() || is_search() ) {
			return $canonical_url;
		}

		// "/x/?lang=fr" plus "/page/2/": the page number belongs before the query string.
		$url      = $this->url_converter->repair_query_lang_url( $canonical_url );
		$query    = $this->settings->get_url_mode() === 'query';
		$language = $this->router->get_current_slug();
		$object   = null;
		$link     = '';

		if ( is_home() && ! is_front_page() ) {
			$object = get_post( (int) get_option( 'page_for_posts' ) );
			$link   = $object instanceof \WP_Post ? get_permalink( $object ) : false;
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$object = get_queried_object();
			$link   = $object instanceof \WP_Term && in_array( $object->taxonomy, $this->settings->get_translatable_taxonomies(), true ) ? get_term_link( $object ) : false;
		}

		if ( ! is_string( $link ) ) {
			return $url;
		}

		// Decoded, without scheme and query string: plugins re-slash or decode the address, a proxy hides https.
		$plain = static fn( string $address ): string => urldecode( untrailingslashit( (string) preg_replace( '#^https?:|[?\#].*$#', '', $address ) ) );
		$here  = $query ? $plain( $this->current_request_url() ) : '';

		// With plain permalinks every page has the home path: only the home page is known by it.
		if ( ( ! $query || $plain( $url ) !== $here || ( $here === $plain( home_url() ) && ! is_front_page() ) ) && urldecode( untrailingslashit( $url ) ) !== urldecode( untrailingslashit( $link ) ) ) {
			return $url;
		}

		if ( $object instanceof \WP_Post ) {
			$language = $this->address_language( $object->ID, ObjectType::Post );
		} elseif ( $object instanceof \WP_Term ) {
			$language = $this->address_language( $object->term_id, ObjectType::Term );
		}

		// Named already: a clean address is the default language's in query mode, the current one's in the others.
		if ( $language === '' || ( $query ? str_contains( $url, UrlConverter::query_var() . '=' ) !== ( $language === ( $this->router->get_default_language()->slug ?? '' ) ) : $language === $this->router->get_current_slug() ) ) {
			return $url;
		}

		return $this->url_converter->convert( $url, $language ) ?: $url;
	}

	/**
	 * Pin a sitemap entry URL for an object that has no translation links.
	 *
	 * For SEO plugins' own sitemaps: their `<loc>` is built on the request's (language-mapped) host.
	 * Only for unlinked objects: it strips a language prefix, which such an object never carries.
	 *
	 * @param string $url Sitemap entry URL as the SEO plugin built it.
	 * @return string Pinned URL, or the input unchanged.
	 */
	public function pin_sitemap_url_to_default( string $url ): string {
		if ( $url === '' ) {
			return $url;
		}

		$default = $this->router->get_default_language();

		if ( ! $default || empty( $default->slug ) ) {
			return $url;
		}

		$pinned = (string) $this->url_converter->convert( $url, (string) $default->slug );

		return $pinned !== '' ? $pinned : $url;
	}

	/**
	 * Output hreflang link tags.
	 *
	 * @return void
	 */
	public function output_hreflang(): void {
		// Printed already; 404 and search have no meaningful alternates.
		if ( $this->printed || is_404() || is_search() ) {
			return;
		}

		// Sitemaps/feeds/embeds/robots/favicon are not translatable pages.
		if ( $this->is_non_page_request() ) {
			return;
		}

		$languages = $this->router->get_routable_languages();

		if ( count( $languages ) < 2 ) {
			return;
		}

		$cache_key     = $this->build_cache_key();
		$cache_manager = $this->cache();

		// A tight `<link>` allowlist: wp_kses_post() does not allow `<link>`.
		$build_html = function (): string {
			$tags = $this->get_hreflang_data();
			$html = '';
			foreach ( $tags as $tag ) {
				$html .= sprintf(
					'<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
					esc_attr( $tag['hreflang'] ),
					esc_url( $tag['href'] )
				);
			}
			if ( $html === '' ) {
				return '';
			}
			return wp_kses( $html, self::LINK_TAG );
		};

		if ( $cache_key !== null && $cache_manager instanceof CacheManager ) {
			// The TTL bounds staleness when a narrow flush is missed; at most a day, as uninstall promises.
			$ttl = (int) apply_filters(
				'perflocale/seo/hreflang_cache_ttl',
				12 * HOUR_IN_SECONDS
			);

			$fresh = null;
			$html  = $cache_manager->get(
				$cache_key,
				function () use ( $build_html, &$fresh ) {
					$fresh = $this->built( $build_html );
					return $this->storable( $fresh );
				},
				min( DAY_IN_SECONDS, max( 1, $ttl ) ),
				'perflocale_hreflang'
			);
			$html  = (string) ( $fresh ?? $html );
		} else {
			$html = (string) $this->built( $build_html );
		}

		if ( $html !== '' ) {
			$this->printed = true;

			// Escape late: whatever the cache returns, only hreflang `<link>` tags reach the head.
			echo wp_kses( $html, self::LINK_TAG );
		}
	}

	/**
	 * Whether this request is a non-HTML resource that must never emit hreflang alternates.
	 *
	 * A core sitemap still parses as is_home() at send_headers, so it would poison the home bucket.
	 *
	 * @return bool
	 */
	private function is_non_page_request(): bool {
		if ( get_query_var( 'sitemap' ) !== '' || get_query_var( 'sitemap-stylesheet' ) !== '' ) {
			return true;
		}

		return is_feed() || is_embed() || is_robots() || is_favicon();
	}

	/**
	 * Build a deterministic transient key for the current page context.
	 *
	 * No user or password dimension: the alternate set admits only published siblings with no
	 * capability check, so it is user-independent; see docs-ai/11-code-rationale.md,
	 * "HreflangTags: cache keys".
	 *
	 * @return string|null
	 */
	private function build_cache_key(): ?string {
		// The key has no preview dimension. Not a bail for logged-in drafts: see the docblock.
		if ( is_preview() ) {
			return null;
		}

		// Non-page resources would land in a real page's bucket.
		if ( $this->is_non_page_request() ) {
			return null;
		}

		$lang_id = $this->router->get_current_language_id();
		$paged   = max( 1, (int) get_query_var( 'paged', 1 ) );

		if ( is_singular() ) {
			$post_id = (int) get_queried_object_id();

			// An endpoint page (/my-account/orders/) has its own alternates.
			if ( $post_id <= 0 || $this->url_converter->current_endpoint() !== null ) {
				return null;
			}

			return 'perflocale_hreflang_s_' . $post_id . '_' . $lang_id;
		}

		// Never page 2 and later, but of a term archive: which languages have that page follows their number of posts and the
		// page size, and the cached listing counts answer it on each view.
		if ( $paged > 1 && ! get_queried_object() instanceof \WP_Term ) {
			return null;
		}

		if ( is_home() && ! is_front_page() ) {
			// The posts page lists only languages with a published sibling: not the front page's set.
			return 'perflocale_hreflang_hp_' . $lang_id . '_1';
		}

		if ( is_front_page() || is_home() ) {
			return 'perflocale_hreflang_h_' . $lang_id . '_1';
		}

		// Before the post type: a term filter on its archive (/shop/?product_cat=) gets the term's alternates.
		if ( is_tax() || is_category() || is_tag() ) {
			$term = get_queried_object();

			if ( $term instanceof \WP_Term ) {
				return 'perflocale_hreflang_t_' . (int) $term->term_id . '_' . $lang_id . '_' . $paged;
			}

			return null;
		}

		if ( is_post_type_archive() ) {
			$pt = (string) get_query_var( 'post_type', 'post' );

			return 'perflocale_hreflang_pta_' . sanitize_key( $pt ) . '_' . $lang_id . '_' . $paged;
		}

		if ( is_date() ) {
			$year  = (int) get_query_var( 'year' );
			$month = (int) get_query_var( 'monthnum' );
			$day   = (int) get_query_var( 'day' );

			return 'perflocale_hreflang_d_' . $year . '_' . $month . '_' . $day . '_' . $lang_id . '_1';
		}

		if ( is_author() ) {
			$author_id = (int) get_queried_object_id();

			return 'perflocale_hreflang_a_' . $author_id . '_' . $lang_id . '_1';
		}

		// Unknown context: not cached.
		return null;
	}

	/**
	 * Send hreflang Link HTTP headers.
	 *
	 * @return void
	 */
	public function send_hreflang_headers(): void {
		if ( is_admin() ) {
			return;
		}

		// As output_hreflang(): 404 and search have no meaningful alternates.
		if ( is_404() || is_search() ) {
			return;
		}

		// A core sitemap is is_home() here and would poison the home bucket.
		if ( $this->is_non_page_request() ) {
			return;
		}

		$tags = $this->get_hreflang_data();

		foreach ( $tags as $tag ) {
			$hreflang = $this->sanitize_hreflang( $tag['hreflang'] );

			// esc_url_raw(), not esc_url(): a header needs a literal `&`, not `&amp;`.
			header(
				sprintf(
					'Link: <%s>; rel="alternate"; hreflang="%s"',
					esc_url_raw( $tag['href'] ),
					$hreflang
				),
				false
			);
		}
	}

	/**
	 * Compute hreflang data (shared between head tags and HTTP headers).
	 *
	 * @return array<int, array{hreflang: string, href: string}>
	 */
	private function get_hreflang_data(): array {
		/**
		 * Keyed by blog: no reset reaches a function static, and switch_to_blog() changes the set.
		 *
		 * @var array<int, array<int, array{hreflang: string, href: string}>> $cached_by_blog
		 */
		static $cached_by_blog = [];

		$blog_key = get_current_blog_id();

		if ( isset( $cached_by_blog[ $blog_key ] ) ) {
			return $cached_by_blog[ $blog_key ];
		}

		// Same key, TTL and group as the HTML cache, so the two invalidate together. Head only: the HTML copy is enough.
		$cache_key     = 'head' === $this->settings->get( 'seo_hreflang_placement', 'head' ) ? null : $this->build_cache_key();
		$cache_manager = $this->cache();

		if ( $cache_key !== null && $cache_manager instanceof CacheManager ) {
			/** This filter is documented in output_hreflang(). */
			$ttl = (int) apply_filters(
				'perflocale/seo/hreflang_cache_ttl',
				12 * HOUR_IN_SECONDS
			);

			$fresh = null;
			$tags  = $cache_manager->get(
				'tags_' . $cache_key,
				function () use ( &$fresh ) {
					$fresh = $this->built( $this->compute_hreflang_data( ... ) );
					return $this->storable( $fresh );
				},
				min( DAY_IN_SECONDS, max( 1, $ttl ) ),
				'perflocale_hreflang'
			);
			$tags  = self::tags_of( $fresh ?? $tags );
		} else {
			$tags = self::tags_of( $this->built( $this->compute_hreflang_data( ... ) ) );
		}

		// Null: the build failed and stored nothing, so the next call this request builds again.
		return null === $tags ? [] : $cached_by_blog[ $blog_key ] = $tags;
	}

	/**
	 * A build's value, or null once a query of this blog's build failed this request ($EZSQL_ERROR changed, as wpdb appends).
	 *
	 * @param callable $build Builder.
	 * @return mixed
	 */
	private function built( callable $build ): mixed {
		$errors = $GLOBALS['EZSQL_ERROR'] ?? null;
		$value  = $build();

		if ( ( $GLOBALS['EZSQL_ERROR'] ?? null ) !== $errors ) {
			$this->read_failed[ get_current_blog_id() ] = true;
		}

		return isset( $this->read_failed[ get_current_blog_id() ] ) ? null : $value;
	}

	/**
	 * A stored or built alternate set, or null for anything else (a failed build, a foreign value).
	 *
	 * @param mixed $value Cache or build value.
	 * @return array<int, array{hreflang: string, href: string}>|null
	 */
	private static function tags_of( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$tags = [];

		foreach ( $value as $tag ) {
			if ( is_array( $tag ) && is_string( $tag['hreflang'] ?? null ) && is_string( $tag['href'] ?? null ) ) {
				$tags[] = $tag;
			}
		}

		return $tags;
	}

	/**
	 * The value to cache, or SKIP_STORE unless a logged-out request at the queried context's own URL built it cleanly.
	 *
	 * @param mixed $value Freshly built value; null after a failed query.
	 * @return mixed
	 */
	private function storable( mixed $value ): mixed {
		require_once __DIR__ . '/HreflangStoreProof.php';

		return null !== $value && HreflangStoreProof::may_store( $this->url_converter, $this->router->get_current_slug(), $this->current_request_url() ) ? $value : CacheManager::SKIP_STORE;
	}

	/**
	 * Compute the alternate set behind get_hreflang_data()'s memo and cache.
	 *
	 * @return array<int, array{hreflang: string, href: string}>
	 */
	private function compute_hreflang_data(): array {
		$cached = [];

		$languages = $this->router->get_routable_languages();

		if ( count( $languages ) < 2 ) {
			return $cached;
		}

		$urls    = $this->url_converter->get_translations_for_current_page();
		$default = $this->router->get_default_language();
		$urls    = $this->restrict_archive_alternates( $urls, $default );

		// An unlinked post is default-language content.
		if ( $urls === [] && $default !== null && is_singular() ) {
			$urls = $this->unlinked_post_alternates( $default );
		}

		// A term of an untranslated taxonomy has no language versions.
		if ( $urls === null ) {
			return $cached;
		}

		// Opted-out and password-protected siblings are dropped; such a page itself emits nothing (reciprocity).
		$excluded_slugs = [];

		if ( is_singular() || is_post_type_archive( 'product' ) ) {
			$urls = \PerfLocale\Seo\IndexableSibling::page_alternates( $urls, (int) get_queried_object_id(), $this->cache(), $excluded_slugs );

			if ( $urls === null ) {
				return $cached;
			}
		}

		// Opt-in: an entry for every language whose URL renders 200 through a fallback.
		$include_fallbacks = (bool) apply_filters(
			'perflocale/seo/hreflang_include_fallbacks',
			(bool) $this->settings->get( 'seo_hreflang_include_fallbacks', false )
		);

		// Only a page missing a language needs the fallback decision (and loads its class).
		if ( $include_fallbacks && count( $urls ) < count( $languages ) ) {
			require_once __DIR__ . '/FallbackResponse.php';

			$urls = FallbackResponse::fallback_alternates( $urls, $languages, $excluded_slugs, $this->settings, $this->url_converter, $this->current_request_url() );
		}

		$urls = $this->drop_missing_listing_pages( $urls, $languages );

		foreach ( $languages as $lang ) {
			if ( ! isset( $urls[ $lang->slug ] ) ) {
				continue;
			}

			$cached[] = [
				'hreflang' => $this->locale_to_hreflang( $lang->locale ),
				'href'     => $urls[ $lang->slug ],
			];
		}

		if ( $this->settings->get( 'seo_x_default', true ) && $default ) {
			$current_slug = $this->router->get_current_slug();
			// No published default sibling: omit x-default, never point it at the current language.
			$default_url = $urls[ $default->slug ] ?? '';

			/**
			 * Filter the URL used for the <code>x-default</code> hreflang entry.
			 *
			 * Runs when the set is built and cached (perflocale/seo/hreflang_cache_ttl): never return a per-visitor value.
			 *
			 * @hook perflocale/seo/x_default_url
			 * @param string $default_url URL currently slated for x-default.
			 * @param object $default Default-language object.
			 * @param string $current_slug Slug of the language being rendered.
			 */
			$default_url = (string) apply_filters(
				'perflocale/seo/x_default_url',
				$default_url,
				$default,
				$current_slug
			);

			if ( $default_url !== '' ) {
				$cached[] = [
					'hreflang' => 'x-default',
					'href'     => $default_url,
				];
			}
		}

		/** @hook perflocale/seo/hreflang_tags Filter the hreflang set as it is built; the result is cached for every visitor. */
		$filtered = apply_filters( 'perflocale/seo/hreflang_tags', $cached );

		if ( ! is_array( $filtered ) ) {
			_doing_it_wrong(
				'apply_filters( "perflocale/seo/hreflang_tags", ... )',
				esc_html(
					sprintf(
						/* translators: %s is the offending return type. */
						__( 'A hook on perflocale/seo/hreflang_tags returned %s - the filter contract is array-in / array-out. Falling back to the unfiltered tags.', 'perflocale' ),
						get_debug_type( $filtered )
					)
				),
				'1.0.0'
			);
			return $cached;
		}

		// The filtered tags: the memo and cache serve this to the second emitter verbatim.
		return $filtered;
	}

	/**
	 * Keep only the languages a term archive or the posts page exists in.
	 *
	 * UrlConverter lists every language for an unlinked object, but those URLs render it only as a
	 * fallback. An unlinked object keeps the default language only.
	 *
	 * @param array<string, string> $urls             Language slug => URL.
	 * @param object|null           $default_language Default language.
	 * @return array<string, string>|null Restricted map, or null for a term of
	 *                                    a taxonomy that is not translatable.
	 */
	private function restrict_archive_alternates( array $urls, ?object $default_language ): ?array {
		$object_id   = 0;
		$object_type = null;

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();

			if ( ! $term instanceof \WP_Term ) {
				return $urls;
			}

			if ( ! in_array( $term->taxonomy, $this->settings->get_translatable_taxonomies(), true ) ) {
				return null;
			}

			$object_id   = (int) $term->term_id;
			$object_type = ObjectType::Term;
		} elseif ( is_home() && ! is_front_page() ) {
			$object_id   = (int) get_option( 'page_for_posts' );
			$object_type = ObjectType::Post;
		}

		$cache_manager = $this->cache();

		if ( $object_id <= 0 || $object_type === null || ! $cache_manager instanceof CacheManager ) {
			return $urls;
		}

		$exists = [];

		foreach ( ( new TranslationGroupRepository( $cache_manager ) )->get_translations( $object_id, $object_type ) as $link ) {
			if ( empty( $link->language_slug ) ) {
				continue;
			}

			if ( $object_type === ObjectType::Post && get_post_status( (int) $link->object_id ) !== 'publish' ) {
				continue;
			}

			$exists[ (string) $link->language_slug ] = true;
		}

		if ( $exists === [] && $default_language && ! empty( $default_language->slug ) ) {
			$exists[ (string) $default_language->slug ] = true;
		}

		return array_intersect_key( $urls, $exists );
	}

	/**
	 * Drop the alternates of page N of a listing for languages whose listing is shorter.
	 *
	 * A shorter listing answers page N with a 404. Term archives and filtered requests are left alone;
	 * see docs-ai/11-code-rationale.md, "HreflangTags: paginated listing alternates".
	 *
	 * @param array<array-key, string> $urls      Alternate URL per language slug.
	 * @param array<int, object>       $languages Active languages.
	 * @return array<array-key, string>
	 */
	private function drop_missing_listing_pages( array $urls, array $languages ): array {
		global $wp_query;

		if (
			(int) get_query_var( 'paged' ) < 2
			|| ! $wp_query instanceof \WP_Query
			|| is_singular()
			|| is_category()
			|| is_tag()
			|| is_tax()
			|| is_search()
			|| $this->is_filtered_listing_page()
		) {
			return $urls;
		}

		$current = (string) $this->router->get_current_slug();
		$targets = [];

		foreach ( $languages as $lang ) {
			$slug = (string) $lang->slug;

			if ( $slug === $current || ! isset( $urls[ $slug ] ) || (int) ( $lang->id ?? 0 ) <= 0 ) {
				continue;
			}

			$targets[ $slug ] = (int) $lang->id;
		}

		if ( [] === $targets ) {
			return $urls;
		}

		// An unscoped listing has the same rows in every language.
		if ( PostQueryFilter::is_unscoped_main_listing( $wp_query ) ) {
			return [] !== (array) $wp_query->posts ? $urls : array_diff_key( $urls, $targets );
		}

		$exists = PostQueryFilter::listing_page_exists( $wp_query, array_values( $targets ) );

		foreach ( $targets as $slug => $language_id ) {
			if ( is_array( $exists ) ) {
				$has_page = $exists[ $language_id ] ?? true;
			} else {
				$probe    = new \WP_Query(
					array_merge(
						$wp_query->query_vars,
						[
							'perflocale_language_id' => $language_id,
							'perflocale_optimize_found_rows' => false,
							'fields'                 => 'ids',
							'no_found_rows'          => true,
							'cache_results'          => false,
							'update_post_meta_cache' => false,
							'update_post_term_cache' => false,
							'lazy_load_term_meta'    => false,
						]
					)
				);
				$has_page = [] !== $probe->posts;
			}

			if ( ! $has_page ) {
				unset( $urls[ $slug ] );
			}
		}

		return $urls;
	}

	/**
	 * True on page 2 or later of a listing with query vars of its own.
	 *
	 * Such vars narrow the main query, so its page probes would not describe the plain page N.
	 *
	 * @return bool
	 */
	private function is_filtered_listing_page(): bool {
		$paged = get_query_var( 'paged' );

		if ( ! is_numeric( $paged ) || (int) $paged < 2 || is_singular() || is_category() || is_tag() || is_tax() || is_search() ) {
			return false;
		}

		$allowed = [ 'paged', UrlConverter::query_var() ];

		// Only an archive's key holds the post type; core sets no date or author flag with is_home().
		if ( is_post_type_archive() ) {
			$allowed[] = 'post_type';
		} elseif ( is_date() ) {
			array_push( $allowed, 'year', 'monthnum', 'day' );
		} elseif ( is_author() ) {
			$allowed[] = 'author';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Only the keys are read, to decide whether the alternate set may be cached.
		$keys = array_merge( array_keys( $_GET ), array_keys( $_POST ) );

		return array_diff( array_map( 'strval', $keys ), $allowed ) !== [];
	}

	/**
	 * The one language version of a queried post that has no translation link.
	 *
	 * An unlinked post is default-language content; linked, unpublished and untranslated types get none.
	 *
	 * @param object $default_language Default-language object.
	 * @return array<string, string> Default-language slug => URL, or [].
	 */
	private function unlinked_post_alternates( object $default_language ): array {
		$post = get_queried_object();

		if (
			! $post instanceof \WP_Post
			|| $post->post_status !== 'publish'
			|| ! in_array( $post->post_type, $this->settings->get_translatable_post_types(), true )
		) {
			return [];
		}

		$cache_manager = $this->cache();

		if ( ! $cache_manager instanceof CacheManager ) {
			return [];
		}

		$repo = new TranslationGroupRepository( $cache_manager );

		foreach ( $repo->get_translations( (int) $post->ID, ObjectType::Post ) as $link ) {
			if ( (int) ( $link->object_id ?? 0 ) === (int) $post->ID ) {
				return [];
			}
		}

		$permalink = (string) get_permalink( $post );

		if ( $permalink === '' ) {
			return [];
		}

		// The permalink of an unlinked post carries the visitor's language.
		$url = $this->url_converter->convert( $permalink, (string) $default_language->slug );

		return $url !== '' ? [ (string) $default_language->slug => $url ] : [];
	}

	/**
	 * Convert a WordPress locale to an hreflang value in canonical case (`en_US` to `en-US`).
	 *
	 * @param string $locale WordPress locale.
	 * @return string Hreflang-compatible language tag.
	 */
	private function locale_to_hreflang( string $locale ): string {
		return \PerfLocale\Helper::format_locale_as_bcp47( $locale );
	}

	/**
	 * Resolve the current request URL from the server environment.
	 *
	 * The path keeps its language prefix (convert() swaps it). Query string and request Host are dropped:
	 * the cache key holds neither, so the first visitor's would be cached for everyone. The path uses
	 * esc_url_raw(): sanitize_text_field() strips the percent-encoded bytes of non-ASCII slugs.
	 *
	 * @return string
	 */
	private function current_request_url(): string {
		$host   = sanitize_text_field( wp_unslash( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) );
		$uri    = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$scheme = is_ssl() ? 'https' : 'http';

		if ( $host === '' ) {
			return home_url( '/' );
		}

		$home = wp_parse_url( home_url() );

		if ( ! is_array( $home ) || empty( $home['host'] ) ) {
			return home_url( '/' );
		}

		$authority = (string) $home['host'] . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		// The cache key holds no query string.
		$qpos = strpos( $uri, '?' );
		if ( $qpos !== false ) {
			$uri = substr( $uri, 0, $qpos );
		}

		return $scheme . '://' . $authority . $uri;
	}

	/**
	 * Sanitize an hreflang value for safe use in HTTP headers.
	 *
	 * Strips characters not valid in RFC 5646 language tags (header injection).
	 *
	 * @param string $hreflang Hreflang value.
	 * @return string Sanitized value.
	 */
	private function sanitize_hreflang( string $hreflang ): string {
		// A-Z kept: canonical region subtags are uppercase (`en-US`).
		return preg_replace( '/[^A-Za-z0-9\-]/', '', $hreflang ) ?? '';
	}
}
