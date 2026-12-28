<?php
/**
 * WooCommerce's shop: an archive at its page's address, and that page has another address in each language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Router\UrlConverter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cold: loaded on a Shop page or product archive, or for a link to that archive.
 */
final class ShopPage {

	/**
	 * Make the query of a Shop page the product archive's, as the archive's own rule does; WC_Query then adds the page.
	 *
	 * A static front page: WC_Query makes the archive itself, but only after it looked for a product feed, so the feed is ours.
	 * Left a page: wp-admin, a preview, one behind its password (WooCommerce prints the page's text above the products), its embed and
	 * trackback, plain permalinks (WooCommerce redirects there), a theme without WooCommerce support, and `?page_id=` or a
	 * page of its text (`/laden/2/`), which core redirects to the page's address.
	 *
	 * @param \WP_Query $query Main query, its `page_id` the Shop page of the request's language.
	 * @return void
	 */
	public static function archive( \WP_Query $query ): void {
		if ( is_admin() || ( 'page' === get_option( 'show_on_front' ) && ! $query->is_feed() ) || $query->is_preview || $query->is_embed || $query->is_trackback || ! empty( $query->query['page_id'] ) || self::int( $query->get( 'page' ) ) > 0 || ! get_option( 'permalink_structure' ) || ! wc_current_theme_supports_woocommerce_or_fse() || post_password_required( self::int( $query->get( 'page_id' ) ) ) ) { // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
			return;
		}

		foreach ( [ 'page_id', 'pagename', 'name' ] as $var ) {
			$query->set( $var, '' );
		}

		$query->set( 'post_type', 'product' );
		$query->is_page              = false;
		$query->is_singular          = false;
		$query->is_archive           = true;
		$query->is_post_type_archive = true;

		self::stamp( $query );
	}

	/**
	 * Stamp the language on a product query WC_Query made of a page, which PerfLocale's filter (priority 5) left alone.
	 *
	 * @param \WP_Query $query Main query for products, without a language.
	 * @return void
	 */
	public static function scope( \WP_Query $query ): void {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return;
		}

		// The Shop page standing in as the front page.
		$front     = self::int( get_option( 'page_on_front' ) );
		$shop_home = $front > 0 && wc_get_page_id( 'shop' ) === $front;

		// With a static front page WooCommerce makes a Shop page request a page and product archive, its page_id emptied.
		$shop_page = $query->is_page && $query->is_post_type_archive && '' === $query->get( 'page_id' );

