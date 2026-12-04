<?php
/**
 * The order currency's exchange rate for coupons WooCommerce re-applies to an existing order.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Binds the order's rate to each coupon object recalculate_coupons() applies; MultiCurrency reads it first.
 * Loaded only by woocommerce_order_recalculate_coupons_coupon_object and the checkout hooks that stamp the order's rate.
 *
 * @internal
 */
final class OrderCouponRate {

	/**
	 * Order meta: the currency, rate and base that priced the order at checkout, as JSON.
	 */
	public const STAMP = '_perflocale_order_rate';

	/**
	 * Rate and order-currency decimals by the coupon object WooCommerce applies to the order.
	 *
	 * @var \WeakMap<object, array{0: float, 1: int}>|null
	 */
	private static ?\WeakMap $rates = null;

	/**
	 * Bind the order's rate to the coupon about to be re-applied (late priority: the object WooCommerce applies).
	 *
	 * @param mixed $coupon Coupon object.
	 * @param mixed $code   Coupon code.
	 * @param mixed $item   Coupon order item.
	 * @param mixed $order  Order being recalculated.
	 * @return mixed The coupon, unchanged.
	 * @throws \Exception WC_Data_Exception (400 on REST) when no single rate is known: thrown before calculate_totals().
	 */
	public static function bind( $coupon, $code = '', $item = null, $order = null ) {
		$object = self::wc_object( $coupon, 'WC_Coupon' );

		if ( null === $object ) {
			return $coupon;
		}

		try {
			$bound = self::order_rate( $order, $code, $item );
		} catch ( \Throwable $e ) {
			$bound = null;
		}

		if ( null === $bound ) {
			$wc_order = self::wc_object( $order, 'WC_Abstract_Order' );
			$id       = null !== $wc_order && method_exists( $wc_order, 'get_id' ) ? $wc_order->get_id() : 0;
			$currency = null !== $wc_order && method_exists( $wc_order, 'get_currency' ) ? $wc_order->get_currency( 'edit' ) : '';
			$message  = sprintf(
				/* translators: 1: order number, 2: currency code. */
				__( 'Order %1$d: its coupons were not recalculated: no single exchange rate for %2$s could be determined.', 'perflocale' ),
				is_int( $id ) ? $id : 0,
				is_string( $currency ) ? $currency : ''
			);

			$logger = function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;

			if ( is_object( $logger ) && method_exists( $logger, 'warning' ) ) {
				$logger->warning( $message, [ 'source' => 'perflocale' ] );
			}

			if ( class_exists( 'WC_Data_Exception' ) ) {
				throw new \WC_Data_Exception( 'perflocale_order_coupon_rate', esc_html( $message ), 400 );
			}

			throw new \RuntimeException( esc_html( $message ) );
		}

		self::$rates ??= new \WeakMap();

		self::$rates[ $object ] = $bound;

		return $coupon;
	}

