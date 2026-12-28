<?php
/**
 * WooCommerce multi-currency: a second order for the same items after a language switch is asked about first.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A language switch or a new exchange rate can change the currency or price of an unchanged cart, so WooCommerce makes a new
 * order while the first is being paid or is paid. Loaded only when a checkout is placed or the question's "new order" link is
 * followed.
 *
 * @internal
 */
final class SecondCurrencyOrder {

	/** Query argument of the confirm link; the add-on hooks confirm() on it. */
	public const ARG = 'perflocale_second_order';

	/**
	 * Session key: "turn" (raised when every yes ends), "for" (purchase() of the last question) and "yes" (order id =>
	 * known() when the shopper chose a new order beside it).
	 * Order ids and hashes in WooCommerce's own session, which ends them (logout, expiry): no DataRegistry entry.
	 */
	private const CONFIRMED = 'perflocale_second_order';

	/** Error code, and message of order()'s exception: the database could not say whether an earlier order is there. */
	private const NOT_READ = 'perflocale_order_not_read';

	/**
	 * `woocommerce_after_checkout_validation`: classic checkout.
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors WP_Error of this validation.
	 * @return void
	 */
	public static function classic( mixed $data = [], mixed $errors = null ): void {
		// "Update totals" (checkout without JavaScript) places no order.
		if ( ( ! is_array( $data ) || empty( $data['woocommerce_checkout_update_totals'] ) ) && self::ask( $errors, 0 ) ) {
			// Before WooCommerce reserves stock (10): when that fails, the next try resumes this order.
			add_action( 'woocommerce_checkout_order_created', [ self::class, 'remember_new_order' ], 5 );
		}
	}

	/**
	 * `woocommerce_checkout_order_created` after a yes: name the second order in the session, as WooCommerce does at its payment.
	 *
	 * @param mixed $order The second order.
	 * @return void
	 */
	public static function remember_new_order( mixed $order ): void {
		if ( is_object( $order ) && is_a( $order, 'WC_Order' ) ) {
			self::remember( 'order_awaiting_payment', self::id( $order ) );
		}
	}

	/**
	 * Block and express checkout: called once in a checkout POST (PerfLocaleWooCommerceStoreApi::ask_about_second_order()).
	 *
	 * @param mixed $errors WP_Error of the cart validation.
	 * @return void
	 */
	public static function store_api( mixed $errors = null ): void {
		self::ask( $errors, 2 );
	}

