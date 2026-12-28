<?php
/**
 * Multilingual sitemap integration: the work of a sitemap request.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\OptionRead;
use PerfLocale\Database\Readback;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Plugin;
use PerfLocale\Router\UrlConverter;
use PerfLocale\Settings;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sitemap-request callbacks of {@see SitemapIntegration}: hreflang
 * alternates of post, term and blog-home entries, the page captures and the
 * cache priming. SitemapIntegration builds it on the first sitemap callback.
 */
final class SitemapRequest {

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Whether entries get alternates; without them only their own addresses are read in groups.
	 *
	 * @var bool
	 */
	private bool $alternates = true;

	/**
	 * The mode the static caches are filled for; null: the languages changed since.
	 *
	 * @var bool|null
	 */
	private static ?bool $primed_alternates = true;

	/**
	 * Per-request caches of the alternate builders, static so reset_caches() can clear them on switch_blog.
	 *
	 * @var TranslationGroupRepository|null
	 */
	private static ?TranslationGroupRepository $repo_cache = null;

	/**
	 * @var array<int, object>|null
	 */
	private static ?array $languages_cache = null;

	/**
	 * @var object|null
	 */
	private static ?object $default_lang_cache = null;

	/**
	 * Language slug -> hreflang value.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $slug_map_cache = null;

	/**
	 * Slug => language of $languages_cache.
	 *
	 * @var array<string, object>
	 */
	private static array $served_cache = [];

	/**
	 * Whether perflocale/active_languages hides the language of the request.
	 *
	 * @var bool
	 */
	private static bool $hidden_request = false;

	/**
	 * Query var that marks a sitemap's own page query, so the callbacks added for it act on that query and no other.
	 *
	 * @var string
	 */
	public const PAGE_QUERY_VAR = 'perflocale_sitemap_page';

	/**
	 * Query var of a page query whose entries reach this class: core's, not an SEO add-on's.
	 *
	 * @var string
	 */
	private const GROUPED_QUERY_VAR = 'perflocale_sitemap_grouped';

	/**
	 * Entries and siblings whose links one group holds at most (one batch more at the end); their slugs share the
	 * 5,000 entries of CacheManager's request cache.
	 *
	 * @var int
	 */
	private const GROUP_LINK_LISTS = 1500;

	/**
	 * Sibling translations off the page a sitemap holds at once.
	 *
	 * @var int
	 */
	private const SIBLING_PRIME_CHUNK = 500;

	/**
	 * IDs the latest core sitemap page query returned, by page_key(); each page query replaces the set.
	 *
	 * @var array<string, array<int, int>>
	 */
	private static array $page_ids = [];

	/**
	 * The entries of that page no group holds yet, by page_key(), in page order.
	 *
	 * @var array<string, array<int, int>>
	 */
	private static array $page_queue = [];

	/**
	 * The entries of the current group: their links and siblings are primed (prime_next_group()).
	 *
	 * @var array<int, int>
	 */
	private static array $group_ids = [];

	/**
	 * Objects off the page the groups loaded and did not release yet, by object type.
	 *
	 * @var array<string, array<int, int>>
	 */
	private static array $held_ids = [];

	/**
	 * Whether UrlConverter's link preload is unhooked for the page query being filtered (skip_link_preload()).
	 *
	 * @var bool
	 */
	private static bool $preload_skipped = false;

	/**
	 * Whether UrlConverter's term preload is unhooked, until the page's last entry (preload_terms()).
	 *
	 * @var bool
	 */
	private static bool $terms_skipped = false;

	/**
	 * Posts of the latest group, whose term lists the next group releases (release_terms()).
	 *
	 * @var array<int, int>
	 */
	private static array $linked_ids = [];

	/**
	 * Terms the released posts name, not released yet.
	 *
	 * @var array<int, int>
	 */
	private static array $held_terms = [];

	/**
	 * The latest core taxonomy sitemap page query, by taxonomy, until start_term_page() reads its terms.
	 *
	 * @var array<string, \WP_Term_Query>
	 */
	private static array $page_term_queries = [];

	/**
	 * The arguments by which that query leaves terms out, by taxonomy: the same rule goes for the alternates.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $page_term_args = [];

	/**
	 * Reset per-request caches when multisite switches blog context.
	 *
	 * @return void
	 */
	public static function reset_caches(): void {
		self::preload_terms( true );

		if ( remove_filter( 'perflocale/active_languages', [ self::class, 'with_default_language' ], PHP_INT_MAX ) ) {
			UrlConverter::reset_static_caches();
		}

		self::$primed_alternates  = true;
		self::$repo_cache         = null;
		self::$languages_cache    = null;
		self::$default_lang_cache = null;
		self::$slug_map_cache     = null;
		self::$served_cache       = [];
		self::$hidden_request     = false;
		self::$page_ids           = [];
		self::$page_queue         = [];
		self::$group_ids          = [];
		self::$held_ids           = [];
		self::$preload_skipped    = false;
		self::$linked_ids         = [];
		self::$held_terms         = [];
		self::$page_term_queries  = [];
		self::$page_term_args     = [];
	}

	/**
	 * Constructor.
	 *
	 * @param Settings $settings   Plugin settings.
	 * @param bool     $alternates Whether entries get alternates.
	 */
	public function __construct( Settings $settings, bool $alternates = true ) {
		$this->settings   = $settings;
		$this->alternates = $alternates;
	}

	/**
	 * Read the links and slugs of core's page query per group, and hook the callbacks that start the groups.
	 *
	 * @param array<string, mixed> $args Query arguments core filters.
	 * @return array<string, mixed>
	 */
	public function group_page_query( array $args ): array {
		$args[ self::GROUPED_QUERY_VAR ] = true;
		$this->prime_static_caches();

		// Only sitemap requests gain these callbacks; re-adding one is a no-op.
		if ( 'wp_sitemaps_posts_query_args' === current_filter() ) {
			$args[ self::PAGE_QUERY_VAR ] = true;
			add_filter( 'the_posts', [ $this, 'skip_link_preload' ], 4, 2 );
			add_filter( 'the_posts', [ $this, 'capture_page_posts' ], 10, 2 );
		} else {
			add_action( 'pre_get_terms', [ $this, 'capture_page_term_query' ] );
			add_filter( 'pre_term_link', [ $this, 'start_term_page' ] );
		}

		return $args;
	}