	/**
	 * Drop the order's stamp before checkout writes the cart's pricing into it; stamp() writes it last.
	 * A callback that throws in between then leaves no stamp beside repriced lines (the Store API saves in its catch).
	 *
	 * @param mixed $order Order checkout is filling.
	 * @return void
	 */
	public static function unstamp( $order ): void {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null !== $order && method_exists( $order, 'delete_meta_data' ) ) {
			$order->delete_meta_data( self::STAMP );
		}
	}

	/**
	 * Stamp the currency and rate that priced the order at checkout, when the order is in PerfLocale's currency.
	 * Runs after unstamp() on the same hook; WooCommerce saves the order after both checkout hooks.
	 *
	 * @param mixed         $order Order checkout is filling.
	 * @param MultiCurrency $mc    The hooked instance that priced the cart.
	 * @return void
	 */
	public static function stamp( $order, MultiCurrency $mc ): void {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null === $order || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}

		// Inside a pay frame filter_currency() answers with the order's currency, not the one the rate belongs to.
		if ( [] !== MultiCurrency::$pay_frames ) {
			return;
		}

		try {
			$base     = self::currency_code( get_option( 'woocommerce_currency', '' ) );
			$priced   = self::currency_code( $mc->filter_currency( $base ) );
			$rate     = MultiCurrency::usable_rate( $mc->get_exchange_rate() );
			$currency = self::currency_code( $order->get_currency( 'edit' ) );
		} catch ( \Throwable $e ) {
			return;
		}

		// The priced currency is never empty with a base, so an empty order currency never matches it.
		if ( '' === $base || $currency !== $priced || null === $rate || ( $currency === $base && 1.0 !== $rate ) ) {
			return;
		}

		$json = wp_json_encode(
			[
				'currency' => $currency,
				'rate'     => $rate,
				'base'     => $base,
			]
		);

		if ( is_string( $json ) ) {
			$order->update_meta_data( self::STAMP, $json );
		}
	}

	/**
	 * The rate and order-currency decimals bound to a coupon object, if any.
	 *
	 * @param object $coupon WC_Coupon.
	 * @return array{0: float, 1: int}|null
	 */
	public static function rate_for( object $coupon ): ?array {
		return self::$rates[ $coupon ] ?? null;
	}

	/**
	 * The order currency's rate: the checkout stamp when the order has one; else its language's row, else the one rate
	 * every row with it agrees on. 1.0 for the base, an order PerfLocale did not price in a currency no stored row names
	 * (WooCommerce's own amount) and an amount taken from the item's discount.
	 *
	 * @param mixed $order Order.
	 * @param mixed $code  Coupon code.
	 * @param mixed $item  Coupon order item.
	 * @return array{0: float, 1: int}|null Rate and decimals; null when rows disagree, a named row is unpriced, none were read
	 *                                      or a PerfLocale-priced order's currency has no row (switched or deleted since).
	 */
	private static function order_rate( $order, $code, $item ): ?array {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null === $order || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return null;
		}

		$currency = self::currency_code( $order->get_currency( 'edit' ) );
		$places   = get_option( 'woocommerce_price_num_decimals', 2 );
		$decimals = MultiCurrency::is_zero_decimal_currency( $currency ) ? 0 : ( is_numeric( $places ) ? absint( $places ) : 2 );

		$stamp = $order->get_meta( self::STAMP, true );

		if ( '' !== $stamp ) {
			return self::stamped_rate( $stamp, $currency, $decimals, $code, $item );
		}

		if ( '' === $currency ) {
			return self::is_perflocale_priced( $order ) ? null : [ 1.0, $decimals ];
		}

		if ( self::from_item_discount( $code, $item ) || self::currency_code( get_option( 'woocommerce_currency', '' ) ) === $currency ) {
			return [ 1.0, $decimals ];
		}

		// Stored rows decide "no row": load_currencies() also drops unpriced auto-sync rows, and a failed or empty read is not "none".
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );
		$stored   = $settings instanceof \PerfLocale\Settings ? $settings->get( 'wc_currencies', [] ) : null;

		if ( ! is_array( $stored ) || [] === $stored ) {
			return null;
		}

		$named = false;

		foreach ( $stored as $row ) {
			$code_raw = is_array( $row ) ? ( $row['currency_code'] ?? '' ) : '';
			$named    = $named || self::currency_code( $code_raw ) === $currency;
		}

		if ( ! $named ) {
			return self::is_perflocale_priced( $order ) ? null : [ 1.0, $decimals ];
		}

		$rows = ( new MultiCurrency() )->load_currencies();
		$lang = $order->get_meta( '_perflocale_language', true );
		$lang = is_string( $lang ) ? sanitize_key( $lang ) : '';

		if ( isset( $rows[ $lang ] ) && self::currency_code( $rows[ $lang ]['currency_code'] ) === $currency ) {
			return [ $rows[ $lang ]['exchange_rate'], $decimals ];
		}

		$rates = [];

		foreach ( $rows as $row ) {
			if ( self::currency_code( $row['currency_code'] ) === $currency ) {
				$rates[ (string) $row['exchange_rate'] ] = $row['exchange_rate'];
			}
		}

		return 1 === count( $rates ) ? [ reset( $rates ), $decimals ] : null;
	}

	/**
	 * The stamped rate, or null (refuse) when the stamp is broken, names another currency than the order's, or the store
	 * base changed since (the coupon's stored amount now means another currency).
	 *
	 * @param mixed  $stamp    Stored stamp.
	 * @param string $currency Order currency, normalized.
	 * @param int    $decimals Order-currency decimals.
	 * @param mixed  $code     Coupon code.
	 * @param mixed  $item     Coupon order item.
	 * @return array{0: float, 1: int}|null
	 */
	private static function stamped_rate( $stamp, string $currency, int $decimals, $code, $item ): ?array {
		$data = is_string( $stamp ) ? json_decode( $stamp, true, 2 ) : null;

		if ( ! is_array( $data ) ) {
			return null;
		}

		$stamped = self::currency_code( $data['currency'] ?? '' );
		$base    = self::currency_code( $data['base'] ?? '' );
		$rate    = MultiCurrency::usable_rate( $data['rate'] ?? null );

		if ( '' === $stamped || '' === $base || null === $rate || ( $stamped === $base && 1.0 !== $rate ) || $stamped !== $currency ) {
			return null;
		}

		// Already in the order currency, whatever the base is now.
		if ( self::from_item_discount( $code, $item ) ) {
			return [ 1.0, $decimals ];
		}

		return self::currency_code( get_option( 'woocommerce_currency', '' ) ) === $base ? [ $rate, $decimals ] : null;
	}

	/**
	 * Whether callers refuse a rate-less order: stamped `_perflocale_language` with an empty or non-base currency, or
	 * unreadable (a failed read never grants). Unstamped orders keep WooCommerce's amount. Shared with PayPalShippingWindow.
	 *
	 * @param object $order WC_Abstract_Order.
	 * @return bool
	 */
	public static function is_perflocale_priced( object $order ): bool {
		if ( ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return true;
		}

		try {
			$lang = $order->get_meta( '_perflocale_language', true );

			if ( ! is_string( $lang ) || '' === sanitize_key( $lang ) ) {
				return false;
			}

			$currency = self::currency_code( $order->get_currency( 'edit' ) );
		} catch ( \Throwable $e ) {
			return true;
		}

		return '' === $currency || self::currency_code( get_option( 'woocommerce_currency', '' ) ) !== $currency;
	}

	/**
	 * A currency code as compared: trimmed, upper-case; '' for a non-string.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	public static function currency_code( $code ): string {
		return is_string( $code ) ? strtoupper( trim( $code ) ) : '';
	}

	/**
	 * The value when it is an object of the WooCommerce class, else null.
	 * The class name is a variable: PHPStan has no WooCommerce classes, so callers check each method they call.
	 *
	 * @param mixed  $value Value.
	 * @param string $class WooCommerce class.
	 * @return object|null
	 */
	private static function wc_object( $value, string $class ): ?object {
		return is_object( $value ) && is_a( $value, $class ) ? $value : null;
	}

	/**
	 * Whether recalculate_coupons() took the amount from the item's discount (deleted coupon, no nominal amount stored).
	 *
	 * @param mixed $code Coupon code.
	 * @param mixed $item Coupon order item.
	 * @return bool
	 */
	private static function from_item_discount( $code, $item ): bool {
		$item = self::wc_object( $item, 'WC_Order_Item_Coupon' );

		if ( null === $item || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}

		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) || wc_get_coupon_id_by_code( is_string( $code ) ? $code : '' ) ) {
			return false;
		}

		$info = $item->get_meta( 'coupon_info', true );

		if ( $info ) {
			$short   = is_string( $info ) ? json_decode( $info, true ) : null;
			$nominal = is_array( $short ) ? ( $short[3] ?? 0 ) : 0;
		} else {
			$data    = $item->get_meta( 'coupon_data', true );
			$nominal = $data ? ( ( (array) $data )['amount'] ?? 0 ) : 0;
		}

		return ! ( is_numeric( $nominal ) ? (float) $nominal : 0.0 );
	}
}
