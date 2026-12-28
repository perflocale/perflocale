<?php
/**
 * PerfLocale WooCommerce addon: names and images of Store API cart lines, and the names of new order lines.
 *
 * Loaded by PerfLocaleWooCommerce when a Store API cart or checkout route runs, or is hydrated for a block, and when a
 * checkout creates order lines.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The cart window: while it is open, each cart line shows its product's copy in the current language.
 */
final class PerfLocaleWooCommerceStoreApi {

	/**
	 * How many Store API cart or checkout route callbacks are running (a batch nests them).
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Depth of the placed checkout that is still to be asked the second-currency question, 0 for none.
	 *
	 * @var int
	 */
	private int $ask_at = 0;

	/**
	 * Current-language sibling data of each cart line, for the open Store API cart window only.
	 * Keyed by blog, language and product id; emptied when the window closes.
	 *
	 * @var array<string, array{title: ?string, excerpt: ?string, image: int, gallery: ?array<int, int>}|null>
	 */
	private array $siblings = [];

	/**
	 * Whether the siblings' caches are primed (until the window closes, or for the request's order lines).
	 *
	 * @var bool
	 */
	private bool $primed = false;

	/**
	 * Orders whose products' copies are primed, by blog, language and order.
	 *
	 * @var array<string, true>
	 */
	private array $orders = [];

	/**
	 * @param \Closure(int): int $public_translation_id The add-on's lookup: a product's published copy in the current language, or 0.
	 */
	public function __construct( private \Closure $public_translation_id ) {}

	/**
	 * Attach the cart-line mappers. Only the cart's own product objects are mapped; price, stock, item data and
	 * get_name() stay the purchased product's. A placed checkout (POST) also gets the second-currency question.
	 *
	 * @param \WP_REST_Request|null $request Request that opens the window; none for a hydrated route.
	 * @return void
	 */
	public function open( ?\WP_REST_Request $request = null ): void {
		if ( null !== $request && str_contains( $request->get_route(), '/checkout' ) && 'POST' === $request->get_method()
			&& \PerfLocale\Plugin::get_instance()->settings()->get( 'wc_currency_per_lang', false ) ) {
			$this->ask_at = $this->depth + 1;
			add_action( 'woocommerce_store_api_cart_errors', [ $this, 'ask_about_second_order' ] );
		}

		if ( 0 === $this->depth++ ) {
			add_filter( 'woocommerce_product_title', [ $this, 'map_title' ], 10, 2 );
			add_filter( 'woocommerce_product_get_short_description', [ $this, 'map_short_description' ], 10, 2 );
			add_filter( 'woocommerce_product_get_image_id', [ $this, 'map_image_id' ], 10, 2 );
			add_filter( 'woocommerce_product_variation_get_image_id', [ $this, 'map_image_id' ], 10, 2 );
			add_filter( 'woocommerce_product_get_gallery_image_ids', [ $this, 'map_gallery_image_ids' ], 10, 2 );
		}
	}

	/**
	 * Detach the mappers and the question when the outermost route is done.
	 *
	 * @return void
	 */
	public function close(): void {
		if ( $this->depth === $this->ask_at ) {
			$this->ask_at = 0;
		}

		if ( $this->depth > 0 && 0 === --$this->depth ) {
			remove_action( 'woocommerce_store_api_cart_errors', [ $this, 'ask_about_second_order' ] );
			remove_filter( 'woocommerce_product_title', [ $this, 'map_title' ], 10 );
			remove_filter( 'woocommerce_product_get_short_description', [ $this, 'map_short_description' ], 10 );
			remove_filter( 'woocommerce_product_get_image_id', [ $this, 'map_image_id' ], 10 );
			remove_filter( 'woocommerce_product_variation_get_image_id', [ $this, 'map_image_id' ], 10 );
			remove_filter( 'woocommerce_product_get_gallery_image_ids', [ $this, 'map_gallery_image_ids' ], 10 );

			$this->siblings = [];
			$this->primed   = false;
		}
	}

