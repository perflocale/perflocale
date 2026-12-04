<?php
/**
 * PerfLocale WooCommerce addon: coupon restriction lists.
 *
 * Loaded by PerfLocaleWooCommerce on the first non-empty coupon restriction read of a request.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coupon product and category restriction lists with every translation sibling of each listed ID.
 */
final class PerfLocaleWooCommerceCoupons {

	/**
	 * Sibling IDs by "blog|type|id", for this request (blog-keyed for switch_to_blog()).
	 *
	 * @var array<string, array<int, int>>
	 */
	private static array $siblings = [];

	/**
	 * Per copy parent, "blog|id" => serialized normalised attributes => its variation IDs, for this request.
	 *
	 * @var array<string, array<string, list<int>>>
	 */
	private static array $children = [];

	/**
	 * The IDs, then each one's siblings, without repeats (first occurrence kept).
	 * Uncached IDs are loaded 200 per prime_translations() call, so a long list costs batch reads.
	 *
	 * @param array<int, mixed>           $ids  Saved object IDs.
	 * @param \PerfLocale\Enum\ObjectType $type Post or Term.
	 * @return array<int, int>
	 */
	public static function expand( array $ids, \PerfLocale\Enum\ObjectType $type ): array {
		$ids    = array_map( 'intval', $ids );
		$prefix = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|' . $type->value . '|';
		$cold   = [];

		foreach ( $ids as $id ) {
			if ( $id > 0 && ! isset( self::$siblings[ $prefix . $id ] ) ) {
				$cold[ $id ] = $id;
			}
		}

		if ( $cold !== [] ) {
			$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository(
				\PerfLocale\Plugin::get_instance()->get( 'cache' )
			);

			foreach ( array_chunk( $cold, 200 ) as $chunk ) {
				$repo->prime_translations( $type, $chunk );

				foreach ( $chunk as $id ) {
					$list = [];

					foreach ( (array) $repo->get_translations( $id, $type ) as $link ) {
						$list[] = (int) $link->object_id;
					}

					// A variation has no links of its own: its copies are the matching variations of its parent's copies.
					if ( [] === $list && \PerfLocale\Enum\ObjectType::Post === $type && 'product_variation' === get_post_type( $id ) ) {
						$list = self::variation_copies( $id, $repo );
					}

					self::$siblings[ $prefix . $id ] = $list;
				}
			}
		}

		$out  = [];
		$seen = [];

		foreach ( $ids as $id ) {
			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$out[]       = $id;
			}
		}

		foreach ( $ids as $id ) {
			foreach ( $id > 0 ? self::$siblings[ $prefix . $id ] : [] as $sibling ) {
				if ( ! isset( $seen[ $sibling ] ) ) {
					$seen[ $sibling ] = true;
					$out[]            = $sibling;
				}
			}
		}

		return $out;
	}

	/**
	 * The variations of the parent's language copies whose attributes match this variation's, as the stock sync
	 * matches them (InventorySync::normalise_variation_attrs(): a translated attribute term reads as its original).
	 *
	 * @param int                                                    $variation_id Variation id.
	 * @param \PerfLocale\Database\Repository\TranslationGroupRepository $repo         Group repository.
	 * @return array<int, int>
	 */
	private static function variation_copies( int $variation_id, \PerfLocale\Database\Repository\TranslationGroupRepository $repo ): array {
		$parent = (int) wp_get_post_parent_id( $variation_id );
		$attrs  = $parent > 0 ? self::variation_attrs( self::product( $variation_id ) ) : null;

		if ( null === $attrs ) {
			return [];
		}

		$copies = [];

		foreach ( $repo->get_translations( $parent, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
			$copy = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $link, 'object_id' ) );

			if ( $copy > 0 && $copy !== $parent ) {
				$copies[] = $copy;
			}
		}

		if ( [] === $copies ) {
			return [];
		}

		// Built when inventory sync is off: only its attribute reader is used.
		$sync   = \PerfLocale\WooCommerce\InventorySyncHooks::instance() ?? new \PerfLocale\WooCommerce\InventorySync( \PerfLocale\Plugin::get_instance()->cache() );
		$want   = serialize( $sync->normalise_variation_attrs( $attrs, $parent ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- An in-memory key, never stored.
		$out    = [];
		$prefix = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|';
		$cold   = array_values( array_filter( $copies, static fn( int $copy ): bool => ! isset( self::$children[ $prefix . $copy ] ) ) );

		// Each copy parent's variations are read once per request, whichever of them the coupon lists.
		if ( [] !== $cold ) {
			_prime_post_caches( $cold, false, true );
		}

		foreach ( $cold as $copy ) {
			$product  = self::product( $copy );
			$children = is_object( $product ) && self::is_class( $product, 'WC_Product_Variable' ) && method_exists( $product, 'get_children' ) ? $product->get_children() : [];
			$children = is_array( $children ) ? array_values( array_filter( array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], $children ) ) ) : [];
			$index    = [];
			_prime_post_caches( $children, false, true );

			foreach ( $children as $child_id ) {
				$child = self::variation_attrs( self::product( $child_id ) );

				if ( null !== $child ) {
					$index[ serialize( $sync->normalise_variation_attrs( $child, $copy ) ) ][] = $child_id; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- An in-memory key, never stored.
				}
			}

			self::$children[ $prefix . $copy ] = $index;
		}

		foreach ( $copies as $copy ) {
			foreach ( self::$children[ $prefix . $copy ][ $want ] ?? [] as $child_id ) {
				$out[] = $child_id;
			}
		}

		return $out;
	}

	/**
	 * A variation's attributes as attribute key => value, or null for anything that is not a variation.
	 *
	 * @param mixed $product wc_get_product() answer.
	 * @return array<string, string>|null
	 */
	private static function variation_attrs( mixed $product ): ?array {
		if ( ! is_object( $product ) || ! self::is_class( $product, 'WC_Product_Variation' ) || ! method_exists( $product, 'get_attributes' ) ) {
			return null;
		}

		$attrs = [];

		foreach ( (array) $product->get_attributes() as $key => $value ) {
			$attrs[ (string) $key ] = \PerfLocale\Util\Scalar::str( $value );
		}

		return $attrs;
	}

	/**
	 * The product, or null without WooCommerce.
	 *
	 * @param int $id Product or variation id.
	 * @return mixed
	 */
	private static function product( int $id ): mixed {
		return function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
	}

	/**
	 * Whether an object is of a WooCommerce class (a string name: WooCommerce may not be loaded).
	 *
	 * @param object $value Object.
	 * @param string $class Class name.
	 * @return bool
	 */
	private static function is_class( object $value, string $class ): bool {
		return is_a( $value, $class );
	}
}
