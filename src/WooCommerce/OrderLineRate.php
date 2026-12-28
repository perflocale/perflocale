<?php
/**
 * A product on an order written in wp-admin or over REST: priced at the order's own rate and currency, never the request language's.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Router\LanguageRouter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opens a window around the moment WooCommerce prices the new line; MultiCurrency converts at its rate meanwhile.
 * Loaded on wp-admin's "Add item(s)", on orders REST writes with line items or a batch, when an ability runs, and when
 * WooCommerce calculates an order line's cost of goods or REST writes a WooCommerce order.
 *
 * @internal
 * @since 1.0.8.3
 */
final class OrderLineRate {

	/** The classic checkout and the Store API's: the methods that fill an order from the cart. */
	private const FROM_CART = [ 'WC_Checkout::create_order', 'Automattic\\WooCommerce\\StoreApi\\Utilities\\OrderController::update_order_from_cart' ];

	/**
	 * The open window's place in the pay-frame stack; null when none is open or the order has no usable currency.
	 *
	 * @var int|null
	 */
	private static ?int $frame = null;

	/**
	 * The orders REST write being dispatched.
	 *
	 * @var \ArrayAccess<string, mixed>|null
	 */
	private static ?\ArrayAccess $request = null;

	/**
	 * How many of the batch's new orders were checked: WooCommerce checks and writes them in turn.
	 *
	 * @var int
	 */
	private static int $created = 0;

	/**
	 * Entries of the batch's updates already taken, by key.
	 *
	 * @var array<int|string, true>
	 */
	private static array $updated = [];

	/**
	 * Whether WooCommerce prices a line of a new order in this window at a known rate, so the order records it.
	 *
	 * @var bool
	 */
	private static bool $record = false;

	/**
	 * Orders logged without a rate in this request, by site and id and by what stayed.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static array $logged = [];

	/**
	 * `wp_ajax_woocommerce_add_order_item`: the last hook before WooCommerce prices an item and the first after it.
	 *
	 * @return void
	 */
	public static function arm_ajax(): void {
		// Without currencies per language another plugin may price the order: nothing to say about its rate.
		if ( null === MultiCurrency::$hooked ) {
			return;
		}

		add_filter( 'woocommerce_ajax_add_order_item_validation', [ self::class, 'open_item' ], PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_ajax_order_item', [ self::class, 'close_after' ], PHP_INT_MIN, 1 );
	}

	/**
	 * `woocommerce_ajax_add_order_item_validation`: this order's rate until the item is saved.
	 *
	 * @param mixed $error   WP_Error, passed through.
	 * @param mixed $product Product being added.
	 * @param mixed $order   Its order.
	 * @return mixed
	 */
	public static function open_item( $error, $product = null, $order = null ) {
		self::open( $order );

		return $error;
	}

	/**
	 * Orders REST write: each order's permission check names the order right before WooCommerce prices its lines.
	 *
	 * @param \ArrayAccess<string, mixed> $request WP_REST_Request, single or batch.
	 * @return void
	 */
	public static function arm_rest( \ArrayAccess $request ): void {
		self::$request = $request;
		self::$created = 0;
		self::$updated = [];

		add_filter( 'woocommerce_rest_check_permissions', [ self::class, 'open_rest' ], PHP_INT_MAX, 4 );
		// v2 and v3, then v1.
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ self::class, 'close_after' ], PHP_INT_MIN, 1 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order', [ self::class, 'close_after' ], PHP_INT_MIN, 1 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'end_rest' ], PHP_INT_MIN, 3 );
	}

	/**
	 * `woocommerce_rest_check_permissions`: the order about to be written; a batch checks each one in turn.
	 *
	 * @param mixed $allowed   Permission, passed through.
	 * @param mixed $context   read, create, edit, delete or batch.
	 * @param mixed $id        Order id.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function open_rest( $allowed, $context = '', $id = 0, $post_type = '' ) {
		if ( null === self::$request || 'shop_order' !== $post_type || 'read' === $context ) {
			return $allowed;
		}

		self::close();

		$new = 'create' === $context;
		$id  = $new ? 0 : self::id( $id );
		$row = $new || ( $allowed && 'edit' === $context ) ? self::row( $id ) : null;

		if ( $allowed && null !== $row && ! empty( $row['line_items'] ) ) {
			$priced = self::has_priced_line( $row['line_items'] );

			self::$record = self::open( self::order_as_written( $id, $row['currency'] ?? null, $row['meta_data'] ?? null ), $priced ) && $new && $priced;
		}

		return $allowed;
	}

	/**
	 * `rest_request_after_callbacks`: a write that failed before its pre-insert filter leaves no window open.
	 *
	 * @param mixed $response Response, passed through.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request that ends.
	 * @return mixed
	 */
	public static function end_rest( $response, $handler = null, $request = null ) {
		if ( null !== self::$request && self::$request === $request ) {
			self::$request = null;
			self::close();
		}

		return $response;
	}

