<?php
/**
 * WooCommerce multi-currency support.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-language currency and exchange rate for WooCommerce prices, from the wc_currencies setting.
 */
final class MultiCurrency {

	/**
	 * Cached currency settings.
	 *
	 * @var array<string, array{currency_code: string, exchange_rate: float, manual_rate: bool, display: string, position: string}>|null
	 */
	private ?array $currencies = null;

	/**
	 * The last-sync record synced_rate() last indexed.
	 *
	 * @var mixed
	 */
	private static mixed $synced_record = null;

	/**
	 * That record's rate by currency code: the first slug with the code (the writer puts fresh rates first).
	 *
	 * @var array<string, float|null>
	 */
	private static array $synced_by_code = [];

	/**
	 * Exchange rate memo by the language slug it was read for; nothing before a language is decided.
	 *
	 * @var array<string, float>
	 */
	private array $rates = [];

	/**
	 * Pay frames: while WooCommerce pays an existing order (OrderPayFrame); format shared with the 1.0.8.1 guard.
	 *
	 * @internal
	 * @var array<int, array{kind: string, blog: int, code: ?string, lossless: bool, obj: int, ref: ?\WeakReference<object>, req: ?object, bind: bool, used: bool, ob: ?int}>
	 */
	public static array $pay_frames = [];

	/**
	 * The instance whose hooks run in this request (Api::to_active_currency()).
	 *
	 * @internal
	 * @var self|null
	 */
	public static ?self $hooked = null;

	/**
	 * The rate of the order a product is being added to (OrderLineRate), and its blog; null on every other request.
	 *
	 * @internal
	 * @var array{rate: float, blog: int}|null
	 */
	public static ?array $line_rate = null;

	/**
	 * Whether WooCommerce's flat-rate [fee] is running on a base-currency cost (run_fee()).
	 *
	 * @var bool
	 */
	private bool $base_decimals = false;

	/**
	 * Whether run_fee() is attached (until the package rates are converted).
	 *
	 * @var bool
	 */
	private bool $fee_hooks = false;

	/**
	 * Free-shipping method instance => its stored minimum (convert_free_shipping_minimums()).
	 *
	 * @var \WeakMap<object, mixed>|null
	 */
	private ?\WeakMap $minimums = null;

	/**
	 * Whether a job, wp-admin request or ability on stored prices runs (StoreCurrencyJob): no language's currency, rate or decimals apply.
	 *
	 * @internal
	 * @var bool
	 */
	public static bool $store_job = false;

