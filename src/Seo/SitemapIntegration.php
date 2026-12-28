<?php
/**
 * Multilingual sitemap integration.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates with WordPress core sitemaps to include all language
 * versions and add xhtml:link elements for hreflang alternate URLs.
 */
final class SitemapIntegration {

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * The sitemap-request work, built on the first sitemap callback: 1 with alternates, 0 without.
	 *
	 * @var array<int, SitemapRequest>
	 */
	private array $requests = [];

	/**
	 * Whether core's sitemaps get alternates; without them only the reads of the entries' own addresses are grouped.
	 *
	 * @var bool
	 */
	private bool $alternates = true;

	/**
	 * Core's sitemap server, kept for the renderer swap on a sitemap request.
	 *
	 * @var \WP_Sitemaps|null
	 */
	private ?\WP_Sitemaps $sitemaps = null;

	/**
	 * Reset per-request caches when multisite switches blog context.
	 *
	 * @return void
	 */
	public static function reset_caches(): void {
		if ( class_exists( SitemapRequest::class, false ) ) {
			SitemapRequest::reset_caches();
		}
	}

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		/**
		 * Filter whether PerfLocale adds hreflang alternates to WP core sitemaps; they get them only while core sitemaps run.
		 * Not asked while the Multilingual Sitemap setting is off.
		 *
		 * @hook perflocale/sitemap/inject_into_core
		 * @param bool $decision True (default) = add xhtml:link alternates to core sitemap entries; false = leave core
		 *                       sitemaps unchanged.
		 */
		$this->alternates = $this->settings->get( 'seo_sitemap_enabled', true ) && (bool) apply_filters( 'perflocale/sitemap/inject_into_core', true );

		add_action( 'wp_sitemaps_init', [ $this, 'hook_core_sitemaps' ] );
	}

	/**
	 * Add the core sitemap filters when core sitemaps are enabled, as core registers its providers (WP_Sitemaps::init());
	 * the renderer waits for a sitemap request. An SEO plugin turns core sitemaps off while its own sitemap is on.
	 *
	 * @param \WP_Sitemaps $sitemaps Core sitemap server instance.
	 * @return void
	 */
	public function hook_core_sitemaps( \WP_Sitemaps $sitemaps ): void {
		if ( ! $sitemaps->sitemaps_enabled() ) {
			return;
		}

		// Include all languages in WordPress core sitemaps, or only group their reads (SitemapRequest::group_page_query()).
		add_filter( 'wp_sitemaps_posts_query_args', [ $this, 'include_all_languages' ] );
		add_filter( 'wp_sitemaps_taxonomies_query_args', [ $this, 'include_all_languages_taxonomies' ] );

		// Add xhtml:link alternate elements to each sitemap entry.
		add_filter( 'wp_sitemaps_posts_entry', [ $this, 'add_alternate_links' ], 10, 3 );
		add_filter( 'wp_sitemaps_taxonomies_entry', [ $this, 'add_taxonomy_alternate_links' ], 10, 4 );

		if ( ! $this->alternates ) {
			return;
		}

		// Core builds the blog-home entry outside wp_sitemaps_posts_entry; only this filter sees it.
		add_filter( 'wp_sitemaps_posts_show_on_front_entry', [ $this, 'add_home_alternate_links' ] );

		// Before core's render_sitemaps() (template_redirect, 10), the only user of the renderer.
		$this->sitemaps = $sitemaps;
		add_action( 'template_redirect', [ $this, 'swap_renderer_on_sitemap_request' ], 9 );
	}

	/**
	 * Swap the renderer on a sitemap request only, the query var core's render_sitemaps() checks first.
	 *
	 * @return void
	 */
	public function swap_renderer_on_sitemap_request(): void {
		if ( null !== $this->sitemaps && get_query_var( 'sitemap' ) ) {
			$this->swap_renderer( $this->sitemaps );
		}
	}

	/**
	 * Swap core's sitemap renderer for the subclass that writes xhtml:link elements.
	 *
	 * @param \WP_Sitemaps $sitemaps Core sitemap server instance.
	 * @return void
	 */
	public function swap_renderer( \WP_Sitemaps $sitemaps ): void {
		$sitemaps->renderer = new SitemapRenderer();
	}

	/**
	 * The sitemap-request work; an SEO add-on, which asks through other filters, always gets the one with alternates.
	 *
	 * @return SitemapRequest
	 */
	private function request(): SitemapRequest {
		$alternates = $this->alternates || ! str_starts_with( (string) current_filter(), 'wp_sitemaps_' );

		return $this->requests[ (int) $alternates ] ??= new SitemapRequest( $this->settings, $alternates );
	}

	/**
	 * Include the posts of every active language in core's post sitemap (SitemapRequest).
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages( array $args ): array {
		return $this->request()->include_all_languages( $args );
	}

	/**
	 * Kept for direct callers of 1.0.8: forwards to SitemapRequest, which now registers its own callback.
	 *
	 * @param mixed $posts Posts the query returned.
	 * @param mixed $query The query.
	 * @return mixed The posts, unchanged.
	 */
	public function capture_page_posts( mixed $posts, mixed $query ): mixed {
		return $this->request()->capture_page_posts( $posts, $query );
	}

	/**
	 * Include the terms of every active language in a taxonomy sitemap (SitemapRequest).
	 *
	 * @param array<string, mixed> $args Term query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages_taxonomies( array $args ): array {
		return $this->request()->include_all_languages_taxonomies( $args );
	}

	/**
	 * Kept for direct callers of 1.0.8: forwards to SitemapRequest, which now registers its own callback.
	 *
	 * @param mixed $query The term query.
	 * @return void
	 */
	public function capture_page_term_query( mixed $query ): void {
		$this->request()->capture_page_term_query( $query );
	}

	/**
	 * Add xhtml:link alternates to the blog-home sitemap entry (`show_on_front=posts`).
	 *
	 * The blog home exists in every active language, so each gets an alternate.
	 *
	 * @param array<string, mixed> $entry Sitemap entry data (loc only).
	 * @return array<string, mixed>
	 */
	public function add_home_alternate_links( array $entry ): array {
		return $this->request()->add_home_alternate_links( $entry );
	}

	/**
	 * Add xhtml:link alternate entries to a sitemap post entry.
	 *
	 * Entries are prepared in groups: links and sibling posts load in batches (SitemapRequest::prime_next_group()).
	 *
	 * @param array<string, mixed> $entry Sitemap entry data.
	 * @param object               $post Post object (WP_Post or stdClass).
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	public function add_alternate_links( array $entry, object $post, string $post_type ): array {
		return $this->request()->add_alternate_links( $entry, $post, $post_type );
	}

	/**
	 * Add xhtml:link alternate entries to a taxonomy sitemap entry.
	 *
	 * @param array<string, mixed> $entry Sitemap entry data.
	 * @param int                  $term_id Term ID.
	 * @param string               $taxonomy Taxonomy name.
	 * @param object               $term Term object.
	 * @return array<string, mixed>
	 */
	public function add_taxonomy_alternate_links( array $entry, int $term_id, string $taxonomy, object $term ): array {
		return $this->request()->add_taxonomy_alternate_links( $entry, $term_id, $taxonomy, $term );
	}

	/**
	 * Pass-through filter for index entries.
	 *
	 * @param array<string, mixed> $entry Index entry.
	 * @return array<string, mixed>
	 */
	public function pass_through( array $entry ): array {
		return $entry;
	}
}
