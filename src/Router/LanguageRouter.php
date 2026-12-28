<?php
/**
 * Language router - detects current language from the request.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Helper;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects the current language from the request and holds it in static properties.
 *
 * Runs on every front-end request: detection is an O(1) prefix map lookup at parse_request priority 1.
 */
final class LanguageRouter {

	/**
	 * Static asset file extensions that skip language detection.
	 *
	 * @var array<string, true>
	 */
	public const STATIC_EXTENSIONS = [
		'ico'         => true,
		'png'         => true,
		'jpg'         => true,
		'jpeg'        => true,
		'gif'         => true,
		'svg'         => true,
		'webp'        => true,
		'avif'        => true,
		'css'         => true,
		'js'          => true,
		'mjs'         => true,
		'woff'        => true,
		'woff2'       => true,
		'ttf'         => true,
		'eot'         => true,
		'map'         => true,
		'webmanifest' => true,
	];

	/**
	 * Bot / crawler user-agent detection pattern.
	 *
	 * Compound names (googlebot, gptbot, ...) are enumerated: `\bbot\b` misses a letter-bounded "bot",
	 * and a generic `\w*bot\b` would match names like "Abbot". Single source of truth for the three
	 * redirects and the cookie write. See docs-ai/11-code-rationale.md, "LanguageRouter: bot user agents".
	 *
	 * @hook perflocale/router/bot_ua_pattern Filter the bot detection regex.
	 */
	public const BOT_UA_PATTERN = '/\b(bot|crawl|spider|slurp|mediapartners|googlebot|bingbot|yandex|baidu|twitterbot|applebot|facebookexternalhit|linkedinbot|duckduckbot|gptbot|slackbot|discordbot|telegrambot|petalbot|ahrefsbot|semrushbot|pinterestbot|oai-searchbot|chatgpt-user|claudebot|claude-web|claude-user|claude-searchbot|anthropic-ai|perplexitybot|perplexity-user|ccbot|bytespider|amazonbot|meta-externalagent|meta-externalfetcher|duckassistbot|mistralai-user|cohere-ai|diffbot)\b/i';

	/**
	 * Test whether a user-agent string belongs to a known bot or crawler.
	 *
	 * @param string $ua Sanitized user-agent string.
	 * @return bool
	 */
	public static function is_bot_ua( string $ua ): bool {
		if ( $ua === '' ) {
			return false;
		}

		// Per-request memo keyed by UA: several call sites check the same UA.
		static $memo = [];

		if ( isset( $memo[ $ua ] ) ) {
			return $memo[ $ua ];
		}

		/** This filter is documented in self::BOT_UA_PATTERN. */
		$pattern = (string) apply_filters( 'perflocale/router/bot_ua_pattern', self::BOT_UA_PATTERN );

		$memo[ $ua ] = $pattern !== '' && preg_match( $pattern, $ua ) === 1;

		return $memo[ $ua ];
	}

	/**
	 * The folder the site lives in: '/shop', or '' at the root. The raw `home` option, home_url()'s own base: the
	 * filtered home_url() may already carry a language prefix.
	 *
	 * @return string
	 */
	public static function home_path(): string {
		return rtrim( '/' . trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' ), '/' );
	}

	/**
	 * A request path without the site's folder; a path outside the folder comes back as it is.
	 *
	 * Case-blind as WP::parse_request(), but cut at a slash (or the query) only: /shopping is not in /shop.
	 *
	 * @param string      $path Path with its leading slash, with or without a query.
	 * @param string|null $home home_path() kept by a caller that asks often.
	 * @return string
	 */
	public static function below_home( string $path, ?string $home = null ): string {
		$home ??= self::home_path();
		$rest = substr( $path, strlen( $home ) );

		if ( '' === $home || 0 !== stripos( $path, $home ) || ! in_array( $rest[0] ?? '/', [ '/', '?' ], true ) ) {
			return $path;
		}

		return str_starts_with( $rest, '/' ) ? $rest : '/' . $rest;
	}

	/**
	 * Whether a REST route answers in the page's language and currency, so its address names the language: the root on a page
	 * (WordPress and block scripts append their route to it) and the routes below, each with a test.
	 *
	 * Any other route stays as released: a payment webhook with a page's language reads the order with that language's price
	 * decimals, and the paid order stays unpaid until WooCommerce's hourly check. The root outside index.php too: a comment
	 * (wp-comments-post.php) prints no page, and cache plugins build the addresses they purge on it.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $route Route, as get_rest_url() passes it.
	 * @return bool
	 */
	public static function language_route( mixed $route ): bool {
		if ( '/' === $route ) {
			return ! \PerfLocale\Bootstrap::$rest && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && 'index.php' === self::front_script();
		}

		// The groups mark callbacks of a payment service.
		return is_string( $route ) && 1 === preg_match( '#^/?(?:wc/store|perflocale|(p)aypal/v1/shipping-callback|wc/v3/(p)aypal-standard/update-shipping)(?:[/?]|$)#i', $route, $m )
			&& ( ! isset( $m[1] ) || PaymentAddress::names_language() );
	}

	/**
	 * The current request rebuilt as an absolute URL on this site.
	 *
	 * Strips the home path off REQUEST_URI because home_url() adds it back; HTTP_HOST would make a redirect
	 * target an open redirect. See docs-ai/11-code-rationale.md, "LanguageRouter: current request URL".
	 *
	 * @return string Absolute URL of the current request.
	 */
	public static function current_request_url(): string {
		return home_url( self::below_home( (string) add_query_arg( [] ) ) );
	}

	/**
	 * The resolved current language object.
	 *
	 * @var object|null
	 */
	private static ?object $current_language = null;

	/**
	 * The default language object.
	 *
	 * @var object|null
	 */
	private static ?object $default_language = null;

	/**
	 * Whether detect_language() has already run (prevents double execution).
	 *
	 * @var bool
	 */
	private static bool $detection_finalized = false;

	/**
	 * How detect_language() chose the language: url, default, cookie, browser or edge_hint.
	 *
	 * @var string
	 */
	private static string $detection = '';

	/**
	 * Where the language came from: 'url' (a URL matcher), 'bare' (the default of a bare non-admin URL), '' (a fallback).
	 *
	 * @var string
	 */
	private static string $source = '';

	/**
	 * The default language nobody asked for (EndpointLanguage::assumed()): it prices a cart, a list drops no row for it.
	 * A copy of the row, so the same language set by code (with_language()) is not it.
	 *
	 * @var object|null
	 */
	private static ?object $assumed = null;

	/**
	 * Prefix → slug lookup cached inside detect_from_path().
	 *
	 * A class property so switch_blog and the language CRUD hooks can clear it (prefixes are per blog).
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $path_prefix_map = null;

	/**
	 * Settings instance.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Cache manager.
	 *
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Language repository (lazy loaded).
	 *
	 * @var LanguageRepository|null
	 */
	private ?LanguageRepository $repo = null;

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings Plugin settings.
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( Settings $settings, CacheManager $cache ) {
		$this->settings = $settings;
		$this->cache    = $cache;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Detect language on parse_request - strips the language prefix from
		// the URL and finalizes detection (cookie, action, etc.).
		add_action( 'parse_request', [ $this, 'detect_language' ], 1 );

		// The locale filter is registered exactly once by Bootstrap::init()
		// before detect_locale_early(). No conditional re-registration here.

		// Register the language query variable (filterable, see UrlConverter::query_var()).
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );

		// Flush rewrite rules if the flag is set (after activation or settings change).
		add_action( 'init', [ $this, 'maybe_flush_rules' ], 99 );

		// Every rule generation, not only ours, without the visitor's language. Class strings: loaded only when rules generate.
		add_filter( 'post_rewrite_rules', [ RuleGeneration::class, 'begin' ], PHP_INT_MIN );
		add_filter( 'pre_update_option_rewrite_rules', [ RuleGeneration::class, 'gate' ], PHP_INT_MAX );
		add_action( 'generate_rewrite_rules', [ RuleGeneration::class, 'root_rules' ], PHP_INT_MIN );

		// Before core's priority-10 check of a saved or deleted page against the base.
		add_action( 'wp_after_insert_post', [ RuleGeneration::class, 'assert_base' ], 9, 0 );
		add_action( 'after_delete_post', [ RuleGeneration::class, 'assert_base' ], 9, 0 );
		add_action( 'perflocale_rules_repair', [ RuleProof::class, 'verify' ] );

		// Browser-language redirect. Priority 9 + index in `redirect_priority_order`, so the owner's first
		// method runs first and stays clear of core's template_redirect hooks. Mirror in GeoRedirect.
		if ( (bool) $this->settings->get( 'redirect_browser_lang', false ) ) {
			$order    = $this->settings->get_redirect_priority_order();
			$idx      = array_search( 'browser', $order, true );
			$priority = $idx !== false ? 9 + (int) $idx : 10;
			add_action( 'template_redirect', [ $this, 'maybe_redirect_browser' ], $priority );
		}

		// Edge-hint redirect (X-PerfLocale-Lang header or perflocale_edge_lang cookie set by an edge worker).
		// Needs this setting and the global edge integration, which gates detect_from_edge_hint() itself.
		if (
			(bool) $this->settings->get( 'redirect_edge_hint_enabled', false )
			&& $this->settings->edge_integration_enabled()
		) {
			$order    = $this->settings->get_redirect_priority_order();
			$idx      = array_search( 'edge_hint', $order, true );
			$priority = $idx !== false ? 9 + (int) $idx : 11;
			add_action( 'template_redirect', [ $this, 'maybe_redirect_edge_hint' ], $priority );
		}

		// A redirect-marker landing serves as is (optional cleanup hop, clean pagination links: cold MarkerHop).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['perflocale_redirected'] ) || ! empty( $_GET['perflocale_fb'] ) ) {
			add_action( 'template_redirect', [ MarkerHop::class, 'run' ], 1 );
		}

		// Default prefix shown: 301 the bare `/` to `/{default_slug}/` (one canonical home).
		if (
			! $this->settings->hide_default_prefix()
			&& $this->settings->get_url_mode() === 'subdirectory'
		) {
			add_action( 'template_redirect', [ $this, 'maybe_redirect_default_to_prefix' ], 2 );
		} elseif (
			$this->settings->hide_default_prefix()
			&& $this->settings->get_url_mode() === 'subdirectory'
		) {
			// Default prefix hidden: 301 `/{default_slug}/` to `/` (core's redirect_canonical does this only
			// for a static front page). Home only: inner prefixed URLs carry a canonical tag, and stripping
			// them could serve a URL whose content lives in another language.
			add_action( 'template_redirect', [ $this, 'maybe_redirect_prefix_to_default' ], 2 );
		}