	/**
	 * `wp_before_execute_ability`: products WooCommerce 11.4's order-update ability adds, until it saves the order. A
	 * refused ability saves nothing: its result closes (WordPress 7.1+), or the end of the REST request.
	 *
	 * @param mixed $name  Ability name.
	 * @param mixed $input Its input.
	 * @return void
	 */
	public static function open_ability( $name, $input = null ): void {
		if ( 'woocommerce/order-update' !== $name || ! is_array( $input ) || ! self::has_priced_line( $input['line_items'] ?? null ) ) {
			return;
		}

		add_action( 'woocommerce_before_order_object_save', [ self::class, 'close_on_save' ], PHP_INT_MIN, 1 );
		add_filter( 'wp_ability_execute_result', [ self::class, 'close_after' ], PHP_INT_MIN, 1 );
		add_filter( 'rest_request_after_callbacks', [ self::class, 'close_after' ], PHP_INT_MIN, 1 );

		self::open( self::order_as_written( self::id( $input['id'] ?? null ), null ) );
	}

	/**
	 * `woocommerce_before_order_object_save`: close_after() as an action.
	 *
	 * @param mixed $order WC_Order being saved.
	 * @return void
	 */
	public static function close_on_save( $order ): void {
		self::close_after( $order );
	}

	/**
	 * `woocommerce_calculated_order_item_cogs_value`: a product's cost is in the store currency, the line in its order's.
	 *
	 * @param mixed $cost Cost of the line; null when WooCommerce has none.
	 * @param mixed $item WC_Order_Item.
	 * @return mixed At the rate the order recorded, not rounded, as WooCommerce; without one WooCommerce's number.
	 */
	public static function cost( $cost, $item = null ) {
		if ( ! is_numeric( $cost ) || 0.0 === (float) $cost ) {
			return $cost;
		}

		$order = null;
		$cart  = false;

		// The object being calculated: at checkout a new line does not name its order yet.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- No hook names the order.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $call ) {
			// A hook between this order and a checkout: another plugin calculates it, the checkout fills a different one.
			if ( null !== $order && 'WP_Hook' === ( $call['class'] ?? '' ) ) {
				break;
			}

			$order ??= OrderCouponRate::wc_object( $call['object'] ?? null, 'WC_Abstract_Order' );

			$cart = $cart || ( null !== $order && in_array( ( $call['class'] ?? '' ) . '::' . $call['function'], self::FROM_CART, true ) );
		}

