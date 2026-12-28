<?php
/**
 * WooCommerce cart re-price on wc-ajax, front-end admin-ajax and other plugins' REST requests.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by PerfLocaleWooCommerce (recalculate_cart_for_ajax(), open_store_api_cart_window()); a page view never
 * loads it.
 *
 * @internal
 */
final class PerfLocaleWooCommerceCartAjax {

	/** WooCommerce actions that read no cart totals: a location hash, a variation's data. */
	private const NO_CART = [
		'get_customer_location' => true,
		'get_variation'         => true,
	];

	/**
	 * Re-price before the handler reads saved totals. wc-ajax whatever chose the language (its handler prices in it); admin-ajax
	 * only when its URL named the language, so a wp-admin screen never re-prices a manager's cart. No page exclusions: a 404
	 * or feed main query still dispatches the action.
	 *
	 * The page's own admin-ajax address names the language in its query. Named by the host alone it can be a background job with
	 * the shopper's cookies: right totals for that request, the saved cart stays.
	 *
	 * @param \PerfLocaleWooCommerce $wc The add-on.
	 * @return void
	 */
	public static function reprice( \PerfLocaleWooCommerce $wc ): void {
		$saves = true;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Action names compared only; WooCommerce checks its nonces.
		if ( defined( 'WC_DOING_AJAX' ) ) {
			$action = isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) ? sanitize_text_field( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		} elseif ( is_admin() && wp_doing_ajax() && \PerfLocale\Router\LanguageRouter::url_named() ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? (string) preg_replace( '#^woocommerce_#', '', sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) ) : '';
			$saves  = isset( $_GET[ \PerfLocale\Router\UrlConverter::query_var() ] );
		} else {
			return;
		}
		// phpcs:enable

		if ( isset( self::NO_CART[ $action ] ) ) {
			return;
		}

		if ( $saves ) {
			$wc->reprice_if_stale();
		} else {
			self::price_copy( $wc );
		}
	}

	/**
	 * A REST route outside the Store API (a gateway's quote; its address names no language) that loads the session cart reads
	 * totals saved in another currency: price them for this request. The Store API calculates its own.
	 *
	 * @param \PerfLocaleWooCommerce $wc      The add-on.
	 * @param mixed                  $request REST request being dispatched.
	 * @return void
	 */
	public static function price_rest_cart( \PerfLocaleWooCommerce $wc, mixed $request ): void {
		if ( ! $request instanceof \WP_REST_Request || 0 === strncasecmp( $request->get_route(), '/wc/store/', 10 ) ) {
			return;
		}

		self::price_copy( $wc );
	}

	/**
	 * Price a cart saved in another currency for this request only, now or when it is loaded.
	 *
	 * On a copy of the session: WooCommerce refuses a checkout whose saved session a background call changed.
	 *
	 * @param \PerfLocaleWooCommerce $wc The add-on.
	 * @return void
	 */
	private static function price_copy( \PerfLocaleWooCommerce $wc ): void {
		$price = static function () use ( $wc ): void {
			$woo = function_exists( 'WC' ) ? WC() : null;

			if ( ! is_object( $woo ) || ! property_exists( $woo, 'session' ) || ! property_exists( $woo, 'cart' ) ) {
				return;
			}

			$session = $woo->session;
			$cart    = $woo->cart;

			if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_totals' ) || ! is_object( $session ) || ! method_exists( $session, 'get' ) ) {
				return;
			}

			// Totals that differ from the saved ones were calculated in this request.
			if ( $cart->get_totals() != $session->get( 'cart_totals' ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Amounts come back as strings or floats.
				return;
			}

			$copy         = clone $session;
			$woo->session = $copy;

			try {
				$wc->reprice_if_stale();
			} finally {
				$woo->session = $session;
			}

			if ( $copy->get( 'perflocale_cart_lang' ) !== $session->get( 'perflocale_cart_lang' ) ) {
				add_action( 'woocommerce_cart_updated', [ self::class, 'unsettle_saved_cart' ], 10, 0 );
			}
		};

		if ( did_action( 'woocommerce_cart_loaded_from_session' ) ) {
			$price();
		} else {
			add_action( 'woocommerce_cart_loaded_from_session', $price, PHP_INT_MAX, 0 );
		}
	}

	/**
	 * This request's amounts were saved, perhaps without a calculation (WC_Cart::remove_coupons()): not the page's prices any more.
	 *
	 * @internal
	 * @return void
	 */
	public static function unsettle_saved_cart(): void {
		$woo     = function_exists( 'WC' ) ? WC() : null;
		$session = is_object( $woo ) && property_exists( $woo, 'session' ) ? $woo->session : null;

		if ( is_object( $session ) && method_exists( $session, 'set' ) ) {
			$session->set( 'perflocale_cart_lang', '' );
		}
	}
}
