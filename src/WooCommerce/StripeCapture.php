<?php
/**
 * Stripe's late capture of an authorized order, in the order's own currency.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Order_Handler::capture_payment() turns the order's total into cents without naming a currency, so it gets the
 * shop's. While that method itself asks, and only then, it gets the order's currency and stored total: the call stack is the guard,
 * so nothing is opened or closed. Loaded on a status change or in-person capture of a shop with Stripe. With per-language
 * currency off only an order with PerfLocale's rate stamp is answered for: another currency plugin may own the rest.
 *
 * @internal
 * @since 1.0.8.3
 */
final class StripeCapture {

	/**
	 * Whether this class reads the order: its own questions get today's answer.
	 *
	 * @var bool
	 */
	private static bool $reading = false;

	/**
	 * An order goes to processing or completed, or Stripe's in-person route runs: a capture may follow in this request.
	 *
	 * @return void
	 */
	public static function listen(): void {
		add_filter( 'woocommerce_currency', [ self::class, 'currency' ], PHP_INT_MAX );
		add_filter( 'woocommerce_order_get_total', [ self::class, 'total' ], PHP_INT_MAX, 2 );
	}

	/**
	 * `woocommerce_currency`, last: the captured order's; today's answer, logged, when the order cannot be read.
	 *
	 * @param mixed $currency Answer so far.
	 * @return mixed
	 */
	public static function currency( $currency ) {
		$captured = self::captured( 'get_stripe_amount' );

		if ( null === $captured ) {
			return $currency;
		}

		self::$reading = true;

		try {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $captured ) : null;
			$ours  = self::ours( $order );
			$code  = is_object( $order ) && method_exists( $order, 'get_currency' ) ? OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) : '';
		} catch ( \Throwable $e ) {
			$code = '';
			$ours = true;
		} finally {
			self::$reading = false;
		}

		if ( ! $ours ) {
			return $currency;
		}

		$logger = '' === $code && function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;

		if ( is_object( $logger ) && method_exists( $logger, 'warning' ) ) {
			$logger->warning( "Stripe capture: the currency of order $captured could not be read, so the shop's was used.", [ 'source' => 'perflocale' ] );
		}

		return '' === $code ? $currency : $code;
	}

	/**
	 * `woocommerce_order_get_total`, last: the stored total at the shop's own decimals. WooCommerce rounds a total while it
	 * loads the order, at the request's decimals, so on a yen request the capture gets 65 for 64.56.
	 *
	 * @param mixed $total Total so far.
	 * @param mixed $order WC_Order.
	 * @return mixed
	 */
	public static function total( $total, $order = null ) {
		return is_object( $order ) && is_a( $order, 'WC_Abstract_Order' ) && method_exists( $order, 'get_id' ) && self::captured( 'get_total' ) === $order->get_id() && self::ours( $order ) ? self::stored( $order, $total ) : $total; // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
	}

	/**
	 * Whether per-language currency is on in this request.
	 *
	 * @return bool
	 */
	private static function hooked(): bool {
		return class_exists( MultiCurrency::class, false ) && null !== MultiCurrency::$hooked;
	}

	/**
	 * Whether PerfLocale answers for this order: always with per-language currency on, else only when its rate stamp
	 * names the order's currency.
	 *
	 * @param mixed $order WC_Abstract_Order, or false when not found.
	 * @return bool
	 */
	private static function ours( $order ): bool {
		if ( self::hooked() ) {
			return true;
		}

		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'get_currency' ) ) {
			return false;
		}

		$stamp = $order->get_meta( OrderCouponRate::STAMP, true, 'edit' );
		$data  = is_string( $stamp ) ? json_decode( $stamp, true, 2 ) : null;
		$code  = is_array( $data ) ? OrderCouponRate::currency_code( $data['currency'] ?? '' ) : '';

		return '' !== $code && OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) === $code;
	}

	/**
	 * The order's stored total; $total when another plugin filtered it, or set it without saving.
	 *
	 * @param object $order WC_Abstract_Order.
	 * @param mixed  $total Total so far.
	 * @return mixed
	 */
	private static function stored( object $order, $total ) {
		if ( ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_total' ) || ! method_exists( $order, 'get_changes' ) || ! function_exists( 'wc_format_decimal' ) ) {
			return $total;
		}

		$changes = $order->get_changes();

		if ( self::number( $order->get_total( 'edit' ) ) !== self::number( $total ) || ( is_array( $changes ) && isset( $changes['total'] ) ) ) {
			return $total;
		}

		$class    = get_class( $order );
		$decimals = get_option( 'woocommerce_price_num_decimals', 2 );
		$all      = static fn() => is_scalar( $decimals ) ? absint( $decimals ) : 0;
		add_filter( 'wc_get_price_decimals', $all, PHP_INT_MAX );

		try {
			$stored = ( new $class( $order->get_id() ) )->get_total( 'edit' );
		} catch ( \Throwable $e ) {
			$stored = null;
		} finally {
			remove_filter( 'wc_get_price_decimals', $all, PHP_INT_MAX );
		}

		return is_numeric( $stored ) && (float) $stored !== self::number( $total ) ? wc_format_decimal( $stored, false, true ) : $total;
	}

	/**
	 * An amount as a number, as a cast makes it.
	 *
	 * @param mixed $amount Amount.
	 * @return float
	 */
	private static function number( $amount ): float {
		return is_scalar( $amount ) ? (float) $amount : 0.0;
	}

	/**
	 * The id of the order being captured, when the capture itself asks; null for every other question.
	 *
	 * @param string $asks The function capture_payment() asks through: get_total() or get_stripe_amount().
	 * @return int|null
	 */
	private static function captured( string $asks ): ?int {
		if ( self::$reading ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Stripe names no currency; who asks decides.
		$calls   = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 );
		$filters = 0;

		foreach ( $calls as $i => $call ) {
			// The first filter is the one answered here; a second: another plugin's callback asks.
			if ( ! isset( $call['class'] ) && 'apply_filters' === $call['function'] && ++$filters > 1 ) {
				return null;
			}

			if ( 'capture_payment' === $call['function'] && is_a( $call['class'] ?? '', 'WC_Stripe_Order_Handler', true ) ) {
				// Asked from anything else inside the capture: a mail, a hook, a further status change.
				if ( ( $calls[ $i - 1 ]['function'] ?? '' ) !== $asks ) {
					return null;
				}

				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only capture_payment()'s own argument is read: an id or the order.
				$order = debug_backtrace( 0, $i + 1 )[ $i ]['args'][0] ?? 0;
				$id    = is_object( $order ) && method_exists( $order, 'get_id' ) ? $order->get_id() : $order;

				return is_scalar( $id ) ? (int) $id : 0;
			}
		}

		return null;
	}
}