	/**
	 * Mark core's post sitemap query (every language, this page) and hook its page capture and language filter.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages( array $args ): array {
		if ( ! $this->alternates ) {
			return $this->group_page_query( $args );
		}

		$args['perflocale_all_languages'] = true;
		$args[ self::PAGE_QUERY_VAR ]     = true;

		// Only sitemap requests gain these callbacks; re-adding one is a no-op.
		add_filter( 'the_posts', [ $this, 'capture_page_posts' ], 10, 2 );
		add_filter( 'posts_where', [ $this, 'exclude_inactive_language_posts' ], 10, 2 );

		if ( 'wp_sitemaps_posts_query_args' === current_filter() ) {
			$args = $this->group_page_query( $args );
		}

		return $args;
	}

	/**
	 * Mark a taxonomy sitemap's term query (every language, this page) and hook its page capture and language filter.
	 *
	 * @param array<string, mixed> $args Term query arguments.
	 * @return array<string, mixed>
	 */
	public function include_all_languages_taxonomies( array $args ): array {
		if ( ! $this->alternates ) {
			return $this->group_page_query( $args );
		}

		$args['perflocale_all_languages'] = true;

		// On get_terms_args every term query passes: a lookup of given terms, and the hierarchy core stores for every
		// language ('get' => 'all'), must keep every term.
		if ( ! empty( $args['object_ids'] ) || ! empty( $args['include'] ) || ! empty( $args['slug'] ) || 'all' === ( $args['get'] ?? '' ) ) {
			return $args;
		}

		$args[ self::PAGE_QUERY_VAR ] = true;

		// Only sitemap requests gain these callbacks; re-adding one is a no-op.
		add_filter( 'terms_clauses', [ $this, 'exclude_inactive_language_terms' ], 10, 3 );

		if ( 'wp_sitemaps_taxonomies_query_args' === current_filter() ) {
			$args = $this->group_page_query( $args );

			/** @hook perflocale/sitemap/max_prime Deprecated and without effect: sitemaps load translations in small groups. */
			apply_filters_deprecated( 'perflocale/sitemap/max_prime', [ 2000 ], '1.0.8.3' );
		}

		return $args;
	}

	/**
	 * Leave out of the sitemap query a post of a translatable type linked to a language that is not active: no URL serves
	 * it as that language.
	 *
	 * @param mixed $where WHERE clause.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public function exclude_inactive_language_posts( mixed $where, mixed $query ): mixed {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || ! $query->get( self::PAGE_QUERY_VAR ) ) {
			return $where;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return $where;
		}

		$rule = $this->not_inactive_language( ObjectType::Post, [ $wpdb->posts, 'ID' ], [ $wpdb->posts, 'post_type' ], $query->get( 'post_type' ) );

		return '' === $rule ? $where : $where . ' AND ' . $rule;
	}

	/**
	 * The term twin of exclude_inactive_language_posts(), for the page query and the count of a taxonomy sitemap.
	 *
	 * @param mixed $clauses    SQL clauses of the term query.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Term query arguments.
	 * @return mixed
	 */
	public function exclude_inactive_language_terms( mixed $clauses, mixed $taxonomies, mixed $args ): mixed {
		global $wpdb;

		if ( ! is_array( $clauses ) || ! is_array( $args ) || empty( $args[ self::PAGE_QUERY_VAR ] ) || ! $wpdb instanceof \wpdb ) {
			return $clauses;
		}

		$where = isset( $clauses['where'] ) && is_string( $clauses['where'] ) ? $clauses['where'] : '';
		$rule  = $this->not_inactive_language( ObjectType::Term, [ 't', 'term_id' ], [ 'tt', 'taxonomy' ], $taxonomies );

		if ( '' !== $rule ) {
			$clauses['where'] = ( '' === $where ? '' : $where . ' AND ' ) . $rule;
		}

		return $clauses;
	}

	/**
	 * The same condition for an SEO plugin's own listing and page count. Without a language list (a failed read) none:
	 * the listing stays whole, as the plugin may store it.
	 *
	 * @param ObjectType                  $type    Object type.
	 * @param array{0: string, 1: string} $id      Table or alias of the object, and its ID column.
	 * @param array{0: string, 1: string} $kind    Table or alias, and column, of its post type or taxonomy.
	 * @param mixed                       $queried Post types or taxonomies the listing asks for.
	 * @return string '' when nothing is to be left out.
	 */
	public function listing_condition( ObjectType $type, array $id, array $kind, mixed $queried ): string {
		$this->prime_static_caches();

		return [] === ( self::$languages_cache ?? [] ) ? '' : $this->not_inactive_language( $type, $id, $kind, $queried );
	}

	/**
	 * The languages this request's sitemaps serve: an SEO plugin's alternates name these only, as its listing does.
	 *
	 * @return array<string, object> Slug => language; empty when no list was read.
	 */
	public function served_languages(): array {
		$this->prime_static_caches();

		// A failed read is no answer: asked again for each entry, as the language repository does.
		if ( [] === self::$served_cache || null === self::$default_lang_cache ) {
			self::forget_languages();
			$this->prime_static_caches();
		}

		return self::$served_cache;
	}

