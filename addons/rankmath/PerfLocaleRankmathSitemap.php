<?php
/**
 * PerfLocale Rank Math addon: sitemap alternates.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Rank Math sitemap alternates of PerfLocaleRankmath, which forwards its sitemap hooks here.
 */
final class PerfLocaleRankmathSitemap {

	/**
	 * Sitemap URL -> object type and ID, filled by capture_sitemap_entry(), read by add_sitemap_alternates().
	 *
	 * @var array<string, array{type: string, id: int}>
	 */
	private array $sitemap_object_map = [];

	/**
	 * The terms of a taxonomy sitemap page, loaded in groups.
	 *
	 * @var \PerfLocale\Seo\SitemapPage|null
	 */
	private ?\PerfLocale\Seo\SitemapPage $page = null;

	/**
	 * Whether Rank Math builds a sitemap page, not an HTML sitemap.
	 *
	 * @var bool
	 */
	private bool $building = false;

	/**
	 * Terms and posts the page lists, in its order.
	 *
	 * @var array<string, array<int, int>>
	 */
	private array $listed = [];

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
	 * Add the condition that leaves out posts of an inactive language; `p` is the posts table in Rank Math's statements.
	 *
	 * @param mixed $where     Conditions so far.
	 * @param mixed $post_type Post type listed.
	 * @return mixed
	 */
	public function exclude_inactive_language_posts( mixed $where, mixed $post_type ): mixed {
		$rule = ( new \PerfLocale\Seo\SitemapRequest( \PerfLocale\Plugin::get_instance()->settings() ) )
			->listing_condition( \PerfLocale\Enum\ObjectType::Post, [ 'p', 'ID' ], [ 'p', 'post_type' ], $post_type );

		return '' === $rule ? $where : ( is_string( $where ) ? $where : '' ) . ' AND ' . $rule;
	}

	/**
	 * Rank Math starts a sitemap page.
	 *
	 * @return void
	 */
	public function begin_page(): void {
		$this->building = true;
		$this->page?->release();
		$this->page     = null;
		$this->listed   = [];
	}

	/**
	 * Load what Rank Math reads of a page's terms while it lists them: their links and their own meta. Their translations
	 * are loaded at rendering, for the entries that are left.
	 *
	 * @param mixed $terms The page's terms.
	 * @return void
	 */
	public function prime_page_terms( mixed $terms ): void {
		$ids = \PerfLocale\Seo\SitemapPage::term_ids( $terms );
		\PerfLocale\Seo\SitemapPage::prime_links( $this->repo(), \PerfLocale\Enum\ObjectType::Term, $ids );
		\PerfLocale\Seo\SitemapPage::load_meta( $ids );
	}

