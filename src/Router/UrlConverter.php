<?php
/**
 * URL converter - transforms URLs between languages.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Repository\SlugTranslationRepository;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Helper;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts URLs between languages: language prefix, host or query arg, and translated slugs.
 */
final class UrlConverter {

	/**
	 * @var LanguageRouter
	 */
	private readonly LanguageRouter $router;

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * @var SlugManager
	 */
	private readonly SlugManager $slug_manager;

	/**
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Flag to prevent recursive filter calls.
	 *
	 * @var bool
	 */
	private bool $filtering = false;

	/**
	 * Set once a rule generation started in this request (RuleGeneration): home_url() then looks for its frame.
	 *
	 * @var bool
	 */
	public static bool $generation_seen = false;

	/**
	 * See requested_term_slug().
	 *
	 * @var string|null
	 */
	private ?string $requested_term_slug = null;

	/**
	 * Soft cap for the per-request static memo arrays; cap_cache() drops the oldest 25%.
	 */
	private const MAX_CACHE_ENTRIES = 500;

	/**
	 * Cap on each blog's queue of term IDs awaiting a slug prime; queueing past it flushes that blog's queue.
	 *
	 * Per blog, not in total. Keep it equal to the per-call `count( $missing )` guard in
	 * preload_term_languages(): the triggering call's IDs are queued after the flush. Raise one, raise both.
	 */
	private const MAX_PENDING_TERM_SLUG_IDS = 500;

	/**
	 * Default language query variable for query-parameter URL mode.
	 */
	public const DEFAULT_QUERY_VAR = 'lang';

	/**
	 * Per-request memo of whether `permalink_structure` is set.
	 *
	 * @return bool
	 */
	private static function has_pretty_permalinks(): bool {
		if ( self::$has_pretty_permalinks_memo === null ) {
			self::$has_pretty_permalinks_memo = (bool) get_option( 'permalink_structure' );
		}

		return self::$has_pretty_permalinks_memo;
	}

	/**
	 * Clear every request-scoped static memo this class owns.
	 *
	 * Runs on switch_blog, language CRUD and perflocale/language/overridden. It leaves
	 * $pending_term_slug_ids alone on purpose (see that property).
	 *
	 * @return void
	 */
	public static function reset_static_caches(): void {
		self::$object_language_cache         = [];
		self::$home_url_memo                 = [];
		self::$object_permalink_memo         = [];
		self::$lazy_group_repo               = null;
		self::$lang_id_map                   = null;
		self::$is_admin_cached               = null;
		self::$excluded_paths_cached         = null;
		self::$skip_url_modification_memo    = null;
		self::$url_config_memo               = null;
		self::$home_host                     = null;
		self::$home_authority                = null;
		self::$lang_map                      = null;
		self::$home_path                     = null;
		self::$home_trimmed                  = null;
		self::$sorted_prefixes               = null;
		self::$has_pretty_permalinks_memo    = null;
		self::$front_page_translation_memo   = [];
		self::$front_page_translation_primed = false;
		self::$primed_nav_refs               = [];
		self::$query_var_memo                = null;
		self::$endpoints                     = null;
		self::$rest_prefix                   = null;
	}

	/**
	 * Language query variable name used by query-parameter URL mode.
	 *
	 * Every writer and reader of the variable (router, rewrite rules, redirects, Site Health) calls this, so
	 * they cannot disagree. Bootstrap primes it during load.
	 *
	 * @since 1.0.1
	 *
	 * @return string Sanitised query variable name. Never empty.
	 */
	public static function query_var(): string {
		if ( self::$query_var_memo !== null ) {
			return self::$query_var_memo;
		}

		/**
		 * Filters the query variable used for query-parameter URL mode.
		 *
		 * Register it from an mu-plugin: it is read during PerfLocale's load, before `plugins_loaded`.
		 * Flush permalinks after changing it; URLs carrying the old name stop resolving.
		 *
		 * @since 1.0.1
		 *
		 * @param string $query_var Query variable name. Default 'lang'.
		 */
		$query_var = apply_filters( 'perflocale/url/query_var', self::DEFAULT_QUERY_VAR );

		$query_var = is_string( $query_var ) ? sanitize_key( $query_var ) : '';

		self::$query_var_memo = '' !== $query_var ? $query_var : self::DEFAULT_QUERY_VAR;

		return self::$query_var_memo;
	}

	/**
	 * Per-request URL config snapshot shared by every conversion entry point.
	 *
	 * Class-static so reset_static_caches() clears it; the url_mode filter is request-stable by contract.
	 *
	 * @return array{url_mode: string, default: ?object, hide_default: bool, translate_slugs: bool}
	 */
	private function url_config(): array {
		if ( self::$url_config_memo === null ) {
			self::$url_config_memo = [
				'url_mode'        => $this->settings->get_url_mode(),
				'default'         => $this->router->get_default_language(),
				'hide_default'    => $this->settings->hide_default_prefix(),
				'translate_slugs' => $this->settings->translate_slugs_enabled(),
			];
		}

		return self::$url_config_memo;
	}

	/**
	 * Evict the oldest 25% of entries when the cap is reached.
	 *
	 * @param array<string, mixed> $cache Reference to the memo array.
	 * @return void
	 */
	private static function cap_cache( array &$cache ): void {
		if ( count( $cache ) < self::MAX_CACHE_ENTRIES ) {
			return;
		}

		$cache = array_slice( $cache, (int) ( self::MAX_CACHE_ENTRIES * 0.25 ), null, true );
	}

	/**
	 * Should every link filter on this request return the input URL unchanged?
	 *
	 * True only in subdirectory mode with a hidden default prefix or in query mode, with the visitor on the
	 * default language, no translation groups and no translated slugs. Memoized until reset_static_caches().
	 *
	 * @return bool
	 */
	private function should_skip_url_modification(): bool {
		// During install or subsite creation the plugin's tables may not exist: skip, without memoizing.
		if ( wp_installing() ) {
			return true;
		}

		if ( self::$skip_url_modification_memo !== null ) {
			return self::$skip_url_modification_memo;
		}

		// Switched to a blog without PerfLocale tables (core's My Sites menu): its URLs are not ours; not memoized.
		// The global, as ms_is_switched() exists on multisite only.
		if ( ! empty( $GLOBALS['_wp_switched_stack'] ) && ! \PerfLocale\Database\Schema::tables_exist() ) {
			return true;
		}

		// Subdomain and domain modes always rewrite the host, a shown default prefix and another language the path.
		$skip_mode = $this->settings->get_url_mode();

		if (
			( 'query' !== $skip_mode && ( 'subdirectory' !== $skip_mode || ! $this->settings->hide_default_prefix() ) )
			|| ! $this->router->is_default_language()
		) {
			self::$skip_url_modification_memo = false;
			return self::$skip_url_modification_memo;
		}

		// A translated slug changes default-language URLs too.
		if ( $this->settings->translate_slugs_enabled() ) {
			$slug_repo = new SlugTranslationRepository( $this->cache );

			if ( $slug_repo->has_any_slugs() ) {
				self::$skip_url_modification_memo = false;
				return self::$skip_url_modification_memo;
			}
		}

		// A group means some post is in a non-default language.
		if ( self::$lazy_group_repo === null ) {
			self::$lazy_group_repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		}

		if ( self::$lazy_group_repo->has_any_groups() ) {
			self::$skip_url_modification_memo = false;
			return self::$skip_url_modification_memo;
		}

		self::$skip_url_modification_memo = true;
		return self::$skip_url_modification_memo;
	}

	/**
	 * Batch-preloaded object languages, keyed "{type}_{id}"; filled on the_posts.
	 *
	 * @var array<string, object|null>
	 */
	private static array $object_language_cache = [];

	/**
	 * Term IDs whose slug prime is queued, keyed by blog ID, then term ID (docs-ai/04-do-not-fix.md 2.31).
	 *
	 * Keyed by blog because term IDs repeat across blogs. NOT cleared by reset_static_caches(): it holds only
	 * IDs, the prime reads languages when it runs, and dropping them sends slug reads to the per-key path.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $pending_term_slug_ids = [];

	/**
	 * Per-request memo for filter_home_url(), keyed "{url}|{path}".
	 *
	 * @var array<string, string>
	 */
	private static array $home_url_memo = [];

	/**
	 * Parsed home host for subdomain/domain mode; per blog, so reset_static_caches() clears it on switch_blog.
	 *
	 * @var string|null
	 */
	private static ?string $home_host = null;

	/**
	 * Home URL host[:port] for domain mode, where apply_domain() serves an unmapped default language.
	 * Per blog, so reset_static_caches() clears it on switch_blog.
	 *
	 * @var string|null
	 */
	private static ?string $home_authority = null;

	/**
	 * Slug => language object map for convert(); class-static so language CRUD clears it.
	 *
	 * @var array<string, object>|null
	 */
	private static ?array $lang_map = null;

	/**
	 * Memoised name of the language query variable; cleared on switch_blog.
	 *
	 * @var string|null
	 */
	private static ?string $query_var_memo = null;

	/**
	 * Memo for endpoint_url(): 1 endpoint URLs follow the page's language, 0 the opt-out, -1 no page (released URLs).
	 *
	 * @var int|null
	 */
	private static ?int $endpoints = null;

	/**
	 * Admin-ajax addresses given the page's language => as core built them (OwnCall). Kept over switch_blog, as the addresses are.
	 *
	 * @internal
	 * @var array<string, string>
	 */
	public static array $ajax_calls = [];

	/**
	 * Memo for rest_route(): the REST base pattern, kept from init on.
	 *
	 * @var string|null
	 */
	private static ?string $rest_prefix = null;

	/**
	 * True while rest_route() reads the REST prefix.
	 *
	 * @var bool
	 */
	private static bool $reading_rest_prefix = false;

	/**
	 * Home URL path for convert(); per blog, so cleared on switch_blog.
	 *
	 * @var string|null
	 */
	private static ?string $home_path = null;

	/**
	 * Home URL without its trailing slash, read with this class's home_url filter suppressed.
	 * Shared by inject_prefix() and the hidden-default branch of add_language_prefix_to_url().
	 *
	 * @var string|null
	 */
	private static ?string $home_trimmed = null;

	/**
	 * Active-language URL prefixes for strip_prefix(); per blog and changed by language CRUD.
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $sorted_prefixes = null;

	/**
	 * Memo of whether `permalink_structure` is set; per blog on multisite.
	 *
	 * @var bool|null
	 */
	private static ?bool $has_pretty_permalinks_memo = null;

	/**
	 * Per-request memo for is_front_page_translation(); cleared on switch_blog and on language CRUD,
	 * because a language delete changes group membership.
	 *
	 * @var array<int, bool>
	 */
	private static array $front_page_translation_memo = [];

	/**
	 * wp_navigation post IDs whose items were batch-primed this request; per-blog IDs, cleared on switch_blog.
	 *
	 * @var array<int, bool>
	 */
	private static array $primed_nav_refs = [];

	/**
	 * One-shot prime guard for the front-page translation group; same lifetime as $front_page_translation_memo.
	 *
	 * @var bool
	 */
	private static bool $front_page_translation_primed = false;

	/**
	 * Per-request memo for the post, page and CPT link filters, keyed "{type}_{id}_{url}".
	 *
	 * @var array<string, string>
	 */
	private static array $object_permalink_memo = [];

	/**
	 * Per-request is_admin() result; the admin/front-end split cannot flip mid-request.
	 *
	 * @var bool|null
	 */
	private static ?bool $is_admin_cached = null;

	/**
	 * Per-request cache of Settings::get_excluded_paths().
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $excluded_paths_cached = null;

	/**
	 * Per-request memo of should_skip_url_modification(): null unknown, true skip, false run the filters.
	 *
	 * @var bool|null
	 */
	private static ?bool $skip_url_modification_memo = null;

	/**
	 * Per-request lang_id => language object map, built from the router's active languages (no DB call).
	 *
	 * @var array<int, object>|null
	 */
	private static ?array $lang_id_map = null;

	/**
	 * Lazily resolved translation-group repository, reused across sub-queries.
	 *
	 * Resetting it is housekeeping, not blog isolation: the container returns the same instance and the repo
	 * clears its own caches on switch_blog. The cross-blog risk is $object_language_cache, keyed without blog.
	 *
	 * @var TranslationGroupRepository|null
	 */
	private static ?TranslationGroupRepository $lazy_group_repo = null;

	/**
	 * Per-request URL config snapshot for url_config(); reset_static_caches() clears it.
	 *
	 * @var array{url_mode:string,default:?object,hide_default:bool,translate_slugs:bool}|null
	 */
	private static ?array $url_config_memo = null;


