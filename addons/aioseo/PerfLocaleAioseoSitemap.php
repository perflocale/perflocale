<?php
/**
 * PerfLocale All in One SEO addon: sitemap alternates.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The All in One SEO sitemap alternates of PerfLocaleAioseo, which forwards its sitemap hooks here.
 */
final class PerfLocaleAioseoSitemap {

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
	 * The posts of the sitemap page, loaded in groups; false when AIOSEO's last result does not hold them.
	 *
	 * @var \PerfLocale\Seo\SitemapPage|false|null
	 */
	private \PerfLocale\Seo\SitemapPage|false|null $page = null;

	/**
	 * AIOSEO's robots rows of the loaded group, by post ID; null for a post without one.
	 *
	 * @var array<int, object|null>
	 */
	private array $robots = [];

	/**
	 * An ID no post or term has, with which AIOSEO writes its exclusion list and add_conditions() finds it. Random per
	 * request: a visitor's text in another statement cannot name it.
	 *
	 * @var int
	 */
	private int $anchor = 0;

	/**
	 * Condition by the pattern of the exclusion it goes before.
	 *
	 * @var array<string, string>
	 */
	private array $conditions = [];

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
	 * Leave out what belongs to an inactive language. AIOSEO takes IDs only, too many on a large site, and also drops the
	 * posts of an excluded term: the condition goes into its statements instead.
	 *
	 * @param mixed                       $ids  IDs AIOSEO leaves out.
	 * @param \PerfLocale\Enum\ObjectType $type Post or term.
	 * @return mixed
	 */
	public function exclude_inactive_language( mixed $ids, \PerfLocale\Enum\ObjectType $type ): mixed {
		if ( ! is_array( $ids ) ) {
			return $ids;
		}

		$post = \PerfLocale\Enum\ObjectType::Post === $type;
		$rule = ( new \PerfLocale\Seo\SitemapRequest( \PerfLocale\Plugin::get_instance()->settings() ) )
			->listing_condition( $type, $post ? [ 'p', 'ID' ] : [ 't', 'term_id' ], $post ? [ 'p', 'post_type' ] : [ 'tt', 'taxonomy' ], 'any' );

		if ( '' === $rule ) {
			return $ids;
		}

		if ( [] === $this->conditions ) {
			$this->anchor = -random_int( intdiv( PHP_INT_MAX, 2 ), PHP_INT_MAX );
			add_filter( 'query', [ $this, 'add_conditions' ] );
		}

		// Up to 4.9.7 AIOSEO looks excluded terms up in a sub-select.
		$column = $post ? '\bp`?\.`?ID`? NOT IN \(' : '\bt`?\.`?term_id`? NOT IN\s*\((?:\s*SELECT [^()]*\()?';

		$this->conditions[ '/`?' . $column . "[^()]*(?<![\\w-])'?" . $this->anchor . '\b[^()]*\)/' ] = $rule;

		$ids[] = $this->anchor;

		return $ids;
	}

	/**
	 * Put the condition before the exclusion list in AIOSEO's SELECT statements; every other statement stays as it is.
	 *
	 * @param mixed $sql Statement.
	 * @return mixed
	 */
	public function add_conditions( mixed $sql ): mixed {
		if ( ! is_string( $sql ) || ! str_contains( $sql, (string) $this->anchor ) || 0 !== strncasecmp( ltrim( $sql ), 'SELECT', 6 ) ) {
			return $sql;
		}

		foreach ( $this->conditions as $pattern => $rule ) {
			$sql = preg_replace_callback( $pattern, static fn( array $found ): string => $rule . ' AND ' . $found[0], $sql ) ?? $sql;
		}

		return $sql;
	}

	/**
	 * Add alternate language URLs to AIOSEO sitemap entries.
	 *
	 * @param array<string, mixed>|mixed $entry Sitemap entry.
	 * @param int                        $post_id Post ID.
	 * @param string                     $post_type Post type.
	 * @param string                     $type Object type label from AIOSEO (optional).
	 * @return array<string, mixed>|mixed Entry, unchanged when it is not an
	 *                                    entry array.
	 */
	public function add_sitemap_alternates( $entry, int $post_id, string $post_type, string $type = 'post' ) {
		// Untyped on purpose: a falsy return drops an AIOSEO sitemap entry, so an earlier
		// callback can pass one, and a typed parameter would fatal. See
		// docs-ai/11-code-rationale.md, "PerfLocaleAioseo: sitemap filter contract".
		if ( ! is_array( $entry ) ) {
			return $entry;
		}

		// AIOSEO also fires this for BuddyPress pseudo post types (`bp-activity` ...), whose
		// ids are not post ids: alternates and the loc pin would be wrong for them.
		if ( ! post_type_exists( $post_type ) ) {
			return $entry;
		}

		return $this->build_sitemap_languages( $entry, $post_id, \PerfLocale\Enum\ObjectType::Post );
	}

