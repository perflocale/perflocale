<?php
/**
 * Decimals of one currency in this shop.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decimals an amount has because of its currency, whatever the request is priced in.
 *
 * @internal
 * @since 1.0.8.3
 */
final class CurrencyDecimals {

	/**
	 * None for a currency without cents; the store setting for every other one and for the store's own currency.
	 *
	 * @param string $code  Currency code.
	 * @param int    $given Store setting, with other plugins' filters so far.
	 * @return int
	 */
	public static function of( string $code, int $given ): int {
		return MultiCurrency::is_zero_decimal_currency( $code ) && get_option( 'woocommerce_currency' ) !== $code ? 0 : $given;
	}
}
