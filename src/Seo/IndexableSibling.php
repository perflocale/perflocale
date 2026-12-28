<?php
/**
 * Which translation siblings hreflang and sitemap alternates may list.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on an hreflang cache miss or a sitemap request only, never on a cached page view.
 */
final class IndexableSibling {

	/**
	 * Whether a post has a password. The output is cached for every visitor, so never post_password_required().
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_protected( int $post_id ): bool {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return $post instanceof \WP_Post && '' !== $post->post_password;
	}

	/**
	 * A translation link's object ID; 0 for a malformed row.
	 *
	 * @param mixed $link Link row.
	 * @return int
	 */
	private static function object_id( mixed $link ): int {
		return is_object( $link ) && isset( $link->object_id ) && is_numeric( $link->object_id ) ? (int) $link->object_id : 0;
	}

	/**
	 * A translation link's language slug; '' for a malformed row.
	 *
	 * @param mixed $link Link row.
	 * @return string
	 */
	private static function language_slug( mixed $link ): string {
		return is_object( $link ) && isset( $link->language_slug ) && is_string( $link->language_slug ) ? $link->language_slug : '';
	}

	/**
	 * The post whose alternates this request names: the queried one of a singular page, the Shop page on the shop. 0 on any
	 * other listing, a term filter on the shop too: the queried id is a term's there.
	 *
	 * @param int $queried_id Queried object ID.
	 * @return int
	 */
	public static function page_id( int $queried_id ): int {
		if ( is_singular() ) {
			return $queried_id;
		}

		return is_post_type_archive( 'product' ) && ! get_queried_object() instanceof \WP_Term ? \PerfLocale\WooCommerce\ShopPage::id() : 0;
	}

	/**
	 * Languages whose version of this request's page opted out of SEO; null when the page itself did.
	 *
	 * @return array<string, true>|null
	 */
	public static function opted_out_slugs(): ?array {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$post_id = self::page_id( (int) get_queried_object_id() );
		$slugs   = [];

		if ( Helper::is_seo_excluded( $post_id ) ) {
			return null;
		}

		foreach ( $post_id > 0 && $plugin->has( 'group_repo' ) ? $plugin->group_repo()->get_translations( $post_id, ObjectType::Post ) : [] as $link ) {
			$slug = self::language_slug( $link );

			if ( '' !== $slug && Helper::is_seo_excluded( self::object_id( $link ) ) ) {
				$slugs[ $slug ] = true;
			}
		}

		return $slugs;
	}

	/**
	 * Page alternates without opted-out or protected siblings; null when the page itself emits none (reciprocity).
	 * The host's noindex is not read here: sibling meta is not primed, so it would cost a query per page.
	 *
	 * @param array<string, string> $urls     language slug => URL.
	 * @param int                   $post_id  Queried object ID.
	 * @param CacheManager|null     $cache    Cache manager.
	 * @param array<string, true>   $excluded Dropped language slugs, filled here.
	 * @return array<string, string>|null
	 */
	public static function page_alternates( array $urls, int $post_id, ?CacheManager $cache, array &$excluded ): ?array {
		$post_id = self::page_id( $post_id );

		if ( Helper::is_seo_excluded( $post_id ) || self::is_protected( $post_id ) ) {
			return null;
		}

		if ( $post_id <= 0 || ! $cache instanceof CacheManager ) {
			return $urls;
		}

		// Request-memoised links; the siblings' posts were primed by get_translations_for_current_page().
		foreach ( ( new TranslationGroupRepository( $cache ) )->get_translations( $post_id, ObjectType::Post ) as $link ) {
			$id   = self::object_id( $link );
			$slug = self::language_slug( $link );

			if ( '' !== $slug && ( Helper::is_seo_excluded( $id ) || self::is_protected( $id ) ) ) {
				$excluded[ $slug ] = true;
				unset( $urls[ $slug ] );
			}
		}

		return $urls;
	}

