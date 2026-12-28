<?php
/**
 * PerfLocale SEOPress addon: sitemap alternates.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The SEOPress sitemap alternates of PerfLocaleSeopress, which forwards its sitemap hooks here.
 */
final class PerfLocaleSeopressSitemap {

	/**
	 * Sitemap URL -> object type and ID, filled by capture_sitemap_entry(), read by add_sitemap_alternates().
	 *
	 * @var array<string, array{type: \PerfLocale\Enum\ObjectType, id: int}>
	 */
	private array $sitemap_object_map = [];

	/**
	 * SEOPress's term query arguments for the sitemap page: 6.0 lists empty terms, later versions do not.
	 *
	 * @var array<string, mixed>
	 */
	private array $term_args = [];

	/**
	 * SEOPress's term or post query of the page, until its first entry.
	 *
	 * @var \WP_Term_Query|\WP_Query|null
	 */
	private \WP_Term_Query|\WP_Query|null $page_query = null;

	/**
	 * Taxonomies or post types, number and offset of that query.
	 *
	 * @var array<int, mixed>
	 */
	private array $page_args = [];

	/**
	 * The page's terms, loaded in groups.
	 *
	 * @var \PerfLocale\Seo\SitemapPage|null
	 */
	private ?\PerfLocale\Seo\SitemapPage $page = null;

	/**
	 * Translation group repository, resolved on first use.
	 *
	 * @var \PerfLocale\Database\Repository\TranslationGroupRepository|null
	 */
	private ?\PerfLocale\Database\Repository\TranslationGroupRepository $repo = null;

	/**
	 * PerfLocale's hreflang service, read through the add-on.
	 *
	 * @var \Closure(): ?\PerfLocale\Frontend\HreflangTags
	 */
	private readonly \Closure $hreflang_service;

	/**
	 * Constructor.
	 *
	 * @param \Closure(): ?\PerfLocale\Frontend\HreflangTags $hreflang_service The add-on's hreflang().
	 */
	public function __construct( \Closure $hreflang_service ) {
		$this->hreflang_service = $hreflang_service;
	}

	/**
	 * PerfLocale's hreflang service, or null in admin.
	 *
	 * @return \PerfLocale\Frontend\HreflangTags|null
	 */
	private function hreflang(): ?\PerfLocale\Frontend\HreflangTags {
		return ( $this->hreflang_service )();
	}

