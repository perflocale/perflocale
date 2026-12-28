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
	 * `rest_request_before_callbacks`: arm a pay frame for the Store API order pay and PayPal Buttons create-order routes,
	 * the decision on PayPal's shipping callback, Stripe's in-person capture in the order's currency, and the coupon check and
	 * line rate of the orders routes.
	 *
	 * @param mixed $response Response, passed through.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request of this dispatch.
	 * @return mixed
	 */
	public static function rest( mixed $response, mixed $handler = [], mixed $request = null ): mixed {
		$cb  = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$obj = is_array( $cb ) ? ( $cb[0] ?? null ) : null;

		// WooCommerce's admin REST, by route: since 10.5 the callback of a read is a Closure.
		if ( $request instanceof \WP_REST_Request && 1 === preg_match( '#^/wc(?:/v\d|-analytics)/#i', $request->get_route() ) ) {
			add_filter( 'woocommerce_rest_prepare_product_variation_object', [ RestVariationPrices::class, 'stored' ], PHP_INT_MIN, 3 );
			add_filter( 'woocommerce_rest_api_cache_key_info', [ RestVariationPrices::class, 'cache_key' ] );
		}

		// is_a() on an object never autoloads: other REST requests load nothing more.
		if ( is_object( $obj ) && is_a( $obj, 'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\CheckoutOrder' ) ) {
			if ( MultiCurrency::has_subscriptions() ) {
				RenewalPayPage::arm();
			}

			self::fix_paypal_address();
			self::frame()::arm_rest( $request );
		} elseif ( is_object( $obj ) && MultiCurrency::has_subscriptions() && is_a( $obj, 'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\Checkout' ) ) {
			// Decided after the permission check.
			add_filter( 'rest_dispatch_request', [ RenewalGuard::class, 'refuse' ], 10, 4 );
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Paypal_Buttons_Controller' ) && 'create_order' === ( $cb[1] ?? null ) ) {
			self::fix_paypal_address();
			self::frame()::arm_paypal_buttons( $request );
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Paypal_Standard_Controller' ) && 'process_shipping_callback' === ( $cb[1] ?? null ) ) {
			// Decided after the permission check.
			add_filter( 'rest_dispatch_request', [ PayPalShippingCallback::class, 'decide' ], 10, 4 );
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Paypal_Webhooks_Controller' ) && 'process_webhook' === ( $cb[1] ?? null ) ) {
			// After the signature check.
			add_filter( 'rest_dispatch_request', [ self::frame(), 'arm_webhook' ], PHP_INT_MAX, 4 );
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Stripe_Orders_Controller' ) && 'capture_terminal_payment' === ( $cb[1] ?? null ) ) {
			StripeCapture::listen();
		} elseif ( is_object( $obj ) && is_a( $obj, 'WC_REST_Orders_Controller' ) ) {
			// v3 and wc-analytics orders, single and batch: coupon codes are checked before WooCommerce writes. v2 stores the discount it is sent.
			add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ OrderCouponApply::class, 'rest_pre_insert' ], PHP_INT_MAX, 2 );
		}

		// Orders written with line items, single or batch.
		if ( is_object( $obj ) && ( is_a( $obj, 'WC_REST_Orders_V2_Controller' ) || is_a( $obj, 'WC_REST_Orders_V1_Controller' ) )
			&& $request instanceof \ArrayAccess && ( ! empty( $request['line_items'] ) || ! empty( $request['update'] ) || ! empty( $request['create'] ) ) ) {
			OrderLineRate::arm_rest( $request );
		}

		// v2, v3 and wc-analytics replies give each coupon line's stored amount.
		if ( is_object( $obj ) && is_object( $request ) && is_a( $obj, 'WC_REST_Orders_V2_Controller' ) ) {
			OrderCouponRate::arm_reply( $request );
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
	 * An order is being placed or paid: PayPal gets its address as fixed when the shipping callback could not price it.
	 *
	 * @return void
	 */
	public static function fix_paypal_address(): void {
		add_filter( 'woocommerce_order_needs_shipping', [ PayPalFixedAddress::class, 'before_option' ], PHP_INT_MAX, 2 );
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
