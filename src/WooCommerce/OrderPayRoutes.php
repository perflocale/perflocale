<?php
/**
 * WooCommerce multi-currency: pay-route dispatch callbacks.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST and wc-api callbacks MultiCurrency hooks on requests that can pay an existing order; loaded when one fires.
 *
 * @internal
 */
final class OrderPayRoutes {

	/**
	 * `rest_request_before_callbacks`: arm a pay frame for the Store API order pay and PayPal Buttons create-order routes.
	 *
	 * @param mixed $response Response, passed through.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request of this dispatch.
	 * @return mixed
	 */
	public static function rest( mixed $response, mixed $handler = [], mixed $request = null ): mixed {
		$cb  = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$obj = is_array( $cb ) ? ( $cb[0] ?? null ) : null;

		// is_a() on an object never autoloads: other REST requests load nothing more.
		if ( is_object( $obj ) && is_a( $obj, 'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\CheckoutOrder' ) ) {
			self::frame()::arm_rest( $request );
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Paypal_Buttons_Controller' ) && 'create_order' === ( $cb[1] ?? null ) ) {
			self::frame()::arm_paypal_buttons( $request );
		}

		return $response;
	}

	/**
	 * `woocommerce_api_request`: arm the PayPal IPN handler's bracket.
	 *
	 * @param mixed $api Lowercased wc-api value.
	 * @return void
	 */
	public static function api( mixed $api ): void {
		if ( 'wc_gateway_paypal' === $api ) {
			self::frame()::arm_ipn();
		}
	}

	/**
	 * Load the pay-frame class.
	 *
	 * @return class-string<OrderPayFrame>
	 */
	private static function frame(): string {
		require_once __DIR__ . '/OrderPayFrame.php';

		return OrderPayFrame::class;
	}
}
