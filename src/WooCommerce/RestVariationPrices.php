<?php
/**
 * WooCommerce multi-currency: the prices in WooCommerce's admin REST answers.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Plugin;
use PerfLocale\Router\LanguageRouter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored prices in a variation's edit answer, where WooCommerce ignores the context, and a response cache key per
 * currency; loaded when one of the two is used.
 *
 * @internal
 * @since 1.0.8.3
 */
final class RestVariationPrices {

	/**
	 * `woocommerce_rest_prepare_product_variation_object`, first: WooCommerce's three prices, read again without a
	 * language's currency.
	 *
	 * @param mixed $response WP_REST_Response.
	 * @param mixed $product  Variation.
	 * @param mixed $request  Request of this answer.
	 * @return mixed
	 */
	public static function stored( mixed $response, mixed $product = null, mixed $request = null ): mixed {
		if ( ! $response instanceof \WP_REST_Response || ! $product instanceof \WC_Product || ! $request instanceof \WP_REST_Request || 'edit' !== $request['context'] ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			return $response;
		}

		$data = $response->get_data();
		$was  = MultiCurrency::$store_job;

		if ( ! is_array( $data ) ) {
			return $response;
		}

		foreach ( [ 'price', 'regular_price', 'sale_price' ] as $key ) {
			// Another value there is another plugin's.
			if ( ! isset( $data[ $key ] ) || $data[ $key ] !== $product->{"get_$key"}() ) { // @phpstan-ignore class.notFound, class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
				continue;
			}

			MultiCurrency::$store_job = true;

			try {
				$data[ $key ] = $product->{"get_$key"}(); // @phpstan-ignore class.notFound, class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
			} finally {
				MultiCurrency::$store_job = $was;
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * `woocommerce_rest_api_cache_key_info`: WooCommerce's key has the route, which is the same in every language.
	 *
	 * @param mixed $parts What identifies an answer in WooCommerce's response cache.
	 * @return mixed
	 */
	public static function cache_key( mixed $parts ): mixed {
		if ( is_array( $parts ) ) {
			$mc     = new MultiCurrency();
			$router = Plugin::get_instance()->get( 'router' );

			// The row too: its currency, sign and position are printed in price_html.
			$parts[] = 'perflocale_' . $mc->pricing_key() . wp_json_encode( $mc->get_currency_for_language( $router instanceof LanguageRouter ? $router->get_current_slug() : '' ) );
		}

		return $parts;
	}
}
