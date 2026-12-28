<?php
/**
 * WooCommerce cart marker after a totals calculation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by PerfLocaleWooCommerce::unsettle_cart_language(); a page view that calculates no totals never loads it.
 *
 * @internal
 */
final class PerfLocaleWooCommerceCartTotals {

	/**
	 * Whether the session cart's last calculation missed a discount because a coupon's lists could not be read.
	 *
	 * @var bool
	 */
	private static bool $unread = false;

	/**
	 * Mark a re-priced cart as settled in this key; not after unread coupon lists, so the next request re-prices it.
	 *
	 * @param string $key Cart marker.
	 * @return void
	 */
	public static function settle( string $key ): void {
		$woo     = function_exists( 'WC' ) ? WC() : null;
		$session = is_object( $woo ) && property_exists( $woo, 'session' ) ? $woo->session : null;

		if ( is_object( $session ) && method_exists( $session, 'set' ) ) {
			$session->set( 'perflocale_cart_lang', self::$unread ? '' : $key );
		}
	}

	/**
	 * Totals recalculated with another key than the settled one or with unread coupon lists, in any context: clear the marker,
	 * so the next reader of saved totals re-prices. Never sets one. Only for the session's own cart: a quote's isolated cart
	 * has none.
	 *
	 * @param \PerfLocaleWooCommerce $wc   The add-on.
	 * @param mixed                  $cart The cart whose totals were calculated.
	 * @return void
	 */
	public static function unsettle( \PerfLocaleWooCommerce $wc, mixed $cart ): void {
		$unread  = class_exists( 'PerfLocaleWooCommerceCoupons', false ) && \PerfLocaleWooCommerceCoupons::take_unread();
		$woo     = function_exists( 'WC' ) ? WC() : null;
		$session = is_object( $woo ) && property_exists( $woo, 'session' ) ? $woo->session : null;

		if ( ! is_object( $session ) || ! method_exists( $session, 'get' ) || ! method_exists( $session, 'set' ) || ! property_exists( $woo, 'cart' ) || $cart !== $woo->cart ) {
			return;
		}

		self::$unread = $unread;
		$held         = $session->get( 'perflocale_cart_lang' );

		if ( ! is_string( $held ) || '' === $held ) {
			return;
		}

		if ( $unread || $wc->marker_key() !== $held ) {
			$session->set( 'perflocale_cart_lang', '' );
		}
	}
}