	/**
	 * Add alternate language URLs to AIOSEO taxonomy sitemap entries.
	 *
	 * @param array<string, mixed>|mixed $entry Sitemap entry.
	 * @param int                        $term_id Term ID.
	 * @param string                     $taxonomy Taxonomy name.
	 * @param string                     $type Object type identifier.
	 * @return array<string, mixed>|mixed Entry, unchanged when it is not an
	 *                                    entry array.
	 */
	public function add_taxonomy_sitemap_alternates( $entry, int $term_id, string $taxonomy, string $type ) {
		// Untyped on purpose: same exclusion contract as add_sitemap_alternates().
		if ( ! is_array( $entry ) ) {
			return $entry;
		}

		return $this->build_sitemap_languages( $entry, $term_id, \PerfLocale\Enum\ObjectType::Term );
	}

	/**
	 * Build language alternates for an AIOSEO sitemap entry.
	 *
	 * @param array<string, mixed>        $entry Sitemap entry.
	 * @param int                         $object_id Post or term ID.
	 * @param \PerfLocale\Enum\ObjectType $object_type Object type.
	 * @return array<string, mixed>
	 */
	private function build_sitemap_languages( array $entry, int $object_id, \PerfLocale\Enum\ObjectType $object_type ): array {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( $object_type === \PerfLocale\Enum\ObjectType::Post ) {
			$this->reach_post( $object_id );
		}

		$links = $this->repo()->get_translations( $object_id, $object_type );

		if ( $links === [] ) {
			// Unlinked = default-language content, but its loc carries the request host, so
			// in host modes every language host would list it. Pinning is safe only because
			// an unlinked loc has no language prefix for pin_sitemap_url_to_default() to strip.
			return $this->pin_untranslated_loc( $entry );
		}

		if ( count( $links ) < 2 ) {
			return $entry;
		}

		// Per-post SEO opt-out: no alternates here, and skipped as a sibling below.
		if ( $object_type === \PerfLocale\Enum\ObjectType::Post && \PerfLocale\Helper::is_seo_excluded( $object_id ) ) {
			return $entry;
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

		// Protected and noindex siblings stay out, as in AIOSEO's own sitemap.
		$skip = $object_type === \PerfLocale\Enum\ObjectType::Post
			? \PerfLocale\Seo\IndexableSibling::sitemap_skips( $links, $this->noindex_rule( $links ) )
			: \PerfLocale\Seo\IndexableSibling::term_skips( $links, self::leaves_out_term( ... ) );

		$languages = [];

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

			$lang_obj = $slug_map[ (string) $link->language_slug ] ?? null;

			if ( $permalink && $lang_obj ) {
				$hreflang    = $this->locale_to_hreflang( $lang_obj->locale );
				$languages[] = [
					'language' => $hreflang,
					'location' => $permalink,
				];
			}
		}

		if ( count( $languages ) > 1 ) {
			$entry['languages'] = $languages;
		}

		return $entry;
	}

	/**
	 * Whether AIOSEO's taxonomy sitemap leaves a term out: the checks of Sitemap\Query::terms().
	 *
	 * @param \WP_Term $term Term.
	 * @return bool
	 */
	private static function leaves_out_term( \WP_Term $term ): bool {
		$helpers  = function_exists( 'aioseo' ) ? aioseo()->sitemap->helpers : null;
		$excluded = is_object( $helpers ) && method_exists( $helpers, 'excludedTerms' ) ? \PerfLocale\Util\Scalar::str( $helpers->excludedTerms() ) : '';

		// Not wp_parse_id_list(): it would turn exclude_inactive_language()'s negative entry into a term ID.
		return in_array( $term->term_id, array_map( 'intval', explode( ',', $excluded ) ), true )
			|| \PerfLocale\Seo\IndexableSibling::hidden_as_empty( $term, [], true );
	}

	/**
	 * Load an entry's group. AIOSEO hands over a page's posts nowhere: they are its database class's last result, checked
	 * by the entry itself. Without them each entry reads its own.
	 *
	 * @param int $post_id The entry's post.
	 * @return void
	 */
	private function reach_post( int $post_id ): void {
		if ( null === $this->page || ( $this->page && ! $this->page->lists( $post_id ) ) ) {
			$db   = function_exists( 'aioseo' ) ? ( aioseo()->core->db ?? null ) : null;
			$rows = is_object( $db ) && method_exists( $db, 'result' ) ? $db->result() : [];
			$ids  = array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], array_column( is_array( $rows ) ? $rows : [], 'ID' ) );

