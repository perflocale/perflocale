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
	 * Register WooCommerce hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_filter( 'woocommerce_currency', [ $this, 'filter_currency' ] );
		add_filter( 'woocommerce_product_get_price', [ $this, 'convert_price' ], 10, 2 );
		add_filter( 'woocommerce_product_get_regular_price', [ $this, 'convert_price' ], 10, 2 );
		add_filter( 'woocommerce_product_get_sale_price', [ $this, 'convert_price' ], 10, 2 );
		add_filter( 'woocommerce_product_variation_get_price', [ $this, 'convert_price' ], 10, 2 );
		add_filter( 'woocommerce_product_variation_get_regular_price', [ $this, 'convert_price' ], 10, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', [ $this, 'convert_price' ], 10, 2 );
		// A sale both of whose prices round to one amount stays on sale (coupons that exclude sale items).
		add_filter( 'woocommerce_product_is_on_sale', [ $this, 'keep_sale_state' ], 10, 2 );

		// WC caches variation prices in a transient keyed by this hash: without the language all languages share one.
		add_filter( 'woocommerce_get_variation_prices_hash', [ $this, 'add_language_to_prices_hash' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_price', [ $this, 'convert_variation_prices' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_regular_price', [ $this, 'convert_variation_prices' ], 10, 3 );
		add_filter( 'woocommerce_variation_prices_sale_price', [ $this, 'convert_variation_prices' ], 10, 3 );

		// Shipping and fixed coupon amounts are stored in the base currency and bypass convert_price().
		// Cart fees added by other plugins stay in the base currency: no accumulation-safe filter scales them.
		add_filter( 'woocommerce_package_rates', [ $this, 'convert_shipping_rates' ], 100 );
		// A flat-rate formula's constants are in the base currency, so its [cost] is too; the result is converted above.
		add_filter( 'woocommerce_evaluate_shipping_cost_args', [ $this, 'unconvert_shipping_cost_args' ] );
		// Free shipping compares its stored minimum with the converted subtotal.
		add_action( 'woocommerce_load_shipping_methods', [ $this, 'convert_free_shipping_minimums' ] );
		add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'add_currency_to_shipping_packages' ] );
		add_filter( 'woocommerce_coupon_get_amount', [ $this, 'convert_coupon_amount' ], 10, 2 );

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

		// The cached rows and rate come from the per-blog settings option.
		if ( is_multisite() ) {
			add_action( 'switch_blog', [ $this, 'reset_caches' ] );
		}

		// The rate memo is per language; a rendering window (order email, with_language()) fires this on open and close.
		add_action( 'perflocale/language/overridden', [ $this, 'forget_rate' ], 10, 0 );

		// Paying or pricing an existing order, on every request (plugin load cannot tell every REST one); nothing loads until one fires.
		// Coupons re-applied to an existing order use the order's rate; late, to bind the object WooCommerce applies.
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', [ OrderCouponRate::class, 'bind' ], 1000, 4 );
		add_filter( 'rest_request_before_callbacks', [ OrderPayRoutes::class, 'rest' ], 10, 3 );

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
	 * Stamp the rate that priced the order at checkout (OrderCouponRate::stamp()); a method, not a closure, for page views.
	 *
	 * @internal Checkout hook callback.
	 * @param mixed $order Order checkout is filling.
	 * @return void
	 */
	public function stamp_order( $order ): void {
		OrderCouponRate::stamp( $order, $this );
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
	 * @param string $currency Default currency code.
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
	 *
	 * @param mixed $decimals Store default decimal places.
	 * @return int
	 */
	public function filter_price_decimals( $decimals ): int {
		$decimals = is_numeric( $decimals ) ? (int) $decimals : 2;

		if ( $this->base_decimals ) {
			return $decimals;
		}

		// Bound: the order currency's decimals. Armed but unbound: the store setting, so a load never drops a digit.
		$frame = [] !== self::$pay_frames ? OrderPayFrame::top() : null;

		if ( null !== $frame && ( null !== $frame['code'] || $frame['lossless'] ) ) {
			return null !== $frame['code'] && self::is_zero_decimal_currency( $frame['code'] ) ? 0 : $decimals;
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
	 * Whether a currency code has zero minor units (no decimal subunit).
	 *
	 * @internal Also read by OrderCouponRate.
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
	 * @param float $amount Amount in the store's base currency.
	 * @param float $rate   Exchange rate.
	 * @return float
	 */
	private static function convert_amount( float $amount, float $rate ): float {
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
		return $this->converted( $price );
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

		$sale    = $product->get_sale_price(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$regular = $product->get_regular_price(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		if ( ! is_numeric( $sale ) || ! is_numeric( $regular ) || (float) $sale !== (float) $regular ) {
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
	 * Convert fixed-amount coupon discounts to the active currency.
	 *
	 * Percentage coupons follow the converted line totals and are not scaled. The filter gets the stored
	 * amount on each call, so nothing accumulates. No floor: it would make a price floored to one unit free.
	 *
	 * @param mixed      $amount Coupon amount.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return mixed
	 */
	public function convert_coupon_amount( $amount, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || ! in_array( $coupon->get_discount_type(), [ 'fixed_cart', 'fixed_product' ], true ) ) {
			return $amount;
		}

		$bound = class_exists( OrderCouponRate::class, false ) ? OrderCouponRate::rate_for( $coupon ) : null;

		if ( null !== $bound ) {
			// WooCommerce reads a filtered amount through wc_format_decimal() ('10,00', '$10'): normalize the same way first.
			$num = is_string( $amount ) && ! is_numeric( $amount ) && function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $amount ) : $amount;

			return 1.0 === $bound[0] || ! is_numeric( $num ) ? $amount : round( (float) $num * $bound[0], $bound[1] );
		}

		// Unconverted while WooCommerce builds the coupon, as convert_coupon_threshold().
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
	 * Convert a coupon minimum/maximum spend threshold into the active currency.
	 *
	 * Every coupon type, unlike convert_coupon_amount(); '' means no limit and passes through.
	 *
	 * @param string|int|float $amount Threshold in base currency.
	 * @param \WC_Coupon       $coupon Coupon.
	 * @return string|int|float
	 */
	public function convert_coupon_threshold( $amount, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || $amount === '' || $amount === null ) {
			return $amount;
		}

		// WooCommerce compares raw limits through view getters, even on a read or virtual coupon.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Identify the setter on this coupon without collecting arguments.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 10 ) as $frame ) {
			if ( ( $frame['object'] ?? null ) === $coupon && in_array( $frame['function'], [ 'set_minimum_amount', 'set_maximum_amount' ], true ) ) {
				return $amount;
			}
		}

		$bound = class_exists( OrderCouponRate::class, false ) ? OrderCouponRate::rate_for( $coupon ) : null;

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
	 * Add language slug and exchange rate to the variation prices hash.
	 *
	 * WC keys its variation prices transient by this hash, so without them all languages share one entry.
	 *
	 * @param array<int, string> $hash Hash components.
	 * @param \WC_Product        $product Variable product.
	 * @param bool               $for_display Whether prices are for display.
	 * @return array<int, string>
	 */
	public function add_language_to_prices_hash( array $hash, \WC_Product $product, bool $for_display ): array {
		$hash[] = $this->pricing_key();

		return $hash;
	}

	/**
	 * What a converted amount depends on, for WooCommerce's cache keys: language, rate and price decimals.
	 *
	 * Decimals too: a pay frame can round at the store setting under the same language and rate.
	 *
	 * @return string slug_rate_decimals.
	 */
	private function pricing_key(): string {
		$dp = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : '';

		return $this->get_current_language_slug() . '_' . $this->get_exchange_rate() . '_' . ( is_numeric( $dp ) ? (int) $dp : '' );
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
	 *
	 * @return float Exchange rate multiplier.
	 */
	public function get_exchange_rate(): float {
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

		$synced = array_intersect_key( $last['slug_rates'], array_flip( array_keys( $last['codes'], $code, true ) ) );

		return self::usable_rate( reset( $synced ) );
	}

	/**
	 * The exchange rate a settings writer stores for one language row.
	 *
	 * An unusable submitted rate keeps the stored rate while the currency stays the same.
	 * A usable rate is stored as submitted: a floor would raise a small rate (IDR -> EUR 0.00005).
	 *
	 * @param mixed  $raw    Submitted rate.
	 * @param mixed  $stored The language's stored currency row, if any.
	 * @param string $code   Currency code stored for the row.
	 * @return float|null Null when neither is usable: the writer refuses a manual row, a synced one gets the 1.0 placeholder.
	 */
	public static function rate_to_store( mixed $raw, mixed $stored, string $code ): ?float {
		$rate = self::usable_rate( $raw );

		if ( $rate === null && is_array( $stored ) && strtoupper( (string) ( $stored['currency_code'] ?? '' ) ) === $code ) {
			$rate = self::usable_rate( $stored['exchange_rate'] ?? null );
		}

		return $rate;
	}

	/**
	 * Whether a settings writer may store a row's rate: another currency at exactly 1 only with Manual, or as the
	 * placeholder auto-sync replaces (never priced meanwhile, load_currencies()).
	 *
	 * @param float|null $rate      Rate to store (rate_to_store()).
	 * @param bool       $manual    Manual ticked.
	 * @param bool       $auto_sync Auto-sync on.
	 * @param string     $code      The row's currency.
	 * @param string     $base      Store currency.
	 * @return bool
	 */
	public static function meant_rate( ?float $rate, bool $manual, bool $auto_sync, string $code, string $base ): bool {
		return 1.0 !== $rate || $manual || $auto_sync || $code === $base;
	}

	/**
	 * The store currency a row's rate was set for; the store currency now for a row without one.
	 *
	 * @param array<mixed> $data Currency row.
	 * @param string       $base Store currency now.
	 * @return string
	 */
	public static function row_base( array $data, string $base ): string {
		$row = $data['base_currency'] ?? null;

		return is_string( $row ) && 1 === preg_match( '/^[A-Z]{3}$/', $row ) ? $row : $base;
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
		$base_currency = (string) get_option( 'woocommerce_currency', '' );

		$this->currencies = [];

		foreach ( $stored as $slug => $data ) {
			if ( ! is_array( $data ) || empty( $data['currency_code'] ) ) {
				continue;
			}

			$slug_key    = sanitize_key( (string) $slug );
			$manual_rate = (bool) ( $data['manual_rate'] ?? false );
			$code        = sanitize_text_field( (string) $data['currency_code'] );

			// An unusable stored rate counts as 1.0, an unusable synced one as no synced rate.
			$rate   = self::usable_rate( $data['exchange_rate'] ?? 1.0 ) ?? 1.0;
			$synced = $auto_sync_on && ! $manual_rate ? self::synced_rate( $auto_rates, $last_sync, $slug_key, $code, $base_currency ) : null;

			// Another currency at the 1.0 default, no synced rate and no Manual: the language keeps the store currency
			// in every mode (SiteHealth::fx_unpriced()); a 1:1 peg is set with Manual. So does a rate set for another
			// store currency (CurrencyRebased::rebased_codes()) until a sync or a save gives one for this store currency.
			if ( null === $synced && $code !== $base_currency && ( ( 1.0 === $rate && ! $manual_rate ) || ( '' !== $base_currency && self::row_base( $data, $base_currency ) !== $base_currency ) ) ) {
				continue;
			}

			$rate = $synced ?? $rate;

			// The base currency is 1:1 and sync skips it, so a rate here is stale; after the merge, it overrides both sources.
			if ( $base_currency !== '' && $code === $base_currency ) {
				$rate = 1.0;
			}

			$this->currencies[ $slug_key ] = [
				'currency_code' => $code,
				'exchange_rate' => $rate,
				'manual_rate'   => $manual_rate,
				'display'       => (string) ( $data['display'] ?? 'symbol' ),
				'position'      => (string) ( $data['position'] ?? 'default' ),
			];
		}

		return $this->currencies;
	}

	/**
	 * Get the current language slug from the router.
	 *
	 * @return string Language slug or empty string.
	 */
	private function get_current_language_slug(): string {
		try {
			$router = Plugin::get_instance()->get( 'router' );

			return $router->get_current_slug();
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
