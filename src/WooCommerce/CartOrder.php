<?php
/**
 * WooCommerce: how a cart finds its own order again in another language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Plugin;
use PerfLocale\Router\LanguageRouter;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Callbacks of WooCommerce's cart hash; loaded when one fires, so never on a page without a cart.
 *
 * @internal
 */
final class CartOrder {

	/**
	 * This request's last cart hash: with the language, as orders before 1.0.8.3 hold it, and as it is now.
	 *
	 * @var array{0: string, 1: string}
	 */
	private static array $cart_hash_forms = [ '', '' ];

	/**
	 * Whether this request made the block scripts read the cart again.
	 *
	 * @var bool
	 */
	private static bool $browser_cart_expired = false;

	/**
	 * Add the currency to the WooCommerce cart hash, never the language: WooCommerce and Stripe find a cart's paid or unfinished
	 * order by it, and the same cart in another language must not be charged again. Fragments follow the language by their keys.
	 *
	 * @param mixed $hash Cart hash; '' for an empty cart.
	 * @return mixed
	 */
	public static function add_currency_to_cart_hash( $hash ) {
		if ( ! is_string( $hash ) || '' === $hash ) {
			return $hash;
		}

		// Checkout asks for the hash before it resumes an order (WC_Checkout::create_order()): hooked here, no page view pays for it.
		add_action( 'woocommerce_resume_order', [ self::class, 'save_resumed_order_language' ] );

		$plugin = Plugin::get_instance();
		$slug   = self::slug();
		$new    = $plugin->settings()->get( 'wc_currency_per_lang', false ) ? md5( $hash . '_' . self::currency() ) : $hash;

		self::$cart_hash_forms = [ '' === $slug ? $hash : md5( $hash . '_' . $slug ), $new ];

		return $new;
	}

	/**
	 * WooCommerce's block scripts use the last cart they read while its hash equals this cookie. On the page view that changes
	 * the cart's language (its marker still names the other one) the cookie differs, so they read the cart again.
	 *
	 * @param mixed $set Whether the cart cookies are set (a cart with items) or removed.
	 * @return void
	 */
	public static function expire_browser_cart( $set = true ): void {
		$woo     = function_exists( 'WC' ) ? WC() : null;
		$session = is_object( $woo ) && property_exists( $woo, 'session' ) ? $woo->session : null;
		$cart    = is_object( $woo ) && property_exists( $woo, 'cart' ) ? $woo->cart : null;

		if ( ! $set || ! is_object( $session ) || ! method_exists( $session, 'get' ) || ! LanguageRouter::url_named() ) {
			return;
		}

		// Kept for the request: WooCommerce sets the cookie again at shutdown, after the marker is settled.
		$key                        = self::marker_key();
		self::$browser_cart_expired = self::$browser_cart_expired || ( '' !== $key && $session->get( 'perflocale_cart_lang' ) !== $key );

		if ( self::$browser_cart_expired && is_object( $cart ) && method_exists( $cart, 'get_cart_hash' ) && function_exists( 'wc_setcookie' ) ) {
			$_COOKIE['woocommerce_cart_hash'] = md5( Scalar::str( $cart->get_cart_hash() ) . '_' . $key );
			wc_setcookie( 'woocommerce_cart_hash', $_COOKIE['woocommerce_cart_hash'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The hash set on the line above, not the request's.
		}
	}

	/**
	 * An order placed before 1.0.8.3 holds the cart hash with the language; for this request's own cart, language and currency
	 * it reads as today's, so an order open during the update is found and not charged twice. Remove in a later release.
	 *
	 * @param mixed $hash  The order's cart hash.
	 * @param mixed $order WC_Order.
	 * @return mixed
	 */
	public static function read_old_cart_hash( $hash, $order = null ) {
		return $hash === self::$cart_hash_forms[0] && is_object( $order ) && is_a( get_class( $order ), 'WC_Abstract_Order', true )
			&& method_exists( $order, 'get_currency' ) && $order->get_currency( 'edit' ) === self::currency()
			? self::$cart_hash_forms[1] : $hash;
	}

	/**
	 * `woocommerce_resume_order`: the unpaid order checkout reuses takes the language of this try.
	 *
	 * @param mixed $order_id Order ID.
	 * @return void
	 */
	public static function save_resumed_order_language( $order_id ): void {
		( new EmailTranslation() )->save_resumed_order_language( $order_id );
	}

	/**
	 * The add-on's cart marker.
	 *
	 * @return string '' while no language is decided.
	 */
	private static function marker_key(): string {
		$registry = Plugin::get_instance()->get( Plugin::SERVICE_ADDONS );
		$addons   = method_exists( $registry, 'get_loaded_addons' ) ? $registry->get_loaded_addons() : [];
		$addon    = is_array( $addons ) ? ( $addons['woocommerce'] ?? null ) : null;

		return $addon instanceof \PerfLocaleWooCommerce ? $addon->marker_key() : '';
	}

	/**
	 * Language slug of this request.
	 *
	 * @return string '' while none is decided.
	 */
	private static function slug(): string {
		$plugin = Plugin::get_instance();
		$router = $plugin->has( 'router' ) ? $plugin->get( 'router' ) : null;

		return null !== $router && method_exists( $router, 'get_current_slug' ) ? Scalar::str( $router->get_current_slug() ) : '';
	}

	/**
	 * Currency of this request.
	 *
	 * @return string
	 */
	private static function currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? Scalar::str( get_woocommerce_currency() ) : '';
	}
}
