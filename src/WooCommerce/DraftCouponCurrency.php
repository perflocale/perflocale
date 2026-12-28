<?php
/**
 * Store API checkout: coupon lines of a reused draft follow the request's currency.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when WooCommerce reads an order's coupons hash (the Store API draft sync).
 *
 * @internal
 */
final class DraftCouponCurrency {

	/**
	 * `woocommerce_order_get__coupons_hash`: '' while the session's checkout-draft is in another currency or its coupon
	 * lines differ from the cart's coupon amounts (rate, decimals), so WooCommerce rebuilds them; the hash covers codes
	 * only. A cart that cannot be read also rebuilds. Any other order keeps its stored value.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $hash  Stored hash.
	 * @param mixed $order Order whose meta is read.
	 * @return mixed
	 */
	public static function hash( mixed $hash, mixed $order = null ): mixed {
		return self::check( $hash, $order, true );
	}

	/**
	 * hash() with per-language currency off: only a draft saved in another currency rebuilds; changed amounts keep
	 * the lines, as WooCommerce (it rebuilds coupon lines on a code change only).
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $hash  Stored hash.
	 * @param mixed $order Order whose meta is read.
	 * @return mixed
	 */
	public static function currency_hash( mixed $hash, mixed $order = null ): mixed {
		return self::check( $hash, $order, false );
	}

	/**
	 * '' when the session's checkout-draft is in another currency, or (with $lines) its coupon lines differ from the cart.
	 */
	private static function check( mixed $hash, mixed $order, bool $lines ): mixed {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_status' ) || ! function_exists( 'get_woocommerce_currency' ) ) {
			return $hash;
		}

		$id = $order->get_id();

		if ( ! is_int( $id ) || $id <= 0 || 'checkout-draft' !== $order->get_status( 'edit' ) || self::session_draft() !== $id ) {
			return $hash;
		}

		$stored = $order->get_currency( 'edit' );

		if ( is_string( $stored ) && '' !== $stored && get_woocommerce_currency() !== $stored ) {
			return '';
		}

		return ! $lines || self::lines_match_cart( $order ) ? $hash : '';
	}

	/**
	 * Whether every coupon line holds what WooCommerce writes for its code (WC_Checkout::create_order_coupon_lines()):
	 * the cart's get_coupon_discount_amount() / get_coupon_discount_tax_amount(). False when either cannot be read.
	 */
	private static function lines_match_cart( object $order ): bool {
		$wc   = $GLOBALS['woocommerce'] ?? null; // WC().
		$cart = is_object( $wc ) && property_exists( $wc, 'cart' ) ? $wc->cart : null;

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_coupon_discount_amount' ) || ! method_exists( $cart, 'get_coupon_discount_tax_amount' ) || ! method_exists( $order, 'get_items' ) ) {
			return false;
		}

		$items = $order->get_items( 'coupon' );

		if ( ! is_array( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_code' ) || ! method_exists( $item, 'get_discount' ) || ! method_exists( $item, 'get_discount_tax' ) ) {
				return false;
			}

			$code = $item->get_code( 'edit' );

			if ( ! is_string( $code ) || ! self::same( $item->get_discount( 'edit' ), $cart->get_coupon_discount_amount( $code ) ) || ! self::same( $item->get_discount_tax( 'edit' ), $cart->get_coupon_discount_tax_amount( $code ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a stored amount equals the cart's rounded to the price decimals; the slack (1/1000 of the last decimal)
	 * only absorbs float noise, so a stored amount with more places differs. Unreadable = differs.
	 */
	private static function same( mixed $stored, mixed $cart ): bool {
		$dp = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : null;

		if ( ! is_numeric( $stored ) || ! is_numeric( $cart ) || ! is_int( $dp ) || $dp < 0 ) {
			return false;
		}

		return abs( (float) $stored - round( (float) $cart, $dp ) ) < 10 ** -( $dp + 3 );
	}

	/**
	 * The Store API draft order id of this session (DraftOrderTrait), 0 without one.
	 */
	private static function session_draft(): int {
		$wc      = $GLOBALS['woocommerce'] ?? null; // WC() is this global (woocommerce.php).
		$session = is_object( $wc ) && property_exists( $wc, 'session' ) ? $wc->session : null;
		$draft   = is_object( $session ) && method_exists( $session, 'get' ) ? $session->get( 'store_api_draft_order', 0 ) : 0;

		return is_numeric( $draft ) ? (int) $draft : 0;
	}
}
