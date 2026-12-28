<?php
/**
 * Which order asks WooCommerce for the price decimals.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the order object that rounds an amount: WooCommerce passes no order with the question. Holds nothing.
 *
 * @internal
 * @since 1.0.8.3
 */
final class OrderAsker {

	/** WC_AJAX methods of the order screen: they change the order the form names, or print its table. Each checks its nonce and `edit_shop_orders` first. */
	private const ORDER_SCREEN = [ 'refund_line_items', 'add_order_fee', 'add_order_item', 'add_order_shipping', 'add_order_tax', 'add_coupon_discount', 'remove_order_coupon', 'remove_order_item', 'remove_order_tax', 'calc_line_taxes', 'save_order_items', 'load_order_items' ];

	/**
	 * Whether stored_currency() is reading its order: a question that asks is not answered with that order again.
	 *
	 * @var bool
	 */
	private static bool $reading = false;

	/**
	 * An order object is about to be made: loading this class is all MultiCurrency waits for.
	 *
	 * @param mixed $value Filtered value, passed through.
	 * @return mixed
	 */
	public static function arm( $value ) {
		return $value;
	}

	/**
	 * As arm(), for an action: the order screen's refund is about to run.
	 *
	 * @return void
	 */
	public static function arm_refund(): void {}

	/**
	 * Currency of the order whose method asks.
	 *
	 * @return string|null '' while the order has none; null when no order asks, or a hook's callback, a product, a cart or a price conversion below it.
	 *                     The order screen asks for the order its form names.
	 */
	public static function currency(): ?string {
		// A short look first: the asker is near, and a request can be deep.
		foreach ( [ 16, 0 ] as $limit ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The only place that knows the order.
			$calls = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, $limit );

			$hooks = 0;

			foreach ( $calls as $i => $call ) {
				// The first hook is the question itself. Code in a hook of the order works in the request's currency.
				if ( 'WP_Hook' === ( $call['class'] ?? '' ) && 'apply_filters' === $call['function'] && ++$hooks > 1 ) {
					return null;
				}

				if ( MultiCurrency::class === ( $call['class'] ?? '' ) && 'filter_price_decimals' !== $call['function'] ) {
					return null;
				}

				$asker = $call['object'] ?? null;

				if ( $asker instanceof \WC_Abstract_Order ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
					return self::currency_of( $asker ) ?? '';
				}

				if ( self::computes_refunds( $call['class'] ?? '' ) ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only this method's own arguments are read: the order is one of them.
					foreach ( debug_backtrace( 0, $i + 1 )[ $i ]['args'] ?? [] as $order ) {
						if ( $order instanceof \WC_Abstract_Order ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
							return self::currency_of( $order ) ?? '';
						}
					}
				}

				if ( in_array( $call['function'], self::ORDER_SCREEN, true ) && is_a( $call['class'] ?? '', 'WC_AJAX', true ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification -- Checked by the method before it asks.
					return self::stored_currency( isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
				}

				if ( 'wc_create_refund' === $call['function'] && ! isset( $call['class'] ) ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only this function's own argument is read: it names the order.
					$args = debug_backtrace( 0, $i + 1 )[ $i ]['args'][0] ?? null;

					return self::stored_currency( is_array( $args ) ? $args['order_id'] ?? 0 : 0 );
				}

				if ( $asker instanceof \WC_Product || $asker instanceof \WC_Cart ) { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
					return null;
				}
			}

			if ( count( $calls ) < $limit ) {
				break;
			}
		}

		return null;
	}

	/**
	 * Currency of an order WooCommerce names by id and handles outside the order object.
	 *
	 * @param mixed $id Order id.
	 * @return string|null Null when there is no such order.
	 */
	private static function stored_currency( $id ): ?string {
		$id = is_scalar( $id ) ? absint( $id ) : 0;

		if ( self::$reading || 0 === $id || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		self::$reading = true;

		try {
			$order = wc_get_order( $id );

			return is_object( $order ) ? self::currency_of( $order ) : null;
		} finally {
			self::$reading = false;
		}
	}

	/**
	 * Stored currency of an order.
	 *
	 * @param object $order Order.
	 * @return string|null '' while it has none; null when it cannot be read.
	 */
	private static function currency_of( object $order ): ?string {
		$code = method_exists( $order, 'get_currency' ) ? $order->get_currency( 'edit' ) : null;

		return is_string( $code ) ? $code : null;
	}

	/**
	 * Whether a class of WooCommerce computes refunds outside the order object: REST v3 and v4 (one engine, another namespace before 11.4) and the ability.
	 *
	 * @param string $name Class of a caller.
	 * @return bool
	 */
	private static function computes_refunds( string $name ): bool {
		return str_ends_with( $name, '\\Refunds\\DataUtils' ) || in_array( $name, [ 'WC_REST_Order_Refunds_Controller', 'Automattic\\WooCommerce\\Internal\\Abilities\\Domain\\OrderRefundCreate' ], true );
	}
}
