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
	 * Page alternates without opted-out or protected siblings; null when the page itself emits none (reciprocity).
	 * The host's noindex is not read here: sibling meta is not primed, so it would cost a query per page.
	 *
	 * @param array<string, string> $urls     language slug => URL.
	 * @param int                   $post_id  Queried post ID.
	 * @param CacheManager|null     $cache    Cache manager.
	 * @param array<string, true>   $excluded Dropped language slugs, filled here.
	 * @return array<string, string>|null
	 */
	public static function page_alternates( array $urls, int $post_id, ?CacheManager $cache, array &$excluded ): ?array {
		if ( Helper::is_seo_excluded( $post_id ) || self::is_protected( $post_id ) ) {
			return null;
		}

		if ( $post_id <= 0 || ! $cache instanceof CacheManager ) {
			return $urls;
		}

		// Request-memoised links; the siblings' posts were primed by get_translations_for_current_page().
		foreach ( ( new TranslationGroupRepository( $cache ) )->get_translations( $post_id, ObjectType::Post ) as $link ) {
			$id   = self::object_id( $link );
			$slug = is_object( $link ) && isset( $link->language_slug ) && is_string( $link->language_slug ) ? $link->language_slug : '';

			if ( '' !== $slug && ( Helper::is_seo_excluded( $id ) || self::is_protected( $id ) ) ) {
				$excluded[ $slug ] = true;
				unset( $urls[ $slug ] );
			}
		}

		return $urls;
	}

	/**
	 * Sibling IDs a sitemap leaves out: a password, or noindex by the host's own sitemap rule.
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

		// One batch each for posts and meta instead of a read per sibling.
		_prime_post_caches( $ids, false, false );

		if ( null !== $noindex ) {
			update_meta_cache( 'post', $ids );
		}

		$skip = [];

		foreach ( $ids as $id ) {
			if ( self::is_protected( $id ) || ( null !== $noindex && $noindex( $id ) ) ) {
				$skip[ $id ] = true;
			}
		}

		return $skip;
	}
}
