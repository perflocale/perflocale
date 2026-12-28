<?php
/**
 * WooCommerce inventory sync: a copy's wc_product_meta_lookup columns below WooCommerce 10.8.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Below WooCommerce 10.8 (no per-product lookup rebuild), InventorySync::refresh_product_lookup() sets the columns its
 * sibling writes change on a copy's EXISTING lookup row; required on first use.
 */
final class LegacyLookupRow {

	/**
	 * Set sku, GTIN (WC 9.1+), min/max price, onsale, stock_status and the tax columns on the product's existing row; never INSERTs.
	 *
	 * stock_status matters beyond catalog filters: WooCommerce derives a variable parent's status from its children's
	 * rows (child_has_stock_status), so a stale variation row would undo the status just synced.
	 *
	 * @param \WC_Product $product    Product whose lookup row to refresh.
	 * @param int         $product_id Its ID.
	 * @return void
	 */
	public static function update( \WC_Product $product, int $product_id ): void {
		global $wpdb;

		try {
			if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_price' ) ) {
				// WooCommerce reads the range through the price filters: without a language's currency here.
				$was                      = MultiCurrency::$store_job;
				MultiCurrency::$store_job = true;

				try {
					$min = $product->get_variation_price( 'min' );
					$max = $product->get_variation_price( 'max' );
				} finally {
					MultiCurrency::$store_job = $was;
				}
			} else {
				$min = $product->get_price( 'edit' );
				$max = $min;
			}

			$tax = self::tax_meta( $product_id );

			// The meta cache can read '' after a failed SELECT: no row update without a checked read.
			if ( null === $tax ) {
				self::mark( $product_id );

				return;
			}

			[ $tax_status, $tax_class ] = $tax;

			// The GTIN column ships with the accessor (WC 9.1 adds both in one
			// migration), so method_exists doubles as the column-presence
			// probe - a fixed SQL naming the column would error on WC < 9.1.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Targeted refresh of WC's lookup row; no WC API exists for this on older versions.
			if ( method_exists( $product, 'get_global_unique_id' ) ) {
				$done = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i
						SET sku = %s, global_unique_id = %s, min_price = %f, max_price = %f, onsale = %d, stock_status = %s, tax_status = %s, tax_class = %s
						WHERE product_id = %d',
						$wpdb->prefix . 'wc_product_meta_lookup',
						(string) $product->get_sku( 'edit' ),
						(string) $product->get_global_unique_id( 'edit' ),
						(float) ( '' === $min ? 0 : $min ),
						(float) ( '' === $max ? 0 : $max ),
						$product->is_on_sale( 'edit' ) ? 1 : 0,
						(string) $product->get_stock_status( 'edit' ),
						$tax_status,
						$tax_class,
						$product->get_id()
					)
				);
			} else {
				$done = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i
						SET sku = %s, min_price = %f, max_price = %f, onsale = %d, stock_status = %s, tax_status = %s, tax_class = %s
						WHERE product_id = %d',
						$wpdb->prefix . 'wc_product_meta_lookup',
						(string) $product->get_sku( 'edit' ),
						(float) ( '' === $min ? 0 : $min ),
						(float) ( '' === $max ? 0 : $max ),
						$product->is_on_sale( 'edit' ) ? 1 : 0,
						(string) $product->get_stock_status( 'edit' ),
						$tax_status,
						$tax_class,
						$product->get_id()
					)
				);
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( false === $done ) {
				self::mark( $product_id );
			}

			// WooCommerce skips its own lookup write when the row equals this cached copy (class-wc-data-store-wp.php).
			wp_cache_delete( 'lookup_table', 'object_' . $product_id );
		} catch ( \Throwable $e ) {
			// A missing lookup table (very old WC) or an accessor error never breaks the sync: the meta is already
			// correct; only the derived row stays stale.
			unset( $e );
		}
	}

	/**
	 * Mark a copy whose row may hold stale tax columns: on the tax list, which a later save of the product clears.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return void
	 */
	private static function mark( int $product_id ): void {
		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::note( [], [], [ $product_id ] );
	}

	/**
	 * Raw `_tax_status` and `_tax_class`, as WooCommerce fills the columns (a variation stores 'parent', no status), read
	 * past the meta cache; null when the read failed.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array{0: string, 1: string}|null
	 */
	private static function tax_meta( int $product_id ): ?array {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN (%s, %s) ORDER BY meta_id', $wpdb->postmeta, $product_id, '_tax_status', '_tax_class' );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$values = [];

		foreach ( $rows as $row ) {
			$key = \PerfLocale\Util\Scalar::str( $row['meta_key'] ?? '' );

			$values[ $key ] ??= \PerfLocale\Util\Scalar::str( $row['meta_value'] ?? '' );
		}

		return [ $values['_tax_status'] ?? '', $values['_tax_class'] ?? '' ];
	}
}