		// Priced from the cart now: the request's rate, which the order records only after this.
		if ( null !== $order && null !== MultiCurrency::$hooked && ( $cart || OrderCouponRate::is_filling( $order ) )
			&& method_exists( $order, 'get_currency' ) && function_exists( 'get_woocommerce_currency' )
			&& OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) === OrderCouponRate::currency_code( get_woocommerce_currency() ) ) {
			return (float) $cost * MultiCurrency::$hooked->get_exchange_rate();
		}

		$order ??= is_object( $item ) && method_exists( $item, 'get_order' ) ? OrderCouponRate::wc_object( $item->get_order(), 'WC_Abstract_Order' ) : null;

		// A refund has no rate of its own.
		$refund = OrderCouponRate::wc_object( $order, 'WC_Order_Refund' );

		if ( null !== $refund && method_exists( $refund, 'get_parent_id' ) && function_exists( 'wc_get_order' ) ) {
			$order = OrderCouponRate::wc_object( wc_get_order( $refund->get_parent_id() ), 'WC_Order' );
		}

		if ( null === $order || ! method_exists( $order, 'get_currency' ) || ! method_exists( $order, 'get_meta' ) ) {
			return $cost;
		}

		$stamp = $order->get_meta( OrderCouponRate::STAMP, true );
		$rate  = OrderCouponRate::stamped_rate( $stamp, OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ), 0, '', null );

		// Never today's rate for this currency: it changes, the order does not.
		if ( null === $rate ) {
			if ( ( null !== MultiCurrency::$hooked || '' !== $stamp ) && OrderCouponRate::is_perflocale_priced( $order ) ) {
				self::log_no_rate( $order, 'cost of goods kept' );
			}

			return $cost;
		}

		return (float) $cost * $rate[0];
	}

	/**
	 * `woocommerce_rest_pre_insert_shop_order_object`: WooCommerce calculates nothing when a write changes only the
	 * currency, and the cost would stay in the one before. Without a recorded rate it was never converted: it stays.
	 *
	 * @param mixed $order WC_Order, passed through.
	 * @return mixed
	 */
	public static function cost_in_new_currency( $order ) {
		$value = $order;
		$order = OrderCouponRate::wc_object( $value, 'WC_Order' );

		if ( null !== $order && method_exists( $order, 'get_id' ) && $order->get_id() && method_exists( $order, 'get_changes' ) && isset( ( (array) $order->get_changes() )['currency'] )
			&& method_exists( $order, 'get_meta' ) && '' !== $order->get_meta( OrderCouponRate::STAMP, true )
			&& method_exists( $order, 'calculate_cogs_total_value' ) && class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' ) ) {
			$order->calculate_cogs_total_value();
		}

		return $value;
	}

	/**
	 * Whether WooCommerce prices one of the lines: a new one without both totals.
	 *
	 * @param mixed $lines Submitted lines.
	 * @return bool
	 */
	private static function has_priced_line( $lines ): bool {
		return [] !== array_filter( is_array( $lines ) ? $lines : [], static fn( $line ): bool => is_array( $line ) && empty( $line['id'] ) && ! isset( $line['total'], $line['subtotal'] ) );
	}

	/**
	 * Close the window: the lines are priced. A new order in another currency records the rate, as checkout does.
	 *
	 * @param mixed $value Filtered value, passed through.
	 * @return mixed
	 */
	public static function close_after( $value ) {
		$order = self::$record ? OrderCouponRate::wc_object( $value, 'WC_Order' ) : null;
		$rate  = MultiCurrency::$line_rate['rate'] ?? 1.0;

		if ( null !== $order && method_exists( $order, 'get_currency' ) && method_exists( $order, 'update_meta_data' ) ) {
			$stamp = [
				'currency' => OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ),
				'rate'     => $rate,
				'base'     => OrderCouponRate::currency_code( get_option( 'woocommerce_currency', '' ) ),
			];

			// 1 is a rate only when a currency row says so: the store currency and one without a row have none.
			if ( 1.0 !== $rate || ( $stamp['currency'] !== $stamp['base'] && self::has_row( $stamp['currency'] ) ) ) {
				$order->update_meta_data( OrderCouponRate::STAMP, wp_json_encode( $stamp ) );
			}
		}

		self::close();

		return $value;
	}

	/**
	 * Price at the order's rate, currency and decimals; at 1.0, WooCommerce's own number, when its rate is unknown.
	 *
	 * @param mixed $order  WC_Order.
	 * @param bool  $priced Whether WooCommerce prices a line now.
	 * @return bool Whether the rate is known.
	 */
	private static function open( $order, bool $priced = true ): bool {
		self::close();

		$order = OrderCouponRate::wc_object( $order, 'WC_Order' );
		$rate  = null === $order ? null : self::rate( $order );

		self::$frame              = null === $order ? null : OrderPayFrame::enter( $order );
		MultiCurrency::$line_rate = [
			'rate' => $rate[0] ?? 1.0,
			'blog' => get_current_blog_id(),
		];

		if ( $priced && null === $rate ) {
			self::log_no_rate( $order, 'lines priced' );
		}

		return null !== $rate;
	}

	/**
	 * Whether a currency row with a rate names the currency.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	private static function has_row( string $currency ): bool {
		return [] !== array_filter( ( new MultiCurrency() )->load_currencies(), static fn( array $row ): bool => OrderCouponRate::currency_code( $row['currency_code'] ) === $currency );
	}

	/**
	 * Tell the owner once per order and request that a number stayed as it is in the store.
	 *
	 * @param object|null $order WC_Order.
	 * @param string      $what  What stayed.
	 * @return void
	 */
	private static function log_no_rate( ?object $order, string $what ): void {
		if ( null === $order || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_currency' ) ) {
			return;
		}

		$id       = self::id( $order->get_id() );
		$key      = get_current_blog_id() . ':' . $id;
		$currency = OrderCouponRate::currency_code( $order->get_currency( 'edit' ) );
		$logger   = function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;

		if ( ( 0 === $id || ! isset( self::$logged[ $key ][ $what ] ) ) && is_object( $logger ) && method_exists( $logger, 'warning' ) ) {
			self::$logged[ $key ][ $what ] = true;
			$logger->warning( ( $id ? "Order $id" : 'New order' ) . ": $what at the store's own number, no exchange rate is known for $currency.", [ 'source' => 'perflocale' ] );
		}
	}

	/**
	 * The rate for a line: the order's, but a rate recorded for another order or shop currency (changed since) counts as
	 * none, so the shop's rows decide. Coupons keep their recorded discount then: the old lines keep their numbers too.
	 *
	 * @param object $order WC_Order.
	 * @return array{0: float, 1: int}|null
	 */
	private static function rate( object $order ): ?array {
		try {
			$stamp = method_exists( $order, 'get_meta' ) ? $order->get_meta( OrderCouponRate::STAMP, true ) : null;
			$data  = is_string( $stamp ) ? json_decode( $stamp, true, 2 ) : null;
			$data  = is_array( $data ) ? $data : [];
			$for   = OrderCouponRate::currency_code( $data['currency'] ?? '' );
			$now   = method_exists( $order, 'get_currency' ) ? OrderCouponRate::currency_code( $order->get_currency( 'edit' ) ) : '';

			$base  = OrderCouponRate::currency_code( $data['base'] ?? '' );
			$moved = $for !== $now || OrderCouponRate::currency_code( get_option( 'woocommerce_currency', '' ) ) !== $base;

			// A broken record stays: it means no rate.
			if ( $moved && '' !== $for && '' !== $now && '' !== $base && null !== MultiCurrency::usable_rate( $data['rate'] ?? null ) && method_exists( $order, 'delete_meta_data' ) ) {
				$order = clone $order;
				$order->delete_meta_data( OrderCouponRate::STAMP );
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		return OrderCouponRate::known_rate( $order );
	}

	/**
	 * Close the window.
	 *
	 * @return void
	 */
	private static function close(): void {
		if ( null !== self::$frame ) {
			OrderPayFrame::leave( self::$frame );
		}

		self::$frame              = null;
		self::$record             = false;
		MultiCurrency::$line_rate = null;
	}

	/**
	 * What the request writes to an order: the request itself, or that order's entry in a batch.
	 *
	 * @param int $id Order id; 0 for a new one, the batch's next.
	 * @return \ArrayAccess<string, mixed>|array<mixed>|null
	 */
	private static function row( int $id ): \ArrayAccess|array|null {
		$request = self::$request;
		$update  = $request['update'] ?? null;
		$create  = $request['create'] ?? null;

		if ( 0 === $id && is_array( $create ) ) {
			$row = array_values( $create )[ self::$created++ ] ?? null;

			return is_array( $row ) ? $row : null;
		}

		if ( null === $request || self::id( $request['id'] ?? null ) === $id ) {
			return $request;
		}

		$last = null;

		foreach ( is_array( $update ) ? $update : [] as $key => $row ) {
			if ( is_array( $row ) && self::id( $row['id'] ?? null ) === $id ) {
				$last = $row;

				// A batch can name an order twice: each entry in turn, the last one when the same is asked again.
				if ( ! isset( self::$updated[ $key ] ) ) {
					self::$updated[ $key ] = true;
					break;
				}
			}
		}

		return $last;
	}

	/**
	 * An order id as WooCommerce casts it.
	 *
	 * @param mixed $id Submitted id.
	 * @return int
	 */
	private static function id( $id ): int {
		return is_scalar( $id ) ? (int) $id : 0;
	}

	/**
	 * A copy of the order in the currency this write gives it; WooCommerce sets that before it prices lines. A new one has
	 * the language it is sent with, else the one WcLazyHooks::save_order_language() will save.
	 *
	 * @param int   $id       Order id; 0 for a new one.
	 * @param mixed $currency Submitted currency.
	 * @param mixed $meta     Submitted meta_data.
	 * @return object|null Null when it cannot be read: no rate is known then.
	 */
	private static function order_as_written( int $id, $currency, $meta = null ): ?object {
		try {
			if ( 0 === $id ) {
				$order  = OrderCouponRate::wc_object( class_exists( 'WC_Order' ) ? new \WC_Order() : null, 'WC_Order' );
				$router = \PerfLocale\Plugin::get_instance()->get( 'router' );

				if ( null === $order || ! $router instanceof LanguageRouter || ! function_exists( 'get_woocommerce_currency' ) || ! method_exists( $order, 'update_meta_data' ) || ! method_exists( $order, 'set_currency' ) ) {
					return null;
				}

				$sent = array_column( is_array( $meta ) ? $meta : [], 'value', 'key' )['_perflocale_language'] ?? null;
				$order->update_meta_data( '_perflocale_language', is_string( $sent ) && '' !== $sent ? $sent : $router->get_current_slug() );
				$order->set_currency( get_woocommerce_currency() );
			} else {
				$order = OrderCouponRate::wc_object( function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null, 'WC_Order' );
				$order = null === $order ? null : clone $order;
			}

			if ( null !== $order && is_string( $currency ) && '' !== $currency && method_exists( $order, 'set_currency' ) ) {
				$order->set_currency( $currency );
			}

			return $order;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