		// Locale prefix mode: 301 slug-form URLs (`/en/`), which the rules do not match, to the locale form (`/en-us/`).
		if (
			$this->settings->get_url_mode() === 'subdirectory'
			&& $this->settings->get_url_prefix_type() === 'locale'
		) {
			add_action( 'template_redirect', [ $this, 'maybe_canonicalise_prefix_form' ], 3 );
		}

		// Query mode: canonicalize ?lang= values that carry a RENAMED slug.
		if ( $this->settings->get_url_mode() === 'query' ) {
			add_action( 'template_redirect', [ $this, 'maybe_redirect_renamed_query_slug' ], 2 );
		}

		// Host-routed modes: every wp_safe_redirect() (core, WooCommerce, SEO plugins) to another
		// language's page must accept that language's host.
		if ( in_array( $this->settings->get_url_mode(), [ 'domain', 'subdomain' ], true ) ) {
			add_filter( 'allowed_redirect_hosts', [ $this, 'filter_allowed_redirect_hosts' ] );

			// Protected pages, comments and logout need the cookies of the page's host. Exactly these three: an address with a key
			// in it (password reset, privacy request) never follows the visitor's host.
			is_admin() || add_filter( 'site_url', static fn( $url, $path = '', $scheme = null, $blog_id = null ) => in_array( $path, [ 'wp-login.php?action=postpass', '/wp-comments-post.php', 'wp-login.php?action=logout' ], true ) ? RestHost::form( $url, $blog_id ) : $url, 10, 4 );

			// Script modules too. Last: a module a CDN filter moved is no longer on the home host and stays.
			add_filter( 'script_module_loader_src', [ RestHost::class, 'script_module_src' ], PHP_INT_MAX );
		}

		// Language add/rename/delete mid-request (WP-CLI, REST, AJAX) must not route with a stale slug map.
		$reset_data_caches = [ self::class, 'reset_data_caches' ];

		add_action( 'perflocale/language/added', $reset_data_caches );
		add_action( 'perflocale/language/updated', $reset_data_caches );
		add_action( 'perflocale/language/slug_renamed', $reset_data_caches );
		add_action( 'perflocale/language/deleted', $reset_data_caches );

