<?php
/**
 * The order currency's exchange rate for coupons WooCommerce re-applies to an existing order.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Binds the order's rate to each coupon object recalculate_coupons() applies; MultiCurrency reads it first.
 * Loaded only when a coupon is applied to an existing order, or its spend limit checked against one, and by the checkout
 * hooks that stamp the order's rate.
 *
 * @internal
 */
final class OrderCouponRate {

	/**
	 * Order meta: the currency, rate and base that priced the order at checkout, as JSON.
	 */
	public const STAMP = '_perflocale_order_rate';

	/**
	 * Rate and order-currency decimals by the coupon object WooCommerce applies to the order.
	 *
	 * @var \WeakMap<object, array{0: float, 1: int}>|null
	 */
	private static ?\WeakMap $rates = null;

	/**
	 * The order each bound coupon object belongs to.
	 *
	 * @var \WeakMap<object, \WeakReference<object>>|null
	 */
	private static ?\WeakMap $orders = null;

	/**
	 * The coupon just applied to an order, until WooCommerce loads it again. Weak: an apply that fails leaves nothing.
	 *
	 * @var \WeakReference<object>|null
	 */
	private static ?\WeakReference $applied = null;

	/**
	 * The order a checkout fills, between unstamp() and stamp(). Weak: a checkout that fails leaves nothing.
	 *
	 * @var \WeakReference<object>|null
	 */
	private static ?\WeakReference $filling = null;

	/**
	 * The orders REST request being answered.
	 *
	 * @var object|null
	 */
	private static ?object $replying = null;

	/**
	 * Bind the order's rate to the coupon about to be re-applied (late priority: the object WooCommerce applies).
	 * Never throws: WooCommerce has already changed the order. A fixed coupon without a rate, or deleted, keeps its recorded discount.
	 *
	 * @param mixed $coupon Coupon object.
	 * @param mixed $code   Coupon code.
	 * @param mixed $item   Coupon order item.
	 * @param mixed $order  Order being recalculated.
	 * @return mixed The coupon, or the recorded discount as a coupon.
	 */
	public static function bind( $coupon, $code = '', $item = null, $order = null ) {
		$object = self::wc_object( $coupon, 'WC_Coupon' );

		if ( null === $object ) {
			return $coupon;
		}

		$bound = self::bind_order( $object, $order, $code, $item );
		$rate  = self::rate_for( $object );
		// Deleted: its item holds the amount in the order's currency (checkout) or the store's (wp-admin), nothing says which.
		$gone = null !== $rate && 1.0 !== $rate[0] && function_exists( 'wc_get_coupon_id_by_code' ) && ! wc_get_coupon_id_by_code( is_string( $code ) ? $code : '' );

		if ( $bound && ! $gone ) {
			return $coupon;
		}

		$type = method_exists( $object, 'get_discount_type' ) ? $object->get_discount_type() : null;

		// Types not in store currency (as in MultiCurrency::convert_coupon_amount()): WooCommerce's own object.
		if ( ! is_string( $type ) || ( ! in_array( $type, [ 'fixed_cart', 'fixed_product' ], true )
			&& ( 'percent' === $type || ! has_filter( 'perflocale/woocommerce/store_currency_coupon_types' ) || ! StoreCurrencyAmounts::is_store_type( $object, $type ) ) ) ) {
			return $coupon;
		}

		if ( ! $bound ) {
			self::log_no_rate( $order );
		}

		$recorded = self::recorded( $object, $code, $item, $order );

		self::remember( $recorded, [ 1.0, $rate[1] ?? 2 ], $order );

		return $recorded;
	}

	/**
	 * Bind the order's rate to a coupon object.
	 *
	 * @since 1.0.8.3
	 * @param object $coupon WC_Coupon.
	 * @param mixed  $order  Order.
	 * @param mixed  $code   Coupon code, for a coupon already on the order.
	 * @param mixed  $item   Its order item.
	 * @return bool False when no single rate is known: the coupon is then bound to none.
	 */
	public static function bind_order( object $coupon, $order, $code = '', $item = null ): bool {
		$rate = self::known_rate( $order, $code, $item );

		if ( null === $rate ) {
			self::unbind( $coupon );

			return false;
		}

		self::remember( $coupon, $rate, $order );

		return true;
	}