	/**
	 * Constructor.
	 *
	 * @param LanguageRouter $router Language router.
	 * @param Settings       $settings Plugin settings.
	 * @param SlugManager    $slug_manager Slug manager.
	 * @param CacheManager   $cache Cache manager.
	 */
	public function __construct(
		LanguageRouter $router,
		Settings $settings,
		SlugManager $slug_manager,
		CacheManager $cache
	) {
		$this->router       = $router;
		$this->settings     = $settings;
		$this->slug_manager = $slug_manager;
		$this->cache        = $cache;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Batch preload object languages for every WP_Query result (avoids N+1 in resolve_object_language()).
		add_filter( 'the_posts', [ $this, 'preload_object_languages' ], 5, 2 );

		// The permalink filters fire inside wp_setup_nav_menu_item, before wp_get_nav_menu_items, so the nav
		// menu prime hooks pre_wp_nav_menu, which runs earlier.
		add_filter( 'pre_wp_nav_menu', [ $this, 'prime_nav_menu_items_early' ], 10, 2 );

		// Block themes render the Navigation block, not wp_nav_menu(): prime its items before it renders.
		add_filter( 'pre_render_block', [ $this, 'prime_navigation_block_items' ], 10, 2 );

		// Navigation-link anchors render the saved `url` verbatim, without get_permalink(): swap in the
		// current-language sibling's permalink.
		add_filter( 'render_block_core/navigation-link', [ $this, 'localize_navigation_link_block' ], 10, 2 );
		add_filter( 'render_block_core/navigation-submenu', [ $this, 'localize_navigation_link_block' ], 10, 2 );
		add_filter( 'block_core_navigation_render_inner_blocks', [ $this, 'localize_navigation_labels' ] );

		// rest_url() on the page's language (REST Link headers: the entry prefix). The third arg (blog id) leaves a
		// sibling blog's REST base alone on multisite.
		add_filter( 'rest_url', [ $this, 'preserve_rest_language_prefix' ], 10, 3 );

		// Term analog of the the_posts prime: every rendered term list fires filter_term_link per term.
		add_filter( 'get_terms', [ $this, 'preload_term_languages' ], 5 );
		add_filter( 'get_the_terms', [ $this, 'preload_term_languages' ], 5 );

		// The slug half of that prime is queued rather than run; SlugManager
		// runs the queue when a queued term's slug is first read.
		$this->slug_manager->set_term_slug_prime_flusher(
			fn( int $term_id ) => $this->flush_pending_term_slug_prime( $term_id )
		);

		// The oEmbed controller's url_to_postid() is scoped to the request language and reads /de/ as a listing.
		add_filter( 'oembed_request_post_id', [ $this, 'resolve_oembed_post_id' ], 10, 2 );

		$reset_static = [ self::class, 'reset_static_caches' ];

		// Multisite only: single-site switch_to_blog() still fires switch_blog and would wipe the memos needlessly.
		if ( is_multisite() ) {
			add_action( 'switch_blog', $reset_static );
		}

		// Language CRUD: the language snapshots baked into these memos would go stale for the rest of the request.
		add_action( 'perflocale/language/added', $reset_static );
		add_action( 'perflocale/language/updated', $reset_static );
		add_action( 'perflocale/language/slug_renamed', $reset_static );
		add_action( 'perflocale/language/deleted', $reset_static );

		// The order-email render window overrides the current language, which the memos bake in: a URL built
		// for one order's language would leak into the next order rendered in the same request.
		add_action( 'perflocale/language/overridden', $reset_static );

		// Filter all permalink-generating functions to add language identifier.
		add_filter( 'post_link', [ $this, 'filter_post_permalink' ], 10, 2 );
		add_filter( 'page_link', [ $this, 'filter_page_link' ], 10, 2 );
		add_filter( 'post_type_link', [ $this, 'filter_post_type_link' ], 10, 2 );

		// Attachment pages get the current language's prefix, like unmanaged posts, so a /de/ visitor stays on /de/.
		add_filter( 'attachment_link', [ $this, 'filter_attachment_link' ], 10, 2 );
		add_filter( 'term_link', [ $this, 'filter_term_link' ], 10, 3 );
		add_filter( 'home_url', [ $this, 'filter_home_url' ], 10, 4 );

		// Front-end admin-ajax calls carry the page's language (read back in LanguageRouter::detect_locale_early()). Last: OwnCall
		// knows the address as it is called, also when another plugin renames it.
		if ( ! is_admin() ) {
			add_filter( 'admin_url', [ $this, 'filter_admin_url' ], PHP_INT_MAX, 3 );
		}

		// Filter author and date archive links.
		add_filter( 'author_link', [ $this, 'add_language_prefix' ] );
		add_filter( 'year_link', [ $this, 'add_language_prefix' ] );
		add_filter( 'month_link', [ $this, 'add_language_prefix' ] );
		add_filter( 'day_link', [ $this, 'add_language_prefix' ] );
		add_filter( 'search_link', [ $this, 'add_language_prefix' ] );

		// Query mode leaves home_url() untouched, so URLs core derives from a base need repair: the GET search
		// form drops ?lang= (inject a hidden field), and appended segments land inside the ?lang= value.
		add_filter( 'get_search_form', [ $this, 'inject_search_form_lang_field' ], 20 );
		add_filter( 'render_block_core/search', [ $this, 'inject_search_form_lang_field' ], 20 );
		add_filter( 'post_comments_feed_link', [ $this, 'repair_query_lang_url' ] );
		add_filter( 'get_comments_pagenum_link', [ $this, 'repair_query_lang_url' ] );
		add_filter( 'get_comment_link', [ $this, 'repair_query_lang_url' ] );
		add_filter( 'post_embed_url', [ $this, 'repair_query_lang_url' ] );
		add_filter( 'wp_link_pages_link', [ $this, 'repair_query_lang_url_html' ] );

		// SEO plugins derive rel=prev/next the same permalink-extension way;
		// these filters simply never fire when the plugin is absent.
		add_filter( 'rank_math/frontend/next_rel_link', [ $this, 'repair_query_lang_url_html' ] );
		add_filter( 'rank_math/frontend/prev_rel_link', [ $this, 'repair_query_lang_url_html' ] );
		add_filter( 'wpseo_adjacent_rel_url', [ $this, 'repair_query_lang_url' ] );

		// WooCommerce AJAX endpoints come from the home URL, which query mode leaves unfiltered: carry the language.
		add_filter( 'woocommerce_ajax_get_endpoint', [ $this, 'add_lang_to_wc_ajax_endpoint' ] );

		if ( $this->settings->translate_slugs_enabled() ) {
			// Map translated taxonomy slugs in incoming URLs to database slugs; priority 3 runs after
			// LanguageRouter (priority 1).
			add_action( 'parse_request', [ $this, 'resolve_translated_taxonomy_slugs' ], 3 );

			// Redirect term archives from their database slug to the translated slug.
			add_action( 'template_redirect', [ $this, 'redirect_term_to_translated_slug' ] );
		}
	}

	/**
	 * Filter post permalinks to add language prefix.
	 *
	 * @param string $permalink The post permalink.
	 * @param object $post The post object (WP_Post or stdClass from direct DB queries).
	 * @return string Filtered permalink.
	 */
	public function filter_post_permalink( string $permalink, object $post ): string {
		if ( $this->filtering || ! isset( $post->ID ) ) {
			return $permalink;
		}

		if ( $this->should_skip_url_modification() ) {
			return $permalink;
		}

		$post_id  = (int) $post->ID;
		$memo_key = 'post_' . $post_id . '_' . $permalink;
		if ( isset( self::$object_permalink_memo[ $memo_key ] ) ) {
			return self::$object_permalink_memo[ $memo_key ];
		}

		$permalink = $this->resolve_query_string_url( $permalink, $post_id );
		self::cap_cache( self::$object_permalink_memo );
		self::$object_permalink_memo[ $memo_key ] = $this->add_language_prefix_to_url( $permalink, $post_id, 'post' );
		return self::$object_permalink_memo[ $memo_key ];
	}

	/**
	 * Filter page links to add language prefix.
	 *
	 * Untyped: get_page_link() fires this with a null ID for a missing page, and a typed parameter would fatal.
	 * The input is then returned unchanged, as core does without the plugin.
	 *
	 * @param mixed $link    The page link (an earlier filter may have changed its type).
	 * @param mixed $post_id The page ID, or null when core could not resolve the post.
	 * @return mixed Filtered link, or the input unchanged.
	 */
	public function filter_page_link( $link, $post_id = 0 ) {
		if ( $this->filtering ) {
			return $link;
		}

		// is_numeric() rejects core's null and any array, so the (int) cast cannot fatal.
		if ( ! is_string( $link ) || ! is_numeric( $post_id ) ) {
			return $link;
		}

		$post_id = (int) $post_id;

		if ( $this->should_skip_url_modification() ) {
			return $link;
		}

		$memo_key = 'page_' . $post_id . '_' . $link;
		if ( isset( self::$object_permalink_memo[ $memo_key ] ) ) {
			return self::$object_permalink_memo[ $memo_key ];
		}

		// A front page translation links to the language root (/en/), not its slug.
		if ( $this->is_front_page_translation( $post_id ) ) {
			$lang_obj = $this->resolve_object_language( $post_id, 'post' );

			if ( $lang_obj && ! empty( $lang_obj->slug ) ) {
				self::cap_cache( self::$object_permalink_memo );
				self::$object_permalink_memo[ $memo_key ] = $this->convert( home_url( '/' ), $lang_obj->slug );
				return self::$object_permalink_memo[ $memo_key ];
			}
		}

		$link = $this->resolve_query_string_url( $link, $post_id );
		self::cap_cache( self::$object_permalink_memo );
		self::$object_permalink_memo[ $memo_key ] = $this->add_language_prefix_to_url( $link, $post_id, 'post' );
		return self::$object_permalink_memo[ $memo_key ];
	}

	/**
	 * Prefix attachment-page links with the current request language, as for untranslated posts.
	 *
	 * @param mixed $link    Attachment page URL.
	 * @param mixed $post_id Attachment ID.
	 * @return mixed
	 */
	public function filter_attachment_link( $link, $post_id = 0 ) {
		unset( $post_id );

		if ( $this->filtering || ! is_string( $link ) || $link === '' ) {
			return $link;
		}

		if ( $this->should_skip_url_modification() ) {
			return $link;
		}

		return $this->add_language_prefix( $link );
	}

	/**
	 * Filter custom post type links.
	 *
	 * @param string $link The post link.
	 * @param object $post The post object (WP_Post or stdClass from direct DB queries).
	 * @return string Filtered link.
	 */
	public function filter_post_type_link( string $link, object $post ): string {
		if ( $this->filtering || ! isset( $post->ID ) ) {
			return $link;
		}

		if ( $this->should_skip_url_modification() ) {
			return $link;
		}

		$post_id  = (int) $post->ID;
		$memo_key = 'cpt_' . $post_id . '_' . $link;
		if ( isset( self::$object_permalink_memo[ $memo_key ] ) ) {
			return self::$object_permalink_memo[ $memo_key ];
		}

		$link = $this->resolve_query_string_url( $link, $post_id );
		self::cap_cache( self::$object_permalink_memo );
		self::$object_permalink_memo[ $memo_key ] = $this->add_language_prefix_to_url( $link, $post_id, 'post' );
		return self::$object_permalink_memo[ $memo_key ];
	}

	/**
	 * Filter term links.
	 *
	 * Untyped: core passes any caller object (such as an stdClass row) through verbatim, and a typed
	 * parameter would fatal; unusable input is returned unchanged.
	 *
	 * @param mixed $link     The term link (any type).
	 * @param mixed $term     The term object.
	 * @param mixed $taxonomy The taxonomy slug. Unused.
	 * @return mixed Filtered link, or the input unchanged.
	 */
	public function filter_term_link( $link, $term = null, $taxonomy = '' ) {
		unset( $taxonomy );

		if ( $this->filtering ) {
			return $link;
		}

		if ( ! is_string( $link ) || ! is_object( $term ) || ! isset( $term->term_id ) || ! is_numeric( $term->term_id ) ) {
			return $link;
		}

		if ( $this->should_skip_url_modification() ) {
			return $link;
		}

		$term_id  = (int) $term->term_id;
		$memo_key = 'term_' . $term_id . '_' . $link;
		if ( isset( self::$object_permalink_memo[ $memo_key ] ) ) {
			return self::$object_permalink_memo[ $memo_key ];
		}

		self::cap_cache( self::$object_permalink_memo );
		self::$object_permalink_memo[ $memo_key ] = $this->add_language_prefix_to_url( $link, $term_id, 'term' );
		return self::$object_permalink_memo[ $memo_key ];
	}

	/**
	 * Resolve translated taxonomy slugs in incoming request query variables.
	 *
	 * A hierarchical taxonomy's query var holds the full 'parent/child' path: read it through wp_basename(),
	 * as WP_Query::parse_tax_query() does, or every nested archive misses. Hooked to parse_request at 3.
	 *
	 * @param \WP $wp The WordPress environment instance.
	 * @return void
	 */
	public function resolve_translated_taxonomy_slugs( \WP $wp ): void {
		$language_id = $this->router->get_current_language_id();

		if ( $language_id === 0 ) {
			return;
		}

		// Query var => [ taxonomy, hierarchical ]. Deliberately not memoised in a static: taxonomies differ per blog and
		// the translatable list is a setting.
		$tax_query_vars = [];

		foreach ( $this->settings->get_translatable_taxonomies() as $taxonomy ) {
			$tax_obj = get_taxonomy( $taxonomy );

			// Read through empty(), as core does: `rewrite` is false when a taxonomy opts out.
			if ( $tax_obj && $tax_obj->query_var ) {
				$tax_query_vars[ $tax_obj->query_var ] = [ $taxonomy, ! empty( $tax_obj->rewrite['hierarchical'] ) ];
			}
		}

		foreach ( $tax_query_vars as $qv => [ $taxonomy, $hierarchical ] ) {
			// A single product's category path is read only by WooCommerce's canonical check, against the raw path:
			// another term's written-back DB slug would make it 301 the permalink to itself.
			if ( empty( $wp->query_vars[ $qv ] ) || ! is_string( $wp->query_vars[ $qv ] ) || ( $taxonomy === 'product_cat' && ! empty( $wp->query_vars['name'] ) ) ) {
				continue;
			}

			// Core delivers this urldecoded; slug_translations holds the sanitize_title() form.
			$slug = Helper::normalize_slug_for_query( $wp->query_vars[ $qv ] );

			// Reduce 'parent/child' to the term's own segment, as WP_Query::parse_tax_query() does later.
			if ( $hierarchical ) {
				$slug = wp_basename( $slug );
			}

			$this->requested_term_slug = $slug;

			// Taxonomy-aware: "uncategorized" can exist in both category and product_cat.
			$row = $this->resolve_term_slug_for_taxonomy( $slug, $taxonomy, $language_id );

			// An old URL slug (history row) counts only on a term archive route.
			if ( $row === null || ( $row['object_type'] !== 'term' && ! TermSlugHistory::record( $wp, $row['object_id'], $slug, $taxonomy ) ) ) {
				continue;
			}

			if ( $row['db_slug'] !== $slug ) {
				// Writing the bare DB slug back is safe: parse_tax_query() drops ancestors with wp_basename().
				$wp->query_vars[ $qv ] = $row['db_slug'];
			}
		}
	}

