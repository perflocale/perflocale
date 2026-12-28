<?php
/**
 * WooCommerce multi-currency: PayPal's shipping callback on an order outside the store currency.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declines WooCommerce's PayPal shipping callback, which re-prices the order with the request's numbers, unless the
 * request has the order's currency and rate. Loaded for that route only (OrderPayRoutes::rest()).
 *
 * An instance holds one callback of a WooCommerce that puts the order's prices on the cart (11.3.0 and later): they are not
 * converted again, and shipping is priced only from a cart that matches the order.
 *
 * @internal
 */
final class PayPalShippingCallback {

	/**
	 * Cart product => its price before MultiCurrency.
	 *
	 * @var \WeakMap<object, mixed>
	 */
	private \WeakMap $prices;

	/**
	 * Hold one callback.
	 *
	 * @param object $order   WC_Order.
	 * @param mixed  $request WP_REST_Request of this dispatch.
	 */
	private function __construct( private object $order, private mixed $request ) {
		$this->prices = new \WeakMap();
	}

	/**
	 * `rest_dispatch_request`: after WooCommerce's permission check, before its callback writes anything.
	 *
	 * @param mixed $result  Another callback's answer, or null.
	 * @param mixed $request WP_REST_Request of this dispatch.
	 * @param mixed $route   Matched route.
	 * @param mixed $handler Route handler.
	 * @return mixed Null to run WooCommerce's callback, else the answer.
	 */
	public static function decide( mixed $result, mixed $request = null, mixed $route = '', mixed $handler = [] ): mixed {
		$cb         = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$controller = is_array( $cb ) ? ( $cb[0] ?? null ) : null;

		// The filter stays for the request: other dispatches in it pass through.
		if ( null !== $result || ! is_array( $cb ) || ! is_object( $controller ) || ! is_a( $controller, 'WC_REST_Paypal_Standard_Controller' ) || 'process_shipping_callback' !== ( $cb[1] ?? null ) ) {
			return $result;
		}

		$id = 0;

		try {
			$order = self::order( $request );

			if ( null !== $order && method_exists( $order, 'get_id' ) ) {
				$found    = $order->get_id();
				$id       = is_scalar( $found ) ? absint( $found ) : 0;
				$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
				$rate     = ( new MultiCurrency() )->get_exchange_rate();

				if ( self::in_store_currency( $order, $currency, $rate ) ) {
					return null;
				}

				// It keeps the order's lines (11.3.0 and later), or rebuilds them from the catalogue: converted once already.
				$keeps = method_exists( $controller, 'update_shipping_method_and_totals_for_order' );

				if ( method_exists( $controller, 'recompute_fees' ) !== $keeps && self::at_own_rate( $order, $currency, $rate ) ) {
					if ( $keeps ) {
						( new self( $order, $request ) )->open();
					}

					return null;
				}
			}
		} catch ( \Throwable $e ) {
			// A failed read declines below.
			unset( $e );
		}

		$log = [ 'WC_Gateway_Paypal', 'log' ];

		if ( is_callable( $log ) ) {
			$log( 'PerfLocale: shipping update declined, the request does not have the order\'s currency and rate. Order ID: ' . $id );
		}

		// WooCommerce's own decline (get_update_shipping_error_response()).
		return new \WP_REST_Response(
			[
				'name'    => 'UNPROCESSABLE_ENTITY',
				'details' => [ [ 'issue' => 'ADDRESS_ERROR' ] ],
			],
			422
		);
	}

	/**
	 * The order WooCommerce's callback would load, by the same lookup; null when it is not found.
	 *
	 * @param mixed $request Request.
	 * @return object|null
	 */
	private static function order( mixed $request ): ?object {
		$units     = $request instanceof \WP_REST_Request ? $request->get_param( 'purchase_units' ) : null;
		$unit      = is_array( $units ) ? ( $units[0] ?? null ) : null;
		$custom_id = is_array( $unit ) ? ( $unit['custom_id'] ?? null ) : null;

		// The second is WooCommerce 10.3 and 10.4; deprecated since, so never first.
		foreach ( [ 'Automattic\\WooCommerce\\Gateways\\PayPal\\Helper', 'WC_Gateway_Paypal_Helper' ] as $helper ) {
			$lookup = [ $helper, 'get_wc_order_from_paypal_custom_id' ];

			if ( is_callable( $lookup ) ) {
				$order = is_string( $custom_id ) ? $lookup( $custom_id ) : null;

				return is_object( $order ) ? $order : null;
			}
		}

		return null;
	}

