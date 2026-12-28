<?php
/**
 * WooCommerce Subscriptions: what must not be paid in another currency than the order's.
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
 * An order is paid in its own currency. A cart with a line of an order or subscription in another one, because the shopper changed
 * the language, stays as it is and is not sold. Nothing here writes to the cart or its session.
 * Loaded when a cart is checked before it is sold, in shops with Subscriptions, and by RenewalPayPage.
 *
 * @internal
 * @since 1.0.8.3
 */
final class RenewalGuard {

	/** Cart item keys of Subscriptions, and in each the order or subscription, most specific first. */
	private const KEYS   = [ 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ];
	private const ORDERS = [ 'renewal_order_id', 'order_id', 'subscription_id' ];

	/** WooCommerce's Store API. */
	private const STORE_API = 'Automattic\\WooCommerce\\StoreApi\\';

	/**
	 * Orders that are not payable in this request, by site and id.
	 *
	 * @var array<string, true>
	 */
	private static array $stopped = [];

	/**
	 * Whether an order or subscription has another currency than this request.
	 *
	 * @param object $order WC_Order or WC_Subscription.
	 * @param string $now   This request's currency, when noted before.
	 * @return bool
	 */
	public static function is_foreign( object $order, string $now = '' ): bool {
		$code = self::code( $order );

		return null !== MultiCurrency::$hooked && '' !== $code && $code !== ( '' === $now ? self::currency() : $now );
	}

	/**
	 * The shopper's currency now.
	 *
	 * @return string
	 */
	public static function currency(): string {
		return null === MultiCurrency::$hooked ? '' : OrderCouponRate::currency_code( MultiCurrency::$hooked->filter_currency( get_option( 'woocommerce_currency' ) ) );
	}

