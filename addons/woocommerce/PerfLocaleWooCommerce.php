<?php
/**
 * PerfLocale WooCommerce addon.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce integration: products, terms, shop pages, order emails, currency and stock sync.
 */
final class PerfLocaleWooCommerce implements \PerfLocale\Addon\AddonInterface {

	/**
	 * Lazily instantiated term translation manager.
	 *
	 * @var \PerfLocale\Translation\TermTranslationManager|null
	 */
	private ?\PerfLocale\Translation\TermTranslationManager $term_manager = null;

	/**
	 * Whether boot() attached Inventory Sync's stock hooks (InventorySyncHooks::register_stock()).
	 *
	 * @var bool
	 */
	private bool $inventory_sync_registered = false;

	/**
	 * Names and images of Store API cart lines, created when such a route runs.
	 *
	 * @var \PerfLocaleWooCommerceStoreApi|null
	 */
	private ?\PerfLocaleWooCommerceStoreApi $store_api_cart = null;

	/**
	 * WooCommerce's product data store, loaded on the first product type lookup.
	 *
	 * @var \WC_Data_Store|null
	 */
	private ?\WC_Data_Store $product_data_store = null;

	/**
	 * Product writes (translation copies, MT of variation texts, shared SKUs), created on first use.
	 *
	 * @var \PerfLocaleWooCommerceProducts|null
	 */
	private ?\PerfLocaleWooCommerceProducts $products = null;

	/**
	 * Per-language currency, when on: it keys the cart's saved totals.
	 *
	 * @var \PerfLocale\WooCommerce\MultiCurrency|null
	 */
	private ?\PerfLocale\WooCommerce\MultiCurrency $currency = null;

	/**
	 * Get the term translation manager (lazy).
	 *
	 * @return \PerfLocale\Translation\TermTranslationManager
	 */
	private function get_term_manager(): \PerfLocale\Translation\TermTranslationManager {
		if ( $this->term_manager === null ) {
			$plugin             = \PerfLocale\Plugin::get_instance();
			$this->term_manager = new \PerfLocale\Translation\TermTranslationManager( $plugin->get( 'cache' ) );
		}

		return $this->term_manager;
	}

	/**
	 * The product-write half of the add-on, loaded on first use.
	 *
	 * @return \PerfLocaleWooCommerceProducts
	 */
	private function products(): \PerfLocaleWooCommerceProducts {
		if ( null === $this->products ) {
			require_once __DIR__ . '/PerfLocaleWooCommerceProducts.php';
			$this->products = new \PerfLocaleWooCommerceProducts( fn(): \PerfLocale\Translation\TermTranslationManager => $this->get_term_manager() );
		}

		return $this->products;
	}

	/**
	 * The admin and string-registration half of the add-on, loaded on first use.
	 *
	 * @return class-string<\PerfLocaleWooCommerceAdmin>
	 */
	private static function admin(): string {
		require_once __DIR__ . '/PerfLocaleWooCommerceAdmin.php';

		return \PerfLocaleWooCommerceAdmin::class;
	}

