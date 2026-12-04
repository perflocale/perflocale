<?php
/**
 * Every rewrite rule generation, whoever starts it, without the visitor's language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class-string callbacks on core's rule generation, loaded only when rules generate. Nothing is paired or restored:
 * the base is asserted before each core read, so a nested generation or an exception leaves nothing to clean up.
 */
final class RuleGeneration {

	/**
	 * Blogs whose base could not be resolved in this request (set only, never cleared), with the read that failed.
	 *
	 * @var array<int, string>
	 */
	private static array $refuse = [];

	/**
	 * Per blog, the random content rules of this request's last generation (RuleProof::decide() checks them).
	 *
	 * @var array<int, array<mixed>>
	 */
	private static array $random = [];

	/**
	 * `post_rewrite_rules` at PHP_INT_MIN (filter, input unchanged): the first hook of a generation.
	 *
	 * @param mixed $rules Post rewrite rules.
	 * @return mixed
	 */
	public static function begin( $rules ) {
		UrlConverter::$generation_seen = true;
		unset( self::$random[ get_current_blog_id() ] );
		self::assert_base();
		add_action( 'switch_blog', [ self::class, 'switched' ], 10, 0 );
		add_filter( 'random_rewrite_rules', [ self::class, 'random' ], PHP_INT_MAX );

		return $rules;
	}

	/**
	 * `switch_blog` once a generation began: inside one, assert the now-current blog's base again (a nested
	 * generation of another blog asserted its own on the shared WP_Rewrite).
	 *
	 * @return void
	 */
	public static function switched(): void {
		if ( self::in_generation() ) {
			self::assert_base();
		}
	}

	/**
	 * Whether a WP_Rewrite::rewrite_rules() frame is on the call stack.
	 *
	 * @return bool
	 */
	public static function in_generation(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frame proof, only once a generation ran in this request.
			if ( 'rewrite_rules' === $frame['function'] && isset( $frame['class'] ) && is_a( $frame['class'], \WP_Rewrite::class, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `random_rewrite_rules` at PHP_INT_MAX (filter, input unchanged): the random content rules this generation built.
	 *
	 * @param mixed $rules Random content rules.
	 * @return mixed
	 */
	public static function random( $rules ) {
		self::$random[ get_current_blog_id() ] = is_array( $rules ) ? $rules : [];

		return $rules;
	}

	/**
	 * The random content rules $blog's last generation in this request built; null when none ran.
	 *
	 * @param int $blog Blog ID.
	 * @return array<mixed>|null
	 */
	public static function random_rules( int $blog ): ?array {
		return self::$random[ $blog ] ?? null;
	}

	/**
	 * Set `$wp_rewrite->random_base` to the current blog's base, so core neither translates it in the visitor's locale nor
	 * switches the locale (get_random_base() returns a set base as is). A base that cannot be resolved marks the blog refused.
	 *
	 * @return void
	 */
	public static function assert_base(): void {
		global $wp_rewrite;

		$base = SiteBase::resolve();

		// Unresolved: core's untranslated word, so core's own fallback never switches to (or translates in) the visitor's locale.
		if ( 'failed' === $base['kind'] ) {
			self::$refuse[ get_current_blog_id() ] = $base['value'];
			$base['value']                         = 'random';
		}

		// Unconditional: under switch_to_blog() the property may still hold another blog's custom base.
		if ( 'not_needed' !== $base['kind'] && $wp_rewrite instanceof \WP_Rewrite && property_exists( $wp_rewrite, 'random_base' ) ) {
			$wp_rewrite->random_base = $base['value'];
		}
	}

	/**
	 * `generate_rewrite_rules` at PHP_INT_MIN: core's root-only rules, merged as core merges them. Core read home_url() before
	 * the first hook of the generation, so on a language request it left them out; the call is the identity otherwise.
	 *
	 * @param mixed $wp_rewrite The WP_Rewrite being generated.
	 * @return void
	 */
	public static function root_rules( $wp_rewrite ): void {
		// Filtered by every other plugin, unprefixed by UrlConverter inside this frame: core's own condition.
		$path = wp_parse_url( home_url(), PHP_URL_PATH );
		/**
		 * Core's array; another generate_rewrite_rules callback may have replaced it.
		 *
		 * @var mixed $rules
		 */
		$rules = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->rules : null;

		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! is_array( $rules ) || ! ( empty( $path ) || '/' === $path ) ) {
			return;
		}

		$root = [
			'robots\.txt$'  => $wp_rewrite->index . '?robots=1',
			'favicon\.ico$' => $wp_rewrite->index . '?favicon=1',
		];

		// The sitemap.xml rule is core's since 6.7.
		$version = $GLOBALS['wp_version'] ?? '';

		if ( is_string( $version ) && version_compare( $version, '6.7-alpha', '>=' ) ) {
			$root['sitemap\.xml'] = $wp_rewrite->index . '?sitemap=index';
		}

		// core: array_merge( extra_rules_top, robots, favicon, sitemap, ... ), so the top rules lead.
		$top               = count( (array) $wp_rewrite->extra_rules_top );
		$wp_rewrite->rules = array_merge( array_slice( $wp_rewrite->rules, 0, $top, true ), $root, array_slice( $wp_rewrite->rules, $top, null, true ) );
	}

	/**
	 * `pre_update_option_rewrite_rules` at PHP_INT_MAX: registers RuleProof's last filter and its landed-write check.
	 *
	 * @param mixed $value Rules to store.
	 * @return mixed
	 */
	public static function gate( $value ) {
		add_filter( 'pre_update_option', [ RuleProof::class, 'decide' ], PHP_INT_MAX, 3 );
		add_action( 'update_option_rewrite_rules', [ RuleProof::class, 'landed' ], 10, 0 );
		add_action( 'add_option_rewrite_rules', [ RuleProof::class, 'landed' ], 10, 0 );

		return $value;
	}

	/**
	 * The read that failed when $blog's base was asserted in this request; null when none did.
	 *
	 * @param int $blog Blog ID.
	 * @return string|null
	 */
	public static function refused( int $blog ): ?string {
		return self::$refuse[ $blog ] ?? null;
	}
}