	/**
	 * `woocommerce_check_cart_items`, on the cart page and before every checkout, classic or block: a line that cannot be paid here
	 * is named, and the checkout is refused as a whole. Taken out of the cart, the rest is sold.
	 *
	 * @return void
	 */
	public static function check(): void {
		foreach ( self::texts() as $text ) {
			if ( ! wc_has_notice( $text, 'error' ) ) { // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
				wc_add_notice( $text, 'error' ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
			}
		}
	}

	/**
	 * One text for each line of the cart that cannot be paid here.
	 *
	 * @return array<int, string> Escaped, with links.
	 */
	private static function texts(): array {
		$texts = [];

		foreach ( self::lines() as [ $item, $order ] ) {
			$text = null === $order
				// phpcs:ignore WordPress.WP.I18n -- Text of WooCommerce, not of this plugin.
				? esc_html( translate( 'We were unable to process your order, please try again.', 'woocommerce' ) )
				: ( self::is_subscription( $order ) ? self::continue_in( $order, function_exists( 'wc_get_cart_url' ) ? Scalar::str( wc_get_cart_url() ) : '' ) : self::pay_from( $order ) );
			$name = is_object( $item['data'] ?? null ) && method_exists( $item['data'], 'get_name' ) ? Scalar::str( $item['data']->get_name() ) : '';

			$texts[] = ( '' === $name ? '' : esc_html( $name ) . ': ' ) . $text;
		}

		return array_values( array_unique( $texts ) );
	}

	/**
	 * `woocommerce_paypal_payments_create_order_request_started`: PayPal's express buttons build an order from the cart without
	 * asking WooCommerce's checkout.
	 *
	 * @param mixed $data Request data.
	 * @return void
	 * @throws \RuntimeException Answered by PayPal's endpoint as its error.
	 */
	public static function paypal( mixed $data ): void {
		// 'pay-now' is an order on its pay page.
		if ( is_array( $data ) && 'pay-now' !== ( $data['context'] ?? '' ) && [] !== self::lines() ) {
			// phpcs:ignore WordPress.WP.I18n, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Text of WooCommerce; sent as JSON.
			throw new \RuntimeException( translate( 'We were unable to process your order, please try again.', 'woocommerce' ) );
		}
	}

	/**
	 * `rest_dispatch_request` and WooCommerce's `woocommerce_hydration_dispatch_request` (a page that prepares its block checkout):
	 * after the permission check, before the block checkout reads, reuses or rewrites an order.
	 *
	 * @param mixed $result  Null: the route runs.
	 * @param mixed $request WP_REST_Request.
	 * @param mixed $path    Route.
	 * @param mixed $handler Route handler.
	 * @return mixed
	 */
	public static function refuse( mixed $result, mixed $request = null, mixed $path = '', mixed $handler = null ): mixed {
		$route = is_array( $handler ) && is_array( $handler['callback'] ?? null ) ? $handler['callback'][0] ?? null : null;

		if ( null !== $result || ! is_object( $route ) || ! is_a( $route, self::STORE_API . 'Routes\\V1\\Checkout' ) ) {
			return $result;
		}

		$error = self::cart_error();

		return null === $error ? null : rest_convert_error_to_response( $error );
	}

	/**
	 * WooCommerce's error for a cart it does not sell: the page shows the text and a link to the cart. A cart without a line of
	 * Subscriptions is not loaded here.
	 *
	 * @return \WP_Error|null
	 * @throws \Throwable When WooCommerce cannot load the cart and has no way to keep the rest of it from being saved.
	 */
	private static function cart_error(): ?\WP_Error {
		if ( ! did_action( 'woocommerce_load_cart_from_session' ) ) {
			$loader = self::STORE_API . 'Utilities\\CartController';

			try {
				if ( ! self::is_stored() || ! method_exists( $loader, 'load_cart' ) ) { // @phpstan-ignore function.impossibleType (WooCommerce is not stubbed for PHPStan.)
					return null;
				}

				( new $loader() )->load_cart(); // @phpstan-ignore class.notFound, method.nonObject (WooCommerce is not stubbed for PHPStan.)
			} catch ( \Throwable $e ) {
				if ( ! is_callable( [ 'WC_Cart_Session', 'set_updates_enabled_for_cart' ] ) ) {
					throw $e;
				}

				if ( WC()->cart instanceof \WC_Cart ) { // @phpstan-ignore function.notFound, property.nonObject, class.notFound (WooCommerce is not stubbed for PHPStan.)
					\WC_Cart_Session::set_updates_enabled_for_cart( WC()->cart, false ); // @phpstan-ignore class.notFound, function.notFound, property.nonObject (WooCommerce is not stubbed for PHPStan.)
				}

				// phpcs:ignore WordPress.WP.I18n -- The route's own answer then.
				return new \WP_Error( 'woocommerce_rest_unknown_server_error', translate( 'The cart could not be loaded. Please try again.', 'woocommerce' ), [ 'status' => 500 ] );
			}
		}

		$texts = array_unique( array_map( 'wp_strip_all_tags', self::texts() ) );

		return [] === $texts ? null : new \WP_Error( 'woocommerce_rest_cart_item_error', html_entity_decode( implode( ' ', $texts ), ENT_QUOTES, 'UTF-8' ), [ 'status' => 409 ] );
	}

	/**
	 * Whether the stored cart, not loaded yet, has a line of Subscriptions. The route opens the same session next, and WooCommerce
	 * takes the customer's saved cart when the session has none.
	 *
	 * @return bool
	 * @throws \Throwable When the session cannot be opened.
	 */
	private static function is_stored(): bool {
		$was = WC()->session; // @phpstan-ignore function.notFound, property.nonObject (WooCommerce is not stubbed for PHPStan.)

		try {
			$tokens = self::STORE_API . 'Utilities\\CartTokenUtils';
			$token  = Scalar::str( wp_unslash( $_SERVER['HTTP_CART_TOKEN'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Its signature is checked.

			if ( '' !== $token && is_callable( [ $tokens, 'validate_cart_token' ] ) && $tokens::validate_cart_token( $token ) ) {
				add_filter( 'woocommerce_session_handler', static fn(): string => self::STORE_API . 'SessionHandler' );
			}

			WC()->initialize_session(); // @phpstan-ignore function.notFound, method.nonObject (WooCommerce is not stubbed for PHPStan.)
		} catch ( \Throwable $e ) {
			// Half a session would pass for an opened one. Not "no line" either: a second try can succeed.
			WC()->session = $was; // @phpstan-ignore function.notFound, property.nonObject (WooCommerce is not stubbed for PHPStan.)

			throw $e;
		}

		$user  = get_current_user_id();
		$saved = $user > 0 ? get_user_meta( $user, '_woocommerce_persistent_cart_' . get_current_blog_id(), true ) : [];

		foreach ( [ WC()->session->get( 'cart' ), is_array( $saved ) ? $saved['cart'] ?? [] : [] ] as $cart ) { // @phpstan-ignore function.notFound, property.nonObject, method.nonObject (WooCommerce is not stubbed for PHPStan.)
			foreach ( is_array( $cart ) ? $cart : [] as $item ) {
				if ( 0 !== self::id( is_array( $item ) ? $item : [] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * `woocommerce_add_to_cart_validation`: a way into the cart RenewalPayPage does not know. The line of an order in another currency
	 * stays out.
	 *
	 * @param mixed $passed     Verdict so far.
	 * @param mixed $product_id Product.
	 * @param mixed $quantity   Quantity.
	 * @param mixed $variation  Variation.
	 * @param mixed $attributes Attributes.
	 * @param mixed $data       Cart item data.
	 * @return mixed
	 */
	public static function keep_out( mixed $passed, mixed $product_id = 0, mixed $quantity = 0, mixed $variation = 0, mixed $attributes = [], mixed $data = [] ): mixed {
		$id    = self::id( is_array( $data ) ? $data : [] );
		$order = $id > 0 ? wc_get_order( $id ) : null; // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)

		return is_object( $order ) && self::is_foreign( $order ) ? false : $passed;
	}

	/**
	 * This order is not paid in this request, whatever asks. Only for an order refused at the start: one that is being paid never
	 * gets another answer.
	 *
	 * @param object $order WC_Order.
	 * @return void
	 */
	public static function stop( object $order ): void {
		self::$stopped[ self::key( $order ) ] = true;
		add_filter( 'woocommerce_order_needs_payment', [ self::class, 'stopped' ], PHP_INT_MAX, 2 );
	}

	/**
	 * `woocommerce_order_needs_payment` after stop().
	 *
	 * @param mixed $needs Whether it needs a payment.
	 * @param mixed $order WC_Order.
	 * @return mixed
	 */
	public static function stopped( mixed $needs, mixed $order = null ): mixed {
		return is_object( $order ) && isset( self::$stopped[ self::key( $order ) ] ) ? false : $needs;
	}

	/**
	 * An order of this site.
	 *
	 * @param object $order WC_Order.
	 * @return string
	 */
	public static function key( object $order ): string {
		return get_current_blog_id() . ':' . ( method_exists( $order, 'get_id' ) ? Scalar::int( $order->get_id() ) : 0 );
	}

	/**
	 * Where a subscription is continued: the same address in a language with its currency.
	 *
	 * @param object $order Subscription or order.
	 * @param string $url   Address in this language.
	 * @return string Escaped.
	 */
	public static function continue_in( object $order, string $url ): string {
		[ $url, $name ] = self::there( $order, $url );

		if ( '' === $url || '' === $name ) {
			// phpcs:ignore WordPress.WP.I18n -- Text of WooCommerce, not of this plugin.
			return esc_html( translate( 'This order cannot be paid for. Please contact us if you need assistance.', 'woocommerce' ) );
		}

		/* translators: 1: currency code, for example EUR. 2: language name. The whole sentence is a link. */
		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( sprintf( __( 'This subscription is in %1$s. Continue in %2$s.', 'perflocale' ), self::code( $order ), $name ) ) );
	}

	/**
	 * An address in a language with the order's currency: the one it was bought in, or the first.
	 *
	 * @param object $order Subscription or order.
	 * @param string $url   Address in this language.
	 * @return array{0: string, 1: string} Address, language name; as given and empty when no language has the currency.
	 */
	private static function there( object $order, string $url ): array {
		$code   = self::code( $order );
		$plugin = \PerfLocale\Plugin::get_instance();
		$router = $plugin->get( 'router' );
		$own    = method_exists( $order, 'get_meta' ) ? Scalar::str( $order->get_meta( '_perflocale_language' ) ) : '';
		$found  = null;

		foreach ( $router instanceof \PerfLocale\Router\LanguageRouter ? $router->get_routable_languages() : [] as $language ) {
			$slug = Scalar::str( $language->slug ?? '' );
			$row  = MultiCurrency::$hooked?->get_currency_for_language( $slug );

			if ( '' !== $slug && $code === OrderCouponRate::currency_code( $row['currency_code'] ?? get_option( 'woocommerce_currency' ) ) && ( null === $found || $slug === $own ) ) {
				$found = $language;
			}
		}

		if ( null === $found || '' === $url ) {
			return [ $url, '' ];
		}

		$there = $plugin->get( 'url_converter' );

		return [ $there instanceof \PerfLocale\Router\UrlConverter ? $there->convert( $url, Scalar::str( $found->slug ?? '' ) ) : $url, Scalar::str( $found->native_name ?? $found->slug ?? '' ) ];
	}

	/**
	 * Lines of the cart that cannot be paid in this request.
	 *
	 * @return array<int, array{0: array<mixed>, 1: object|null}> Cart item, its order or subscription; null when that cannot be read.
	 */
	private static function lines(): array {
		$cart  = function_exists( 'WC' ) ? WC()->cart : null; // @phpstan-ignore property.nonObject (WooCommerce is not stubbed for PHPStan.)
		$lines = [];

		foreach ( is_object( $cart ) && is_array( $cart->cart_contents ?? null ) ? $cart->cart_contents : [] as $item ) {
			$item = is_array( $item ) ? $item : [];
			$id   = self::id( $item );

			if ( 0 === $id ) {
				continue;
			}

			$order = wc_get_order( $id ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
			$order = is_object( $order ) && '' !== self::code( $order ) && ! RenewalCart::unread( $item['data'] ?? null ) ? $order : null;

			if ( null === $order || self::is_foreign( $order ) ) {
				$lines[] = [ $item, $order ];
			}
		}

		return $lines;
	}

	/**
	 * The order or subscription a cart line pays for or comes from.
	 *
	 * @param array<mixed> $item Cart item.
	 * @return int 0: none.
	 */
	private static function id( array $item ): int {
		foreach ( self::KEYS as $key ) {
			$line = is_array( $item[ $key ] ?? null ) ? $item[ $key ] : [];

			foreach ( self::ORDERS as $id ) {
				if ( ! empty( $line[ $id ] ) && is_numeric( $line[ $id ] ) ) {
					return (int) $line[ $id ];
				}
			}
		}

		return 0;
	}

	/**
	 * An order that is already in the cart.
	 *
	 * @param object $order WC_Order.
	 * @return string Escaped.
	 */
	private static function pay_from( object $order ): string {
		/* translators: %s: currency code, for example EUR. The whole sentence can be a link to the payment page. */
		$text = esc_html( sprintf( __( 'This subscription payment is in %s. Pay it from your account page.', 'perflocale' ), self::code( $order ) ) );

		return method_exists( $order, 'get_checkout_payment_url' ) ? sprintf( '<a href="%s">%s</a>', esc_url( self::there( $order, Scalar::str( $order->get_checkout_payment_url() ) )[0] ), $text ) : $text;
	}

	/**
	 * Whether the line comes from a subscription: no order to pay exists.
	 *
	 * @param object $order WC_Order or WC_Subscription.
	 * @return bool
	 */
	private static function is_subscription( object $order ): bool {
		return function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order );
	}

	/**
	 * Stored currency.
	 *
	 * @param object $order WC_Order.
	 * @return string
	 */
	private static function code( object $order ): string {
		return method_exists( $order, 'get_currency' ) ? OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) : '';
	}
}
