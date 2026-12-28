<?php
/**
 * WooCommerce inventory sync: a sale that lands while a product translation is created leaves a stock drift flag.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The checks only a create or a stock change of a product without a known copy makes. Flags for Check stock, repairs nothing.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class StockCreateRace {

	/**
	 * After WooCommerce's own stock statement: a copy linked since this request read the links may hold the stock of
	 * before or after it, so the change is not replayed. A create after this read copies the new stock.
	 *
	 * @param mixed         $id     Product or variation whose stock changed.
	 * @param mixed         $anchor The product the links are on: $id, or the variation's parent.
	 * @param InventorySync $sync   The stock mirror.
	 * @return void
	 */
	public static function flag_new_copies( mixed $id, mixed $anchor, InventorySync $sync ): void {
		$id     = \PerfLocale\Util\Scalar::int( $id );
		$anchor = \PerfLocale\Util\Scalar::int( $anchor );

		if ( $sync->is_sync_opted_out( $id, $anchor !== $id ? $anchor : 0 ) ) {
			return;
		}

		$rows = self::rows(
			'SELECT l.object_id FROM %i l INNER JOIN %i own ON own.group_id = l.group_id WHERE own.object_id = %d AND own.type = %s AND l.object_id <> %d',
			[ Schema::table( 'translation_links' ), Schema::table( 'translation_links' ), $anchor, 'post', $anchor ]
		);

		if ( [] === $rows ) {
			return;
		}

		$copies = array_map( static fn( object $row ): int => is_numeric( $row->object_id ?? null ) ? (int) $row->object_id : 0, array_values( $rows ?? [] ) );

		require_once __DIR__ . '/OptOutMemo.php';
		$stored = null !== $rows ? OptOutMemo::stored( $copies ) : null;
		$copies = array_values( array_filter( $copies, static fn( int $copy ): bool => null === $stored || ! $sync->is_sync_opted_out( $copy, 0, $stored ) ) );

		if ( [] !== $copies || null === $stored ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			// A variation's copy is not known here: the variation itself is named.
			StockDriftFlag::note( $anchor === $id ? array_merge( $copies, [ $id ] ) : [ $id ] );
		}
	}

	/**
	 * After a create cloned the variations: pairs whose stored stock differs, or was not read, are flagged.
	 *
	 * @param array<int, int> $pairs  Source variation id => its clone's id, both managing their stock.
	 * @param int             $source Source product.
	 * @param int             $copy   The new translation.
	 * @param InventorySync   $sync   The stock mirror.
	 * @return void
	 */
	public static function flag_unequal( array $pairs, int $source, int $copy, InventorySync $sync ): void {
		if ( [] === $pairs || ! $sync->sync_enabled() || $sync->is_sync_opted_out( $source, 0 ) || $sync->is_sync_opted_out( $copy, 0 ) ) {
			return;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;

		$ids   = array_merge( array_keys( $pairs ), array_values( $pairs ) );
		$rows  = self::rows( 'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY meta_id DESC', [ $wpdb->postmeta, '_stock', ...$ids ] );
		$stock = [];

		// The lowest meta_id last: the row WordPress reads.
		foreach ( $rows ?? [] as $row ) {
			// An empty stock is copied as 0.
			$value = '' === ( $row->meta_value ?? '' ) ? 0 : $row->meta_value;

			if ( is_numeric( $row->post_id ?? null ) && is_numeric( $value ) ) {
				$stock[ (int) $row->post_id ] = (float) $value;
			}
		}

		$drift = [];

		foreach ( $pairs as $from => $to ) {
			if ( ! isset( $stock[ $from ], $stock[ $to ] ) || $stock[ $from ] !== $stock[ $to ] ) {
				array_push( $drift, $to, $from );
			}
		}

		if ( [] !== $drift ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( $drift );
		}
	}

	/**
	 * Rows past every cache; null when the read failed.
	 *
	 * @param literal-string $sql  Query.
	 * @param array<mixed>   $args Its values.
	 * @return array<\stdClass>|null
	 */
	private static function rows( string $sql, array $args ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		// HyperDB/LudicrousDB: the writer, not a replica that may lag behind.
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Past the cache on purpose; prepared here.
		$ran = $wpdb->query( $wpdb->prepare( $sql, ...$args ) ?? '' );

		return false === $ran || '' !== $wpdb->last_error ? null : (array) $wpdb->last_result;
	}

	/**
	 * Whether a set_stock carries no quantity: WooCommerce announces every new product, tracked or not. Only a save that
	 * switches stock tracking off clears a known one.
	 *
	 * @param object $product Product or variation of the set_stock.
	 * @return bool
	 */
	public static function announces_no_stock( object $product ): bool {
		return method_exists( $product, 'get_stock_quantity' ) && method_exists( $product, 'get_changes' ) && null === $product->get_stock_quantity() && false !== ( ( (array) $product->get_changes() )['manage_stock'] ?? null );
	}
}