	/**
	 * Register WooCommerce hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		self::$hooked = $this;

		add_filter( 'woocommerce_currency', [ $this, 'filter_currency' ] );

		foreach ( [ 'woocommerce_product_get_price', 'woocommerce_product_get_regular_price', 'woocommerce_product_get_sale_price', 'woocommerce_product_variation_get_price', 'woocommerce_product_variation_get_regular_price', 'woocommerce_product_variation_get_sale_price' ] as $hook ) {
			add_filter( $hook, [ $this, 'convert_price' ], 10, 2 );
		}

		// Discount Rules for WooCommerce writes cart prices read converted; the class loads when one of these hooks runs.
		foreach ( [ 'advanced_woo_discount_rules_do_apply_price_discount' => 'discount_rules_price', 'advanced_woo_discount_rules_converted_currency_value' => 'discount_rules_amount' ] as $hook => $method ) {
			add_filter( $hook, [ CartPriceBridges::class, $method ], PHP_INT_MAX, 3 );
		}

		// A sale both of whose prices round to one amount stays on sale (coupons that exclude sale items).
		add_filter( 'woocommerce_product_is_on_sale', [ $this, 'keep_sale_state' ], 10, 2 );

		// WC caches variation prices in a transient keyed by this hash: without the rate all currencies share one.
		add_filter( 'woocommerce_get_variation_prices_hash', [ $this, 'add_language_to_prices_hash' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_price', [ $this, 'convert_variation_prices' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_regular_price', [ $this, 'convert_variation_prices' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_sale_price', [ $this, 'convert_variation_prices' ], 10, 3 );

		// Shipping and fixed coupon amounts are stored in the base currency and bypass convert_price().
		add_filter( 'woocommerce_package_rates', [ $this, 'convert_shipping_rates' ], 100 );

		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '<' ) ) { // @phpstan-ignore argument.type (WooCommerce defines it as a string.)
			add_filter( 'woocommerce_shipping_method_add_rate_args', [ ShippingRatePrecision::class, 'keep' ] );
		}

		// A flat-rate formula's constants are in the base currency, so its [cost] is too; the result is converted above.
		add_filter( 'woocommerce_evaluate_shipping_cost_args', [ $this, 'unconvert_shipping_cost_args' ] );
		// Free shipping compares its stored minimum with the converted subtotal.
		add_action( 'woocommerce_load_shipping_methods', [ $this, 'convert_free_shipping_minimums' ] );
		add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'add_currency_to_shipping_packages' ] );
		add_filter( 'woocommerce_coupon_get_amount', [ $this, 'convert_coupon_amount' ], 10, 2 );
		add_action( 'woocommerce_cart_calculate_fees', [ $this, 'arm_fees' ], PHP_INT_MIN, 0 );

		// Checkout writes the cart's pricing into the order: drop its rate stamp first, stamp it last (OrderCouponRate).
		foreach ( [ 'woocommerce_checkout_create_order', 'woocommerce_store_api_checkout_update_order_meta' ] as $hook ) {
			add_action( $hook, [ OrderCouponRate::class, 'unstamp' ], PHP_INT_MIN, 1 );
			add_action( $hook, [ $this, 'stamp_order' ], PHP_INT_MAX, 1 );
		}

		// WC_Discounts compares spend limits, stored in the base currency, with the converted cart total.
		add_filter( 'woocommerce_coupon_get_minimum_amount', [ $this, 'convert_coupon_threshold' ], 10, 2 );
		add_filter( 'woocommerce_coupon_get_maximum_amount', [ $this, 'convert_coupon_threshold' ], 10, 2 );

		// Per-language currency display: symbol vs code, and position.
		add_filter( 'woocommerce_currency_symbol', [ $this, 'filter_currency_symbol' ], 10, 2 );
		add_filter( 'woocommerce_price_format', [ $this, 'filter_price_format' ] );

		// Per-currency decimals: also sets the rounding in convert_price(), not only the display.
		add_filter( 'wc_get_price_decimals', [ $this, 'filter_price_decimals' ] );

		// An order rounds in its own currency: the class loads with the request's first order object.
		foreach ( [ 'woocommerce_order_data_store', 'woocommerce_order-refund_data_store', 'woocommerce_order_class' ] as $hook ) {
			add_filter( $hook, [ OrderAsker::class, 'arm' ] );
		}

		if ( wp_doing_ajax() ) {
			// The order screen's refund rounds the typed amounts before it makes an order object.
			add_action( 'wp_ajax_woocommerce_refund_line_items', [ OrderAsker::class, 'arm_refund' ], PHP_INT_MIN );
		}

		// The cached rows and rate come from the per-blog settings option.
		if ( is_multisite() ) {
			add_action( 'switch_blog', [ $this, 'reset_caches' ] );
		}

		// The rate memo is per language; a rendering window (order email, with_language()) fires this on open and close.
		add_action( 'perflocale/language/overridden', [ $this, 'forget_rate' ], 10, 0 );

		// Square's product sync (scheduled, manual and import) stores prices and sends the stored ones.
		add_action( 'wc_square_job_runner', [ StoreCurrencyJob::class, 'open' ], PHP_INT_MIN, 0 );

		if ( self::has_subscriptions() ) {
			// A renewal is charged in a request without a shopper.
			add_action( 'wc_payment_gateways_initialized', [ RenewalPayFrame::class, 'watch' ], PHP_INT_MAX );
			// An order paid through the cart: its lines and coupons come from the order.
			add_filter( 'woocommerce_subscriptions_renewal_product_title', [ RenewalCart::class, 'note' ], 10, 2 );
			add_filter( 'woocommerce_order_again_cart_item_data', [ RenewalCart::class, 'keep_coupons' ] );
			// A cart with an order's line, before it is sold: the cart page, every checkout, PayPal's express buttons.
			add_action( 'woocommerce_check_cart_items', [ RenewalGuard::class, 'check' ], 10, 0 );
			add_action( 'woocommerce_paypal_payments_create_order_request_started', [ RenewalGuard::class, 'paypal' ] );
			// A page that prepares its block checkout; REST: OrderPayRoutes::rest().
			add_filter( 'woocommerce_hydration_dispatch_request', [ RenewalGuard::class, 'refuse' ], 10, 4 );
			// An order's pay link, its payment, a resubscribe: read on wp, when the order-pay endpoint is known.
			if ( isset( $_GET['key'] ) || isset( $_GET['resubscribe'] ) || isset( $_GET['subscription_renewal_early'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Route signal only.
				add_action( 'wp', [ RenewalPayPage::class, 'open' ], 18, 0 );
			}
		}

		if ( is_admin() && wp_doing_ajax() ) {
			// Quick Edit, the variation panel, product export and import, the sales widget: a shopper's request never loads the list.
			add_action(
				'admin_init',
				static function (): void {
					if ( current_user_can( 'edit_products' ) ) {
						StoreCurrencyJob::watch_product_requests();
					}
				},
				10,
				0
			);
		}

		// Paying or pricing an existing order, on every request (plugin load cannot tell every REST one); nothing loads until one fires.
		// Coupons re-applied to an existing order use the order's rate; late, to bind the object WooCommerce applies.
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', [ OrderCouponRate::class, 'bind' ], 1000, 4 );
		// A coupon being added to an order, whoever applies it: the first hook that knows the order. Last, after other plugins' verdicts.
		add_filter( 'woocommerce_coupon_is_valid', [ self::class, 'check_order_coupon' ], PHP_INT_MAX, 3 );
		add_filter( 'rest_request_before_callbacks', [ OrderPayRoutes::class, 'rest' ], 10, 3 );
		add_action( 'wp_before_execute_ability', [ OrderLineRate::class, 'open_ability' ], 10, 2 );
		add_action( 'wp_before_execute_ability', [ StoreCurrencyJob::class, 'open_ability' ] );

		// Stripe's late capture asks for the shop's currency; Stripe loads this class on plugins_loaded.
		if ( class_exists( 'WC_Stripe_Order_Handler', false ) ) {
			add_action( 'woocommerce_order_status_processing', [ StripeCapture::class, 'listen' ], PHP_INT_MIN, 0 );
			add_action( 'woocommerce_order_status_completed', [ StripeCapture::class, 'listen' ], PHP_INT_MIN, 0 );
		}

		// phpcs:disable WordPress.Security.NonceVerification -- Route signals only; WooCommerce checks the nonce and key.
		// PayPal IPN: the wc-api query var (query, body or path; WP also matches the path decoded).
		$uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared with a literal.

		if ( isset( $_GET['wc-api'] ) || isset( $_POST['wc-api'] ) || ( is_string( $uri ) && false !== stripos( rawurldecode( $uri ), 'wc-api' ) ) ) {
			add_action( 'woocommerce_api_request', [ OrderPayRoutes::class, 'api' ], PHP_INT_MIN );
		}

		if ( isset( $_POST['woocommerce_pay'] ) ) {
			// WooCommerce's pay_action runs on wp 20 and exits on success.
			add_action( 'wp', [ OrderPayFrame::class, 'open_post' ], 19, 0 );
			add_action( 'wp', [ OrderPayFrame::class, 'close_post' ], 21, 0 );
		}

		if ( isset( $_GET['key'] ) ) {
			// Order-pay page: WooCommerce loads the order only with its key.
			add_action( 'before_woocommerce_pay', [ OrderPayFrame::class, 'open_get' ], PHP_INT_MIN, 0 );
			// Order-received page: the order shows at its own currency's decimals.
			add_action( 'woocommerce_before_template_part', [ OrderPayFrame::class, 'on_template' ], PHP_INT_MIN, 4 );
			add_action( 'woocommerce_after_template_part', [ OrderPayFrame::class, 'after_thankyou' ], PHP_INT_MAX, 1 );
			add_filter( 'pre_render_block', [ OrderPayFrame::class, 'on_block' ], PHP_INT_MAX, 2 );
			add_filter( 'render_block', [ OrderPayFrame::class, 'after_block' ], PHP_INT_MIN, 2 );
		}

		if ( isset( $_GET['key'], $_REQUEST['tx'] ) ) {
			// PayPal PDT's amount check (pdt-handler :45, :165): lossless around that handler only, fired by thankyou.php:96.
			add_action( 'woocommerce_thankyou_paypal', [ OrderPayFrame::class, 'open_thanks' ], PHP_INT_MIN, 1 );
			add_action( 'woocommerce_thankyou_paypal', [ OrderPayFrame::class, 'close_thanks' ], PHP_INT_MAX, 1 );
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * Whether Subscriptions runs: the plugin, or the core WooPayments brings along.
	 *
	 * @internal
	 * @return bool
	 */
	public static function has_subscriptions(): bool {
		return class_exists( 'WC_Subscriptions', false ) || class_exists( 'WC_Subscriptions_Core_Plugin', false );
	}