	/**
	 * Load what Rank Math reads of a page's posts while it lists them: their links and the posts, whichever it leaves out.
	 *
	 * @param array<mixed> $ids Post IDs.
	 * @return void
	 */
	public function prime_page_posts( array $ids ): void {
		$ids = array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], $ids );
		\PerfLocale\Seo\SitemapPage::prime_links( $this->repo(), \PerfLocale\Enum\ObjectType::Post, $ids );

		foreach ( array_chunk( $ids, \PerfLocale\Seo\SitemapPage::ENTRIES ) as $part ) {
			_prime_post_caches( $part, false, false );
		}
	}

	/**
	 * Pin an untranslated entry's loc, then map that loc to the post or term behind it.
	 *
	 * Untyped on purpose: an empty entry drops it and Local SEO passes `[]` as the object,
	 * so a typed parameter would fatal. See docs-ai/11-code-rationale.md,
	 * "PerfLocaleRankmath: sitemap entry contract".
	 *
	 * @param array<string, mixed>|mixed $url_data Sitemap entry data, or what an earlier callback returned.
	 * @param string                     $type Object type ('post', 'term', 'user' or 'local').
	 * @param object|mixed               $object The post or term object.
	 * @return array<string, mixed>|mixed Entry data; anything else unchanged.
	 */
	public function capture_sitemap_entry( $url_data, string $type, $object ) {
		if ( ! is_array( $url_data ) || ! is_object( $object ) ) {
			return $url_data;
		}

		if ( empty( $url_data['loc'] ) ) {
			return $url_data;
		}

		if ( $type === 'term' && isset( $object->term_id ) ) {
			$this->listed[ \PerfLocale\Enum\ObjectType::Term->value ][] = (int) $object->term_id;

			// Pin BEFORE mapping so the key matches the loc Rank Math renders
			// (add_sitemap_alternates looks the entry up by its final URL).
			$url_data = $this->pin_untranslated_loc( $url_data, (int) $object->term_id, \PerfLocale\Enum\ObjectType::Term );

			$this->sitemap_object_map[ $url_data['loc'] ] = [
				'type' => 'term',
				'id'   => (int) $object->term_id,
			];
		} elseif ( $type === 'post' && isset( $object->ID ) ) {
			$this->listed[ \PerfLocale\Enum\ObjectType::Post->value ][] = (int) $object->ID;

			$url_data = $this->pin_untranslated_loc( $url_data, (int) $object->ID, \PerfLocale\Enum\ObjectType::Post );

			$this->sitemap_object_map[ $url_data['loc'] ] = [
				'type' => 'post',
				'id'   => (int) $object->ID,
			];
		}

		return $url_data;
	}

	/**
	 * Add xhtml:link alternates to a Rank Math sitemap entry's rendered XML.
	 *
	 * @param string              $output Sitemap URL entry XML.
	 * @param array<string,mixed> $url URL data array with 'loc', 'mod', 'images' keys.
	 * @return string
	 */
	public function add_sitemap_alternates( string $output, array $url ): string {
		if ( empty( $url['loc'] ) ) {
			return $output;
		}

		// Use the object map populated by capture_sitemap_entry().
		$info = $this->sitemap_object_map[ $url['loc'] ] ?? null;

		if ( ! $info ) {
			// Fallback for posts when map is empty.
			$post_id = url_to_postid( $url['loc'] );

			if ( $post_id > 0 ) {
				$info = [
					'type' => 'post',
					'id'   => $post_id,
				];
			}
		}

		if ( ! $info ) {
			return $output;
		}

		$object_type = $info['type'] === 'term'
			? \PerfLocale\Enum\ObjectType::Term
			: \PerfLocale\Enum\ObjectType::Post;

		$alternates = $this->get_alternates_xml( $info['id'], $object_type );

		if ( $alternates === '' ) {
			return $output;
		}

		return str_replace( '</url>', $alternates . '</url>', $output );
	}

	/**
	 * Pin an unlinked entry's loc to the default language's URL shape.
	 *
	 * Unlinked (default-language) objects only: pin_sitemap_url_to_default() strips
	 * any language prefix, so it is safe only for a loc that has none.
	 *
	 * @param array<string, mixed>        $url_data    Sitemap entry data.
	 * @param int                         $object_id   Post or term ID.
	 * @param \PerfLocale\Enum\ObjectType $object_type Object type.
	 * @return array<string, mixed>
	 */
	private function pin_untranslated_loc( array $url_data, int $object_id, \PerfLocale\Enum\ObjectType $object_type ): array {
		if ( $this->repo()->get_translations( $object_id, $object_type ) !== [] ) {
			return $url_data;
		}

		$hreflang = $this->hreflang();

		if ( ! $hreflang ) {
			return $url_data;
		}

		$url_data['loc'] = $hreflang->pin_sitemap_url_to_default( (string) $url_data['loc'] );

		return $url_data;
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

		// Rank Math renders after it has listed every entry.
		if ( $this->building ) {
			$this->page ??= new \PerfLocale\Seo\SitemapPage( $this->repo(), $object_type, $this->listed[ $object_type->value ] ?? [], \PerfLocale\Seo\SitemapPage::languages(), 'rank_math_robots' );
			$this->page->reach( $object_type, $object_id );
		}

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

		// Siblings Rank Math's own sitemap leaves out stay out (its object, type and global robots).
		$rule = static fn( int $id ): bool => class_exists( '\RankMath\Sitemap\Sitemap' ) && ! \RankMath\Sitemap\Sitemap::is_object_indexable( $id );
		$skip = $object_type === \PerfLocale\Enum\ObjectType::Post
			? ( $this->page ?? new \PerfLocale\Seo\SitemapPage( $this->repo(), \PerfLocale\Enum\ObjectType::Post, [], 1, 'rank_math_robots' ) )->skips( $links, $rule )
			: \PerfLocale\Seo\IndexableSibling::term_skips( $links, self::leaves_out_term( ... ), true );

		$xml   = '';
		$count = 0;

		foreach ( $links as $link ) {
			if ( empty( $link->language_slug ) ) {
				continue;
			}

			// Published translations only.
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
	 * Whether Rank Math's taxonomy sitemap leaves a term out: the checks of its Taxonomy provider (query and entry loop).
	 *
	 * @param \WP_Term $term Term.
	 * @return bool
	 */
	private static function leaves_out_term( \WP_Term $term ): bool {
		if ( ! class_exists( '\RankMath\Sitemap\Sitemap' ) || ! class_exists( '\RankMath\Helper' ) ) {
			return false;
		}

		$excluded = \RankMath\Helper::get_settings( 'sitemap.exclude_terms' );

		if ( ! \RankMath\Sitemap\Sitemap::is_object_indexable( $term, 'term' )
			|| \PerfLocale\Seo\IndexableSibling::hidden_as_empty(
				$term,
				[
					'hide_empty'   => ! \RankMath\Helper::get_settings( 'sitemap.tax_' . $term->taxonomy . '_include_empty' ),
					'hierarchical' => false,
				]
			)
			|| in_array( $term->term_id, wp_parse_id_list( is_array( $excluded ) ? $excluded : \PerfLocale\Util\Scalar::str( $excluded ) ), true ) ) {
			return true;
		}

		$canonical = \RankMath\Helper::get_term_meta( 'canonical_url', $term, $term->taxonomy );

		return $canonical && get_term_link( $term ) !== $canonical;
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
