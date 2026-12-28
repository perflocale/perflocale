<?php
/**
 * WooCommerce Subscriptions: a cart line that takes its price from an existing order.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscriptions puts a renewal or resubscribe into the cart at the order's own amount; every other product price is
 * store-currency money. While the shopper has the order's currency, the line keeps that amount; otherwise nothing changes here.
 * Loaded when an order is put into the cart, and with a cart that holds such a line.
 *
 * @internal
 * @since 1.0.8.3
 */
final class RenewalCart {

	/** Cart item keys of Subscriptions, and in each the order the price came from, most specific first. */
	private const KEYS   = [ 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ];
	private const ORDERS = [ 'renewal_order_id', 'order_id', 'subscription_id' ];

	/**
	 * Product Subscriptions priced last, until its cart line has been read from the session.
	 *
	 * @var \WeakReference<object>|null
	 */
	private static ?\WeakReference $priced = null;

	/**
	 * The amount it got.
	 *
	 * @var string
	 */
	private static string $amount = '';

	/**
	 * Product of a cart line => the order's amount and currency. Held by the object: another cart or request has its own.
	 *
	 * @var \WeakMap<object, array{0: string, 1: string}>|null
	 */
	private static ?\WeakMap $lines = null;

	/**
	 * `woocommerce_order_again_cart_item_data`: Subscriptions puts an order's line into the cart and copies the order's coupons next.
	 * WooCommerce's own "Order again" uses the filter too, without Subscriptions' key: an ordinary purchase.
	 *
	 * @param mixed $data Cart item data, passed through.
	 * @return mixed
	 */
	public static function keep_coupons( mixed $data ): mixed {
		if ( ! is_array( $data ) || [] === array_intersect( self::KEYS, array_keys( $data ) ) ) {
			return $data;
		}

		add_filter( 'woocommerce_add_to_cart_validation', [ RenewalGuard::class, 'keep_out' ], PHP_INT_MAX, 6 );

		foreach ( [ 'amount', 'minimum_amount', 'maximum_amount' ] as $prop ) {
			add_filter( 'woocommerce_coupon_get_' . $prop, [ self::class, 'stored' ], PHP_INT_MAX, 2 );
		}

		return $data;
	}

	/**
	 * `woocommerce_subscriptions_renewal_product_title`: fires right after Subscriptions gave this product an order's price.
	 *
	 * @param mixed $title   Line name, passed through.
	 * @param mixed $product WC_Product.
	 * @return mixed
	 */
	public static function note( mixed $title, mixed $product = null ): mixed {
		self::$priced = is_object( $product ) ? \WeakReference::create( $product ) : null;
		self::$amount = is_object( $product ) && method_exists( $product, 'get_price' ) ? Scalar::str( $product->get_price( 'edit' ) ) : '';

		add_filter( 'woocommerce_get_cart_item_from_session', [ self::class, 'take' ], PHP_INT_MAX );
		// After convert_price().
		add_filter( 'woocommerce_product_get_price', [ self::class, 'price' ], 11, 2 );
		add_filter( 'woocommerce_product_variation_get_price', [ self::class, 'price' ], 11, 2 );

		return $title;
	}

	/**
	 * `woocommerce_get_cart_item_from_session`, last: the line of that product names the order. Its currency now counts: a
	 * checkout in another one rewrites the order, amounts and currency together.
	 *
	 * @param mixed $item Cart item.
	 * @return mixed
	 */
	public static function take( mixed $item ): mixed {
		$product      = is_array( $item ) && is_object( $item['data'] ?? null ) ? $item['data'] : null;
		$priced       = self::$priced?->get();
		self::$priced = null;

		// Another plugin can price the line in store money after Subscriptions: that is no amount of the order.
		if ( null === $product || $product !== $priced || ! method_exists( $product, 'get_price' ) || Scalar::str( $product->get_price( 'edit' ) ) !== self::$amount ) {
			return $item;
		}

		foreach ( self::KEYS as $key ) {
			$from = is_array( $item[ $key ] ?? null ) ? $item[ $key ] : [];

			foreach ( self::ORDERS as $id ) {
				if ( ! empty( $from[ $id ] ) && function_exists( 'wc_get_order' ) ) {
					$order = wc_get_order( $from[ $id ] );
					$code  = is_object( $order ) && method_exists( $order, 'get_currency' ) ? OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) : '';

					self::$lines           ??= new \WeakMap();
					self::$lines[ $product ] = [ self::$amount, $code ];

					return $item;
				}
			}
		}

		return $item;
	}

	/**
	 * Whether this line's order could not be read when the line got its price: the price may be converted twice, whatever a later
	 * read says.
	 *
	 * @param mixed $product Product of the cart line.
	 * @return bool
	 */
	public static function unread( mixed $product ): bool {
		return is_object( $product ) && '' === ( self::$lines[ $product ][1] ?? null );
	}

	/**
	 * A product's price, after convert_price(): the order's own amount while the shopper has the order's currency.
	 *
	 * @param mixed $price   Price so far.
	 * @param mixed $product WC_Product.
	 * @return mixed
	 */
	public static function price( mixed $price, mixed $product = null ): mixed {
		$line = is_object( $product ) ? self::$lines[ $product ] ?? null : null;

		// Another plugin gave the product a price of its own since.
		if ( null === $line || ! method_exists( $product, 'get_price' ) || Scalar::str( $product->get_price( 'edit' ) ) !== $line[0] ) {
			return $price;
		}

		// At rate 1.0 nothing was converted: the price stays, with what other plugins' filters made of it.
		return null !== MultiCurrency::$hooked && '' !== $line[1] && 1.0 !== MultiCurrency::$hooked->get_exchange_rate() && MultiCurrency::$hooked->filter_currency( get_option( 'woocommerce_currency' ) ) === $line[1] ? $line[0] : $price;
	}

	/**
	 * A coupon's own amount or limit while Subscriptions copies it into the session: the copy is converted when the cart reads
	 * it. The call stack is the guard, so nothing is opened or closed.
	 *
	 * @param mixed $value  Value so far.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 */
	public static function stored( mixed $value, mixed $coupon = null ): mixed {
		$getter = is_object( $coupon ) ? str_replace( 'woocommerce_coupon_', '', (string) current_filter() ) : '';

		if ( ! is_object( $coupon ) || ! method_exists( $coupon, $getter ) ) {
			return $value;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only the asker tells a copy from a use.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 ) as $call ) {
			if ( 'store_coupon' === $call['function'] && is_a( $call['class'] ?? '', 'WCS_Cart_Renewal', true ) ) {
				return $coupon->$getter( 'edit' );
			}
		}

		return $value;
	}
}