	/**
	 * Stamp the rate that priced the order at checkout (OrderCouponRate::stamp()); a method, not a closure, for page views.
	 *
	 * @internal Checkout hook callback.
	 * @param mixed $order Order checkout is filling.
	 * @return void
	 */
	public function stamp_order( $order ): void {
		OrderCouponRate::stamp( $order, $this );
		OrderCouponRate::save_stamp( $order );
	}

	/**
	 * Hand a coupon checked against an order to OrderCouponApply; also a cart's once that class may defer its limits.
	 *
	 * @internal WooCommerce hook callback.
	 * @since 1.0.8.3
	 * @param mixed $valid     Verdict so far.
	 * @param mixed $coupon    WC_Coupon.
	 * @param mixed $discounts WC_Discounts.
	 * @return mixed
	 */
	public static function check_order_coupon( $valid, $coupon = null, $discounts = null ) {
		if ( $valid && is_object( $coupon ) && is_object( $discounts ) && method_exists( $discounts, 'get_object' ) ) {
			$of = $discounts->get_object();

			// Loaded: spend limits may be deferred to decide(), a cart's too.
			if ( ( is_object( $of ) && is_a( $of, 'WC_Order' ) ) || class_exists( OrderCouponApply::class, false ) ) {
				OrderCouponApply::decide( $coupon, $discounts );
			}
		}

		return $valid;
	}

	/**
	 * Drop per-request cached state, so one blog's currencies never price another blog's products.
	 *
	 * @return void
	 */
	public function reset_caches(): void {
		$this->currencies = null;
		$this->rates      = [];
	}

	/**
	 * Drop the exchange-rate memo when a language window opens or closes.
	 *
	 * The currency rows stay loaded: they hold every language.
	 *
	 * @return void
	 */
	public function forget_rate(): void {
		$this->rates = [];
	}

	/**
	 * Filter the active WooCommerce currency based on the current language.
	 *
	 * @param mixed $currency Default currency code; '' stands for anything but text.
	 * @return string Filtered currency code.
	 */
	public function filter_currency( mixed $currency ): string {
		$currency = is_string( $currency ) ? $currency : '';

		// Before the admin bypass: an order being paid keeps its own currency everywhere.
		$frame = [] !== self::$pay_frames ? OrderPayFrame::top() : null;

		if ( null !== $frame && null !== $frame['code'] ) {
			return $frame['code'];
		}

		// Admin shows the base currency: product prices are entered in it.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $currency;
		}

		$lang_slug    = $this->get_current_language_slug();
		$lang_setting = $this->get_currency_for_language( $lang_slug );

		if ( $lang_setting === null ) {
			return $currency;
		}