	/**
	 * The condition that no link gives an object of a translatable type a language that is not active.
	 *
	 * @param ObjectType                  $type    Object type.
	 * @param array{0: string, 1: string} $id      Table or alias of the object, and its ID column.
	 * @param array{0: string, 1: string} $kind    Table or alias, and column, of its post type or taxonomy.
	 * @param mixed                       $queried Post types or taxonomies the query asks for.
	 * @return string '' when no queried type is translatable.
	 */
	private function not_inactive_language( ObjectType $type, array $id, array $kind, mixed $queried ): string {
		$translatable = $this->translatable_types( $type );
		$queried      = array_filter( (array) $queried, 'is_string' );
		$named        = [] !== $queried && [] === array_intersect( [ '', 'any' ], $queried );

		if ( [] === $translatable || ( null !== $translatable && $named && [] === array_intersect( $queried, $translatable ) ) ) {
			return '';
		}

		$this->prime_static_caches();
		$active = array_map( static fn( object $lang ): int => isset( $lang->id ) && is_numeric( $lang->id ) ? (int) $lang->id : 0, self::$languages_cache ?? [] );

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return ''; // Not every add-on asks before.
		}

		// Through the group, as PostQueryFilter: a link of the other type with the same object id is not this object's. With
		// no active language read (failed, or none active) a linked object has no proof of a served language: only unlinked stay.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The IN lists hold only %d and %s placeholders, one per language or type.
		$rule = (string) $wpdb->prepare(
			'NOT EXISTS ( SELECT 1 FROM %i AS pl_sm INNER JOIN %i AS pl_sm_g ON pl_sm_g.id = pl_sm.group_id AND pl_sm_g.type = %s'
				. ' WHERE pl_sm.object_id = %i.%i' . ( [] === $active ? '' : ' AND pl_sm.language_id NOT IN ( ' . implode( ', ', array_fill( 0, count( $active ), '%d' ) ) . ' )' ) . ' )',
			array_merge( [ \PerfLocale\Database\Schema::table( 'translation_links' ), \PerfLocale\Database\Schema::table( 'translation_groups' ), $type->value ], $id, $active )
		);

		// Tested per row only when the query can return another type: the OR keeps a database from running an anti-join.
		if ( null !== $translatable && ( ! $named || [] !== array_diff( $queried, $translatable ) ) ) {
			$rule = $wpdb->prepare( '( %i.%i NOT IN ( ' . implode( ', ', array_fill( 0, count( $translatable ), '%s' ) ) . ' ) OR ', array_merge( $kind, $translatable ) ) . $rule . ' )';
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return $rule;
	}

	/**
	 * The post types or taxonomies translatable now: links kept from before give an object of another type no language.
	 *
	 * @param ObjectType $type Object type.
	 * @return list<string>|null Null when the settings read failed: Settings then answers its defaults, which prove nothing.
	 */
	private function translatable_types( ObjectType $type ): ?array {
		if ( ! is_array( get_option( Settings::OPTION_KEY, false ) ) && ! OptionRead::of( Settings::OPTION_KEY )->absent() ) {
			return null;
		}

		$types = ObjectType::Post === $type ? $this->settings->get_translatable_post_types() : $this->settings->get_translatable_taxonomies();

		return array_values( array_filter( $types, 'is_string' ) );
	}

	/**
	 * Keep UrlConverter from loading, and storing, the links of the whole page: load_links() reads them per group.
	 *
	 * @param mixed $posts Posts the query returned.
	 * @param mixed $query The query.
	 * @return mixed The posts, unchanged.
	 */
	public function skip_link_preload( mixed $posts, mixed $query ): mixed {
		if ( ! $query instanceof \WP_Query || ! $query->get( self::PAGE_QUERY_VAR ) || ! $query->get( self::GROUPED_QUERY_VAR ) ) {
			return $posts;
		}

		$this->prime_static_caches();
		$plugin = Plugin::get_instance();

		if ( $plugin->has( 'url_converter' ) ) {
			// Back in capture_page_posts(), for every other query.
			self::$preload_skipped = remove_filter( 'the_posts', [ $plugin->get( 'url_converter' ), 'preload_object_languages' ], 5 );
		}

		return $posts;
	}