	/**
	 * `woocommerce_store_api_cart_errors`: ask the placed checkout itself, once. A cart read inside it fires the same hook, and
	 * the refusal carries the cart, whose own errors would replace the whole checkout block.
	 *
	 * @param mixed $errors WP_Error of the cart validation.
	 * @return void
	 */
	public function ask_about_second_order( mixed $errors = null ): void {
		if ( $this->ask_at > 0 && $this->depth === $this->ask_at ) {
			$this->ask_at = 0;
			\PerfLocale\WooCommerce\SecondCurrencyOrder::store_api( $errors );
		}
	}

	/**
	 * Run a hydrated route's handler inside the window.
	 *
	 * The window and Inventory Sync's frame close in `finally`, so a throw cannot leave the mappers attached.
	 *
	 * @param \WP_REST_Request $request        Request built for the hydrated path.
	 * @param mixed            $handler        Route handler WooCommerce matched.
	 * @param bool             $inventory_sync Whether Inventory Sync's hooks are attached.
	 * @return mixed The handler's response, or null when there is no handler to call.
	 */
	public function hydrate( \WP_REST_Request $request, mixed $handler, bool $inventory_sync ): mixed {
		if ( ! is_array( $handler ) || ! isset( $handler['callback'] ) || ! is_callable( $handler['callback'] ) ) {
			return null;
		}

		$this->open();

		try {
			if ( $inventory_sync ) {
				\PerfLocale\WooCommerce\InventorySyncHooks::enter_store_api_request( $request, \PerfLocale\WooCommerce\InventorySyncHooks::is_display_cart_read( $request ) );
			}

			return call_user_func( $handler['callback'], $request );
		} finally {
			if ( $inventory_sync ) {
				\PerfLocale\WooCommerce\InventorySyncHooks::leave_store_api_request( $request );
			}
			$this->close();
		}
	}

	/**
	 * Name a new order line as its cart line: a variation by its translated title and values, anything else by its copy's stored title.
	 *
	 * @since 1.0.8.3
	 * @param \WC_Order_Item_Product                    $item           Order line being created.
	 * @param mixed                                     $values         Cart item.
	 * @param \Closure(int): ?string                    $title          The cart line's title of a product, null for none.
	 * @param \Closure(\WC_Product_Variation): ?string $variation_name The cart line's name of a variation, null for none.
	 * @return void
	 */
	public function name_order_line( \WC_Order_Item_Product $item, mixed $values, \Closure $title, \Closure $variation_name ): void {
		$this->prime_cart();

		if ( $item->get_variation_id() > 0 ) {
			// The cart line's own object: WooCommerce built the line from it.
			$variation = is_array( $values ) && ( $values['data'] ?? null ) instanceof \WC_Product_Variation ? $values['data'] : $item->get_product();
			$name      = $variation instanceof \WC_Product_Variation ? $variation_name( $variation ) : null;
		} else {
			$id = self::id( $item->get_product_id() );

			// Any other name than the product's stored one is the shop's or another plugin's: it stays.
			$name = $id > 0 && $item->get_name( 'edit' ) === get_post_field( 'post_title', $id, 'raw' ) ? $title( $id ) : null;
		}

		if ( null !== $name && '' !== $name ) {
			$item->set_name( $name );
		}
	}

	/**
	 * Store API cart line name: the published sibling's title (a variation maps through its parent).
	 *
	 * @param mixed $title   Product title.
	 * @param mixed $product Product object.
	 * @return mixed
	 */
	public function map_title( mixed $title, mixed $product = null ): mixed {
		$sibling = $this->sibling( $product );

		return ( $sibling !== null && $sibling['title'] !== null ) ? $sibling['title'] : $title;
	}

	/**
	 * Store API cart line short description: the published sibling's, even when empty.
	 *
	 * A sibling still password-locked for this visitor keeps the purchased product's; variations are skipped.
	 *
	 * @param mixed $value   Short description.
	 * @param mixed $product Product object.
	 * @return mixed
	 */
	public function map_short_description( mixed $value, mixed $product = null ): mixed {
		$sibling = $this->sibling( $product );

		return ( $sibling !== null && $sibling['excerpt'] !== null ) ? $sibling['excerpt'] : $value;
	}