	/**
	 * Sibling IDs a sitemap leaves out: a password, noindex by the host's own sitemap rule, or a post that was not read.
	 *
	 * @param object[]                   $links   Translation links (object_id).
	 * @param (callable(int): bool)|null $noindex Host rule; null when the sitemap has none.
	 * @return array<int, true>
	 */
	public static function sitemap_skips( array $links, ?callable $noindex = null ): array {
		$ids = [];

		foreach ( $links as $link ) {
			$ids[] = self::object_id( $link );
		}

		// One batch instead of a read per sibling.
		_prime_post_caches( $ids, false, false );

		$skip = [];

		foreach ( $ids as $id ) {
			if ( ! get_post( $id ) instanceof \WP_Post || self::is_protected( $id ) || ( null !== $noindex && $noindex( $id ) ) ) {
				$skip[ $id ] = true;
			}
		}

		return $skip;
	}

	/**
	 * Sibling term IDs a taxonomy sitemap leaves out: by the host's own rule, or a term that was not read.
	 *
	 * @param array<mixed>             $links Translation links (object_id).
	 * @param callable(\WP_Term): bool $skip  Host rule.
	 * @param bool                     $meta  Whether the rule reads term meta.
	 * @return array<int, true>
	 */
	public static function term_skips( array $links, callable $skip, bool $meta = false ): array {
		$ids = [];

		foreach ( $links as $link ) {
			$ids[] = self::object_id( $link );
		}

		// One batch each for terms and meta instead of a read per sibling.
		_prime_term_caches( $ids, false );

		$skips = [];

		if ( $meta ) {
			SitemapPage::load_meta( $ids, $skips );
		}

		foreach ( $ids as $id ) {
			$term = get_term( $id );

			if ( ! $term instanceof \WP_Term || ( ! isset( $skips[ $id ] ) && $skip( $term ) ) ) {
				$skips[ $id ] = true;
			}
		}

		return $skips;
	}

	/**
	 * Term query arguments with include and exclude as ID lists, exclude_tree resolved into exclude. Once per page: a
	 * large category tree is slow to read per sibling.
	 *
	 * @param array<string, mixed> $args     The host's term query arguments.
	 * @param string               $taxonomy Taxonomy.
	 * @return array<string, mixed>
	 */
	public static function term_args( array $args, string $taxonomy ): array {
		$ids = static fn( string $key ): array => empty( $args[ $key ] ) ? [] : wp_parse_id_list( is_array( $args[ $key ] ) ? $args[ $key ] : \PerfLocale\Util\Scalar::str( $args[ $key ] ) );
		$out = [ $ids( 'exclude' ), $ids( 'exclude_tree' ) ];

		foreach ( $out[1] as $root ) {
			$below = get_term_children( $root, $taxonomy );
			$out[] = is_array( $below ) ? array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], $below ) : [];
		}

		return [
			'include' => $ids( 'include' ),
			'exclude' => array_merge( ...$out ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- The host's own term argument, only compared here.
		] + $args;
	}

	/**
	 * Whether a sitemap's term query leaves a term out by its ID: WP_Term_Query's rule, where include wins over exclude.
	 *
	 * @param \WP_Term             $term Term.
	 * @param array<string, mixed> $args term_args().
	 * @return bool
	 */
	public static function left_out_by_id( \WP_Term $term, array $args ): bool {
		$include = (array) ( $args['include'] ?? [] );

		return [] !== $include ? ! in_array( $term->term_id, $include, true ) : in_array( $term->term_id, (array) ( $args['exclude'] ?? [] ), true );
	}

	/**
	 * Whether a sitemap's term query leaves a term out as empty: WP_Term_Query's rule for the arguments the host lists with.
	 *
	 * @param \WP_Term             $term     Term.
	 * @param array<string, mixed> $args     The host's hide_empty and hierarchical (core's defaults: both true).
	 * @param bool                 $children Whether only a direct child with posts keeps an empty parent, not any descendant.
	 * @return bool
	 */
	public static function hidden_as_empty( \WP_Term $term, array $args, bool $children = false ): bool {
		if ( $term->count > 0 || ! ( $args['hide_empty'] ?? true ) ) {
			return false;
		}

		$below = ( $args['hierarchical'] ?? true ) ? get_term_children( $term->term_id, $term->taxonomy ) : [];

		foreach ( is_array( $below ) ? $below : [] as $id ) {
			$child = get_term( \PerfLocale\Util\Scalar::int( $id ), $term->taxonomy );

			if ( $child instanceof \WP_Term && $child->count > 0 && ( ! $children || $child->parent === $term->term_id ) ) {
				return false;
			}
		}

		return true;
	}
}