		return $lang_setting['currency_code'];
	}

	/**
	 * Replace the currency symbol with the currency code when configured.
	 *
	 * @param string $symbol Currency symbol (e.g. €, £, лв.).
	 * @param string $currency_code Currency code (e.g. EUR, GBP, BGN).
	 * @return string
	 */
	public function filter_currency_symbol( string $symbol, string $currency_code ): string {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $symbol;
		}

		$lang_setting = $this->get_currency_for_language( $this->get_current_language_slug() );

		if ( $lang_setting === null ) {
			return $symbol;
		}

		if ( ( $lang_setting['display'] ?? 'symbol' ) === 'code' ) {
			return $currency_code;
		}

		return $symbol;
	}

	/**
	 * Override the price format (symbol position) per language.
	 *
	 * @param string $format WC price format string (e.g. '%1$s%2$s').
	 * @return string
	 */
	public function filter_price_format( string $format ): string {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $format;
		}

		$lang_setting = $this->get_currency_for_language( $this->get_current_language_slug() );

		if ( $lang_setting === null ) {
			return $format;
		}

		$position = $lang_setting['position'] ?? 'default';

		return match ( $position ) {
			'left' => '%1$s%2$s',
			'left_space' => '%1$s&nbsp;%2$s',
			'right' => '%2$s%1$s',
			'right_space' => '%2$s&nbsp;%1$s',
			default => $format,
		};
	}

	/**
	 * Override the decimal places for the current language's currency.
	 *
	 * Zero-decimal currencies (JPY, KRW) get 0, which also makes convert_price() round to integers.
	 * An order asks for the amounts of its own currency (OrderAsker).
	 *
	 * @param mixed $decimals Store default decimal places.
	 * @return int
	 */
	public function filter_price_decimals( $decimals ): int {
		$decimals = is_numeric( $decimals ) ? (int) $decimals : 2;

		if ( $this->base_decimals ) {
			return $decimals;
		}

		// Armed but unbound: the store setting, so a load never drops a digit.
		$frame = [] !== self::$pay_frames ? OrderPayFrame::top() : null;

		if ( null !== $frame && null === $frame['code'] && $frame['lossless'] ) {
			return $decimals;
		}

		// An order of another currency than this request's rounds in its own; without decimals there is nothing to cut.
		if ( 0 !== $decimals && class_exists( OrderAsker::class, false ) && $this->has_zero_decimal_row() ) {
			$code = OrderAsker::currency();

			// Not get_woocommerce_currency(): the pay frame blanks it while it reads its order again.
			if ( null !== $code && '' !== $code && $this->filter_currency( get_option( 'woocommerce_currency' ) ) !== $code ) {
				return CurrencyDecimals::of( $code, $decimals );
			}
		}

		// Bound: the order currency's decimals.
		if ( null !== $frame && null !== $frame['code'] ) {
			return self::is_zero_decimal_currency( $frame['code'] ) ? 0 : $decimals;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return $decimals;
		}

		$lang_setting = $this->get_currency_for_language( $this->get_current_language_slug() );

		if ( $lang_setting === null ) {
			return $decimals;
		}

		return self::is_zero_decimal_currency( (string) ( $lang_setting['currency_code'] ?? '' ) ) ? 0 : $decimals;
	}

	/**
	 * Whether a language is priced without cents; if none is, every request already answers the store setting.
	 *
	 * @return bool
	 */
	private function has_zero_decimal_row(): bool {
		foreach ( $this->load_currencies() as $row ) {
			if ( self::is_zero_decimal_currency( $row['currency_code'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a currency code has zero minor units (no decimal subunit).
	 *
	 * @internal Also read by OrderCouponRate and CurrencyDecimals.
	 * @param string $code ISO-4217 currency code.
	 * @return bool
	 */
	public static function is_zero_decimal_currency( string $code ): bool {
		// ISO 4217 currencies with no minor unit, as WooCommerce treats them.
		static $zero = [
			'BIF',
			'CLP',
			'DJF',
			'GNF',
			'JPY',
			'KMF',
			'KRW',
			'MGA',
			'PYG',
			'RWF',
			'UGX',
			'VND',
			'VUV',
			'XAF',
			'XOF',
			'XPF',
		];

		return in_array( strtoupper( $code ), $zero, true );
	}

	/**
	 * An amount converted at a rate and rounded to the active price decimals.
	 *
	 * An amount above zero converts to at least the smallest unit: at 0 decimals and a rate
	 * below 1, a small price or shipping cost would otherwise round to 0 and be free.
	 *
	 * @internal Also used by StoreCurrencyAmounts and Api.
	 * @param float $amount Amount in the store's base currency.
	 * @param float $rate   Exchange rate.
	 * @return float
	 */
	public static function convert_amount( float $amount, float $rate ): float {
		$decimals  = wc_get_price_decimals();
		$converted = round( $amount * $rate, $decimals );

		if ( $converted <= 0.0 && $amount > 0.0 && is_int( $decimals ) ) {
			return 1 / 10 ** $decimals;
		}

		return $converted;
	}

	/**
	 * Convert a product price using the exchange rate for the current language.
	 *
	 * @param mixed       $price Price (null for an unset sale price).
	 * @param \WC_Product $product WooCommerce product.
	 * @return string Converted price string.
	 */
	public function convert_price( mixed $price, \WC_Product $product ): string {
		// Unless another plugin wrote it with set_price() in the shopper's currency.
		return has_filter( 'perflocale/woocommerce/price_in_active_currency' ) && CartPriceBridges::is_written( $price, $product ) ? (string) $price : $this->converted( $price ); // @phpstan-ignore cast.string (is_written() is true for numbers only.)
	}

	/**
	 * WooCommerce's base-price answer for a sale whose converted regular and sale prices rounded to one amount.
	 *
	 * Rounding is monotonic, so that is the only wrong answer it can cause; variable and grouped products decide from
	 * their children.
	 *
	 * @param mixed $on_sale WooCommerce's view answer.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function keep_sale_state( mixed $on_sale, mixed $product ): mixed {
		if ( false !== $on_sale || ! $product instanceof \WC_Product || $product instanceof \WC_Product_Variable || $product instanceof \WC_Product_Grouped || 1.0 === $this->get_exchange_rate() ) { // @phpstan-ignore class.notFound, class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
			return $on_sale;
		}

		$sale = $product->get_sale_price(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		// Most products have no sale: their regular price is not read again.
		if ( ! is_numeric( $sale ) ) {
			return $on_sale;
		}

		$regular = $product->get_regular_price(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		if ( ! is_numeric( $regular ) || (float) $sale !== (float) $regular ) {
			return $on_sale;
		}

		return $product->is_on_sale( 'edit' ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
	}

	/**
	 * A price in the active currency: any number, also an int or float another plugin's filter returned.
	 *
	 * Anything else ('' or null for an unset price) passes through as text.
	 *
	 * @param mixed $price Price.
	 * @return string
	 */
	private function converted( mixed $price ): string {
		if ( ! is_numeric( $price ) ) {
			return is_scalar( $price ) ? (string) $price : '';
		}

		$rate = $this->get_exchange_rate();

		if ( $rate === 1.0 ) {
			return (string) $price;
		}

		return (string) self::convert_amount( (float) $price, $rate );
	}

	/**
	 * Convert flat-rate shipping costs (and their tax) to the active currency.
	 *
	 * WC caches the computed rates per package, so this converts once per currency and package (no
	 * accumulation); add_currency_to_shipping_packages() keys that cache by language, rate and decimals.
	 *
	 * @param array<string, \WC_Shipping_Rate> $rates Calculated package rates.
	 * @return array<string, \WC_Shipping_Rate>
	 */
	public function convert_shipping_rates( $rates ) {
		// The package's formulas have run.
		if ( $this->fee_hooks ) {
			$this->fee_hooks = false;
			remove_filter( 'pre_do_shortcode_tag', [ $this, 'run_fee' ], PHP_INT_MAX );
		}

		if ( ( is_admin() && ! wp_doing_ajax() ) || ! is_array( $rates ) ) {
			return $rates;
		}

		$rate = $this->get_exchange_rate();

		if ( $rate === 1.0 ) {
			return $rates;
		}

		foreach ( $rates as $shipping_rate ) {
			if ( ! $shipping_rate instanceof \WC_Shipping_Rate ) {
				continue;
			}

			$shipping_rate->set_cost( self::convert_amount( (float) $shipping_rate->get_cost(), $rate ) );

			$taxes = $shipping_rate->get_taxes();

			if ( is_array( $taxes ) ) {
				foreach ( $taxes as $key => $tax ) {
					$taxes[ $key ] = (float) $tax * $rate;
				}

				$shipping_rate->set_taxes( $taxes );
			}
		}

		return $rates;
	}

	/**
	 * A flat-rate cost formula's [cost] (the converted package or class subtotal) in the base currency.
	 *
	 * Same context and rate as convert_shipping_rates(), which converts the formula's result once.
	 *
	 * @param mixed $args Formula arguments: cost, qty, weight.
	 * @return mixed
	 */
	public function unconvert_shipping_cost_args( $args ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! is_array( $args ) || ! isset( $args['cost'] ) || ! is_numeric( $args['cost'] ) ) {
			return $args;
		}

		$rate = $this->get_exchange_rate();

		if ( $rate === 1.0 ) {
			return $args;
		}

		// Fixed notation: WooCommerce's formula math reads no exponent ("1.0E-5").
		$args['cost'] = rtrim( rtrim( sprintf( '%.12F', (float) $args['cost'] / $rate ), '0' ), '.' );

		if ( ! $this->fee_hooks ) {
			$this->fee_hooks = true;
			add_filter( 'pre_do_shortcode_tag', [ $this, 'run_fee' ], PHP_INT_MAX, 4 );
		}

		return $args;
	}

	/**
	 * Run WooCommerce's flat-rate [fee] on that base cost with the base currency's decimals, as do_shortcode_tag() runs
	 * it; the decimals are restored on every exit (a throw, a nested [fee]).
	 *
	 * Last priority: a shortcode another filter answered is left to that answer.
	 *
	 * @param mixed               $out  Short-circuit value; false lets the shortcode run.
	 * @param string              $tag  Shortcode tag.
	 * @param array<mixed>|string $attr Shortcode attributes.
	 * @param mixed               $m    The shortcode's regex match.
	 * @return mixed
	 */
	public function run_fee( $out, $tag = '', $attr = [], $m = [] ) {
		global $shortcode_tags;

		$callback = is_array( $shortcode_tags ) ? ( $shortcode_tags['fee'] ?? null ) : null;

		if ( false !== $out || 'fee' !== $tag || ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) || ! is_a( $callback[0], 'WC_Shipping_Method' ) || ! is_callable( $callback ) || $this->get_exchange_rate() === 1.0 ) {
			return $out;
		}

		$m   = is_array( $m ) ? $m : [];
		$was = $this->base_decimals;

		$this->base_decimals = true;

		try {
			$output = \PerfLocale\Util\Scalar::str( $m[1] ?? '' ) . \PerfLocale\Util\Scalar::str( call_user_func( $callback, $attr, $m[5] ?? null, $tag ) ) . \PerfLocale\Util\Scalar::str( $m[6] ?? '' );
		} finally {
			$this->base_decimals = $was;
		}

		/** This filter is documented in wp-includes/shortcodes.php */
		return apply_filters( 'do_shortcode_tag', $output, $tag, $attr, $m ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as do_shortcode_tag() does.
	}

	/**
	 * The free-shipping minimums of the methods loaded for a cart package, in the active currency.
	 *
	 * The instance property, never the option: settings screens and the REST API show and save the stored amount.
	 *
	 * @param mixed $package The package the methods were loaded for (empty: not a cart calculation).
	 * @return void
	 */
	public function convert_free_shipping_minimums( $package = [] ): void {
		if ( empty( $package ) || ( is_admin() && ! wp_doing_ajax() ) || ! function_exists( 'WC' ) ) {
			return;
		}

		$rate             = $this->get_exchange_rate();
		$this->minimums ??= new \WeakMap();
		$wc               = WC();
		$shipping         = is_object( $wc ) && method_exists( $wc, 'shipping' ) ? $wc->shipping() : null;
		$methods          = is_object( $shipping ) && method_exists( $shipping, 'get_shipping_methods' ) ? $shipping->get_shipping_methods() : [];

		foreach ( is_array( $methods ) ? $methods : [] as $method ) {
			if ( ! is_object( $method ) || ! self::is_free_shipping( $method ) || ! property_exists( $method, 'min_amount' ) ) {
				continue;
			}

			// From the stored amount each time: a method loaded again is not scaled twice.
			if ( ! isset( $this->minimums[ $method ] ) ) {
				$this->minimums[ $method ] = $method->min_amount;
			}

			$min = $this->minimums[ $method ];

			// '' or 0: no minimum.
			if ( is_numeric( $min ) && (float) $min > 0 ) {
				$method->min_amount = 1.0 === $rate ? $min : self::convert_amount( (float) $min, $rate );
			}
		}
	}

	/**
	 * Whether a shipping method is WooCommerce's Free Shipping (or its legacy one).
	 *
	 * @param object $method Shipping method.
	 * @return bool
	 */
	private static function is_free_shipping( object $method ): bool {
		return is_a( $method, 'WC_Shipping_Free_Shipping' ) || is_a( $method, 'WC_Shipping_Legacy_Free_Shipping' );
	}

	/**
	 * Key WC's per-session shipping-rate cache (it hashes the package) by language and by every input of
	 * convert_shipping_rates() (rate and price decimals), so a changed rate re-prices shipping.
	 *
	 * @param array<int, array<string, mixed>> $packages Shipping packages.
	 * @return array<int, array<string, mixed>>
	 */
	public function add_currency_to_shipping_packages( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$slug    = $this->get_current_language_slug();
		$pricing = $this->pricing_key();

		foreach ( $packages as $key => $package ) {
			if ( is_array( $package ) ) {
				$packages[ $key ]['perflocale_currency'] = $slug;
				$packages[ $key ]['perflocale_rate']     = $pricing;
			}
		}

		return $packages;
	}

	/**
	 * Convert the marked cart fees last in this calculation: fee plugins add theirs at PHP_INT_MAX too, so the callback
	 * is attached again on every run (StoreCurrencyAmounts).
	 *
	 * @internal WooCommerce hook callback.
	 * @since 1.0.8.3
	 * @return void
	 */
	public function arm_fees(): void {
		if ( has_filter( 'perflocale/woocommerce/cart_fee_in_store_currency' ) && 1.0 !== $this->get_exchange_rate() ) {
			remove_action( 'woocommerce_cart_calculate_fees', [ StoreCurrencyAmounts::class, 'fees' ], PHP_INT_MAX );
			add_action( 'woocommerce_cart_calculate_fees', [ StoreCurrencyAmounts::class, 'fees' ], PHP_INT_MAX );
		}
	}

	/**
	 * Convert fixed-amount coupon discounts to the active currency; another plugin's type only when a filter lists it.
	 *
	 * Percentage coupons follow the converted line totals and are not scaled. The filter gets the stored
	 * amount on each call, so nothing accumulates. No floor: it would make a price floored to one unit free.
	 *
	 * @param mixed      $amount Coupon amount.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return mixed
	 */
	public function convert_coupon_amount( $amount, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $amount;
		}

		$type  = $coupon->get_discount_type();
		$fixed = in_array( $type, [ 'fixed_cart', 'fixed_product' ], true );

		if ( ! is_string( $type ) || ( ! $fixed && ( 'percent' === $type || ! has_filter( 'perflocale/woocommerce/store_currency_coupon_types' ) ) ) ) {
			return $amount;
		}

		$bound = class_exists( OrderCouponRate::class, false ) ? OrderCouponRate::rate_for( $coupon ) : null;

		if ( null !== $bound ) {
			// WooCommerce reads a filtered amount through wc_format_decimal() ('10,00', '$10'): normalize the same way first.
			$num = is_string( $amount ) && ! is_numeric( $amount ) && function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $amount ) : $amount;

			return 1.0 === $bound[0] || ! is_numeric( $num ) || ( ! $fixed && ! StoreCurrencyAmounts::is_store_type( $coupon, $type ) ) ? $amount : round( (float) $num * $bound[0], $bound[1] );
		}

		// Unconverted while WooCommerce builds the coupon, as convert_coupon_threshold().
		if ( ! $coupon->get_object_read() && ! $coupon->get_virtual( 'edit' ) ) {
			return $amount;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return $amount;
		}

		$rate = $this->get_exchange_rate();

		if ( 1.0 === $rate || ( ! $fixed && ! StoreCurrencyAmounts::is_store_type( $coupon, $type ) ) ) {
			return $amount;
		}

		return round( (float) $amount * $rate, wc_get_price_decimals() );
	}

	/**
	 * Convert a coupon minimum/maximum spend threshold into the active currency.
	 *
	 * Every coupon type, unlike convert_coupon_amount(); '' means no limit and passes through.
	 *
	 * @param string|int|float $amount Threshold in base currency.
	 * @param \WC_Coupon       $coupon Coupon.
	 * @return string|int|float
	 * @throws \Exception When the coupon is checked against an order without a single known rate; WooCommerce refuses it.
	 */
	public function convert_coupon_threshold( $amount, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || $amount === '' || $amount === null ) {
			return $amount;
		}

		$order = null;

		// WooCommerce compares raw limits through view getters, even on a read or virtual coupon.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Identify the setter on this coupon, or the order whose limits are checked, without collecting arguments.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 10 ) as $frame ) {
			$object = $frame['object'] ?? null;

			if ( $object === $coupon && in_array( $frame['function'], [ 'set_minimum_amount', 'set_maximum_amount' ], true ) ) {
				return $amount;
			}

			// WC_Discounts names its order nowhere else before it compares (class-wc-discounts.php).
			if ( is_object( $object ) && in_array( $frame['function'], [ 'validate_coupon_minimum_amount', 'validate_coupon_maximum_amount' ], true ) && method_exists( $object, 'get_object' ) ) {
				$order = $object->get_object();
				break;
			}
		}

		// A limit checked against an order's total is in the order's currency, whatever the request's; 0 is no limit.
		if ( is_object( $order ) && is_a( $order, 'WC_Abstract_Order' ) && (float) $amount > 0 ) {
			$bound = OrderCouponRate::rate_or_refuse( $order );
		} else {
			$bound = class_exists( OrderCouponRate::class, false ) ? OrderCouponRate::rate_for( $coupon ) : null;
		}

		if ( null !== $bound ) {
			return 1.0 === $bound[0] ? $amount : round( (float) $amount * $bound[0], $bound[1] );
		}

		// Unconverted while WooCommerce builds the coupon: its setters compare minimum and maximum (set_maximum_amount()).
		if ( ! $coupon->get_object_read() && ! $coupon->get_virtual( 'edit' ) ) {
			return $amount;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return $amount;
		}

		$rate = $this->get_exchange_rate();

		if ( $rate === 1.0 ) {
			return $amount;
		}

		return round( (float) $amount * $rate, wc_get_price_decimals() );
	}

	/**
	 * Add the exchange rate and price decimals to the variation prices hash.
	 *
	 * Not the language: languages at one rate share WooCommerce's transient, which keeps only a few entries per product.
	 *
	 * @param array<int, string> $hash Hash components.
	 * @param \WC_Product        $product Variable product.
	 * @param bool               $for_display Whether prices are for display.
	 * @return array<int, string>
	 */
	public function add_language_to_prices_hash( array $hash, \WC_Product $product, bool $for_display ): array {
		$hash[] = substr( $this->pricing_key(), strlen( $this->get_current_language_slug() ) + 1 );

		return $hash;
	}

	/**
	 * What a converted amount depends on, for WooCommerce's cache keys and the cart marker: language, rate and price decimals.
	 *
	 * Decimals too: a pay frame can round at the store setting under the same language and rate. Not the currency code:
	 * totals read it at render, so a code-only change keeps every number.
	 *
	 * @internal Also read by RestVariationPrices.
	 * @return string slug_rate_decimals.
	 */
	public function pricing_key(): string {
		$dp = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : '';

		// %.17h round-trips the float and ignores LC_NUMERIC (%g follows it): the 14-digit cast gives two near rates one key.
		return $this->get_current_language_slug() . '_' . sprintf( '%.17h', $this->get_exchange_rate() ) . '_' . ( is_numeric( $dp ) ? (int) $dp : '' );
	}

	/**
	 * Convert a single variation price in the variation price cache builder.
	 *
	 * @param mixed       $price Raw price string.
	 * @param \WC_Product $variation Variation product.
	 * @param \WC_Product $variable Parent variable product.
	 * @return string Converted price.
	 */
	public function convert_variation_prices( mixed $price, \WC_Product $variation, \WC_Product $variable ): string {
		return $this->converted( $price );
	}

	/**
	 * Get currency settings for a specific language.
	 *
	 * @param string $lang_slug Language slug.
	 * @return array{currency_code: string, exchange_rate: float, manual_rate: bool, display: string, position: string}|null
	 */
	public function get_currency_for_language( string $lang_slug ): ?array {
		if ( $lang_slug === '' ) {
			return null;
		}

		$currencies = $this->load_currencies();

		if ( ! isset( $currencies[ $lang_slug ] ) ) {
			return null;
		}

		return $currencies[ $lang_slug ];
	}

	/**
	 * The exchange rate for the current language: 1.0 when it has no currency row or no language is decided yet.
	 * While a product is added to an existing order: that order's rate.
	 *
	 * @return float Exchange rate multiplier.
	 */
	public function get_exchange_rate(): float {
		if ( null !== self::$line_rate && get_current_blog_id() === self::$line_rate['blog'] ) {
			return self::$line_rate['rate'];
		}

		$lang_slug = $this->get_current_language_slug();

		// Undecided: the base currency (filter_currency()) at 1.0, never memoised; WooCommerce can price the cart that early.
		if ( '' === $lang_slug ) {
			return 1.0;
		}

		if ( ! isset( $this->rates[ $lang_slug ] ) ) {
			$lang_setting              = $this->get_currency_for_language( $lang_slug );
			$this->rates[ $lang_slug ] = $lang_setting !== null ? (float) $lang_setting['exchange_rate'] : 1.0;
		}

		return $this->rates[ $lang_slug ];
	}

	/**
	 * An exchange rate that can price something: above zero and at most 1e9.
	 * The cap keeps every product, shipping, tax and coupon product finite (1e308 x 100 is INF); real rates stay below 1e7.
	 *
	 * @param mixed $raw Rate as stored, submitted or synced.
	 * @return float|null The rate, or null when it is not usable.
	 */
	public static function usable_rate( mixed $raw ): ?float {
		if ( ! is_int( $raw ) && ! is_float( $raw ) && ! ( is_string( $raw ) && is_numeric( $raw ) ) ) {
			return null;
		}

		$rate = (float) $raw;

		return $rate > 0 && $rate <= 1e9 ? $rate : null;
	}

	/**
	 * A language's synced rate, only for the store base and its currency now.
	 * The rate comes from the last-sync record with its pair (one read; a rename moves only the rates option).
	 *
	 * @param mixed  $rates The synced rates (ExchangeRateSync::RATES_OPTION, slug => rate).
	 * @param mixed  $last  The last-sync record (ExchangeRateSync::LAST_SYNC_OPTION: base, codes, slug_rates).
	 * @param string $slug  Language slug.
	 * @param string $code  The language's currency now.
	 * @param string $base  The store base currency now.
	 * @return float|null Null when there is none or it is for another pair.
	 */
	public static function synced_rate( mixed $rates, mixed $last, string $slug, string $code, string $base ): ?float {
		if ( ! is_array( $rates ) || ! isset( $rates[ $slug ] ) || ! is_array( $last ) || ( $last['base'] ?? null ) !== $base || ! is_array( $last['codes'] ?? null ) ) {
			return null;
		}

		// A record without slug_rates binds no number to its pair: the configured rate wins until a sync.
		if ( ! is_array( $last['slug_rates'] ?? null ) ) {
			return null;
		}

		// Built once per record: === on the same array is a pointer check, so each row is O(1).
		if ( self::$synced_record !== $last ) {
			self::$synced_record  = $last;
			self::$synced_by_code = [];

			foreach ( $last['slug_rates'] as $synced_slug => $rate ) {
				$synced_code = $last['codes'][ $synced_slug ] ?? null;

				if ( is_string( $synced_code ) && ! array_key_exists( $synced_code, self::$synced_by_code ) ) {
					self::$synced_by_code[ $synced_code ] = self::usable_rate( $rate );
				}
			}
		}

		return self::$synced_by_code[ $code ] ?? null;
	}

	/**
	 * A store currency code as compared and stamped: upper case, 3-10 letters or digits; '' when not one.
	 *
	 * @param mixed $raw Stored or given code.
	 * @return string
	 */
	public static function base_code( mixed $raw ): string {
		$code = is_string( $raw ) ? strtoupper( trim( $raw ) ) : '';

		return 1 === preg_match( '/^[A-Z0-9]{3,10}$/', $code ) ? $code : '';
	}

	/**
	 * The rate that prices one currency row under store currency $base; null: unpriced (the store currency shows).
	 * The one reader rule: the storefront, the settings view, Site Health and the notices all use it.
	 *
	 * @param mixed  $data      Stored currency row.
	 * @param string $slug      Language slug.
	 * @param string $base      Store currency (base_code()); '' prices nothing.
	 * @param bool   $auto_sync Auto-sync on.
	 * @param mixed  $rates     Synced rates option ([] with auto-sync off).
	 * @param mixed  $last      Last-sync record ([] with auto-sync off).
	 * @return float|null
	 */
	public static function row_rate( mixed $data, string $slug, string $base, bool $auto_sync, mixed $rates, mixed $last ): ?float {
		$code = is_array( $data ) ? self::row_code( $data ) : '';

		if ( '' === $base || '' === $code || ! is_array( $data ) ) {
			return null;
		}

		if ( $code === $base ) {
			return 1.0;
		}

		$manual = ! empty( $data['manual_rate'] );
		$synced = $auto_sync && ! $manual ? self::synced_rate( $rates, $last, $slug, $code, $base ) : null;

		return $synced ?? self::own_rate( $data, $base );
	}

	/**
	 * A row's own number when it prices the row under $base: set for that store currency; 1 only with Manual
	 * (a 1 without Manual is the old placeholder, never a rate).
	 *
	 * @param array<mixed> $data Stored currency row.
	 * @param string       $base Store currency (base_code()).
	 * @return float|null
	 */
	public static function own_rate( array $data, string $base ): ?float {
		$own = self::usable_rate( $data['exchange_rate'] ?? null );

		if ( null === $own || '' === $base ) {
			return null;
		}

		if ( ! array_key_exists( 'base_currency', $data ) ) {
			// Until the upgrade task stamps such a row, it is for the store currency now (UpgradeRunner::keep_currency_base()
			// stamps it before that changes). An unread version prices nothing.
			$version = get_option( 'perflocale_version' );

			if ( ! is_string( $version ) || '' === $version || version_compare( $version, \PerfLocale\Util\Scalar::str( constant( 'PERFLOCALE_VERSION' ) ), '>=' ) ) {
				return null;
			}
		} elseif ( self::base_code( $data['base_currency'] ) !== $base ) {
			return null;
		}

		return 1.0 === $own && empty( $data['manual_rate'] ) ? null : $own;
	}

	/**
	 * A row's currency code: three letters, upper case; '' when the row has none.
	 *
	 * @param array<mixed> $data Stored currency row.
	 * @return string
	 */
	public static function row_code( array $data ): string {
		$code = is_string( $data['currency_code'] ?? null ) ? trim( $data['currency_code'] ) : '';

		return 1 === preg_match( '/^[A-Za-z]{3}$/', $code ) ? strtoupper( $code ) : '';
	}

	/**
	 * Load the currency rows from `perflocale_settings.wc_currencies`; empty without the settings service.
	 *
	 * @internal Also read by OrderCouponRate.
	 * @return array<string, array{currency_code: string, exchange_rate: float, manual_rate: bool, display: string, position: string}>
	 */
	public function load_currencies(): array {
		if ( $this->currencies !== null ) {
			return $this->currencies;
		}

		$stored = [];

		try {
			$settings      = Plugin::get_instance()->get( 'settings' );
			$from_settings = $settings->get( 'wc_currencies', [] );

			if ( is_array( $from_settings ) && ! empty( $from_settings ) ) {
				$stored = $from_settings;
			}
		} catch ( \Throwable $e ) {
			// No settings service in early bootstrap: no rows.
			unset( $e );
		}

		// Synced rates (their own option, apart from settings writes) apply only while auto-sync is on;
		// otherwise the rate in wc_currencies wins and leftover synced rates are stale.
		$auto_sync_on = false;

		try {
			$auto_sync_on = (bool) Plugin::get_instance()->get( 'settings' )->get( 'wc_exchange_rate_auto', false );
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		// ExchangeRateSync::RATES_OPTION and LAST_SYNC_OPTION, written out: the constants would load the class.
		if ( $auto_sync_on ) {
			// Both options are not autoloaded: one query for the pair.
			wp_prime_option_caches( [ 'perflocale_exchange_rates', 'perflocale_exchange_rates_last_sync' ] );
		}

		$auto_rates = $auto_sync_on ? get_option( 'perflocale_exchange_rates', [] ) : [];
		$last_sync  = $auto_sync_on ? get_option( 'perflocale_exchange_rates_last_sync', [] ) : [];

		// Not get_woocommerce_currency(): its filter_currency() returns the language's code, not the base.
		$base_currency = self::base_code( get_option( 'woocommerce_currency', '' ) );

		$this->currencies = [];

		foreach ( $stored as $slug => $data ) {
			$slug_key = sanitize_key( (string) $slug );
			$rate     = self::row_rate( $data, $slug_key, $base_currency, $auto_sync_on, $auto_rates, $last_sync );

			// Unpriced: the language keeps the store currency (SiteHealth::fx_unpriced(), CurrencyRebased).
			if ( null === $rate || ! is_array( $data ) ) {
				continue;
			}

			$this->currencies[ $slug_key ] = [
				'currency_code' => self::row_code( $data ),
				'exchange_rate' => $rate,
				'manual_rate'   => ! empty( $data['manual_rate'] ),
				'display'       => \PerfLocale\Util\Scalar::str( $data['display'] ?? 'symbol' ),
				'position'      => \PerfLocale\Util\Scalar::str( $data['position'] ?? 'default' ),
			];
		}

		return $this->currencies;
	}

	/**
	 * Get the current language slug from the router.
	 *
	 * @return string Language slug; empty before detection, on wp-admin pages and while stored prices are edited or exported.
	 */
	private function get_current_language_slug(): string {
		// wp-admin pages edit stored prices, and the router has a language there once edit.php calls wp().
		if ( self::$store_job || ( is_admin() && ! wp_doing_ajax() ) ) {
			return '';
		}

		try {
			$router = Plugin::get_instance()->get( 'router' );

			return $router->get_current_slug();
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
