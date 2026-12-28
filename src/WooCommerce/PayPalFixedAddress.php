<?php
/**
 * WooCommerce multi-currency: PayPal gets the shop address as fixed where its shipping callback could not price the order.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce's PayPal "address override" for one create-order request, where PayPalShippingCallback would decline: PayPal then
 * has no callback to send. Hooked while an order is placed or paid (OrderPayRoutes::fix_paypal_address()).
 *
 * @internal
 */
final class PayPalFixedAddress {

	/**
	 * WooCommerce's shipping callback, as get_rest_url() passes it.
	 */
	private const ROUTE = '/wc/v3/paypal-standard/update-shipping';

	/**
	 * WooCommerce's request => the shop's gateway it was built with, once it got a copy.
	 *
	 * @var \WeakMap<object, object>|null
	 */
	private static ?\WeakMap $shared = null;

	/**
	 * The next callback address with the page's language => without it.
	 *
	 * @var array<string, string>|null Null: the address names the page's language.
	 */
	private static ?array $plain = null;

	/**
	 * `woocommerce_order_needs_shipping`: the last filter before WooCommerce reads the option. The answer passes through.
	 *
	 * @param mixed $needs Whether the order needs shipping.
	 * @param mixed $order WC_Order.
	 * @return mixed
	 */
	public static function before_option( mixed $needs, mixed $order = null ): mixed {
		if ( $needs && is_object( $order ) ) {
			try {
				self::prepare( $order );
			} catch ( \Throwable $e ) {
				// WooCommerce's request stays as it is; PayPalShippingCallback still declines.
				unset( $e );
			}
		}

		return $needs;
	}

	/**
	 * Give the request asking now a copy of its gateway with the option on, when this order needs it. The shop's gateway object
	 * is shared and saves its settings, so it is never changed.
	 *
	 * @param object $order WC_Order.
	 * @return void
	 */
	private static function prepare( object $order ): void {
		$request = self::request();

		if ( null === $request ) {
			return;
		}

		self::$shared ??= new \WeakMap();
		$property       = new \ReflectionProperty( $request['class'], 'gateway' );
		$gateway        = self::$shared[ $request['object'] ] ?? $property->getValue( $request['object'] );

		if ( ! is_object( $gateway ) ) {
			return;
		}

		// One request object can serve a second order.
		$property->setValue( $request['object'], $gateway );
		self::$plain = null;

		$router = \PerfLocale\Plugin::get_instance()->router();

		if ( self::can_price( $order, $router->get_current_slug() ) ) {
			return;
		}

		if ( ! self::has_full_address( $request, $gateway, $order ) ) {
			// Open: the callback runs in the default language when that one can price the order.
			if ( self::can_price( $order, \PerfLocale\Util\Scalar::str( $router->get_default_language()->slug ?? '' ) ) ) {
				self::$plain = [];
				add_filter( 'rest_url', [ self::class, 'before_language' ], 9, 3 );
				add_filter( 'rest_url', [ self::class, 'after_language' ], 11, 2 );
			}

			return;
		}

		$copy = clone $gateway;

		if ( property_exists( $copy, 'settings' ) && is_array( $copy->settings ) ) {
			$copy->settings['address_override'] = 'yes';
			self::$shared[ $request['object'] ] = $gateway;
			$property->setValue( $request['object'], $copy );
		}
	}

	/**
	 * WooCommerce's create-order request asking right now, or null: needs_shipping() is asked in many other places.
	 *
	 * @return array{object: object, class: class-string}|null The request and the class that declares its private members.
	 */
	private static function request(): ?array {
		$trace = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 10 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads the caller; no output.

		foreach ( $trace as $i => $frame ) {
			if ( 'needs_shipping' === $frame['function'] ) {
				$caller = $trace[ $i + 1 ] ?? [];

				return 'get_paypal_shipping_preference' === ( $caller['function'] ?? '' ) && isset( $caller['object'], $caller['class'] )
					? [
						'object' => $caller['object'],
						'class'  => $caller['class'],
					] : null;
			}
		}

		return null;
	}