	/**
	 * Store API cart line image: the published sibling's own image, when it has one.
	 *
	 * @param mixed $image_id Image attachment ID.
	 * @param mixed $product  Product object.
	 * @return mixed
	 */
	public function map_image_id( mixed $image_id, mixed $product = null ): mixed {
		$sibling = $this->sibling( $product );

		return ( $sibling !== null && $sibling['image'] > 0 ) ? $sibling['image'] : $image_id;
	}

	/**
	 * Store API cart line gallery: follows the image, so a line never mixes the two products.
	 *
	 * @param mixed $ids     Gallery attachment IDs.
	 * @param mixed $product Product object.
	 * @return mixed
	 */
	public function map_gallery_image_ids( mixed $ids, mixed $product = null ): mixed {
		$sibling = $this->sibling( $product );

		return ( $sibling !== null && $sibling['gallery'] !== null ) ? $sibling['gallery'] : $ids;
	}

	/**
	 * Current-language sibling data for a product object the cart holds.
	 *
	 * Identity, not ID: a cross-sell built from the same ID is left alone. The first call per window
	 * primes every line's sibling post, meta and terms.
	 *
	 * @param mixed $product Product object.
	 * @return array{title: ?string, excerpt: ?string, image: int, gallery: ?array<int, int>}|null
	 */
	private function sibling( mixed $product ): ?array {
		$lines = self::cart_lines();

		if ( null === $lines || ! is_object( $product ) || ! is_a( get_class( $product ), 'WC_Product', true ) || ! method_exists( $product, 'get_image_id' ) ) {
			return null;
		}

		$line = null;

		foreach ( $lines as $cart_item ) {
			if ( is_array( $cart_item ) && ( $cart_item['data'] ?? null ) === $product ) {
				$line = $cart_item;
				break;
			}
		}

		if ( $line === null ) {
			return null;
		}

		$product_id   = self::id( $line['product_id'] ?? 0 );
		$variation_id = self::id( $line['variation_id'] ?? 0 );
		$slug         = self::slug();
		$key          = get_current_blog_id() . ':' . $slug . ':' . $product_id . ':' . $variation_id;

		if ( array_key_exists( $key, $this->siblings ) ) {
			return $this->siblings[ $key ];
		}

		$this->prime( $lines, $slug );

		$sibling_id = ( $this->public_translation_id )( $product_id );
		$data       = null;

		if ( $sibling_id > 0 ) {
			// The stored title, as WooCommerce's own product name is: no
			// "Protected:" prefix or other `the_title` output.
			$title   = \PerfLocale\Util\Scalar::str( get_post_field( 'post_title', $sibling_id, 'raw' ) );
			$image   = 0;
			$gallery = null;

			if ( $variation_id > 0 ) {
				// A variation's own image stays (translated variations copy it and are not linked one-to-one);
				// one using its parent's image follows the sibling parent.
				if ( self::id( $product->get_image_id( 'edit' ) ) <= 0 ) {
					$image = (int) get_post_thumbnail_id( $sibling_id );
				}
			} else {
				$image = (int) get_post_thumbnail_id( $sibling_id );

				if ( $image > 0 ) {
					$gallery = array_values( array_filter( array_map( 'absint', explode( ',', \PerfLocale\Util\Scalar::str( get_post_meta( $sibling_id, '_product_image_gallery', true ) ) ) ) ) );
				}
			}

			$data = [
				'title'   => $title !== '' ? $title : null,
				// A password-locked sibling keeps the purchased product's excerpt, as WC's own responses do.
				'excerpt' => ( $variation_id > 0 || post_password_required( $sibling_id ) ) ? null : \PerfLocale\Util\Scalar::str( get_post_field( 'post_excerpt', $sibling_id, 'raw' ) ),
				'image'   => $image,
				'gallery' => $gallery,
			];
		}

		$this->siblings[ $key ] = $data;

		return $data;
	}

	/**
	 * Prime the copies of all the cart's products, once.
	 *
	 * @since 1.0.8.3
	 * @return void
	 */
	public function prime_cart(): void {
		$this->prime( self::cart_lines() ?? [], self::slug() );
	}

