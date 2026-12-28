<?php
/**
 * WooCommerce multi-currency: a background job or wp-admin request that reads and writes stored prices.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps MultiCurrency on the store currency while Square's sync job, an ajax action or an ability below runs; loaded for
 * those and when any ability runs.
 *
 * @internal
 * @since 1.0.8.3
 */
final class StoreCurrencyJob {

	/** Ajax actions of wp-admin on the store's own money: stored product prices and the sales widget; each one ends its request. */
	private const STORE_ACTIONS = [
		'inline-save',
		'woocommerce_load_variations',
		'woocommerce_add_variation',
		'woocommerce_bulk_edit_variations',
		'woocommerce_do_ajax_product_export',
		'woocommerce_do_ajax_product_import',
		'woocommerce_load_status_widget',
	];

	/** WooCommerce's abilities that answer with stored prices, coupon amounts, store totals or the store's currency; an order's keep its money. */
	public const STORE_ABILITIES = [
		'woocommerce/products-query',
		'woocommerce/product-create',
		'woocommerce/product-update',
		'woocommerce/coupons-query',
		'woocommerce/coupon-create',
		'woocommerce/coupon-update',
		'woocommerce/customers-query',
		'woocommerce/store-settings-get',
	];

	/**
	 * Abilities running now, outermost first: name and the flag before it.
	 *
	 * @var list<array{0: string, 1: bool}>
	 */
	private static array $abilities = [];

	/**
	 * `admin_init` of an admin-ajax request by someone who edits products.
	 *
	 * @return void
	 */
	public static function watch_product_requests(): void {
		foreach ( self::STORE_ACTIONS as $action ) {
			add_action( 'wp_ajax_' . $action, [ self::class, 'open_request' ], PHP_INT_MIN, 0 );
		}
	}

	/**
	 * One of these actions, first; the flag ends with the request.
	 *
	 * @return void
	 */
	public static function open_request(): void {
		MultiCurrency::$store_job = true;
	}

	/**
	 * `wc_square_job_runner`, first.
	 *
	 * @return void
	 */
	public static function open(): void {
		MultiCurrency::$store_job = true;

		add_action( 'wc_square_job_runner', [ self::class, 'close' ], PHP_INT_MAX, 0 );
		// A job that throws never reaches its last callback; Action Scheduler goes on with the next action.
		add_action( 'action_scheduler_failed_execution', [ self::class, 'close' ], PHP_INT_MIN, 0 );
	}

	/**
	 * The job has ended or failed.
	 *
	 * @return void
	 */
	public static function close(): void {
		MultiCurrency::$store_job = false;
	}

	/**
	 * `wp_before_execute_ability`: until this ability has answered.
	 *
	 * @param mixed $name Ability name.
	 * @return void
	 */
	public static function open_ability( $name ): void {
		if ( ! is_string( $name ) || ! in_array( $name, self::STORE_ABILITIES, true ) ) {
			return;
		}

		self::$abilities[]        = [ $name, MultiCurrency::$store_job ];
		MultiCurrency::$store_job = true;

		if ( is_wp_version_compatible( '7.1' ) ) {
			// Also runs for an error and for an exception, which WordPress turns into one.
			add_filter( 'wp_ability_execute_result', [ self::class, 'close_ability' ], PHP_INT_MAX, 2 );
			return;
		}

		// Older WordPress names no end of a failed ability: the request's answer is the end then.
		add_action( 'wp_after_execute_ability', [ self::class, 'after_ability' ], PHP_INT_MIN, 1 );
		add_filter( 'rest_post_dispatch', [ self::class, 'close_abilities' ], PHP_INT_MIN, 1 );
	}

	/**
	 * `wp_ability_execute_result`, last: the flag is again what it was before this ability.
	 *
	 * @param mixed $result Result, passed through.
	 * @param mixed $name   Ability name.
	 * @return mixed
	 */
	public static function close_ability( $result, $name = '' ) {
		$at = array_search( $name, array_reverse( array_column( self::$abilities, 0 ), true ), true );

		if ( false !== $at ) {
			MultiCurrency::$store_job = self::$abilities[ $at ][1];
			self::$abilities          = array_slice( self::$abilities, 0, $at );
		}

		return $result;
	}

	/**
	 * `wp_after_execute_ability`: close_ability() as an action.
	 *
	 * @param mixed $name Ability name.
	 * @return void
	 */
	public static function after_ability( $name ): void {
		self::close_ability( null, $name );
	}

	/**
	 * `rest_post_dispatch`: no ability runs any more.
	 *
	 * @param mixed $response Response, passed through.
	 * @return mixed
	 */
	public static function close_abilities( $response ) {
		if ( [] !== self::$abilities ) {
			MultiCurrency::$store_job = self::$abilities[0][1];
			self::$abilities          = [];
		}

		return $response;
	}
}
