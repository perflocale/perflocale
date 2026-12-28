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
	 * @var array<string, array<int>>
	 */
	private static array $siblings = [];

	/**
	 * Per copy parent, "blog|id" => serialized normalised attributes => its variation IDs, for this request.
	 *
	 * @var array<string, array<string, list<int>>>
	 */
	private static array $children = [];

	/**
	 * Coupons with a list whose translations could not be read; null until the first, when the refusal filters are added.
	 *
	 * @var \WeakMap<object, true>|null
	 */
	private static ?\WeakMap $refused = null;

	/**
	 * Whether a list or a product was not read since take_unread(): a discount may be missing from the totals.
	 *
	 * @var bool
	 */
	private static bool $unread = false;

	/**
	 * The IDs, then each one's siblings, without repeats (first occurrence kept).
	 * A failed read never grants and is not memoised: it refuses the coupon, or an exclusion list also gets the unread copies.
	 *
	 * @param array<int, mixed>           $ids     Saved object IDs.
	 * @param \PerfLocale\Enum\ObjectType $type    Post or Term.
	 * @param mixed                       $coupon  The WC_Coupon whose list this is, or null.
	 * @param bool                        $exclude Whether this is an exclusion list.
	 * @return array<int, int>
	 */
	public static function expand( array $ids, \PerfLocale\Enum\ObjectType $type, mixed $coupon = null, bool $exclude = false ): array {
		$ids     = array_map( 'intval', $ids );
		$prefix  = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|' . $type->value . '|';
		$cold    = [];
		$partial = [];

		foreach ( $ids as $id ) {
			if ( $id > 0 && ! isset( self::$siblings[ $prefix . $id ] ) ) {
				$cold[ $id ] = $id;
			}
		}

		// A refused coupon is not read again: bounded cost while reads fail.
		if ( $cold !== [] && ! self::is_refused( $coupon ) ) {
			$repo = new \PerfLocale\Database\Repository\KnownTranslationReads( \PerfLocale\Plugin::get_instance()->cache() );

			foreach ( array_chunk( $cold, 200 ) as $chunk ) {
				$repo->prime_translations( $type, $chunk );
				$linkless = [];

				foreach ( $chunk as $id ) {
					$links = $repo->known_translations( $id, $type );

					if ( null === $links ) {
						if ( self::refuse( $coupon ) ) {
							break 2;
						}

						continue;
					}

					if ( [] === $links && \PerfLocale\Enum\ObjectType::Post === $type ) {
						$linkless[] = $id;
						continue;
					}

					self::$siblings[ $prefix . $id ] = array_map( static fn( mixed $link ): int => \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $link, 'object_id' ) ), $links );
				}

				[ $posts, $read ] = self::listed_posts( $linkless );

				foreach ( $linkless as $id ) {
					if ( ! isset( $posts[ $id ] ) ) {
						if ( $read ) {
							// Deleted: kept here, core caches no missing post.
							self::$siblings[ $prefix . $id ] = [];
						} else {
							self::$unread = true;

							if ( $exclude && self::refuse( $coupon ) ) {
								break 2;
							}
						}

						continue;
					}

					// A variation has no links of its own: its copies are the matching variations of its parent's copies.
					$copies = 'product_variation' === $posts[ $id ][0] ? self::variation_copies( $id, $posts[ $id ][1], $repo ) : [ [], [] ];

					if ( null === $copies ) {
						if ( self::refuse( $coupon ) ) {
							break 2;
						}

						continue;
					}

					if ( [] !== $copies[1] ) {
						self::$unread   = true;
						$partial[ $id ] = $exclude ? array_merge( $copies[0], $copies[1] ) : $copies[0];
						continue;
					}

					self::$siblings[ $prefix . $id ] = $copies[0];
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
			foreach ( $id > 0 ? self::$siblings[ $prefix . $id ] ?? $partial[ $id ] ?? [] : [] as $sibling ) {
				if ( ! isset( $seen[ $sibling ] ) ) {
					$seen[ $sibling ] = true;
					$out[]            = $sibling;
				}
			}
		}

		return $out;
	}

	/**
	 * Type and parent of each post from one row, so neither is read apart from the other (get_post() gives no read status).
	 *
	 * @param array<int, int> $ids Post ids.
	 * @return array{0: array<int, array{0: string, 1: int}>, 1: bool} By id, a missing post left out; false when the read failed.
	 */
	private static function listed_posts( array $ids ): array {
		if ( [] === $ids ) {
			return [ [], true ];
		}

		global $wpdb;

		$posts = array_filter( wp_cache_get_multiple( $ids, 'posts' ), 'is_object' );
		$cold  = array_values( array_diff( $ids, array_keys( $posts ) ) );
		$rows  = [];

		if ( [] !== $cold ) {
			$in   = implode( ',', array_fill( 0, count( $cold ), '%d' ) );
			$rows = $wpdb instanceof \wpdb ? \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( "SELECT * FROM %i WHERE ID IN ({$in})", $wpdb->posts, ...$cold ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- %d placeholders.

			// Whole rows, kept as get_post() keeps them: the product reads that follow need them.
			/** @var array<int, \WP_Post> $fresh Plain row objects, as core's _prime_post_caches() passes them. */
			$fresh = array_map( static fn( array $row ): object => (object) $row, $rows ?? [] );
			update_post_cache( $fresh );

			foreach ( $fresh as $post ) {
				$posts[ \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $post, 'ID' ) ) ] = $post;
			}
		}

		$out = [];

		foreach ( $posts as $id => $post ) {
			$out[ (int) $id ] = [ \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $post, 'post_type' ) ), \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $post, 'post_parent' ) ) ];
		}

		return [ $out, null !== $rows ];
	}

	/**
	 * Whether a copy WooCommerce gave no product for has no post at all (a failed read is not "gone").
	 *
	 * @param int $id Copy or variation id.
	 * @return bool
	 */
	private static function is_gone( int $id ): bool {
		[ $posts, $read ] = self::listed_posts( [ $id ] );

		return $read && ! isset( $posts[ $id ] );
	}

	/**
	 * The stored variation ids of a copy WooCommerce gave none for (it answers a failed query with none too).
	 *
	 * @param int $parent Copy id.
	 * @return array<int, int>|null Null when the read failed.
	 */
	private static function stored_children( int $parent ): ?array {
		global $wpdb;

		$rows = $wpdb instanceof \wpdb ? \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')", $wpdb->posts, $parent ) ) : null;

		return null === $rows ? null : array_map( static fn( array $row ): int => \PerfLocale\Util\Scalar::int( $row['ID'] ?? 0 ), $rows );
	}

	/**
	 * The variations of the parent's language copies whose attributes match this variation's, as the stock sync
	 * matches them (InventorySync::normalise_variation_attrs(): a translated attribute term reads as its original).
	 * Only a copy whose product and variations were all read, or are gone, is indexed for the request.
	 *
	 * @param int                                                   $variation_id Variation id.
	 * @param int                                                   $parent       Its product id.
	 * @param \PerfLocale\Database\Repository\KnownTranslationReads $repo         Group repository.
	 * @return array{0: array<int, int>, 1: array<int, int>}|null The matches read and the IDs whose product read failed
	 *                                                           (all copies when this variation's failed), or null when
	 *                                                           the parent's translations could not be read.
	 */
	private static function variation_copies( int $variation_id, int $parent, \PerfLocale\Database\Repository\KnownTranslationReads $repo ): ?array {
		$product = $parent > 0 ? self::product( $variation_id ) : null;
		$failed  = $parent > 0 && ! is_object( $product );
		$attrs   = self::variation_attrs( $product );

		if ( null === $attrs && ! $failed ) {
			return [ [], [] ];
		}

		$links = $repo->known_translations( $parent, \PerfLocale\Enum\ObjectType::Post );

		if ( null === $links ) {
			return null;
		}

		$copies = [];

		foreach ( $links as $link ) {
			$copy = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $link, 'object_id' ) );

			if ( $copy > 0 && $copy !== $parent ) {
				$copies[] = $copy;
			}
		}

		if ( [] === $copies || null === $attrs ) {
			return [ [], $failed ? $copies : [] ];
		}

		// Built when inventory sync is off: only its attribute reader is used.
		$sync    = \PerfLocale\WooCommerce\InventorySyncHooks::instance() ?? new \PerfLocale\WooCommerce\InventorySync( \PerfLocale\Plugin::get_instance()->cache() );
		$want    = serialize( $sync->normalise_variation_attrs( $attrs, $parent ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- An in-memory key, never stored.
		$out     = [];
		$unread  = [];
		$partial = [];
		$prefix  = ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|';
		$cold    = array_values( array_filter( $copies, static fn( int $copy ): bool => ! isset( self::$children[ $prefix . $copy ] ) ) );

		// Each copy parent's variations are read once per request, whichever of them the coupon lists.
		if ( [] !== $cold ) {
			_prime_post_caches( $cold, true, true );
		}

		foreach ( $cold as $copy ) {
			$product = self::product( $copy );

			if ( ! is_object( $product ) ) {
				if ( self::is_gone( $copy ) ) {
					self::$children[ $prefix . $copy ] = [];
				} else {
					$unread[] = $copy;
				}

				continue;
			}

			$children = self::is_class( $product, 'WC_Product_Variable' ) && method_exists( $product, 'get_children' ) ? $product->get_children() : [];
			$children = is_array( $children ) ? array_values( array_filter( array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], $children ) ) ) : [];
			$children = [] === $children ? self::stored_children( $copy ) : $children;

			if ( null === $children ) {
				$unread[] = $copy;
				continue;
			}

			$index    = [];
			$complete = true;
			_prime_post_caches( $children, true, true );

			foreach ( $children as $child_id ) {
				$child_product = self::product( $child_id );

				if ( ! is_object( $child_product ) ) {
					if ( ! self::is_gone( $child_id ) ) {
						$unread[] = $child_id;
						$complete = false;
					}

					continue;
				}

				$child = self::variation_attrs( $child_product );

				if ( null !== $child ) {
					$index[ serialize( $sync->normalise_variation_attrs( $child, $copy ) ) ][] = $child_id; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- An in-memory key, never stored.
				}
			}

			if ( $complete ) {
				self::$children[ $prefix . $copy ] = $index;
			} else {
				$partial[ $copy ] = $index;
			}
		}

		foreach ( $copies as $copy ) {
			foreach ( ( self::$children[ $prefix . $copy ] ?? $partial[ $copy ] ?? [] )[ $want ] ?? [] as $child_id ) {
				$out[] = $child_id;
			}
		}

		return [ $out, $unread ];
	}

	/**
	 * Flag a coupon as refused; on the first flag of the request, add the refusal to WooCommerce's validity filters.
	 *
	 * @param mixed $coupon The coupon, or null.
	 * @return bool Whether a coupon was flagged.
	 */
	private static function refuse( mixed $coupon ): bool {
		self::$unread = true;

		if ( ! is_object( $coupon ) ) {
			return false;
		}

		if ( null === self::$refused ) {
			self::$refused = new \WeakMap();

			// Last, so no later callback validates a coupon whose lists were not read.
			add_filter( 'woocommerce_coupon_is_valid', [ self::class, 'filter_coupon_is_valid' ], PHP_INT_MAX, 2 );
			add_filter( 'woocommerce_coupon_is_valid_for_product', [ self::class, 'filter_coupon_is_valid_for_product' ], PHP_INT_MAX, 3 );
		}

		self::$refused[ $coupon ] = true;

		return true;
	}

	/**
	 * Note a read that failed outside these lists.
	 *
	 * @internal For CouponBrands: a product's own brands.
	 *
	 * @return void
	 */
	public static function note_unread(): void {
		self::$unread = true;
	}

	/**
	 * Whether anything was not read since the last call.
	 *
	 * @internal For PerfLocaleWooCommerceCartTotals, once per calculation.
	 *
	 * @return bool
	 */
	public static function take_unread(): bool {
		$unread       = self::$unread;
		self::$unread = false;

		return $unread;
	}

	/**
	 * Whether this coupon object was refused.
	 *
	 * @internal Also read by CouponBrands.
	 *
	 * @param mixed $coupon The coupon, or null.
	 * @return bool
	 */
	public static function is_refused( mixed $coupon ): bool {
		return is_object( $coupon ) && null !== self::$refused && isset( self::$refused[ $coupon ] );
	}

	/**
	 * Refuses a coupon whose restriction lists could not be read (WooCommerce: "Coupon is not valid.").
	 *
	 * @param mixed $valid  Validity so far.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 */
	public static function filter_coupon_is_valid( mixed $valid, mixed $coupon ): mixed {
		return self::is_refused( $coupon ) ? false : $valid;
	}

	/**
	 * No product discount from a coupon whose restriction lists could not be read.
	 *
	 * @param mixed $valid   Validity for the product so far.
	 * @param mixed $product WC_Product.
	 * @param mixed $coupon  WC_Coupon.
	 * @return mixed
	 */
	public static function filter_coupon_is_valid_for_product( mixed $valid, mixed $product, mixed $coupon ): mixed {
		return self::is_refused( $coupon ) ? false : $valid;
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