	/**
	 * Whether the shipping callback could price the order in a language: both in the store currency. The language's own row, not
	 * get_woocommerce_currency(): the order-pay frame answers with the order's currency.
	 *
	 * @param object $order WC_Order.
	 * @param string $slug  Language.
	 * @return bool
	 */
	private static function can_price( object $order, string $slug ): bool {
		$row = ( new MultiCurrency() )->get_currency_for_language( $slug );

		return PayPalShippingCallback::in_store_currency( $order, null === $row ? get_option( 'woocommerce_currency', '' ) : $row['currency_code'], $row['exchange_rate'] ?? 1.0 );
	}

	/**
	 * `rest_url` 9, before the page's language goes on the address (UrlConverter, 10): keep it as it is.
	 *
	 * @param mixed $url     REST URL.
	 * @param mixed $path    Route.
	 * @param mixed $blog_id Blog, or null.
	 * @return mixed
	 */
	public static function before_language( mixed $url, mixed $path = '', mixed $blog_id = null ): mixed {
		if ( null !== self::$plain && is_string( $url ) && self::ROUTE === $path ) {
			$converter   = \PerfLocale\Plugin::get_instance()->url_converter();
			$named       = $converter->preserve_rest_language_prefix( $url, $path, $blog_id );
			self::$plain = is_string( $named ) ? [ $named => self::bare( $url, $converter ) ] : null;
		}

		return $url;
	}

	/**
	 * The address without a language. Plain permalinks build it on home_url(), which names the language already: back to the
	 * stored home address, unless another plugin changed it.
	 *
	 * @param string                          $url       REST URL.
	 * @param \PerfLocale\Router\UrlConverter $converter Converter.
	 * @return string
	 */
	private static function bare( string $url, \PerfLocale\Router\UrlConverter $converter ): string {
		$home  = get_option( 'home' );
		$parts = explode( 'index.php?', $url, 2 );

		if ( ! isset( $parts[1] ) || ! is_string( $home ) ) {
			return $url;
		}

		$home = rtrim( set_url_scheme( $home, (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), '/' ) . '/';

		return $converter->add_language_prefix( $home ) === $parts[0] ? $home . 'index.php?' . $parts[1] : $url;
	}

	/**
	 * `rest_url` 11: this one callback address without the page's language; one that another plugin changed stays.
	 *
	 * @param mixed $url  REST URL.
	 * @param mixed $path Route.
	 * @return mixed
	 */
	public static function after_language( mixed $url, mixed $path = '' ): mixed {
		if ( null !== self::$plain && is_string( $url ) && self::ROUTE === $path ) {
			$url         = self::$plain[ $url ] ?? $url;
			self::$plain = null;
		}

		return $url;
	}

	/**
	 * Whether WooCommerce would send the order's shipping address (it refuses an override without one), street included:
	 * WooCommerce does not ask for the street, and without one the buyer could not add it in PayPal.
	 *
	 * @param array{object: object, class: class-string} $request WooCommerce's request.
	 * @param object                                     $gateway The shop's gateway.
	 * @param object                                     $order   WC_Order.
	 * @return bool
	 */
	private static function has_full_address( array $request, object $gateway, object $order ): bool {
		// WooCommerce 10.3 and 10.4 send the billing address when "Send shipping details" is off.
		if ( is_a( $request['object'], 'WC_Gateway_Paypal_Request' ) && ( ! method_exists( $gateway, 'get_option' ) || 'yes' !== $gateway->get_option( 'send_shipping' ) ) ) {
			return false;
		}

		$shipping = ( new \ReflectionMethod( $request['class'], 'get_paypal_order_shipping' ) )->invoke( $request['object'], $order );
		$address  = is_array( $shipping ) ? ( $shipping['address'] ?? null ) : null;

		return is_array( $address ) && '' !== ( $address['address_line_1'] ?? '' );
	}
}