	/**
	 * Mark a post query to leave out posts of an inactive language; the rule is a posts_where callback, which SEOPress's
	 * get_posts() skips unless filters are on. Without a rule the query stays as it is.
	 *
	 * @param array<string, mixed> $args Post query arguments.
	 * @return array<string, mixed>
	 */
	public function exclude_inactive_language_posts( array $args ): array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return $args;
		}

		$request = new \PerfLocale\Seo\SitemapRequest( \PerfLocale\Plugin::get_instance()->settings() );

		if ( '' === $request->listing_condition( \PerfLocale\Enum\ObjectType::Post, [ $wpdb->posts, 'ID' ], [ $wpdb->posts, 'post_type' ], $args['post_type'] ?? '' ) ) {
			return $args;
		}

		// The shared service: another instance would add the callback, and the condition, once more.
		$sitemap = \PerfLocale\Plugin::get_instance()->get( 'seo_sitemap' );

		return $sitemap instanceof \PerfLocale\Seo\SitemapIntegration ? array_merge( $sitemap->include_all_languages( $args ), [ 'suppress_filters' => false ] ) : $args;
	}

	/**
	 * Keep the arguments SEOPress lists the page's terms with: the same rule goes for the alternates.
	 *
	 * @param array<string, mixed> $args Term query arguments.
	 * @return void
	 */
	public function note_term_query( array $args ): void {
		$taxonomy        = $args['taxonomy'] ?? '';
		$this->term_args = \PerfLocale\Seo\IndexableSibling::term_args( $args, \PerfLocale\Util\Scalar::str( is_array( $taxonomy ) ? reset( $taxonomy ) : $taxonomy ) );

		// SEOPress runs the page's query next, and has no hook with its terms.
		$this->page?->release();
		$this->page       = null;
		$this->page_query = null;
		$this->page_args  = [ (array) $taxonomy, \PerfLocale\Util\Scalar::int( $args['number'] ?? 0 ), \PerfLocale\Util\Scalar::int( $args['offset'] ?? 0 ) ];
		add_action( 'pre_get_terms', [ $this, 'note_page_query' ] );
	}

	/**
	 * Keep the page's term query: the first one with the arguments note_term_query() saw.
	 *
	 * @param mixed $query The term query.
	 * @return void
	 */
	public function note_page_query( mixed $query ): void {
		$args = $query instanceof \WP_Term_Query ? $query->query_vars : [];

		if ( [ (array) ( $args['taxonomy'] ?? [] ), \PerfLocale\Util\Scalar::int( $args['number'] ?? 0 ), \PerfLocale\Util\Scalar::int( $args['offset'] ?? 0 ) ] === $this->page_args && $query instanceof \WP_Term_Query ) {
			remove_action( 'pre_get_terms', [ $this, 'note_page_query' ] );
			$this->page_query = $query;
		}
	}

	/**
	 * Wait for the page's post query, which SEOPress runs next: it has no hook with its IDs.
	 *
	 * @param array<string, mixed> $args Post query arguments.
	 * @return void
	 */
	public function expect_page_posts( array $args ): void {
		$this->page?->release();
		$this->page       = null;
		$this->page_query = null;
		$this->page_args  = [ (array) ( $args['post_type'] ?? [] ), \PerfLocale\Util\Scalar::int( $args['posts_per_page'] ?? 0 ), \PerfLocale\Util\Scalar::int( $args['offset'] ?? 0 ) ];
		add_action( 'pre_get_posts', [ $this, 'note_page_posts' ] );
	}

	/**
	 * Keep the page's post query: the first one with the arguments expect_page_posts() saw.
	 *
	 * @param mixed $query The post query.
	 * @return void
	 */
	public function note_page_posts( mixed $query ): void {
		$args = $query instanceof \WP_Query ? $query->query_vars : [];

		if ( [ (array) ( $args['post_type'] ?? [] ), \PerfLocale\Util\Scalar::int( $args['posts_per_page'] ?? 0 ), \PerfLocale\Util\Scalar::int( $args['offset'] ?? 0 ) ] === $this->page_args && $query instanceof \WP_Query ) {
			remove_action( 'pre_get_posts', [ $this, 'note_page_posts' ] );
			$this->page_query = $query;
		}
	}

	/**
	 * Start the page with its query's result, at its first entry.
	 *
	 * @param \WP_Term_Query|\WP_Query $query The query, run.
	 * @return \PerfLocale\Seo\SitemapPage
	 */
	private function page_of( \WP_Term_Query|\WP_Query $query ): \PerfLocale\Seo\SitemapPage {
		$languages = \PerfLocale\Seo\SitemapPage::languages();

		if ( $query instanceof \WP_Term_Query ) {
			return new \PerfLocale\Seo\SitemapPage( $this->repo(), \PerfLocale\Enum\ObjectType::Term, \PerfLocale\Seo\SitemapPage::term_ids( \PerfLocale\Util\Scalar::prop( $query, 'terms' ) ), $languages );
		}

		$ids = \PerfLocale\Util\Scalar::prop( $query, 'posts' );

		return new \PerfLocale\Seo\SitemapPage( $this->repo(), \PerfLocale\Enum\ObjectType::Post, array_filter( is_array( $ids ) ? $ids : [], 'is_int' ), $languages, '_seopress_robots_index' );
	}

	/**
	 * Whether SEOPress's taxonomy sitemap leaves a term out: its term query, then its entry filter (noindex, another
	 * canonical, a site's own rule), which gives an entry without an address.
	 *
	 * @param \WP_Term $term Term.
	 * @return bool
	 */
	private function leaves_out_term( \WP_Term $term ): bool {
		if ( \PerfLocale\Seo\IndexableSibling::left_out_by_id( $term, $this->term_args ) || \PerfLocale\Seo\IndexableSibling::hidden_as_empty( $term, $this->term_args ) ) {
			return true;
		}

		$link  = get_term_link( $term );
		$entry = [
			'loc'    => is_wp_error( $link ) ? '' : esc_url( $link ),
			'mod'    => '',
			'images' => [],
		];
		$entry = apply_filters( 'seopress_sitemaps_term_single_url', $entry, $term ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- SEOPress's own filter.

		return ! is_array( $entry ) || empty( $entry['loc'] );
	}

	/**
	 * Map an entry's loc to the post or term behind it.
	 *
	 * @param mixed $url    Sitemap entry data; null or false for an entry another callback dropped.
	 * @param mixed $object The post or term.
	 * @return mixed Entry data, unchanged.
	 */
	public function capture_sitemap_entry( mixed $url, mixed $object ): mixed {
		if ( ! is_array( $url ) || ! isset( $url['loc'] ) || ! is_string( $url['loc'] ) ) {
			return $url;
		}

		if ( $object instanceof \WP_Term ) {
			$this->sitemap_object_map[ $url['loc'] ] = [
				'type' => \PerfLocale\Enum\ObjectType::Term,
				'id'   => (int) $object->term_id,
			];
		} elseif ( $object instanceof \WP_Post ) {
			$this->sitemap_object_map[ $url['loc'] ] = [
				'type' => \PerfLocale\Enum\ObjectType::Post,
				'id'   => (int) $object->ID,
			];
		}

		return $url;
	}

	/**
	 * Add xhtml:link alternates to a SEOPress sitemap entry's rendered XML.
	 *
	 * @param string              $output Sitemap URL entry XML.
	 * @param array<string,mixed> $url URL data array with 'loc', 'mod', 'images' keys.
	 * @return string
	 */
	public function add_sitemap_alternates( string $output, array $url ): string {
		if ( empty( $url['loc'] ) ) {
			return $output;
		}

		$info = $this->sitemap_object_map[ \PerfLocale\Util\Scalar::str( $url['loc'] ) ] ?? null;

		if ( null === $info ) {
			$page_id = $this->page_behind( (string) $url['loc'] );

			// None for another archive link or an author.
			if ( $page_id <= 0 ) {
				return $output;
			}

			$info = [
				'type' => \PerfLocale\Enum\ObjectType::Post,
				'id'   => $page_id,
			];
		}

		$alternates = $this->get_alternates_xml( $info['id'], $info['type'] );

		if ( $alternates !== '' ) {
			return str_replace( '</url>', $alternates . '</url>', $output );
		}

		return $this->pin_untranslated_loc( $output, $url, $info['id'], $info['type'] );
	}

	/**
	 * The static front page behind the home URL, or the Posts page behind its ?page_id= URL: SEOPress lists them in the
	 * post sitemap as archive links, without the page.
	 *
	 * @param string $loc Entry loc, HTML-encoded.
	 * @return int Page ID, 0 for any other loc.
	 */
	private function page_behind( string $loc ): int {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}

		$url = wp_specialchars_decode( $loc, ENT_QUOTES );

		if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			return (int) get_option( 'page_on_front' );
		}

		if ( 1 !== preg_match( '/[?&]page_id=(\d+)/', $url, $match ) ) {
			return 0;
		}

		$posts_page = (int) get_option( 'page_for_posts' );

		return (int) $match[1] === $posts_page ? $posts_page : 0;
	}

	/**
	 * Pin an unlinked entry's loc to the default language's URL shape.
	 *
	 * Unlinked (default-language) objects only: pin_sitemap_url_to_default() strips
	 * any language prefix, so it is safe only for a loc that has none.
	 *
	 * @param string                      $output      Sitemap URL entry XML.
	 * @param array<string, mixed>        $url         URL data array.
	 * @param int                         $object_id   Post or term ID.
	 * @param \PerfLocale\Enum\ObjectType $object_type Object type.
	 * @return string
	 */
	private function pin_untranslated_loc( string $output, array $url, int $object_id, \PerfLocale\Enum\ObjectType $object_type ): string {
		if ( $this->repo()->get_translations( $object_id, $object_type ) !== [] ) {
			return $output;
		}

		$hreflang = $this->hreflang();

		if ( ! $hreflang ) {
			return $output;
		}

		// The loc arrives HTML-encoded (a different escaper for posts and terms): compare the
		// decoded pair, so a no-op leaves the XML byte-identical.
		$loc     = (string) $url['loc'];
		$decoded = wp_specialchars_decode( $loc, ENT_QUOTES );
		$pinned  = $hreflang->pin_sitemap_url_to_default( $decoded );

		if ( $pinned === $decoded ) {
			return $output;
		}

		return str_replace( '<loc>' . $loc . '</loc>', '<loc>' . esc_html( $pinned ) . '</loc>', $output );
	}

	/**
	 * Build xhtml:link alternate XML for a post or term.
	 *
	 * @param int                         $object_id Post or term ID.
	 * @param \PerfLocale\Enum\ObjectType $object_type Object type.
	 * @return string XML string.
	 */
	private function get_alternates_xml( int $object_id, \PerfLocale\Enum\ObjectType $object_type = \PerfLocale\Enum\ObjectType::Post ): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		// The page's query has run, whether it was seen or not.
		remove_action( 'pre_get_terms', [ $this, 'note_page_query' ] );
		remove_action( 'pre_get_posts', [ $this, 'note_page_posts' ] );

		if ( null !== $this->page_query ) {
			$this->page       = $this->page_of( $this->page_query );
			$this->page_query = null;
		}

		$this->page?->reach( $object_type, $object_id );
		$links = $this->repo()->get_translations( $object_id, $object_type );

		if ( count( $links ) < 2 ) {
			return '';
		}

		// Per-post SEO opt-out: no alternates here, and skipped as a sibling below.
		if ( $object_type === \PerfLocale\Enum\ObjectType::Post && \PerfLocale\Helper::is_seo_excluded( $object_id ) ) {
			return '';
		}

		// Front page detection only applies to posts.
		$url_converter = null;

		if ( $object_type === \PerfLocale\Enum\ObjectType::Post ) {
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

			$url_converter = ( $is_front_page && $plugin->has( 'url_converter' ) )
				? $plugin->get( 'url_converter' )
				: null;
		}

		$slug_map = ( new \PerfLocale\Seo\SitemapRequest( $plugin->settings() ) )->served_languages();

		// Protected and noindex siblings stay out, as in SEOPress's own sitemap.
		$rule = static fn( int $id ): bool => 'yes' === get_post_meta( $id, '_seopress_robots_index', true );
		$skip = $object_type === \PerfLocale\Enum\ObjectType::Post
			? ( $this->page ?? new \PerfLocale\Seo\SitemapPage( $this->repo(), \PerfLocale\Enum\ObjectType::Post, [], 1, '_seopress_robots_index' ) )->skips( $links, $rule )
			: \PerfLocale\Seo\IndexableSibling::term_skips( $links, $this->leaves_out_term( ... ), true );

		$xml   = '';
		$count = 0;

		foreach ( $links as $link ) {
			if ( empty( $link->language_slug ) ) {
				continue;
			}

			if ( $object_type === \PerfLocale\Enum\ObjectType::Post && get_post_status( (int) $link->object_id ) !== 'publish' ) {
				continue;
			}

			if ( isset( $skip[ (int) $link->object_id ] ) || ( $object_type === \PerfLocale\Enum\ObjectType::Post && \PerfLocale\Helper::is_seo_excluded( (int) $link->object_id ) ) ) {
				continue;
			}

			if ( $url_converter ) {
				$permalink = $url_converter->convert( home_url( '/' ), $link->language_slug );
			} elseif ( $object_type === \PerfLocale\Enum\ObjectType::Term ) {
				$term_link = get_term_link( (int) $link->object_id );
				$permalink = is_wp_error( $term_link ) ? '' : $term_link;
			} else {
				$permalink = get_permalink( (int) $link->object_id );
			}

			if ( ! $permalink ) {
				continue;
			}

			$lang_obj = $slug_map[ (string) $link->language_slug ] ?? null;

			if ( ! $lang_obj ) {
				continue;
			}

			$hreflang = $this->locale_to_hreflang( $lang_obj->locale );
			$xml     .= "\t<xhtml:link rel=\"alternate\" hreflang=\"" . esc_attr( $hreflang ) . '" href="' . esc_url( $permalink ) . "\" />\n";
			++$count;
		}

		// An alternate set needs the entry itself plus at least one sibling.
		return $count > 1 ? $xml : '';
	}

	/**
	 * Convert a WordPress locale to a BCP 47 hreflang tag (`fr_FR` -> `fr-FR`, region kept).
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	private function locale_to_hreflang( string $locale ): string {
		return \PerfLocale\Helper::format_locale_as_bcp47( $locale );
	}

	/**
	 * Lazily resolve the translation group repository.
	 */
	private function repo(): \PerfLocale\Database\Repository\TranslationGroupRepository {
		if ( $this->repo === null ) {
			$cache      = \PerfLocale\Plugin::get_instance()->get( 'cache' );
			$this->repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $cache );
		}

		return $this->repo;
	}
}
