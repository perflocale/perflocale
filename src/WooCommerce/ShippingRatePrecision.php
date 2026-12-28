<?php
/**
 * WooCommerce multi-currency: the precision of a shipping cost before it is converted.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Before WooCommerce 9.9 add_rate() rounds a cost to the request's decimals: 4.49 EUR became 4 before the conversion to
 * yen. Registered on those versions only.
 *
 * @internal
 * @since 1.0.8.3
 */
final class ShippingRatePrecision {

	/**
	 * `woocommerce_shipping_method_add_rate_args`: the store's decimals in place of the converted currency's fewer ones.
	 *
	 * A method that asks for another precision keeps it.
	 *
	 * @param mixed $args Rate arguments.
	 * @return mixed
	 */
	public static function keep( $args ) {
		$mc = MultiCurrency::$hooked;

		if ( null === $mc || ! is_array( $args ) || ! isset( $args['price_decimals'] ) || ( is_admin() && ! wp_doing_ajax() ) || 1.0 === $mc->get_exchange_rate() ) {
			return $args;
		}

		$asked = $args['price_decimals'];
		$now   = wc_get_price_decimals(); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
		$store = \PerfLocale\Util\Scalar::int( get_option( 'woocommerce_price_num_decimals', 2 ) );

		// '' is WooCommerce's own word for the request's decimals.
		if ( $now < $store && ( '' === $asked || ( is_numeric( $asked ) && (int) $asked === $now ) ) ) {
			$args['price_decimals'] = $store;
		}

		return $args;
	}
}
