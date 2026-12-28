<?php
/**
 * WooCommerce multi-currency: cart fees and coupon amounts other plugins write.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts another plugin's amount only when its author says it is store-currency money: a percentage fee or a gateway
 * that reads the active currency is already right. Loaded only where such an amount meets a converted currency.
 *
 * @internal
 * @since 1.0.8.3
 */
final class StoreCurrencyAmounts {

	/**
	 * The rate for another plugin's amounts now: 1.0 without language currencies, in wp-admin and while an existing order is
	 * paid.
	 *
	 * @return float
	 */
	public static function rate(): float {
		$mc = MultiCurrency::$hooked;

		return null === $mc || ( is_admin() && ! wp_doing_ajax() ) || [] !== MultiCurrency::$pay_frames ? 1.0 : $mc->get_exchange_rate();
	}

	/**
	 * `woocommerce_cart_calculate_fees`, last (MultiCurrency::arm_fees()): convert the cart's store-currency fees, once each.
	 *
	 * @param mixed $cart WC_Cart.
	 * @return void
	 */
	public static function fees( $cart = null ): void {
		$rate = self::rate();

		if ( 1.0 === $rate || ! is_object( $cart ) || ! method_exists( $cart, 'get_fees' ) ) {
			return;
		}

		$fees = $cart->get_fees();

		foreach ( is_array( $fees ) ? $fees : [] as $fee ) {
			// Marked on the fee itself: WooCommerce copies fee objects after each calculation and can fire the hook on the copies.
			if ( ! $fee instanceof \stdClass || isset( $fee->perflocale_converted ) || ! is_numeric( $fee->amount ?? null ) ) {
				continue;
			}

			/**
			 * Whether a cart fee's amount is in the store currency and must be converted to the active one.
			 *
			 * Return true only for a fee that is always a fixed sum in the store currency: not a percentage of the cart or
			 * of other fees, not one copied from an order, not an amount from Api::to_active_currency(). Not run when both
			 * currencies are the same.
			 *
			 * @hook perflocale/woocommerce/cart_fee_in_store_currency
			 * @since 1.0.8.3
			 *
			 * @param bool      $convert Whether to convert the fee. Default false.
			 * @param \stdClass $fee     WooCommerce's fee: id, name, amount, taxable, tax_class.
			 * @param object    $cart    The cart (WC_Cart).
			 */
			if ( (bool) apply_filters( 'perflocale/woocommerce/cart_fee_in_store_currency', false, $fee, $cart ) ) {
				$fee->amount               = (string) MultiCurrency::convert_amount( (float) $fee->amount, $rate );
				$fee->perflocale_converted = true;
			}
		}
	}

	/**
	 * Whether another plugin's coupon type is listed as a fixed amount in the store currency.
	 *
	 * @param object $coupon WC_Coupon.
	 * @param string $type   Its discount type.
	 * @return bool
	 */
	public static function is_store_type( object $coupon, string $type ): bool {
		/**
		 * The coupon types whose amount is a fixed sum in the store currency, converted to the active one.
		 *
		 * Do not add a type that holds a balance (store credit, gift card): its plugin writes the used amount back in the
		 * order's currency. WooCommerce's own types keep their behavior whatever is returned. Not run when both
		 * currencies are the same.
		 *
		 * @hook perflocale/woocommerce/store_currency_coupon_types
		 * @since 1.0.8.3
		 *
		 * @param mixed    $types  Coupon types, string[]. Default fixed_cart and fixed_product.
		 * @param object   $coupon The coupon (WC_Coupon); read its amount with get_amount( 'edit' ).
		 */
		$types = apply_filters( 'perflocale/woocommerce/store_currency_coupon_types', [ 'fixed_cart', 'fixed_product' ], $coupon );

		return is_array( $types ) && in_array( $type, $types, true );
	}
}