	/**
	 * `template_redirect` on the question's links: remember the yes before the checkout page renders; "Finish that payment"
	 * (order 0) ends every yes, because WooCommerce need not change an order it takes a payment for.
	 *
	 * @return void
	 */
	public static function confirm(): void {
		$id    = isset( $_GET[ self::ARG ] ) && is_string( $_GET[ self::ARG ] ) ? absint( $_GET[ self::ARG ] ) : 0;
		$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		try {
			if ( $id < 1 ) {
				self::end();
			}

			foreach ( self::earlier_orders() as $order ) {
				// The nonce names all the question knew: after any change the address is worth nothing.
				if ( self::id( $order ) === $id && wp_verify_nonce( $nonce, self::nonce_action( $order ) ) ) {
					$memory               = self::memory();
					$memory['yes'][ $id ] = self::known( $order );
					self::remember( self::CONFIRMED, $memory );
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Not confirmed: the checkout asks again.
		}
	}

	/**
	 * Add the question to the errors, which stops this submit. A failed database read stops it too, with a request to try again;
	 * anything else that throws leaves WooCommerce as it is.
	 *
	 * @param mixed $errors WP_Error to add to.
	 * @param int   $key    Index in named_orders() of the order this checkout resumes: 0 classic, 2 block.
	 * @return bool Whether the submit goes on beside an earlier order, after a yes.
	 */
	private static function ask( mixed $errors, int $key ): bool {
		if ( ! $errors instanceof \WP_Error || $errors->has_errors() ) {
			return false;
		}

		try {
			$for = self::memory()['for'];

			// Another language, currency or cart, an order that went through, or a new cart.
			if ( '' !== $for && ( self::purchase() !== $for || self::cart_ended() ) ) {
				self::end();
			}

			$orders = self::earlier_orders( $key );
			$memory = self::memory();
			$asked  = array_filter( $orders, static fn( object $order ): bool => self::known( $order ) !== ( $memory['yes'][ self::id( $order ) ] ?? '' ) );
			// Said yes to before, and WooCommerce would resume it if its key named it: name it once the others are answered.
			$back  = 0 === $key ? array_filter( $asked, static fn( object $order ): bool => self::is_unpaid( $order ) && ! self::switched( $order ) && self::has_this_cart( $order ) ) : [];
			// The key names one order: another one that matches as well stays a question.
			$back  = array_slice( $back, 0, 1, true );
			$asked = array_diff_key( $asked, $back );
			$order = reset( $asked );

			if ( false === $order ) {
				$first = reset( $back );

				if ( false !== $first ) {
					self::remember( 'order_awaiting_payment', self::id( $first ) );
				}

				return [] !== $orders;
			}

			if ( '' === $for ) {
				self::remember( self::CONFIRMED, [ 'for' => self::purchase() ] + $memory );
			}

			$currency = self::currency();

			/**
			 * Filters whether a shopper is asked before a second order for the same items is made after a language switch or a new price.
			 *
			 * Runs only when the question would be shown: false switches it off, nothing widens it.
			 *
			 * @hook perflocale/woocommerce/second_order_guard
			 * @since 1.0.8.3
			 *
			 * @param bool   $ask      Whether to ask. Default true.
			 * @param object $order    The earlier order of this session (WC_Order).
			 * @param string $currency Currency of the order about to be made.
			 */
			if ( ! apply_filters( 'perflocale/woocommerce/second_order_guard', true, $order, $currency ) ) {
				return false;
			}

			$message = self::message( $order, $currency );
		} catch ( \Throwable $e ) {
			if ( self::NOT_READ === $e->getMessage() ) {
				$errors->add( self::NOT_READ, esc_html__( 'We were unable to process your order, please try again.', 'woocommerce' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own checkout text.
			}

			return false;
		}

		$errors->add( 'perflocale_second_currency_order', $message );

		return false;
	}

	/**
	 * This session's orders for the cart's items that wait for their payment or went through, that WooCommerce will not resume,
	 * and that were started in another language or currency, or when the items had another price (the exchange rate moves by itself).
	 * Otherwise a coupon or shipping changed the total: no question. An order said yes to stays in the list unless this
	 * checkout's own key names it.
	 *
	 * @param int|null $key As in ask(); null for the confirm link.
	 * @return list<object> WC_Order objects.
	 */
	private static function earlier_orders( ?int $key = null ): array {
		$named = self::named_orders();
		$kept  = array_keys( self::memory()['yes'] );
		$found = [];

		foreach ( array_unique( array_filter( [ ...$named, ...$kept ] ) ) as $id ) {
			$order = self::order( $id );

			// Taken only by the keys wc_clear_cart_after_payment() reads, or after a yes: in the same language it empties the cart
			// by them, and they end with the cart, so an order whose thank-you page was seen is not asked about.
			if ( null === $order
				|| ( ! self::is_unpaid( $order ) && ( ! self::is_taken( $order ) || ! in_array( $id, [ $named[0], $named[1], ...$kept ], true ) ) ) ) {
				continue;
			}

			// WooCommerce resumes only the order the checkout's own key names, whatever its other keys say.
			$resumable = ! in_array( $id, $kept, true ) || ( null !== $key && $id === $named[ $key ] );
			$customer  = self::number( self::call( $order, 'get_customer_id', 'edit' ) );

			// An order of another account is never named.
			if ( ( 0 === $customer || get_current_user_id() === $customer )
				&& self::same_items( $order, self::cart_lines() )
				&& ( ! $resumable || ( ( self::switched( $order ) || self::repriced( $order ) ) && ! self::has_this_cart( $order ) ) ) ) {
				$found[] = $order;
			}
		}

		return $found;
	}

	/**
	 * Placed orders in WooCommerce's session: classic checkout and gateways, WooCommerce 11.4+, the block checkout. 0 for none, a
	 * draft or one that is gone.
	 *
	 * @return array{0: int, 1: int, 2: int}
	 */
	private static function named_orders(): array {
		return array_map(
			static function ( string $key ): int {
				$order = self::order( absint( self::number( self::session( $key ) ) ) );

				return null !== $order && 'checkout-draft' !== self::status( $order ) ? self::id( $order ) : 0;
			},
			[ 'order_awaiting_payment', 'order_sent_to_gateway', 'store_api_draft_order' ]
		);
	}

	/**
	 * What the session remembers.
	 *
	 * @return array{turn: int, for: string, yes: array<int, string>}
	 */
	private static function memory(): array {
		$held = self::session( self::CONFIRMED );
		$held = is_array( $held ) ? $held : [];
		$yes  = [];

		foreach ( is_array( $held['yes'] ?? null ) ? $held['yes'] : [] as $id => $known ) {
			$yes[ (int) $id ] = Scalar::str( $known );
		}

		return [ 'turn' => self::number( $held['turn'] ?? 0 ), 'for' => Scalar::str( $held['for'] ?? '' ), 'yes' => $yes ];
	}

	/**
	 * End every yes and every confirm link given out so far. The orders stay known until the cart ends.
	 *
	 * @return void
	 */
	private static function end(): void {
		$memory = self::memory();
		self::remember( self::CONFIRMED, [ 'turn' => $memory['turn'] + 1, 'for' => self::purchase(), 'yes' => self::cart_ended() ? [] : $memory['yes'] ] );
	}

	/**
	 * The cart ended: WooCommerce set this key to null and names no order. False is a cancelled order, an id one not readable now.
	 *
	 * @return bool
	 */
	private static function cart_ended(): bool {
		return null === self::session( 'order_awaiting_payment' ) && [] === array_filter( self::named_orders() );
	}

	/**
	 * What this submit is for: language, currency, cart lines with their quantities, and which orders already went through.
	 *
	 * @return string
	 */
	private static function purchase(): string {
		$lines = array_column( self::cart_lines(), 'quantity', 'key' );
		$taken = array_filter(
			array_unique( self::named_orders() ),
			static function ( int $id ): bool {
				$order = self::order( $id );

				return null !== $order && self::is_taken( $order );
			}
		);

		return md5( (string) wp_json_encode( [ self::language(), self::currency(), $lines, array_values( $taken ) ] ) );
	}

	/**
	 * What the shopper is told of an order: all that is stored on it, because its modified time has seconds only and is not
	 * changed by every save. The turn stands for the purchase: a submit for another one raises it.
	 *
	 * @param object $order Earlier order.
	 * @return string
	 */
	private static function known( object $order ): string {
		return md5( self::memory()['turn'] . wp_json_encode( [ self::call( $order, 'get_base_data' ), self::call( $order, 'get_meta_data' ) ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR ) );
	}

	/**
	 * Whether the order still waits for its payment.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function is_unpaid( object $order ): bool {
		return 'pending' === self::status( $order ) && self::call( $order, 'needs_payment' );
	}

	/**
	 * Whether the order went through: any status but these, as wc_clear_cart_after_payment() counts it, so a shop's own status
	 * too. Money that went back and the trash are no payment here; named_orders() leaves drafts out.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function is_taken( object $order ): bool {
		return ! in_array( self::status( $order ), [ 'pending', 'failed', 'cancelled', 'refunded', 'trash' ], true );
	}

	/**
	 * Whether the order was started in another currency than this request, or in another language when it has one recorded.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function switched( object $order ): bool {
		$started = self::started_in( $order );

		return ( '' !== $started && self::language() !== $started ) || self::currency() !== self::call( $order, 'get_currency', 'edit' );
	}

	/**
	 * Whether the order has another exchange rate than today's, or the same items another amount than in the cart, before
	 * coupons, shipping and tax. A rate that is missing, unreadable or for another store currency is not compared.
	 *
	 * @param object $order WC_Order with the cart's items.
	 * @return bool
	 */
	private static function repriced( object $order ): bool {
		$then  = OrderCouponRate::stamped_rate( self::call( $order, 'get_meta', OrderCouponRate::STAMP, true ), self::currency(), 0, '', null )[0] ?? null;
		$today = MultiCurrency::$hooked?->get_exchange_rate();

		// Shipping and fees follow the rate too. A millionth is a rounding of the stored number, not a move.
		if ( null !== $then && null !== $today && abs( $then - $today ) > $today / 1000000 ) {
			return true;
		}

		$items = self::call( $order, 'get_items' );
		$then  = array_map( static fn( mixed $item ): float => is_object( $item ) ? self::amount( self::call( $item, 'get_subtotal', 'edit' ) ) : 0.0, is_array( $items ) ? $items : [] );
		$now   = array_map( [ self::class, 'amount' ], array_column( self::cart_lines(), 'line_subtotal' ) );

		// Less than any currency's smallest coin is a rounding of the stored text.
		return [] !== $now && abs( array_sum( $then ) - array_sum( $now ) ) >= 0.0005;
	}

	/**
	 * Language slug recorded on the order, '' without one.
	 *
	 * @param object $order WC_Order.
	 * @return string
	 */
	private static function started_in( object $order ): string {
		return sanitize_key( Scalar::str( self::call( $order, 'get_meta', '_perflocale_language', true ) ) );
	}

	/**
	 * Language slug of this request.
	 *
	 * @return string
	 */
	private static function language(): string {
		return Scalar::str( self::call( Plugin::get_instance()->get( 'router' ), 'get_current_slug' ) );
	}

	/**
	 * Whether the order and the cart hold the same products and variations in the same quantities.
	 *
	 * @param object                  $order WC_Order.
	 * @param array<array-key, mixed> $cart  Cart lines.
	 * @return bool
	 */
	private static function same_items( object $order, array $cart ): bool {
		$ordered = [];
		$in_cart = [];
		$items   = self::call( $order, 'get_items' );

		foreach ( is_array( $items ) ? $items : [] as $item ) {
			if ( ! is_object( $item ) || ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				return false;
			}

			$key             = self::number( self::call( $item, 'get_product_id', 'edit' ) ) . ':' . self::number( self::call( $item, 'get_variation_id', 'edit' ) );
			$ordered[ $key ] = ( $ordered[ $key ] ?? 0.0 ) + self::amount( self::call( $item, 'get_quantity', 'edit' ) );
		}

		foreach ( $cart as $line ) {
			$line            = is_array( $line ) ? $line : [];
			$key             = self::number( $line['product_id'] ?? 0 ) . ':' . self::number( $line['variation_id'] ?? 0 );
			$in_cart[ $key ] = ( $in_cart[ $key ] ?? 0.0 ) + self::amount( $line['quantity'] ?? 0 );
		}

		// Loose: the same pairs in any order.
		return [] !== $ordered && $ordered == $in_cart; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}

	/**
	 * The question, with a link to the order (its payment page while unpaid, else its order-received page) and one to go on
	 * with a new order. Links only: both checkouts keep them in a notice, and they need no script.
	 *
	 * @param object $order    Earlier order.
	 * @param string $currency Request's currency.
	 * @return string HTML.
	 */
	private static function message( object $order, string $currency ): string {
		$unpaid = self::is_unpaid( $order );
		$number = esc_html( Scalar::str( self::call( $order, 'get_order_number' ) ) );
		$row    = self::call( Plugin::get_instance()->get( 'lang_repo' ), 'find_by_slug', self::started_in( $order ) );
		// The order's language, so the page shows the order's currency; the current one when it has none.
		$link   = static fn(): string => $unpaid
			? add_query_arg( self::ARG, '0', Scalar::str( self::call( $order, 'get_checkout_payment_url' ) ) )
			: Scalar::str( self::call( $order, 'get_checkout_order_received_url' ) );
		$helper = function_exists( 'perflocale' ) ? perflocale() : null;
		$url    = is_object( $helper ) ? Scalar::str( self::call( $helper, 'with_language', $row, $link ) ) : $link();
		$again  = add_query_arg(
			[
				self::ARG  => self::id( $order ),
				'_wpnonce' => wp_create_nonce( self::nonce_action( $order ) ),
			],
			function_exists( 'wc_get_checkout_url' ) ? Scalar::str( wc_get_checkout_url() ) : ''
		);

		if ( $unpaid ) {
			/* translators: 1: currency code, e.g. USD, 2: order number. */
			$text = sprintf( esc_html__( 'You already started to pay for these items in %1$s (order %2$s). Paying again makes a second order. If your bank has already approved it, wait a few minutes before you pay again.', 'perflocale' ), esc_html( Scalar::str( self::call( $order, 'get_currency', 'edit' ) ) ), $number );
		} elseif ( self::call( $order, 'is_paid' ) || null !== self::call( $order, 'get_date_paid', 'edit' ) ) {
			/* translators: %s: order number. */
			$text = sprintf( esc_html__( 'You already paid for these items (order %s). Paying again makes a second order.', 'perflocale' ), $number );
		} else {
			/* translators: %s: order number. */
			$text = sprintf( esc_html__( 'A payment for these items is being checked (order %s). Paying again makes a second order.', 'perflocale' ), $number );
		}

		return $text
			. '<br><a href="' . esc_url( $url ) . '">' . ( $unpaid ? esc_html__( 'Finish that payment', 'perflocale' ) : esc_html__( 'See that order', 'perflocale' ) ) . '</a>'
			. '<br><a href="' . esc_url( $again ) . '" rel="nofollow">'
			/* translators: %s: currency code, e.g. EUR. */
			. sprintf( esc_html__( 'Place a new order in %s instead', 'perflocale' ), esc_html( $currency ) ) . '</a>';
	}

	/**
	 * Nonce action of the confirm link; WooCommerce binds a guest's nonce to the session only for "woocommerce" actions.
	 *
	 * @param object $order Earlier order.
	 * @return string
	 */
	private static function nonce_action( object $order ): string {
		return 'woocommerce-perflocale-second-order-' . self::id( $order ) . '-' . self::known( $order );
	}

	/**
	 * A method of an object whose class this plugin does not own; one that is missing throws, as a plain call does.
	 *
	 * @param object $target  Object.
	 * @param string $method  Method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private static function call( object $target, string $method, mixed ...$args ): mixed {
		return $target->$method( ...$args );
	}

	/**
	 * WooCommerce's session or cart; without one it throws, and nothing is asked.
	 *
	 * @param string $part "session" or "cart".
	 * @return object
	 */
	private static function woo( string $part ): object {
		$woo   = function_exists( 'WC' ) ? WC() : null;
		$value = is_object( $woo ) ? ( $woo->$part ?? null ) : null;

		return is_object( $value ) ? $value : throw new \RuntimeException( 'WooCommerce has no ' . $part ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- "session" or "cart", from this class.
	}

	/**
	 * A value of WooCommerce's session.
	 *
	 * @param string $key Session key.
	 * @return mixed
	 */
	private static function session( string $key ): mixed {
		return self::call( self::woo( 'session' ), 'get', $key );
	}

	/**
	 * Keep a value in WooCommerce's session.
	 *
	 * @param string $key   Session key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private static function remember( string $key, mixed $value ): void {
		self::call( self::woo( 'session' ), 'set', $key, $value );
	}

	/**
	 * Lines of the session's cart.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function cart_lines(): array {
		$lines = self::call( self::woo( 'cart' ), 'get_cart_contents' );

		return is_array( $lines ) ? $lines : [];
	}

	/**
	 * Whether WooCommerce would find the order by the cart as it is now.
	 *
	 * @param object $order WC_Order.
	 * @return bool
	 */
	private static function has_this_cart( object $order ): bool {
		return (bool) self::call( $order, 'has_cart_hash', self::call( self::woo( 'cart' ), 'get_cart_hash' ) );
	}

	/**
	 * An order (not a refund) by id. WooCommerce answers false for a deleted order and for a failed read, so false is checked
	 * against its row: gone is null; there is read once more, and null when WooCommerce still cannot build it, so no shopper is
	 * locked out.
	 *
	 * @param int $id Order id, 0 for none.
	 * @return object|null
	 * @throws \RuntimeException When the row cannot be asked for.
	 */
	private static function order( int $id ): ?object {
		$read  = static fn(): mixed => $id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
		$order = $read();

		if ( false === $order ) {
			/** @var \wpdb $wpdb */
			global $wpdb;
			/** @var literal-string $table WooCommerce's or WordPress's own table name. */
			$table = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ? Scalar::str( \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders() ) : $wpdb->posts;
			$row   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $table . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- WooCommerce's table name.

			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( self::NOT_READ ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed marker of this class.
			}

			$order = null === $row ? null : $read();
		}

		return is_object( $order ) && is_a( get_class( $order ), 'WC_Order', true ) ? $order : null;
	}

	/**
	 * Order id.
	 *
	 * @param object $order WC_Order.
	 * @return int
	 */
	private static function id( object $order ): int {
		return self::number( self::call( $order, 'get_id' ) );
	}

	/**
	 * Stored order status.
	 *
	 * @param object $order WC_Order.
	 * @return string
	 */
	private static function status( object $order ): string {
		return Scalar::str( self::call( $order, 'get_status', 'edit' ) );
	}

	/**
	 * Currency of this request.
	 *
	 * @return string
	 */
	private static function currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? Scalar::str( get_woocommerce_currency() ) : '';
	}

	/**
	 * A stored whole number, as a cast makes it.
	 *
	 * @param mixed $value Number or its text.
	 * @return int
	 */
	private static function number( mixed $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}

	/**
	 * A stored quantity, as a cast makes it.
	 *
	 * @param mixed $value Number or its text.
	 * @return float
	 */
	private static function amount( mixed $value ): float {
		return is_scalar( $value ) ? (float) $value : 0.0;
	}
}
