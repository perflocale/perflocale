<?php
/**
 * WooCommerce Subscriptions: the pay link of an order in another currency than the shopper's.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Router\LanguageRouter;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subscriptions turns the pay link of its orders into a cart, which has the shopper's currency. An order is paid in its own:
 * such a link stays on WooCommerce's pay page, where OrderPayFrame charges the order as it is stored. What needs a cart, a
 * resubscribe, an early renewal or an order of 0, is continued in a language with its currency. The cart is not touched.
 * Loaded on requests with a pay link, its payment or a resubscribe link.
 *
 * @internal
 * @since 1.0.8.3
 */
final class RenewalPayPage {

	/**
	 * What a gateway must support to renew the order's subscriptions by itself.
	 *
	 * @var string
	 */
	private static string $feature = 'subscriptions';

	/**
	 * Orders asked on the Store API's route, by site and id: null for one that is paid.
	 *
	 * @var array<string, \WP_Error|null>
	 */
	private static array $answers = [];

	/**
	 * The shopper's currency before the route takes the order's (OrderPayFrame).
	 *
	 * @var string
	 */
	private static string $currency = '';

	/**
	 * `wp` 18, before pay_action (20) takes a payment and template_redirect (100) builds the cart.
	 *
	 * @return void
	 */
	public static function open(): void {
		global $wp;

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Subscriptions and WooCommerce check nonce and key; the key is compared.
		$again = $_GET['resubscribe'] ?? $_GET['subscription_renewal_early'] ?? null;

		if ( null !== $again ) {
			$sub = function_exists( 'wcs_get_subscription' ) && is_numeric( $again ) ? wcs_get_subscription( absint( $again ) ) : null;

			if ( is_object( $sub ) && method_exists( $sub, 'get_user_id' ) && get_current_user_id() > 0 && Scalar::int( $sub->get_user_id() ) === get_current_user_id() && RenewalGuard::is_foreign( $sub ) ) {
				self::stay();
				self::say( $sub );
			}

			return;
		}

		$id    = is_object( $wp ) && is_array( $wp->query_vars ?? null ) ? absint( $wp->query_vars['order-pay'] ?? 0 ) : 0; // @phpstan-ignore argument.type (absint() reads any value, as WooCommerce reads this one.)
		$order = self::order( $id, isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : '' );
		$pays  = isset( $_POST['woocommerce_pay'] );
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

		if ( null === $order ) {
			return;
		}

		$foreign = RenewalGuard::is_foreign( $order );

		// In the order's own currency a link, not a payment, goes into the cart as before; Subscriptions refuses it itself.
		if ( ! $foreign && ( ! $pays || ! self::is_renewal( $order ) ) ) {
			return;
		}

		if ( $foreign ) {
			self::stay();
		}

		$subs = self::is_renewal( $order ) || self::sells_one( $order ) ? self::payable( $order ) : 0;

		if ( 0 === $subs || ( ! $foreign && $subs > 0 ) ) {
			return;
		}

		if ( null === $subs || $subs < 0 ) {
			RenewalGuard::stop( $order );

			if ( null === $subs && function_exists( 'wc_add_notice' ) ) {
				// phpcs:ignore WordPress.WP.I18n -- Text of WooCommerce, not of this plugin.
				wc_add_notice( esc_html( translate( 'We were unable to process your order, please try again.', 'woocommerce' ) ), 'error' );
			}

			return;
		}

		if ( method_exists( $order, 'get_total' ) && 0.0 === (float) Scalar::str( $order->get_total( 'edit' ) ) ) {
			// Subscriptions asks for a payment method when a payment follows.
			RenewalGuard::stop( $order );
			self::say( $order );

			return;
		}

		// As Square does for a cart with a subscription: the next renewal is charged to that card. Not when every renewal is manual.
		if ( ! class_exists( 'WCS_Manual_Renewal_Manager' ) || ! \WCS_Manual_Renewal_Manager::is_manual_renewal_required() ) {
			add_filter( 'wc_square_credit_card_payment_form_tokenization_forced', '__return_true' );
		}

		// Subscriptions leaves the pay page to WooCommerce; in the cart it offers only methods that can renew.
		if ( function_exists( 'wcs_is_manual_renewal_enabled' ) && ! wcs_is_manual_renewal_enabled() ) {
			self::$feature = $subs > 1 ? 'multiple_subscriptions' : 'subscriptions';
			add_filter( 'woocommerce_available_payment_gateways', [ self::class, 'gateways' ], PHP_INT_MAX );
			add_filter( 'woocommerce_no_available_payment_methods_message', [ self::class, 'no_method' ], PHP_INT_MAX );
		}
	}