			$this->end_page();
			add_filter( 'aioseo_sitemap_posts', [ $this, 'end_page' ] );
			$this->page = in_array( $post_id, $ids, true ) ? new \PerfLocale\Seo\SitemapPage( $this->repo(), \PerfLocale\Enum\ObjectType::Post, $ids, \PerfLocale\Seo\SitemapPage::languages() ) : false;
		}

		if ( $this->page && $this->page->reach( \PerfLocale\Enum\ObjectType::Post, $post_id ) ) {
			$rows         = $this->robots_rows( array_values( $this->page->group() ) );
			$this->robots = null === $rows ? [] : $rows + array_fill_keys( $this->page->group(), null );
		}
	}

	/**
	 * `aioseo_sitemap_posts`, after a page's last post: free its group and look for the next page's posts anew. One job can
	 * render several pages.
	 *
	 * @param mixed $entries The page's entries.
	 * @return mixed Unchanged.
	 */
	public function end_page( $entries = [] ) {
		remove_filter( 'aioseo_sitemap_posts', [ $this, 'end_page' ] );

		if ( $this->page ) {
			$this->page->release();
		}

		$this->page   = null;
		$this->robots = [];

		return $entries;
	}

	/**
	 * AIOSEO's robots columns of posts; it has no API for them.
	 *
	 * @param array<int, int> $ids Post IDs.
	 * @return array<int, object>|null By post ID; null when the read failed.
	 */
	private function robots_rows( array $ids ): ?array {
		global $wpdb;

		$read = \PerfLocale\Database\Readback::select(
			$wpdb,
			$wpdb->prepare(
				'SELECT post_id, robots_default, robots_noindex FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from the list.
				...array_merge( [ $wpdb->prefix . 'aioseo_posts' ], $ids )
			)
		);
		$rows = [];

		foreach ( $read ?? [] as $row ) {
			$rows[ \PerfLocale\Util\Scalar::int( $row['post_id'] ) ] = (object) $row;
		}

		return null === $read ? null : $rows;
	}

	/**
	 * AIOSEO's sitemap robots rule (Sitemap\Query) for the siblings, from one aioseo_posts read; a failed read skips all.
	 *
	 * @param object[] $links Translation links.
	 * @return \Closure(int): bool
	 */
	private function noindex_rule( array $links ): \Closure {
		$ids  = array_map( static fn( object $link ): int => (int) $link->object_id, $links );
		$rows = $this->page && $this->page->current() && [] === array_diff_key( array_flip( $ids ), $this->robots ) ? $this->robots : $this->robots_rows( $ids );

		if ( null === $rows ) {
			return static fn( int $id ): bool => true;
		}

		$home    = function_exists( 'aioseo' ) ? (int) aioseo()->helpers->getHomePageId() : 0;
		$helpers = function_exists( 'aioseo' ) ? aioseo()->sitemap->helpers : null;

		return static function ( int $id ) use ( $rows, $home, $helpers ): bool {
			if ( $id === $home ) {
				return false;
			}

			$row      = $rows[ $id ] ?? null;
			$noindex  = null !== $row && null !== $row->robots_noindex ? (int) $row->robots_noindex : null;
			$default  = null !== $row && null !== $row->robots_default ? (int) $row->robots_default : null;
			$type_off = is_object( $helpers ) && method_exists( $helpers, 'isPostTypeEffectivelyNoindexed' ) && $helpers->isPostTypeEffectivelyNoindexed( (string) get_post_type( $id ) );

			// A noindex type lists only posts set to index explicitly; other types drop only an explicit noindex.
			return $type_off ? ! ( 0 === $default && 0 === $noindex ) : ( null !== $noindex && 0 !== $noindex && 1 !== $default );
		};
	}

	/**
	 * Pin an unlinked entry's loc to the default language's URL shape.
	 *
	 * @param array<string, mixed> $entry Sitemap entry.
	 * @return array<string, mixed>
	 */
	private function pin_untranslated_loc( array $entry ): array {
		if ( empty( $entry['loc'] ) ) {
			return $entry;
		}

		$hreflang = $this->hreflang();

		if ( ! $hreflang ) {
			return $entry;
		}

		$entry['loc'] = $hreflang->pin_sitemap_url_to_default( (string) $entry['loc'] );

		return $entry;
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
	 *
	 * @return \PerfLocale\Database\Repository\TranslationGroupRepository
	 */
	private function repo(): \PerfLocale\Database\Repository\TranslationGroupRepository {
		if ( $this->repo === null ) {
			$cache      = \PerfLocale\Plugin::get_instance()->get( 'cache' );
			$this->repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $cache );
		}

		return $this->repo;
	}
}
