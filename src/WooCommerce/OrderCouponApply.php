<?php
/**
 * A coupon being added to an existing order: the order's own rate, or a refusal before anything is written.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides inside WooCommerce's validity check, the first hook that knows both the coupon and the order.
 * Loaded when a coupon is checked against an order, on wp-admin's "Apply coupon" and on orders REST writes.
 *
 * @internal
 * @since 1.0.8.3
 */
final class OrderCouponApply {

	/**
	 * The coupon whose spend limits are being decided.
	 *
	 * @var object|null
	 */
	private static ?object $deciding = null;

	/**
	 * Leave the spend limits to decide(): WooCommerce first compares them at the request's rate.
	 * Only while decide() is hooked, so no limit is ever skipped.
	 *
	 * @return void
	 */
	public static function arm(): void {
		if ( ! has_filter( 'woocommerce_coupon_is_valid', [ MultiCurrency::class, 'check_order_coupon' ] ) ) {
			return;
		}

		add_filter( 'woocommerce_coupon_validate_minimum_amount', [ self::class, 'defer' ], PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_coupon_validate_maximum_amount', [ self::class, 'defer' ], PHP_INT_MAX, 2 );
	}

	/**
	 * A spend limit's verdict: "met" until decide() asks again.
	 *
	 * @param mixed $invalid WooCommerce's verdict.
	 * @param mixed $coupon  WC_Coupon.
	 * @return mixed
	 */
	public static function defer( $invalid, $coupon = null ) {
		return self::$deciding === $coupon ? $invalid : false;
	}

	/**
	 * `woocommerce_coupon_is_valid`: bind the order's rate, then check the spend limits at it. A cart keeps the request's rate.
	 *
	 * @param object $coupon    WC_Coupon.
	 * @param object $discounts WC_Discounts of an order or a cart.
	 * @return void
	 * @throws \Exception Caught by WC_Discounts::is_coupon_valid(), which returns it as its WP_Error.
	 */
	public static function decide( object $coupon, object $discounts ): void {
		$order = method_exists( $discounts, 'get_object' ) ? OrderCouponRate::wc_object( $discounts->get_object(), 'WC_Order' ) : null;

		if ( null === $order ) {
			self::check_limits( $coupon, $discounts );
			return;
		}

		if ( ! OrderCouponRate::bind_order( $coupon, $order ) && self::needs_rate( $coupon ) ) {
			throw new \Exception( esc_html( self::refusal() ), 100 ); // WC_Coupon::E_WC_COUPON_INVALID_FILTERED.
		}

		add_action( 'woocommerce_order_applied_coupon', [ OrderCouponRate::class, 'note_applied_coupon' ], PHP_INT_MAX, 2 );

		$met = false;

		try {
			OrderPayFrame::in_order(
				$order,
				static function () use ( $coupon, $discounts ): void {
					self::check_limits( $coupon, $discounts );
				}
			);
			$met = true;
		} finally {
			if ( ! $met ) {
				OrderCouponRate::unbind( $coupon );
			}
		}
	}

	/**
	 * `woocommerce_rest_pre_insert_shop_order_object`: refuse coupon codes that need a rate on an order without one.
	 * WooCommerce removes the order's coupons before it applies the new list.
	 *
	 * @param mixed $order   WC_Order about to be saved.
	 * @param mixed $request WP_REST_Request.
	 * @return mixed The order, or WP_Error.
	 */
	public static function rest_pre_insert( $order, $request = null ) {
		$lines = $request instanceof \ArrayAccess ? $request['coupon_lines'] : null;

		if ( null === OrderCouponRate::wc_object( $order, 'WC_Order' ) || ! is_array( $lines ) || [] === $lines ) {
			return $order;
		}

		if ( null === OrderCouponRate::known_rate( self::as_saved( $order ) ) && [] !== array_filter( $lines, [ self::class, 'line_needs_rate' ] ) ) {
			return new \WP_Error( 'woocommerce_rest_invalid_coupon', self::refusal(), [ 'status' => 400 ] );
		}

		self::arm();

		return $order;
	}

	/**
	 * A new order sent without a language has none until WcLazyHooks::save_order_language() has saved it, and its rate can
	 * depend on it.
	 *
	 * @param mixed $order WC_Order about to be saved.
	 * @return mixed A copy with the language when the order is new; null when that cannot be read: no rate is known then.
	 */
	private static function as_saved( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'update_meta_data' ) || 0 !== $order->get_id() || ! empty( $order->get_meta( '_perflocale_language', true ) ) ) {
			return $order;
		}