		if ( $shop_home || $shop_page ) {
			self::stamp( $query );
		}
	}

	/**
	 * Scope a query to the request's language.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	private static function stamp( \WP_Query $query ): void {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$language = $plugin->has( 'router' ) ? $plugin->router()->get_current_language_id() : 0;

		if ( $language > 0 && ! $query->get( 'perflocale_language_id' ) ) {
			$query->set( 'perflocale_language_id', $language );
		}
	}

	/**
	 * The Shop page of this request's language, 0 without one. Not the queried object: WooCommerce before 11 leaves the
	 * post type there.
	 *
	 * @return int
	 */
	public static function id(): int {
		return class_exists( \PerfLocaleWooCommerce::class, false ) && function_exists( 'wc_get_page_id' ) ? max( 0, self::int( wc_get_page_id( 'shop' ) ) ) : 0;
	}

	/**
	 * The shop in each language: its published page, else the default language's page address in that language, with what
	 * follows the page in this request (`page/2/`, a search).
	 *
	 * @param array<int, object> $languages Languages.
	 * @param UrlConverter       $converter URL converter.
	 * @param string             $current   This request's URL.
	 * @return array<string, string> Empty when the request is not at the shop's own address in its language, or the page has no links.
	 */
	public static function alternates( array $languages, UrlConverter $converter, string $current ): array {
		$page = self::id();

		if ( 0 === $page || is_front_page() || ! get_option( 'permalink_structure' ) ) {
			return [];
		}

		$plugin = \PerfLocale\Plugin::get_instance();
		$links  = $plugin->group_repo()->get_translations( $page, \PerfLocale\Enum\ObjectType::Post );
		$urls   = [];
		_prime_post_caches( array_map( static fn( mixed $id ): int => self::int( $id ), array_column( $links, 'object_id' ) ), false, false );

		foreach ( $links as $link ) {
			$id   = is_object( $link ) ? self::int( $link->object_id ?? 0 ) : 0;
			$slug = is_object( $link ) && isset( $link->language_slug ) && is_string( $link->language_slug ) ? $link->language_slug : '';
			$url  = $id > 0 && 'publish' === get_post_status( $id ) ? get_permalink( $id ) : false;

			if ( is_string( $url ) && '' !== $slug ) {
				$urls[ $slug ] = $url;
			}
		}

		$original = $urls[ self::slug( $plugin->router()->get_default_language() ) ] ?? '';

		if ( '' === $original ) {
			return [];
		}

		$shop = [];

		foreach ( $languages as $lang ) {
			$slug          = self::slug( $lang );
			$shop[ $slug ] = $urls[ $slug ] ?? $converter->convert( $original, $slug );
		}

		// Paths only: behind a proxy the request may show another scheme or port than the site's address.
		$own   = self::path( $shop[ $plugin->router()->get_current_slug() ] ?? '' );
		$path  = self::path( $current );
		$query = explode( '?', $current, 2 )[1] ?? '';
		$tail  = substr( $path, strlen( $own ) );

		if ( '' === $own || ! str_starts_with( strtolower( $path ), strtolower( $own ) ) || ! ( '' === $tail || '/' === $tail[0] || str_ends_with( $own, '/' ) ) ) {
			return [];
		}

		$tail = ltrim( $tail, '/' );

		return array_map(
			static function ( string $url ) use ( $tail, $query ): string {
				[ $base, $lang ] = explode( '?', $url, 2 ) + [ 1 => '' ];

				return ( '' === $tail ? $base : trailingslashit( $base ) . $tail ) . rtrim( '?' . implode( '&', array_filter( [ $query, $lang ] ) ), '?' );
			},
			$shop
		);
	}

	/**
	 * `post_type_archive_link`: the product archive at the address of this language's Shop page. The type is registered
	 * at the stored page's address in every language.
	 *
	 * @param mixed $link Archive link.
	 * @param mixed $type Post type.
	 * @return mixed
	 */
	public static function link( $link, $type = '' ) {
		$archive = 'product' === $type ? get_post_type_object( 'product' )->has_archive ?? '' : '';
		$pretty  = get_option( 'permalink_structure' );

		// Plain permalinks have no archive path: the match would be a host or folder of that name.
		if ( ! is_string( $link ) || ! is_string( $archive ) || '' === $archive || ! is_string( $pretty ) || '' === $pretty ) {
			return $link;
		}

		$shop = self::int( wc_get_page_id( 'shop' ) ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
		$uri  = $shop > 0 ? urldecode( (string) get_page_uri( $shop ) ) : '';
		$at   = '' === $uri || $uri === $archive ? false : strrpos( $link, '/' . $archive );

		return false === $at ? $link : substr_replace( $link, '/' . $uri, $at, strlen( '/' . $archive ) );
	}

	/**
	 * A query var, option or id as a whole number; 0 for null or an array. Here, so that a shop view loads no Util\Scalar.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}

	/**
	 * A language's slug, '' without one.
	 *
	 * @param object|null $language Language.
	 * @return string
	 */
	private static function slug( ?object $language ): string {
		return isset( $language->slug ) && is_string( $language->slug ) ? $language->slug : '';
	}

	/**
	 * A URL's path as written.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path( string $url ): string {
		return (string) preg_replace( '#^[a-z]+://[^/?]*#i', '', explode( '?', $url, 2 )[0] );
	}
}
