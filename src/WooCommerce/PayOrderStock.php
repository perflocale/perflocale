<?php
/**
 * Paying for an existing order: the order's lines of language copies count against their one shared stock.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Enum\ObjectType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce checks a failed order's stock per stock id; copies share one. Loaded on the pay-order checks only.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class PayOrderStock {

	/**
	 * The hold-sum query WooCommerce built during held(), or null when it built none.
	 *
	 * @var string|null
	 */
	private static ?string $held_sql = null;

	/**
	 * Each order's lines summed per stock id, with the items and quantities they were read from.
	 *
	 * @var \WeakMap<object, array{0: mixed, 1: array<int, float>}>|null
	 */
	private static ?\WeakMap $sums = null;

	/**
	 * Filters `woocommerce_pay_order_product_has_enough_stock` (pay page and Store API order route).
	 *
	 * @param mixed $enough  WooCommerce's verdict for this stock id alone.
	 * @param mixed $product Product of the order line.
	 * @param mixed $order   Order being paid.
	 * @return mixed False when the order's lines of the shared stock need more than is left.
	 */
	public static function has_enough_stock( mixed $enough, mixed $product = null, mixed $order = null ): mixed {
		$product = self::wc_object( $product, 'WC_Product' );
		$order   = self::wc_object( $order, 'WC_Order' );

		if ( ! $enough || null === $product || null === $order || ! self::enabled()
			|| ! method_exists( $product, 'get_stock_managed_by_id' ) || ! method_exists( $product, 'get_stock_quantity' ) ) {
			return $enough;
		}

		// The copies first: a product without one costs no read of the order's lines.
		$stock_id = self::int_of( $product->get_stock_managed_by_id() );
		$anchor   = 'product_variation' === get_post_type( $stock_id ) ? (int) wp_get_post_parent_id( $stock_id ) : $stock_id;
		$plugin   = \PerfLocale\Plugin::get_instance();
		$links    = $anchor > 0 ? $plugin->group_repo()->get_translations( $anchor, ObjectType::Post ) : [];

		if ( count( $links ) < 2 ) {
			// Only a read that ran proves "no copies": a failed one stores nothing (StockLockGate).
			if ( $plugin->has( 'cache' ) && is_array( $plugin->cache()->get_static( 'translations_' . ObjectType::Post->value . '_' . $anchor, 'perflocale_trans' ) ) ) {
				return $enough;
			}

			// Unknown copies refuse, unless the order has one stock id: WooCommerce summed all of it.
			return count( self::lines( $order ) ) < 2 ? $enough : false;
		}

		$lines  = self::lines( $order );
		$group  = InventorySyncHooks::instance()?->stock_group( $stock_id ) ?? [ $stock_id ];
		$needed = 0.0;

		foreach ( $group as $id ) {
			$needed += $lines[ $id ] ?? 0.0;
		}

		// No other copy in the order: WooCommerce's verdict stands.
		if ( $needed <= ( $lines[ $stock_id ] ?? 0.0 ) ) {
			return $enough;
		}

		$held = self::held( $product, self::int_of( method_exists( $order, 'get_id' ) ? $order->get_id() : 0 ) );

		// Unknown holds refuse; WooCommerce shows its own out-of-stock message.
		return null !== $held && self::float_of( $product->get_stock_quantity() ) >= $held + $needed ? $enough : false;
	}

	/**
	 * The order's units per stock id, as WooCommerce sums them; read again only when its items or their quantities changed.
	 *
	 * @param object $order WC_Order.
	 * @return array<int, float>
	 */
	private static function lines( object $order ): array {
		$items = method_exists( $order, 'get_items' ) ? $order->get_items() : [];

		$state = [ $items, array_map( static fn( mixed $item ): mixed => is_object( $item ) && method_exists( $item, 'get_quantity' ) ? $item->get_quantity() : null, is_array( $items ) ? $items : [] ) ];

		self::$sums ??= new \WeakMap();
		$known        = self::$sums[ $order ] ?? null;

		if ( null !== $known && $known[0] === $state ) {
			return $known[1];
		}

		$lines = [];

		foreach ( is_iterable( $items ) ? $items : [] as $item ) {
			$product = is_object( $item ) && method_exists( $item, 'get_product' ) && method_exists( $item, 'get_quantity' ) ? self::wc_object( $item->get_product(), 'WC_Product' ) : null;

			if ( null !== $product && method_exists( $product, 'get_stock_managed_by_id' ) ) {
				$id           = self::int_of( $product->get_stock_managed_by_id() );
				$lines[ $id ] = ( $lines[ $id ] ?? 0.0 ) + self::float_of( $item->get_quantity() );
			}
		}

		self::$sums[ $order ] = [ $state, $lines ];

		return $lines;
	}

	/**
	 * Note the hold-sum query, last on `woocommerce_query_for_reserved_stock`.
	 *
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public static function note_held_query( mixed $query ): mixed {
		self::$held_sql = is_string( $query ) ? $query : '';

		return $query;
	}

	/**
	 * Whether inventory sync is on (the instance exists only while it is registered).
	 *
	 * @return bool
	 */
	private static function enabled(): bool {
		return (bool) InventorySyncHooks::instance()?->sync_enabled();
	}

	/**
	 * Other orders' holds on the group (WooCommerce's sum, widened by InventorySync), or null when that read failed.
	 *
	 * @param object $product  WC_Product of the line.
	 * @param int    $order_id Order whose own holds are left out.
	 * @return float|null
	 */
	private static function held( object $product, int $order_id ): ?float {
		global $wpdb;

		if ( ! function_exists( 'wc_get_held_stock_quantity' ) ) {
			return null;
		}

		self::$held_sql = null;
		add_filter( 'woocommerce_query_for_reserved_stock', [ self::class, 'note_held_query' ], PHP_INT_MAX, 1 );

		try {
			$held = self::float_of( wc_get_held_stock_quantity( $product, $order_id ) );
		} finally {
			remove_filter( 'woocommerce_query_for_reserved_stock', [ self::class, 'note_held_query' ], PHP_INT_MAX );
		}

		// No query: holds are off. Else it ran last; a SUM answers one row, a failed or lost read none.
		if ( null === self::held_sql() ) {
			return $held;
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		return '' === (string) $wpdb->last_error && 1 === count( (array) $wpdb->last_result ) ? $held : null;
	}

	/**
	 * The noted hold-sum query, read through a call: held()'s reset does not decide it.
	 *
	 * @return string|null
	 */
	private static function held_sql(): ?string {
		return self::$held_sql;
	}

	/**
	 * A WooCommerce object of the named class, else null (by name: PHPStan has no WooCommerce classes; never autoloads).
	 *
	 * @param mixed  $value      Value.
	 * @param string $class_name Class name.
	 * @return object|null
	 */
	private static function wc_object( mixed $value, string $class_name ): ?object {
		return is_object( $value ) && is_a( $value, $class_name ) ? $value : null;
	}

	/**
	 * A WooCommerce number as int, as an (int) cast reads a scalar or null.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function int_of( mixed $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}

	/**
	 * A WooCommerce number as float, as a (float) cast reads a scalar or null.
	 *
	 * @param mixed $value Value.
	 * @return float
	 */
	private static function float_of( mixed $value ): float {
		return is_scalar( $value ) ? (float) $value : 0.0;
	}
}