		try {
			$router = \PerfLocale\Plugin::get_instance()->get( 'router' );

			if ( ! $router instanceof \PerfLocale\Router\LanguageRouter ) {
				return null;
			}

			$order = clone $order;
			$order->update_meta_data( '_perflocale_language', $router->get_current_slug() );

			return $order;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether a coupon_lines entry names a coupon that needs a rate; WooCommerce refuses an entry without a code itself.
	 *
	 * @param mixed $line Entry.
	 * @return bool
	 */
	private static function line_needs_rate( $line ): bool {
		$code = is_array( $line ) ? ( $line['code'] ?? null ) : null;

		if ( ! is_scalar( $code ) || '' === trim( (string) $code ) ) {
			return false;
		}

		// Read as WooCommerce reads it (v3 orders controller, calculate_coupons()).
		$code   = sanitize_text_field( (string) $code );
		$coupon = self::coupon( function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : $code );

		return null === $coupon || self::needs_rate( $coupon );
	}

	/**
	 * Whether a coupon holds an amount in the store currency: every one but a percentage without spend limits.
	 *
	 * @param object $coupon WC_Coupon.
	 * @return bool
	 */
	private static function needs_rate( object $coupon ): bool {
		if ( ! method_exists( $coupon, 'get_discount_type' ) || ! method_exists( $coupon, 'get_minimum_amount' ) || ! method_exists( $coupon, 'get_maximum_amount' ) ) {
			return true;
		}

		// Stored limits: a converted one can round to 0, which WooCommerce reads as no limit.
		return 'percent' !== $coupon->get_discount_type() || $coupon->get_minimum_amount( 'edit' ) > 0 || $coupon->get_maximum_amount( 'edit' ) > 0;
	}

	/**
	 * The coupon a code names.
	 *
	 * @param mixed  $code  Coupon code.
	 * @param string $class WooCommerce's class; a parameter, as PHPStan has no WooCommerce classes.
	 * @return object|null
	 */
	private static function coupon( $code, string $class = 'WC_Coupon' ): ?object {
		return class_exists( $class ) ? new $class( $code ) : null;
	}

	/**
	 * WooCommerce's own two spend checks and messages (class-wc-discounts.php:754-810).
	 *
	 * @param object $coupon    WC_Coupon.
	 * @param object $discounts WC_Discounts.
	 * @return void
	 * @throws \Exception When a limit is not met.
	 */
	private static function check_limits( object $coupon, object $discounts ): void {
		$outer          = self::$deciding;
		self::$deciding = $coupon;

		try {
			// Protected; a WooCommerce without them throws here, which refuses the coupon.
			foreach ( [ 'validate_coupon_minimum_amount', 'validate_coupon_maximum_amount' ] as $check ) {
				( new \ReflectionMethod( $discounts, $check ) )->invoke( $discounts, $coupon );
			}
		} finally {
			self::$deciding = $outer;
		}
	}

	/**
	 * Why a coupon was not added.
	 *
	 * @internal Also used by OrderCouponRate.
	 * @return string Not escaped.
	 */
	public static function refusal(): string {
		return __( "Coupon not added: the order's exchange rate could not be confirmed.", 'perflocale' );
	}
}