	/**
	 * The order's rate and decimals; null when no single one is known or a read failed.
	 *
	 * @since 1.0.8.3
	 * @param mixed $order Order.
	 * @param mixed $code  Coupon code, for a coupon already on the order.
	 * @param mixed $item  Its order item.
	 * @return array{0: float, 1: int}|null
	 */
	public static function known_rate( $order, $code = '', $item = null ): ?array {
		try {
			return self::order_rate( $order, $code, $item );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The order's rate and decimals, or a refusal: a spend limit is never compared at a rate that is not the order's.
	 *
	 * @since 1.0.8.3
	 * @param mixed $order Order.
	 * @return array{0: float, 1: int}
	 * @throws \Exception When no single rate is known; WC_Discounts::is_coupon_valid() returns it as its WP_Error.
	 */
	public static function rate_or_refuse( $order ): array {
		$rate = self::known_rate( $order );

		if ( null === $rate ) {
			throw new \Exception( esc_html( OrderCouponApply::refusal() ), 100 ); // WC_Coupon::E_WC_COUPON_INVALID_FILTERED.
		}

		return $rate;
	}

	/**
	 * `woocommerce_order_applied_coupon`: WooCommerce now loads the coupon again to store its amount on the order's line.
	 *
	 * @since 1.0.8.3
	 * @param mixed $coupon WC_Coupon being applied.
	 * @param mixed $order  Its order.
	 * @return void
	 */
	public static function note_applied_coupon( $coupon, $order = null ): void {
		// Another callback totalled the order: unbind_order() took the rate.
		if ( is_object( $coupon ) && null === self::rate_for( $coupon ) ) {
			self::bind_order( $coupon, $order );
		}

		self::$applied = is_object( $coupon ) ? \WeakReference::create( $coupon ) : null;

		add_action( 'woocommerce_coupon_loaded', [ self::class, 'bind_stored_copy' ], PHP_INT_MIN, 1 );
	}

	/**
	 * `woocommerce_coupon_loaded`: that second object takes the rate of the first, so the stored amount is in the order's money.
	 *
	 * @since 1.0.8.3
	 * @param mixed $loaded WC_Coupon.
	 * @return void
	 */
	public static function bind_stored_copy( $loaded ): void {
		$coupon = self::$applied?->get();
		$rate   = null === $coupon ? null : self::rate_for( $coupon );

		if ( null === $coupon || null === $rate || ! is_object( $loaded ) || ! method_exists( $loaded, 'get_id' ) || ! method_exists( $coupon, 'get_id' ) || $loaded->get_id() !== $coupon->get_id() ) {
			return;
		}

		self::$applied = null;
		self::remember( $loaded, $rate, isset( self::$orders[ $coupon ] ) ? self::$orders[ $coupon ]->get() : null );
	}

	/**
	 * Orders REST request: until it ends, a coupon WooCommerce fills from an order's line keeps the stored amount.
	 *
	 * @since 1.0.8.3
	 * @param object $request WP_REST_Request.
	 * @return void
	 */
	public static function arm_reply( object $request ): void {
		self::$replying ??= $request;

		add_filter( 'woocommerce_get_shop_coupon_data', [ self::class, 'keep_line_amount' ], PHP_INT_MAX, 3 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'end_reply' ], PHP_INT_MAX, 3 );
	}

	/**
	 * `woocommerce_get_shop_coupon_data`: only a coupon made without a code or id is filled from a line.
	 *
	 * @since 1.0.8.3
	 * @param mixed $data   Coupon data, passed through.
	 * @param mixed $code   Code or id.
	 * @param mixed $coupon WC_Coupon being made.
	 * @return mixed
	 */
	public static function keep_line_amount( $data, $code = null, $coupon = null ) {
		if ( ! $data && '' === $code && is_object( $coupon ) ) {
			self::remember( $coupon, [ 1.0, 2 ], null );
		}

		return $data;
	}

	/**
	 * `rest_request_after_callbacks`: the reply is made.
	 *
	 * @since 1.0.8.3
	 * @param mixed $response Response, passed through.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request that ends.
	 * @return mixed
	 */
	public static function end_reply( $response, $handler = null, $request = null ) {
		if ( self::$replying === $request ) {
			self::$replying = null;
			remove_filter( 'woocommerce_get_shop_coupon_data', [ self::class, 'keep_line_amount' ], PHP_INT_MAX );
		}

		return $response;
	}

	/**
	 * `woocommerce_order_after_calculate_totals`: that order's coupon objects leave its rate.
	 *
	 * @since 1.0.8.3
	 * @param mixed $and_taxes Taxes flag.
	 * @param mixed $order     Order recalculated.
	 * @return void
	 */
	public static function unbind_order( $and_taxes, $order = null ): void {
		$done = [];

		foreach ( self::$orders ?? [] as $coupon => $ref ) {
			if ( $ref->get() === $order ) {
				$done[] = $coupon;
			}
		}

		array_map( [ self::class, 'unbind' ], $done );
	}

	/**
	 * Unbind a coupon object.
	 *
	 * @since 1.0.8.3
	 * @param object $coupon WC_Coupon.
	 * @return void
	 */
	public static function unbind( object $coupon ): void {
		if ( null !== self::$rates && null !== self::$orders ) {
			unset( self::$rates[ $coupon ], self::$orders[ $coupon ] );
		}
	}

	/**
	 * Keep a coupon object's rate until its order's totals are done.
	 *
	 * @param object                  $coupon WC_Coupon.
	 * @param array{0: float, 1: int} $rate   Rate and decimals.
	 * @param mixed                   $order  Order.
	 * @return void
	 */
	private static function remember( object $coupon, array $rate, $order ): void {
		self::$rates ??= new \WeakMap();

		if ( null === self::$orders ) {
			self::$orders = new \WeakMap();

			add_action( 'woocommerce_order_after_calculate_totals', [ self::class, 'unbind_order' ], PHP_INT_MAX, 2 );
		}

		self::$rates[ $coupon ] = $rate;

		if ( is_object( $order ) ) {
			self::$orders[ $coupon ] = \WeakReference::create( $order );
		}
	}

	/**
	 * The line's recorded discount as a coupon: WooCommerce's own fallback (abstract-wc-order.php:2177-2193); 0 when there is none.
	 * A new object, so the stored coupon's own limits play no part.
	 *
	 * @param object $stored The coupon WooCommerce was about to apply.
	 * @param mixed  $code   Coupon code.
	 * @param mixed  $item   Coupon order item.
	 * @param mixed  $order  Order.
	 * @return object WC_Coupon.
	 */
	private static function recorded( object $stored, $code, $item, $order ): object {
		$line     = self::wc_object( $item, 'WC_Order_Item_Coupon' );
		$wc_order = self::wc_object( $order, 'WC_Abstract_Order' );
		$amount   = 0.0;

		if ( null !== $line && method_exists( $line, 'get_discount' ) && method_exists( $line, 'get_discount_tax' ) ) {
			$with_tax = null !== $wc_order && method_exists( $wc_order, 'get_prices_include_tax' ) && $wc_order->get_prices_include_tax();
			$discount = $line->get_discount();
			$tax      = $with_tax ? $line->get_discount_tax() : 0;
			$amount   = ( is_numeric( $discount ) ? (float) $discount : 0.0 ) + ( is_numeric( $tax ) ? (float) $tax : 0.0 );
		}

		$class  = get_class( $stored );
		$coupon = new $class();

		if ( method_exists( $coupon, 'set_props' ) ) {
			$coupon->set_props(
				[
					'code'          => is_string( $code ) ? $code : '',
					'virtual'       => true,
					'discount_type' => 'fixed_cart',
					'amount'        => max( 0.0, $amount ),
				]
			);
		}

		return $coupon;
	}

	/**
	 * Log that an order's fixed coupons were not recalculated.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	private static function log_no_rate( $order ): void {
		$wc_order = self::wc_object( $order, 'WC_Abstract_Order' );
		$id       = null !== $wc_order && method_exists( $wc_order, 'get_id' ) ? $wc_order->get_id() : 0;
		$currency = null !== $wc_order && method_exists( $wc_order, 'get_currency' ) ? $wc_order->get_currency( 'edit' ) : '';
		$logger   = function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;

		if ( is_object( $logger ) && method_exists( $logger, 'warning' ) ) {
			$logger->warning(
				sprintf(
					/* translators: 1: order number, 2: currency code. */
					__( 'Order %1$d: its coupons were not recalculated: no single exchange rate for %2$s could be determined.', 'perflocale' ),
					is_int( $id ) ? $id : 0,
					is_string( $currency ) ? $currency : ''
				),
				[ 'source' => 'perflocale' ]
			);
		}
	}

	/**
	 * Drop the order's stamp before checkout writes the cart's pricing into it; stamp() writes it last.
	 * A callback that throws in between then leaves no stamp beside repriced lines (the Store API saves in its catch).
	 *
	 * @param mixed $order Order checkout is filling.
	 * @return void
	 */
	public static function unstamp( $order ): void {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null !== $order && method_exists( $order, 'delete_meta_data' ) ) {
			$order->delete_meta_data( self::STAMP );
			self::$filling = \WeakReference::create( $order );
		}
	}

	/**
	 * Whether a checkout fills this order now and has not recorded its rate yet.
	 *
	 * @param object $order WC_Abstract_Order.
	 * @return bool
	 */
	public static function is_filling( object $order ): bool {
		return self::$filling?->get() === $order;
	}

	/**
	 * Stamp the currency and rate that priced the order at checkout, when the order is in PerfLocale's currency.
	 * Runs after unstamp() on the same hook; WooCommerce saves the order after both checkout hooks.
	 *
	 * @param mixed         $order Order checkout is filling.
	 * @param MultiCurrency $mc    The hooked instance that priced the cart.
	 * @return void
	 */
	public static function stamp( $order, MultiCurrency $mc ): void {
		// Both checkouts end here before they pay.
		OrderPayRoutes::fix_paypal_address();

		self::$filling = null;
		$order         = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null === $order || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}

		// Inside a pay frame filter_currency() answers with the order's currency, not the one the rate belongs to.
		if ( [] !== MultiCurrency::$pay_frames ) {
			return;
		}

		try {
			$base     = self::currency_code( get_option( 'woocommerce_currency', '' ) );
			$priced   = self::currency_code( $mc->filter_currency( $base ) );
			$rate     = MultiCurrency::usable_rate( $mc->get_exchange_rate() );
			$currency = self::currency_code( $order->get_currency( 'edit' ) );
		} catch ( \Throwable $e ) {
			return;
		}

		// The priced currency is never empty with a base, so an empty order currency never matches it.
		if ( '' === $base || $currency !== $priced || null === $rate || ( $currency === $base && 1.0 !== $rate ) ) {
			return;
		}

		$json = wp_json_encode(
			[
				'currency' => $currency,
				'rate'     => $rate,
				'base'     => $base,
			]
		);

		if ( is_string( $json ) ) {
			$order->update_meta_data( self::STAMP, $json );
		}
	}

	/**
	 * Save the stamp where WooCommerce saves nothing after the checkout hook: Store API GET, which PayPal Buttons pay from.
	 * A store-currency order gets none there, as before, unless it had another stamp.
	 *
	 * @param mixed $order Order checkout filled.
	 * @return void
	 */
	public static function save_stamp( $order ): void {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with a literal.
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || null === $order || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_currency' )
			|| ! method_exists( $order, 'get_meta_data' ) || ! method_exists( $order, 'save_meta_data' ) || ! $order->get_id() ) {
			return;
		}

		try {
			$stamp = null;
			$metas = $order->get_meta_data();

			/** @var \stdClass&object{key: string, id: int|null} $meta A WC_Meta_Data; its values are magic properties. */
			foreach ( is_array( $metas ) ? $metas : [] as $meta ) {
				if ( self::STAMP === $meta->key ) {
					if ( empty( $meta->id ) ? self::currency_code( $order->get_currency( 'edit' ) ) === self::currency_code( get_option( 'woocommerce_currency', '' ) ) : ( ! method_exists( $meta, 'get_changes' ) || [] === $meta->get_changes() ) ) {
						return;
					}

					$stamp = $meta;
				}
			}

			// Another request may have priced the order since: the cart hash holds this cart's amounts, also at a total of zero.
			$class = $order::class;
			$now   = new $class( $order->get_id() );

			if ( ! method_exists( $now, 'read_meta_data' ) || ! method_exists( $now, 'get_meta_data' ) || ! method_exists( $now, 'get_currency' )
				|| ! method_exists( $now, 'get_cart_hash' ) || ! method_exists( $order, 'get_cart_hash' )
				|| $now->get_currency( 'edit' ) !== $order->get_currency( 'edit' ) || $now->get_cart_hash( 'edit' ) !== $order->get_cart_hash( 'edit' ) ) {
				return;
			}

			// Its stamp is replaced: with two, WooCommerce reads the first.
			if ( null !== $stamp && empty( $stamp->id ) ) {
				$now->read_meta_data( true );
				$metas = $now->get_meta_data();

				/** @var \stdClass&object{key: string, id: int|null} $meta As above. */
				foreach ( is_array( $metas ) ? $metas : [] as $meta ) {
					if ( self::STAMP === $meta->key ) {
						$stamp->id = $meta->id;
						break;
					}
				}
			}

			$order->save_meta_data();
		} catch ( \Throwable $e ) {
			// The order stays without its new stamp; PayPal's callback then declines.
			unset( $e );
		}
	}

	/**
	 * The rate and order-currency decimals bound to a coupon object, if any.
	 *
	 * @param object $coupon WC_Coupon.
	 * @return array{0: float, 1: int}|null
	 */
	public static function rate_for( object $coupon ): ?array {
		return self::$rates[ $coupon ] ?? null;
	}

	/**
	 * The order currency's rate: the checkout stamp when the order has one; else its language's row, else the one rate
	 * every row with it agrees on. 1.0 for the base, an order PerfLocale did not price in a currency no stored row names
	 * (WooCommerce's own amount) and an amount taken from the item's discount.
	 *
	 * @param mixed $order Order.
	 * @param mixed $code  Coupon code.
	 * @param mixed $item  Coupon order item.
	 * @return array{0: float, 1: int}|null Rate and decimals; null when rows disagree, a named row is unpriced, none were read
	 *                                      or a PerfLocale-priced order's currency has no row (switched or deleted since).
	 */
	private static function order_rate( $order, $code, $item ): ?array {
		$order = self::wc_object( $order, 'WC_Abstract_Order' );

		if ( null === $order || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return null;
		}

		$currency = self::currency_code( $order->get_currency( 'edit' ) );
		$places   = get_option( 'woocommerce_price_num_decimals', 2 );
		$decimals = MultiCurrency::is_zero_decimal_currency( $currency ) ? 0 : ( is_numeric( $places ) ? absint( $places ) : 2 );

		$stamp = $order->get_meta( self::STAMP, true );

		if ( '' !== $stamp ) {
			return self::stamped_rate( $stamp, $currency, $decimals, $code, $item );
		}

		$base = self::currency_code( get_option( 'woocommerce_currency', '' ) );

		// An unreadable store currency is no rate.
		if ( '' === $base ) {
			return null;
		}

		if ( '' === $currency ) {
			return self::is_perflocale_priced( $order ) ? null : [ 1.0, $decimals ];
		}

		if ( self::from_item_discount( $code, $item ) || $base === $currency ) {
			return [ 1.0, $decimals ];
		}

		// Stored rows decide "no row": load_currencies() also drops unpriced auto-sync rows, and a failed or empty read is not "none".
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );
		$stored   = $settings instanceof \PerfLocale\Settings ? $settings->get( 'wc_currencies', [] ) : null;

		if ( ! is_array( $stored ) || [] === $stored ) {
			return null;
		}

		$named = false;

		foreach ( $stored as $row ) {
			$code_raw = is_array( $row ) ? ( $row['currency_code'] ?? '' ) : '';
			$named    = $named || self::currency_code( $code_raw ) === $currency;
		}

		if ( ! $named ) {
			return self::is_perflocale_priced( $order ) ? null : [ 1.0, $decimals ];
		}

		$rows = ( new MultiCurrency() )->load_currencies();
		$lang = $order->get_meta( '_perflocale_language', true );
		$lang = is_string( $lang ) ? sanitize_key( $lang ) : '';

		if ( isset( $rows[ $lang ] ) && self::currency_code( $rows[ $lang ]['currency_code'] ) === $currency ) {
			return [ $rows[ $lang ]['exchange_rate'], $decimals ];
		}

		// The order language's own row names this currency but prices nothing now: another row cannot say what it charged.
		if ( '' !== $lang && is_array( $stored[ $lang ] ?? null ) && self::currency_code( $stored[ $lang ]['currency_code'] ?? '' ) === $currency ) {
			return null;
		}

		$rates = [];

		foreach ( $rows as $row ) {
			if ( self::currency_code( $row['currency_code'] ) === $currency ) {
				$rates[ (string) $row['exchange_rate'] ] = $row['exchange_rate'];
			}
		}

		return 1 === count( $rates ) ? [ reset( $rates ), $decimals ] : null;
	}

	/**
	 * The stamped rate, or null when the stamp is broken, names another currency than the order's, or the store
	 * base changed since (the coupon's stored amount now means another currency).
	 *
	 * @param mixed  $stamp    Stored stamp.
	 * @param string $currency Order currency, normalized.
	 * @param int    $decimals Order-currency decimals.
	 * @param mixed  $code     Coupon code.
	 * @param mixed  $item     Coupon order item.
	 * @return array{0: float, 1: int}|null
	 */
	public static function stamped_rate( $stamp, string $currency, int $decimals, $code, $item ): ?array {
		$data = is_string( $stamp ) ? json_decode( $stamp, true, 2 ) : null;

		if ( ! is_array( $data ) ) {
			return null;
		}

		$stamped = self::currency_code( $data['currency'] ?? '' );
		$base    = self::currency_code( $data['base'] ?? '' );
		$rate    = MultiCurrency::usable_rate( $data['rate'] ?? null );

		if ( '' === $stamped || '' === $base || null === $rate || ( $stamped === $base && 1.0 !== $rate ) || $stamped !== $currency ) {
			return null;
		}

		// Already in the order currency, whatever the base is now.
		if ( self::from_item_discount( $code, $item ) ) {
			return [ 1.0, $decimals ];
		}

		return self::currency_code( get_option( 'woocommerce_currency', '' ) ) === $base ? [ $rate, $decimals ] : null;
	}

	/**
	 * Whether callers refuse a rate-less order: stamped `_perflocale_language` with an empty or non-base currency, or
	 * unreadable (a failed read never grants). Unstamped orders keep WooCommerce's amount.
	 *
	 * @param object $order WC_Abstract_Order.
	 * @return bool
	 */
	public static function is_perflocale_priced( object $order ): bool {
		if ( ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return true;
		}

		try {
			$lang = $order->get_meta( '_perflocale_language', true );

			if ( ! is_string( $lang ) || '' === sanitize_key( $lang ) ) {
				return false;
			}

			$currency = self::currency_code( $order->get_currency( 'edit' ) );
		} catch ( \Throwable $e ) {
			return true;
		}

		return '' === $currency || self::currency_code( get_option( 'woocommerce_currency', '' ) ) !== $currency;
	}

	/**
	 * A currency code as compared: trimmed, upper-case; '' for a non-string.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	public static function currency_code( $code ): string {
		return is_string( $code ) ? strtoupper( trim( $code ) ) : '';
	}

	/**
	 * The value when it is an object of the WooCommerce class, else null.
	 * The class name is a variable: PHPStan has no WooCommerce classes, so callers check each method they call.
	 *
	 * @internal Also used by OrderCouponApply.
	 * @param mixed  $value Value.
	 * @param string $class WooCommerce class.
	 * @return object|null
	 */
	public static function wc_object( $value, string $class ): ?object {
		return is_object( $value ) && is_a( $value, $class ) ? $value : null;
	}

	/**
	 * Whether recalculate_coupons() took the amount from the item's discount (deleted coupon, no nominal amount stored).
	 *
	 * @param mixed $code Coupon code.
	 * @param mixed $item Coupon order item.
	 * @return bool
	 */
	private static function from_item_discount( $code, $item ): bool {
		$item = self::wc_object( $item, 'WC_Order_Item_Coupon' );

		if ( null === $item || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}

		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) || wc_get_coupon_id_by_code( is_string( $code ) ? $code : '' ) ) {
			return false;
		}

		$info = $item->get_meta( 'coupon_info', true );

		if ( $info ) {
			$short   = is_string( $info ) ? json_decode( $info, true ) : null;
			$nominal = is_array( $short ) ? ( $short[3] ?? 0 ) : 0;
		} else {
			$data    = $item->get_meta( 'coupon_data', true );
			$nominal = $data ? ( ( (array) $data )['amount'] ?? 0 ) : 0;
		}

		return ! ( is_numeric( $nominal ) ? (float) $nominal : 0.0 );
	}
}
