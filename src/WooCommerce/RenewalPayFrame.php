<?php
/**
 * WooCommerce Subscriptions: a gateway takes a renewal in the renewal order's own currency.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A pay frame around `woocommerce_scheduled_subscription_payment_{gateway}`: the request has no shopper, so the shop currency
 * is the default language's, and Square asks for that one. Loaded with the payment gateways of a shop with subscriptions.
 *
 * @internal
 * @since 1.0.8.3
 */
final class RenewalPayFrame {

	/**
	 * Per running renewal, innermost last: its place in the pay-frame stack, null when nothing was pushed.
	 *
	 * @var array<int, int|null>
	 */
	private static array $open = [];

	/**
	 * `wc_payment_gateways_initialized`, last: Subscriptions loads the gateways before it fires a renewal, a retry included.
	 * Only a hook that has a callback by then: Subscriptions offers "Retry Renewal Payment" for any gateway whose hook has one.
	 *
	 * @param mixed $gateways WC_Payment_Gateways.
	 * @return void
	 */
	public static function watch( mixed $gateways ): void {
		$list = is_object( $gateways ) && method_exists( $gateways, 'payment_gateways' ) ? $gateways->payment_gateways() : [];

		foreach ( is_array( $list ) ? $list : [] as $gateway ) {
			$id = is_object( $gateway ) ? ( $gateway->id ?? '' ) : '';

			if ( is_string( $id ) && has_action( 'woocommerce_scheduled_subscription_payment_' . $id ) ) {
				add_action( 'woocommerce_scheduled_subscription_payment_' . $id, [ self::class, 'open' ], PHP_INT_MIN, 2 );
				add_action( 'woocommerce_scheduled_subscription_payment_' . $id, [ self::class, 'close' ], PHP_INT_MAX, 0 );
			}
		}
	}

	/**
	 * First on the hook.
	 *
	 * @param mixed $amount Amount to charge.
	 * @param mixed $order  Renewal order.
	 * @return void
	 */
	public static function open( mixed $amount = 0, mixed $order = null ): void {
		self::$open[] = is_object( $order ) ? OrderPayFrame::enter( $order ) : null;

		// A gateway that throws never reaches the last callback; Action Scheduler goes on with the next action.
		add_action( 'action_scheduler_failed_execution', [ self::class, 'close_all' ], PHP_INT_MIN, 0 );
		// One that ends the request leaves it to shutdown, where other plugins still work.
		add_action( 'shutdown', [ self::class, 'close_all' ], PHP_INT_MIN, 0 );
	}

	/**
	 * Last on the hook.
	 *
	 * @return void
	 */
	public static function close(): void {
		$at = array_pop( self::$open );

		if ( null !== $at ) {
			OrderPayFrame::leave( $at );
		}
	}

	/**
	 * The scheduled action failed, or the request ends.
	 *
	 * @return void
	 */
	public static function close_all(): void {
		while ( [] !== self::$open ) {
			self::close();
		}
	}
}