	/**
	 * Prime the copies of all variations' products in a line's order, once per language.
	 *
	 * @since 1.0.8.3
	 * @param \WC_Order_Item_Product $item Line of a stored order.
	 * @return void
	 */
	public function prime_order( \WC_Order_Item_Product $item ): void {
		$slug = self::slug();
		$key  = get_current_blog_id() . ':' . $slug . ':' . $item->get_order_id();

		if ( isset( $this->orders[ $key ] ) ) {
			return;
		}

		$this->orders[ $key ] = true;
		$order                = $item->get_order();
		$lines                = $order instanceof \WC_Abstract_Order ? $order->get_items() : [];
		$lines                = array_filter( $lines, static fn( mixed $line ): bool => $line instanceof \WC_Order_Item_Product && $line->get_variation_id() > 0 );

		$pids                 = array_map( static fn( \WC_Order_Item_Product $line ): int => self::id( $line->get_product_id() ), array_values( $lines ) );

		self::prime_copies( $pids, $slug, $pids );
	}

	/**
	 * First call: prime the copies of every line's product.
	 *
	 * @param array<array-key, mixed> $lines Cart lines.
	 * @param string                  $slug  Current language, '' for none.
	 * @return void
	 */
	private function prime( array $lines, string $slug ): void {
		if ( $this->primed ) {
			return;
		}

		$this->primed = true;

		self::prime_copies( array_map( static fn( mixed $cart_item ): int => is_array( $cart_item ) ? self::id( $cart_item['product_id'] ?? 0 ) : 0, array_values( $lines ) ), $slug );
	}

	/**
	 * Prime the products' links, then their copies' posts, meta and terms (the product type), not one read per line.
	 *
	 * @param list<int> $pids Product IDs.
	 * @param string    $slug Current language, '' for none.
	 * @param list<int> $own  Products to read with their copies: a cart has its own in memory, an order does not.
	 * @return void
	 */
	private static function prime_copies( array $pids, string $slug, array $own = [] ): void {
		if ( $slug === '' ) {
			return;
		}

		$plugin  = \PerfLocale\Plugin::get_instance();
		$manager = new \PerfLocale\Translation\PostTranslationManager( $plugin->cache(), $plugin->settings() );
		$prime   = [];

		$plugin->group_repo()->prime_translations( \PerfLocale\Enum\ObjectType::Post, $pids );

		foreach ( $pids as $pid ) {
			$tid = $pid > 0 ? (int) $manager->get_translation_id( $pid, $slug ) : 0;

			if ( $tid > 0 && $tid !== $pid ) {
				$prime[ $tid ] = $tid;
			}
		}

		if ( $prime !== [] ) {
			_prime_post_caches( [ ...$own, ...array_values( $prime ) ], true, true );
		}
	}

	/**
	 * The current language's slug, '' without a router.
	 *
	 * @return string
	 */
	private static function slug(): string {
		$plugin = \PerfLocale\Plugin::get_instance();
		$router = $plugin->has( 'router' ) ? $plugin->get( 'router' ) : null;

		return null !== $router && method_exists( $router, 'get_current_slug' ) ? \PerfLocale\Util\Scalar::str( $router->get_current_slug() ) : '';
	}

	/**
	 * The lines of WooCommerce's session cart.
	 *
	 * @return array<array-key, mixed>|null Null without a cart.
	 */
	private static function cart_lines(): ?array {
		$woo  = function_exists( 'WC' ) ? WC() : null;
		$cart = is_object( $woo ) && property_exists( $woo, 'cart' ) ? $woo->cart : null;

		if ( ! is_object( $cart ) || ! is_a( get_class( $cart ), 'WC_Cart', true ) || ! property_exists( $cart, 'cart_contents' ) ) {
			return null;
		}

		return is_array( $cart->cart_contents ) ? $cart->cart_contents : [];
	}

	/**
	 * An ID as WooCommerce stores it: a number or its text.
	 *
	 * @param mixed $value Stored value.
	 * @return int
	 */
	private static function id( mixed $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}
}
