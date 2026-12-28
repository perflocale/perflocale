<?php
/**
 * WooCommerce multi-currency: cart prices other plugins read converted and write back.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers perflocale/woocommerce/price_in_active_currency for prices a known plugin's own hook announces, and converts that
 * plugin's fixed amounts. Loaded when such a hook runs.
 *
 * @internal
 * @since 1.0.8.3
 */
final class CartPriceBridges {

	/**
	 * Cart product object => the price the plugin writes on it and the rate it is at.
	 *
	 * @var \WeakMap<object, array{price: string, rate: float}>|null
	 */
	private static ?\WeakMap $written = null;

	/**
	 * Whether the running getter filter is get_price()'s and the price was written in the shopper's currency; never at rate 1.
	 *
	 * @param mixed  $price   The price the getter's filters pass on.
	 * @param object $product WC_Product.
	 * @return bool
	 */
	public static function is_written( mixed $price, object $product ): bool {
		// Not the regular and the sale price: set_price() does not write them.
		if ( ! is_numeric( $price ) || ! str_ends_with( (string) current_filter(), '_get_price' ) || 1.0 === self::rate() || ! method_exists( $product, 'get_price' ) ) {
			return false;
		}

		/**
		 * Whether the price on this product object is in the shopper's currency already, so it is not converted.
		 *
		 * For a plugin that reads get_price() and writes the result back with set_price(). Only `true` counts, and only for
		 * get_price(). Return it for the object you wrote, never for every product; a price you read with
		 * get_price( 'edit' ) or stored yourself is in the store currency. Not run when both currencies are the same.
		 *
		 * @hook perflocale/woocommerce/price_in_active_currency
		 * @since 1.0.8.3
		 *
		 * @param bool   $in_active Default false: a store-currency price, converted once.
		 * @param object $product   The product (WC_Product); read what it holds with get_price( 'edit' ).
		 */
		$in_active = apply_filters( 'perflocale/woocommerce/price_in_active_currency', false, $product );

		// A price another getter filter put in its place is not the written one.
		return true === $in_active && \PerfLocale\Util\Scalar::str( $product->get_price( 'edit' ) ) === (string) $price;
	}

	/**
	 * Discount Rules: `advanced_woo_discount_rules_do_apply_price_discount`, run right before it writes $price.
	 *
	 * @param mixed $apply Whether it writes the price.
	 * @param mixed $price The discounted price.
	 * @param mixed $item  Cart item.
	 * @return mixed $apply, unchanged.
	 */
	public static function discount_rules_price( $apply, $price = null, $item = null ) {
		if ( $apply && is_numeric( $price ) ) {
			// As set_price() stores it.
			self::mark( $item, \PerfLocale\Util\Scalar::str( wc_format_decimal( $price ) ) ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
		}

		return $apply;
	}

	/**
	 * Discount Rules: a fixed amount of a rule (discount, price, minimum subtotal), which it applies to converted prices.
	 *
	 * @param mixed $amount Stored amount.
	 * @param mixed $type   What it is: 'flat' for a discount.
	 * @return mixed
	 */
	public static function discount_rules_amount( $amount, $type = '' ) {
		$rate = self::rate();

		if ( 1.0 === $rate || ! is_numeric( $amount ) ) {
			return $amount;
		}

		// A price above 0 stays above 0; a discount rounded up to one unit could make the product free.
		return 'flat' === $type ? round( (float) $amount * $rate, \PerfLocale\Util\Scalar::int( wc_get_price_decimals() ) ) : MultiCurrency::convert_amount( (float) $amount, $rate ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
	}

	/**
	 * `perflocale/woocommerce/price_in_active_currency`: true while the object holds the announced price at the rate it was
	 * written at; a price another plugin wrote later is a store price again.
	 *
	 * @param mixed $in_active Answer so far.
	 * @param mixed $product   WC_Product.
	 * @return mixed
	 */
	public static function answer( $in_active, $product = null ) {
		if ( true === $in_active || ! is_object( $product ) || ! isset( self::$written[ $product ] ) || ! method_exists( $product, 'get_price' ) ) {
			return $in_active;
		}

		$mark = self::$written[ $product ];
		$held = \PerfLocale\Util\Scalar::str( $product->get_price( 'edit' ) );

		return self::rate() === $mark['rate'] && $held === $mark['price'];
	}

	/**
	 * Remember the price a plugin writes on a cart item's product object; not on its clones or on the same product elsewhere.
	 *
	 * @param mixed  $item  Cart item.
	 * @param string $price The price as stored on the object.
	 * @return void
	 */
	private static function mark( $item, string $price ): void {
		$product = is_array( $item ) ? ( $item['data'] ?? null ) : null;
		$rate    = self::rate();

		// At 1.0 (also before a language is decided) the plugin reads, and writes, store prices.
		if ( 1.0 === $rate || ! is_object( $product ) ) {
			return;
		}

		if ( null === self::$written ) {
			self::$written = new \WeakMap();
			add_filter( 'perflocale/woocommerce/price_in_active_currency', [ self::class, 'answer' ], 10, 2 );
		}

		self::$written[ $product ] = [
			'price' => $price,
			'rate'  => $rate,
		];
	}

	/**
	 * The rate product prices are converted at now.
	 *
	 * @return float
	 */
	private static function rate(): float {
		return null === MultiCurrency::$hooked ? 1.0 : MultiCurrency::$hooked->get_exchange_rate();
	}
}