	/**
	 * Whether the order and the prices of a request are both in the store currency: the callback may run.
	 *
	 * @param object $order    WC_Order.
	 * @param mixed  $currency The request's currency.
	 * @param float  $rate     The request's exchange rate.
	 * @return bool
	 */
	public static function in_store_currency( object $order, mixed $currency, float $rate ): bool {
		// Raw option: MultiCurrency filters get_woocommerce_currency() to the request's currency.
		$base = OrderCouponRate::currency_code( get_option( 'woocommerce_currency', '' ) );

		return '' !== $base
			&& method_exists( $order, 'get_currency' )
			&& OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) === $base
			&& OrderCouponRate::currency_code( $currency ) === $base
			&& 1.0 === $rate;
	}

	/**
	 * Whether the request has the order's currency and the rate stamped on the order at checkout.
	 *
	 * @param object $order    WC_Order.
	 * @param mixed  $currency The request's currency.
	 * @param float  $rate     The request's exchange rate.
	 * @return bool
	 */
	private static function at_own_rate( object $order, mixed $currency, float $rate ): bool {
		if ( ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		$code    = OrderCouponRate::currency_code( $order->get_currency( 'edit' ) );
		$stamped = OrderCouponRate::stamped_rate( $order->get_meta( OrderCouponRate::STAMP, true ), $code, 0, '', null );

		return null !== $stamped && $stamped[0] === $rate && OrderCouponRate::currency_code( $currency ) === $code;
	}

	/**
	 * Hook this callback; close() unhooks it.
	 *
	 * @return void
	 */
	private function open(): void {
		// Around MultiCurrency::convert_price() (10).
		foreach ( [ 'woocommerce_product_get_price', 'woocommerce_product_variation_get_price' ] as $hook ) {
			add_filter( $hook, [ $this, 'before_conversion' ], 9, 2 );
			add_filter( $hook, [ $this, 'after_conversion' ], 11, 2 );
		}

		// Runs before WooCommerce's rate cache.
		add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'packages' ], PHP_INT_MAX );
		add_filter( 'rest_request_after_callbacks', [ $this, 'close' ], 10, 3 );
	}

	/**
	 * `rest_request_after_callbacks`: later dispatches in this request convert again.
	 *
	 * @param mixed $response Response, passed through.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed
	 */
	public function close( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		if ( $request === $this->request ) {
			foreach ( [ 'woocommerce_product_get_price', 'woocommerce_product_variation_get_price' ] as $hook ) {
				remove_filter( $hook, [ $this, 'before_conversion' ], 9 );
				remove_filter( $hook, [ $this, 'after_conversion' ], 11 );
			}

			remove_filter( 'woocommerce_cart_shipping_packages', [ $this, 'packages' ], PHP_INT_MAX );
			remove_filter( 'rest_request_after_callbacks', [ $this, 'close' ], 10 );
		}

		return $response;
	}

	/**
	 * Price filter, before MultiCurrency.
	 *
	 * @param mixed $price   Price.
	 * @param mixed $product WC_Product.
	 * @return mixed
	 */
	public function before_conversion( mixed $price, mixed $product = null ): mixed {
		if ( is_object( $product ) ) {
			$this->prices[ $product ] = $price;
		}

		return $price;
	}

	/**
	 * Price filter, after MultiCurrency: the price as it went in.
	 *
	 * @param mixed $price   Converted price.
	 * @param mixed $product WC_Product.
	 * @return mixed
	 */
	public function after_conversion( mixed $price, mixed $product = null ): mixed {
		return is_object( $product ) && $this->prices->offsetExists( $product ) ? $this->prices[ $product ] : $price;
	}

	/**
	 * `woocommerce_cart_shipping_packages`: none while the cart does not match the order; WooCommerce then declines itself.
	 * Its steps before the last calculation may not match yet; it reads no shipping there.
	 *
	 * @param mixed $packages Shipping packages.
	 * @return mixed
	 */
	public function packages( mixed $packages ): mixed {
		return $this->cart_matches() ? $packages : [];
	}

	/**
	 * Whether the cart has every coupon of the order, and only products at the unit price of one of its lines.
	 *
	 * @return bool
	 */
	private function cart_matches(): bool {
		$wc    = function_exists( 'WC' ) ? WC() : null;
		$cart  = is_object( $wc ) ? ( $wc->cart ?? null ) : null;
		$order = $this->order;

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) || ! method_exists( $cart, 'has_discount' ) || ! method_exists( $order, 'get_items' ) || ! method_exists( $order, 'get_coupon_codes' ) ) {
			return false;
		}

		// WooCommerce checks a coupon while the last product still has its catalogue number, and can refuse it.
		/** @var array<int, string> $codes */
		$codes = $order->get_coupon_codes();

		foreach ( $codes as $code ) {
			if ( ! $cart->has_discount( $code ) ) {
				return false;
			}
		}

		$units = [];
		/** @var array<int, mixed> $lines */
		$lines = $order->get_items();
		/** @var int $decimals */
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		foreach ( $lines as $line ) {
			if ( is_object( $line ) && method_exists( $line, 'get_product_id' ) && method_exists( $line, 'get_variation_id' ) && method_exists( $line, 'get_subtotal' ) && method_exists( $line, 'get_quantity' ) ) {
				/** @var array{int, int, float|int|string, float|int|string} $read */
				$read = [ $line->get_product_id(), $line->get_variation_id(), $line->get_subtotal(), $line->get_quantity() ];

				if ( 0.0 !== (float) $read[3] ) {
					// As WooCommerce's rebuild_cart_from_order() rounds it.
					$units[ $read[0] . ':' . $read[1] ][] = (string) round( (float) $read[2] / (float) $read[3], $decimals );
				}
			}
		}

		/** @var array<string, array{data?: mixed, product_id: int, variation_id: int}> $items */
		$items = $cart->get_cart();

		foreach ( $items as $item ) {
			$product = $item['data'] ?? null;

			if ( ! is_object( $product ) || ! method_exists( $product, 'get_price' ) ) {
				return false;
			}

			/** @var float|int|string|null $price */
			$price = $product->get_price();

			if ( ! in_array( (string) (float) $price, $units[ $item['product_id'] . ':' . $item['variation_id'] ] ?? [], true ) ) {
				return false;
			}
		}

		return true;
	}
}