	/**
	 * A request to the Store API's route of an existing order: ask() when the route asks its order, answer() when it has refused.
	 *
	 * @return void
	 */
	public static function arm(): void {
		self::$currency = RenewalGuard::currency();
		add_filter( 'woocommerce_order_needs_payment', [ self::class, 'ask' ], PHP_INT_MAX, 2 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'answer' ], 10, 3 );
	}

	/**
	 * `woocommerce_order_needs_payment`, in a request to the Store API's route of an existing order: WooCommerce has authorized the
	 * order, by its key or as its customer, and asks it before it writes. One answer an order: later questions, after a payment
	 * has begun, get the same.
	 *
	 * @param mixed $needs Whether it needs a payment.
	 * @param mixed $order WC_Order.
	 * @return mixed
	 */
	public static function ask( mixed $needs, mixed $order = null ): mixed {
		if ( ! $needs || ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
			return $needs;
		}

		$key = RenewalGuard::key( $order );

		if ( ! array_key_exists( $key, self::$answers ) ) {
			self::$answers[ $key ] = null;
			self::$answers[ $key ] = self::refusal( $order );
		}

		return null === self::$answers[ $key ] ? $needs : false;
	}

	/**
	 * `rest_request_after_callbacks`: why the order was refused. WooCommerce only says that it cannot be paid for.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed
	 */
	public static function answer( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		$route = is_array( $handler ) && is_array( $handler['callback'] ?? null ) ? $handler['callback'][0] ?? null : null;

		return is_object( $route ) && is_object( $request ) && method_exists( $request, 'get_param' ) && is_a( $route, 'Automattic\\WooCommerce\\StoreApi\\Routes\\V1\\CheckoutOrder' )
			? self::$answers[ get_current_blog_id() . ':' . absint( $request->get_param( 'id' ) ) ] ?? $response // @phpstan-ignore argument.type (absint() reads any value, as WooCommerce reads this one.)
			: $response;
	}

	/**
	 * The same question as on the pay page, from the order WooCommerce has read. An ordinary order asks nothing more.
	 *
	 * @param object $order WC_Order that needs a payment.
	 * @return \WP_Error|null Null: it is paid.
	 */
	private static function refusal( object $order ): ?\WP_Error {
		if ( method_exists( $order, 'get_total' ) && 0.0 === (float) Scalar::str( $order->get_total( 'edit' ) ) ) {
			// Only Subscriptions asks for a payment method then.
			$url = method_exists( $order, 'get_checkout_payment_url' ) ? Scalar::str( $order->get_checkout_payment_url() ) : '';

			return RenewalGuard::is_foreign( $order, self::$currency ) ? new \WP_Error( 'perflocale_order_currency', html_entity_decode( wp_strip_all_tags( RenewalGuard::continue_in( $order, $url ) ), ENT_QUOTES, 'UTF-8' ), [ 'status' => 409 ] ) : null;
		}

		$subs = self::is_renewal( $order ) ? self::payable( $order ) : 0;

		if ( null !== $subs && $subs >= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.I18n -- Texts of WooCommerce, not of this plugin.
		$text = null === $subs ? translate( 'We were unable to process your order, please try again.', 'woocommerce' ) : translate( 'This order cannot be paid for. Please contact us if you need assistance.', 'woocommerce' );

		return new \WP_Error( 'perflocale_order_not_due', $text, [ 'status' => null === $subs ? 503 : 409 ] );
	}

	/**
	 * Whether the order names a subscription it renews: Subscriptions' own mark, read with the order.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function is_renewal( object $order ): bool {
		return method_exists( $order, 'get_meta' ) && ! empty( $order->get_meta( '_subscription_renewal' ) );
	}

	/**
	 * Whether a line is a subscription: a first order has no mark. The pay page loads the same products.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function sells_one( object $order ): bool {
		$items = method_exists( $order, 'get_items' ) && is_callable( [ 'WC_Subscriptions_Product', 'is_subscription' ] ) ? $order->get_items() : [];

		foreach ( is_iterable( $items ) ? $items : [] as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_product' ) && \WC_Subscriptions_Product::is_subscription( $item->get_product() ) ) { // @phpstan-ignore class.notFound (Subscriptions is not stubbed for PHPStan.)
				return true;
			}
		}

		return false;
	}

	/**
	 * The order of a pay link, when the key is its key.
	 *
	 * @param int    $id  Order id.
	 * @param string $key Bearer key.
	 * @return object|null
	 */
	private static function order( int $id, string $key ): ?object {
		$order = $id > 0 && '' !== $key && function_exists( 'wc_get_order' ) ? OrderCouponRate::wc_object( wc_get_order( $id ), 'WC_Order' ) : null;

		return null !== $order && method_exists( $order, 'get_order_key' ) && hash_equals( Scalar::str( $order->get_order_key() ), $key ) ? $order : null;
	}

	/**
	 * How many subscriptions the order pays for. Not the one a resubscribe replaces: that is history.
	 *
	 * @param object $order WC_Order.
	 * @return int|null 0: none, no concern of ours. -1: a renewal, and none of its subscriptions needs a payment. Null: they cannot be read.
	 */
	private static function payable( object $order ): ?int {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return 0;
		}

		$renewal = self::is_renewal( $order );

		// Read in the order's currency: a copy rounded to the shopper's decimals would stay in the cache.
		$at = OrderPayFrame::enter( $order );

		try {
			$subs = wcs_get_subscriptions_for_order( $order, [ 'order_type' => $renewal ? 'renewal' : [ 'parent', 'switch' ] ] );

			if ( ! is_array( $subs ) || [] === $subs ) {
				return $renewal && ( [] !== $subs || ! self::are_deleted( $order ) ) ? null : 0;
			}

			$due = array_filter( $subs, static fn( $sub ): bool => is_object( $sub ) && method_exists( $sub, 'has_status' ) && $sub->has_status( [ 'on-hold', 'pending' ] ) );

			return $renewal && [] === $due ? -1 : count( $subs );
		} catch ( \Throwable $e ) {
			return $renewal ? null : 0;
		} finally {
			if ( null !== $at ) {
				OrderPayFrame::leave( $at );
			}
		}
	}

	/**
	 * Whether every subscription the renewal names is deleted. Subscriptions leaves out one it cannot read as well, so each is
	 * asked again, and its read must have worked: the next query clears the error.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function are_deleted( object $order ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( ! function_exists( 'wcs_is_subscription' ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}

		$named = $order->get_meta( '_subscription_renewal', false );

		foreach ( is_array( $named ) ? $named : [] as $meta ) {
			if ( wcs_is_subscription( Scalar::int( is_object( $meta ) ? $meta->value ?? 0 : 0 ) ) || '' !== $wpdb->last_error ) {
				return false;
			}
		}

		return is_array( $named ) && [] !== $named;
	}

	/**
	 * Tell the shopper in which language this goes on, at this address.
	 *
	 * @param object $order Order or subscription.
	 * @return void
	 */
	private static function say( object $order ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( RenewalGuard::continue_in( $order, LanguageRouter::current_request_url() ), 'notice' );
		}
	}

	/**
	 * Leave out Subscriptions' redirect into the cart, for this request.
	 *
	 * @return void
	 */
	private static function stay(): void {
		$hooks = $GLOBALS['wp_filter'] ?? null;
		$hook  = is_array( $hooks ) ? $hooks['template_redirect'] ?? null : null;

		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : [] as $priority => $callbacks ) {
			foreach ( is_array( $callbacks ) ? $callbacks : [] as $callback ) {
				$function = is_array( $callback ) ? $callback['function'] ?? null : null;

				// Renewal, first payment, resubscribe, switch and early renewal are subclasses.
				if ( is_array( $function ) && 'maybe_setup_cart' === ( $function[1] ?? '' ) && is_object( $function[0] ?? null ) && is_a( $function[0], 'WCS_Cart_Renewal' ) ) {
					remove_action( 'template_redirect', $function, (int) $priority );
				}
			}
		}
	}

	/**
	 * `woocommerce_available_payment_gateways` when the shop takes no manual renewals.
	 *
	 * @param mixed $gateways Gateways by id.
	 * @return mixed
	 */
	public static function gateways( mixed $gateways ): mixed {
		return is_array( $gateways )
			? array_filter( $gateways, static fn( $gateway ): bool => is_object( $gateway ) && method_exists( $gateway, 'supports' ) && $gateway->supports( self::$feature ) )
			: $gateways;
	}

	/**
	 * `woocommerce_no_available_payment_methods_message`: Subscriptions' own words in the cart, from its translation.
	 *
	 * @return string
	 */
	public static function no_method(): string {
		// phpcs:ignore WordPress.WP.I18n -- Text of Subscriptions, not of this plugin.
		return esc_html( translate( 'Sorry, it seems there are no available payment methods which support subscriptions. Please contact us if you require assistance or wish to make alternate arrangements.', 'woocommerce-subscriptions' ) );
	}
}