	/**
	 * Whether an option write can hold WC email texts: the cheap test of every added_option and updated_option.
	 *
	 * @param mixed $option Option name.
	 * @param mixed $value  Stored value.
	 * @return bool
	 */
	private static function email_settings_write( $option, $value ): bool {
		return is_string( $option ) && is_array( $value ) && str_starts_with( $option, 'woocommerce_' ) && str_ends_with( $option, '_settings' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'woocommerce';
	}

	/**
	 * Stock block context of this admin-ajax request: 'stock', 'runner' (Action Scheduler) or ''.
	 * Also '' on every request that is not admin-ajax, wc-ajax included.
	 *
	 * @return string
	 */
	private static function stock_ajax_action(): string {
		if ( ! wp_doing_ajax() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared with action names; each handler checks its own nonce.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		if ( str_starts_with( $action, 'perflocale_wc_stock_' ) ) {
			return 'stock';
		}

		return 'as_async_request_queue_runner' === $action ? 'runner' : '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'WooCommerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_version(): string {
		return '1.0.0';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_required_plugins(): array {
		return [ 'woocommerce/woocommerce.php' ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Attach the product field sync when the container's cache service is a CacheManager; otherwise skip it.
	 *
	 * @param \PerfLocale\Plugin $plugin Plugin container.
	 * @return void
	 */
	private static function register_field_sync( \PerfLocale\Plugin $plugin ): void {
		$cache = $plugin->get( 'cache' );

		if ( $cache instanceof \PerfLocale\Cache\CacheManager ) {
			\PerfLocale\WooCommerce\InventorySyncHooks::register( $cache );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( \PerfLocale\Plugin $plugin ): void {
		$settings = $plugin->get( 'settings' );

		// ---- Translatable content registration ----

		// Product post types. shop_order is excluded: orders carry language meta, never per-language copies.
		add_filter( 'perflocale/translatable_post_types', [ $this, 'add_post_types' ] );

		// Variations are show_ui false (no _edit_link): link to the parent product's Variations tab.
		add_filter( 'perflocale/admin/edit_post_link', [ $this, 'edit_link' ], 10, 3 );

		// A variation is not publicly_queryable, but WooCommerce maps its permalink onto the parent
		// product (a working 200 URL): keep that view link.
		add_filter( 'perflocale/admin/view_post_link', [ $this, 'view_link' ], 10, 2 );

		// Product taxonomies; pa_* attributes are discovered after WC registers them.
		add_filter( 'perflocale/translatable_taxonomies', [ $this, 'add_taxonomies' ], 20 );

		// Register product meta keys as translatable.
		add_filter( 'perflocale/translatable_meta_keys', [ $this, 'add_meta_keys' ], 10, 2 );

		// URL bases provider: Registry::build() adds it while this add-on is booted (no hook here).

		// ---- URL slug translation ----

		// Translate cart item permalink to the current language.
		add_filter( 'woocommerce_cart_item_permalink', [ $this, 'translate_cart_item_permalink' ], 10, 3 );

		// The Store API cart item takes name, excerpt and images from the product object: map them to
		// the current-language sibling, only while a Store API cart or checkout route runs.
		add_filter( 'rest_request_before_callbacks', [ $this, 'open_store_api_cart_window' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ $this, 'close_store_api_cart_window' ], 10, 3 );
		// Block hydration calls the route controller itself and never fires the two filters above.
		add_filter( 'woocommerce_hydration_dispatch_request', [ $this, 'dispatch_store_api_hydration' ], PHP_INT_MAX, 4 );

		// Both WC filter families are needed: wc_get_cart_url()/wc_get_checkout_url() fire
		// woocommerce_get_<page>_url, while wc_get_page_permalink() fires the dynamic
		// woocommerce_get_<page>_page_permalink. Shop has only the second.
		add_filter( 'woocommerce_get_cart_url', [ $this, 'translate_wc_url' ] );
		add_filter( 'woocommerce_get_checkout_url', [ $this, 'translate_wc_url' ] );
		add_filter( 'woocommerce_get_cart_page_permalink', [ $this, 'translate_wc_url' ] );
		add_filter( 'woocommerce_get_checkout_page_permalink', [ $this, 'translate_wc_url' ] );
		add_filter( 'woocommerce_get_myaccount_page_permalink', [ $this, 'translate_wc_url' ] );
		add_filter( 'woocommerce_get_shop_page_permalink', [ $this, 'translate_wc_url' ] );

		// Mini-Cart buttons use get_permalink( wc_get_page_id() ), so no WC URL filter fires: fix them
		// at page_link. Frontend only; sitemaps excluded: a <loc> is the page's own identity URL.
		// See docs-ai/11-code-rationale.md, "PerfLocaleWooCommerce: shop page links".
		if ( ! is_admin() && ! \PerfLocale\Helper::is_rest_request() && ! $this->is_sitemap_request() ) {
			// Priority 20: after UrlConverter::filter_page_link() (10), so only the links it leaves in the
			// page's own language are corrected.
			add_filter( 'page_link', [ $this, 'force_wc_page_language_prefix' ], 20, 2 );
		}

		// ---- Cross-sells / upsells across translation siblings ----

		// Stored cross-sell/upsell ids are copied verbatim: map each to its current-language sibling at
		// read time; untranslated ids pass through.
		add_filter( 'woocommerce_product_get_cross_sell_ids', [ $this, 'map_related_ids_to_language' ] );
		add_filter( 'woocommerce_product_get_upsell_ids', [ $this, 'map_related_ids_to_language' ] );
		add_filter( 'woocommerce_cart_crosssell_ids', [ $this, 'map_related_ids_to_language' ] );

		// Grouped children are the same kind of copied id list; unmapped, a language-scoped lookup drops
		// them and the add-to-cart form has no purchasable children.
		add_filter( 'woocommerce_product_get_children', [ $this, 'map_related_ids_to_language' ] );

		// ---- Coupon restrictions across translation siblings ----

		// WC compares raw ids and each language copy has its own: expand coupon lists to siblings at read
		// time, frontend only (the stored coupon keeps the saved ids).
		add_filter( 'woocommerce_coupon_get_product_ids', [ $this, 'expand_coupon_product_ids' ], 10, 2 );
		add_filter( 'woocommerce_coupon_get_excluded_product_ids', [ $this, 'expand_coupon_product_ids' ], 10, 2 );
		add_filter( 'woocommerce_coupon_get_product_categories', [ $this, 'expand_coupon_term_ids' ], 10, 2 );
		add_filter( 'woocommerce_coupon_get_excluded_product_categories', [ $this, 'expand_coupon_term_ids' ], 10, 2 );
		// "Exclude brands" has no getter filter; the first stored coupon of a request adds its validity filters.
		add_action( 'woocommerce_coupon_loaded', [ \PerfLocale\WooCommerce\CouponBrands::class, 'watch' ], 10, 0 );

		// Translate account endpoint URLs: /my-account/orders/, /my-account/downloads/, etc.
		add_filter( 'woocommerce_get_endpoint_url', [ $this, 'translate_endpoint_url' ], 10, 4 );

		// ---- WC page ID translation ----

		// Return the translated page id, or is_cart()/is_checkout() fail on non-default languages.
		$wc_pages = [ 'cart', 'checkout', 'myaccount', 'shop', 'terms' ];
		foreach ( $wc_pages as $page ) {
			// Priority 15: after WooCommerce's own option filters (10).
			add_filter( "option_woocommerce_{$page}_page_id", [ $this, 'filter_wc_page_id' ], 15 );
		}

		// ---- Optional services ----

		// Every order is tagged with its language, whether or not its emails are translated. WcLazyHooks: EmailTranslation
		// and ExchangeRateSync load when one of their hooks fires.
		\PerfLocale\WooCommerce\WcLazyHooks::order_language();

		// Personal-data export of an order: its language.
		add_filter( 'woocommerce_privacy_export_order_personal_data_props', [ $this, 'add_order_language_export_prop' ], 10, 1 );
		add_filter( 'woocommerce_privacy_export_order_personal_data_prop', [ $this, 'export_order_language_prop' ], 10, 3 );

		// Email translation - send order emails in the customer's stored language.
		if ( (bool) $settings->get( 'wc_email_translation', true ) ) {
			\PerfLocale\WooCommerce\WcLazyHooks::emails();
		}

		if ( is_admin() ) {
			add_action( 'wp_ajax_woocommerce_load_variations', [ \PerfLocale\WooCommerce\AttributeSlugRepair::class, 'before_panel' ], 1, 0 );
		}

		$stock = (bool) $settings->get( 'wc_sync_stock', true );

		// Product field sync: tax status, tax class and sold individually whatever Inventory Sync says (owner L-9919).
		// With it off, only requests that save products attach it, so a visitor's page loads none of it.
		if ( $stock || is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::register_field_sync( $plugin );
		} elseif ( \PerfLocale\Helper::is_rest_request() ) {
			// Not on Store API routes (block cart, checkout): none saves a tax field. The route core resolved, as RestBoot.
			add_action(
				'rest_api_init',
				static function () use ( $plugin ): void {
					$wp    = $GLOBALS['wp'] ?? null;
					$route = $wp instanceof \WP ? ( $wp->query_vars['rest_route'] ?? '' ) : '';

					if ( ! is_string( $route ) || 1 !== preg_match( '#^/?wc/store(/|$)#i', $route ) ) {
						self::register_field_sync( $plugin );
					}
				}
			);
		}

		// Inventory sync - keep stock, SKU, price, weight in sync across variants.
		if ( $stock ) {
			\PerfLocale\WooCommerce\InventorySyncHooks::register_stock();
			$this->inventory_sync_registered = true;

			// Stock block ajax actions and job types: only on its admin-ajax requests, Action Scheduler's
			// queue runner, WP-Cron and WP-CLI.
			$stock_ajax = self::stock_ajax_action();

			if ( '' !== $stock_ajax || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				// StockCheckJob::TYPE and StockAlignJob::TYPE as strings: the job classes load only when a worker runs.
				\PerfLocale\Background\WorkerRegistry::register( 'wc_stock_check', static fn(): \PerfLocale\Background\AbstractJob => new \PerfLocale\WooCommerce\StockCheckJob() );
				\PerfLocale\Background\WorkerRegistry::register( 'wc_stock_align', static fn(): \PerfLocale\Background\AbstractJob => new \PerfLocale\WooCommerce\StockAlignJob() );

				if ( 'stock' === $stock_ajax ) {
					\PerfLocale\WooCommerce\StockAlignScreen::register();
				}
			}

			// Per-product sync opt-out (Advanced tab), admin only; with Inventory Sync off, catalog sync adds it (TermAssignmentFilter).
			if ( is_admin() ) {
				add_action( 'woocommerce_product_options_advanced', [ $this, 'render_sync_optout_field' ] );
				// Priority 5: before InventorySync's sync at 100, so the save that ticks the box respects it.
				add_action( 'woocommerce_process_product_meta', [ $this, 'save_sync_optout_field' ], 5, 1 );
			}
		}

		// Translation siblings legitimately share the source's SKU, which WC requires to be unique.
		add_filter( 'wc_product_has_unique_sku', [ $this, 'allow_translation_duplicate_sku' ], 10, 3 );

		// Same for the GTIN/UPC/EAN global unique ID (WC 9.1+).
		add_filter( 'wc_product_has_global_unique_id', [ $this, 'allow_translation_duplicate_global_unique_id' ], 10, 3 );

		// Multi-currency - display prices in the per-language configured currency.
		$per_lang = (bool) $settings->get( 'wc_currency_per_lang', false );

		if ( $per_lang ) {
			$this->currency = new \PerfLocale\WooCommerce\MultiCurrency();
			$this->currency->register_hooks();

			// Same items after a language switch, first order unpaid: a placed checkout asks first (Store API: PerfLocaleWooCommerceStoreApi::open()).
			add_action( 'woocommerce_after_checkout_validation', [ \PerfLocale\WooCommerce\SecondCurrencyOrder::class, 'classic' ], 10, 2 );

			if ( isset( $_GET['perflocale_second_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only; confirm() checks the nonce.
				add_action( 'template_redirect', [ \PerfLocale\WooCommerce\SecondCurrencyOrder::class, 'confirm' ], 5 );
			}
		} elseif ( class_exists( 'WC_Stripe_Order_Handler', false ) ) {
			// Off since: an order PerfLocale priced and Stripe only authorized is still captured in its own currency
			// (in person: open_store_api_cart_window()).
			$capture = [ \PerfLocale\WooCommerce\StripeCapture::class, 'listen' ];
			add_action( 'woocommerce_order_status_processing', $capture, PHP_INT_MIN, 0 );
			add_action( 'woocommerce_order_status_completed', $capture, PHP_INT_MIN, 0 );
		}

		// Whatever the setting says now: an order that recorded a rate holds its cost of goods at that rate.
		add_filter( 'woocommerce_calculated_order_item_cogs_value', [ \PerfLocale\WooCommerce\OrderLineRate::class, 'cost' ], 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', '\PerfLocale\WooCommerce\OrderLineRate::cost_in_new_currency' );

		// Store API draft sync; with per-language currency off only a draft saved in another currency rebuilds. Only that read loads the class.
		add_filter( 'woocommerce_order_get__coupons_hash', [ \PerfLocale\WooCommerce\DraftCouponCurrency::class, $per_lang ? 'hash' : 'currency_hash' ], 10, 2 );

		// Always hooked for the cron event and settings saves; wc_exchange_rate_auto controls scheduling.
		\PerfLocale\WooCommerce\WcLazyHooks::rates_hooks( $settings );

		// String translation - payment gateway titles, shipping labels.
		$strings = new \PerfLocale\WooCommerce\WcStringTranslation(
			$plugin->get( 'router' ),
			$plugin->get( 'cache' )
		);
		$strings->register_hooks();

		// ---- Attribute label auto-registration ----

		// WC attribute labels never pass through __(): register them as strings for the Strings page.
		add_action( 'woocommerce_attribute_added', [ $this, 'register_attribute_label_string' ], 10, 2 );
		add_action( 'woocommerce_attribute_updated', [ $this, 'register_attribute_label_string' ], 10, 2 );

		// The product archive's address is the stored Shop page's in every request; its link stays the translated page's.
		add_filter( 'post_type_archive_link', [ \PerfLocale\WooCommerce\ShopPage::class, 'link' ], 5, 2 );

		// Before WC_Query (priority 10): a translated Shop page is the product archive too where WC_Query leaves it a page.
		add_action( 'pre_get_posts', [ $this, 'show_shop_page_products' ], 9 );

		// WC_Query (priority 10) turns a shop front page or translated shop page into a product archive
		// after PerfLocale (priority 5) exempted it as a page: stamp it at 20, only where unstamped.
		// See docs-ai/11-code-rationale.md, "PerfLocaleWooCommerce: shop front page".
		add_action( 'pre_get_posts', [ $this, 'rescope_front_page_shop' ], 20 );

		// BlocksWpQuery caches product-grid results for 30 days under a hash of the query vars taken
		// before pre_get_posts: add a language var at parse_query, as WooCommerce documents. Only for
		// BlocksWpQuery: core's own WP_Query cache key already includes the SQL.
		add_action( 'parse_query', [ $this, 'separate_block_query_cache_by_language' ] );

		// WooCommerce's other caches shared by all languages; LanguageCacheKeys loads when one of these fires.
		$keys = \PerfLocale\Cache\LanguageCacheKeys::class;
		add_filter( 'woocommerce_shortcode_products_query', [ $keys, 'key_args' ], 100 );
		add_filter( 'woocommerce_rest_api_cache_key_info', [ $keys, 'key_args' ] );
		add_filter( 'query_loop_block_query_vars', [ $keys, 'key_product_query' ], 100 );
		add_filter( 'woocommerce_pre_product_filter_data', [ $keys, 'share_term_map' ], 10, 4 );

		// In a persistent object cache only. No key for the shop's categories: core's term query cache serves them per language.
		if ( wp_using_ext_object_cache() ) {
			add_filter( 'woocommerce_get_product_subcategories_cache_key', '__return_empty_string' );
			add_filter( 'woocommerce_cached_widget_id', [ $keys, 'key_widget' ] );
		}

		// "Verified owner" reviews: a purchase counts for every translation of the product.
		add_filter( 'woocommerce_pre_customer_bought_product', [ \PerfLocale\WooCommerce\VerifiedOwner::class, 'bought' ], 20, 4 );

		// Priority 15: product_type is an internal taxonomy no copy carries; set it before the variation
		// clone (20) loads the product with wc_get_product().
		add_action( 'perflocale/translation/created', [ $this, 'mirror_product_type' ], 15, 4 );

		// Clone variations onto a new product translation; priority 20, after the meta and type copy.
		add_action( 'perflocale/translation/created', [ $this, 'clone_product_variations' ], 20, 4 );

		// Lookup-table row for a non-variable translation. Priority 25: after mirror_product_type() (15),
		// whose recorded type picks the data store, and the variation clone (20).
		add_action( 'perflocale/translation/created', [ $this, 'refresh_copy_lookup_row' ], 25, 2 );

		// Product MT also translates variation descriptions and local attribute options.
		if ( $settings->mt_enabled() ) {
			add_action( 'perflocale/machine_translation/after', [ $this, 'translate_variation_texts' ], 10, 7 );
			// Estimates and a run's character limit count those texts too.
			add_action( 'perflocale/mt/estimate_extra_chars', [ $this, 'estimate_extra_chars' ], 10, 2 );
		}

		// Register WC non-gettext strings (attribute labels, email texts) on "Scan for Strings".
		add_action( 'perflocale/strings/after_scan', [ $this, 'sync_attribute_labels' ] );
		add_action( 'perflocale/strings/after_scan', [ $this, 'sync_email_strings' ] );

		// Re-register email strings when WC email settings are saved.
		add_action( 'woocommerce_settings_saved', [ $this, 'sync_email_strings' ] );

		// Other email-setting writes (WC_Email::update_option(), REST, the block email editor, code,
		// WP-CLI) skip woocommerce_settings_saved; core fires these two for every caller.
		add_action( 'added_option', [ $this, 'register_email_strings_on_add' ], 10, 2 );
		add_action( 'updated_option', [ $this, 'register_email_strings_on_update' ], 10, 3 );

		// ---- Cart fragment invalidation ----

		// WC keeps cart totals in the session: recalculate when they were priced with another key, once the language is final;
		// wc-ajax before WooCommerce dispatches it at template_redirect 0, front-end admin-ajax before its handler.
		add_action( 'template_redirect', [ $this, 'recalculate_cart_on_language_change' ] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only.
		if ( ! empty( $_GET['wc-ajax'] ) || wp_doing_ajax() ) {
			add_action( empty( $_GET['wc-ajax'] ) ? 'admin_init' : 'wp', [ $this, 'recalculate_cart_for_ajax' ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only.
		}

		// Totals recalculated with another key unsettle the cart (only a re-price settles it).
		add_action( 'woocommerce_after_calculate_totals', [ $this, 'unsettle_cart_language' ] );

		// The cart's hash and the order found by it; the class loads when WooCommerce fires one, never on a page without a cart.
		add_filter( 'woocommerce_cart_hash', [ \PerfLocale\WooCommerce\CartOrder::class, 'add_currency_to_cart_hash' ] );
		add_filter( 'woocommerce_order_get_cart_hash', [ \PerfLocale\WooCommerce\CartOrder::class, 'read_old_cart_hash' ], 10, 2 );
		add_action( 'woocommerce_set_cart_cookies', [ \PerfLocale\WooCommerce\CartOrder::class, 'expire_browser_cart' ], 20 );

		// Make the sessionStorage keys for cart fragments language-specific.
		add_filter( 'woocommerce_cart_fragment_name', [ $this, 'add_language_to_fragment_key' ] );
		add_filter( 'woocommerce_cart_hash_key', [ $this, 'add_language_to_fragment_key' ] );

		// Language in the wc-ajax URL: unprefixed, the fragment refresh falls back to the cookie language.
		add_filter( 'woocommerce_ajax_get_endpoint', [ $this, 'add_language_to_ajax_url' ], 10, 2 );

		// ---- Variation attribute translation ----

		// Frontend-only hooks (product pages, not AJAX).
		if ( ! is_admin() ) {
			// After WooCommerce's block filter (10): a fallback view's form posts to the page's language (L-8562).
			add_filter( 'woocommerce_add_to_cart_form_action', [ $this, 'localize_form_action' ], 20 );

			// Return the product's original attribute terms while the dropdown renders; names are
			// translated by a separate filter.
			add_filter( 'woocommerce_dropdown_variation_attribute_options_args', [ $this, 'suspend_term_filter_for_dropdown' ], 5 );
			add_filter( 'woocommerce_dropdown_variation_attribute_options_html', [ $this, 'restore_term_filter_after_dropdown' ], 999, 2 );

			// Translate attribute term names in variation dropdowns.
			add_filter( 'woocommerce_variation_option_name', [ $this, 'translate_variation_option_name' ], 10, 4 );
		}

		// Also on WC AJAX (admin-ajax, where is_admin() is true), or mini-cart fragments stay untranslated.
		if ( ! is_admin() || wp_doing_ajax() ) {
			// wc_attribute_label() returns the raw DB value without __(): translate via String Translation.
			add_filter( 'woocommerce_attribute_label', [ $this, 'translate_attribute_label' ], 5, 3 );

			// Variation names are translated where shown, never via woocommerce_product_variation_title:
			// the variation data store writes that filter's result to post_title, so each read would write.

			// Name order lines in the checkout language.
			add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'name_order_line_in_checkout_language' ], 10, 4 );

			// Translate variation names displayed in cart, mini-cart, and checkout.
			add_filter( 'woocommerce_cart_item_name', [ $this, 'translate_cart_item_name' ], 10, 3 );

			// Translate variation names in order items (order confirmation, emails).
			add_filter( 'woocommerce_order_item_name', [ $this, 'translate_order_item_name' ], 10, 2 );

			// Translate variation attribute values below the product name in cart and checkout.
			add_filter( 'woocommerce_get_item_data', [ $this, 'translate_cart_item_data' ], 10, 2 );

			// Translate attribute values in order item meta, before WooCommerce builds the HTML.
			add_filter( 'woocommerce_order_item_display_meta_value', [ $this, 'translate_order_item_meta_value' ], 10, 2 );
		}

		// Hide attribute rows whose value, in any language, is already in the line name. Every context:
		// admin screens and admin-sent emails show the stored name too.
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ $this, 'hide_attribute_meta_in_item_name' ], 10, 2 );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_fields(): array {
		return self::admin()::settings_fields();
	}

	/**
	 * Re-price the cart on a page view whose URL named its language (not a feed, embed, robots, favicon, trackback, 404 or
	 * sitemap): a cookie-only or asset request racing a checkout made WooCommerce refuse the checkout's changed session.
	 *
	 * @return void
	 */
	public function recalculate_cart_on_language_change(): void {
		if ( ! \PerfLocale\Router\LanguageRouter::url_named() || is_feed() || is_embed() || is_robots() || is_favicon()
			|| is_trackback() || is_404() || get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ) {
			return;
		}

		$this->reprice_if_stale();
	}

	/**
	 * The re-price on wc-ajax and front-end admin-ajax (cold class).
	 *
	 * @return void
	 */
	public function recalculate_cart_for_ajax(): void {
		require_once __DIR__ . '/PerfLocaleWooCommerceCartAjax.php';
		PerfLocaleWooCommerceCartAjax::reprice( $this );
	}

	/**
	 * Recalculate the session cart when its saved totals were priced with another key (language, rate, decimals).
	 *
	 * The marker after the totals: their observer clears a marker of another key. HEAD shows no prices. Without a language
	 * (a failed read) the currency is the store's: totals saved in another one are recalculated and left unsettled. So is a
	 * calculation in which a coupon's lists could not be read.
	 *
	 * @return void
	 */
	public function reprice_if_stale(): void {
		$cart = 'HEAD' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! function_exists( 'WC' ) ? null : WC()->cart; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'is_empty' ) || ! WC()->session || $cart->is_empty() ) {
			return;
		}

		$key  = $this->marker_key();
		$held = WC()->session->get( 'perflocale_cart_lang' );

		if ( $held !== $key && ( '' !== $key || ( null !== $this->currency && ! empty( $held ) ) ) ) {
			WC()->cart->calculate_totals();
			require_once __DIR__ . '/PerfLocaleWooCommerceCartTotals.php';
			PerfLocaleWooCommerceCartTotals::settle( $key );
		}
	}

	/**
	 * The cart marker: the language, or MultiCurrency::pricing_key() when per-language currency is on.
	 *
	 * @internal
	 * @return string '' while no language is decided.
	 */
	public function marker_key(): string {
		$plugin = \PerfLocale\Plugin::get_instance();
		$slug   = $plugin->has( 'router' ) ? \PerfLocale\Util\Scalar::str( $plugin->get( 'router' )->get_current_slug() ) : '';

		return '' === $slug || null === $this->currency ? $slug : $this->currency->pricing_key();
	}

	/**
	 * Totals recalculated: clear a marker of another key (cold class; WooCommerce calculates only on cart writes and views).
	 *
	 * @param mixed $cart The cart whose totals were calculated.
	 * @return void
	 */
	public function unsettle_cart_language( mixed $cart = null ): void {
		require_once __DIR__ . '/PerfLocaleWooCommerceCartTotals.php';
		PerfLocaleWooCommerceCartTotals::unsettle( $this, $cart );
	}

	/**
	 * Include the language prefix in WC AJAX endpoint URLs, the hidden default's too.
	 *
	 * Unprefixed, the router falls back to the cookie, which may name another language.
	 *
	 * @param string $url AJAX endpoint URL.
	 * @param string $request Endpoint name (e.g., 'get_refreshed_fragments').
	 * @return string Language-prefixed URL.
	 */
	public function add_language_to_ajax_url( string $url, string $request ): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) || ! $plugin->has( 'settings' ) ) {
			return $url;
		}

		$router   = $plugin->get( 'router' );
		$settings = $plugin->get( 'settings' );

		// Subdirectory mode only: subdomain and domain modes carry the language in the host, and query
		// mode appends ?lang= in UrlConverter::add_lang_to_wc_ajax_endpoint().
		if ( $settings->get_url_mode() !== 'subdirectory' ) {
			return $url;
		}

		$current = $router->get_current_language();

		if ( ! $current ) {
			return $url;
		}

		$prefix = $settings->get_url_prefix( $current );

		// Payment services send the buyer back to these (PayPal Payments, Stripe): never to a folder the shop hides.
		if ( '' === $prefix || ( in_array( $request, [ 'ppc-return-url', 'ppc-free-trial-vault-return', 'wc_stripe_verify_intent' ], true ) && ! \PerfLocale\Router\PaymentAddress::names_language() ) ) {
			return $url;
		}

		// Add the language prefix to the AJAX URL path.
		// e.g., "/?wc-ajax=get_refreshed_fragments" → "/fr/?wc-ajax=get_refreshed_fragments"
		$parsed = wp_parse_url( $url );
		$path   = $parsed['path'] ?? '/';

		// The prefix goes after the install's home path ('/shop/', an MU subsite's '/blog2/'): placed before it, the
		// cart-fragment request 404s.
		$home_path = \PerfLocale\Router\LanguageRouter::home_path();

		if ( $home_path !== '' && str_starts_with( $path, $home_path . '/' ) ) {
			$remainder = substr( $path, strlen( $home_path ) );

			// Only add if not already prefixed.
			if ( ! str_starts_with( $remainder, '/' . $prefix . '/' ) && ! str_starts_with( $remainder, '/' . $prefix . '?' ) ) {
				$path = $home_path . '/' . $prefix . $remainder;
			}
		} elseif ( ! str_starts_with( $path, '/' . $prefix . '/' ) && ! str_starts_with( $path, '/' . $prefix . '?' ) ) {
			$path = '/' . $prefix . $path;
		}

		return $path . ( empty( $parsed['query'] ) ? '' : '?' . $parsed['query'] );
	}

	/**
	 * Add-to-cart form action on a single product page (cold class, loaded on first use).
	 *
	 * @param mixed $action Form action URL.
	 * @return mixed
	 */
	public function localize_form_action( mixed $action ): mixed {
		require_once __DIR__ . '/PerfLocaleWooCommerceFormAction.php';

		return PerfLocaleWooCommerceFormAction::action( $action );
	}

	/**
	 * Make WC cart fragment sessionStorage keys language-specific.
	 *
	 * @param string $key Fragment storage key.
	 * @return string Language-specific key.
	 */
	public function add_language_to_fragment_key( string $key ): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return $key;
		}

		$slug = $plugin->get( 'router' )->get_current_slug();

		if ( $slug !== '' ) {
			$key .= '_' . $slug;
		}

		return $key;
	}

	/**
	 * Render the per-product sync opt-out checkbox on the product data Advanced tab.
	 *
	 * @return void
	 */
	public function render_sync_optout_field(): void {
		self::admin()::render_sync_optout_field();
	}

	/**
	 * Persist the sync opt-out checkbox from the product edit screen.
	 *
	 * @param int $product_id Saved product ID.
	 * @return void
	 */
	public function save_sync_optout_field( int $product_id ): void {
		self::admin()::save_sync_optout_field( $product_id );
	}

	/**
	 * Allow duplicate SKUs for products that are translation siblings.
	 *
	 * @param bool|mixed $sku_found Whether a duplicate SKU was found.
	 * @param int        $product_id Current product ID.
	 * @param string     $sku The SKU being checked.
	 * @return bool|mixed False for a translation sibling; otherwise WC's value, unchanged.
	 */
	public function allow_translation_duplicate_sku( $sku_found, int $product_id, string $sku ) {
		// Untyped: WC_Data_Store::__call() gives null for a store without is_existing_sku(). Return
		// the value unchanged, never coerced. See docs-ai/04-do-not-fix.md, C1.
		if ( ! $sku_found || $sku === '' ) {
			return $sku_found;
		}

		// Allow the shared SKU only when EVERY other holder is a translation
		// sibling; a genuine third-party duplicate keeps WC's rejection.
		return $this->products()->siblings_own_all_holders( 'sku', $sku, $product_id ) ? false : $sku_found;
	}

	/**
	 * Allow a shared GTIN/UPC/EAN (`_global_unique_id`, WC 9.1+) across translation siblings.
	 *
	 * @param bool|mixed $found            Whether a duplicate global unique ID was found.
	 * @param int        $product_id       Current product ID.
	 * @param string     $global_unique_id The value being checked.
	 * @return bool|mixed False if every other holder is a sibling; otherwise WC's value, unchanged.
	 */
	public function allow_translation_duplicate_global_unique_id( $found, int $product_id, string $global_unique_id ) {
		// Untyped: WC core filters an undefined variable (null) when the data store lacks
		// is_existing_global_unique_id(). Return the value unchanged, never coerced.
		if ( ! $found || $global_unique_id === '' ) {
			return $found;
		}

		return $this->products()->siblings_own_all_holders( 'global_unique_id', $global_unique_id, $product_id ) ? false : $found;
	}

	/**
	 * Swap each product ID for its current-language sibling; untranslated products pass through.
	 *
	 * @param mixed $ids Saved product IDs.
	 * @return array<int, int>
	 */
	public function map_related_ids_to_language( $ids ) {
		$ids = array_map( 'intval', (array) $ids );

		if ( $ids === [] || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $ids;
		}

		$current_slug = \PerfLocale\Plugin::get_instance()->get( 'router' )->get_current_slug();

		if ( $current_slug === '' ) {
			return $ids;
		}

		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository(
			\PerfLocale\Plugin::get_instance()->get( 'cache' )
		);

		// One read for all links, one for all translations; WooCommerce loads the products after this filter.
		$repo->prime_translations( \PerfLocale\Enum\ObjectType::Post, $ids );
		$siblings = [];

		foreach ( $ids as $i => $id ) {
			if ( $id <= 0 ) {
				continue;
			}

			foreach ( (array) $repo->get_translations( $id, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
				if ( isset( $link->language_slug ) && $link->language_slug === $current_slug ) {
					$siblings[ $i ] = (int) $link->object_id;
					break;
				}
			}
		}

		if ( $siblings !== [] ) {
			_prime_post_caches( $siblings, false, false );
		}

		foreach ( $siblings as $i => $sibling ) {
			if ( $sibling > 0 && get_post_status( $sibling ) === 'publish' ) {
				$ids[ $i ] = $sibling;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Expand a coupon's product-ID restriction list with each product's translation siblings.
	 *
	 * @param mixed $ids    Saved product IDs.
	 * @param mixed $coupon WC_Coupon.
	 * @return array<int, int>
	 */
	public function expand_coupon_product_ids( $ids, $coupon = null ) {
		return $this->expand_ids_with_siblings( (array) $ids, \PerfLocale\Enum\ObjectType::Post, $coupon, 'woocommerce_coupon_get_excluded_product_ids' === current_filter() );
	}

	/**
	 * Expand a coupon's category-ID restriction list with each term's translation siblings.
	 *
	 * @param mixed $ids    Saved term IDs.
	 * @param mixed $coupon WC_Coupon.
	 * @return array<int, int>
	 */
	public function expand_coupon_term_ids( $ids, $coupon = null ) {
		return $this->expand_ids_with_siblings( (array) $ids, \PerfLocale\Enum\ObjectType::Term, $coupon );
	}

	/**
	 * Merge each ID's translation-group siblings into the list.
	 *
	 * Never on admin screens: a list expanded on the coupon screen would persist on the next save.
	 *
	 * @param array<int, mixed>          $ids     Saved object IDs.
	 * @param \PerfLocale\Enum\ObjectType $type    Post or Term.
	 * @param mixed                      $coupon  WC_Coupon, refused when a list cannot be read.
	 * @param bool                       $exclude Whether this is an exclusion list.
	 * @return array<int, int>
	 */
	private function expand_ids_with_siblings( array $ids, \PerfLocale\Enum\ObjectType $type, $coupon, bool $exclude = false ): array {
		if ( $ids === [] || ( is_admin() && ! wp_doing_ajax() ) ) {
			return array_map( 'intval', $ids );
		}

		if ( ! class_exists( 'PerfLocaleWooCommerceCoupons', false ) ) {
			require_once __DIR__ . '/PerfLocaleWooCommerceCoupons.php';
		}

		return \PerfLocaleWooCommerceCoupons::expand( $ids, $type, $coupon, $exclude );
	}

	/**
	 * Translate a WooCommerce attribute label via PerfLocale's String Translation.
	 *
	 * @param string           $label Attribute label (e.g. "Color").
	 * @param string           $name Attribute taxonomy name (e.g. "pa_color").
	 * @param \WC_Product|null $product Product object or null.
	 * @return string Translated label or original.
	 */
	public function translate_attribute_label( string $label, string $name, $product ): string {
		if ( $label === '' ) {
			return $label;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		// The default language serves the raw label: skip the lookups.
		if ( $plugin->has( 'router' ) ) {
			$router  = $plugin->get( 'router' );
			$default = $router->get_default_language();

			if ( $default && $router->get_current_slug() === $default->slug ) {
				return $label;
			}
		}

		// Try both string translation services (DB mode and file mode).
		$services = [ 'string_translation', 'translation_file_loader' ];

		foreach ( $services as $service_id ) {
			if ( ! $plugin->has( $service_id ) ) {
				continue;
			}

			$st = $plugin->get( $service_id );

			if ( ! method_exists( $st, 'get_translation' ) ) {
				continue;
			}

			// Per-attribute context first, as the writers register it; see attribute_label_context().
			$translated = $st->get_translation(
				$label,
				'woocommerce',
				$this->attribute_label_context( $name )
			);

			if ( $translated !== null ) {
				return $translated;
			}

			// Shared 'attribute_label' context, still read for a row stored under it (at most one per store).
			$translated = $st->get_translation( $label, 'woocommerce', 'attribute_label' );

			if ( $translated !== null ) {
				return $translated;
			}

			// Fallback: try without context (in case registered without context).
			$translated = $st->get_translation( $label, 'woocommerce', '' );

			if ( $translated !== null ) {
				return $translated;
			}
		}

		return $label;
	}

	/**
	 * Register a WC attribute label as a string when the attribute is created or updated.
	 *
	 * @param int                  $id Attribute ID.
	 * @param array<string, mixed> $data Attribute data.
	 * @return void
	 */
	public function register_attribute_label_string( int $id, array $data ): void {
		self::admin()::register_attribute_label_string( $id, $data );
	}

	/**
	 * Build the per-attribute translation context for an attribute label.
	 *
	 * Must be unique per attribute: register_setting_string() treats rows sharing a (domain, context)
	 * as revisions of one setting and deletes the others. The name is normalised so `color`
	 * (writers) and `pa_color` (the label filter) agree.
	 *
	 * @param string $name Attribute name, with or without the `pa_` prefix.
	 * @internal
	 *
	 * @return string Context string; the shared context only for an unknown name.
	 */
	public static function attribute_label_context( string $name ): string {
		if ( $name === '' ) {
			return 'attribute_label';
		}

		$slug = function_exists( 'wc_attribute_taxonomy_slug' )
			? wc_attribute_taxonomy_slug( $name )
			: preg_replace( '/^pa_/', '', $name );

		return 'attribute_label_' . (string) $slug;
	}

	/**
	 * Register all existing WC attribute labels as strings, on "Scan for Strings".
	 *
	 * @return void
	 */
	public function sync_attribute_labels(): void {
		self::admin()::sync_attribute_labels();
	}

	/**
	 * Register WC email subjects, headings and additional content as strings.
	 *
	 * @return void
	 */
	public function sync_email_strings(): void {
		self::admin()::sync_email_strings();
	}

	/**
	 * Register the email strings of a created WC email settings option (added_option).
	 *
	 * @param mixed $option Option name.
	 * @param mixed $value  Stored value.
	 * @return void
	 */
	public function register_email_strings_on_add( $option, $value = null ): void {
		if ( self::email_settings_write( $option, $value ) ) {
			self::admin()::register_changed_email_strings( $option, null, $value );
		}
	}

	/**
	 * Register the email strings of an updated WC email settings option (updated_option).
	 *
	 * @param mixed $option    Option name.
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     Stored value.
	 * @return void
	 */
	public function register_email_strings_on_update( $option, $old_value = null, $value = null ): void {
		if ( self::email_settings_write( $option, $value ) ) {
			self::admin()::register_changed_email_strings( $option, $old_value, $value );
		}
	}

	/**
	 * Point a variation row at its parent product's editor.
	 *
	 * @param string $url       URL resolved so far ('' when core could not).
	 * @param int    $post_id   Object being linked.
	 * @param string $post_type Its post type.
	 * @return string
	 */
	public function edit_link( string $url, int $post_id, string $post_type ): string {
		return self::admin()::edit_link( $url, $post_id, $post_type );
	}

	/**
	 * Restore the front-end link for a product variation.
	 *
	 * @param string   $url  URL resolved so far ('' when the type is not viewable).
	 * @param \WP_Post $post Object being linked.
	 * @return string
	 */
	public function view_link( string $url, \WP_Post $post ): string {
		return self::admin()::view_link( $url, $post );
	}

	/**
	 * Add WooCommerce post types to the translatable list.
	 *
	 * @param array<int, string> $post_types Existing post types.
	 * @return array<int, string>
	 */
	public function add_post_types( array $post_types ): array {
		$post_types[] = 'product';
		$post_types[] = 'product_variation';

		return array_unique( $post_types );
	}

	/**
	 * Add WooCommerce taxonomies, every registered pa_* attribute included, to the translatable list.
	 *
	 * @param array<int, string> $taxonomies Existing taxonomies.
	 * @return array<int, string>
	 */
	public function add_taxonomies( array $taxonomies ): array {
		$taxonomies[] = 'product_cat';
		$taxonomies[] = 'product_tag';

		// No taxonomy_exists() check: this runs at init 0, before WooCommerce registers pa_* at init 5.
		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( wc_get_attribute_taxonomies() as $attr ) {
				$taxonomies[] = wc_attribute_taxonomy_name( $attr->attribute_name );
			}
		}

		return array_unique( $taxonomies );
	}

	/**
	 * Add WooCommerce meta keys to the translatable list.
	 *
	 * @param array<int, string> $keys Existing translatable meta keys.
	 * @param string             $post_type Post type being registered.
	 * @return array<int, string>
	 */
	public function add_meta_keys( array $keys, string $post_type ): array {
		if ( $post_type === 'product' ) {
			$keys[] = '_purchase_note';
			$keys[] = '_button_text';
		}

		if ( $post_type === 'product_variation' ) {
			$keys[] = '_variation_description';
		}

		return $keys;
	}

	/**
	 * Filter a WC page option to return the translated page ID.
	 *
	 * WooCommerce's is_cart() and is_checkout() compare the current page with this option.
	 *
	 * @param mixed $page_id The original page ID from the option.
	 * @return mixed The translated page ID in the option's own type, or the original if no translation exists.
	 */
	public function filter_wc_page_id( mixed $page_id ): mixed {
		// Per-page-ID recursion guard: two WC page options can resolve in one call stack.
		static $resolving = [];
		// Blog-keyed: the one-shot WC-page prime flag must not carry across a
		// mid-request switch_to_blog() (each blog has its own WC pages).
		static $primed_by_blog = [];
		$primed_blog           = is_multisite() ? get_current_blog_id() : 0;
		$primed                = ! empty( $primed_by_blog[ $primed_blog ] );

		$page_id_int = (int) $page_id;
		$front       = $page_id_int > 0 ? self::endpoint_front_page() : false;
		$front_id    = \PerfLocale\Util\Scalar::int( $front );

		if ( $front && $front_id === $page_id_int ) {
			return $front;
		}

		if ( $page_id_int <= 0 || ( is_admin() && ! $front ) ) {
			return $page_id;
		}

		if ( isset( $resolving[ $page_id_int ] ) ) {
			return $page_id;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return $page_id;
		}

		$language_id = $plugin->router()->get_current_language_id();

		if ( $language_id === 0 && ! $front ) {
			return $page_id;
		}

		// First call per request and blog: batch-prime every WC page's translation links in one query.
		if ( ! $primed && $language_id !== 0 ) {
			$primed_by_blog[ $primed_blog ] = true;
			$this->prime_wc_page_translations( $plugin );
		}

		// WooCommerce registers the product archive at the Shop page's address and builds the rules of its child pages. Any
		// request can write the site's rules, so they come from the stored page in every language.
		if ( 'option_woocommerce_shop_page_id' === current_filter() && ( did_action( 'woocommerce_register_post_type' ) > did_action( 'woocommerce_after_register_post_type' ) || doing_filter( 'rewrite_rules_array' ) ) ) {
			return $page_id;
		}

		$resolving[ $page_id_int ] = true;

		try {
			/** @var \PerfLocale\Database\Repository\TranslationGroupRepository $groups_repo Container singleton: WC resolves these options many times per request. */
			$groups_repo = $plugin->get( 'group_repo' );

			// A default-language change moves the front page to a translation: it is still this page.
			if ( $front && in_array( $front_id, array_map( \PerfLocale\Util\Scalar::int( ... ), array_column( $groups_repo->get_translations( $page_id_int, \PerfLocale\Enum\ObjectType::Post ), 'object_id' ) ), true ) ) {
				return $front;
			}

			if ( $language_id === 0 || is_admin() ) {
				return $page_id;
			}

			$translated_id = $groups_repo->get_translation_in_language(
				$page_id_int,
				\PerfLocale\Enum\ObjectType::Post,
				$language_id
			);

			// Only a PUBLISHED translation may stand in: Generate Missing Translations creates drafts, and
			// a draft cart page breaks the whole funnel. The status read is a cache hit, primed above.
			if ( ! $translated_id || $translated_id === $page_id_int || get_post_status( $translated_id ) !== 'publish' ) {
				return $page_id;
			}

			// WooCommerce compares some of these options strictly.
			return is_string( $page_id ) ? (string) $translated_id : $translated_id;
		} finally {
			unset( $resolving[ $page_id_int ] );
		}
	}

	/**
	 * The front page while WooCommerce compares its checkout and account pages with it, strictly, to register their
	 * endpoints on init: the answer must be the same in every request, as any of them can write the rules.
	 *
	 * @return mixed page_on_front as stored; false for any other reader.
	 */
	private static function endpoint_front_page(): mixed {
		// A site's filter on page_on_front may read a WooCommerce page itself.
		static $reading = false;

		if ( $reading || ! doing_action( 'init' ) || ! in_array( current_filter(), [ 'option_woocommerce_checkout_page_id', 'option_woocommerce_myaccount_page_id' ], true ) ) {
			return false;
		}

		$reading = true;

		try {
			return get_option( 'page_on_front' );
		} finally {
			$reading = false;
		}
	}

	/**
	 * Batch-prime translation caches for every known WooCommerce page, once per request.
	 *
	 * Ids come from read_stored_option_values(): get_option() would re-enter filter_wc_page_id().
	 *
	 * @param \PerfLocale\Plugin $plugin Plugin container.
	 * @return void
	 */
	private function prime_wc_page_translations( \PerfLocale\Plugin $plugin ): void {
		$option_names = [
			'woocommerce_cart_page_id',
			'woocommerce_checkout_page_id',
			'woocommerce_myaccount_page_id',
			'woocommerce_shop_page_id',
			'woocommerce_terms_page_id',
		];

		$stored = $this->read_stored_option_values( $option_names );
		$ids    = [];

		foreach ( $option_names as $option_name ) {
			$id = isset( $stored[ $option_name ] ) && is_scalar( $stored[ $option_name ] ) ? (int) $stored[ $option_name ] : 0;

			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		if ( $ids === [] ) {
			return;
		}

		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $plugin->get( 'cache' ) );
		$repo->prime_translations( \PerfLocale\Enum\ObjectType::Post, $ids );

		// Prime the translations' post rows too: filter_wc_page_id() reads each one's post_status.
		$language_id = $plugin->has( 'router' ) ? $plugin->get( 'router' )->get_current_language_id() : 0;

		if ( $language_id === 0 ) {
			return;
		}

		// The stored Shop page too: its address is the product archive's.
		$translated_ids = array_intersect( $ids, [ \PerfLocale\Util\Scalar::int( $stored['woocommerce_shop_page_id'] ?? 0 ) ] );

		foreach ( $ids as $source_id ) {
			$translated = $repo->get_translation_in_language(
				$source_id,
				\PerfLocale\Enum\ObjectType::Post,
				$language_id
			);

			if ( $translated ) {
				$translated_ids[] = (int) $translated;
			}
		}

		if ( $translated_ids !== [] ) {
			// Statuses only - no meta, no terms.
			_prime_post_caches( $translated_ids, false, false );
		}
	}

	/**
	 * Stored values of the given options, read without any option_* filter.
	 *
	 * Never get_option(): its filter runs filter_wc_page_id(), which returns TRANSLATED ids. Autoloaded names (all five on
	 * a current WooCommerce) and names in notoptions are never fetched. One direct SELECT for the rest while installing
	 * or when options_multiget_is_batched() is false. See docs-ai/04-do-not-fix.md, 2.29.
	 *
	 * @param string[] $option_names Option names.
	 * @return array<string, mixed> Option name => stored value, for the names found.
	 */
	private function read_stored_option_values( array $option_names ): array {
		$values  = [];
		$pending = $option_names;

		// Not while installing: a multisite's alloptions are an uncached read of the whole table then.
		if ( ! wp_installing() ) {
			$alloptions = wp_load_alloptions();
			$pending    = [];

			foreach ( $option_names as $option_name ) {
				if ( isset( $alloptions[ $option_name ] ) ) {
					$values[ $option_name ] = $alloptions[ $option_name ];
				} else {
					$pending[] = $option_name;
				}
			}

			$notoptions = $pending === [] ? null : wp_cache_get( 'notoptions', 'options' );

			if ( is_array( $notoptions ) ) {
				$pending = array_values( array_diff( $pending, array_keys( $notoptions ) ) );
			}
		}

		if ( $pending === [] ) {
			return $values;
		}

		if ( wp_installing() || ! $this->options_multiget_is_batched() ) {
			global $wpdb;

			$placeholders = implode( ',', array_fill( 0, count( $pending ), '%s' ) );

			// $placeholders is a %s list sized to $pending; $wpdb->options is core-owned.
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
					...$pending
				),
				OBJECT_K
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( (array) $rows as $option_name => $row ) {
				$values[ (string) $option_name ] = $row->option_value;
			}

			return $values;
		}

		wp_prime_option_caches( $pending );

		foreach ( wp_cache_get_multiple( $pending, 'options' ) as $option_name => $value ) {
			if ( false !== $value ) {
				$values[ (string) $option_name ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Whether a wp_cache_get_multiple() call costs at most one round trip.
	 *
	 * True for the in-request cache and Redis Object Cache 2.x (redis_instance() and get_multiple()).
	 * Not wp_cache_supports(): LiteSpeed's get_multiple() loops; nor redis_instance() alone: Hummingbird
	 * and Redis Object Cache before 2.0 lack get_multiple(). See docs-ai/04-do-not-fix.md, 2.29.
	 *
	 * @return bool
	 */
	private function options_multiget_is_batched(): bool {
		global $wp_object_cache;

		if ( ! wp_using_ext_object_cache() ) {
			return true;
		}

		return is_object( $wp_object_cache )
			&& method_exists( $wp_object_cache, 'redis_instance' )
			&& method_exists( $wp_object_cache, 'get_multiple' );
	}

	/**
	 * Translate a WooCommerce URL to include the current language prefix.
	 *
	 * Anything but a non-empty string goes back untouched, type included: has_cart_page() is
	 * `wc_get_page_permalink( 'cart', -1 ) !== -1`, so a cast invents a cart page.
	 * See docs-ai/04-do-not-fix.md, C1 and C2.
	 *
	 * @param mixed $url URL to translate.
	 * @return mixed Language-prefixed URL, or $url untouched.
	 */
	public function translate_wc_url( mixed $url ): mixed {
		if ( ! is_string( $url ) || $url === '' ) {
			return $url;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return $url;
		}

		$slug = $plugin->get( 'router' )->get_current_slug();

		if ( $slug === '' ) {
			return $url;
		}

		return $plugin->get( 'url_converter' )->convert( $url, $slug );
	}

	/**
	 * Force the current language onto WooCommerce page links built with get_permalink().
	 *
	 * The Mini-Cart buttons and the checkout terms link skip wc_get_page_permalink(), and UrlConverter
	 * keeps an untranslated page in its own language for SEO. Only untranslated WC funnel pages change.
	 * See docs-ai/11-code-rationale.md, "PerfLocaleWooCommerce: shop page links".
	 *
	 * @param mixed $link    Page permalink, already filtered by UrlConverter.
	 * @param mixed $post_id ID of the page the permalink belongs to.
	 * @return mixed Language-prefixed permalink, or $link untouched.
	 */
	public function force_wc_page_language_prefix( mixed $link, mixed $post_id ): mixed {
		// Re-entry guard: this runs inside get_permalink(), and the get_option() reads below are open
		// to plugins that build permalinks.
		static $running = false;

		if ( $running || ! is_string( $link ) || $link === '' ) {
			return $link;
		}

		$page_id = (int) $post_id;

		if ( $page_id <= 0 ) {
			return $link;
		}

		// Never touch the page being rendered: its URL feeds the canonical, og:url and hreflang. Test
		// WP_Post, not get_queried_object_id(): on archives that id is a term or user id that can equal
		// a page id.
		$queried = get_queried_object();

		if ( $queried instanceof \WP_Post && (int) $queried->ID === $page_id ) {
			return $link;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) || ! $plugin->has( 'router' ) ) {
			return $link;
		}

		$router       = $plugin->get( 'router' );
		$current_slug = $router->get_current_slug();
		$language_id  = $router->get_current_language_id();

		if ( $current_slug === '' || $language_id === 0 ) {
			return $link;
		}

		$running = true;

		try {
			$wc_page_ids = self::funnel_page_ids();

			if ( ! isset( $wc_page_ids[ $page_id ] ) ) {
				return $link;
			}

			// Non-null: this page is or has the current language's version, so UrlConverter's link stands.
			$in_current_language = $plugin->get( 'group_repo' )->get_translation_in_language(
				$page_id,
				\PerfLocale\Enum\ObjectType::Post,
				$language_id
			);

			// ...but only a PUBLISHED translation owns a URL: a draft (Generate Missing Translations creates
			// drafts) cannot be visited, so prefix the source.
			if ( $in_current_language !== null && get_post_status( $in_current_language ) === 'publish' ) {
				return $link;
			}

			return $plugin->get( 'url_converter' )->convert( $link, $current_slug );
		} finally {
			$running = false;
		}
	}

	/**
	 * Funnel-page sets by blog id (funnel_page_ids()).
	 *
	 * @var array<int, array<int, bool>>
	 */
	private static array $funnel = [];

	/**
	 * WooCommerce funnel-page IDs for the current language, as an id => true set.
	 *
	 * `shop` is excluded: it is indexable and linked while other pages are queried, so the rendered-page
	 * guard cannot protect its canonical; boot() hooks wc_get_page_permalink( 'shop' ) instead.
	 * Read via get_option(), whose filter maps each page to its translation. Memoized per blog until one of the
	 * four changes; public so UrlLanguageServe reuses the set instead of reading the four options again.
	 *
	 * @return array<int, bool> Page ID set (empty when WooCommerce has no pages configured).
	 */
	public static function funnel_page_ids(): array {
		$blog_id = get_current_blog_id();

		if ( ! isset( self::$funnel[ $blog_id ] ) ) {
			$option_names = [ 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'woocommerce_terms_page_id' ];

			// None of the four autoloads: one multi-get covers the set.
			wp_prime_option_caches( $option_names );
			self::$funnel[ $blog_id ] = [];

			foreach ( $option_names as $option_name ) {
				$id = (int) get_option( $option_name );

				if ( $id > 0 ) {
					self::$funnel[ $blog_id ][ $id ] = true;
				}

				// A page setting changed later in this request drops the sets (one callback per hook, however often added).
				foreach ( [ 'add_option_', 'update_option_', 'delete_option_' ] as $hook ) {
					add_action( $hook . $option_name, [ self::class, 'forget_funnel_pages' ] );
				}
			}
		}

		return self::$funnel[ $blog_id ];
	}

	/**
	 * Drop the funnel-page sets of every blog.
	 *
	 * @internal Hooked by funnel_page_ids().
	 *
	 * @return void
	 */
	public static function forget_funnel_pages(): void {
		self::$funnel = [];
	}

	/**
	 * Whether the current request renders an XML sitemap.
	 *
	 * Also the query-var forms (`?sitemap=`, Rank Math `?sitemap_n=`) served without flushed rewrites.
	 * REQUEST_URI is fixed early, so boot() can gate the page_link filter on it.
	 *
	 * @return bool
	 */
	private function is_sitemap_request(): bool {
		static $is_sitemap = null;

		if ( $is_sitemap === null ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
				: '';
			$is_sitemap  = \PerfLocale\Helper::is_sitemap_uri( $request_uri )
				|| 1 === preg_match( '/[?&]sitemap(?:_n|-stylesheet|-subtype)?=/', $request_uri );
		}

		return $is_sitemap;
	}

	/**
	 * Translate cart item permalink to the current browsing language.
	 *
	 * @param string $permalink Cart item permalink.
	 * @param array  $cart_item Cart item data.
	 * @param string $cart_item_key Cart item key.
	 * @return string Translated permalink.
	 */
	public function translate_cart_item_permalink( string $permalink, array $cart_item, string $cart_item_key ): string {
		if ( $permalink === '' ) {
			return $permalink;
		}

		$product_id = (int) ( $cart_item['product_id'] ?? 0 );

		if ( $product_id <= 0 ) {
			return $permalink;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) || ! $plugin->has( 'router' ) ) {
			return $permalink;
		}

		$current_slug = $plugin->get( 'router' )->get_current_slug();

		if ( $current_slug === '' ) {
			return $permalink;
		}

		// Find the translation of this product in the current language.
		$cache    = $plugin->get( 'cache' );
		$settings = $plugin->get( 'settings' );
		$manager  = new \PerfLocale\Translation\PostTranslationManager( $cache, $settings );

		$translated_id = $manager->get_translation_id( $product_id, $current_slug );

		// Never link a guest to a draft, pending or private sibling (as translated_product_title()); a
		// miss falls through to convert(), like an untranslated product.
		if ( $translated_id && $translated_id !== $product_id && $this->is_publicly_viewable_translation( (int) $translated_id ) ) {
			// Use the translated product's permalink.
			$translated_permalink = get_permalink( $translated_id );

			if ( $translated_permalink ) {
				$query = wp_parse_url( $permalink, PHP_URL_QUERY );

				if ( $query ) {
					require_once __DIR__ . '/PerfLocaleWooCommerceCartLink.php';
					$translated_permalink = \PerfLocaleWooCommerceCartLink::with_choices( $translated_permalink, $query, (int) $translated_id, $current_slug, $this->get_term_manager() );
				}

				return $translated_permalink;
			}
		}

		// No translation - just ensure the URL has the right language prefix.
		return $plugin->get( 'url_converter' )->convert( $permalink, $current_slug );
	}

	/**
	 * Translate WooCommerce account endpoint URLs.
	 *
	 * @param mixed $url Full endpoint URL.
	 * @param mixed $endpoint Endpoint slug (e.g. 'orders', 'downloads').
	 * @param mixed $value Endpoint value or empty string.
	 * @param mixed $permalink Base page permalink.
	 * @return mixed Language-prefixed URL, or $url untouched when it is not a string.
	 */
	public function translate_endpoint_url( mixed $url, mixed $endpoint, mixed $value, mixed $permalink ): mixed {
		return $this->translate_wc_url( $url );
	}

	/**
	 * Remove the term language filter while WC queries the variation dropdown's attribute terms.
	 *
	 * Otherwise TermQueryFilter drops the default-language terms and the dropdown is empty.
	 *
	 * @param array<string, mixed> $args Dropdown arguments.
	 * @return array<string, mixed>
	 */
	public function suspend_term_filter_for_dropdown( array $args ): array {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( $plugin->has( 'term_query_filter' ) ) {
			$filter = $plugin->get( 'term_query_filter' );
			remove_filter( 'terms_clauses', [ $filter, 'filter_terms_by_language' ], 10 );
		}

		return $args;
	}

	/**
	 * Re-add the term language filter after the variation dropdown HTML is rendered.
	 *
	 * @param string               $html Generated dropdown HTML.
	 * @param array<string, mixed> $args Dropdown arguments.
	 * @return string
	 */
	public function restore_term_filter_after_dropdown( string $html, array $args ): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( $plugin->has( 'term_query_filter' ) ) {
			$filter = $plugin->get( 'term_query_filter' );

			if ( ! has_filter( 'terms_clauses', [ $filter, 'filter_terms_by_language' ] ) ) {
				add_filter( 'terms_clauses', [ $filter, 'filter_terms_by_language' ], 10, 3 );
			}
		}

		return $html;
	}

	/**
	 * Translate the variation name in the cart, mini-cart, and checkout.
	 *
	 * @param string $name Product name (may contain HTML link).
	 * @param array  $cart_item Cart item data.
	 * @param string $cart_item_key Cart item key.
	 * @return string Translated product name.
	 */
	public function translate_cart_item_name( string $name, array $cart_item, string $cart_item_key ): string {
		if ( empty( $cart_item['variation_id'] ) ) {
			// Simple product: map the label to the current-language sibling, as the permalink is mapped.
			$product_id      = (int) ( $cart_item['product_id'] ?? 0 );
			$translated_name = $this->translated_product_title( $product_id );

			return $translated_name === null ? $name : $this->replace_item_name( $name, (string) get_post_field( 'post_title', $product_id, 'raw' ), $translated_name );
		}

		// The line's own object, as the order line; the factory only when the line does not hold that variation.
		$variation = $cart_item['data'] ?? null;

		if ( ! is_object( $variation ) || ! method_exists( $variation, 'get_id' ) || $variation->get_id() !== (int) $cart_item['variation_id'] || ! is_a( $variation, 'WC_Product_Variation' ) ) {
			$variation = wc_get_product( $cart_item['variation_id'] );
		}

		if ( ! $variation instanceof \WC_Product_Variation ) {
			return $name;
		}

		return $this->translate_variation_label( $variation, $name, $cart_item['variation'] ?? [] );
	}

	/**
	 * Title of a product's translation in the current language.
	 *
	 * @param int $product_id Source product ID.
	 * @return string|null Translated title, or null when there is nothing to swap.
	 */
	private function translated_product_title( int $product_id ): ?string {
		$translated_id = $this->public_translation_id( $product_id );

		if ( $translated_id <= 0 ) {
			return null;
		}

		// The stored title, as WooCommerce's own cart line name is: no
		// "Protected:" prefix or other `the_title` output.
		$title = (string) get_post_field( 'post_title', $translated_id, 'raw' );

		return $title !== '' ? $title : null;
	}

	/**
	 * ID of a product's published translation in the current language.
	 *
	 * @param int $product_id Source product ID.
	 * @return int Translation ID, or 0 when there is nothing to swap.
	 */
	private function public_translation_id( int $product_id ): int {
		if ( $product_id <= 0 ) {
			return 0;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return 0;
		}

		$current_slug = $plugin->get( 'router' )->get_current_slug();

		if ( $current_slug === '' ) {
			return 0;
		}

		$manager       = new \PerfLocale\Translation\PostTranslationManager( $plugin->get( 'cache' ), $plugin->get( 'settings' ) );
		$translated_id = $manager->get_translation_id( $product_id, $current_slug );

		if ( ! $translated_id || $translated_id === $product_id ) {
			return 0;
		}

		// The cart renders for guests and translations start as drafts: an unpublished sibling keeps
		// the source label, as in map_related_ids_to_language().
		if ( ! $this->is_publicly_viewable_translation( (int) $translated_id ) ) {
			return 0;
		}

		// A group linking different product types is not a translation of the purchased item: keep its
		// own title and image.
		if ( $this->product_type( $product_id ) !== $this->product_type( (int) $translated_id ) ) {
			return 0;
		}

		return (int) $translated_id;
	}

	/**
	 * A product's WooCommerce type.
	 *
	 * Via the data store (its own cache, loaded once per request); WC's factory when
	 * woocommerce_product_type_query is filtered.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string Product type, '' when the ID is not a product.
	 */
	private function product_type( int $product_id ): string {
		if ( has_filter( 'woocommerce_product_type_query' ) ) {
			return (string) \WC_Product_Factory::get_product_type( $product_id );
		}

		$this->product_data_store ??= \WC_Data_Store::load( 'product' );

		return (string) $this->product_data_store->get_product_type( $product_id );
	}

	/**
	 * Add the order language to the fields WooCommerce's personal-data exporter lists for an order.
	 *
	 * @param mixed $props Field key => label.
	 * @return mixed
	 */
	public function add_order_language_export_prop( mixed $props ): mixed {
		return self::admin()::add_order_language_export_prop( $props );
	}

	/**
	 * Personal-data export value of the order language: its name, or its code when it is missing.
	 *
	 * @param mixed $value Value so far.
	 * @param mixed $prop  Field key.
	 * @param mixed $order Order being exported.
	 * @return mixed
	 */
	public function export_order_language_prop( mixed $value, mixed $prop = '', mixed $order = null ): mixed {
		return self::admin()::export_order_language_prop( $value, $prop, $order );
	}

	/**
	 * Store API cart and checkout routes: their cart lines show the current language (PerfLocaleWooCommerceStoreApi).
	 * Other routes, with per-language currency: a saved cart is read in the request's currency (cold class); without it,
	 * Stripe's in-person capture asks in the order's currency (StripeCapture).
	 *
	 * Covers HTTP calls, REST preloads and batch sub-requests; block hydration goes through
	 * dispatch_store_api_hydration().
	 *
	 * @param mixed $response Result so far (passed through).
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request being dispatched.
	 * @return mixed $response, unchanged.
	 */
	public function open_store_api_cart_window( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		if ( self::is_store_api_cart_window_route( $request ) ) {
			$this->store_api_cart()->open( $request );
		} elseif ( null !== $this->currency && defined( 'REST_REQUEST' ) ) {
			require_once __DIR__ . '/PerfLocaleWooCommerceCartAjax.php';
			PerfLocaleWooCommerceCartAjax::price_rest_cart( $this, $request );
		} elseif ( $request instanceof \WP_REST_Request && false !== stripos( $request->get_route(), '/capture_terminal_payment' ) ) {
			\PerfLocale\WooCommerce\StripeCapture::listen();
		}

		return $response;
	}

	/**
	 * Close the Store API cart window opened for the same request.
	 *
	 * Core fires this filter for every request that fired the opening one, errors included.
	 *
	 * @param mixed $response Result to send (passed through).
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request being dispatched.
	 * @return mixed $response, unchanged.
	 */
	public function close_store_api_cart_window( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		if ( null !== $this->store_api_cart && self::is_store_api_cart_window_route( $request ) ) {
			$this->store_api_cart->close();
		}

		return $response;
	}

	/**
	 * Run a Store API cart or checkout route for WooCommerce's block hydration inside the cart window.
	 *
	 * Hydration calls the handler directly; this runs last and only when nothing answered.
	 *
	 * @param mixed $result  Result so far; anything but null is passed through.
	 * @param mixed $request Request built for the hydrated path.
	 * @param mixed $path    Hydrated path.
	 * @param mixed $handler Route handler WooCommerce matched.
	 * @return mixed The handler's response, or $result unchanged.
	 */
	public function dispatch_store_api_hydration( mixed $result, mixed $request = null, mixed $path = '', mixed $handler = null ): mixed {
		if ( null !== $result || ! self::is_store_api_cart_window_route( $request ) ) {
			return $result;
		}

		return $this->store_api_cart()->hydrate( $request, $handler, $this->inventory_sync_registered );
	}

	/**
	 * The Store API cart and order line name half of the add-on, loaded on first use.
	 *
	 * @return \PerfLocaleWooCommerceStoreApi
	 */
	private function store_api_cart(): \PerfLocaleWooCommerceStoreApi {
		if ( null === $this->store_api_cart ) {
			require_once __DIR__ . '/PerfLocaleWooCommerceStoreApi.php';
			$this->store_api_cart = new \PerfLocaleWooCommerceStoreApi( fn( int $id ): int => $this->public_translation_id( $id ) );
		}

		return $this->store_api_cart;
	}

	/**
	 * Whether a request opens the Store API cart window: /cart and below, /checkout (not order-pay).
	 *
	 * @param mixed $request REST request.
	 * @return bool
	 * @phpstan-assert-if-true \WP_REST_Request $request
	 */
	private static function is_store_api_cart_window_route( mixed $request ): bool {
		$route = $request instanceof \WP_REST_Request ? $request->get_route() : '';

		return str_starts_with( $route, '/wc/store/' )
			&& 1 === preg_match( '#^/wc/store(?:/v[0-9]+)?/(?:cart(?:/|$)|checkout/?$)#', $route );
	}

	/**
	 * Whether a translated post may be shown to the current visitor.
	 *
	 * Not in PostTranslationManager::get_translation_id(): the editor and translation workflows
	 * resolve drafts, so the rule belongs to the public display consumer.
	 *
	 * @param int $post_id Translated post ID.
	 * @return bool
	 */
	private function is_publicly_viewable_translation( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return (bool) is_post_publicly_viewable( $post_id );
		}

		$status = get_post_status( $post_id );

		return is_string( $status ) && in_array( $status, get_post_stati( [ 'public' => true ] ), true );
	}

	/**
	 * Swap a cart row's visible label, preserving any surrounding <a> wrapper.
	 *
	 * @param string $name            Original (possibly linked) name markup.
	 * @param string $original        The name inside it; it may hold markup of its own.
	 * @param string $translated_name Replacement, with the markup WooCommerce allows in a name.
	 * @return string
	 */
	private function replace_item_name( string $name, string $original, string $translated_name ): string {
		$translated_name = wp_kses_post( $translated_name );

		if ( ! str_contains( $name, '<a ' ) ) {
			return $translated_name;
		}

		$at = $original === '' ? false : strrpos( $name, $original . '</a>' );

		if ( $at !== false ) {
			return substr_replace( $name, $translated_name, $at, strlen( $original ) );
		}

		// Another name in the link: its text, when only tags stand before it. A callback: "Gift Card $50" would read as a backreference.
		return preg_replace_callback( '#(<a [^>]*>(?:\s*<[^>]*>)*)[^<]+</a>#', static fn( array $m ): string => $m[1] . $translated_name . '</a>', $name, 1 ) ?? $name;
	}

	/**
	 * Translate the variation name in order item display.
	 *
	 * @param string         $name Product name.
	 * @param \WC_Order_Item $item Order item.
	 * @return string Translated product name.
	 */
	public function translate_order_item_name( string $name, $item ): string {
		if ( ! method_exists( $item, 'get_variation_id' ) ) {
			return $name;
		}

		$variation_id = $item->get_variation_id();

		if ( ! $variation_id ) {
			return $name;
		}

		$variation = wc_get_product( $variation_id );

		if ( ! $variation instanceof \WC_Product_Variation ) {
			return $name;
		}

		return $this->translate_variation_label( $variation, $name, $item );
	}

	/**
	 * A cart or order line's visible name with the variation's name in the current language, any link around it kept.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param string                $name      Name markup.
	 * @param mixed                 $line      Cart line's `variation` array, or the order line.
	 * @return string
	 */
	private function translate_variation_label( \WC_Product_Variation $variation, string $name, mixed $line ): string {
		$linked          = 1 === preg_match( '#<a [^>]*>(.*)</a>#s', $name, $m );
		$original        = $linked ? $m[1] : $name;
		$translated_name = $this->variation_name( $variation, $original, $line, ! is_array( $line ) );

		// A theme may put an image or space before the name.
		if ( $linked && $translated_name === null ) {
			$original        = trim( (string) preg_replace( '#^(?:\s*<[^>]*>)+#', '', $m[1] ) );
			$translated_name = $original === $m[1] ? null : $this->variation_name( $variation, $original, $line, ! is_array( $line ) );
		}

		return $translated_name === null ? $name : $this->replace_item_name( $name, $original, $translated_name );
	}

	/**
	 * A variation line's name in the current language (PerfLocaleWooCommerceVariationName).
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param string                $name      The line's name.
	 * @param mixed                 $line      Cart line's `variation` array, or the order line.
	 * @param bool                  $shown     Whether a stored order is shown; false for a cart line and a new order line.
	 * @return string|null Null when the name stays.
	 */
	private function variation_name( \WC_Product_Variation $variation, string $name, mixed $line, bool $shown = false ): ?string {
		$plugin = \PerfLocale\Plugin::get_instance();
		$slug   = $plugin->has( 'router' ) ? $plugin->get( 'router' )->get_current_slug() : '';

		$default = $slug === '' ? null : $plugin->get( 'router' )->get_default_language();
		$default = $default && $slug === $default->slug;

		// The shop's mails and order screen are in the default language: an order has its stored names there.
		if ( $slug === '' || ( $shown && $default ) ) {
			return null;
		}

		if ( is_array( $line ) ) {
			$this->store_api_cart()->prime_cart();
		}

		$title = function () use ( $variation, $line, $shown ): ?string {
			// The order screen's table over admin-ajax: the title its page shows.
			if ( $shown && is_admin() ) {
				return null;
			}

			if ( $shown && $line instanceof \WC_Order_Item_Product ) {
				$this->store_api_cart()->prime_order( $line );
			}

			return $this->translated_product_title( (int) $variation->get_parent_id() );
		};

		// The default language's own products: nothing to look up.
		if ( $default && $title() === null ) {
			return null;
		}

		require_once __DIR__ . '/PerfLocaleWooCommerceVariationName.php';

		return \PerfLocaleWooCommerceVariationName::translate( $variation, $name, $line, $title, fn(): \PerfLocale\Translation\TermTranslationManager => $this->get_term_manager(), $slug );
	}

	/**
	 * Name a new order line as the cart showed it, in the checkout language (PerfLocaleWooCommerceStoreApi::name_order_line()).
	 *
	 * @param \WC_Order_Item_Product|mixed $item          Order line being created.
	 * @param string                       $cart_item_key Cart item key.
	 * @param array<string, mixed>|mixed   $values        Cart item.
	 * @param \WC_Order|null|mixed         $order         Order being created.
	 * @return void
	 */
	public function name_order_line_in_checkout_language( $item, $cart_item_key = '', $values = [], $order = null ): void {
		if ( $item instanceof \WC_Order_Item_Product ) {
			$this->store_api_cart()->name_order_line( $item, $values, fn( int $id ): ?string => $this->translated_product_title( $id ), fn( \WC_Product_Variation $variation ): ?string => $this->variation_name( $variation, $item->get_name( 'edit' ), $item ) );
		}
	}

	/**
	 * Hide an order line's attribute rows whose value is already in its name.
	 *
	 * WooCommerce compares the term's own name only; here the name of any of its translations counts.
	 *
	 * @param array<int|string, object>|mixed $formatted_meta Formatted meta rows.
	 * @param \WC_Order_Item|mixed            $item           Order item.
	 * @return array<int|string, object>|mixed
	 */
	public function hide_attribute_meta_in_item_name( $formatted_meta, $item = null ) {
		if ( ! is_array( $formatted_meta ) || $formatted_meta === [] || ! $item instanceof \WC_Order_Item_Product || $item->get_variation_id() <= 0 ) {
			return $formatted_meta;
		}

		require_once __DIR__ . '/PerfLocaleWooCommerceOrderMeta.php';

		return \PerfLocaleWooCommerceOrderMeta::hide_attribute_meta_in_item_name( $formatted_meta, $item, fn(): \PerfLocale\Translation\TermTranslationManager => $this->get_term_manager() );
	}

	/**
	 * Translate a variation attribute option name to the current language.
	 *
	 * @param mixed $name Option display name.
	 * @param mixed $term WP_Term object or null for custom attributes.
	 * @param mixed $attribute Attribute taxonomy name.
	 * @param mixed $product WC_Product object.
	 * @return string Translated name.
	 */
	public function translate_variation_option_name( mixed $name, mixed $term, mixed $attribute, mixed $product ): string {
		if ( ! $term instanceof \WP_Term ) {
			return (string) ( $name ?? '' );
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return (string) $name;
		}

		$router       = $plugin->get( 'router' );
		$current_slug = $router->get_current_slug();

		if ( $current_slug === '' ) {
			return (string) $name;
		}

		// Skip on default language - term names are already correct.
		$default = $router->get_default_language();

		if ( $default && $current_slug === $default->slug ) {
			return (string) $name;
		}

		$term_manager  = $this->get_term_manager();
		$translated_id = $term_manager->get_translation_id( $term->term_id, $current_slug );

		if ( $translated_id !== null && $translated_id !== $term->term_id ) {
			$translated_term = get_term( $translated_id );

			if ( $translated_term instanceof \WP_Term ) {
				return $translated_term->name;
			}
		}

		return (string) $name;
	}

	/**
	 * Translate variation attribute values in cart item data.
	 *
	 * @param array<int, array{key: string, value: string}>|mixed $item_data Cart item data.
	 * @param array<string, mixed>                                $cart_item Cart item.
	 * @return array<int, array{key: string, value: string}>|mixed Item data, unchanged when not an array.
	 */
	public function translate_cart_item_data( $item_data, array $cart_item ) {
		// Untyped: WooCommerce accepts a non-array from this filter (it checks is_array()), so pass it
		// through untouched. See docs-ai/04-do-not-fix.md, C1.
		// Store API passes no rows: nothing to translate.
		if ( ! is_array( $item_data ) || [] === $item_data ) {
			return $item_data;
		}

		if ( empty( $cart_item['variation'] ) || ! is_array( $cart_item['variation'] ) ) {
			return $item_data;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return $item_data;
		}

		$router       = $plugin->get( 'router' );
		$current_slug = $router->get_current_slug();

		if ( $current_slug === '' ) {
			return $item_data;
		}

		// Skip on default language - attribute values are already in the default language.
		$default = $router->get_default_language();

		if ( $default && $current_slug === $default->slug ) {
			return $item_data;
		}

		// Map label => [term name => translated name]: two attributes can share a term name ("Red").
		$translation_map = [];

		foreach ( $cart_item['variation'] as $attr_key => $attr_value ) {
			if ( $attr_value === '' ) {
				continue;
			}

			// Extract the taxonomy from the attribute key ("attribute_pa_color" → "pa_color"); a non-Latin name is encoded there.
			$taxonomy = urldecode( str_replace( 'attribute_', '', $attr_key ) );

			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$term = get_term_by( 'slug', $attr_value, $taxonomy );

			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$translated_id = $this->get_term_manager()->get_translation_id( $term->term_id, $current_slug );

			if ( $translated_id !== null && $translated_id !== $term->term_id ) {
				$translated_term = get_term( $translated_id );

				if ( $translated_term instanceof \WP_Term && $translated_term->name !== $term->name ) {
					// Key by the display label, as it appears in $data['key'].
					$label = function_exists( 'wc_attribute_label' )
						? wc_attribute_label( $taxonomy )
						: $taxonomy;

					$translation_map[ $label ][ $term->name ] = $translated_term->name;
				}
			}
		}

		if ( empty( $translation_map ) ) {
			return $item_data;
		}

		// Replace the original term names with translated ones, scoped
		// to the attribute-label the item_data row belongs to.
		foreach ( $item_data as &$data ) {
			if ( ! isset( $data['key'], $data['value'] ) ) {
				continue;
			}

			$label = (string) $data['key'];
			$value = (string) $data['value'];

			if ( isset( $translation_map[ $label ][ $value ] ) ) {
				$data['value'] = $translation_map[ $label ][ $value ];
			}
		}

		unset( $data );

		return $item_data;
	}

	/**
	 * Translate a variation attribute value shown in order item meta.
	 *
	 * @param mixed $value Display value.
	 * @param mixed $meta  Meta row.
	 * @return mixed
	 */
	public function translate_order_item_meta_value( $value, $meta = null ) {
		require_once __DIR__ . '/PerfLocaleWooCommerceOrderMeta.php';

		return \PerfLocaleWooCommerceOrderMeta::translate_value( $value, $meta, fn(): \PerfLocale\Translation\TermTranslationManager => $this->get_term_manager() );
	}

	/**
	 * Render the WooCommerce settings subtab content (PerfLocale > Settings > Integrations).
	 *
	 * Fields POST to perflocale-settings with the perflocale_save_settings nonce and land in
	 * perflocale_settings under wc_* keys; data-perflocale-show-if drives row visibility.
	 *
	 * @param \PerfLocale\Settings $settings The plugin settings service.
	 * @return void
	 */
	public function render_settings_subtab( \PerfLocale\Settings $settings ): void {
		require_once __DIR__ . '/PerfLocaleWooCommerceSettingsView.php';
		\PerfLocaleWooCommerceSettingsView::render( $settings );
	}

	/**
	 * Add the current language to the cache key of a WooCommerce block query and of a term archive's product filter counts.
	 *
	 * A var nothing reads: perflocale_language_id drives modify_query_clauses() and would scope
	 * exempt queries.
	 *
	 * @param \WP_Query $query Query being parsed.
	 * @return void
	 */
	public function separate_block_query_cache_by_language( $query ): void {
		if ( ! $query instanceof \Automattic\WooCommerce\Blocks\Utils\BlocksWpQuery && ! ( $query->is_tax && $query->is_main_query() ) ) {
			return;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return;
		}

		/** @var \PerfLocale\Router\LanguageRouter $router */
		$router = $plugin->get( 'router' );
		$key    = $router->get_list_language_key();

		if ( '' !== $key ) {
			$query->set( 'perflocale_cache_language', $key );
		}
	}

	/**
	 * Language-scope a page request after WooCommerce turns it into a shop.
	 *
	 * Only an unstamped MAIN query WC rewrote to a product archive: the shop as front page, or a
	 * (translated) shop page on a site with a static front page.
	 *
	 * @param \WP_Query $query Query about to run.
	 * @return void
	 */
	public function rescope_front_page_shop( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() ) {
			return;
		}

		// Already decided by someone - never override an existing stamp.
		if ( (int) $query->get( 'perflocale_language_id' ) > 0 ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		$post_type = is_string( $post_type ) ? [ $post_type ] : (array) $post_type;

		if ( ! in_array( 'product', $post_type, true ) ) {
			return;
		}

		\PerfLocale\WooCommerce\ShopPage::scope( $query );
	}

	/**
	 * A Shop page asked for by its own address lists the products: the rules route only one language's address to the
	 * archive.
	 *
	 * @param \WP_Query|mixed $query Query about to run.
	 * @return void
	 */
	public function show_shop_page_products( $query ): void {
		if ( $query instanceof \WP_Query && $query->is_page && $query->is_main_query() && (int) $query->get( 'page_id' ) === wc_get_page_id( 'shop' ) ) {
			\PerfLocale\WooCommerce\ShopPage::archive( $query );
		}
	}

	/**
	 * Give a freshly-created product translation the SOURCE's product_type.
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @param string $target_slug Target language slug (unused: product_type is never translated).
	 * @param int    $source_id   Source post ID.
	 * @return void
	 */
	public function mirror_product_type( $new_id, $object_type, $target_slug, $source_id ): void {
		$this->products()->mirror_product_type( $new_id, $object_type, $target_slug, $source_id );
	}

	/**
	 * Clone a variable product's variations onto its freshly-created translation.
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @param string $target_slug Target language slug.
	 * @param int    $source_id   Source post ID.
	 * @return void
	 */
	public function clone_product_variations( $new_id, $object_type, $target_slug, $source_id ): void {
		$this->products()->clone_product_variations( $new_id, $object_type, $target_slug, $source_id );
	}

	/**
	 * Build the wc_product_meta_lookup row of a freshly-created, non-variable product translation.
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @return void
	 */
	public function refresh_copy_lookup_row( $new_id, $object_type ): void {
		$this->products()->refresh_copy_lookup_row( $new_id, $object_type );
	}

	/**
	 * Machine-translate a translated product's variation descriptions and local attribute options.
	 *
	 * @param int|mixed      $source_id   Source post ID.
	 * @param string         $provider_id Provider that translated the post.
	 * @param array|mixed    $result      translate_post() result (post_id = the translation).
	 * @param string         $target_slug Target language slug.
	 * @param string         $source_slug Source language slug.
	 * @param \WP_Post|mixed $source_post Source post as translate_post() read it.
	 *                                    Its post type is used when its ID is $source_id.
	 * @param mixed          $service     The service that translated (its job's kept answers); since 1.0.8.3.
	 * @return void
	 */
	public function translate_variation_texts( $source_id = 0, $provider_id = '', $result = [], $target_slug = '', $source_slug = '', $source_post = null, $service = null ): void {
		$this->products()->translate_variation_texts( $source_id, $provider_id, $result, $target_slug, $source_slug, $source_post, $service );
	}

	/**
	 * Count the characters translate_variation_texts() can send with a page's products (`perflocale/mt/estimate_extra_chars`).
	 *
	 * @param array<int, string>|mixed $types Post type by source post ID.
	 * @param callable|mixed           $add   add( int $post_id, ?int $chars ).
	 * @return void
	 */
	public function estimate_extra_chars( $types = [], $add = null ): void {
		if ( is_array( $types ) && in_array( 'product', $types, true ) ) {
			$this->products()->estimate_extra_chars( $types, $add );
		}
	}
}