		// Reset static state only when the blog really changes: plugins call switch_to_blog() with the SAME
		// id, and a reset then wipes the detected language for the rest of the request.
		if ( is_multisite() ) {
			// Three args: the third ('switch' or 'restore') tells a switch from its return leg.
			add_action( 'switch_blog', [ self::class, 'maybe_reset_on_switch' ], 10, 3 );
		}
	}

	/**
	 * 301-redirect slug-form language URLs (`/en/`) to their locale form (`/en-us/`).
	 *
	 * @return void
	 */
	public function maybe_canonicalise_prefix_form(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		// Bail on the home path before any lookup: this runs on every front-end request in locale mode.
		// Use esc_url_raw(): sanitize_text_field() strips %XX and corrupts non-ASCII slugs.
		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$qs_pos      = strpos( $request_uri, '?' );
		$path        = $qs_pos !== false ? substr( $request_uri, 0, $qs_pos ) : $request_uri;
		$query       = $qs_pos !== false ? substr( $request_uri, $qs_pos ) : '';

		if ( trim( $path, '/' ) === '' ) {
			return;
		}

		$slug_map = $this->get_language_slug_map();

		if ( empty( $slug_map ) ) {
			return;
		}

		$relative = self::below_home( $path );

		$trimmed = trim( $relative, '/' );

		if ( $trimmed === '' ) {
			return;
		}

		$slash     = strpos( $trimmed, '/' );
		$first_seg = $slash !== false ? substr( $trimmed, 0, $slash ) : $trimmed;
		$rest      = $slash !== false ? substr( $trimmed, $slash ) : '';

		// A known slug whose configured prefix differs (locale form); "fr" with prefix "fr" needs nothing.
		if ( ! isset( $slug_map[ $first_seg ] ) ) {
			return;
		}

		$lang    = $slug_map[ $first_seg ];
		$correct = $this->settings->get_url_prefix( $lang );

		if ( $correct === '' || $correct === $first_seg ) {
			return;
		}

		$home_base = rtrim( (string) get_option( 'home' ), '/' );
		$target    = $home_base . '/' . $correct . $rest . $query;

		Redirect\Sender::to( $target, 301, 'prefix_form' );
	}

	/**
	 * 301-redirect bare URLs to the default-language prefix when that prefix is shown.
	 *
	 * Registered only in subdirectory mode with hide_default_prefix off.
	 *
	 * @return void
	 */
	public function maybe_redirect_default_to_prefix(): void {
		// Front end only.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		// Never redirect requests that carry a body - 301 would drop
		// POST/PUT/DELETE payloads.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		/**
		 * Programmatic opt-out: return false to let both `/` and `/{default_slug}/` resolve.
		 *
		 * @hook perflocale/redirect_default_to_prefix
		 * @param bool $enabled Default true.
		 */
		if ( ! (bool) apply_filters( 'perflocale/redirect_default_to_prefix', true ) ) {
			return;
		}

		$slug_map = $this->get_language_slug_map();

		if ( empty( $slug_map ) ) {
			return;
		}

		$this->load_default_language();

		if ( self::$default_language === null ) {
			return;
		}

		// Default language only: another language chosen by cookie, browser or edge hint is
		// maybe_redirect_browser()'s job.
		if ( ! $this->is_default_language() ) {
			return;
		}

		// Keep the query string verbatim. Use esc_url_raw() to keep %XX bytes (see maybe_canonicalise_prefix_form()).
		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$qs_pos      = strpos( $request_uri, '?' );
		$path        = $qs_pos !== false ? substr( $request_uri, 0, $qs_pos ) : $request_uri;
		$query       = $qs_pos !== false ? substr( $request_uri, $qs_pos ) : '';

		if ( $path === '' ) {
			$path = '/';
		}

		$relative = self::below_home( $path );

		// Extract the first path segment to check against active-language
		// prefixes. `/en/contact/` → `en`, `/` → ``, `/contact/` → `contact`.
		$trimmed = trim( $relative, '/' );

		if ( $trimmed !== '' ) {
			$slash     = strpos( $trimmed, '/' );
			$first_seg = $slash !== false ? substr( $trimmed, 0, $slash ) : $trimmed;

			foreach ( $slug_map as $slug => $lang ) {
				if ( $first_seg === $slug ) {
					return; // Already carries a language slug prefix.
				}

				$locale_prefix = strtolower( str_replace( '_', '-', (string) ( $lang->locale ?? '' ) ) );

				if ( $locale_prefix !== '' && $first_seg === $locale_prefix ) {
					return; // Already carries a locale-style prefix.
				}
			}
		}

		// Custom excluded paths (e.g. `/api/`); the matcher is shared with UrlConverter.
		if ( Helper::path_matches_excluded( $relative, (array) $this->settings->get_excluded_paths() ) ) {
			return;
		}

		// Build the prefixed target. `get_url_prefix()` returns the slug or
		// locale-style prefix per the site's `url_prefix_type` setting.
		$prefix = $this->settings->get_url_prefix( self::$default_language );

		if ( $prefix === '' ) {
			return;
		}

		// Compose absolute URL from the raw `home` option so we bypass our
		// own `home_url` filter (which would double-prefix).
		$home_base = rtrim( (string) get_option( 'home' ), '/' );

		if ( $home_base === '' ) {
			return;
		}

		$target = $home_base . '/' . $prefix . $relative . $query;

		Redirect\Sender::to( $target, 301, 'default_to_prefix' );
	}

	/**
	 * 301-redirect the bare default-prefix home (`/{default_slug}/`) to `/` when the default prefix is hidden.
	 *
	 * Home only: an inner `/{default_slug}/foo/` has its canonical tag, and stripping it could serve a slug
	 * whose content lives in another language.
	 *
	 * @return void
	 */
	public function maybe_redirect_prefix_to_default(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		// GET/HEAD only - never 301 a request that carries a body.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		/**
		 * Programmatic opt-out: return false to let both `/` and the bare `/{default_slug}/` home resolve.
		 *
		 * @hook perflocale/redirect_prefix_to_default
		 * @param bool $enabled Default true.
		 */
		if ( ! (bool) apply_filters( 'perflocale/redirect_prefix_to_default', true ) ) {
			return;
		}

		$this->load_default_language();

		if ( self::$default_language === null ) {
			return;
		}

		$default_slug = (string) ( self::$default_language->slug ?? '' );

		if ( $default_slug === '' ) {
			return;
		}

		// Use esc_url_raw() to keep %XX bytes (see maybe_canonicalise_prefix_form()).
		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$qs_pos      = strpos( $request_uri, '?' );
		$path        = $qs_pos !== false ? substr( $request_uri, 0, $qs_pos ) : $request_uri;
		$query       = $qs_pos !== false ? substr( $request_uri, $qs_pos ) : '';

		if ( $path === '' ) {
			$path = '/';
		}

		$relative = self::below_home( $path );

		// Home only: EXACTLY the default slug (`/en/`) or, in locale mode, its canonical locale form
		// (`/en-us/`); otherwise that twin stays an un-redirected duplicate of `/`.
		$default_prefix = $this->settings->get_url_prefix( self::$default_language );
		$trimmed        = trim( $relative, '/' );

		if ( $trimmed !== $default_slug && ( $default_prefix === '' || $trimmed !== $default_prefix ) ) {
			return;
		}

		$home_base = rtrim( (string) get_option( 'home' ), '/' );
		$target    = ( $home_base === '' ? '' : $home_base ) . '/' . $query;

		Redirect\Sender::to( $target, 301, 'prefix_to_default' );
	}

	/**
	 * Detect the current language from the request.
	 *
	 * Always runs URL detection to strip the prefix from $wp->request. When detect_locale_early()
	 * already resolved the language, it only finalises (cookie + action).
	 *
	 * @param \WP $wp WordPress environment instance.
	 * @return void
	 */
	public function detect_language( \WP $wp ): void {
		// Prevent double execution (e.g., hook re-entry).
		if ( self::$detection_finalized ) {
			return;
		}

		// Skip processing for static asset requests (favicon, images, etc.)
		// to avoid unnecessary DB queries on non-HTML responses.
		$request = $wp->request ?? '';

		$ext = strtolower( pathinfo( $request, PATHINFO_EXTENSION ) );

		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedIf -- Fast path for static assets.
		if ( $request !== '' && isset( self::STATIC_EXTENSIONS[ $ext ] ) ) {
			self::$detection_finalized = true;
			return;
		}

		self::$detection_finalized = true;

		$slug_map = $this->get_language_slug_map();

		if ( empty( $slug_map ) ) {
			return;
		}

		$this->load_default_language();

		$already_detected = self::$current_language !== null;

		// Always run URL detection: it strips the language prefix from
		// $wp->request so WordPress resolves the correct page/post.
		$url_slug         = $this->detect_from_url( $wp, $slug_map );
		$detected_slug    = $url_slug;
		$detection_method = $url_slug !== null ? 'url' : 'default';

		// A REST call whose address names no language is not a visit and keeps the cookie. Read from the early detection:
		// core has already cut our prefix off $wp->request, and a hidden default prefix also answers 'url' here.
		$is_visit = empty( $wp->query_vars['rest_route'] ) || 'url' === self::$source;

		// If language was already resolved by detect_locale_early(),
		// just set the cookie and fire the action.
		if ( $already_detected ) {
			self::$detection = $detection_method;

			if ( $is_visit ) {
				$this->set_language_cookie( self::$current_language->slug );
			}

			/** @hook perflocale/language/detected Fires after the current language is detected. */
			do_action( 'perflocale/language/detected', self::$current_language->slug, $detection_method );

			return;
		}

		// URL didn't match - try other detection methods.
		if ( $detected_slug === null ) {
			$detection_order = $this->settings->get_detection_order();

			foreach ( $detection_order as $method ) {
				switch ( $method ) {
					case 'url':
						// Already handled above.
						break;

					case 'cookie':
						$detected_slug = $this->detect_from_cookie( $slug_map );
						if ( $detected_slug !== null ) {
							$detection_method = 'cookie';
						}
						break;

					case 'browser':
						$detected_slug = $this->detect_from_browser( $slug_map );
						if ( $detected_slug !== null ) {
							$detection_method = 'browser';
						}
						break;

					case 'edge_hint':
						$detected_slug = $this->detect_from_edge_hint( $slug_map );
						if ( $detected_slug !== null ) {
							$detection_method = 'edge_hint';
						}
						break;

					case 'default':
						break;
				}

				if ( $detected_slug !== null ) {
					break;
				}
			}
		}

		// Final fallback: default language.
		if ( $detected_slug === null && self::$default_language !== null ) {
			$detected_slug    = self::$default_language->slug;
			$detection_method = 'default';
		}

		if ( $detected_slug !== null && isset( $slug_map[ $detected_slug ] ) ) {
			self::$current_language = $slug_map[ $detected_slug ];
			self::$detection        = $detection_method;
			self::$source           = 'url' === $detection_method ? 'url' : '';

			// A visitor-specific source (cookie, Accept-Language, edge hint) varies the body at a shared URL, so a
			// URL-keyed page cache must not store it. URL-detected requests stay cacheable.
			if (
				in_array( $detection_method, [ 'cookie', 'browser', 'edge_hint' ], true )
				&& ! is_admin()
				&& ! headers_sent()
			) {
				Redirect\CacheHeaders::require_no_store();
			}

			if ( $is_visit ) {
				$this->set_language_cookie( $detected_slug );
			}

			/** @hook perflocale/language/detected Fires after the current language is detected. */
			do_action( 'perflocale/language/detected', $detected_slug, $detection_method );
		}
	}

	/**
	 * Whether the current request path matches a configured excluded path.
	 *
	 * Same site-relative path and Helper::path_matches_excluded() as routing, the canonical redirect and
	 * the CDN tags; the edge worker (assets/js/edge-helper.js) keeps its own prefix match. URL-derived,
	 * so callers may bail on it before the no-store point and keep excluded pages cacheable.
	 *
	 * @return bool
	 */
	public function is_excluded_request_path(): bool {
		$excluded_paths = (array) $this->settings->get_excluded_paths();

		if ( $excluded_paths === [] ) {
			return false;
		}

		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$qs_pos      = strpos( $request_uri, '?' );
		$path        = $qs_pos !== false ? substr( $request_uri, 0, $qs_pos ) : $request_uri;

		if ( $path === '' ) {
			$path = '/';
		}

		return Helper::path_matches_excluded( self::below_home( $path ), $excluded_paths );
	}

	/**
	 * Whether the language cookie can never be written on this site.
	 *
	 * True in cookieless mode while nothing hooks `perflocale/language_cookie/enabled` (set_language_cookie()'s
	 * test). The first-visit redirects then stay off: without the cookie they would redirect the same visitor
	 * on every default-language page. Config-derived, so callers ask it above the no-store point.
	 *
	 * @return bool
	 */
	public function language_cookie_never_written(): bool {
		return (bool) $this->settings->get( 'disable_language_cookie', false )
			&& ! has_filter( 'perflocale/language_cookie/enabled' );
	}

	/**
	 * Redirect first-time visitors to their browser-preferred language.
	 *
	 * Runs on template_redirect for a first-time, non-bot visitor on a default-language page whose
	 * browser prefers another active language.
	 *
	 * @return void
	 */
	public function maybe_redirect_browser(): void {
		// Only on frontend page requests.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) || defined( 'WP_CLI' ) ) {
			return;
		}

		// Body-preserving methods only - 302 drops POST/PUT/DELETE/PATCH payloads.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		// Never hijack feeds, robots.txt, favicon or trackbacks: cookieless feed pollers would flip a feed's
		// language. URL-derived, so it stays above the no-store point to keep them cacheable.
		if ( is_feed() || is_trackback() || is_robots() || is_favicon() ) {
			return;
		}

		if ( ! $this->settings->get( 'redirect_browser_lang' ) ) {
			return;
		}

		// No redirect when the cookie can never be written: it would repeat on every default-language page.
		// Config-derived, so it stays above the no-store point.
		if ( $this->language_cookie_never_written() ) {
			return;
		}

		// Excluded paths are not redirected either. URL-derived, so it stays above the no-store point.
		if ( $this->is_excluded_request_path() ) {
			return;
		}

		// First-time, non-bot visitor on a default-language page, no earlier verdict; that answer is made no-store.
		require_once __DIR__ . '/Redirect/FirstVisit.php';

		if ( ! Redirect\FirstVisit::steerable( $this ) ) {
			return;
		}

		/**
		 * Consent gate: consent plugins return false to suppress the redirect until consent is given.
		 *
		 * @hook perflocale/privacy/consent_given
		 * @param bool $granted Default true.
		 */
		if ( ! (bool) apply_filters( 'perflocale/privacy/consent_given', true ) ) {
			return;
		}

		// Redirect fuse: `?perflocale_redirected=1` stops a second redirect when the browser drops the
		// cookie (privacy browsers), so it cannot loop.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['perflocale_redirected'] ) ) {
			return;
		}

		// Check what the browser prefers; a matched tag is this request's verdict, no match leaves it to the next rule.
		$slug_map     = $this->get_language_slug_map();
		$browser_slug = $this->detect_from_browser( $slug_map );

		$default_slug = self::$default_language ? self::$default_language->slug : '';

		if ( $browser_slug !== null ) {
			Redirect\FirstVisit::decide();
		}

		if ( $browser_slug === null || $browser_slug === $default_slug ) {
			// Browser prefers the default language or no match - set cookie and stay.
			if ( $default_slug !== '' ) {
				$this->set_language_cookie( $default_slug );
			}
			return;
		}

		// Build the redirect URL for the detected language.
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return;
		}

		/** @var UrlConverter $converter */
		$converter = $plugin->get( 'url_converter' );

		// Home-path-aware: a bare home_url( add_query_arg( [] ) ) doubles the
		// prefix of a subfolder install. See current_request_url().
		$current_url  = self::current_request_url();
		$redirect_url = $converter->convert( Redirect\FirstVisit::unpaged( $current_url ), $browser_slug );

		if ( $redirect_url === '' || $redirect_url === $current_url ) {
			return;
		}

		// No redirect to a singular landing that would 404 or bounce back. The default-language cookie
		// detect_language() set on this request still marks the visitor as returning.
		if ( ! $this->first_visit_landing_serves( $browser_slug ) ) {
			return;
		}

		// Sentinel so a cookie-blocked browser is not redirected again on its next request. The sender sets the
		// cookie after a successful send.
		$redirect_url = add_query_arg( 'perflocale_redirected', '1', $redirect_url );

		Redirect\Sender::to( $redirect_url, 302, 'browser', [ 'cookie' => $browser_slug ] );
	}

	/**
	 * Redirect first-time visitors based on an edge-decided language hint.
	 *
	 * An edge worker (Cloudflare, Vercel, Netlify) sends the slug in the `X-PerfLocale-Lang` header or the
	 * `perflocale_edge_lang` cookie (names filterable). Same gating as maybe_redirect_browser().
	 *
	 * @return void
	 */
	public function maybe_redirect_edge_hint(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) || defined( 'WP_CLI' ) ) {
			return;
		}

		// Body-preserving methods only.
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		// Never 302 a feed / robots.txt / favicon / trackback to another
		// language (see maybe_redirect_browser()).
		if ( is_feed() || is_trackback() || is_robots() || is_favicon() ) {
			return;
		}

		// Setting and global edge gate, checked here too to bail before the slug map and bot regex.
		if (
			! (bool) $this->settings->get( 'redirect_edge_hint_enabled' )
			|| ! $this->settings->edge_integration_enabled()
		) {
			return;
		}

		// No automatic redirect when the language cookie can never be
		// written (see maybe_redirect_browser()).
		if ( $this->language_cookie_never_written() ) {
			return;
		}

		// Excluded paths never auto-redirect (see maybe_redirect_browser()).
		if ( $this->is_excluded_request_path() ) {
			return;
		}

		// Same gate as maybe_redirect_browser(), so the steerable entry answer is no-store here too.
		require_once __DIR__ . '/Redirect/FirstVisit.php';

		if ( ! Redirect\FirstVisit::steerable( $this ) ) {
			return;
		}

		// Same consent gate as maybe_redirect_browser().
		if ( ! (bool) apply_filters( 'perflocale/privacy/consent_given', true ) ) {
			return;
		}

		// Loop fuse.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['perflocale_redirected'] ) ) {
			return;
		}

		// Reuse detect_from_edge_hint() so header/cookie names and filters match the detection flow.
		$slug_map  = $this->get_language_slug_map();
		$edge_slug = $this->detect_from_edge_hint( $slug_map );

		$default_slug = self::$default_language ? self::$default_language->slug : '';

		if ( $edge_slug !== null ) {
			Redirect\FirstVisit::decide();
		}

		if ( $edge_slug === null || $edge_slug === $default_slug ) {
			// Edge has nothing for us, or chose the default - set cookie and stay.
			if ( $default_slug !== '' ) {
				$this->set_language_cookie( $default_slug );
			}
			return;
		}

		// Build the redirect target.
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return;
		}

		/** @var UrlConverter $converter */
		$converter = $plugin->get( 'url_converter' );

		// Home-path-aware: a bare home_url( add_query_arg( [] ) ) doubles the
		// prefix of a subfolder install. See current_request_url().
		$current_url  = self::current_request_url();
		$redirect_url = $converter->convert( Redirect\FirstVisit::unpaged( $current_url ), $edge_slug );

		if ( $redirect_url === '' || $redirect_url === $current_url ) {
			return;
		}

		// No redirect, and no target-language cookie, to a singular landing
		// that would answer 404 or send the visitor back (see
		// maybe_redirect_browser()).
		if ( ! $this->first_visit_landing_serves( $edge_slug ) ) {
			return;
		}

		// Sentinel against a re-fire on cookie-blocked browsers; the sender sets the cookie after the send.
		$redirect_url = add_query_arg( 'perflocale_redirected', '1', $redirect_url );

		Redirect\Sender::to( $redirect_url, 302, 'edge_hint', [ 'cookie' => $edge_slug ] );
	}

	/**
	 * Whether a first-visit redirect to this language lands on content.
	 *
	 * On a singular post the landing applies the missing-translation rules (404 or back to the default);
	 * PostQueryFilter::serves_in_language() decides. Asked only right before a redirect, so a visitor who
	 * gets none also gets no target-language cookie.
	 *
	 * @param string $slug Language slug the visitor would be redirected to.
	 * @return bool
	 */
	public function first_visit_landing_serves( string $slug ): bool {
		if ( ! is_singular() ) {
			return true;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post ) {
			return true;
		}

		$language = $this->get_language_slug_map()[ $slug ] ?? null;
		$plugin   = \PerfLocale\Plugin::get_instance();

		if ( ! is_object( $language ) || ! $plugin->has( 'post_query_filter' ) ) {
			return true;
		}

		$filter = $plugin->get( 'post_query_filter' );

		if ( ! $filter instanceof \PerfLocale\Translation\PostQueryFilter ) {
			return true;
		}

		return $filter->serves_in_language( $post, $language );
	}

	/**
	 * Add every language's host to the hosts wp_safe_redirect() accepts.
	 *
	 * Also adds the site's own host from `home`: on a language host home_url() can carry that language's
	 * host, so core's own entry may not be the default host. Only hosts this site routes are added.
	 *
	 * @param mixed $hosts Allowed host names.
	 * @return mixed The list with the language hosts added; a non-array is returned unchanged.
	 */
	public function filter_allowed_redirect_hosts( $hosts ) {
		if ( ! is_array( $hosts ) ) {
			return $hosts;
		}

		require_once __DIR__ . '/RedirectHosts.php';

		return array_values( array_unique( array_merge( $hosts, RedirectHosts::of( $this->get_language_slug_map(), $this, $this->settings ) ) ) );
	}

	/**
	 * Detect the current language from the URL before init.
	 *
	 * Runs at plugin load (Bootstrap::init()) so the locale filter is right before plugins load their text
	 * domains at init. Sets only self::$current_language; prefix stripping happens in detect_language().
	 *
	 * @return void
	 */
	public function detect_locale_early(): void {
		if ( self::$current_language !== null ) {
			return;
		}

		// Admin pages (non-AJAX) and CLI use the WordPress default locale
		// until parse_request sets the language from query vars or cookies.
		if ( ( is_admin() && ! wp_doing_ajax() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		// Tables may be missing (another table prefix, e.g. the Plugin Check sandbox, or before install).
		if ( ! \PerfLocale\Database\Schema::tables_exist() ) {
			return;
		}

		$slug_map = $this->get_language_slug_map();

		if ( empty( $slug_map ) ) {
			return;
		}

		$this->load_default_language();

		$url_mode = $this->settings->get_url_mode();
		$slug     = null;
		// WP-Cron has no visitor: the URL, host and cookie of a wp-cron.php request do not pick its jobs' language.
		$visitor = ! wp_doing_cron();

		// admin-ajax (the only admin request here): its query var, which UrlConverter::filter_admin_url() appends.
		if ( $visitor && is_admin() ) {
			require_once __DIR__ . '/EndpointLanguage.php';
			EndpointLanguage::repair_ajax_query();
			$slug = $this->detect_from_query_param( $slug_map );
		}

		$asked = null !== $slug;

		if ( $visitor ) {
			// Path mode parses REQUEST_URI directly: $wp is not available yet.
			$slug ??= match ( $url_mode ) {
				'subdomain' => $this->detect_from_subdomain( $slug_map ),
				'domain'    => $this->detect_from_domain(),
				'query'     => $this->detect_from_query_param( $slug_map ),
				default     => $this->detect_slug_from_request_uri( $slug_map ),
			};
		}

		self::$source = null === $slug ? '' : 'url';

		if ( $slug === null && $visitor ) {
			$slug = $this->detect_store_api_cookie_language( $slug_map, $url_mode );
		}

		// No prefix: the bare host is the default in subdomain/domain mode; in subdirectory mode an un-prefixed path is
		// the default when the default prefix is hidden, or when the entry script never reaches WP::main() (no loop runs).
		// The entry rule is cold. Only a hidden-prefix or query-mode clean URL names the default; an unknown host does not.
		if ( $slug === null && self::$default_language !== null ) {
			$bare = 'query' === $url_mode || ( 'subdirectory' === $url_mode && $this->settings->hide_default_prefix() );

			if ( $bare || 'subdirectory' !== $url_mode
				|| ( 'index.php' !== self::front_script() && ( require_once __DIR__ . '/EndpointLanguage.php' ) && EndpointLanguage::default_entry() ) ) {
				$slug         = self::$default_language->slug;
				self::$source = $bare && $visitor && ! is_admin() ? 'bare' : '';
			}
		}

		if ( $slug !== null && isset( $slug_map[ $slug ] ) ) {
			$named                  = $slug_map[ $slug ];
			self::$current_language = $named;

			if ( ! $asked && 'index.php' !== self::front_script() && $this->is_default_language() && ( require_once __DIR__ . '/EndpointLanguage.php' ) && EndpointLanguage::assumed( $this->settings ) ) {
				self::$assumed          = clone $named;
				self::$current_language = self::$assumed;
			}
		}
	}

	/**
	 * Language of a WooCommerce Store API request whose URL carries none.
	 *
	 * The block cart and checkout use the unprefixed /wp-json/wc/store/ base, so the language cookie decides;
	 * a non-default cookie marks a GET/HEAD uncacheable. Below an install path core parses the request on the
	 * plain home URL, or it would not find the REST route. See docs-ai/11-code-rationale.md, "LanguageRouter: Store API cookie language".
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @param string                $url_mode Configured URL mode.
	 * @return string|null Cookie language slug, or null when the branch does not apply.
	 */
	private function detect_store_api_cookie_language( array $slug_map, string $url_mode ): ?string {
		// A Store API response on this request may follow the cookie. The
		// callback runs only when a REST response is served and checks the route
		// there, so a page view pays for the registration alone.
		add_filter( 'rest_pre_serve_request', [ StoreApiNoStore::class, 'vary_store_api_response_on_cookie' ], 20, 3 );

		if ( ! isset( $_COOKIE['perflocale_lang'] ) ) {
			return null;
		}

		$uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, never output.

		// phpcs:ignore WordPress.Security.NonceVerification -- Presence only; the route core resolves, read as core reads it.
		$routed = isset( $_POST['rest_route'] ) || isset( $_GET['rest_route'] );

		// An explicit rest_route decides before any path (core's order). Else a cheap case-blind test of the query-stripped
		// path (decoded: it holds every raw match), then the cold classes judge the path as core's request parsing does.
		if ( ( ! $routed && ( ! is_string( $uri ) || false === stripos( urldecode( explode( '?', $uri, 2 )[0] ), 'wc/store/' ) ) ) || ! StoreApiNoStore::store_request( $routed ? '' : CorePath::request_path() ) ) {
			return null;
		}

		$cookie_slug = sanitize_key( wp_unslash( (string) $_COOKIE['perflocale_lang'] ) );

		if ( isset( $slug_map[ $cookie_slug ] ) ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

			if ( ( 'GET' === $method || 'HEAD' === $method ) && ! $this->slug_is_default( $cookie_slug ) ) {
				StoreApiNoStore::mark();
			}

			if ( 'subdirectory' === $url_mode ) {
				StoreApiNoStore::parse_on_plain_home();
			}

			return $cookie_slug;
		}

		return null;
	}

	/**
	 * Detect language slug from REQUEST_URI path prefix.
	 *
	 * Early detection before parse_request; reads the request, never modifies it.
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null Detected language slug or null.
	 */
	private function detect_slug_from_request_uri( array $slug_map ): ?string {
		// esc_url_raw preserves percent-encoded bytes - wp_parse_url() needs
		// the original form to extract a structurally-correct path component.
		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) );
		// PATHINFO permalinks: as WP::parse_request(), a non-empty PATH_INFO is the path ('/index.php/ja/' names ja).
		$path = empty( $_SERVER['PATH_INFO'] ) ? wp_parse_url( $request_uri, PHP_URL_PATH ) : CorePath::request_path();

		if ( ! is_string( $path ) ) {
			return null;
		}

		// CorePath's answer (PATH_INFO) has no leading slash and no folder: unchanged here.
		// The filtered home URL (our own prefix is not on it yet): core routes by it, another plugin's folder included.
		$path = self::below_home( $path, rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) );
		$path = ltrim( $path, '/' );

		if ( $path === '' ) {
			return null;
		}

		// Extract the first path segment.
		$first_seg = explode( '/', $path, 2 )[0];

		// Direct slug match; decode only for the lookup (see detect_from_path()).
		if ( ! isset( $slug_map[ $first_seg ] ) && strpos( $first_seg, '%' ) !== false ) {
			$decoded_first = rawurldecode( $first_seg );

			if ( isset( $slug_map[ $decoded_first ] ) ) {
				$first_seg = $decoded_first;
			}
		}

		if ( isset( $slug_map[ $first_seg ] ) ) {
			return $first_seg;
		}

		// Locale-based prefix match (e.g., 'fr-fr' for slug 'fr').
		foreach ( $slug_map as $slug => $lang ) {
			$locale_prefix = strtolower( str_replace( '_', '-', $lang->locale ) );

			if ( $first_seg === $locale_prefix || rawurldecode( $first_seg ) === $locale_prefix ) {
				return $slug;
			}
		}

		return null;
	}

	/**
	 * Detect language from the URL prefix.
	 *
	 * Strips a found path prefix from $wp->request so WordPress resolves the right content.
	 *
	 * @param \WP                   $wp WordPress environment.
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null Detected language slug or null.
	 */
	private function detect_from_url( \WP $wp, array $slug_map ): ?string {
		$url_mode = $this->settings->get_url_mode();

		if ( $url_mode === 'subdomain' ) {
			return $this->detect_from_subdomain( $slug_map );
		}

		if ( $url_mode === 'domain' ) {
			return $this->detect_from_domain();
		}

		if ( $url_mode === 'query' ) {
			return $this->detect_from_query_param( $slug_map );
		}

		return $this->detect_from_path( $wp, $slug_map );
	}

	/**
	 * Build the URL-prefix → language-slug lookup used by every URL mode.
	 *
	 * Reads both the slug and the locale form, so a Prefix Format change never 404s old links. Two passes:
	 * every own slug first, then aliases only into free keys (a slug is UNIQUE, an alias must never shadow it).
	 *
	 * @param array<string, object> $slug_map Active language slug map.
	 * @return array<string, string> Prefix (slug or locale form) → language slug.
	 */
	private function prefix_map( array $slug_map ): array {
		if ( self::$path_prefix_map !== null ) {
			return self::$path_prefix_map;
		}

		self::$path_prefix_map = [];

		foreach ( $slug_map as $slug => $lang ) {
			self::$path_prefix_map[ $slug ] = $slug;
		}

		foreach ( $slug_map as $slug => $lang ) {
			$locale_prefix = strtolower( str_replace( '_', '-', $lang->locale ) );

			if ( $locale_prefix !== $slug && ! isset( self::$path_prefix_map[ $locale_prefix ] ) ) {
				self::$path_prefix_map[ $locale_prefix ] = $slug;
			}
		}

		return self::$path_prefix_map;
	}

	/**
	 * Language slug that a subdirectory-mode path segment addresses.
	 *
	 * Looks the segment up in the prefix map detect_from_path() routes by,
	 * as given and then percent-decoded, as detect_from_path() does.
	 *
	 * @internal Used by UrlConverter to recognise a language root URL, and by
	 *           SlugRedirector to keep a served prefix from being redirected.
	 *
	 * @param string $segment One path segment after the home path, without slashes.
	 * @return string|null Language slug, or null when no active language uses the segment.
	 */
	public function slug_for_path_prefix( string $segment ): ?string {
		if ( $segment === '' ) {
			return null;
		}

		$prefix_map = $this->prefix_map( $this->get_language_slug_map() );

		if ( isset( $prefix_map[ $segment ] ) ) {
			return $prefix_map[ $segment ];
		}

		if ( str_contains( $segment, '%' ) ) {
			$decoded = rawurldecode( $segment );

			if ( isset( $prefix_map[ $decoded ] ) ) {
				return $prefix_map[ $decoded ];
			}
		}

		return null;
	}

	/**
	 * Detect language from the `lang` query parameter (query URL mode).
	 *
	 * The raw value is only matched against the prefix map, never output. The name comes from
	 * UrlConverter::query_var(), as for the writer.
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null Detected language slug or null.
	 */
	/**
	 * Read the language query parameter without destroying a legal prefix.
	 *
	 * Settings writes prefixes sanitize_key() would mangle (`?lang=sr-rs@latin`), and changing the writer
	 * would change live URLs: the raw value counts only when it is a known key, used solely as an array key.
	 *
	 * @param string              $raw        Unslashed query value.
	 * @param array<string, mixed> $prefix_map Known prefixes.
	 * @return string Either the raw value or its sanitised form.
	 */
	private function resolve_prefix_candidate( string $raw, array $prefix_map ): string {
		if ( $raw !== '' && isset( $prefix_map[ $raw ] ) ) {
			return $raw;
		}

		$lowered = strtolower( $raw );

		if ( $lowered !== '' && isset( $prefix_map[ $lowered ] ) ) {
			return $lowered;
		}

		return sanitize_key( $raw );
	}

	private function detect_from_query_param( array $slug_map ): ?string {
		$query_var = UrlConverter::query_var();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language routing; no state change.
		if ( ! isset( $_GET[ $query_var ] ) || ! is_string( $_GET[ $query_var ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only language routing, no state change. Deliberately unsanitised: resolve_prefix_candidate() uses the raw string ONLY as an array key against the plugin's own prefix map and falls back to sanitize_key() for anything not found there, so nothing unsanitised reaches SQL, output or state. sanitize_key() here would strip the '@' and non-ASCII bytes out of a prefix the plugin itself wrote.
		$raw_slug   = (string) wp_unslash( $_GET[ $query_var ] );
		$prefix_map = $this->prefix_map( $slug_map );
		$slug       = $this->resolve_prefix_candidate( $raw_slug, $prefix_map );

		if ( $slug === '' ) {
			return null;
		}

		// Both the slug and the locale form are read, whatever Prefix Format writes, so old links keep resolving.
		if ( isset( $prefix_map[ $slug ] ) ) {
			return $prefix_map[ $slug ];
		}

		// A renamed slug resolves through the redirect map; maybe_redirect_renamed_query_slug() also 301s it.
		$redirects = \PerfLocale\Database\Repository\LanguageRepository::get_slug_redirects();

		if ( isset( $redirects[ $slug ] ) ) {
			$resolved = (string) $redirects[ $slug ];

			if ( $resolved !== '' && isset( $slug_map[ $resolved ] ) ) {
				return $resolved;
			}
		}

		return null;
	}

	/**
	 * 301 query-mode URLs whose language parameter is not in canonical form.
	 *
	 * A renamed slug or the other prefix form: detection already serves the right content, and the redirect
	 * keeps ONE indexable query URL per language. The default language carries no parameter.
	 *
	 * @return void
	 */
	public function maybe_redirect_renamed_query_slug(): void {
		$query_var = UrlConverter::query_var();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only canonicalization.
		if ( is_admin() || ! isset( $_GET[ $query_var ] ) || ! is_string( $_GET[ $query_var ] ) ) {
			return;
		}

		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );

		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only canonicalisation. Same contract as detect_from_query_param(): the raw string is only ever an array key into the plugin's own prefix map, with sanitize_key() as the fallback.
		$raw_prefix = (string) wp_unslash( $_GET[ $query_var ] );

		$slug_map = $this->get_language_slug_map();

		if ( empty( $slug_map ) ) {
			return;
		}

		// Same reader tolerance as detect_from_query_param(), or this would 301 a legal prefix it cannot parse.
		$prefix_map = $this->prefix_map( $slug_map );
		$prefix     = $this->resolve_prefix_candidate( $raw_prefix, $prefix_map );

		if ( $prefix === '' ) {
			return;
		}
		$resolved   = $prefix_map[ $prefix ] ?? '';

		if ( $resolved === '' ) {
			$redirects = \PerfLocale\Database\Repository\LanguageRepository::get_slug_redirects();
			$resolved  = (string) ( $redirects[ $prefix ] ?? '' );

			if ( $resolved === '' || ! isset( $slug_map[ $resolved ] ) ) {
				return; // Unknown value - leave the URL alone.
			}
		}

		// Canonical form under the current Prefix Format, as UrlConverter writes it: one 200 URL per
		// language (as maybe_canonicalise_prefix_form() does in subdirectory mode).
		$canonical = $this->settings->get_url_prefix( $slug_map[ $resolved ] );

		if ( $canonical === $prefix ) {
			return; // Already canonical - no redirect.
		}

		// Never 301 to a prefix that resolves to a DIFFERENT language (slug `de-de` beside locale `de_DE`):
		// a permanent, cacheable redirect would serve the wrong language. Leaving the URL alone is safe.
		if ( ( $prefix_map[ $canonical ] ?? '' ) !== $resolved ) {
			return;
		}

		$request_uri = esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
		$target      = add_query_arg( $query_var, rawurlencode( $canonical ), remove_query_arg( $query_var, $request_uri ) );

		Redirect\Sender::to( $target, 301, 'renamed_query_slug' );
	}

	/**
	 * Detect language from subdirectory URL prefix (e.g., example.com/en/page).
	 *
	 * @param \WP                   $wp WordPress environment.
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null Detected language slug or null.
	 */
	private function detect_from_path( \WP $wp, array $slug_map ): ?string {
		$request = $wp->request ?? '';

		if ( $request === '' ) {
			if ( $this->settings->hide_default_prefix() && self::$default_language !== null ) {
				return self::$default_language->slug;
			}
			return null;
		}

		$prefix_map = $this->prefix_map( $slug_map );

		$slash_pos = strpos( $request, '/' );
		$first_seg = $slash_pos !== false ? substr( $request, 0, $slash_pos ) : $request;

		// $wp->request is percent-encoded while prefix_map keys are decoded (`@` or non-ASCII prefixes), and
		// core retries rules against urldecode(). Only the lookup key is decoded: the string surgery below
		// relies on the raw length of $first_seg.
		$seg_key = $first_seg;

		if ( ! isset( $prefix_map[ $seg_key ] ) && strpos( $first_seg, '%' ) !== false ) {
			$decoded_seg = rawurldecode( $first_seg );

			if ( isset( $prefix_map[ $decoded_seg ] ) ) {
				$seg_key = $decoded_seg;
			}
		}

		if ( isset( $prefix_map[ $seg_key ] ) ) {
			$detected_slug = $prefix_map[ $seg_key ];

			$wp->request = $slash_pos !== false ? substr( $request, $slash_pos + 1 ) : '';

			if ( ! empty( $wp->matched_query ) ) {
					// $first_seg is a slug-map key (no regex metacharacters), so string ops strip it.
				$mq = (string) $wp->matched_query;

				if ( str_starts_with( $mq, $first_seg . '/' ) ) {
					$wp->matched_query = substr( $mq, strlen( $first_seg ) + 1 );
				} elseif ( str_starts_with( $mq, $first_seg ) ) {
					$wp->matched_query = substr( $mq, strlen( $first_seg ) );
				}
			}

			// No rule matched the prefixed URL: drop query vars WordPress derived from the full path.
			if ( empty( $wp->matched_rule ) ) {
				// A bare language root is no miss; with a path left, core's 404 stands.
				if ( $wp->request === '' ) {
					unset( $wp->query_vars['error'] );
				}

				$pn     = $wp->query_vars['pagename'] ?? '';
				$prefix = $first_seg . '/';

				if ( str_starts_with( $pn, $prefix ) ) {
					$wp->query_vars['pagename'] = substr( $pn, strlen( $prefix ) );
				} elseif ( $pn === $first_seg ) {
					unset( $wp->query_vars['pagename'] );
				}

				if ( ! empty( $wp->query_vars['name'] ) && $wp->query_vars['name'] === $first_seg ) {
					unset( $wp->query_vars['name'] );
				}
			}

			return $detected_slug;
		}

		if ( $this->settings->hide_default_prefix() && self::$default_language !== null ) {
			return self::$default_language->slug;
		}

		return null;
	}

	/**
	 * Canonicalise a host for comparison: port-stripped, lowercase, A-label.
	 *
	 * Uses core's pure-PHP IdnaEncoder, not idn_to_ascii(): the two disagree (`faß.de`), and routing must not
	 * depend on the host's extensions. Public so Site Health compares the same strings as the router.
	 * See docs-ai/11-code-rationale.md, "LanguageRouter: host normalisation".
	 *
	 * @param string $host Raw host, possibly with a port.
	 * @return string Canonical host for comparison.
	 */
	public static function normalize_host( string $host ): string {
		$host = (string) preg_replace( '/:\d+$/', '', $host );

		if ( $host === '' ) {
			return '';
		}

		// Fast path: ASCII only needs case folding. Use strtolower(): the extension-guard suite forbids
		// mbstring here.
		if ( ! preg_match( '/[\x80-\xFF]/', $host ) ) {
			return strtolower( $host );
		}

		if ( strlen( $host ) > 253 ) {
			return strtolower( $host );
		}

		if ( ! class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
			return strtolower( $host );
		}

		try {
			return strtolower( \WpOrg\Requests\IdnaEncoder::encode( $host ) );
		} catch ( \Throwable $e ) {
			// Over-long label or another refusal: the host matches no configured domain, never a fatal.
			unset( $e );

			return strtolower( $host );
		}
	}

	/**
	 * Detect language from subdomain (e.g., en.example.com → 'en').
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null Detected language slug or null.
	 */
	private function detect_from_subdomain( array $slug_map ): ?string {
		// Strip any :port - HTTP_HOST carries it on non-80/443 setups (dev,
		// staging, ported production) but wp_parse_url(home_url()) never does,
		// so an unstripped host would match neither branch and force default.
		$host      = self::normalize_host( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) );
		$base_host = self::normalize_host( (string) ( wp_parse_url( home_url(), PHP_URL_HOST ) ?? '' ) );

		// Extract the subdomain prefix: 'en.example.com' → 'en'.
		if ( str_ends_with( $host, '.' . $base_host ) ) {
			$subdomain = substr( $host, 0, -strlen( '.' . $base_host ) );

			if ( isset( $slug_map[ $subdomain ] ) ) {
				return $subdomain;
			}
		}

		// No subdomain or unrecognized - this IS the default language domain.
		if ( $host === $base_host && self::$default_language !== null ) {
			return self::$default_language->slug;
		}

		return null;
	}

	/**
	 * Detect language from per-language domain (e.g., example.fr → 'fr').
	 *
	 * @return string|null Detected language slug or null.
	 */
	private function detect_from_domain(): ?string {
		require_once __DIR__ . '/HostMap.php';

		return HostMap::slug( self::normalize_host( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) ) );
	}

	/**
	 * These languages without, in domain mode, those no host serves.
	 *
	 * @param array<int, object> $languages Language rows.
	 * @return array<int, object>
	 */
	public function routable( array $languages ): array {
		if ( $this->settings->get_url_mode() !== 'domain' ) {
			return $languages;
		}

		require_once __DIR__ . '/HostMap.php';

		return HostMap::routable( $languages );
	}

	/**
	 * Active languages a visitor can reach.
	 *
	 * @return array<int, object>
	 */
	public function get_routable_languages(): array {
		return $this->routable( $this->get_active_languages() );
	}

	/**
	 * Detect language from the cookie.
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null
	 */
	private function detect_from_cookie( array $slug_map ): ?string {
		$cookie_lang = sanitize_key( $_COOKIE['perflocale_lang'] ?? '' );

		if ( $cookie_lang === '' ) {
			return null;
		}

		if ( isset( $slug_map[ $cookie_lang ] ) ) {
			return $cookie_lang;
		}

		// A renamed slug in the cookie resolves through the redirect map, so a returning visitor keeps
		// their language until the cookie expires.
		$redirects = \PerfLocale\Database\Repository\LanguageRepository::get_slug_redirects();

		if ( isset( $redirects[ $cookie_lang ] ) ) {
			$resolved = (string) $redirects[ $cookie_lang ];

			if ( $resolved !== '' && isset( $slug_map[ $resolved ] ) ) {
				return $resolved;
			}
		}

		return null;
	}

	/**
	 * Detect language from an edge-worker hint (header first, then cookie).
	 *
	 * Trusted like a user-set cookie: a URL prefix always wins, so a spoofed hint cannot override a canonical URL.
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null
	 */
	private function detect_from_edge_hint( array $slug_map ): ?string {
		if ( ! $this->settings->edge_integration_enabled() ) {
			return null;
		}

		/**
		 * Name of the HTTP header that carries the edge-selected language.
		 *
		 * @hook perflocale/edge/hint_header
		 * @param string $header_name Default: X-PerfLocale-Lang.
		 */
		$header_name = (string) apply_filters( 'perflocale/edge/hint_header', 'X-PerfLocale-Lang' );

		/**
		 * Name of the cookie that carries the edge-selected language.
		 *
		 * @hook perflocale/edge/hint_cookie
		 * @param string $cookie_name Default: perflocale_edge_lang.
		 */
		$cookie_name = (string) apply_filters( 'perflocale/edge/hint_cookie', 'perflocale_edge_lang' );

		$candidates = [];

		if ( $header_name !== '' ) {
			// PHP exposes HTTP headers as HTTP_UPPER_WITH_UNDERSCORES.
			$server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $header_name ) );

			if ( isset( $_SERVER[ $server_key ] ) ) {
				$candidates[] = sanitize_key( wp_unslash( (string) $_SERVER[ $server_key ] ) );
			}
		}

		if ( $cookie_name !== '' && isset( $_COOKIE[ $cookie_name ] ) ) {
			$candidates[] = sanitize_key( (string) $_COOKIE[ $cookie_name ] );
		}

		foreach ( $candidates as $candidate ) {
			if ( $candidate === '' || ! isset( $slug_map[ $candidate ] ) ) {
				continue;
			}

			/**
			 * Veto edge-hint detection per request.
			 *
			 * Return false to reject an otherwise valid hint (e.g. behind
			 * a reverse proxy that mis-forwards headers).
			 *
			 * @hook perflocale/edge/accept_hint
			 * @param bool $accept True to honour the hint.
			 * @param string $slug Candidate language slug.
			 */
			if ( ! apply_filters( 'perflocale/edge/accept_hint', true, $candidate ) ) {
				continue;
			}

			return $candidate;
		}

		return null;
	}

	/**
	 * Detect language from the browser's Accept-Language header.
	 *
	 * @param array<string, object> $slug_map Language slug map.
	 * @return string|null
	 */
	private function detect_from_browser( array $slug_map ): ?string {
		if ( ! $this->settings->get( 'redirect_browser_lang' ) ) {
			return null;
		}

		$accept = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ) );

		if ( $accept === '' ) {
			return null;
		}

		$this->load_default_language();
		require_once __DIR__ . '/AcceptLanguageMatcher.php';

		return AcceptLanguageMatcher::match( $accept, $slug_map, self::$default_language );
	}

	/**
	 * Set the language preference cookie.
	 *
	 * @param string $slug Language slug.
	 * @return void
	 */
	private function set_language_cookie( string $slug ): void {
		if ( headers_sent() ) {
			return;
		}

		// Never Set-Cookie for crawlers: no bot ever reads it, and the header makes page caches pass
		// (Varnish hit-for-pass). Same UA check as the redirects.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- read-only UA sniff, absent index coalesced.
		if ( self::is_bot_ua( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ) ) {
			return;
		}

		// Cookieless mode or no consent: skip the write (routing is by URL, so only "remember my language"
		// is lost). Cookieless mode is only the default of `perflocale/language_cookie/enabled` asked below.
		$cookie_enabled = ! (bool) $this->settings->get( 'disable_language_cookie', false );

		if (
			( ! $cookie_enabled && ! has_filter( 'perflocale/language_cookie/enabled' ) )
			|| ! (bool) apply_filters( 'perflocale/privacy/consent_given', true )
		) {
			return;
		}

		// Validate the slug is a known active language to prevent cookie injection.
		$slug_map = $this->get_language_slug_map();

		if ( ! isset( $slug_map[ $slug ] ) ) {
			return;
		}

		// Skip if cookie already has this value (avoids unnecessary Set-Cookie headers).
		if ( isset( $_COOKIE['perflocale_lang'] ) && $_COOKIE['perflocale_lang'] === $slug ) {
			return;
		}

		// Skip the write when no active code path can read the cookie (Set-Cookie defeats page caches).
		// Last of the pure guards on purpose: the most expensive, so it runs at most once per visitor.
		// $unrouted_default is an out-parameter the narrowing below reuses (null when not resolved).
		$unrouted_default = null;
		$consumer         = $this->language_cookie_consumer( $unrouted_default );

		if ( self::COOKIE_CONSUMER_NONE === $consumer ) {
			return;
		}

		// Skip a first-visit DEFAULT-language cookie when WooCommerce is its sole reader: its readers treat it
		// as no cookie. Every clause is load-bearing (redirect and detection readers, a non-default shopper's
		// cart, a stale cookie, admin-ajax orders, edge workers): see docs-ai/11-code-rationale.md,
		// "LanguageRouter: redundant WooCommerce cookie write".
		if (
			self::COOKIE_CONSUMER_WOOCOMMERCE === $consumer
			&& ! isset( $_COOKIE['perflocale_lang'] )
			&& $this->slug_is_default( $slug )
			&& ( $unrouted_default ?? $this->unrouted_url_resolves_to_default() )
			&& ! $this->edge_worker_may_steer()
		) {
			/**
			 * Whether to skip a language-cookie write that would change no answer.
			 *
			 * Return false to always write it, e.g. for an edge, CDN or analytics layer of your own that reads it.
			 *
			 * @hook perflocale/cookie/skip_redundant_write
			 * @param bool   $skip Whether to skip the redundant write. Default true.
			 * @param string $slug Language slug that would have been written.
			 */
			if ( (bool) apply_filters( 'perflocale/cookie/skip_redundant_write', true, $slug ) ) {
				return;
			}
		}

		/**
		 * Whether to write the language-preference cookie.
		 *
		 * Asked only right before a write, so it cannot force one a guard above refused. It wins over the
		 * cookieless setting both ways; in cookieless mode the first-visit redirects run only while it is hooked.
		 *
		 * @hook perflocale/language_cookie/enabled
		 * @param bool   $enabled Whether to write the cookie. Default true, false when the setting disables it.
		 * @param string $slug    Language slug about to be written.
		 */
		if ( ! (bool) apply_filters( 'perflocale/language_cookie/enabled', $cookie_enabled, $slug ) ) {
			return;
		}

		// Skip only when the last queued language cookie has this value: the browser keeps the last one. Read from
		// the queue, not a flag: the redirect sender may withdraw a queued cookie.
		$queued = preg_grep( '/^Set-Cookie: perflocale_lang=/', headers_list() );
		$last   = $queued ? end( $queued ) : null;

		if ( is_string( $last ) && str_starts_with( $last, 'Set-Cookie: perflocale_lang=' . $slug . ';' ) ) {
			return;
		}

		/** @hook perflocale/cookie_lifetime Filter the language cookie lifetime in days. */
		$lifetime = (int) apply_filters( 'perflocale/cookie_lifetime', (int) $this->settings->get( 'cookie_lifetime', 365 ) );

		setcookie(
			'perflocale_lang',
			$slug,
			[
				'expires'  => time() + ( $lifetime * DAY_IN_SECONDS ),
				'path'     => COOKIEPATH,
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);

		// Core's canonical hop (priority 10) can answer before geo or edge decides: it must not end the first visit.
		if ( self::COOKIE_CONSUMER_REDIRECT === $consumer && ! isset( $_COOKIE['perflocale_lang'] ) && $this->slug_is_default( $slug ) ) {
			add_filter( 'wp_redirect', [ Redirect\Sender::class, 'first_visit_hop' ], PHP_INT_MAX );
		}
	}

	/** No active code path can read the language cookie. */
	private const COOKIE_CONSUMER_NONE = '';

	/** A redirect feature reads it as "returning visitor - don't steer". */
	private const COOKIE_CONSUMER_REDIRECT = 'redirect';

	/** Only WooCommerce reads it (Store API language, order-email language). */
	private const COOKIE_CONSUMER_WOOCOMMERCE = 'woocommerce';

	/** The detection loop resolves the language FROM it on unprefixed URLs. */
	private const COOKIE_CONSUMER_DETECTION = 'detection';

	/** The edge worker stops steering on it. */
	private const COOKIE_CONSUMER_EDGE = 'edge';

	/**
	 * Which active code path can READ the language cookie.
	 *
	 * Returns the reason, because set_language_cookie() narrows only the WooCommerce one. WooCommerce is
	 * checked LAST, or a store would hide the detection reader. MarkerHop's optional cleanup hop also reads
	 * the cookie but needs no write of its own (only the redirects append its marker).
	 *
	 * @param bool|null $unrouted_resolves_to_default Out-parameter the caller's narrowing reuses; null
	 *                    when the redirect branch answers first.
	 * @return string One of the COOKIE_CONSUMER_* constants.
	 */
	private function language_cookie_consumer( ?bool &$unrouted_resolves_to_default = null ): string {
		$unrouted_resolves_to_default = null;

		if (
			(bool) $this->settings->get( 'redirect_browser_lang', false )
			|| (bool) $this->settings->get( 'redirect_geo_enabled', false )
			|| (bool) $this->settings->get( 'redirect_edge_hint_enabled', false )
		) {
			return self::COOKIE_CONSUMER_REDIRECT;
		}

		// Where an un-routed URL is not the default, the detection loop's cookie/edge_hint steps read the
		// cookie. Resolved into the out-parameter so the caller does not ask twice.
		$unrouted_resolves_to_default = $this->unrouted_url_resolves_to_default();

		if ( ! $unrouted_resolves_to_default ) {
			$order = (array) $this->settings->get_detection_order();

			if ( in_array( 'cookie', $order, true ) || in_array( 'edge_hint', $order, true ) ) {
				return self::COOKIE_CONSUMER_DETECTION;
			}
		}

		if ( $this->settings->edge_integration_enabled() ) {
			return self::COOKIE_CONSUMER_EDGE;
		}

		// WooCommerce: the Store API (unprefixed REST base) and EmailTranslation (the classic checkout posts
		// to admin-ajax.php) resolve their language from this cookie.
		if ( class_exists( 'WooCommerce' ) ) {
			return self::COOKIE_CONSUMER_WOOCOMMERCE;
		}

		return self::COOKIE_CONSUMER_NONE;
	}

	/**
	 * Whether this slug is the site's default language.
	 *
	 * Asks LanguageRepository::get_default(), the row the cookie readers compare against, not a slug-map
	 * row's is_default flag (two flagged rows would make the narrowing skip a write they need).
	 *
	 * @param string $slug Language slug about to be written.
	 * @return bool
	 */
	private function slug_is_default( string $slug ): bool {
		$this->load_default_language();

		$default = self::$default_language;

		return $default !== null && (string) $default->slug === $slug;
	}

	/**
	 * Whether a URL without language routing resolves to the DEFAULT language without the cookie.
	 *
	 * The same condition detect_locale_early() guards its default fallback with: false only in
	 * subdirectory mode with a visible default prefix.
	 *
	 * @return bool
	 */
	private function unrouted_url_resolves_to_default(): bool {
		return $this->settings->get_url_mode() !== 'subdirectory'
			|| $this->settings->hide_default_prefix();
	}

	/**
	 * Whether an edge worker may be steering this visitor by language while the integration is off.
	 *
	 * Both bundled workers stop steering once they see a perflocale_lang cookie. With the integration on the worker
	 * is a cookie reader (language_cookie_consumer()); the header covers a worker with a cached config.
	 *
	 * @return bool
	 */
	private function edge_worker_may_steer(): bool {
		// Same filter and default detect_from_edge_hint() resolves the header
		// name with. Never hard-code the name here: an operator who renamed it
		// would silently lose the exemption and with it the default language.
		$header_name = (string) apply_filters( 'perflocale/edge/hint_header', 'X-PerfLocale-Lang' );

		if ( $header_name === '' ) {
			return false;
		}

		// PHP exposes HTTP headers as HTTP_UPPER_WITH_UNDERSCORES.
		$server_key = 'HTTP_' . strtoupper( str_replace( '-', '_', $header_name ) );

		if ( ! isset( $_SERVER[ $server_key ] ) ) {
			return false;
		}

		return sanitize_key( wp_unslash( (string) $_SERVER[ $server_key ] ) ) !== '';
	}

	/**
	 * Public wrapper for setting the language cookie (GeoRedirect and other components).
	 *
	 * Not an unconditional write: with WooCommerce as the only reader, a first-visit default slug writes
	 * nothing (see set_language_cookie()); `perflocale/cookie/skip_redundant_write` false always writes.
	 *
	 * @param string $slug Language slug.
	 * @return void
	 */
	public function set_language_cookie_public( string $slug ): void {
		// Validate the slug is an active language before setting cookie.
		$slug_map = $this->get_language_slug_map();

		if ( ! isset( $slug_map[ $slug ] ) ) {
			return;
		}

		$this->set_language_cookie( $slug );
	}

	/**
	 * Filter the WordPress locale to match the detected language.
	 *
	 * @param string $locale Current locale.
	 * @return string Filtered locale.
	 */
	public function filter_locale( string $locale ): string {
		// Admin, including admin AJAX, keeps the user's profile locale. Front-end /?wc-ajax= is not
		// is_admin(), so it gets the visitor's language.
		if ( is_admin() ) {
			return $locale;
		}

		if ( self::$current_language !== null && ! empty( self::$current_language->locale ) ) {
			return self::$current_language->locale;
		}

		return $locale;
	}

	/**
	 * Add the language query variable to WordPress's recognized query vars.
	 *
	 * `lang` is unprefixed on purpose: it is user-facing in query mode (`?lang=de`). It cannot collide with
	 * Polylang's, as Bootstrap::init() aborts while WPML, Polylang or TranslatePress is active. Renaming it
	 * needs a rewrite flush on every site.
	 *
	 * @param array<int, string> $vars Existing query vars.
	 * @return array<int, string>
	 */
	public function add_query_vars( array $vars ): array {
		$vars[] = UrlConverter::query_var();
		return $vars;
	}

	/**
	 * Flush rewrite rules if the flag is set.
	 *
	 * @return void
	 */
	public function maybe_flush_rules(): void {
		// The row stays, autoloaded, as '0' (a missing row is a query per request). Claim, flush and clear: SiteLocaleFlush.
		$due = get_option( 'perflocale_flush_rules' );

		if ( $due && is_scalar( $due ) ) {
			SiteLocaleFlush::flagged( (string) $due );
		}
	}

	/**
	 * Get the current language object.
	 *
	 * @return object|null
	 */
	public function get_current_language(): ?object {
		return self::$current_language;
	}

	/**
	 * Temporarily override the current language for an internal rendering window.
	 *
	 * Order emails rendered outside the customer's request (admin, webhook, cron) need the ORDER's
	 * language. Callers MUST restore the returned value.
	 *
	 * @param object|null $language Language row to impose, or null.
	 * @return object|null Previous current language.
	 */
	public function override_current_language( ?object $language ): ?object {
		$previous               = self::$current_language;
		self::$current_language = $language;

		// UrlConverter memoizes per current language: signal the override and its restore (only on a change).
		if ( ( $previous?->slug ?? '' ) !== ( $language?->slug ?? '' ) ) {
			/** @hook perflocale/language/overridden Fires when the current language is swapped for an internal rendering window (e.g. order-email locale). */
			do_action( 'perflocale/language/overridden' );
		}

		return $previous;
	}

	/**
	 * Get the current language slug.
	 *
	 * @return string Empty string if no language is set.
	 */
	public function get_current_slug(): string {
		return self::$current_language?->slug ?? '';
	}

	/**
	 * How the current language was detected ('' before detection).
	 *
	 * @return string
	 */
	public static function detection(): string {
		return self::$detection;
	}

	/**
	 * Whether the request's URL named its language. A bare default counts only outside REST: another plugin's route keeps an
	 * untagged address on every page (language_route()).
	 *
	 * @return bool
	 */
	public static function url_named(): bool {
		return 'url' === self::$source || ( 'bare' === self::$source && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) );
	}

	/**
	 * The entry script as vars.php names it on the front end; $pagenow is unset while network-activated plugins load.
	 *
	 * @return string
	 */
	public static function front_script(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Matched against fixed names only.
		return \PerfLocale\Util\Scalar::str( $GLOBALS['pagenow'] ?? ( 1 === preg_match( '#([^/]+\.php)([?/].*?)?$#i', \PerfLocale\Util\Scalar::str( $_SERVER['PHP_SELF'] ?? '' ), $m ) ? strtolower( $m[1] ) : 'index.php' ) );
	}

	/**
	 * Get the current language ID.
	 *
	 * @return int 0 if no language is set.
	 */
	public function get_current_language_id(): int {
		return (int) ( self::$current_language?->id ?? 0 );
	}

	/**
	 * Whether the current language is only assumed: nobody asked for it.
	 *
	 * @return bool
	 */
	public static function assumed(): bool {
		return null !== self::$assumed && self::$assumed === self::$current_language;
	}

	/**
	 * The language id a list is limited to.
	 *
	 * @return int 0 for every language.
	 */
	public function get_list_language_id(): int {
		return self::assumed() ? 0 : $this->get_current_language_id();
	}

	/**
	 * Whether this request edits content: wp-admin, or an editor's REST read that names no other language. Its lists hold
	 * every language, whatever the current one is.
	 *
	 * @return bool
	 */
	public function edits(): bool {
		return is_admin()
			? ! wp_doing_ajax()
			: defined( 'REST_REQUEST' ) && REST_REQUEST && ( 'url' !== self::detection() || $this->is_default_language() ) && current_user_can( 'edit_posts' );
	}

	/**
	 * What a cache key adds to the language for anything that holds a list.
	 *
	 * @return string '+all' when the lists of this request hold every language (no slug has a '+'), else ''.
	 */
	public function list_mark(): string {
		return self::assumed() || $this->edits() ? '+all' : '';
	}

	/**
	 * The language part of a cache key for anything that holds a list.
	 *
	 * @return string The current slug with list_mark(); '' for no language.
	 */
	public function get_list_language_key(): string {
		$slug = $this->get_current_slug();

		return '' === $slug ? '' : $slug . $this->list_mark();
	}

	/**
	 * Get the default language object.
	 *
	 * @return object|null
	 */
	public function get_default_language(): ?object {
		$this->load_default_language();
		return self::$default_language;
	}

	/**
	 * Check if the current language is the default.
	 *
	 * @return bool
	 */
	public function is_default_language(): bool {
		if ( self::$current_language === null || self::$default_language === null ) {
			return true;
		}

		return self::$current_language->slug === self::$default_language->slug;
	}

	/**
	 * Get all active languages.
	 *
	 * @return array<int, object>
	 */
	public function get_active_languages(): array {
		/** @hook perflocale/active_languages Filter the list of active languages. */
		return (array) apply_filters( 'perflocale/active_languages', $this->get_repo()->get_active() );
	}

	/**
	 * Get the language slug map for O(1) lookups.
	 *
	 * @return array<string, object>
	 */
	private function get_language_slug_map(): array {
		return $this->get_repo()->get_slug_map();
	}

	/**
	 * Load the default language into static cache.
	 *
	 * @return void
	 */
	private function load_default_language(): void {
		if ( self::$default_language !== null ) {
			return;
		}

		self::$default_language = $this->get_repo()->get_default();
	}

	/**
	 * Get the language repository instance (lazy loaded).
	 *
	 * @return LanguageRepository
	 */
	private function get_repo(): LanguageRepository {
		if ( $this->repo === null ) {
			$this->repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		}

		return $this->repo;
	}

	/**
	 * Reset only the data-derived static caches, not the per-request detection state.
	 *
	 * Hooked to the language CRUD actions so a mid-request change applies to the rest of the request.
	 *
	 * @return void
	 */
	public static function reset_data_caches(): void {
		self::$default_language = null;
		self::$path_prefix_map  = null;
	}

	/**
	 * Language state parked by open switch_to_blog() calls: one frame per call, in depth order.
	 *
	 * Depth-ordered like core's `_wp_switched_stack`, NOT keyed by blog id: a re-entrant switch (core's
	 * get_home_url( $id ) makes one) would consume a frame an outer restore still needs. `blog` lets a
	 * restore prove the frame it pops is its own. See docs-ai/11-code-rationale.md, "LanguageRouter: blog switch stack".
	 *
	 * @var array<int, array{blog: int, current: ?object, default: ?object, final: bool}>
	 */
	private static array $blog_state_stack = [];

	/**
	 * The transition handled last at each depth of core's stack ('s' or 'r', new blog, previous blog).
	 *
	 * @var array<int, string>
	 */
	private static array $handled = [];

	/**
	 * Maximum frames kept in $blog_state_stack (legitimate nesting stays far below it).
	 */
	private const MAX_STACK_DEPTH = 32;

	/**
	 * Handle the switch_blog action.
	 *
	 * 'switch' parks the leaving blog's state and starts the entering blog clean (or copies a still-open
	 * frame of it, leaving the frame in place); 'restore' pops its own frame and parks nothing. A same-blog
	 * switch is a no-op. See docs-ai/11-code-rationale.md, "LanguageRouter: blog switch stack".
	 *
	 * @param int|string $new_blog_id  Target blog id.
	 * @param int|string $prev_blog_id Previous blog id.
	 * @param mixed      $context      'switch' or 'restore'. Untyped: the action is public, and anything
	 *     but 'restore' counts as a switch.
	 * @return void
	 */
	public static function maybe_reset_on_switch( $new_blog_id, $prev_blog_id, mixed $context = 'switch' ): void {
		// Third-party code may fire switch_blog with anything; is_numeric() rejects what the int cast would coerce.
		if ( ! is_numeric( $new_blog_id ) || ! is_numeric( $prev_blog_id ) ) {
			return;
		}

		$new  = (int) $new_blog_id;
		$prev = (int) $prev_blog_id;

		// Bail on self-switch (no-op) and on non-positive ids (malformed).
		if ( $new === $prev || $new < 1 || $prev < 1 ) {
			return;
		}

		// A switch is kept at the depth it opens, a restore at the depth it closes (StockDriftFlag replays by it).
		$stack = $GLOBALS['_wp_switched_stack'] ?? null;
		$depth = is_array( $stack ) ? count( $stack ) : 0;

		self::$handled[ 'restore' === $context ? $depth + 1 : $depth ] = ( 'restore' === $context ? 'r' : 's' ) . $new . ':' . $prev;

		if ( 'restore' === $context ) {
			$leaving_slug = self::$current_language?->slug ?? '';

			self::restore_blog_frame( $new );

			// Always drop the path-prefix lookup: it's derived from the prior
			// blog's slug_map and has no mapping back to a per-blog frame.
			self::$path_prefix_map = null;

			// Services that resolved against the language in effect on the
			// blog being left re-read the one put back.
			if ( ( self::$current_language?->slug ?? '' ) !== $leaving_slug ) {
				/**
				 * Fires when restore_current_blog() puts back a different current language.
				 *
				 * @hook perflocale/language/restored
				 */
				do_action( 'perflocale/language/restored' );
			}

			return;
		}

		// Defend against unbounded growth: at the cap, drop the OLDEST frame
		// before parking a new one. The frames about to be restored are the
		// deep ones, so the shallow end is what goes.
		if ( count( self::$blog_state_stack ) >= self::MAX_STACK_DEPTH ) {
			$evicted = array_shift( self::$blog_state_stack );

				// WP_DEBUG only: MAX_STACK_DEPTH switches are open without a restore, so the evicted blog's
				// language will not come back. The message names no culprit (it may be this plugin).
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// Read through is_array(): $GLOBALS is `mixed` to static
				// analysis, and this only exists to put a number in a log line.
				$open = isset( $GLOBALS['_wp_switched_stack'] ) && is_array( $GLOBALS['_wp_switched_stack'] )
					? count( $GLOBALS['_wp_switched_stack'] )
					: 0;

				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional WP_DEBUG diagnostic for stack-overflow detection; gated on WP_DEBUG_LOG above.
				error_log(
					sprintf(
						'PerfLocale: LanguageRouter parked %1$d blog-state frames with %2$d switch_to_blog() calls open; evicted the oldest (blog_id=%3$s), whose language state will be detected afresh instead of restored. switch_to_blog() calls outnumber restore_current_blog() calls in this request.',
						self::MAX_STACK_DEPTH,
						$open,
						(string) $evicted['blog']
					)
				);
			}
		}

		self::$blog_state_stack[] = [
			'blog'    => $prev,
			'current' => self::$current_language,
			'default' => self::$default_language,
			'final'   => self::$detection_finalized,
		];

		// Re-entering a blog still open lower down: copy its live state and LEAVE the frame for the restore
		// that parked it. A finished visit has no frame left, so that blog is detected afresh.
		$open_frame = self::find_open_frame( $new );

		if ( null !== $open_frame ) {
			self::$current_language    = $open_frame['current'];
			self::$default_language    = $open_frame['default'];
			self::$detection_finalized = $open_frame['final'];
		} else {
			// Clear the three state fields individually. Nothing here may
			// empty $blog_state_stack: the frame parked a few lines above is
			// what this switch's restore will come back for.
			self::$current_language    = null;
			self::$default_language    = null;
			self::$detection_finalized = false;
		}

		// Always drop the path-prefix lookup: it's derived from the prior
		// blog's slug_map and has no mapping back to a per-blog frame.
		self::$path_prefix_map = null;
	}

	/**
	 * The transition handled last at this depth of core's stack ('s' or 'r', new blog, previous blog), or ''.
	 *
	 * @param int $depth Stack depth a switch opens or a restore closes.
	 * @return string
	 */
	public static function handled( int $depth ): string {
		return self::$handled[ $depth ] ?? '';
	}

	/**
	 * Pop the frame parked by the switch this restore unwinds and put its language state back.
	 *
	 * A frame of another blog (drifted stacks: a hand-fired switch_blog, an eviction) is put back untouched
	 * and the blog starts fresh: detecting again is safe, another blog's language is not.
	 *
	 * @param int $new Blog id being returned to.
	 * @return void
	 */
	private static function restore_blog_frame( int $new ): void {
		$frame = array_pop( self::$blog_state_stack );

		if ( null !== $frame && $frame['blog'] === $new ) {
			self::$current_language    = $frame['current'];
			self::$default_language    = $frame['default'];
			self::$detection_finalized = $frame['final'];
			return;
		}

		if ( null !== $frame ) {
			self::$blog_state_stack[] = $frame;
		}

		self::$current_language    = null;
		self::$default_language    = null;
		self::$detection_finalized = false;
	}

	/**
	 * The frame of a blog whose switch_to_blog() is still open, if any.
	 *
	 * Scans at most MAX_STACK_DEPTH entries and only on a cross-blog switch,
	 * so the cost is bounded and off the per-request path.
	 *
	 * @param int $blog_id Blog id to look for.
	 * @return array{blog: int, current: ?object, default: ?object, final: bool}|null
	 */
	private static function find_open_frame( int $blog_id ): ?array {
		for ( $i = count( self::$blog_state_stack ) - 1; $i >= 0; $i-- ) {
			if ( self::$blog_state_stack[ $i ]['blog'] === $blog_id ) {
				return self::$blog_state_stack[ $i ];
			}
		}

		return null;
	}
}
