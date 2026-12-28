<?php
/**
 * WooCommerce inventory sync: a language copy's `outofstock` catalog term follows its stored stock status.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The part of WooCommerce's update_visibility() a status written past WC_Product::save() misses. Loaded only when the
 * sync changed a copy's stock status. The sync only notes the product (later()): the terms are written once every copy
 * has its stock and the stock lock is released, so a slow or failing term write costs no copy its sale.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class StockStatusTerm {

	/** Term writes tried until the term and the status agree. */
	private const TRIES = 3;

	/** Products holding the term per hidden() window. */
	private const WINDOW = 500;

	/**
	 * Another stored status (the first row, as follow() reads; none counts as no other), and a translation group.
	 * Scalar subqueries: MySQL turns EXISTS into a semi-join that starts from every product's `_stock_status` row.
	 */
	private const APART = "AND ( SELECT m.meta_value FROM %i m WHERE m.post_id = tr.object_id AND m.meta_key = '_stock_status' ORDER BY m.meta_id LIMIT 1 ) <> 'outofstock' AND ( SELECT l.object_id FROM %i l WHERE l.object_id = tr.object_id AND l.type = 'post' LIMIT 1 ) IS NOT NULL";

	/** WooCommerce's functions that change the stock of several lines in a row. */
	private const LOOPS = [ 'wc_reduce_stock_levels', 'wc_increase_stock_levels', 'wc_restock_refunded_items' ];

	/**
	 * Products whose term is due, blog id => product id => whether a write was started.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private static array $due = [];

	/**
	 * Whether drain() runs: a sale a listener makes meanwhile is picked up by it.
	 *
	 * @var bool
	 */
	private static bool $draining = false;

	/**
	 * Whether the callbacks of drain() are attached.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Note a product or variation whose stored stock status just changed.
	 *
	 * @param int $product_id Product or variation id.
	 * @return void
	 */
	public static function later( int $product_id ): void {
		self::$due[ get_current_blog_id() ][ $product_id ] = false;

		if ( self::$hooked ) {
			return;
		}

		self::$hooked = true;

		// One change, or a save that opened a stock change without one: after StockChangeLock released it (11, 10).
		foreach ( [ 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_update_product', 'woocommerce_update_product_variation' ] as $hook ) {
			add_action( $hook, [ self::class, 'drain' ], 12, 0 );
		}

		// An order after its last line, a refund, one queued action of a long worker.
		add_action( 'woocommerce_reduce_order_stock', [ self::class, 'drain_order' ], PHP_INT_MIN, 0 );
		add_action( 'woocommerce_restore_order_stock', [ self::class, 'drain_order' ], PHP_INT_MIN, 0 );

		foreach ( [ 'woocommerce_refund_created', 'action_scheduler_after_execute', 'action_scheduler_failed_execution' ] as $hook ) {
			add_action( $hook, [ self::class, 'drain' ], 12, 0 );
		}

		// What a throw or an exit left; after the rollups (5).
		add_action( 'shutdown', [ self::class, 'drain_rest' ], 6, 0 );
	}

	/**
	 * Write the due terms, unless a stock change or a loop over an order's lines is still going on: its end calls again.
	 *
	 * @return void
	 */
	public static function drain(): void {
		self::run( 0 );
	}

	/**
	 * drain() in the action WooCommerce fires inside its loop function, after the last line.
	 *
	 * @return void
	 */
	public static function drain_order(): void {
		self::run( 1 );
	}

	/**
	 * drain() at the end of the request, whatever was left open.
	 *
	 * @return void
	 */
	public static function drain_rest(): void {
		self::$draining = false;
		self::run( null );
	}

	/**
	 * Write the due terms, each product once; one whose write ended the request before is left to Check stock.
	 *
	 * @param int|null $loops Loop functions the caller itself runs in; more of them wait. Null: nothing waits.
	 * @return void
	 */
	private static function run( ?int $loops ): void {
		if ( self::$draining || [] === self::$due || ( null !== $loops && self::waits( $loops ) ) ) {
			return;
		}

		self::$draining = true;

		try {
			while ( [] !== self::$due ) {
				$blog = (int) array_key_first( self::$due );
				$work = static function () use ( $blog ): void {
					while ( [] !== ( self::$due[ $blog ] ?? [] ) ) {
						$id      = (int) array_key_first( self::$due[ $blog ] );
						$started = self::$due[ $blog ][ $id ];

						self::$due[ $blog ][ $id ] = true;

						if ( $started ) {
							self::note( $id );
						} else {
							self::follow( $id );
						}

						// Not when its status changed again meanwhile.
						if ( true === ( self::$due[ $blog ][ $id ] ?? null ) ) {
							unset( self::$due[ $blog ][ $id ] );
						}
					}
				};

				if ( get_current_blog_id() === $blog ) {
					$work();
				} else {
					require_once __DIR__ . '/StockDriftFlag.php';
					StockDriftFlag::on_blog( $blog, $work ) || StockDriftFlag::note_on( $blog, array_keys( self::$due[ $blog ] ?? [] ) );
				}

				unset( self::$due[ $blog ] );
			}
		} finally {
			self::$draining = false;
		}
	}

	/**
	 * Whether a stock change is open, or more of WooCommerce's loops over an order's lines run than $loops.
	 *
	 * Read from the call stack: WooCommerce fires no action when a loop starts, and one ended by a throw fires none at all.
	 *
	 * @param int $loops Loops the caller runs in.
	 * @return bool
	 */
	private static function waits( int $loops ): bool {
		if ( class_exists( StockChangeLock::class, false ) && StockChangeLock::busy() ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only while a term is due.
		return count( array_intersect( array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ), self::LOOPS ) ) > $loops;
	}

	/**
	 * Site Health asks for Check stock, which tries this product again. Never throws.
	 *
	 * @param int $product_id Product or variation id.
	 * @return void
	 */
	private static function note( int $product_id ): void {
		try {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( [], [ $product_id ] );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Add or remove `outofstock`, and no other term, as the stored status says. Never throws: an order goes on whatever a
	 * listener of the term write does.
	 *
	 * @param int $product_id Product or variation.
	 * @return bool Whether a term was written and both agree now.
	 */
	public static function follow( int $product_id ): bool {
		try {
			$wrote = self::settle( $product_id );
		} catch ( \Throwable $e ) {
			$wrote = null;
		}

		if ( null === $wrote ) {
			self::note( $product_id );
		}

		return true === $wrote;
	}

	/**
	 * follow(): null when unread or still apart.
	 *
	 * Both are read again after each write: whoever writes last, a sale or a restock at the same moment, leaves the term
	 * of the final status.
	 *
	 * @param int $product_id Product or variation.
	 * @return bool|null Whether a term was written.
	 */
	private static function settle( int $product_id ): ?bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || ! taxonomy_exists( 'product_visibility' ) ) {
			return false;
		}

		$sql     = $wpdb->prepare(
			"SELECT m.meta_value AS status, ( SELECT COUNT(*) FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN %i t ON t.term_id = tt.term_id
				WHERE tr.object_id = m.post_id AND tt.taxonomy = 'product_visibility' AND t.slug = 'outofstock' ) AS held
			 FROM %i m WHERE m.post_id = %d AND m.meta_key = '_stock_status' ORDER BY m.meta_id LIMIT 1",
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$wpdb->terms,
			$wpdb->postmeta,
			$product_id
		);
		$wrote   = false;
		$product = null;

		for ( $try = 0; ; ++$try ) {
			$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

			// Deleted meanwhile.
			if ( [] === $rows ) {
				return false;
			}

			if ( null === $rows ) {
				return null;
			}

			$product ??= function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			$out       = self::sold_out( $product, \PerfLocale\Util\Scalar::str( $rows[0]['status'] ?? '' ) );

			if ( ( \PerfLocale\Util\Scalar::int( $rows[0]['held'] ?? 0 ) > 0 ) === $out ) {
				break;
			}

			if ( self::TRIES === $try ) {
				return null;
			}

			$wrote = true;

			if ( $out ) {
				wp_add_object_terms( $product_id, 'outofstock', 'product_visibility' );
			} else {
				wp_remove_object_terms( $product_id, 'outofstock', 'product_visibility' );
			}
		}

		// The shop's category and brand counts; from 11.2 WooCommerce counts on the term write itself.
		if ( $wrote && 'product' === get_post_type( $product_id ) && function_exists( 'wc_recount_after_stock_change' ) && version_compare( \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( WC(), 'version' ) ), '11.2.0', '<' ) ) { // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
			wc_recount_after_stock_change( $product_id );

			// Brands are counted by their own class there.
			$brands = [ $GLOBALS['WC_Brands'] ?? null, 'recount_after_stock_change' ];
			is_callable( $brands ) && $brands( $product_id );
		}

		return $wrote;
	}

	/**
	 * Whether WooCommerce would give the product the term for this stored status: update_visibility() asks
	 * get_stock_status(), which a plugin may filter or a product type override (a bundle with a sold-out part).
	 *
	 * @param mixed  $product The product; anything else: only the stored status counts.
	 * @param string $stored  Stored status, read past the caches.
	 * @return bool
	 */
	private static function sold_out( mixed $product, string $stored ): bool {
		if ( ! $product instanceof \WC_Product || '' === $stored ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			return 'outofstock' === $stored;
		}

		if ( $stored !== $product->get_stock_status( 'edit' ) ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			// A copy: WooCommerce may hand out a kept object.
			$product = clone $product; // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			$product->set_stock_status( $stored ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		}

		return 'outofstock' === $product->get_stock_status(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
	}

	/**
	 * Products of translation groups that hold `outofstock` although their stored status is another: one window of the
	 * products that hold the term, so the read grows with the sold-out ones, not with the catalogue.
	 *
	 * @param int $after Product id the window starts after.
	 * @return array{ids: list<int>, next: int|null} Null `next`: the last window.
	 * @throws \RuntimeException When a read fails.
	 */
	public static function hidden( int $after ): array {
		$window = self::ids( self::holding( 'tr.object_id AS id', 'AND tr.object_id > %d ORDER BY tr.object_id LIMIT %d' ), [ $after, self::WINDOW ] );

		if ( [] === $window ) {
			return [ 'ids' => [], 'next' => null ];
		}

		return [
			'ids'  => self::ids( self::holding( 'tr.object_id AS id', self::APART . ' AND tr.object_id > %d AND tr.object_id <= %d ORDER BY tr.object_id' ), [ $after, max( $window ) ] ),
			'next' => count( $window ) < self::WINDOW ? null : max( $window ),
		];
	}

	/**
	 * How many products hidden() would find in all; 0 when the read failed.
	 *
	 * @return int
	 */
	public static function count_hidden(): int {
		try {
			return self::ids( self::holding( 'COUNT(*) AS id', self::APART ), [] )[0] ?? 0;
		} catch ( \RuntimeException $e ) {
			return 0;
		}
	}

	/**
	 * A SELECT over the products that hold the term.
	 *
	 * @param literal-string $columns Column list.
	 * @param literal-string $rest    Conditions, order and limit.
	 * @return literal-string With the placeholders ids() fills.
	 */
	private static function holding( string $columns, string $rest ): string {
		return "SELECT {$columns} FROM %i tr WHERE tr.term_taxonomy_id = ( SELECT MIN( tt.term_taxonomy_id ) FROM %i tt JOIN %i t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_visibility' AND t.slug = 'outofstock' ) {$rest}";
	}

	/**
	 * The `id` column of a holding() statement.
	 *
	 * @param literal-string $sql  Statement.
	 * @param list<int>      $args Its numbers.
	 * @return list<int>
	 * @throws \RuntimeException When the read fails.
	 */
	private static function ids( string $sql, array $args ): array {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$tables = array_merge( [ $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ], str_contains( $sql, self::APART ) ? [ $wpdb->postmeta, \PerfLocale\Database\Schema::table( 'translation_links' ) ] : [] );
		$sql    = $wpdb->prepare( $sql, ...array_merge( $tables, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Literals of this class.
		$rows   = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			throw new \RuntimeException( 'The products hidden from the shop could not be read.' );
		}

		return array_map( static fn( array $row ): int => \PerfLocale\Util\Scalar::int( $row['id'] ?? 0 ), $rows );
	}
}
