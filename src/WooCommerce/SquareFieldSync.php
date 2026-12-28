<?php
/**
 * WooCommerce Square: a product pulled from Square is copied to its translations.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Square's import writes prices straight to post meta, so the save that follows lists no change and note_crud_update()
 * records none. Loaded by Square's sync job only.
 *
 * @internal
 * @since 1.0.8.3
 */
final class SquareFieldSync {

	/**
	 * Products and variations Square wrote that are not copied yet, per blog: ID => the prices it stored.
	 *
	 * @var array<int, array{products?: array<int, array{0: string, 1: string}>, variations?: array<int, array{0: string, 1: string}>}>
	 */
	private static array $pending = [];

	/**
	 * `wc_square_job_runner`, first.
	 *
	 * @return void
	 */
	public static function open(): void {
		// Not a variable product: Square has no price and no SKU for it, and stores empty ones.
		add_action( 'woocommerce_square_process_product_meta_simple', [ self::class, 'note_product' ] );
		add_action( 'woocommerce_square_save_product_variation', [ self::class, 'note_variation' ] );
		add_action( 'wc_square_updated_product_from_square', [ self::class, 'copy' ], 10, 0 );

		// Square can store a price and then give the product up, or the job can throw: it does not send that price again.
		add_action( 'wc_square_job_runner', [ self::class, 'copy' ], PHP_INT_MAX, 0 );
		add_action( 'action_scheduler_failed_execution', [ self::class, 'copy' ], 10, 0 );
	}

	/**
	 * Square stored a product's meta.
	 *
	 * @param mixed $id Product ID.
	 * @return void
	 */
	public static function note_product( $id ): void {
		if ( is_numeric( $id ) ) {
			self::$pending[ get_current_blog_id() ]['products'][ (int) $id ] = self::prices( (int) $id );
		}
	}

	/**
	 * Square stored a variation's meta.
	 *
	 * @param mixed $id Variation ID.
	 * @return void
	 */
	public static function note_variation( $id ): void {
		if ( is_numeric( $id ) ) {
			self::$pending[ get_current_blog_id() ]['variations'][ (int) $id ] = self::prices( (int) $id );
		}
	}

	/**
	 * Regular and sale price as stored now.
	 *
	 * @param int $id Product or variation ID.
	 * @return array{0: string, 1: string}
	 */
	private static function prices( int $id ): array {
		return [ \PerfLocale\Util\Scalar::str( get_post_meta( $id, '_regular_price', true ) ), \PerfLocale\Util\Scalar::str( get_post_meta( $id, '_sale_price', true ) ) ];
	}

	/**
	 * The noted products that still hold the price Square stored: it can roll one back, or have no price for it.
	 *
	 * @param array<int, array{0: string, 1: string}> $noted Product or variation ID => prices().
	 * @return list<int>
	 */
	private static function kept( array $noted ): array {
		$ids = [];

		foreach ( $noted as $id => $prices ) {
			// A rollback leaves the meta cache as it was.
			wp_cache_delete( $id, 'post_meta' );

			if ( '' !== $prices[0] && self::prices( $id ) === $prices ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Copy what Square stored, under the rules of every other product save (price sync, opt-outs, managed stock).
	 *
	 * @return void
	 */
	public static function copy(): void {
		$blog    = get_current_blog_id();
		$pending = self::$pending[ $blog ] ?? [];
		$sync    = [] !== $pending ? InventorySyncHooks::instance() : null;

		unset( self::$pending[ $blog ] );

		if ( null === $sync ) {
			return;
		}

		$sync->fields()->sync_stored( self::kept( $pending['products'] ?? [] ), self::kept( $pending['variations'] ?? [] ) );
	}
}
