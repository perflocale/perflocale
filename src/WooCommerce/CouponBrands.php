<?php
/**
 * A coupon's "Exclude brands" list, applied to translated products.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Database\Readback;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce compares the saved brand IDs with the cart product's own brands and has no getter filter for the list, so
 * its validity filters are narrowed here. Loaded by the first stored coupon of a request; "Product brands" stays as saved.
 *
 * @internal
 * @since 1.0.8.3
 */
final class CouponBrands {

	/**
	 * Products read as having no brand: "blog|product" => the terms change marker they were read at.
	 *
	 * @var array<string, string>
	 */
	private static array $unbranded = [];

	/**
	 * Add the validity filters while brands exist and are translatable (`woocommerce_coupon_loaded`); after WooCommerce Brands (10).
	 *
	 * @return void
	 */
	public static function watch(): void {
		if ( ! taxonomy_exists( 'product_brand' ) || ! in_array( 'product_brand', Plugin::get_instance()->settings()->get_translatable_taxonomies(), true ) ) {
			return;
		}

		add_filter( 'woocommerce_coupon_is_valid', [ self::class, 'filter_coupon' ], 20, 3 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', [ self::class, 'filter_product' ], 20, 3 );
	}

	/**
	 * Refuses a coupon as WooCommerce Brands does: every line excluded, or any line for a fixed cart discount.
	 *
	 * @param mixed $valid     Validity so far.
	 * @param mixed $coupon    WC_Coupon.
	 * @param mixed $discounts WC_Discounts.
	 * @return mixed
	 */
	public static function filter_coupon( mixed $valid, mixed $coupon, mixed $discounts = null ): mixed {
		if ( ! $valid || ! self::is_class( $coupon, 'WC_Coupon' ) || ! self::is_class( $discounts, 'WC_Discounts' )
			|| ! method_exists( $coupon, 'is_type' ) || ! method_exists( $discounts, 'get_items' ) ) {
			return $valid;
		}

		$brands = self::excluded( $coupon );

		if ( null === $brands ) {
			return false;
		}

		if ( [] === $brands ) {
			return $valid;
		}

		$items = $discounts->get_items();
		$items = is_array( $items ) ? $items : [];
		$count = 0;

		foreach ( $items as $item ) {
			$count += self::matches( Scalar::prop( $item, 'product' ), $brands ) ? 1 : 0;
		}

		return count( $items ) === $count || ( $count > 0 && $coupon->is_type( 'fixed_cart' ) ) ? false : $valid;
	}

	/**
	 * No product discount for a product of an excluded brand in any language.
	 *
	 * @param mixed $valid   Validity for the product so far.
	 * @param mixed $product WC_Product.
	 * @param mixed $coupon  WC_Coupon.
	 * @return mixed
	 */
	public static function filter_product( mixed $valid, mixed $product, mixed $coupon ): mixed {
		if ( ! $valid || ! self::is_class( $coupon, 'WC_Coupon' ) ) {
			return $valid;
		}

		$brands = self::excluded( $coupon );

		return null === $brands || ( [] !== $brands && self::matches( $product, $brands ) ) ? false : $valid;
	}

	/**
	 * The excluded brand IDs with their translations, read from the meta WooCommerce Brands reads.
	 *
	 * @param object $coupon WC_Coupon.
	 * @return array<int, int>|null Null when the translations could not be read.
	 */
	private static function excluded( object $coupon ): ?array {
		$saved = get_post_meta( method_exists( $coupon, 'get_id' ) ? Scalar::int( $coupon->get_id() ) : 0, 'exclude_product_brands', true );

		if ( ! is_array( $saved ) || [] === $saved ) {
			return [];
		}

		if ( ! class_exists( 'PerfLocaleWooCommerceCoupons', false ) ) {
			require_once dirname( __DIR__, 2 ) . '/addons/woocommerce/PerfLocaleWooCommerceCoupons.php';
		}

		$brands = \PerfLocaleWooCommerceCoupons::expand( array_values( $saved ), ObjectType::Term, $coupon, true );

		return \PerfLocaleWooCommerceCoupons::is_refused( $coupon ) ? null : $brands;
	}

	/**
	 * Whether a product (a variation's parent) has one of these brands; also true when its brands could not be read.
	 *
	 * @param mixed           $product WC_Product.
	 * @param array<int, int> $brands  Brand term IDs.
	 * @return bool
	 */
	private static function matches( mixed $product, array $brands ): bool {
		if ( ! self::is_class( $product, 'WC_Product' ) || ! method_exists( $product, 'is_type' )
			|| ! method_exists( $product, 'get_parent_id' ) || ! method_exists( $product, 'get_id' ) ) {
			return false;
		}

		$own = self::brands_of( Scalar::int( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() ) );

		if ( null === $own ) {
			\PerfLocaleWooCommerceCoupons::note_unread();

			return true;
		}

		return [] !== array_intersect( $own, $brands );
	}

	/**
	 * Whether a value is an object of a WooCommerce class.
	 *
	 * @param mixed  $value Value.
	 * @param string $class Class name.
	 * @return bool
	 *
	 * @phpstan-assert-if-true object $value
	 */
	private static function is_class( mixed $value, string $class ): bool {
		return is_object( $value ) && is_a( $value, $class );
	}

	/**
	 * A product's brand term IDs. WordPress answers a failed terms query with none, so none is confirmed once.
	 *
	 * @param int $product_id Product ID.
	 * @return array<int, int>|null Null when not read.
	 */
	private static function brands_of( int $product_id ): ?array {
		global $wpdb;

		$terms = wp_get_post_terms( $product_id, 'product_brand', [ 'fields' => 'ids' ] );

		if ( is_array( $terms ) && [] !== $terms ) {
			return array_map( [ Scalar::class, 'int' ], $terms );
		}

		$key  = get_current_blog_id() . '|' . $product_id;
		$mark = Scalar::str( wp_cache_get_last_changed( 'terms' ) );

		if ( ( self::$unbranded[ $key ] ?? null ) === $mark ) {
			return [];
		}

		$rows = $wpdb instanceof \wpdb ? Readback::select(
			$wpdb,
			$wpdb->prepare(
				'SELECT tt.term_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$product_id,
				'product_brand'
			)
		) : null;

		if ( [] === $rows ) {
			self::$unbranded[ $key ] = $mark;
		}

		return null === $rows ? null : array_map( static fn( array $row ): int => Scalar::int( $row['term_id'] ?? 0 ), $rows );
	}
}