	/**
	 * Record the IDs of the posts a core post sitemap page lists.
	 *
	 * Only the page query (PAGE_QUERY_VAR); each page, an empty one included, replaces the set.
	 *
	 * @param mixed $posts Posts the query returned.
	 * @param mixed $query The query.
	 * @return mixed The posts, unchanged.
	 */
	public function capture_page_posts( mixed $posts, mixed $query ): mixed {
		if ( ! $query instanceof \WP_Query || ! is_array( $posts ) || ! $query->get( self::PAGE_QUERY_VAR ) ) {
			return $posts;
		}

		$grouped = self::$preload_skipped;

		if ( $grouped ) {
			self::$preload_skipped = false;
			add_filter( 'the_posts', [ Plugin::get_instance()->url_converter(), 'preload_object_languages' ], 5, 2 );
		}

		$post_type = $query->get( 'post_type' );

		if ( ! is_string( $post_type ) || $post_type === '' ) {
			return $posts;
		}

		$ids = [];

		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && $post->ID > 0 ) {
				$ids[ $post->ID ] = $post->ID;
			}
		}

		self::record_page( ObjectType::Post, $post_type, $ids );

		// Core reads an entry's address before the entry's filter starts its group.
		if ( $grouped ) {
			$this->load_links( ObjectType::Post, array_slice( $ids, 0, 1 ) );
			self::preload_terms( $ids === [] );
		}

		return $posts;
	}

	/**
	 * The key of a page's entries: a post type and a taxonomy may share a name.
	 *
	 * @param ObjectType $type    Object type.
	 * @param string     $subtype Post type or taxonomy.
	 * @return string
	 */
	private static function page_key( ObjectType $type, string $subtype ): string {
		return $type->value . ':' . $subtype;
	}

	/**
	 * Record the entries of a page; its groups start anew.
	 *
	 * @param ObjectType      $type    Object type.
	 * @param string          $subtype Post type or taxonomy.
	 * @param array<int, int> $ids     The page's IDs, keyed by themselves.
	 * @return void
	 */
	private static function record_page( ObjectType $type, string $subtype, array $ids ): void {
		$page = self::page_key( $type, $subtype );

		self::$page_ids[ $page ]   = $ids;
		self::$page_queue[ $page ] = $ids;
		self::$group_ids           = [];
	}

	/**
	 * Hook UrlConverter's term preload again, or unhook it for a page's entries: a post's address names its category's own
	 * slug, and the links of every category and tag of the page's posts would be loaded and stored.
	 *
	 * @param bool $on Whether to hook it.
	 * @return void
	 */
	private static function preload_terms( bool $on ): void {
		if ( $on !== self::$terms_skipped ) {
			return;
		}

		$preload = [ Plugin::get_instance()->url_converter(), 'preload_term_languages' ];

		foreach ( [ 'get_terms', 'get_the_terms' ] as $hook ) {
			if ( $on ) {
				add_filter( $hook, $preload, 5 );
			} else {
				remove_filter( $hook, $preload, 5 );
			}
		}

		self::$terms_skipped = ! $on;
	}

	/**
	 * Record the term query a core taxonomy sitemap page runs.
	 *
	 * Only core's page query loading whole terms (not the count query); start_term_page() reads its terms once it has run.
	 *
	 * @param mixed $query The term query.
	 * @return void
	 */
	public function capture_page_term_query( mixed $query ): void {
		if ( ! $query instanceof \WP_Term_Query || empty( $query->query_vars[ self::GROUPED_QUERY_VAR ] ) || ( $query->query_vars['fields'] ?? '' ) !== 'all' ) {
			return;
		}

		$taxonomy = $query->query_vars['taxonomy'] ?? null;

		if ( is_array( $taxonomy ) && count( $taxonomy ) === 1 ) {
			$taxonomy = reset( $taxonomy );
		}

		if ( ! is_string( $taxonomy ) || $taxonomy === '' ) {
			return;
		}

		self::$page_term_queries[ $taxonomy ] = $query;
	}

	/**
	 * Record the terms of a page query that has run, and prime its first group: core reads the first entry's address
	 * before any filter on an entry, and WP_Term_Query has no filter after its query.
	 *
	 * @param mixed $termlink Permalink structure of the term whose link is built.
	 * @return mixed The structure, unchanged.
	 */
	public function start_term_page( mixed $termlink ): mixed {
		foreach ( self::$page_term_queries as $taxonomy => $query ) {
			$terms = Scalar::prop( $query, 'terms' );

			// Null while the query still runs, whatever core documents.
			if ( ! is_array( $terms ) ) {
				continue;
			}

			unset( self::$page_term_queries[ $taxonomy ] );
			self::$page_term_args[ $taxonomy ] = IndexableSibling::term_args( array_intersect_key( $query->query_vars, array_flip( [ 'hide_empty', 'hierarchical', 'include', 'exclude', 'exclude_tree' ] ) ), $taxonomy );

			$ids = [];

			foreach ( $terms as $term ) {
				if ( $term instanceof \WP_Term && $term->term_id > 0 ) {
					$ids[ $term->term_id ] = $term->term_id;
				}
			}

			self::record_page( ObjectType::Term, $taxonomy, $ids );

			if ( $ids !== [] ) {
				$this->prime_next_group( (int) reset( $ids ), ObjectType::Term, $taxonomy );
			}
		}

		return $termlink;
	}

	/**
	 * Add xhtml:link alternates to the blog-home sitemap entry (`show_on_front=posts`).
	 *
	 * The home exists in every active language: one alternate each, through the mode-aware converter.
	 *
	 * @param array<string, mixed> $entry Sitemap entry data (loc only).
	 * @return array<string, mixed>
	 */
	public function add_home_alternate_links( array $entry ): array {
		$this->prime_static_caches();

		if ( count( self::$languages_cache ) < 2 ) {
			return $entry;
		}

		$plugin = Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return $entry;
		}

		$url_converter = $plugin->get( 'url_converter' );
		$default       = self::$default_lang_cache;
		$alternates    = [];
		$default_url   = null;

		foreach ( self::$languages_cache as $lang ) {
			if ( empty( $lang->slug ) || ! isset( self::$slug_map_cache[ $lang->slug ] ) ) {
				continue;
			}

			$href = $url_converter->convert( home_url( '/' ), $lang->slug );

			if ( $href === '' ) {
				continue;
			}

			$alternates[] = [
				'href'     => $href,
				'hreflang' => self::$slug_map_cache[ $lang->slug ],
			];

			if ( $default && $lang->slug === $default->slug ) {
				$default_url = $href;
			}
		}

		if ( count( $alternates ) > 1 ) {
			if ( $default_url && (bool) $this->settings->get( 'seo_x_default', true ) ) {
				$alternates[] = [
					'href'     => $default_url,
					'hreflang' => 'x-default',
				];
			}

			$entry['xhtml:link'] = $alternates;
		}

		return $entry;
	}

	/**
	 * Add xhtml:link alternate entries to a sitemap post entry.
	 *
	 * @param array<string, mixed> $entry Sitemap entry data.
	 * @param object               $post Post object (WP_Post or stdClass).
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	public function add_alternate_links( array $entry, object $post, string $post_type ): array {
		$entry = $this->post_entry( $entry, $post, $post_type );

		// Core reads no address after the page's last entry.
		if ( Scalar::int( Scalar::prop( $post, 'ID' ) ) === array_key_last( self::$page_ids[ self::page_key( ObjectType::Post, $post_type ) ] ?? [] ) ) {
			self::preload_terms( true );
		}

		return $entry;
	}

	/**
	 * The entry with its alternates; the first entry of a group primes the links and siblings of the whole group.
	 *
	 * @param array<string, mixed> $entry Sitemap entry data.
	 * @param object               $post Post object.
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	private function post_entry( array $entry, object $post, string $post_type ): array {
		$this->prime_static_caches();

		$entry_id = Scalar::int( Scalar::prop( $post, 'ID' ) );

		if ( ! isset( self::$group_ids[ $entry_id ] ) ) {
			$this->prime_next_group( $entry_id, ObjectType::Post, $post_type );
		}

		if ( $this->is_single_language() ) {
			return $entry;
		}

		// Per-post SEO opt-out: no alternates here, and skipped as a sibling below.
		if ( \PerfLocale\Helper::is_seo_excluded( (int) $post->ID ) ) {
			return $entry;
		}

		$links = self::$repo_cache->get_translations( $post->ID, ObjectType::Post );

		if ( ! $this->has_served_language( $links, $entry_id ) ) {
			// Unlinked = default-language content: pin its loc, or in host modes every
			// language host's sitemap would list it under its own host.
			return $this->pin_entry_loc_to_default( $entry );
		}

		// Core lists protected posts too; like the page's own tags, a protected entry names no alternates.
		if ( IndexableSibling::is_protected( $entry_id ) ) {
			return $entry;
		}

		// Detect front page translations - use language root URL instead of permalink.
		$front_page_id = (int) get_option( 'page_on_front' );
		$is_front_page = false;

		if ( $front_page_id > 0 ) {
			foreach ( $links as $link ) {
				if ( (int) $link->object_id === $front_page_id ) {
					$is_front_page = true;
					break;
				}
			}
		}

		$plugin        = Plugin::get_instance();
		$url_converter = ( $is_front_page && $plugin->has( 'url_converter' ) )
			? $plugin->get( 'url_converter' )
			: null;

		$alternates  = [];
		$default_url = null;
		$slug_map    = self::$slug_map_cache;
		$default     = self::$default_lang_cache;

		foreach ( $links as $link ) {
			if ( empty( $link->language_slug ) || ! isset( $slug_map[ $link->language_slug ] ) ) {
				continue;
			}

			$object_id = (int) $link->object_id;

			// get_post_status() uses the WP post cache (primed above).
			if ( get_post_status( $object_id ) !== 'publish' ) {
				continue;
			}

			if ( \PerfLocale\Helper::is_seo_excluded( $object_id ) || IndexableSibling::is_protected( $object_id ) ) {
				continue;
			}

			if ( $url_converter ) {
				$permalink = $url_converter->convert( home_url( '/' ), $link->language_slug );
			} else {
				$permalink = get_permalink( $object_id );
			}

			if ( ! $permalink ) {
				continue;
			}

			$alternates[] = [
				'href'     => $permalink,
				'hreflang' => $slug_map[ $link->language_slug ],
			];

			// Track default language URL for x-default.
			if ( $default && $link->language_slug === $default->slug ) {
				$default_url = $permalink;
			}
		}

		if ( count( $alternates ) > 1 ) {
			if ( $default_url && (bool) $this->settings->get( 'seo_x_default', true ) ) {
				$alternates[] = [
					'href'     => $default_url,
					'hreflang' => 'x-default',
				];
			}

			// Core's renderer drops unknown keys: SitemapRenderer writes this as <xhtml:link>.
			$entry['xhtml:link'] = $alternates;
		}

		return $entry;
	}

	/**
	 * Pin a sitemap entry's loc to the default language's URL shape.
	 *
	 * In host modes the loc inherits the request's language host; in path modes this is a no-op.
	 *
	 * @param array<string, mixed> $entry Sitemap entry.
	 * @return array<string, mixed>
	 */
	private function pin_entry_loc_to_default( array $entry ): array {
		$default = self::$default_lang_cache;

		if ( ! $default || empty( $entry['loc'] ) ) {
			return $entry;
		}

		$plugin = Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return $entry;
		}

		$pinned = (string) $plugin->get( 'url_converter' )->convert( (string) $entry['loc'], (string) $default->slug );

		if ( $pinned !== '' ) {
			$entry['loc'] = $pinned;
		}

		return $entry;
	}

	/**
	 * Populate the class-level caches on first use. Cheap no-op afterwards.
	 *
	 * @return void
	 */
	private function prime_static_caches(): void {
		if ( self::$repo_cache !== null && self::$primed_alternates === $this->alternates ) {
			return;
		}

		self::$primed_alternates = $this->alternates;

		if ( ! $this->alternates ) {
			// No language list: the entries stay as core made them (is_single_language()).
			self::$repo_cache      = Plugin::get_instance()->group_repo();
			self::$languages_cache = [];
			self::$slug_map_cache  = [];
			self::$hidden_request  = false;

			return;
		}

		$plugin                   = Plugin::get_instance();
		self::$repo_cache         = $plugin->group_repo();
		self::$default_lang_cache = $plugin->lang_repo()->get_default();
		$listed                   = $plugin->router()->get_routable_languages();
		$languages                = self::with_default_language( $listed );

		if ( is_array( $languages ) && count( $languages ) > count( $listed ) ) {
			// Hidden, yet its pages answer: the links of this request must know it too.
			add_filter( 'perflocale/active_languages', [ self::class, 'with_default_language' ], PHP_INT_MAX );
			UrlConverter::reset_static_caches();
			$listed = $plugin->router()->get_routable_languages();
		}

		self::$languages_cache = $listed;

		/** @var array<string, object> $served */
		$served             = array_column( $listed, null, 'slug' );
		self::$served_cache = $served;

		$slug_map = [];

		foreach ( self::$languages_cache as $lang ) {
			$slug_map[ $lang->slug ] = $this->locale_to_hreflang( $lang->locale );
		}

		self::$slug_map_cache = $slug_map;
		self::$hidden_request = ! isset( $slug_map[ Scalar::str( Scalar::prop( $plugin->router()->get_current_language(), 'slug' ) ) ] );
	}

	/**
	 * `CacheManager::flush_languages()`: the next entry reads the languages again.
	 *
	 * @return void
	 */
	public static function forget_languages(): void {
		self::$primed_alternates = null;
	}

	/**
	 * The languages with the default one, which perflocale/active_languages cannot take out of a sitemap.
	 *
	 * @param mixed $languages Active languages.
	 * @return mixed
	 */
	public static function with_default_language( mixed $languages ): mixed {
		$default = self::$default_lang_cache;
		$slug    = Scalar::str( Scalar::prop( $default, 'slug' ) );

		if ( ! is_array( $languages ) || null === $default || in_array( $slug, array_map( static fn( mixed $language ): string => Scalar::str( Scalar::prop( $language, 'slug' ) ), $languages ), true ) ) {
			return $languages;
		}

		return [ $default, ...array_values( $languages ) ];
	}

	/**
	 * Whether an entry's address and alternates are final as core made them: one language, the request's own.
	 *
	 * @return bool
	 */
	private function is_single_language(): bool {
		return count( self::$languages_cache ?? [] ) < 2 && ! self::$hidden_request;
	}

	/**
	 * Whether an object's own link names a language the sitemap serves; without one it is listed as unlinked.
	 *
	 * @param array<mixed> $links     Links of the object's group.
	 * @param int          $object_id The object.
	 * @return bool
	 */
	private function has_served_language( array $links, int $object_id ): bool {
		foreach ( $links as $link ) {
			if ( Scalar::int( Scalar::prop( $link, 'object_id' ) ) === $object_id ) {
				return isset( self::$slug_map_cache[ Scalar::str( Scalar::prop( $link, 'language_slug' ) ) ] );
			}
		}

		return false;
	}

	/**
	 * Convert a WordPress locale to a BCP 47 hreflang tag (`en_US` -> `en-US`).
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	private function locale_to_hreflang( string $locale ): string {
		return \PerfLocale\Helper::format_locale_as_bcp47( $locale );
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
		$this->prime_static_caches();

		// Before the first return: with one language the address still reads the term's links and slug.
		if ( ! isset( self::$group_ids[ $term_id ] ) ) {
			$this->prime_next_group( $term_id, ObjectType::Term, $taxonomy );
		}

		if ( $this->is_single_language() ) {
			return $entry;
		}

		$links = self::$repo_cache->get_translations( $term_id, ObjectType::Term );

		if ( ! $this->has_served_language( $links, $term_id ) ) {
			// Unlinked: the same loc pin as the post path.
			return $this->pin_entry_loc_to_default( $entry );
		}

		$slug_map    = self::$slug_map_cache;
		$default     = self::$default_lang_cache;
		$alternates  = [];
		$default_url = null;

		foreach ( $links as $link ) {
			if ( empty( $link->language_slug ) || ! isset( $slug_map[ $link->language_slug ] ) ) {
				continue;
			}

			$term_id = Scalar::int( Scalar::prop( $link, 'object_id' ) );
			$sibling = get_term( $term_id );
			$args    = self::$page_term_args[ $taxonomy ] ?? [ 'hierarchical' => false ];

			// Not read, or not listed.
			if ( ! $sibling instanceof \WP_Term || IndexableSibling::left_out_by_id( $sibling, $args ) || IndexableSibling::hidden_as_empty( $sibling, $args ) ) {
				continue;
			}

			$term_link = get_term_link( $term_id );

			if ( is_wp_error( $term_link ) ) {
				continue;
			}

			$alternates[] = [
				'href'     => $term_link,
				'hreflang' => $slug_map[ $link->language_slug ],
			];

			if ( $default && $link->language_slug === $default->slug ) {
				$default_url = $term_link;
			}
		}

		if ( count( $alternates ) > 1 ) {
			if ( $default_url && (bool) $this->settings->get( 'seo_x_default', true ) ) {
				$alternates[] = [
					'href'     => $default_url,
					'hreflang' => 'x-default',
				];
			}

			// Core's renderer drops unknown keys: SitemapRenderer writes this as <xhtml:link>.
			$entry['xhtml:link'] = $alternates;
		}

		return $entry;
	}

	/**
	 * Prime the links and siblings of the page's next entries, and release those of the entries already rendered.
	 *
	 * A page can have (languages - 1) siblings per entry, each a full row: at most SIBLING_PRIME_CHUNK are held at once,
	 * plus the parents a hierarchical permalink reads. The earlier group's link lists and slugs go too.
	 * See docs-ai/11-code-rationale.md, "SitemapRequest: groups".
	 *
	 * @param int        $entry_id The entry being rendered.
	 * @param ObjectType $type     Object type.
	 * @param string     $subtype  Post type or taxonomy.
	 * @return void
	 */
	private function prime_next_group( int $entry_id, ObjectType $type, string $subtype ): void {
		$repo = self::$repo_cache;

		if ( $repo === null || $entry_id <= 0 ) {
			return;
		}

		$page       = self::page_key( $type, $subtype );
		$on_page    = self::$page_ids[ $page ] ?? [];
		$queue      = [ $entry_id => $entry_id ];
		$alternates = count( self::$languages_cache ?? [] ) > 1;

		// Added to the recorded page by another the_posts callback: it joins the current group.
		$added = $on_page !== [] && ! isset( $on_page[ $entry_id ] );

		// With one active language only an address reads links: without a recorded page it reads its own.
		if ( ! $alternates && ! isset( $on_page[ $entry_id ] ) ) {
			return;
		}

		// Without a recorded page each entry is a group of its own.
		if ( isset( $on_page[ $entry_id ] ) ) {
			$queue += self::$page_queue[ $page ] ?? [];
		}

		$on_page[ $entry_id ] = $entry_id;

		$languages = max( 2, count( self::$languages_cache ?? [] ) );
		$step      = max( 1, intdiv( self::SIBLING_PRIME_CHUNK, $languages ) );
		$group     = [];
		$linked    = [];
		$siblings  = [];
		$room      = self::SIBLING_PRIME_CHUNK - $step * ( $languages - 1 );

		if ( ! $added ) {
			Plugin::get_instance()->cache()->reset_static();

			if ( ObjectType::Post === $type ) {
				$this->release_terms( $subtype );
			}

			self::$group_ids  = [];
			self::$linked_ids = [];
		}

		do {
			$entries = array_slice( $queue, 0, $step, true );
			$queue   = array_slice( $queue, $step, null, true );
			$group  += $entries;

			// The first entry after the group too: core reads its address before its own group starts.
			$this->load_links( $type, $entries + array_slice( $queue, 0, 1, true ) );

			$linked += $entries;

			foreach ( $entries as $source_id ) {
				foreach ( $repo->get_translations( $source_id, $type ) as $link ) {
					$sibling_id = Scalar::int( Scalar::prop( $link, 'object_id' ) );

					// An entry reads no sibling of a language without a URL.
					if ( $sibling_id <= 0 || ! isset( self::$slug_map_cache[ Scalar::str( Scalar::prop( $link, 'language_slug' ) ) ] ) ) {
						continue;
					}

					$linked[ $sibling_id ] = $sibling_id;

					if ( ! isset( $on_page[ $sibling_id ] ) ) {
						$siblings[ $sibling_id ] = $sibling_id;
					}
				}
			}

			$found = count( $siblings );
		} while ( $alternates && $queue !== [] && $found <= $room && count( $linked ) < self::GROUP_LINK_LISTS );

		$this->load_slugs( $type, $linked + array_slice( $queue, 0, 1, true ) );

		if ( isset( self::$page_ids[ $page ][ $entry_id ] ) ) {
			self::$page_queue[ $page ] = $queue;
		}

		self::$group_ids  += $group;
		self::$linked_ids += $linked;

		if ( ! $alternates ) {
			return;
		}

		$held = self::$held_ids[ $type->value ] ?? [];

		if ( ! $added && count( $held ) + $found > self::SIBLING_PRIME_CHUNK ) {
			self::release_objects( $type, array_values( array_diff_key( $held, $on_page ) ) );
			$held = [];
		}

		self::$held_ids[ $type->value ] = $held + $siblings;

		// The page's own objects too: a runtime flush dropped their rows.
		self::prime_objects( $type, $linked, ObjectType::Post === $type && self::address_reads_terms( $subtype ) );

		if ( ObjectType::Post === $type ? is_post_type_hierarchical( $subtype ) : ! empty( get_taxonomy( $subtype )->rewrite['hierarchical'] ) ) {
			$this->prime_parents( $type, $linked, $on_page );
		}
	}

	/**
	 * Whether a post's address or sitemap entry may read its terms: a taxonomy in the permalinks (%category%), or a callback
	 * of the site or another plugin on them.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private static function address_reads_terms( string $post_type ): bool {
		/**
		 * @var \WP_Rewrite          $wp_rewrite
		 * @var array<string, mixed> $wp_filter
		 */
		global $wp_rewrite, $wp_filter;

		$structure = 'post' === $post_type ? get_option( 'permalink_structure' ) : $wp_rewrite->get_extra_permastruct( $post_type );
		preg_match_all( '/%([^%]+)%/', Scalar::str( $structure ), $tags );

		if ( [] !== array_diff( $tags[1], [ 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'post_id', 'postname', 'author', 'pagename', $post_type ] ) ) {
			return true;
		}

		foreach ( [ 'pre_post_link', 'post_link', 'post_type_link', 'page_link', '_get_page_link', 'wp_sitemaps_posts_entry' ] as $hook ) {
			$hooked = $wp_filter[ $hook ] ?? null;

			foreach ( $hooked instanceof \WP_Hook ? array_merge( ...array_values( array_filter( $hooked->callbacks, 'is_array' ) ) ) : [] as $callback ) {
				$function = is_array( $callback ) ? ( $callback['function'] ?? null ) : null;
				$owner    = is_array( $function ) ? ( $function[0] ?? null ) : null;

				if ( ! str_starts_with( is_object( $owner ) ? $owner::class : Scalar::str( $owner ), 'PerfLocale\\' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Load posts or terms in one read, without their meta.
	 *
	 * @param ObjectType      $type       Object type.
	 * @param array<int, int> $ids        Object IDs.
	 * @param bool            $with_terms Whether posts bring their terms.
	 * @return void
	 */
	private static function prime_objects( ObjectType $type, array $ids, bool $with_terms ): void {
		if ( ObjectType::Post === $type ) {
			_prime_post_caches( array_values( $ids ), $with_terms, false );
		} else {
			_prime_term_caches( array_values( $ids ), false );
		}
	}

	/**
	 * Release posts or terms a group loaded from the memory of this request; a persistent cache keeps its copies.
	 *
	 * @param ObjectType      $type Object type.
	 * @param array<int, int> $ids  Object IDs.
	 * @return void
	 */
	private static function release_objects( ObjectType $type, array $ids ): void {
		if ( ObjectType::Post === $type || wp_using_ext_object_cache() ) {
			CacheManager::release_runtime_posts( $ids );
		} else {
			wp_cache_delete_multiple( $ids, 'terms' );
		}
	}

	/**
	 * Release what the latest group's posts read of terms: their term lists, and past SIBLING_PRIME_CHUNK the terms.
	 * A persistent cache's memory copy goes in release_runtime_posts().
	 *
	 * @param string $post_type Post type.
	 * @return void
	 */
	private function release_terms( string $post_type ): void {
		if ( self::$linked_ids === [] || wp_using_ext_object_cache() ) {
			return;
		}

		foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
			foreach ( wp_cache_get_multiple( self::$linked_ids, $taxonomy . '_relationships' ) as $term_ids ) {
				foreach ( is_array( $term_ids ) ? $term_ids : [] as $term_id ) {
					$term_id                      = Scalar::int( $term_id );
					self::$held_terms[ $term_id ] = $term_id;
				}
			}

			wp_cache_delete_multiple( self::$linked_ids, $taxonomy . '_relationships' );
		}

		wp_cache_flush_group( 'term-queries' );

		if ( count( self::$held_terms ) > self::SIBLING_PRIME_CHUNK ) {
			wp_cache_delete_multiple( self::$held_terms, 'terms' );
			self::$held_terms = [];
		}
	}

	/**
	 * Load objects' link lists into the request's static cache only: stored per object they fill wp_options, and a later
	 * request reads them back one by one and keeps each three times. Same rows and order as prime_translations().
	 *
	 * @param ObjectType      $type Object type.
	 * @param array<int, int> $ids  Object IDs.
	 * @return void
	 */
	private function load_links( ObjectType $type, array $ids ): void {
		global $wpdb;

		$repo = self::$repo_cache;

		if ( $repo === null || $ids === [] || ! $wpdb instanceof \wpdb ) {
			return;
		}

		// No links at all, or the small-site map: static cache only as well. A persistent cache keeps its stored lists.
		if ( wp_using_ext_object_cache() || ! $repo->has_any_groups() || null !== $repo->eager_links( $type, 0 ) ) {
			$repo->prime_translations( $type, $ids );

			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN list holds only %d placeholders.
		$rows = Readback::select(
			$wpdb,
			$wpdb->prepare(
				'SELECT src.object_id AS source_id,
				 l.*,
				 lang.slug AS language_slug,
				 lang.name AS language_name,
				 lang.native_name AS language_native_name
				 FROM %i src
				 INNER JOIN %i g ON src.group_id = g.id AND g.type = %s
				 INNER JOIN %i l ON l.group_id = src.group_id
				 INNER JOIN %i lang ON l.language_id = lang.id
				 WHERE src.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( [ Schema::table( 'translation_links' ), Schema::table( 'translation_groups' ), $type->value, Schema::table( 'translation_links' ), Schema::table( 'languages' ) ], array_values( $ids ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A failed read proves no object unlinked: each entry then asks on its own.
		if ( null === $rows ) {
			return;
		}

		$lists = array_fill_keys( $ids, [] );

		foreach ( $rows as $row ) {
			$source = Scalar::int( $row['source_id'] ?? 0 );
			unset( $row['source_id'] );
			$lists[ $source ][] = (object) $row;
		}

		$cache = Plugin::get_instance()->cache();

		foreach ( $lists as $id => $links ) {
			$cache->set_static( 'translations_' . $type->value . '_' . $id, $links, 'perflocale_trans' );

			// A listed sibling's address reads its language from the same list.
			foreach ( $links as $link ) {
				$sibling_id = Scalar::int( Scalar::prop( $link, 'object_id' ) );

				if ( ! isset( $lists[ $sibling_id ] ) && isset( self::$slug_map_cache[ Scalar::str( Scalar::prop( $link, 'language_slug' ) ) ] ) ) {
					$cache->set_static( 'translations_' . $type->value . '_' . $sibling_id, $links, 'perflocale_trans' );
				}
			}
		}
	}

	/**
	 * Load the translated slugs, "none" included, of objects whose links are loaded: static cache only, as load_links().
	 *
	 * @param ObjectType      $type Object type.
	 * @param array<int, int> $ids  Object IDs.
	 * @return void
	 */
	private function load_slugs( ObjectType $type, array $ids ): void {
		global $wpdb;

		$plugin = Plugin::get_instance();
		$repo   = self::$repo_cache;

		if ( $repo === null || $ids === [] || ! $wpdb instanceof \wpdb || ! $this->settings->translate_slugs_enabled() || ! $plugin->has( 'slug_manager' ) ) {
			return;
		}

		$slugs = $plugin->slug_manager();

		if ( ! $slugs->has_any_slugs( $type->value ) ) {
			// The earlier group's answers.
			$slugs->forget_objects();
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN list holds only %d placeholders.
		$rows = Readback::select(
			$wpdb,
			$wpdb->prepare(
				'SELECT object_id, language_id, slug FROM %i WHERE object_type = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( [ Schema::table( 'slug_translations' ), $type->value ], array_values( $ids ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A failed read proves no slug missing: each address then asks on its own.
		if ( null === $rows ) {
			return;
		}

		$found = [];

		foreach ( $rows as $row ) {
			$found[ Scalar::int( $row['object_id'] ?? 0 ) . '_' . Scalar::int( $row['language_id'] ?? 0 ) ] = Scalar::str( $row['slug'] ?? '' );
		}

		// The earlier group's, which the manager keeps too.
		$slugs->forget_slugs();

		$router = $plugin->router();
		$active = array_column( $router->get_active_languages(), 'id', 'id' );
		$cache  = $plugin->cache();

		foreach ( $ids as $id ) {
			// UrlConverter asks in the object's own language, or the visitor's without an active one.
			$link     = $repo->find_link_for_object( $id, $type );
			$language = Scalar::int( Scalar::prop( $link, 'language_id' ) );
			$key      = $id . '_' . ( isset( $active[ $language ] ) ? $language : $router->get_current_language_id() );

			$cache->set_static( 'slug_' . $type->value . '_' . $key, $found[ $key ] ?? null, 'perflocale_slugs' );
		}
	}

	/**
	 * Prime the ancestors a hierarchical permalink names, one batch per level.
	 *
	 * @param ObjectType      $type    Object type.
	 * @param array<int, int> $ids     Objects whose permalinks are read.
	 * @param array<int, int> $on_page Objects WordPress loaded for the page.
	 * @return void
	 */
	private function prime_parents( ObjectType $type, array $ids, array $on_page ): void {
		$seen = $ids;

		while ( $ids !== [] ) {
			$parents = [];

			foreach ( $ids as $id ) {
				$parent_id = ObjectType::Post === $type ? Scalar::int( Scalar::prop( get_post( $id ), 'post_parent' ) ) : Scalar::int( Scalar::prop( get_term( $id ), 'parent' ) );

				if ( $parent_id > 0 && ! isset( $seen[ $parent_id ] ) ) {
					$parents[ $parent_id ] = $parent_id;
				}
			}

			if ( $parents !== [] ) {
				self::prime_objects( $type, $parents, false );
				self::$held_ids[ $type->value ] = ( self::$held_ids[ $type->value ] ?? [] ) + array_diff_key( $parents, $on_page );
			}

			$seen += $parents;
			$ids   = $parents;
		}
	}
}