	/**
	 * The term row a requested slug names in a taxonomy and language: current display slug first, else an old one.
	 *
	 * A row counts only while its term is unlinked or linked in that language. An old slug never shadows a live term
	 * of the taxonomy this language reaches by its DB slug (linked here or unlinked, no display row here). Values are
	 * bound, never compared across tables (their collations can differ).
	 *
	 * @param string $slug Translated slug from the URL.
	 * @param string $taxonomy Taxonomy to match against.
	 * @param int    $language_id Current language ID.
	 * @return array{db_slug: string, object_id: int, object_type: string}|null
	 */
	private function resolve_term_slug_for_taxonomy( string $slug, string $taxonomy, int $language_id ): ?array {
		global $wpdb;

		$st_table = \PerfLocale\Database\Schema::table( 'slug_translations' );

		// 'term' sorts before 'term_h*', so a current row wins; the shadow check runs only for a history row.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from Schema::table() are safe.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.slug AS db_slug, st.object_id, st.object_type
				FROM %i st
				INNER JOIN {$wpdb->terms} t ON t.term_id = st.object_id
				WHERE st.language_id = %d
				  AND st.object_type IN ('term', 'term_h1', 'term_h2', 'term_h3', 'term_h4', 'term_h5')
				  AND st.object_subtype = %s
				  AND st.slug = %s
				  AND NOT EXISTS ( SELECT 1 FROM %i ol WHERE ol.type = 'term' AND ol.object_id = st.object_id AND ol.language_id <> st.language_id )
				ORDER BY st.object_type
				LIMIT 1",
				$st_table,
				$language_id,
				$taxonomy,
				$slug,
				\PerfLocale\Database\Schema::table( 'translation_links' )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $result ) || ! is_string( $result['db_slug'] ?? null ) || ! is_numeric( $result['object_id'] ?? null ) || ! is_string( $result['object_type'] ?? null ) ) {
			return null;
		}

		if ( $result['object_type'] !== 'term' && TermSlugHistory::shadowed( $slug, $taxonomy, $language_id ) ) {
			return null;
		}

		return [
			'db_slug'     => $result['db_slug'],
			'object_id'   => (int) $result['object_id'],
			'object_type' => $result['object_type'],
		];
	}

	/**
	 * Redirect a term archive to its canonical URL (rule #9): one 301 when term_redirect_target() has a target.
	 *
	 * @return void
	 */
	public function redirect_term_to_translated_slug(): void {
		$target = $this->term_redirect_target();

		if ( $target !== null ) {
			Redirect\Sender::to( $target, 301, $this->history_hit( get_queried_object_id() ) ? 'term_slug_history' : 'term_slug' );

			// Not sent: core's own hop, when PostQueryFilter cancelled it for this one.
			if ( class_exists( TermRedirect::class, false ) ) {
				TermRedirect::core_again();
			}
		}
	}

	/**
	 * The term slug segment the resolver read from a taxonomy query var at parse_request:3, or null.
	 *
	 * @api Frozen contract (1.0.8 step 1, 9.1).
	 * @return string|null
	 */
	public function requested_term_slug(): ?string {
		return $this->requested_term_slug;
	}

	/**
	 * Rule #9's decision, sending nothing: the term archive's canonical URL, or null when no hop is due.
	 *
	 * @api Frozen contract (1.0.8 step 1, 9.1).
	 * @param string|null $uri Another URL of this request to judge (core's canonical target); null: the request URI.
	 * @return string|null
	 */
	public function term_redirect_target( ?string $uri = null ): ?string {
		if ( is_admin() || ! $this->settings->translate_slugs_enabled() || ( ! is_tax() && ! is_category() && ! is_tag() ) ) {
			return null;
		}

		// Body-preserving methods only - 301/302 drops POST/PUT/DELETE/PATCH payloads.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return null;
		}

		$term = get_queried_object();

		if ( ! $term instanceof \WP_Term ) {
			return null;
		}

		// Only handle translatable taxonomies.
		$translatable = $this->settings->get_translatable_taxonomies();

		if ( ! in_array( $term->taxonomy, $translatable, true ) ) {
			return null;
		}

		$language_id = $this->router->get_current_language_id();

		if ( $language_id === 0 ) {
			return null;
		}

		$translated_slug = $this->slug_manager->get_slug( 'term', $term->term_id, $language_id );

		// '' means "no translation", as in add_language_prefix_to_url(): both must agree or the canonical URL
		// and this redirect diverge. An old URL slug of this term always moves to the canonical.
		if ( ! $this->history_hit( $term->term_id ) && ( $translated_slug === null || $translated_slug === '' || $translated_slug === $term->slug ) ) {
			return null;
		}

		// get_term_link() runs filter_term_link(), so $canonical carries the translated slug.
		$canonical = get_term_link( $term );

		if ( is_wp_error( $canonical ) ) {
			return null;
		}

		// esc_url_raw(), not sanitize_text_field(): the latter strips %XX octets, so a percent-encoded slug path
		// would never match the canonical and the 301 would loop.
		$request_uri = $uri ?? ( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '' );

		// At the canonical URL (the served case) nothing more is loaded.
		if ( untrailingslashit( (string) wp_parse_url( $canonical, PHP_URL_PATH ) ) === untrailingslashit( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) ) ) {
			return null;
		}

		return TermRedirect::target( $canonical, $request_uri );
	}

	/**
	 * Whether this request's term slug matched an old URL slug of the term.
	 *
	 * @param int $term_id Term.
	 * @return bool
	 */
	private function history_hit( int $term_id ): bool {
		return class_exists( TermSlugHistory::class, false ) && TermSlugHistory::has( $term_id );
	}

	/**
	 * Filter home_url to add language prefix.
	 *
	 * Only for non-admin, non-REST paths of this blog. Untyped: core forwards the caller's raw arguments, and
	 * a null `$path` would fatal a typed parameter; an unusable `$url` is returned unchanged.
	 *
	 * @param mixed $url     The complete home URL.
	 * @param mixed $path    Path relative to home (any type; core forwards it raw).
	 * @param mixed $scheme  Scheme. Unused.
	 * @param mixed $blog_id Blog ID the URL was requested for, or null for the current blog.
	 * @return mixed Filtered URL, or the input unchanged.
	 */
	public function filter_home_url( $url, $path = '', $scheme = null, $blog_id = null ) {
		if ( ! is_string( $url ) || $url === '' ) {
			return $url;
		}

		// Also a rest_url_prefix callback's home URL while rest_route() reads the prefix: plain, never memoized.
		if ( $this->filtering || self::$reading_rest_prefix ) {
			return $url;
		}

		// Rules are built from the site's home URL; the stack proves the frame, so nothing outlives a generation.
		if ( self::$generation_seen && RuleGeneration::in_generation() ) {
			return $url;
		}

		// Another blog's home URL is not ours: get_home_url() restores the calling blog before this filter
		// fires, so every memo, language and home host here belongs to the caller. is_numeric() rejects null
		// ("current blog") and arrays; single-site core ignores $blog_id.
		if ( self::other_blog( $blog_id ) ) {
			return $url;
		}

		// Non-string paths become '', as get_home_url() treated them, so the excluded-path check matches.
		$path = is_string( $path ) ? $path : '';

		// Universal skip on requests that cannot produce a rewritten URL (preserve_rest_language_prefix() covers REST URLs).
		if ( $this->should_skip_url_modification() ) {
			return $url;
		}

		// The admin/front-end split cannot flip mid-request.
		if ( self::$is_admin_cached === null ) {
			self::$is_admin_cached = is_admin();
		}

		if ( self::$is_admin_cached ) {
			return $url;
		}

		// Query mode never rewrites home_url(): core appends path segments to it, which would land inside
		// ?lang=. Final-URL filters, the search-form field and convert() attach the language instead.
		if ( $this->url_config()['url_mode'] === 'query' ) {
			return $url;
		}

		// Per-request memo keyed by url and path: home_url fires many times per render with few distinct inputs.
		$memo_key = $url . '|' . $path;
		if ( isset( self::$home_url_memo[ $memo_key ] ) ) {
			return self::$home_url_memo[ $memo_key ];
		}

		// REST URLs, ahead of the excluded-path rule: the base alone is plain (get_rest_url() appends the route, and
		// preserve_rest_language_prefix() knows it); a language route follows the page's prefix.
		$rest = '' !== $path && 'subdirectory' === $this->url_config()['url_mode'] ? self::rest_route( $path ) : null;

		if ( null !== $rest ) {
			$rest = '' === $rest ? $url : ( 0 === $this->endpoints() || LanguageRouter::language_route( $rest ) ? $this->endpoint_url( $url ) : null );
		}

		if ( null !== $rest ) {
			return $rest;
		}

		// Don't prefix wp-admin, wp-json or other excluded paths; the normalized needles are cached per request.
		if ( self::$excluded_paths_cached === null ) {
			$needles = [];

			foreach ( $this->settings->get_excluded_paths() as $excluded_path ) {
				$needle = rtrim( (string) $excluded_path, '/' );

				if ( $needle !== '' ) {
					$needles[] = $needle;
				}
			}

			self::$excluded_paths_cached = $needles;
		}

		// Shared with LanguageRouter so both match the same paths; decoded so a non-Latin excluded path matches.
		if ( Helper::path_matches_excluded( $path, self::$excluded_paths_cached ) ) {
			self::cap_cache( self::$home_url_memo );
			self::$home_url_memo[ $memo_key ] = $url;
			return self::$home_url_memo[ $memo_key ];
		}

		self::cap_cache( self::$home_url_memo );
		self::$home_url_memo[ $memo_key ] = $this->add_language_prefix( $url );
		return self::$home_url_memo[ $memo_key ];
	}

	/**
	 * Whether a URL filter's blog argument names another blog: empty is the current one and single site ignores it, as core.
	 *
	 * @param mixed $blog_id Blog id argument.
	 * @return bool
	 */
	private static function other_blog( mixed $blog_id ): bool {
		return is_numeric( $blog_id ) && (int) $blog_id > 0 && (int) $blog_id !== get_current_blog_id() && is_multisite();
	}

	/**
	 * The route in a home_url() path below the REST base (also under index.php/), '' for the base alone; null: another path.
	 *
	 * @param string $path Path relative to home.
	 * @return string|null
	 */
	private static function rest_route( string $path ): ?string {
		// Memoized from init on: a theme or plugin may filter the prefix while loading.
		if ( null === self::$rest_prefix ) {
			self::$reading_rest_prefix = true;

			try {
				$p = trim( (string) rest_get_url_prefix(), '/' );
			} finally {
				self::$reading_rest_prefix = false;
			}

			if ( did_action( 'init' ) ) {
				self::$rest_prefix = $p;
			}
		} else {
			$p = self::$rest_prefix;
		}

		return str_contains( $path, $p ) && 1 === preg_match( '#^/?(?:index\.php/)?' . preg_quote( $p, '#' ) . '((?:[/?].*)?)$#s', $path, $m ) ? $m[1] : null;
	}

	/**
	 * A front-end REST or admin-ajax URL on the page's language (prefix, default included, or host); null: the released URL.
	 *
	 * During a REST request a subdirectory REST URL is left to preserve_rest_language_prefix().
	 *
	 * @param string $url  URL core built.
	 * @param bool   $ajax admin-ajax.php: the language goes in the query var.
	 * @return string|null
	 */
	private function endpoint_url( string $url, bool $ajax = false ): ?string {
		$mode = $this->url_config()['url_mode'];

		// -1: no page behind the URL (admin, cron, CLI, install): the released URL; query mode tags in query_tag(). 0: the
		// opt-out: as core built it, without the page prefix either.
		$state = $this->endpoints();

		if ( 1 !== $state || 'query' === $mode ) {
			return 0 === $state && 'query' !== $mode ? $url : null;
		}

		$current = $this->router->get_current_language();

		if ( null === $current ) {
			return null;
		}

		if ( 'subdirectory' !== $mode ) {
			// Host modes: RestHost puts REST URLs (in rest_url) and admin-ajax on the host this page is served on.
			if ( ! $ajax ) {
				return null;
			}

			require_once __DIR__ . '/RestHost.php';
			$moved = RestHost::url( $this, $url, null );
			$url   = is_string( $moved ) ? $moved : $url;
		} elseif ( ! $ajax ) {
			// After the install path, whatever scheme or host form the URL has (relative, http on an https home); not twice
			// when an earlier filter already put it there; no trailing slash, as get_rest_url() appends the route with its own.
			$home   = preg_quote( (string) wp_parse_url( $this->home_trimmed(), PHP_URL_PATH ), '#' );
			$prefix = $this->settings->get_url_prefix( $current );

			return \PerfLocale\Bootstrap::$rest || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ? $url
				: (string) preg_replace( '#^((?:[a-z][a-z0-9+.-]*:)?+(?://[^/?\#]*)?+' . $home . ')(?=/)(?!/' . preg_quote( $prefix, '#' ) . '(?:[/?\#]|$))#i', '$1/' . addcslashes( $prefix, '\\$' ), $url, 1 );
		}

		return add_query_arg( self::query_var(), $this->settings->get_url_prefix( $current ), $url );
	}

	/**
	 * A plain-permalink REST URL on the page's language prefix (the hidden default too); null: not that form or no tag goes.
	 *
	 * @param string $url REST URL core built.
	 * @return string|null
	 */
	private function plain_rest_url( string $url ): ?string {
		$current = $this->router->get_current_language();

		if ( 1 !== $this->endpoints() || null === $current || \PerfLocale\Bootstrap::$rest ) {
			return null;
		}

		$prefix = preg_quote( $this->settings->get_url_prefix( $current ), '#' );
		$home   = preg_quote( (string) wp_parse_url( $this->home_trimmed(), PHP_URL_PATH ), '#' );
		$out    = preg_replace( '#^((?:[a-z][a-z0-9+.-]*:)?+(?://[^/?\#]*)?+' . $home . ')(?:/' . $prefix . ')?/(?:index\.php)?(?=\?(?:[^\#]*&)?rest_route=)#i', '$1/' . addcslashes( $this->settings->get_url_prefix( $current ), '\\$' ) . '/', $url, 1, $count );

		return 1 === $count ? (string) $out : null;
	}

	/**
	 * The admin-ajax.php URL on front-end pages carries the page's language (registered on non-admin requests).
	 *
	 * @param mixed $url     Admin URL.
	 * @param mixed $path    Path relative to the admin URL.
	 * @param mixed $blog_id Blog the URL was requested for, or null for the current blog.
	 * @return mixed
	 */
	public function filter_admin_url( $url, $path = '', $blog_id = null ) {
		// Every spelling admin_url() accepts: leading slashes (it strips them), a query (core's nonce endpoint), a fragment.
		if ( ! is_string( $path ) || 1 !== preg_match( '#^/*admin-ajax\.php(?:[?\#]|$)#', $path ) || ! is_string( $url ) || self::other_blog( $blog_id ) ) {
			return $url;
		}

		$tag = 'query' === $this->url_config()['url_mode'] && ! self::has_query_var( $url ) ? $this->query_tag() : null;

		$out = null !== $tag ? add_query_arg( self::query_var(), explode( '=', $tag )[1], $url ) : $this->endpoint_url( $url, true ) ?? $url;

		if ( $out !== $url ) {
			// A plugin may have the server call it for a background job, which belongs to no page.
			self::$ajax_calls[ $out ] = $url;
			add_filter( 'http_request_args', [ OwnCall::class, 'ask' ], PHP_INT_MIN, 2 );
		}

		return $out;
	}

	/**
	 * Query mode: `<var>=<prefix>` of the page's language for an endpoint URL; null where none goes (admin, cron, CLI,
	 * install, no language, or a REST request that did not name its language itself).
	 *
	 * @return string|null
	 */
	private function query_tag(): ?string {
		$var = self::query_var();

		$rest    = \PerfLocale\Bootstrap::$rest || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only.
		$current = 1 !== $this->endpoints() || ( $rest && ! isset( $_GET[ $var ] ) ) ? null : $this->router->get_current_language();

		return null === $current ? null : $var . '=' . rawurlencode( $this->settings->get_url_prefix( $current ) );
	}

	/**
	 * Whether background-call URLs follow the page's language: -1 no page (admin, cron, CLI, install), 0 opted out, 1 yes.
	 *
	 * @return int
	 */
	private function endpoints(): int {
		if ( null === self::$endpoints ) {
			/**
			 * Whether the URLs of background calls on front-end pages (LanguageRouter::language_route() REST addresses,
			 * admin-ajax) carry the page's language: the prefix in subdirectory mode, `?lang=` in query mode.
			 *
			 * Return false for a server rule anchored on `^/wp-json/` or a cache keyed on clean endpoint URLs: those URLs
			 * stay as core builds them, admin-ajax runs in the default language, and the block cart, block checkout and
			 * express payment buttons depend on the language cookie again: without that cookie, a shopper is charged in the
			 * default language's currency although the page shows another one. With per-language currency, an admin-ajax handler
			 * that reads saved cart totals then gets the amount of the shopper's language under the default language's
			 * currency: call WC()->cart->calculate_totals() first. Language hosts (subdomain, domain mode) are followed
			 * either way: the host is the language.
			 *
			 * @hook perflocale/url/language_prefix_on_endpoints
			 * @since 1.0.8.3
			 * @param bool $prefix Whether the endpoints carry the language. Default true.
			 */
			self::$endpoints = is_admin() || wp_doing_cron() || wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ? -1
				: (int) ( in_array( $this->url_config()['url_mode'], [ 'subdomain', 'domain' ], true ) || (bool) apply_filters( 'perflocale/url/language_prefix_on_endpoints', true ) );
		}

		return self::$endpoints;
	}

	/**
	 * Whether the URL's query has the language var as a key of its own.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function has_query_var( string $url ): bool {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );

		return isset( $q[ self::query_var() ] );
	}

	/**
	 * Put the page's language on rest_url() for LanguageRouter::language_route()s; any other route stays as released:
	 * plain, on the page's host in host modes (RestHost), and during a REST request into the same API on the prefixed
	 * base it entered through. wp-admin's base passes through.
	 *
	 * @param mixed $url     REST URL being built.
	 * @param mixed $path    REST route being built.
	 * @param mixed $blog_id Blog the REST URL was requested for, or null for the current blog.
	 * @return mixed
	 */
	public function preserve_rest_language_prefix( $url, $path = '', $blog_id = null ) {
		if ( ! is_string( $url ) ) {
			return $url;
		}

		$ours = LanguageRouter::language_route( $path );

		// Query mode: the language goes in the query, in the rest_route form so a route appended to the root keeps it.
		if ( 'query' === $this->url_config()['url_mode'] ) {
			$tag = ! $ours || self::other_blog( $blog_id ) || self::has_query_var( $url ) ? null : $this->query_tag();

			if ( null === $tag ) {
				return $url;
			}

			// The REST prefix right after the install path; the route encoded per segment so it decodes to the path as given.
			$re = '#^((?:[a-z][a-z0-9+.-]*:)?+(?://[^/?\#]*)?+' . preg_quote( (string) wp_parse_url( $this->home_trimmed(), PHP_URL_PATH ), '#' ) . ')/(?:index\.php/)?'
				. preg_quote( trim( (string) rest_get_url_prefix(), '/' ), '#' ) . '(/[^?\#]*)?(?:\?([^\#]*))?$#i';

			if ( 1 === preg_match( $re, $url, $m ) ) {
				return $m[1] . '/index.php?' . $tag . '&rest_route=' . ( '' !== ( $m[2] ?? '' ) ? implode( '/', array_map( 'rawurlencode', explode( '/', $m[2] ) ) ) : '/' ) . ( '' !== ( $m[3] ?? '' ) ? '&' . $m[3] : '' );
			}

			return (string) preg_replace( '#^([^?\#]*/index\.php)\?(?=(?:[^\#]*&)?rest_route=)#', '$1?' . $tag . '&', $url, 1 );
		}

		if ( in_array( $this->url_config()['url_mode'], [ 'subdomain', 'domain' ], true ) ) {
			require_once __DIR__ . '/RestHost.php';

			// The root stays as built in a REST request, as the links WP_REST_Request::from_url() compares with it.
			return RestHost::url( $this, $url, $blog_id, $ours && '/' !== $path );
		}

		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			if ( ! $ours || self::other_blog( $blog_id ) ) {
				return $url;
			}

			// Plain permalinks: `<home>/<prefix>/?rest_route=`, which needs only the routing /<prefix>/ pages need (core's
			// index.php avoids a redirect on `/` alone).
			$plain = str_contains( $url, 'rest_route=' ) ? $this->plain_rest_url( $url ) : null;

			return $plain ?? $this->endpoint_url( $url ) ?? $url;
		}

		require_once __DIR__ . '/EndpointLanguage.php';

		return $ours || EndpointLanguage::same_api( $path ) ? EndpointLanguage::rest_entry( $url, $blog_id, $this->router ) : $url;
	}

	/**
	 * Add the current language prefix to a URL.
	 *
	 * @param string $url URL to prefix.
	 * @return string Prefixed URL.
	 */
	public function add_language_prefix( string $url ): string {
		if ( $this->should_skip_url_modification() ) {
			return $url;
		}

		$current = $this->router->get_current_language();

		if ( $current === null ) {
			return $url;
		}

		$cfg      = $this->url_config();
		$url_mode = $cfg['url_mode'];

		if ( $url_mode === 'subdomain' ) {
			return $this->apply_subdomain( $url, $current );
		}

		if ( $url_mode === 'domain' ) {
			return $this->apply_domain( $url, $current );
		}

		// Query mode: the default language stays on clean URLs, like the hidden default prefix.
		if ( $url_mode === 'query' ) {
			if ( $this->router->is_default_language() ) {
				return $url;
			}

			// get_url_prefix() honours the URL Prefix Format setting; the reader accepts slug and locale forms.
			return add_query_arg( self::query_var(), $this->settings->get_url_prefix( $current ), remove_query_arg( self::query_var(), $url ) );
		}

		// Subdirectory: skip prefix for default language if configured to hide it.
		if ( $cfg['hide_default'] && $this->router->is_default_language() ) {
			return $url;
		}

		return $this->inject_prefix( $url, $this->settings->get_url_prefix( $current ) );
	}

	/**
	 * Inject a hidden `lang` field into GET search forms (query URL mode).
	 *
	 * A GET form replaces the action's query string, dropping ?lang=. A non-string is returned unchanged:
	 * core reads a null `get_search_form` result as "use the default form", and a cast would blank it.
	 *
	 * @param mixed $form Search form HTML.
	 * @return mixed Form HTML, or the input unchanged.
	 */
	public function inject_search_form_lang_field( $form ) {
		if ( ! is_string( $form ) ) {
			return $form;
		}

		if ( $this->settings->get_url_mode() !== 'query' || $this->router->is_default_language() ) {
			return $form;
		}

		$current = $this->router->get_current_language();

		$query_var = self::query_var();

		if ( $current === null || stripos( $form, 'name="' . $query_var . '"' ) !== false ) {
			return $form;
		}

		$field = '<input type="hidden" name="' . esc_attr( $query_var ) . '" value="' . esc_attr( $this->settings->get_url_prefix( $current ) ) . '" />';
		$pos   = stripos( $form, '</form>' );

		return $pos === false ? $form . $field : substr_replace( $form, $field, $pos, 0 );
	}

	/**
	 * Append the current language to WooCommerce AJAX endpoint URLs (query URL mode).
	 *
	 * Plain append: add_query_arg() would encode the %%endpoint%% placeholder WC fills client-side.
	 *
	 * @param string $endpoint WC AJAX endpoint URL.
	 * @return string
	 */
	public function add_lang_to_wc_ajax_endpoint( $endpoint ): string {
		$endpoint = (string) $endpoint;

		if ( $this->settings->get_url_mode() !== 'query' || $this->router->is_default_language() ) {
			return $endpoint;
		}

		$current = $this->router->get_current_language();

		$query_var = self::query_var();

		if ( $current === null || strpos( $endpoint, $query_var . '=' ) !== false ) {
			return $endpoint;
		}

		return $endpoint . ( strpos( $endpoint, '?' ) !== false ? '&' : '?' ) . $query_var . '=' . rawurlencode( $this->settings->get_url_prefix( $current ) );
	}

	/**
	 * Relocate path segments that WP core appended AFTER a ?lang= parameter.
	 *
	 * Core appends segments to trailingslashit( get_permalink() ), so `/post/?lang=de/seg/` becomes
	 * `/post/seg/?lang=de`. Other URLs and modes pass through.
	 *
	 * @param string $url Derived URL.
	 * @return string
	 */
	public function repair_query_lang_url( $url ): string {
		$url = (string) $url;

		$query_var = self::query_var();

		if ( $this->settings->get_url_mode() !== 'query' || strpos( $url, '?' . $query_var . '=' ) === false ) {
			return $url;
		}

		$quoted = preg_quote( $query_var, '#' );

		$url = (string) preg_replace(
			'#\?' . $quoted . '=([A-Za-z0-9_-]+)(/[^?\#]*)#',
			'$2?' . $query_var . '=$1',
			$url
		);

		// Collapse a doubled slash at the join point, except after the scheme.
		return (string) preg_replace( '#(?<!:)//+#', '/', $url );
	}

	/**
	 * Apply repair_query_lang_url() to href attributes in link HTML (wp_link_pages_link passes anchors).
	 *
	 * @param string $html Link HTML.
	 * @return string
	 */
	public function repair_query_lang_url_html( $html ): string {
		$html = (string) $html;

		if ( $this->settings->get_url_mode() !== 'query' || strpos( $html, self::query_var() . '=' ) === false ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'#href="([^"]+)"#',
			fn( $m ) => 'href="' . esc_url( $this->repair_query_lang_url( html_entity_decode( $m[1] ) ) ) . '"',
			$html
		);
	}

	/**
	 * Convert a URL to a specific target language.
	 *
	 * @param string $url URL to convert.
	 * @param string $target_slug Target language slug.
	 * @return string Converted URL, or $url unchanged and unfiltered when $target_slug is not an active language.
	 */
	public function convert( string $url, string $target_slug ): string {
		// Refuse a slug this site does not route: it is public API input, and /fr/ on an en/de site 301s via
		// WP's canonical guesser onto an unrelated post. Returning the input is deliberate (a default-language
		// fallback would hide the typo). The map is class-static, cleared by reset_static_caches().
		if ( self::$lang_map === null ) {
			self::$lang_map = [];

			foreach ( $this->router->get_active_languages() as $tl ) {
				self::$lang_map[ $tl->slug ] = $tl;
			}
		}

		$target_lang_obj = self::$lang_map[ $target_slug ] ?? null;

		if ( $target_lang_obj === null ) {
			// Deliberately before the perflocale/url/convert filter: its contract is "the URL we converted".
			return $url;
		}

		$current_slug = $this->router->get_current_slug();
		$default      = $this->router->get_default_language();

		// Hot path (per hreflang link and switcher alternate): parse once, home path cached.
		$parsed = wp_parse_url( $url );

		if ( $parsed === false ) {
			return $url;
		}

		$path = $parsed['path'] ?? '/';

		// The folder convert() puts back, another plugin's home_url folder included.
		$path = LanguageRouter::below_home( $path, self::$home_path ??= rtrim( (string) wp_parse_url( $this->home_trimmed(), PHP_URL_PATH ), '/' ) );

		// Strip any active-language prefix (callers may pass another language's URL), in subdirectory mode
		// only: in the other modes a first segment like "de" is a real page slug.
		$cfg      = $this->url_config();
		$url_mode = $cfg['url_mode'];

		if ( $url_mode === 'subdirectory' ) {
			$path = $this->strip_language_prefix_from_path( $path );
		}

		// Add target language prefix (unless it's the default and prefix is hidden).
		$hide_default = $cfg['hide_default'];

		// Only subdirectory mode puts the language in the path; host modes and query mode leave it alone.
		$host_routed  = ( $url_mode === 'subdomain' || $url_mode === 'domain' );
		$query_routed = $url_mode === 'query';

		if ( ! $host_routed && ! $query_routed ) {
			$target_prefix = $this->settings->get_url_prefix( $target_lang_obj );

			if ( ! ( $hide_default && $default !== null && $target_slug === $default->slug ) ) {
				$path = '/' . $target_prefix . $path;
			}
		}

		// Ensure trailing slash when permalinks are enabled.
		if ( self::has_pretty_permalinks() && $path !== '/' && ! str_ends_with( $path, '/' ) && ! pathinfo( $path, PATHINFO_EXTENSION ) ) {
			$path = trailingslashit( $path );
		}

		// Reconstruct the URL.
		$this->filtering = true;
		try {
			$new_url = home_url( $path );
		} finally {
			$this->filtering = false;
		}

		// Apply subdomain or domain hostname for non-subdirectory modes.
		if ( $url_mode === 'subdomain' ) {
			$new_url = $this->apply_subdomain( $new_url, $target_lang_obj );
		} elseif ( $url_mode === 'domain' ) {
			$new_url = $this->apply_domain( $new_url, $target_lang_obj );
		}

		// Re-add the query string; in query mode drop a stale lang parameter first.
		$query_string = (string) ( $parsed['query'] ?? '' );

		if ( $query_routed && $query_string !== '' ) {
			parse_str( $query_string, $query_args );
			unset( $query_args[ self::query_var() ] );
			$query_string = $query_args === [] ? '' : http_build_query( $query_args );
		}

		if ( $query_string !== '' ) {
			$new_url .= '?' . $query_string;
		}

		// Query mode: append the target language parameter; the default language stays clean.
		if ( $query_routed && ! ( $default !== null && $target_slug === $default->slug ) ) {
			// Emit the configured prefix form (slug or full locale), not the raw slug.
			$new_url = add_query_arg( self::query_var(), $this->settings->get_url_prefix( $target_lang_obj ), $new_url );
		}

		// Re-add fragment if present.
		if ( ! empty( $parsed['fragment'] ) ) {
			$new_url .= '#' . $parsed['fragment'];
		}

		/**
		 * Filter the converted URL.
		 *
		 * @param string $new_url      Converted URL.
		 * @param string $target_slug  Target language slug.
		 * @param string $current_slug The request's current language slug, not necessarily the language of $url.
		 */
		return apply_filters( 'perflocale/url/convert', $new_url, $target_slug, $current_slug );
	}

	/**
	 * Get translated URLs for the current page in all active languages.
	 *
	 * Used by the language switcher and hreflang tags.
	 *
	 * @return array<string, string> language_slug => URL map.
	 */
	public function get_translations_for_current_page(): array {
		// Kept per blog for one main query (a function static is out of reach of any switch_blog reset): not before
		// the query ran; a later query_posts() page or a rerun of this query (its SQL: another search or archive) is another context.
		/** @var array<int, array{0: string|null, 1: array<string, string>}> $cached_by_blog */
		static $cached_by_blog = [];

		global $wp_query;

		/** @var \WP_Query|null $wp_query */

		$blog_key = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$context  = isset( $wp_query->posts ) ? spl_object_id( $wp_query ) . ':' . get_queried_object_id() . ':' . $wp_query->request : null;

		if ( $context !== null && ( $cached_by_blog[ $blog_key ][0] ?? null ) === $context ) {
			return $cached_by_blog[ $blog_key ][1];
		}

		$languages = $this->router->get_routable_languages();
		$urls      = [];

		// For singular posts/pages, only return URLs for languages with actual translations.
		if ( is_singular() ) {
			$post_id = get_queried_object_id();

			if ( $post_id > 0 ) {
				$repo  = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
				$links = $repo->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post );

				// Batch-prime the post cache so the get_post() calls below hit it.
				$link_ids = [];

				foreach ( $links as $link ) {
					if ( ! empty( $link->language_slug ) ) {
						$link_ids[] = (int) $link->object_id;
					}
				}

				if ( ! empty( $link_ids ) ) {
					_prime_post_caches( $link_ids, false, false );
				}

				// Build a slug → post map from the translation group.
				$translation_map = [];

				foreach ( $links as $link ) {
					if ( ! empty( $link->language_slug ) ) {
						$post = get_post( (int) $link->object_id );

						if ( $post && $post->post_status === 'publish' ) {
							$translation_map[ $link->language_slug ] = $post;
						}
					}
				}

				// Build URLs using the home_url + language prefix + post slug.
				$this->filtering = true;
				try {
					$home = rtrim( home_url(), '/' );
				} finally {
					$this->filtering = false;
				}

				$default       = $this->router->get_default_language();
				$hide_default  = $this->settings->hide_default_prefix();
				$front_page_id = (int) get_option( 'page_on_front' );

				// Check if we're viewing the front page or any of its translations.
				$is_front_page = is_front_page();

				if ( ! $is_front_page && $front_page_id > 0 ) {
					// The front page may be a sibling in this group: reuse $links.
					foreach ( $links as $fg_link ) {
						if ( (int) $fg_link->object_id === $front_page_id ) {
							$is_front_page = true;
							break;
						}
					}
				}

				foreach ( $languages as $lang ) {
					if ( ! isset( $translation_map[ $lang->slug ] ) ) {
						continue;
					}

					$post = $translation_map[ $lang->slug ];

					// Build the canonical URL for this translation.
					if ( $is_front_page ) {
						// Front page: use the root URL for that language.
						$urls[ $lang->slug ] = $this->convert( trailingslashit( $home ), $lang->slug );
					} else {
						// get_permalink() keeps the post type base (/product/), which a slug-only URL drops.
						$permalink = get_permalink( $post->ID );

						// get_permalink() can return false: skip it rather than emit an empty href.
						if ( is_string( $permalink ) && $permalink !== '' ) {
							$urls[ $lang->slug ] = $permalink;
						}
					}
				}

				// A rewrite endpoint on the page (WooCommerce's
				// /my-account/orders/) is part of the address in every language.
				$endpoint = $this->current_endpoint();

				if ( $endpoint !== null ) {
					foreach ( $urls as $slug => $url ) {
						$urls[ $slug ] = $this->append_endpoint( $url, $endpoint );
					}
				}

				$cached_by_blog[ $blog_key ] = [ $context, $urls ];
				return $urls;
			}
		}

		// Term archives: link each translated term through get_term_link(), so the alternate carries the
		// translated slug as the sitemap does; the generic prefix swap below would emit a URL that 301s.
		if ( is_tax() || is_category() || is_tag() ) {
			$term = get_queried_object();

			if ( $term instanceof \WP_Term ) {
				$repo  = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
				$links = $repo->get_translations( (int) $term->term_id, \PerfLocale\Enum\ObjectType::Term );

				// Batch-prime the sibling terms, or each get_term() below is a SELECT without an object cache.
				$sibling_ids = [];
				foreach ( $links as $link ) {
					if ( ! empty( $link->language_slug ) ) {
						$sibling_ids[] = (int) $link->object_id;
					}
				}
				if ( $sibling_ids !== [] && function_exists( '_prime_term_caches' ) ) {
					_prime_term_caches( $sibling_ids, false );
				}

				// Active languages only, as the other branches: a disabled language's term is no alternate.
				$active = array_column( $languages, 'slug', 'slug' );

				foreach ( $links as $link ) {
					if ( ! isset( $active[ $link->language_slug ?? '' ] ) ) {
						continue;
					}

					$sibling = get_term( (int) $link->object_id, $term->taxonomy );

					if ( $sibling instanceof \WP_Term ) {
						$term_link = get_term_link( $sibling );

						if ( is_string( $term_link ) && $term_link !== '' ) {
							$urls[ $link->language_slug ] = $term_link;
						}
					}
				}

				if ( $urls !== [] ) {
					$cached_by_blog[ $blog_key ] = [ $context, $urls ];
					return $urls;
				}
			}
		}

		// For archives, home, search, etc. - generate URLs for all languages.
		$current = $this->get_current_url();

		// A term archive without links whose link is a query string (plain permalinks): get_current_url() drops
		// that query string, so use the server-built link.
		if ( ( is_tax() || is_category() || is_tag() ) && get_queried_object() instanceof \WP_Term ) {
			$term_link = get_term_link( get_queried_object() );

			if ( is_string( $term_link ) && str_contains( $term_link, '?' ) ) {
				$current = $term_link;
			}
		}

		// WooCommerce's shop sits at its page's address, another one in each language.
		if ( is_post_type_archive( 'product' ) ) {
			$urls = \PerfLocale\WooCommerce\ShopPage::alternates( $languages, $this, $current );
		}

		foreach ( $urls ? [] : $languages as $lang ) {
			$urls[ $lang->slug ] = $this->convert( $current, $lang->slug );
		}

		$cached_by_blog[ $blog_key ] = [ $context, $urls ];
		return $urls;
	}

	/**
	 * The rewrite endpoint the main query was routed through, if any.
	 *
	 * A query string can set any endpoint var, so with pretty permalinks it counts only when the matched rule
	 * carries it; with plain permalinks only on a page.
	 *
	 * @return array{var: string, name: string, value: string}|null Query var,
	 *         endpoint slug and value (`view-order` / `123`), or null.
	 */
	public function current_endpoint(): ?array {
		global $wp_rewrite, $wp_query, $wp;

		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_query instanceof \WP_Query || empty( $wp_rewrite->endpoints ) ) {
			return null;
		}

		$pretty  = $wp_rewrite->using_permalinks();
		$matched = [];

		if ( $pretty ) {
			// matched_query is unset until parse_request() matched a rule.
			$rule_query = $wp instanceof \WP ? (string) $wp->matched_query : '';

			if ( $rule_query === '' ) {
				return null;
			}

			parse_str( $rule_query, $matched );
		} elseif ( ! $wp_query->is_page() ) {
			return null;
		}

		foreach ( (array) $wp_rewrite->endpoints as $endpoint ) {
			$name = (string) ( $endpoint[1] ?? '' );
			$var  = (string) ( $endpoint[2] ?? '' );

			if ( $name === '' || $var === '' || ! isset( $wp_query->query[ $var ] ) || ! is_scalar( $wp_query->query[ $var ] ) ) {
				continue;
			}

			if ( $pretty && ! array_key_exists( $var, $matched ) ) {
				continue;
			}

			$segments = array_filter(
				explode( '/', (string) $wp_query->query[ $var ] ),
				static fn( string $segment ): bool => $segment !== ''
			);

			return [
				'var'   => $var,
				'name'  => $name,
				'value' => implode( '/', array_map( static fn( string $segment ): string => rawurlencode( rawurldecode( $segment ) ), $segments ) ),
			];
		}

		return null;
	}

	/**
	 * Add a rewrite endpoint to a page URL, as WooCommerce's wc_get_endpoint_url() builds it.
	 *
	 * @param string                                          $url      Page URL.
	 * @param array{var: string, name: string, value: string} $endpoint From current_endpoint().
	 * @return string
	 */
	public function append_endpoint( string $url, array $endpoint ): string {
		if ( (string) get_option( 'permalink_structure' ) === '' ) {
			return add_query_arg( $endpoint['var'], $endpoint['value'], $url );
		}

		$query = '';
		$qpos  = strpos( $url, '?' );

		if ( $qpos !== false ) {
			$query = substr( $url, $qpos );
			$url   = substr( $url, 0, $qpos );
		}

		$path = $endpoint['value'] === '' ? $endpoint['name'] : $endpoint['name'] . '/' . $endpoint['value'];

		return user_trailingslashit( trailingslashit( $url ) . $path ) . $query;
	}

	/**
	 * The home URL without our filter and without a trailing slash, cached per request.
	 *
	 * @return string
	 */
	private function home_trimmed(): string {
		// Other plugins' home_url hooks still run on every call.
		if ( self::$home_trimmed === null ) {
			$this->filtering = true;
			try {
				self::$home_trimmed = rtrim( home_url(), '/' );
			} finally {
				$this->filtering = false;
			}
		}

		return self::$home_trimmed;
	}

	/**
	 * Inject a language prefix into a URL.
	 *
	 * @param string $url URL.
	 * @param string $prefix Language slug to inject.
	 * @return string URL with language prefix.
	 */
	private function inject_prefix( string $url, string $prefix ): string {
		$home_url_trimmed = $this->home_trimmed();

		// Return a URL that already carries this prefix unchanged.
		$already_prefixed = $home_url_trimmed . '/' . $prefix;
		if ( $url === $already_prefixed
			|| str_starts_with( $url, $already_prefixed . '/' ) ) {
			return $url;
		}

		// Insert the prefix after the home URL.
		if ( str_starts_with( $url, $home_url_trimmed ) ) {
			$remainder = substr( $url, strlen( $home_url_trimmed ) );
			// Strip a prefix filter_home_url() may have added, or /en/de/product/foo/ results.
			$remainder = $this->strip_language_prefix_from_path( $remainder );

			$url = $home_url_trimmed . '/' . $prefix . $remainder;
		}

		// Trailing slash when permalinks are enabled (WP convention).
		if ( self::has_pretty_permalinks() ) {
			// Work on the path only: trailingslashit() on the whole URL would put the slash after the query.
			$qpos = strpos( $url, '?' );
			$frag = strpos( $url, '#' );
			$end  = false !== $qpos ? $qpos : ( false !== $frag ? $frag : strlen( $url ) );

			if ( $end > 0 && '/' !== $url[ $end - 1 ] ) {
				$path       = substr( $url, 0, $end );
				$last_slash = strrpos( $path, '/' );
				$last_seg   = false !== $last_slash ? substr( $path, $last_slash ) : $path;

				// Only add a slash if the last path segment has no file extension.
				if ( false === strpos( $last_seg, '.' ) ) {
					$url = substr( $url, 0, $end ) . '/' . substr( $url, $end );
				}
			}
		}

		return $url;
	}

	/**
	 * Strip an existing language prefix from a URL path.
	 *
	 * @param string $path Path portion after the home URL (e.g. /de/product/foo/).
	 * @return string Path without any language prefix.
	 */
	private function strip_language_prefix_from_path( string $path ): string {
		// Active-language prefixes, longest first so 'en-gb' matches before 'en'.
		if ( self::$sorted_prefixes === null ) {
			self::$sorted_prefixes = [];

			foreach ( $this->router->get_active_languages() as $lang ) {
				$p = $this->settings->get_url_prefix( $lang );

				if ( $p !== '' ) {
					self::$sorted_prefixes[] = $p;
				}
			}

			usort( self::$sorted_prefixes, static fn( $a, $b ) => strlen( $b ) - strlen( $a ) );
		}

		$sorted_prefixes = self::$sorted_prefixes;

		if ( $sorted_prefixes === [] ) {
			return $path;
		}

		foreach ( $sorted_prefixes as $prefix ) {
			$needle = '/' . $prefix;
			$nlen   = strlen( $needle );

			if ( ! str_starts_with( $path, $needle ) ) {
				continue;
			}

			// Exact match ('/en') or followed by '/' ('/en/foo').
			if ( strlen( $path ) === $nlen ) {
				return '';
			}

			if ( $path[ $nlen ] === '/' ) {
				return substr( $path, $nlen );
			}
		}

		return $path;
	}

	/**
	 * Apply subdomain to a URL (e.g., example.com → en.example.com).
	 *
	 * @param string $url URL to modify.
	 * @param object $language Language object.
	 * @return string URL with subdomain.
	 */
	private function apply_subdomain( string $url, object $language ): string {
		// Parsed home host, memoised (runs per language per converted URL); per blog, cleared on switch_blog.
		if ( self::$home_host === null ) {
			$this->filtering = true;
			try {
				$parsed_home     = wp_parse_url( home_url(), PHP_URL_HOST );
				self::$home_host = is_string( $parsed_home ) ? $parsed_home : '';
			} finally {
				$this->filtering = false;
			}
		}

		if ( empty( self::$home_host ) ) {
			return $url;
		}

		$home_host  = self::$home_host;
		$default    = $this->router->get_default_language();
		$is_default = $default !== null && $language->slug === $default->slug;

		// Default language uses the base domain (no subdomain).
		$target_host = $is_default ? $home_host : $language->slug . '.' . $home_host;

		// The released host (wp_parse_url()), replaced only in the URL's own authority.
		require_once __DIR__ . '/HostSwap.php';

		return HostSwap::swap( $url, $target_host, false );
	}

	/**
	 * Apply per-language domain to a URL (e.g., example.com → example.fr).
	 *
	 * A default language without its own domain is served on the home host, so its links built on a
	 * language domain move back there. A non-default language without a domain is returned unchanged.
	 *
	 * @param string $url URL to modify.
	 * @param object $language Language object.
	 * @return string URL with language domain.
	 */
	private function apply_domain( string $url, object $language ): string {
		// Host and port together, as released: wp_parse_url()'s host and integer port; the target may carry its own port.
		require_once __DIR__ . '/HostSwap.php';

		$target_domain = HostSwap::target( $this->settings->get_language_domain( $language->slug ) );

		if ( empty( $target_domain ) ) {
			$target_domain = self::$home_authority ?? $this->home_authority();

			// A link already on the home host stays there. Anchored at the start: the home address can also
			// appear in a query value of a link on another host.
			if (
				$target_domain === ''
				|| str_starts_with( $url, 'https://' . $target_domain . '/' )
				|| str_starts_with( $url, 'http://' . $target_domain . '/' )
			) {
				return $url;
			}

			$default = $this->router->get_default_language();

			if ( $default === null || $language->slug !== $default->slug ) {
				return $url;
			}
		}

		return HostSwap::swap( $url, $target_domain, true );
	}

	/**
	 * Host, with its port when it has one, of the site's own home URL.
	 *
	 * Read with this class's home_url filter suppressed: the stored `home`, never a language host. Per blog.
	 *
	 * @return string Authority such as `example.com` or `example.com:8443`, or '' when home has no host.
	 */
	public function home_authority(): string {
		if ( self::$home_authority === null ) {
			$this->filtering = true;
			try {
				$home = wp_parse_url( home_url() );
			} finally {
				$this->filtering = false;
			}

			$host = is_array( $home ) ? (string) ( $home['host'] ?? '' ) : '';

			self::$home_authority = $host === '' ? '' : $host . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
		}

		return self::$home_authority;
	}

	/**
	 * Resolve a query-string URL to its pretty permalink equivalent.
	 *
	 * WordPress returns ?page_id=X or ?p=X for draft, pending and future posts; with pretty permalinks the
	 * URL is built from the slug so language prefixes apply.
	 *
	 * @param string $url URL that may contain query-string format.
	 * @param int    $post_id Post ID.
	 * @return string Resolved pretty URL or original URL.
	 */
	private function resolve_query_string_url( string $url, int $post_id ): string {
		// Fast path: pretty permalink URLs have no '?'.
		if ( strpos( $url, '?' ) === false ) {
			return $url;
		}

		if ( ! self::has_pretty_permalinks() ) {
			return $url;
		}

		// Only ?page_id=X or ?p=X. Parse and test the keys: a substring 'p=' test matches parameters such as
		// WooCommerce's `?attribute_pa_group=large` and breaks every variation URL.
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		if ( $query === '' ) {
			return $url;
		}

		$args = [];
		wp_parse_str( $query, $args );

		if ( ! isset( $args['p'] ) && ! isset( $args['page_id'] ) ) {
			return $url;
		}

		$post = get_post( $post_id );

		if ( ! $post || empty( $post->post_name ) ) {
			return $url;
		}

		$this->filtering = true;
		try {
			$home = rtrim( home_url(), '/' );
		} finally {
			$this->filtering = false;
		}

		if ( $post->post_type === 'page' ) {
			// Pages: build hierarchical path from ancestors.
			$page_path = get_page_uri( $post ) ?: $post->post_name;
			return trailingslashit( $home . '/' . $page_path );
		}

		// Posts and CPTs: use the structure the type registered. Never invent one: without a permastruct keep
		// the working query-string URL rather than a pretty one that 404s.
		if ( $post->post_type === 'post' ) {
			$struct = (string) get_option( 'permalink_structure' );
		} else {
			$struct = (string) get_option( $post->post_type . '_permalink_structure', '' );

			if ( $struct === '' ) {
				global $wp_rewrite;

				$struct = ( $wp_rewrite instanceof \WP_Rewrite )
					? (string) $wp_rewrite->get_extra_permastruct( $post->post_type )
					: '';
			}
		}

		if ( ! str_contains( $struct, '%postname%' ) ) {
			return $url;
		}

		// Date tags from the stored local date string, as core does (link-template.php:278): no timestamp, so no
		// 32-bit range limit. A needed date that is not a real full date (empty and zero dates too) keeps ?p=.
		$ymd = [];
		if ( preg_match( '/%(?:year|monthnum|day)%/', $struct )
			&& ! ( preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', (string) $post->post_date, $ymd )
				&& checkdate( (int) $ymd[2], (int) $ymd[3], (int) $ymd[1] ) )
		) {
			return $url;
		}

		$path = str_replace(
			[ '%year%', '%monthnum%', '%day%', '%postname%', '%post_id%' ],
			[
				$ymd[1] ?? '',
				$ymd[2] ?? '',
				$ymd[3] ?? '',
				$post->post_name,
				(string) $post->ID,
			],
			$struct
		);

		// Strip any remaining unreplaced tags (e.g., %category%, %author%).
		$path = preg_replace( '/%[a-z_]+%/', '', $path ) ?? $path;

		// Clean up double slashes from stripped tags.
		$path = preg_replace( '#/+#', '/', $path ) ?? $path;

		return trailingslashit( $home . $path );
	}

	/**
	 * Add language prefix to a URL with optional slug translation.
	 *
	 * @param string $url URL.
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type (post, term).
	 * @return string URL with language prefix and translated slug.
	 */
	private function add_language_prefix_to_url( string $url, int $object_id, string $object_type ): string {
		// Use the object's own language, not the visitor's current language.
		$language = $this->resolve_object_language( $object_id, $object_type );

		if ( $language === null ) {
			return $url;
		}

		$cfg      = $this->url_config();
		$url_mode = $cfg['url_mode'];
		$default  = $cfg['default'];

		if ( $url_mode === 'subdomain' ) {
			$url = $this->apply_subdomain( $url, $language );
		} elseif ( $url_mode === 'domain' ) {
			$url = $this->apply_domain( $url, $language );
		} elseif ( $url_mode === 'query' ) {
			// Query mode: the default language stays clean (no parameter), one canonical URL per language.
			$url = remove_query_arg( self::query_var(), $url );

			if ( ! ( $default !== null && $language->slug === $default->slug ) ) {
				$url = add_query_arg( self::query_var(), $this->settings->get_url_prefix( $language ), $url );
			}
		} else {
			// Subdirectory mode - skip prefix for hidden default.
			$is_default = $cfg['hide_default']
				&& $default !== null
				&& $language->slug === $default->slug;

			if ( ! $is_default ) {
				$url = $this->inject_prefix( $url, $this->settings->get_url_prefix( $language ) );
			} else {
				// Hidden default: remove a prefix filter_home_url() added for the visitor's language, after the
				// same stored base inject_prefix() uses.
				if ( self::$home_trimmed === null ) {
					$this->filtering = true;
					try {
						self::$home_trimmed = rtrim( home_url(), '/' );
					} finally {
						$this->filtering = false;
					}
				}
				$home = self::$home_trimmed;

				if ( str_starts_with( $url, $home ) ) {
					$remainder = substr( $url, strlen( $home ) );
					$stripped  = $this->strip_language_prefix_from_path( $remainder );

					if ( $stripped !== $remainder ) {
						$url = $home . $stripped;
					}
				}
			}
		}

		// Apply translated slug if available and slug translation is enabled.
		if ( $cfg['translate_slugs'] ) {
			$translated_slug = $this->slug_manager->get_slug( $object_type, $object_id, (int) $language->id );

			// '' means "no translation", as in redirect_term_to_translated_slug(); else the slug is stripped (/de//).
			if ( $translated_slug !== null && $translated_slug !== '' ) {
				$url = $this->replace_slug_in_url( $url, $object_id, $object_type, $translated_slug );
			}
		}

		return $url;
	}

	/**
	 * Prime caches for a classic menu's linked posts and terms before wp_setup_nav_menu_item builds their links.
	 *
	 * Hooked to `pre_wp_nav_menu`, which fires before the items are fetched; never short-circuits.
	 *
	 * @param \stdClass|string|null $output Existing short-circuit value (null = let WP continue).
	 * @param object|array|string   $args wp_nav_menu arguments.
	 * @return \stdClass|string|null Unmodified - we only prime, never short-circuit.
	 */
	public function prime_nav_menu_items_early( mixed $output, mixed $args ): mixed {
		if ( $output !== null || is_admin() ) {
			return $output;
		}

		// Primed menus keyed by blog: menu term IDs collide across blogs, and no reset reaches a static.
		static $primed_menus = [];
		$primed_blog         = is_multisite() ? get_current_blog_id() : 0;
		if ( ! isset( $primed_menus[ $primed_blog ] ) ) {
			$primed_menus[ $primed_blog ] = [];
		}

		$menu = null;

		if ( is_object( $args ) && ! empty( $args->menu ) ) {
			$menu = wp_get_nav_menu_object( $args->menu );
		} elseif ( is_object( $args ) && ! empty( $args->theme_location ) ) {
			$locations = get_nav_menu_locations();

			if ( isset( $locations[ $args->theme_location ] ) ) {
				$menu = wp_get_nav_menu_object( $locations[ $args->theme_location ] );
			}
		}

		if ( ! $menu || isset( $primed_menus[ $primed_blog ][ (int) $menu->term_id ] ) ) {
			return $output;
		}

		$primed_menus[ $primed_blog ][ (int) $menu->term_id ] = true;

		// Only the objects the menu references, not the full menu items; a custom link's object is its own item.
		/** @var \wpdb $wpdb */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT pm.meta_value AS object_id, pt.meta_value AS object_type
			 FROM %i pm
			 INNER JOIN %i pt ON pt.post_id = pm.post_id AND pt.meta_key = %s
			 INNER JOIN %i tr ON tr.object_id = pm.post_id
			 WHERE tr.term_taxonomy_id = %d
			 AND pm.meta_key = %s',
				$wpdb->postmeta,
				$wpdb->postmeta,
				'_menu_item_type',
				$wpdb->term_relationships,
				(int) $menu->term_taxonomy_id,
				'_menu_item_object_id'
			)
		);

		$ids = [
			'post_type' => [],
			'taxonomy'  => [],
		];

		/** @var \stdClass&object{object_id: string|null, object_type: string|null} $row Two meta values. */
		foreach ( (array) $rows as $row ) {
			if ( (int) $row->object_id > 0 && isset( $ids[ $row->object_type ] ) ) {
				$ids[ $row->object_type ][] = (int) $row->object_id;
			}
		}

		$this->prime_menu_post_ids( $ids['post_type'] );

		foreach ( array_chunk( $ids['taxonomy'], self::MAX_PENDING_TERM_SLUG_IDS ) as $term_ids ) {
			$this->preload_term_languages( $term_ids );
			$this->preload_term_languages( $this->menu_siblings( ObjectType::Term, $term_ids ) );
		}

		return $output;
	}

	/**
	 * Batch-prime the posts and terms a Navigation block references, before its link blocks render.
	 *
	 * Walks the inner blocks and the `ref` wp_navigation post; never short-circuits rendering.
	 *
	 * @param string|null $pre_render   Pre-render short-circuit value (null = render normally).
	 * @param mixed       $parsed_block The block being rendered.
	 * @return string|null Unmodified $pre_render.
	 */
	public function prime_navigation_block_items( $pre_render, $parsed_block ) {
		if ( $pre_render !== null || ! is_array( $parsed_block ) ) {
			return $pre_render;
		}

		if ( ( $parsed_block['blockName'] ?? '' ) !== 'core/navigation' ) {
			return $pre_render;
		}

		$attrs  = isset( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ? $parsed_block['attrs'] : [];
		$ref    = isset( $attrs['ref'] ) && is_numeric( $attrs['ref'] ) ? (int) $attrs['ref'] : 0;
		$blocks = isset( $parsed_block['innerBlocks'] ) && is_array( $parsed_block['innerBlocks'] ) ? $parsed_block['innerBlocks'] : [];

		if ( $ref > 0 ) {
			// Prime the menu that will render, not the saved one: BlockRefTranslator swaps the ref on
			// render_block_data, after this pre_render_block pass. The translator memoises.
			$plugin = \PerfLocale\Plugin::get_instance();

			if ( $plugin->has( 'block_ref_translator' ) ) {
				$translated_ref = $plugin->get( 'block_ref_translator' )->translated_ref( $ref, 'wp_navigation' );

				if ( $translated_ref > 0 ) {
					$ref = $translated_ref;
				}
			}

			if ( isset( self::$primed_nav_refs[ $ref ] ) ) {
				return $pre_render;
			}
			self::$primed_nav_refs[ $ref ] = true;

			$nav_post = get_post( $ref );

			if ( $nav_post instanceof \WP_Post && $nav_post->post_content !== '' ) {
				$blocks = parse_blocks( $nav_post->post_content );
			}
		}

		if ( $blocks === [] ) {
			return $pre_render;
		}

		$post_ids = [];
		$term_ids = [];
		$this->collect_navigation_ids( $blocks, $post_ids, $term_ids );

		$this->prime_menu_post_ids( $post_ids );

		// A block link shows its saved URL or its sibling's: only the siblings' addresses are built.
		foreach ( array_chunk( $term_ids, self::MAX_PENDING_TERM_SLUG_IDS ) as $chunk ) {
			$this->preload_term_languages( $this->menu_siblings( ObjectType::Term, $chunk ) );
		}

		return $pre_render;
	}

	/**
	 * Recursively collect post and term IDs from navigation-link and navigation-submenu blocks.
	 *
	 * @param array<mixed>   $blocks   Parsed block list.
	 * @param array<int,int> $post_ids Post collector (by reference).
	 * @param array<int,int> $term_ids Term collector (by reference).
	 * @return void
	 */
	private function collect_navigation_ids( array $blocks, array &$post_ids, array &$term_ids ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? $block['blockName'] : '';

			if ( $name === 'core/navigation-link' || $name === 'core/navigation-submenu' ) {
				$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
				$id    = isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0;

				if ( $id > 0 && ( $attrs['kind'] ?? 'post-type' ) === 'taxonomy' ) {
					$term_ids[ $id ] = $id;
				} elseif ( $id > 0 ) {
					$post_ids[ $id ] = $id;
				}
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && $block['innerBlocks'] !== [] ) {
				$this->collect_navigation_ids( $block['innerBlocks'], $post_ids, $term_ids );
			}
		}
	}

	/**
	 * Prime translation-link + slug caches for a set of post IDs and the siblings a shared menu links instead (also ContentLinkResolver's,
	 * before its get_permalink() calls).
	 *
	 * @param array<int, int> $post_ids Post IDs to prime.
	 * @return void
	 */
	public function prime_menu_post_ids( array $post_ids ): void {
		if ( $post_ids !== [] ) {
			$this->prime_slug_translations_multilang( [ ...$post_ids, ...$this->menu_siblings( ObjectType::Post, $post_ids ) ] );
		}
	}

	/**
	 * Prime the links of a menu's objects and return their siblings in the current language, which a shared menu links.
	 *
	 * @param ObjectType      $type Object type.
	 * @param array<int, int> $ids  Object IDs.
	 * @return array<int, int> Siblings that are not among $ids.
	 */
	private function menu_siblings( ObjectType $type, array $ids ): array {
		$repo     = \PerfLocale\Plugin::get_instance()->group_repo();
		$siblings = [];

		$repo->prime_translations( $type, $ids );

		foreach ( $ids as $id ) {
			$siblings[] = (int) ( array_column( $repo->get_translations( $id, $type ), 'object_id', 'language_slug' )[ $this->router->get_current_slug() ] ?? $id );
		}

		return array_diff( $siblings, $ids );
	}

	/**
	 * Point a rendered navigation-link or navigation-submenu anchor at the current language's sibling.
	 *
	 * Core renders the saved `url` and never calls get_permalink(). Without a published sibling the saved URL stands.
	 *
	 * @param mixed $block_content Rendered block HTML.
	 * @param mixed $block         Parsed block (attrs carry id/kind).
	 * @return mixed
	 */
	public function localize_navigation_link_block( $block_content, $block ) {
		if ( ! is_string( $block_content ) || $block_content === '' || is_admin() ) {
			return $block_content;
		}

		$attrs     = is_array( $block ) && isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];
		$object_id = isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0;

		if ( $object_id <= 0 ) {
			return $block_content; // Custom/external URL item - nothing to localize.
		}

		$current_slug = $this->router->get_current_slug();

		if ( $current_slug === '' ) {
			return $block_content;
		}

		$is_taxonomy = ( $attrs['kind'] ?? 'post-type' ) === 'taxonomy';
		$repo        = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		$links       = $repo->get_translations(
			$object_id,
			$is_taxonomy ? \PerfLocale\Enum\ObjectType::Term : \PerfLocale\Enum\ObjectType::Post
		);

		$sibling_id = 0;

		foreach ( (array) $links as $link ) {
			if ( isset( $link->language_slug ) && $link->language_slug === $current_slug ) {
				$sibling_id = (int) $link->object_id;
				break;
			}
		}

		if ( $sibling_id <= 0 || $sibling_id === $object_id ) {
			return $block_content; // No sibling, or item already in this language.
		}

		if ( $is_taxonomy ) {
			$term = get_term( $sibling_id );
			$url  = $term instanceof \WP_Term ? get_term_link( $term ) : '';
		} else {
			if ( get_post_status( $sibling_id ) !== 'publish' ) {
				return $block_content; // Draft sibling - keep the working saved URL.
			}
			$url = get_permalink( $sibling_id );
		}

		if ( ! is_string( $url ) || $url === '' ) {
			return $block_content;
		}

		// Only the first anchor: a submenu's children are separate navigation-link blocks, filtered on their own.
		$processor = new \WP_HTML_Tag_Processor( $block_content );

		if ( $processor->next_tag( 'a' ) ) {
			$processor->set_attribute( 'href', esc_url( $url ) );
			return $processor->get_updated_html();
		}

		return $block_content;
	}

	/**
	 * Unlabelled navigation-link and navigation-submenu items show the current language's sibling title.
	 *
	 * Runs once per Navigation block, before its items render; the body is cold (NavigationLabels).
	 *
	 * @param mixed $inner_blocks The Navigation block's items (WP_Block_List).
	 * @return mixed
	 */
	public function localize_navigation_labels( mixed $inner_blocks ): mixed {
		if ( ! $inner_blocks instanceof \WP_Block_List || is_admin() ) {
			return $inner_blocks;
		}

		$current_slug = $this->router->get_current_slug();

		if ( $current_slug !== '' ) {
			// Every item collect() relabels is a top-level link/submenu with an id or sits under a block with inner blocks.
			foreach ( $inner_blocks as $block ) {
				if ( $block instanceof \WP_Block && ( count( $block->inner_blocks ) > 0 || ( ( $block->name === 'core/navigation-link' || $block->name === 'core/navigation-submenu' ) && is_numeric( $block->attributes['id'] ?? null ) ) ) ) {
					require_once __DIR__ . '/../Translation/NavigationLabels.php';
					\PerfLocale\Translation\NavigationLabels::apply( $inner_blocks, $current_slug );
					break;
				}
			}
		}

		return $inner_blocks;
	}

	/**
	 * Resolve a URL WordPress could not resolve to its post ID for oEmbed (OembedTarget, loaded on first use).
	 *
	 * @param int    $post_id Post ID WP resolved (0 when it could not).
	 * @param string $url     The requested URL.
	 * @return int
	 */
	public function resolve_oembed_post_id( $post_id, string $url ): int {
		if ( (int) $post_id > 0 ) {
			return (int) $post_id;
		}

		require_once __DIR__ . '/OembedTarget.php';

		return OembedTarget::resolve( $url, $this->router, $this->settings, $this->home_trimmed() );
	}

	/**
	 * Prime slug translations for object IDs across every active language, with null sentinels for gaps.
	 *
	 * An object whose link is in memory gets its own and the current language only: its address asks for no other, and a
	 * large menu's entries would push the links out.
	 *
	 * The term leg runs the queue preload_term_languages() fills (prime_pending_term_slugs()).
	 *
	 * @param array<int, int> $object_ids Object IDs to prime.
	 * @param string          $object_type Object type ('post' or 'term').
	 * @return void
	 */
	private function prime_slug_translations_multilang( array $object_ids, string $object_type = 'post' ): void {
		$lang_ids = $this->settings->translate_slugs_enabled() ? array_keys( $this->active_by_id() ) : [];

		if ( $object_ids === [] || $lang_ids === [] || ! $this->slug_manager->has_any_slugs( $object_type ) ) {
			return;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$pid_ph  = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );
		$lang_ph = implode( ',', array_fill( 0, count( $lang_ids ), '%d' ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, language_id, slug FROM %i
				 WHERE object_type = %s
				 AND object_id IN ({$pid_ph})
				 AND language_id IN ({$lang_ph})",
				// Order matches the placeholders: %i, %s, then the two %d lists.
				...array_merge( [ \PerfLocale\Database\Schema::table( 'slug_translations' ), $object_type ], $object_ids, $lang_ids )
			)
		);
		// phpcs:enable

		// A failed SELECT proves nothing: seed no null sentinels, so each read runs its own lookup.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return;
		}

		$found = [];

		foreach ( $rows as $row ) {
			$found[ (int) $row->object_id . ':' . (int) $row->language_id ] = (string) $row->slug;
		}

		foreach ( $object_ids as $pid ) {
			/** @var int|string $own Language id of the link in memory, 0 for none. */
			$own = array_column( (array) $this->cache->get_static( "translations_{$object_type}_{$pid}", 'perflocale_trans' ), 'language_id', 'object_id' )[ $pid ] ?? 0;

			// Only languages the SELECT asked for: a hidden one's missing row proves nothing.
			foreach ( $own ? array_intersect( [ $own, $this->router->get_current_language_id() ], $lang_ids ) : $lang_ids as $lid ) {
				// Must match SlugTranslationRepository::get_slug()'s read key ("slug_{type}_{id}_{lang}").
				$cache_key = "slug_{$object_type}_{$pid}_{$lid}";
				$this->cache->set_static( $cache_key, $found[ $pid . ':' . $lid ] ?? null, 'perflocale_slugs' );
			}
		}
	}

	/**
	 * Language ID => language, active languages only, without a query.
	 *
	 * @return array<int, object>
	 */
	private function active_by_id(): array {
		if ( self::$lang_id_map === null ) {
			self::$lang_id_map = [];

			foreach ( $this->router->get_active_languages() as $lang ) {
				self::$lang_id_map[ (int) ( $lang->id ?? 0 ) ] = $lang;
			}

			unset( self::$lang_id_map[0] );
		}

		return self::$lang_id_map;
	}

	/**
	 * Batch preload language slugs for all posts in a WP_Query result.
	 *
	 * Avoids N+1 queries on permalink lists; resolve_object_language() reads the result.
	 *
	 * @param array<int, \WP_Post> $posts Posts from WP_Query.
	 * @param \WP_Query            $query The query.
	 * @return array<int, \WP_Post> Unmodified posts.
	 */
	public function preload_object_languages( array $posts, \WP_Query $query ): array {
		if ( $posts === [] ) {
			return $posts;
		}

		// Only IDs not cached this request; sub-queries usually find them all primed and return here.
		$missing_ids = [];

		foreach ( $posts as $p ) {
			$pid = isset( $p->ID ) ? (int) $p->ID : 0;

			if ( $pid > 0 && ! isset( self::$object_language_cache[ 'post_' . $pid ] ) ) {
				$missing_ids[] = $pid;
			}
		}

		if ( $missing_ids === [] ) {
			return $posts;
		}

		// Hold the repository instance across sub-queries.
		if ( self::$lazy_group_repo === null ) {
			self::$lazy_group_repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		}

		$repo = self::$lazy_group_repo;

		$lang_map = $this->active_by_id();

		// Prime only the missing IDs.
		$repo->prime_translations( ObjectType::Post, $missing_ids );

		$current = $this->router->get_current_language();

		foreach ( $missing_ids as $pid ) {
			self::cap_cache( self::$object_language_cache );

			$lang  = null;
			$links = $repo->get_translations( $pid, ObjectType::Post );

			foreach ( $links as $link ) {
				if ( (int) ( $link->object_id ?? 0 ) === $pid ) {
					$lid  = (int) $link->language_id;
					$lang = $lang_map[ $lid ] ?? null;
					break;
				}
			}

			// Unmanaged posts get the visitor's current language, so resolve_object_language() can short-circuit.
			self::$object_language_cache[ 'post_' . $pid ] = $lang ?? $current;
		}

		return $posts;
	}

	/**
	 * Batch-prime term translations and languages, the term analog of preload_object_languages().
	 *
	 * The slug prime is only queued (queue_term_slug_prime()). Non-ID term shapes pass through untouched.
	 *
	 * @param array<int, mixed>|mixed $terms Terms from the query (shape varies by 'fields').
	 * @return array<int, mixed>|mixed Unmodified $terms.
	 */
	public function preload_term_languages( $terms ) {
		if ( ! is_array( $terms ) || $terms === [] ) {
			return $terms;
		}

		$missing = [];

		foreach ( $terms as $t ) {
			$tid = 0;

			if ( $t instanceof \WP_Term ) {
				$tid = (int) $t->term_id;
			} elseif ( is_int( $t ) || ( is_string( $t ) && Helper::is_ascii_digits( $t ) ) ) {
				$tid = (int) $t;
			} else {
				return $terms; // slugs/names/count shapes - nothing to prime.
			}

			if ( $tid > 0 && ! isset( self::$object_language_cache[ 'term_' . $tid ] ) ) {
				$missing[] = $tid;
			}
		}

		// Huge term lists take the per-term path rather than bloat the L1 maps. This 500 must equal
		// MAX_PENDING_TERM_SLUG_IDS.
		if ( $missing === [] || count( $missing ) > 500 ) {
			return $terms;
		}

		if ( self::$lazy_group_repo === null ) {
			self::$lazy_group_repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		}

		$repo = self::$lazy_group_repo;

		$lang_map = $this->active_by_id();

		$repo->prime_translations( ObjectType::Term, $missing );

		// Queued, not run: most term reads (WooCommerce product data, template parts) build no link. Gated like
		// SlugManager::preload_slugs() on is_admin(); admin term links resolve per key. Both gate reads are memoized.
		if ( ! is_admin()
			&& $this->url_config()['translate_slugs']
			&& $this->slug_manager->has_any_slugs() ) {
			$this->queue_term_slug_prime( $missing );
		}

		$current = $this->router->get_current_language();

		foreach ( $missing as $tid ) {
			self::cap_cache( self::$object_language_cache );

			$lang  = null;
			$links = $repo->get_translations( $tid, ObjectType::Term );

			foreach ( $links as $link ) {
				if ( (int) ( $link->object_id ?? 0 ) === $tid ) {
					$lid  = (int) $link->language_id;
					$lang = $lang_map[ $lid ] ?? null;
					break;
				}
			}

			self::$object_language_cache[ 'term_' . $tid ] = $lang ?? $current;
		}

		return $terms;
	}

	/**
	 * Queue term IDs for the current blog's deferred slug prime.
	 *
	 * A keyed set, so repeated IDs are stored once; passing MAX_PENDING_TERM_SLUG_IDS runs the queued prime first.
	 * IDs queued from inside that prime's SELECT are replaced, not kept, so the queue stays within the cap.
	 *
	 * @param array<int, int> $term_ids Term IDs, duplicates allowed.
	 * @return void
	 */
	private function queue_term_slug_prime( array $term_ids ): void {
		$blog_id = (int) get_current_blog_id();
		$queued  = self::$pending_term_slug_ids[ $blog_id ] ?? [];
		$fresh   = array_diff_key( array_fill_keys( $term_ids, true ), $queued );

		if ( $fresh === [] ) {
			return;
		}

		if ( count( $queued ) + count( $fresh ) > self::MAX_PENDING_TERM_SLUG_IDS ) {
			$this->prime_pending_term_slugs( $blog_id );
			$queued = [];
		}

		self::$pending_term_slug_ids[ $blog_id ] = $queued + $fresh;
	}

	/**
	 * Run the current blog's queued term slug prime when $term_id is queued.
	 *
	 * Called by SlugManager::get_slug() after its memo misses. A prime runs only on a non-empty queue and
	 * empties it, so a request never runs more of these SELECTs than queueing calls that added an ID.
	 *
	 * @param int $term_id ID of the term whose slug is about to be read.
	 * @return void
	 */
	private function flush_pending_term_slug_prime( int $term_id ): void {
		$blog_id = (int) get_current_blog_id();

		if ( isset( self::$pending_term_slug_ids[ $blog_id ][ $term_id ] ) ) {
			$this->prime_pending_term_slugs( $blog_id );
		}
	}

	/**
	 * Prime the slugs of every term queued for a blog, and empty its queue.
	 *
	 * Emptied before the query so nothing reached during the prime can run it again.
	 *
	 * @param int $blog_id Blog whose queue to run; must be the current blog.
	 * @return void
	 */
	private function prime_pending_term_slugs( int $blog_id ): void {
		$term_ids = array_keys( self::$pending_term_slug_ids[ $blog_id ] ?? [] );

		unset( self::$pending_term_slug_ids[ $blog_id ] );

		$this->prime_slug_translations_multilang( $term_ids, 'term' );
	}

	/**
	 * Check if a page is the static front page or a translation of it.
	 *
	 * By ID and translation group only, as core and the router identify it: a page sharing its slug is another page.
	 *
	 * @param int $post_id Page ID.
	 * @return bool
	 */
	private function is_front_page_translation( int $post_id ): bool {
		// Class-static memo: page_on_front and group membership are per blog and change with language CRUD.
		if ( isset( self::$front_page_translation_memo[ $post_id ] ) ) {
			return self::$front_page_translation_memo[ $post_id ];
		}

		$front_page_id = (int) get_option( 'page_on_front' );

		if ( $front_page_id === 0 || get_option( 'show_on_front' ) !== 'page' ) {
			self::$front_page_translation_memo[ $post_id ] = false;
			return false;
		}

		// Direct match - the page IS the front page.
		if ( $post_id === $front_page_id ) {
			self::$front_page_translation_memo[ $post_id ] = true;
			return true;
		}

		// Lazy prime of the front-page group: WooCommerce and block patterns build permalinks during `init`,
		// before the_posts and the nav-menu prime.
		if ( ! self::$front_page_translation_primed ) {
			self::$front_page_translation_primed = true;

			$repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
			$repo->prime_translations(
				\PerfLocale\Enum\ObjectType::Post,
				[ $front_page_id ]
			);
		}

		// Check translation group membership.
		$repo  = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		$links = $repo->get_translations( $front_page_id, \PerfLocale\Enum\ObjectType::Post );

		foreach ( $links as $link ) {
			if ( (int) $link->object_id === $post_id ) {
				self::$front_page_translation_memo[ $post_id ] = true;
				return true;
			}
		}

		self::$front_page_translation_memo[ $post_id ] = false;
		return false;
	}

	/**
	 * The active language an object's link gives it, else the current one.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type (post, term).
	 * @return object|null Language object.
	 */
	private function resolve_object_language( int $object_id, string $object_type ): ?object {
		$cache_key = $object_type . '_' . $object_id;

		// Check batch-preloaded cache first.
		if ( isset( self::$object_language_cache[ $cache_key ] ) ) {
			return self::$object_language_cache[ $cache_key ];
		}

		// Fallback: single lookup for objects outside a preloaded batch.
		$link = \PerfLocale\Plugin::get_instance()->group_repo()->find_link_for_object( $object_id, $object_type === 'post' ? ObjectType::Post : ObjectType::Term );

		// As the preloads: no URL is served in a language that is not active.
		$result = $this->active_by_id()[ (int) ( $link->language_id ?? 0 ) ] ?? $this->router->get_current_language();
		self::cap_cache( self::$object_language_cache );
		self::$object_language_cache[ $cache_key ] = $result;
		return $result;
	}

	/**
	 * Replace the slug segment in a URL with a translated slug.
	 *
	 * @param string $url The URL.
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type.
	 * @param string $translated_slug Translated slug.
	 * @return string URL with translated slug.
	 */
	private function replace_slug_in_url( string $url, int $object_id, string $object_type, string $translated_slug ): string {
		// Never replace a real slug with an empty one ('' means "no translation"), or /de/shop/ becomes /de//.
		if ( $translated_slug === '' ) {
			return $url;
		}

		$original_slug = null;

		if ( $object_type === 'post' ) {
			$post = get_post( $object_id );

			if ( $post && $post->post_name !== $translated_slug ) {
				$original_slug = $post->post_name;
			}
		} elseif ( $object_type === 'term' ) {
			$term = get_term( $object_id );

			if ( $term instanceof \WP_Term && $term->slug !== $translated_slug ) {
				$original_slug = $term->slug;
			}
		}

		if ( $original_slug === null ) {
			return $url;
		}

		// Replace by path segments to avoid substring collisions.
		// E.g., slug 'foo' in URL '/foobar/foo/' must only replace the exact segment.
		$parsed = wp_parse_url( $url );
		$path   = $parsed['path'] ?? '/';

		$segments = explode( '/', $path );
		$replaced = false;

		// Replace the LAST matching segment (the object's own slug, not ancestors).
		for ( $i = count( $segments ) - 1; $i >= 0; $i-- ) {
			if ( $segments[ $i ] === $original_slug ) {
				$segments[ $i ] = $translated_slug;
				$replaced       = true;
				break;
			}
		}

		if ( ! $replaced ) {
			return $url;
		}

		$new_path = implode( '/', $segments );

		// Reconstruct URL with replaced path.
		$scheme = isset( $parsed['scheme'] ) ? $parsed['scheme'] . '://' : '';
		$host   = $parsed['host'] ?? '';
		$port   = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';
		$query  = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';
		$frag   = isset( $parsed['fragment'] ) ? '#' . $parsed['fragment'] : '';

		return $scheme . $host . $port . $new_path . $query . $frag;
	}

	/**
	 * Get the current request URL.
	 *
	 * @return string
	 */
	private function get_current_url(): string {
		$scheme = is_ssl() ? 'https' : 'http';
		$host   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) );
		// esc_url_raw(), not sanitize_text_field(), which strips %XX octets from non-Latin paths.
		$uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );

		// Drop the query string and fragment: alternates need the canonical URL, and HreflangTags caches them
		// under a key without the query string, so one visitor's ?utm_ would be served to everyone.
		$qpos = strpos( $uri, '?' );
		if ( $qpos !== false ) {
			$uri = substr( $uri, 0, $qpos );
		}
		$fpos = strpos( $uri, '#' );
		if ( $fpos !== false ) {
			$uri = substr( $uri, 0, $fpos );
		}

		// Search results live in the query string: re-append `s` alone. Safe for the strip above: HreflangTags
		// skips is_search(), and og:url and schema are computed per request on a search page.
		if ( is_search() ) {
			$term = get_search_query( false );

			if ( $term !== '' ) {
				$uri .= '?s=' . rawurlencode( $term );

				// A scoped search (?post_type=product) is a different result set: keep the scope.
				$post_type = get_query_var( 'post_type' );

				if ( is_string( $post_type ) && $post_type !== '' ) {
					$uri .= '&post_type=' . rawurlencode( $post_type );
				}
			}
		}

		// Validate host against the site's actual domain to prevent host header injection.
		$expected_host = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( $host !== $expected_host ) {
			$host = $expected_host;
		}

		return $scheme . '://' . $host . $uri;
	}
}
