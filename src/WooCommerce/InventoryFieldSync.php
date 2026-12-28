<?php
/**
 * WooCommerce inventory sync: the shared-field sync of product writes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Concurrency\Lock;
use PerfLocale\Enum\ObjectType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The product-write half of InventorySync: editor, Quick/Bulk Edit, Variations panel, REST, CSV import and CRUD saves.
 *
 * Built on first use, so a request that writes no product (cart, checkout, Store API read) never loads it.
 *
 * @internal Internal to PerfLocale; not a public API.
 *
 * @phpstan-type SaveRecord array{savers: array<string, int>, changed: array<string, true>, variation: bool, parent: int, claimed: bool, waiting?: bool}
 */
final class InventoryFieldSync {

	/**
	 * Physical product fields that must be identical across all language variants.
	 *
	 * Filterable via `perflocale/woocommerce/synced_product_fields`.
	 */
	private const SHARED_FIELDS = [
		// Stock management.
		'_stock',
		'_stock_status',
		'_manage_stock',
		'_backorders',
		// Pricing.
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		// Identity. The GTIN (WC 9.1+) names the same physical product in every language.
		'_sku',
		'_global_unique_id',
		// Physical dimensions (shipped in all languages the same way).
		'_weight',
		'_length',
		'_width',
		'_height',
		// Product nature.
		'_virtual',
		'_downloadable',
		// Tax and cart quantity rule: one product fact in every language.
		'_tax_status',
		'_tax_class',
		'_sold_individually',
		// Not total_sales: a copy would overwrite each variant's own count, not add to it.
	];

	/**
	 * The price meta keys. They move as one group: WooCommerce rewrites
	 * `_price` and may clear `_sale_price` itself when one of them changes.
	 */
	private const PRICE_KEYS = [ '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to' ];

	/**
	 * WooCommerce price prop => its own meta key (`_price` is derived from them).
	 */
	private const PRICE_PROP_KEYS = [
		'regular_price'     => '_regular_price',
		'sale_price'        => '_sale_price',
		'date_on_sale_from' => '_sale_price_dates_from',
		'date_on_sale_to'   => '_sale_price_dates_to',
	];

	/**
	 * Tax and the cart quantity rule: shared whatever Inventory Sync and Price Sync say (owner L-9919).
	 */
	private const TAX_KEYS = [ '_tax_status', '_tax_class', '_sold_individually' ];

	/**
	 * WooCommerce props a save can change => the shared meta keys their change mirrors.
	 *
	 * No `stock_quantity` on purpose: the stock hooks mirror quantity (relatively for orders), never this path.
	 */
	private const CRUD_PROP_KEYS = [
		'regular_price'     => self::PRICE_KEYS,
		'sale_price'        => self::PRICE_KEYS,
		'date_on_sale_from' => self::PRICE_KEYS,
		'date_on_sale_to'   => self::PRICE_KEYS,
		'sku'               => [ '_sku' ],
		'global_unique_id'  => [ '_global_unique_id' ],
		'weight'            => [ '_weight' ],
		'length'            => [ '_length' ],
		'width'             => [ '_width' ],
		'height'            => [ '_height' ],
		'virtual'           => [ '_virtual' ],
		'downloadable'      => [ '_downloadable' ],
		'manage_stock'      => [ '_manage_stock', '_stock_status' ],
		'backorders'        => [ '_backorders', '_stock_status' ],
		'stock_status'      => [ '_stock_status' ],
		'tax_status'        => [ '_tax_status' ],
		'tax_class'         => [ '_tax_class' ],
		'sold_individually' => [ '_sold_individually' ],
	];

	/**
	 * Actions that run a save with a sync of its own; a save recorded inside one waits for it to end.
	 */
	private const OWN_SYNC_FLOWS = [
		'woocommerce_process_product_meta'         => true,
		'woocommerce_product_bulk_and_quick_edit'  => true,
		'wp_ajax_woocommerce_save_variations'      => true,
		'wp_ajax_woocommerce_bulk_edit_variations' => true,
		'perflocale/translation/created'           => true,
	];

	/**
	 * Variation fields treated as shared product facts across languages.
	 *
	 * A variation's `_price` is a real value, unlike a variable parent's child-derived aggregate, so it is mirrored.
	 */
	private const VARIATION_FIELDS = [
		'_stock',
		'_stock_status',
		'_manage_stock',
		'_backorders',
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_sku',
		'_global_unique_id',
		'_weight',
		'_length',
		'_width',
		'_height',
		'_virtual',
		'_downloadable',
		// Tax status and sold individually come from the parent (WooCommerce's variation store).
		'_tax_class',
	];

	/**
	 * A variation meta key with no row, as WooCommerce reads it: no `_tax_class` is "Same as parent", '' the standard class.
	 */
	private const VARIATION_ABSENT = [ '_tax_class' => 'parent' ];

	/**
	 * Fields a person types a value into: tell_replaced() names no default WooCommerce filled in.
	 */
	private const TYPED_KEYS = [ '_stock', '_regular_price', '_sale_price', '_sku', '_global_unique_id', '_weight', '_length', '_width', '_height' ];

	/**
	 * One shared quantity: copied whoever saves (the saver-rights hold leaves them out).
	 */
	private const STOCK_KEYS = [ '_stock', '_stock_status', '_manage_stock', '_backorders' ];

	/**
	 * The fields that follow whether a copy manages its own stock: none is written while that setting is unreadable.
	 */
	private const OWNERSHIP_KEYS = [ '_stock', '_manage_stock', '_stock_status' ];

	/**
	 * The InventorySync instance this belongs to.
	 *
	 * @var InventorySync
	 */
	private readonly InventorySync $sync;

	/**
	 * Constructor.
	 *
	 * @param InventorySync $sync The InventorySync instance this belongs to.
	 */
	public function __construct( InventorySync $sync ) {
		$this->sync        = $sync;
		$this->flow_claims = new \WeakMap();
	}

	/**
	 * Pending saves by blog and product. Each field belongs to its last saver (0 for an ungated save); `changed` holds the
	 * keys the save itself changed, `claimed` that a REST or import flow copies it.
	 *
	 * @var array<int, array<int, SaveRecord>>
	 */
	private array $crud_pending = [];

	/**
	 * Bit of save_notices(): a copy's prices were left alone (holds_prices()).
	 */
	public const NOTICE_PRICE = 1;

	/**
	 * Bit of save_notices(): a change missed a copy another save was writing.
	 */
	public const NOTICE_MISSED = 2;

	/**
	 * What the current user's saves did not copy; "blog:product" => NOTICE_* bits.
	 *
	 * @var array<string, int>
	 */
	private static array $notices = [];

	/**
	 * Whether flush_crud_updates() is hooked to `shutdown` yet.
	 *
	 * @var bool
	 */
	private bool $flush_hooked = false;

	/**
	 * Products a REST or CSV-importer flow will save and then sync itself; the CRUD trigger leaves that save to it.
	 *
	 * Weak, so an object the flow never saves leaves no claim behind.
	 *
	 * @var \WeakMap<\WC_Product, true>
	 */
	private \WeakMap $flow_claims;

	/**
	 * Sibling variable parents waiting for their end-of-request rollup; blog id => parent id => true.
	 *
	 * @var array<int, array<int, true>>
	 */
	private array $deferred_rollups = [];

	/**
	 * Parents of $deferred_rollups held by the Variations tab, until settle_tab_parents() rolled them up; parent id => true.
	 *
	 * @var array<int, true>
	 */
	private array $tab_parents = [];

	/**
	 * Whether run_deferred_rollups() is hooked to `shutdown` yet.
	 *
	 * @var bool
	 */
	private bool $rollups_hooked = false;

	/**
	 * Waits for busy parents per queue, and their length in microseconds: one second in all.
	 */
	private const ROLLUP_WAITS   = 10;
	private const ROLLUP_WAIT_US = 100000;

	/**
	 * Variations whose stock status a products-list Quick/Bulk Edit just changed; blog id => parent id => variation id.
	 *
	 * WooCommerce saves each child, then fires the edit action for the parent only, whose handler reads this list.
	 *
	 * @var array<int, array<int, array<int, true>>>
	 */
	private array $quick_edit_children = [];

	/**
	 * Sync every variation a Variations-tab bulk action touched, then roll the sibling parents up once.
	 *
	 * @param string            $bulk_action Bulk action slug (unused - field diffing is value-based).
	 * @param array<mixed>      $data        Bulk action payload (unused).
	 * @param int|string        $product_id  Parent (variable) product ID.
	 * @param array<int|string> $variations  Affected variation IDs.
	 * @return void
	 */
	public function sync_after_bulk_variation_edit( $bulk_action, $data, $product_id, $variations ): void {
		unset( $bulk_action, $data, $product_id );

		$touched = [];

		foreach ( (array) $variations as $vid ) {
			$touched += $this->sync_variation_fields( (int) $vid, false );
		}

		if ( $touched !== [] ) {
			$this->rollup_now( array_keys( $touched ) );
		}
	}

	/**
	 * Copy products and variations whose prices and SKU were stored straight to post meta: no save listed them, so they are
	 * named here as its own changes, or a translation would send nothing.
	 *
	 * @internal For SquareFieldSync.
	 * @since 1.0.8.3
	 *
	 * @param array<int> $products   Product IDs.
	 * @param array<int> $variations Variation IDs.
	 * @return void
	 */
	public function sync_stored( array $products, array $variations ): void {
		$record = static fn( int $id, int $parent ): array => [
			'savers'    => array_fill_keys( self::SHARED_FIELDS, self::gate_user( $parent > 0 ? $parent : $id ) ),
			'changed'   => array_fill_keys( [ ...self::PRICE_KEYS, '_sku' ], true ),
			'variation' => $parent > 0,
			'parent'    => $parent,
			'claimed'   => false,
		];

		foreach ( $products as $id ) {
			// Named fields: a copy that already agrees is left alone, lookup row included.
			$this->sync_product_fields( $id, self::SHARED_FIELDS, $record( $id, 0 ) );
		}

		foreach ( $variations as $id ) {
			$parent = wp_get_post_parent_id( $id );

			if ( is_int( $parent ) && $parent > 0 ) {
				$this->crud_pending[ get_current_blog_id() ][ $id ] = $record( $id, $parent );
			}
		}

		$this->sync_after_bulk_variation_edit( '', [], 0, $variations );
	}

	/**
	 * Record the shared keys a WooCommerce save changed, for sync_after_crud_update().
	 *
	 * Runs in every product and variation save, order stock saves included, so a save without a shared field does no I/O.
	 *
	 * @param mixed $product       Product or variation being saved.
	 * @param mixed $updated_props Props whose stored value the save changed.
	 * @return void
	 */
	public function note_crud_update( $product, $updated_props = [] ): void {
		if ( $this->sync->writes_running() || ! is_array( $updated_props ) || [] === $updated_props ) {
			return;
		}

		$changed = array_intersect_key( self::CRUD_PROP_KEYS, array_flip( array_filter( $updated_props, 'is_string' ) ) );

		if ( [] === $changed || ! $product instanceof \WC_Product ) {
			return;
		}

		$product_id = (int) $product->get_id();

		if ( $product_id <= 0 ) {
			return;
		}

		// A captured, unreplayed relative stock statement: the save inside wc_update_product_stock(). The stock hooks own
		// its stock props; whatever else the same object changed (a tax class set before the call) syncs as usual.
		if ( $this->sync->has_stock_op( $product_id ) ) {
			$changed = array_diff_key( $changed, array_flip( InventorySync::STOCK_OP_PROPS ) );

			if ( [] === $changed ) {
				return;
			}
		}

		$claimed = isset( $this->flow_claims[ $product ] );

		unset( $this->flow_claims[ $product ] );

		// Derived state never pushes: variable/grouped prices and status come from children, a managed status from its quantity.
		// get_manage_stock() is WooCommerce's own test and reads 'parent' for a variation whose parent manages the stock.
		// Scheduled sales start and end on each copy by its own dates (WooCommerce below 10.5 clears dates and sale price).
		$derived_type = $product->is_type( [ 'variable', 'grouped' ] );
		$scheduled    = doing_action( 'woocommerce_scheduled_sales' );
		$keys         = [];

		foreach ( $changed as $prop => $prop_keys ) {
			if ( 'stock_status' === $prop && $product->get_manage_stock() ) {
				continue;
			}

			foreach ( $prop_keys as $key ) {
				$price = in_array( $key, self::PRICE_KEYS, true );

				if ( ( $scheduled && $price ) || ( $derived_type && ( $price || '_stock_status' === $key ) ) ) {
					continue;
				}

				$keys[ $key ] = true;
			}
		}

		if ( [] === $keys ) {
			return;
		}

		$blog      = get_current_blog_id();
		$variation = $product instanceof \WC_Product_Variation;
		$parent    = (int) $product->get_parent_id();
		$saver     = self::gate_user( $variation ? $parent : $product_id );
		$savers    = $this->crud_pending[ $blog ][ $product_id ]['savers'] ?? [];
		$own       = array_intersect_key( self::own_changes( $product, $changed ), $keys );

		foreach ( $keys as $key => $_ ) {
			$savers[ $key ] = $saver;
		}

		$this->crud_pending[ $blog ][ $product_id ] = [
			'savers'    => $savers,
			'changed'   => $own + ( $this->crud_pending[ $blog ][ $product_id ]['changed'] ?? [] ),
			'variation' => $variation,
			'parent'    => $parent,
			'claimed'   => $claimed,
		];
	}

	/**
	 * The shared keys a save changed itself. WooCommerce also reports a default it wrote for a missing row (not among the
	 * object's changes), and does not report the sale price it clears when a new regular price makes it invalid.
	 *
	 * @param \WC_Product                 $product Product or variation, its changes not yet applied.
	 * @param array<string, list<string>> $changed Reported prop => its keys.
	 * @return array<string, true>
	 */
	private static function own_changes( \WC_Product $product, array $changed ): array { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		$changes = (array) $product->get_changes(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$own     = [];

		foreach ( array_intersect_key( $changed, $changes ) as $prop => $keys ) {
			$own += array_fill_keys( isset( self::PRICE_PROP_KEYS[ $prop ] ) ? [ self::PRICE_PROP_KEYS[ $prop ], '_price' ] : $keys, true );
		}

		if ( isset( $own['_regular_price'] ) && '' === ( $changes['sale_price'] ?? null ) && '' !== ( ( (array) $product->get_data() )['sale_price'] ?? '' ) ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			$own['_sale_price'] = true;
		}

		return $own;
	}

	/**
	 * Copy the shared keys a finished WooCommerce save changed to the translation siblings.
	 *
	 * Inside an OWN_SYNC_FLOWS flow the record waits: the flow's full sync drops its own object's record, so nothing
	 * is copied twice, and flush_crud_updates() copies the rest.
	 *
	 * @param int|string $product_id Saved product or variation ID.
	 * @return void
	 */
	public function sync_after_crud_update( $product_id ): void {
		$product_id = (int) $product_id;
		$blog       = get_current_blog_id();

		// A save that announced a stock change it did not store fired no
		// set_stock action to consume the note.
		$this->sync->forget_stock_announcement( $product_id );

		// Nothing recorded, or the REST or import flow that claimed the save copies it.
		if ( $this->crud_pending[ $blog ][ $product_id ]['claimed'] ?? true ) {
			return;
		}

		// No flow is still running once the request is shutting down, even
		// when one ended in wp_die() and is still on the action stack.
		if ( $this->flow_depth() > 0 && ! doing_action( 'shutdown' ) ) {
			$this->crud_pending[ $blog ][ $product_id ]['waiting'] = true;

			// For a flow that never reaches its closing action.
			if ( ! $this->flush_hooked ) {
				add_action( 'shutdown', [ $this, 'flush_crud_updates' ], 4, 0 );
				$this->flush_hooked = true;
			}

			return;
		}

		$pending = $this->crud_pending[ $blog ][ $product_id ];

		$this->forget_record( $blog, $product_id );
		$this->apply_crud_record( $product_id, $pending );
	}

	/**
	 * Copy what one finished save recorded to the translation siblings.
	 *
	 * @param int          $product_id Saved product or variation ID.
	 * @param array<mixed> $pending    Its record.
	 * @phpstan-param SaveRecord $pending
	 * @return void
	 */
	private function apply_crud_record( int $product_id, array $pending ): void {
		$keys = array_keys( $pending['savers'] );

		// Both checks run before sync_*_fields() takes its first lock.
		if ( ! $this->prices_synced() ) {
			$keys = array_values( array_diff( $keys, self::PRICE_KEYS ) );
		}

		if ( ! $this->sync->sync_enabled() ) {
			$keys = array_values( array_intersect( $keys, self::TAX_KEYS ) );
		}

		if ( [] === $keys ) {
			return;
		}

		$anchor = $pending['variation'] ? $pending['parent'] : $product_id;
		$repo   = \PerfLocale\Plugin::get_instance()->group_repo();

		if ( $anchor <= 0 || count( $repo->get_translations( $anchor, ObjectType::Post ) ) <= 1 ) {
			return;
		}

		if ( ! $pending['variation'] ) {
			$this->sync_product_fields( $product_id, $keys, $pending );

			return;
		}

		$touched = $this->sync_variation_fields( $product_id, false, $keys, $pending );

		if ( [] !== $touched ) {
			$this->queue_sibling_rollups( array_keys( $touched ) );
		}
	}

	/**
	 * Drop what a create recorded: WooCommerce reports every prop of a new object as changed.
	 *
	 * The new object is a copy (translation clone, duplicate, added variation), not the record to follow.
	 *
	 * @param int|string $product_id Created product or variation ID.
	 * @return void
	 */
	public function forget_crud_update( $product_id ): void {
		$this->forget_record( get_current_blog_id(), (int) $product_id );
	}

	/**
	 * Take a product's save record off the list.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return SaveRecord|null
	 */
	private function take_record( int $product_id ): ?array {
		$blog   = get_current_blog_id();
		$record = $this->crud_pending[ $blog ][ $product_id ] ?? null;

		$this->forget_record( $blog, $product_id );

		return $record;
	}

	/**
	 * The group's default-language product, 0 when it has none or the default language is unknown.
	 *
	 * @internal Also ProductCsv's rule.
	 *
	 * @param array<mixed> $links The group's links.
	 * @return int
	 */
	public static function original( array $links ): int {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = $plugin->has( 'lang_repo' ) ? $plugin->lang_repo()->get_default() : null;
		$slug    = $default->slug ?? null;

		foreach ( is_string( $slug ) && '' !== $slug ? $links : [] as $link ) {
			if ( is_object( $link ) && ( $link->language_slug ?? null ) === $slug ) {
				return \PerfLocale\Util\Scalar::int( $link->object_id ?? 0 );
			}
		}

		return 0;
	}

	/**
	 * The fields a translation's save copies: those it changed itself (prices as one group) and the shared stock, so a
	 * value an earlier saver's rights held back never travels with a later save.
	 *
	 * @param array<string>        $fields  Synced meta keys.
	 * @param array<string, mixed> $changed Keys the save changed itself.
	 * @return list<string>
	 */
	private static function changed_fields( array $fields, array $changed ): array {
		$keys   = array_keys( $changed );
		$prices = [] === array_intersect( $keys, self::PRICE_KEYS ) ? [] : self::PRICE_KEYS;

		return array_values( array_intersect( $fields, array_merge( self::STOCK_KEYS, $prices, $keys ) ) );
	}

	/**
	 * Whether a translation's save leaves a copy's price group alone: a price key it did not change differs there, so the
	 * group would carry an older, maybe held, value.
	 *
	 * @param array<string, mixed>     $values  The saved product's values.
	 * @param array<string, mixed>     $current The copy's values.
	 * @param array<string, true>|null $changed Keys the save changed itself; null for the original, which copies every field.
	 * @return bool
	 */
	private static function holds_prices( array $values, array $current, ?array $changed ): bool {
		if ( null === $changed ) {
			return false;
		}

		foreach ( self::PRICE_PROP_KEYS as $key ) {
			if ( ! isset( $changed[ $key ] ) && array_key_exists( $key, $values ) && self::differs( $current[ $key ] ?? null, $values[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one of two products has only its children's prices (variable, grouped): update_post_meta() would replace those
	 * rows by one. Null when not read; the term cache is not asked, as a failed read there makes a product look simple.
	 *
	 * @param int $source_id Saved product.
	 * @param int $copy_id   Copy.
	 * @return bool|null
	 */
	private static function derives_price( int $source_id, int $copy_id ): ?bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$sql  = $wpdb->prepare( "SELECT tr.object_id, t.name FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type' INNER JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id IN (%d, %d)", $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $source_id, $copy_id );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		foreach ( $rows ?? [] as $row ) {
			if ( ! class_exists( \WC_Product_Factory::class ) ) {
				return null;
			}

			$class = \WC_Product_Factory::get_product_classname( \PerfLocale\Util\Scalar::int( $row['object_id'] ?? 0 ), sanitize_title( \PerfLocale\Util\Scalar::str( $row['name'] ?? '' ) ) );

			if ( is_string( $class ) && ( is_a( $class, 'WC_Product_Variable', true ) || is_a( $class, 'WC_Product_Grouped', true ) ) ) {
				return true;
			}
		}

		return null === $rows ? null : false;
	}

	/**
	 * Note a changed price a copy did not get, for the notice of the person who changed it.
	 *
	 * @param int                      $product_id Saved product (a variation's parent).
	 * @param string                   $field      Price key that differs on the copy.
	 * @param array<string, true>|null $changed    Keys the save changed itself.
	 * @param array<string, int>       $savers     Last saver per key.
	 * @return void
	 */
	private static function note_price_held( int $product_id, string $field, ?array $changed, array $savers ): void {
		$user = get_current_user_id();

		if ( $user > 0 && '_price' !== $field && isset( $changed[ $field ] ) && $user === ( $savers[ $field ] ?? 0 ) ) {
			self::notice( $product_id, self::NOTICE_PRICE );
		}
	}

	/**
	 * Add a save notice.
	 *
	 * @param int $product_id Saved product (a variation's parent).
	 * @param int $bit        One NOTICE_* bit.
	 * @return void
	 */
	private static function notice( int $product_id, int $bit ): void {
		$key = get_current_blog_id() . ':' . $product_id;

		self::$notices[ $key ] = ( self::$notices[ $key ] ?? 0 ) | $bit;
	}

	/**
	 * The hash a missed change is recorded with: another value there later, maybe a held one, is not that change.
	 *
	 * @param mixed $value Meta value.
	 * @return string
	 */
	private static function value_hash( mixed $value ): string {
		return md5( null === $value || is_scalar( $value ) ? (string) $value : serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Comparison only.
	}

	/**
	 * The recorded missed changes whose value is still the stored one.
	 *
	 * @param array<string, string> $missed Meta key => hash.
	 * @param array<string, mixed>  $values Stored values.
	 * @return array<string, true>
	 */
	private static function still_missed( array $missed, array $values ): array {
		$out = [];

		foreach ( $missed as $key => $hash ) {
			if ( array_key_exists( $key, $values ) && self::value_hash( $values[ $key ] ) === $hash ) {
				$out[ $key ] = true;
			}
		}

		return $out;
	}

	/**
	 * The fields of a missed change to record: tracking switched off, and non-stock ones, whose saver may edit the copy and the original. A change
	 * held back by rights is not recorded, so the original's next save aligns it.
	 *
	 * @param array<string, mixed> $values  Values that did not reach a copy.
	 * @param array<string, int>   $savers  Last saver per key.
	 * @param int                  $product Saved product (a variation's parent), for the notice.
	 * @param array<int, int>      $targets The missed copy and the original (0: none).
	 * @return array<string, string> Meta key => hash.
	 */
	private static function to_record( array $values, array $savers, int $product, array $targets ): array {
		$out = [];
		$may = [ 0 => true ];

		$skip = array_flip( self::STOCK_KEYS ) + [ '_price' => true ];

		if ( 'no' === ( $values['_manage_stock'] ?? '' ) ) {
			unset( $skip['_manage_stock'] );
		}

		foreach ( array_diff_key( $values, $skip ) as $key => $value ) {
			$saver         = $savers[ $key ] ?? -1;
			$may[ $saver ] = $may[ $saver ] ?? ( $saver > 0 && [] === array_filter( $targets, static fn( int $target ): bool => $target > 0 && ! \PerfLocale\Helper::user_can_edit_object( $target, $saver ) ) );

			if ( ! $may[ $saver ] ) {
				continue;
			}

			$out[ $key ] = self::value_hash( $value );

			if ( $saver > 0 && get_current_user_id() === $saver ) {
				self::notice( $product, self::NOTICE_MISSED );
			}
		}

		return $out;
	}

	/**
	 * What a save would have written to a copy another save holds the lock of; every field when its read fails.
	 *
	 * @param int                      $copy    Copy product or variation ID.
	 * @param array<string, mixed>     $values  The saved product's values.
	 * @param array<string, string>    $absent  Values of fields with no row.
	 * @param array<string, true>|null $changed Keys the save changed itself; null for the original.
	 * @return array<string, mixed>
	 */
	private static function unwritten( int $copy, array $values, array $absent, ?array $changed ): array {
		$current = self::stored_meta( $copy, array_keys( $values ), $absent );

		if ( null === $current ) {
			return $values;
		}

		if ( self::holds_prices( $values, $current, $changed ) ) {
			$values = array_diff_key( $values, array_flip( self::PRICE_KEYS ) );
		}

		return array_filter( $values, static fn( mixed $value, string $key ): bool => self::differs( $current[ $key ] ?? null, $value ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * The recorded missed changes a save of the original leaves on a translation: not what the save changed itself, prices
	 * as one group, and never the end of stock tracking.
	 *
	 * @param array<string, string> $missed  The translation's record: meta key => hash.
	 * @param array<string, mixed>  $current The translation's values.
	 * @param array<string, true>   $own     Keys the original's save changed itself.
	 * @return array<string, true>
	 */
	private static function protects( array $missed, array $current, array $own ): array {
		$kept = self::still_missed( $missed, $current );

		// Stock tracking follows the original: a translation that stayed untracked would sell without limit and end it everywhere.
		unset( $kept['_manage_stock'] );

		$prices = array_fill_keys( self::PRICE_KEYS, true );

		if ( [] !== array_intersect_key( $prices, $own ) ) {
			$kept = array_diff_key( $kept, $prices );
		} elseif ( [] !== array_intersect_key( $prices, $kept ) ) {
			$kept += $prices;
		}

		return array_diff_key( $kept, $own );
	}

	/**
	 * After a product's copies: record its changes that missed one, drop the recorded ones that reached them or are no
	 * longer its values. One held back by the saver's rights, or that failed, stays recorded.
	 *
	 * @param int                   $id     Saved product or variation ID.
	 * @param array<string, string> $was    Its record as read before the copies.
	 * @param array<string, mixed>  $values The values copied.
	 * @param array<string, mixed>  $held   Fields (keys) held back or failed on a copy.
	 * @param array<string, string> $lost   to_record() of the copies missed.
	 * @return void
	 */
	private static function settle( int $id, array $was, array $values, array $held, array $lost ): void {
		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::missed( $id, $lost, array_diff_key( $was, array_intersect_key( self::still_missed( $was, $values ), $held ) ) );
	}

	/**
	 * The meta keys a product save shares.
	 *
	 * @param int $product_id Saved product.
	 * @return list<string>
	 */
	private function product_fields( int $product_id ): array {
		$base_fields = self::SHARED_FIELDS;
		$price_keys  = self::PRICE_KEYS;

		// Exclude price fields if wc_sync_prices is disabled.
		if ( ! $this->prices_synced() ) {
			$base_fields = array_diff( $base_fields, $price_keys );
		}

		if ( ! $this->sync->sync_enabled() ) {
			$base_fields = array_intersect( $base_fields, self::TAX_KEYS );
		}

		// Not on a variable parent: WC keeps one _price row per child price there, and update_post_meta() would
		// collapse that min/max index. WC rebuilds them from the sibling's own variations.
		$product = wc_get_product( $product_id );

		if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
			$base_fields = array_diff( $base_fields, $price_keys );
		}

		/**
		 * Filter which meta keys are synced; one that is no WooCommerce product field is copied from the original only.
		 *
		 * @hook perflocale/woocommerce/synced_product_fields
		 */
		return \PerfLocale\Util\Scalar::strings( (array) apply_filters( 'perflocale/woocommerce/synced_product_fields', $base_fields, $product_id ) );
	}

	/**
	 * The meta keys a variation save shares.
	 *
	 * @param int $variation_id Saved variation.
	 * @return list<string>
	 */
	private function variation_fields( int $variation_id ): array {
		$fields = self::VARIATION_FIELDS;

		// The same wc_sync_prices opt-out as the product flow.
		if ( ! $this->prices_synced() ) {
			$fields = array_diff( $fields, self::PRICE_KEYS );
		}

		if ( ! $this->sync->sync_enabled() ) {
			$fields = array_intersect( $fields, self::TAX_KEYS );
		}

		/**
		 * Filter which variation meta keys are synced; one that is no WooCommerce product field is copied from the original only.
		 *
		 * @hook perflocale/woocommerce/synced_variation_fields
		 */
		return \PerfLocale\Util\Scalar::strings( (array) apply_filters( 'perflocale/woocommerce/synced_variation_fields', $fields, $variation_id ) );
	}

	/**
	 * Give a downloadable copy that has no files the source's files, limit and expiry: with the flag alone a customer pays
	 * and gets nothing. A copy's own files are never replaced.
	 *
	 * @param int                $source  Saved product or variation.
	 * @param int                $copy    Copy, under its lock.
	 * @param array<string, int> $savers  Last saver per key.
	 * @param int                $target  Copy product or variation parent.
	 * @param bool               $skipped Whether this user's change was held on this copy.
	 * @param array<int, bool>   $rights  As held_for().
	 * @return bool Whether files were written.
	 */
	private static function fill_downloads( int $source, int $copy, array $savers, int $target, bool &$skipped, array &$rights ): bool {
		$keys  = [ '_download_limit', '_download_expiry', '_downloadable_files' ];
		$own   = self::stored_meta( $copy, $keys );
		$files = null === $own || ! empty( $own['_downloadable_files'] ) ? null : self::stored_meta( $source, $keys );

		if ( empty( $files['_downloadable_files'] ) || self::held_for( '_downloadable', $savers, $target, $skipped, $rights ) ) {
			return false;
		}

		// The files last: without a stored limit or expiry they would sell without it, and until they are there the next copy
		// tries again. update_post_meta() is false for an equal value too.
		foreach ( $files as $key => $value ) {
			if ( self::differs( $own[ $key ] ?? null, $value ) && false === update_post_meta( $copy, $key, \PerfLocale\Helper::deep_slash( $value ) ) ) {
				self::skipped( [ $copy ], [ $key ] );

				return false;
			}
		}

		return true;
	}

	/**
	 * An import row without the values every language of its product shares under the current settings and filters.
	 *
	 * @param array<mixed> $data      Parsed row.
	 * @param int          $id        Product or variation.
	 * @param bool         $variation Whether it is a variation.
	 * @param int          $source    The original it follows.
	 * @param bool         $files     Whether the import has file columns; without them the row's limits are meant.
	 * @return array<mixed>
	 * @throws \RuntimeException When the files cannot be read.
	 */
	public function without_shared( array $data, int $id, bool $variation, int $source, bool $files = false ): array {
		$fields = $variation ? $this->variation_fields( $id ) : $this->product_fields( $id );

		// The stock hooks share the quantity whatever the field filters say.
		if ( $this->sync->sync_enabled() ) {
			unset( $data['stock_quantity'] );
		}

		foreach ( self::CRUD_PROP_KEYS as $prop => $keys ) {
			if ( in_array( self::PRICE_PROP_KEYS[ $prop ] ?? $keys[0], $fields, true ) ) {
				unset( $data[ $prop ] );
			}
		}

		if ( $files && in_array( '_downloadable', $fields, true ) && ! isset( $data['downloads'] ) ) {
			$data = self::without_lost_limits( $data, $id, $source );
		}

		// "Meta: _price" columns: WooCommerce hands an internal key to the prop's setter.
		if ( is_array( $data['meta_data'] ?? null ) ) {
			$data['meta_data'] = array_values( array_filter( $data['meta_data'], static fn( mixed $meta ): bool => ! is_array( $meta ) || ! in_array( $meta['key'] ?? null, $fields, true ) ) );
		}

		return $data;
	}

	/**
	 * A row with empty file cells and without a limit or expiry, for a translation that sells the original's files: it keeps
	 * the ones it has when the original has one too. The file can be older than fill_downloads().
	 *
	 * @param array<mixed> $data   Parsed row.
	 * @param int          $id     Product or variation.
	 * @param int          $source The original it follows.
	 * @return array<mixed>
	 * @throws \RuntimeException When the files cannot be read.
	 */
	private static function without_lost_limits( array $data, int $id, int $source ): array {
		// As set_download_limit() reads "unlimited".
		$unlimited = static fn( mixed $value ): bool => '' === $value || ( is_scalar( $value ) && -1 === (int) $value );
		$empty     = array_filter( [ 'download_limit', 'download_expiry' ], static fn( string $prop ): bool => $unlimited( $data[ $prop ] ?? null ) );

		if ( [] === $empty ) {
			return $data;
		}

		$keys = [ '_download_limit', '_download_expiry', '_downloadable_files' ];
		$own  = self::stored_meta( $id, $keys ) ?? ProductCsv::refuse_unread();

		if ( empty( $own['_downloadable_files'] ) ) {
			return $data;
		}

		$from = self::stored_meta( $source, $keys ) ?? ProductCsv::refuse_unread();
		// By URL: an import without file IDs gives the original's files new ones.
		$urls = static fn( mixed $files ): array => \PerfLocale\Util\Scalar::strings( array_column( (array) $files, 'file' ) );

		if ( [] !== array_diff( $urls( $own['_downloadable_files'] ), $urls( $from['_downloadable_files'] ) ) ) {
			return $data;
		}

		foreach ( $empty as $prop ) {
			if ( ! $unlimited( $from[ '_' . $prop ] ) ) {
				unset( $data[ $prop ] );
			}
		}

		return $data;
	}

	/**
	 * Record what a save changed itself when it could not start: another save holds the product's own lock.
	 *
	 * @param int                   $id     Saved product or variation ID.
	 * @param int                   $owner  Its product (a variation's parent, else itself).
	 * @param array<mixed>          $fields Synced meta keys.
	 * @param array<string, string> $absent Values of fields with no row.
	 * @param SaveRecord|null       $record The save's record.
	 * @return void
	 */
	private function note_missed_save( int $id, int $owner, array $fields, array $absent, ?array $record ): void {
		$keys = array_values( array_diff( array_intersect( array_keys( $record['changed'] ?? [] ), array_filter( $fields, 'is_string' ) ), self::STOCK_KEYS, [ '_price' ] ) );

		if ( null === $record || [] === $keys ) {
			return;
		}

		$links = \PerfLocale\Plugin::get_instance()->group_repo()->get_translations( $owner, ObjectType::Post );

		if ( count( $links ) <= 1 || $this->sync->is_sync_opted_out( $id, $id === $owner ? 0 : $owner ) ) {
			return;
		}

		$values = self::stored_meta( $id, $keys, $absent );

		if ( null !== $values ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::missed( $id, self::to_record( $values, $record['savers'], $owner, [ self::original( $links ) ] ) );
		}
	}

	/**
	 * What the current user's saves in this request did not copy, for the save notice.
	 *
	 * @param int $product_id Saved product, or 0 for any (Bulk Edit).
	 * @return int NOTICE_* bits.
	 */
	public static function save_notices( int $product_id = 0 ): int {
		$found = 0 === $product_id ? self::$notices : [ self::$notices[ get_current_blog_id() . ':' . $product_id ] ?? 0 ];

		return array_reduce( $found, static fn( int $bits, int $more ): int => $bits | $more, 0 );
	}

	/**
	 * Drop one save record, and its blog's bucket once that is empty.
	 *
	 * @param int $blog       Blog ID.
	 * @param int $product_id Product or variation ID.
	 * @return void
	 */
	private function forget_record( int $blog, int $product_id ): void {
		unset( $this->crud_pending[ $blog ][ $product_id ] );

		if ( [] === ( $this->crud_pending[ $blog ] ?? null ) ) {
			unset( $this->crud_pending[ $blog ] );
		}
	}

	/**
	 * How many flows with their own sync (OWN_SYNC_FLOWS) are running.
	 *
	 * @return int
	 */
	private function flow_depth(): int {
		global $wp_current_filter;

		$depth = 0;

		foreach ( (array) $wp_current_filter as $hook ) {
			if ( is_string( $hook ) && isset( self::OWN_SYNC_FLOWS[ $hook ] ) ) {
				++$depth;
			}
		}

		return $depth;
	}

	/**
	 * Copy the records left waiting inside a flow, once the flow's own handlers have run.
	 *
	 * Hooked last on each flow's closing action and to `shutdown`; a nested flow leaves the flush to the outer one.
	 *
	 * @return void
	 */
	public function flush_crud_updates(): void {
		if ( [] === $this->crud_pending ) {
			return;
		}

		if ( $this->flow_depth() > 1 && ! doing_action( 'shutdown' ) ) {
			return;
		}

		foreach ( $this->crud_pending as $blog_id => $records ) {
			$ready = array_filter( $records, static fn( array $record ): bool => ! empty( $record['waiting'] ) );

			if ( [] === $ready ) {
				continue;
			}

			foreach ( array_keys( $ready ) as $id ) {
				$this->forget_record( (int) $blog_id, (int) $id );
			}

			$switch = is_multisite() && (int) $blog_id !== get_current_blog_id();

			if ( $switch ) {
				switch_to_blog( (int) $blog_id );
			}

			try {
				foreach ( $ready as $id => $record ) {
					$this->apply_crud_record( (int) $id, $record );
				}
			} finally {
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * End of a translation's creation: drop what the copy and its variations recorded, then flush the rest.
	 *
	 * The copy is built from the product it translates and must push nothing back to it.
	 *
	 * @param int|string $new_id      ID of the translation just created.
	 * @param mixed      $object_type 'post' or 'term'.
	 * @return void
	 */
	public function finish_translation_flow( $new_id, $object_type = '' ): void {
		$blog   = get_current_blog_id();
		$new_id = (int) $new_id;

		if ( 'post' === $object_type && $new_id > 0 ) {
			foreach ( $this->crud_pending[ $blog ] ?? [] as $id => $record ) {
				if ( (int) $id === $new_id || $record['parent'] === $new_id ) {
					$this->forget_record( $blog, (int) $id );
				}
			}
		}

		$this->flush_crud_updates();
	}

	/**
	 * Mark the object a REST or CSV-importer flow is about to save; the flow syncs it right after.
	 *
	 * @param mixed $product Object the flow will save.
	 * @return mixed The same object, untouched.
	 */
	public function claim_for_flow( $product ) {
		if ( $product instanceof \WC_Product ) {
			$this->flow_claims[ $product ] = true;
		}

		return $product;
	}

	/**
	 * Roll each queued sibling parent up once.
	 *
	 * Hooked to `shutdown`, as WooCommerce defers the edited parent's rollup; the queue empties first, so a rerun is a no-op.
	 *
	 * @return void
	 */
	public function run_deferred_rollups(): void {
		$queue                  = $this->deferred_rollups;
		$this->deferred_rollups = [];
		$waits                  = self::ROLLUP_WAITS;

		foreach ( $queue as $blog_id => $parents ) {
			$switch = is_multisite() && (int) $blog_id !== get_current_blog_id();

			if ( $switch ) {
				switch_to_blog( (int) $blog_id );
			}

			try {
				$busy = $this->rollup_sibling_parents( array_keys( $parents ) );

				// Another request's rollup may have read the variations before this one's sale: no later save repairs that.
				while ( [] !== $busy && $waits > 0 ) {
					if ( self::ROLLUP_WAITS === $waits-- ) {
						self::finish_response();
					}

					usleep( self::ROLLUP_WAIT_US );

					$busy = $this->rollup_sibling_parents( $busy );
				}

				if ( [] !== $busy && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf( 'PerfLocale InventorySync: stock status of parents #%s not rolled up, another request held them', implode( ', #', $busy ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG only.
				}
			} finally {
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Send the response before a wait on `shutdown` (core flushed its buffers at priority 1), as wp-cron.php does.
	 *
	 * @return void
	 */
	private static function finish_response(): void {
		if ( ! doing_action( 'shutdown' ) ) {
			return;
		}

		// Later shutdown work (WooCommerce's session save) must not end with the closed connection.
		ignore_user_abort( true );

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * Queue sibling parents for one rollup each at the end of the request, not one per variation save.
	 *
	 * Rolled up at once while switched to another blog (the queue must not outlive the switch) or during shutdown.
	 *
	 * @param array<int, int> $parent_ids Sibling parent IDs.
	 * @return void
	 */
	public function queue_sibling_rollups( array $parent_ids ): void {
		if ( ( is_multisite() && ms_is_switched() ) || doing_action( 'shutdown' ) ) {
			$this->rollup_sibling_parents( $parent_ids );

			return;
		}

		$blog = get_current_blog_id();

		foreach ( $parent_ids as $parent_id ) {
			$this->deferred_rollups[ $blog ][ (int) $parent_id ] = true;
		}

		if ( ! $this->rollups_hooked ) {
			add_action( 'shutdown', [ $this, 'run_deferred_rollups' ], 5 );
			$this->rollups_hooked = true;
		}
	}

	/**
	 * Whether WooCommerce's own request of the Variations tab saves one variation after another now.
	 *
	 * Not while anyone listens to the notice sent per variation, or to this action after the sync: the parent is rolled up
	 * before they read it.
	 *
	 * @return bool
	 */
	private static function in_variations_tab(): bool {
		$hooks = $GLOBALS['wp_filter'] ?? null;
		$hook  = is_array( $hooks ) ? $hooks['woocommerce_save_product_variation'] ?? null : null;
		$now   = $hook instanceof \WP_Hook ? (int) $hook->current_priority() : 0;

		// WP_Hook keeps its priorities sorted.
		if ( $hook instanceof \WP_Hook && ( (int) array_key_last( $hook->callbacks ) > $now || count( $hook->callbacks[ $now ] ?? [] ) > 1 ) ) {
			return false;
		}

		return doing_action( 'wp_ajax_woocommerce_save_variations' ) && doing_action( 'woocommerce_save_product_variation' )
			&& ! has_action( 'perflocale/woocommerce/inventory_synced' ) && ! ( is_multisite() && ms_is_switched() );
	}

	/**
	 * Hold parents back until the action after WooCommerce's save loop; a loop that ends early leaves them to `shutdown`.
	 *
	 * @param array<int, int> $parent_ids Sibling parent IDs.
	 * @return void
	 */
	private function hold_tab_parents( array $parent_ids ): void {
		$this->queue_sibling_rollups( $parent_ids );
		$this->tab_parents += array_fill_keys( $parent_ids, true );

		// First, so that whoever exports a parent there reads the new one.
		add_action( 'woocommerce_ajax_save_product_variations', [ $this, 'settle_tab_parents' ], PHP_INT_MIN, 0 );
	}

	/**
	 * Have the rollup read this parent as stored: against an older copy WooCommerce sees no change and skips the write.
	 * Called under the parent's lock, as another request's rollup may have ended just before.
	 *
	 * @param int $parent_id Sibling parent ID.
	 * @return void
	 */
	private static function read_parent_again( int $parent_id ): void {
		wp_cache_delete( $parent_id, 'post_meta' );

		require_once __DIR__ . '/OptOutMemo.php';
		OptOutMemo::forget_objects( [ $parent_id ] );
	}

	/**
	 * Roll each held parent up once; a busy or failed one stays queued for `shutdown`.
	 *
	 * @internal
	 *
	 * @throws \Throwable The first one a rollup threw, after the other parents.
	 * @return void
	 */
	public function settle_tab_parents(): void {
		$blog    = get_current_blog_id();
		$parents = array_keys( $this->tab_parents );
		$thrown  = null;

		foreach ( $parents as $parent_id ) {
			try {
				if ( [] === $this->rollup_sibling_parents( [ $parent_id ] ) ) {
					unset( $this->deferred_rollups[ $blog ][ $parent_id ], $this->tab_parents[ $parent_id ] );
				}
			} catch ( \Throwable $e ) {
				$thrown ??= $e;
			}
		}

		if ( null !== $thrown ) {
			throw $thrown;
		}
	}

	/**
	 * The catalog terms of the statuses this sync changed; the class is loaded only when one was.
	 *
	 * @return void
	 */
	private static function write_terms(): void {
		if ( class_exists( StockStatusTerm::class, false ) ) {
			StockStatusTerm::drain();
		}
	}

	/**
	 * Whether the price keys take part in the sync (the wc_sync_prices setting).
	 *
	 * @return bool
	 */
	private function prices_synced(): bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		return ! $plugin->has( 'settings' ) || (bool) $plugin->get( 'settings' )->get( 'wc_sync_prices', true );
	}

	/**
	 * The source's values of the fields to copy, or null when the read failed (nothing may be copied then).
	 *
	 * When a copy re-derives stock status, `_stock_status` comes last, so
	 * keeps_own_status() sees the sibling's `_manage_stock` as just copied.
	 *
	 * @param int                   $source_id Source product or variation ID.
	 * @param array<int, mixed>     $fields    Meta keys to copy.
	 * @param bool                  $derive    Whether the copy re-derives stock status.
	 * @param array<string, string> $absent    Key => value it reads as when the source has no row.
	 * @return array<string, mixed>|null Meta key => value.
	 */
	private function read_source_values( int $source_id, array $fields, bool $derive, array $absent = [] ): ?array {
		$values = self::stored_meta( $source_id, \PerfLocale\Util\Scalar::strings( $fields ), $absent );

		if ( null !== $values && $derive && array_key_exists( '_stock_status', $values ) ) {
			$status = $values['_stock_status'];

			unset( $values['_stock_status'] );

			$values['_stock_status'] = $status;
		}

		return $values;
	}

	/**
	 * $keys of a post as get_post_meta( $id, $key, true ) reads them, from this statement's own rows, past the meta
	 * cache: after a failed SELECT core caches no meta for the post (meta.php update_meta_cache()), which reads as ''.
	 * Null when the read failed.
	 *
	 * @param int                   $post_id Post ID.
	 * @param string[]              $keys    Meta keys (at least one).
	 * @param array<string, string> $absent  Key => value it reads as when the post has no row (else the metadata default).
	 * @param array<string, true>   $present Set to the keys the post has a row for.
	 * @phpstan-param list<string> $keys
	 * @param-out array<string, true> $present
	 * @return array<string, mixed>|null Key => value, in $keys order.
	 */
	private static function stored_meta( int $post_id, array $keys, array $absent = [], ?array &$present = [] ): ?array {
		$wpdb   = $GLOBALS['wpdb'] ?? null;
		$values = array_fill_keys( $keys, '' );

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s per key.
		$sql  = $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id', $wpdb->postmeta, $post_id, ...$keys );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$stored = [];

		foreach ( $rows as $row ) {
			$key = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';

			// The first row per key, as core; the collation also matches other case or trailing spaces.
			if ( array_key_exists( $key, $values ) && ! array_key_exists( $key, $stored ) ) {
				$raw            = $row['meta_value'] ?? null;
				$stored[ $key ] = is_string( $raw ) ? maybe_unserialize( $raw ) : $raw;
			}
		}

		$present = array_fill_keys( array_keys( $stored ), true );

		// As get_metadata(): the short-circuit filter first, then the stored value (or $absent), then the metadata default for null.
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter (get_metadata_raw()).
			$check = apply_filters( 'get_post_metadata', null, $post_id, $key, true, 'post' );
			$value = null !== $check ? ( is_array( $check ) ? ( $check[0] ?? null ) : $check ) : ( array_key_exists( $key, $stored ) ? $stored[ $key ] : ( $absent[ $key ] ?? null ) );

			$values[ $key ] = $value ?? get_metadata_default( 'post', $post_id, $key, true );
		}

		return $values;
	}

	/**
	 * Whether a copy leaves a sibling's `_stock_status` alone: a stock-managed sibling derives it from its own quantity.
	 *
	 * @param bool   $derive     Whether the copy re-derives stock status.
	 * @param string $field      Meta key about to be copied.
	 * @param int    $sibling_id Sibling product or variation ID.
	 * @return bool
	 */
	private function keeps_own_status( bool $derive, string $field, int $sibling_id ): bool {
		return $derive && '_stock_status' === $field && 'yes' === (string) get_post_meta( $sibling_id, '_manage_stock', true );
	}

	/**
	 * Whether a copy manages its stock as stored; null when unreadable.
	 *
	 * @param int $sibling_id Copy product or variation ID.
	 * @return bool|null
	 */
	private static function manages_stock( int $sibling_id ): ?bool {
		$stored = self::stored_meta( $sibling_id, [ '_manage_stock' ] );

		return null === $stored ? null : 'yes' === $stored['_manage_stock'];
	}

	/**
	 * Whether a field stays unwritten on a copy whose stock setting is unknown; the copy is marked for Check stock, which
	 * compares managed quantities only: a held-back setting or status waits for the next full save of the source. A
	 * status re-derived from the copy's own quantity (refresh_derived_stock_status()) can still change.
	 *
	 * @param bool|null $manages manages_stock().
	 * @param string    $field   Meta key.
	 * @param int       $copy    Copy product or variation ID.
	 * @return bool
	 */
	private static function ownership_unknown( ?bool $manages, string $field, int $copy ): bool {
		if ( null !== $manages || ! in_array( $field, self::OWNERSHIP_KEYS, true ) ) {
			return false;
		}

		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::note( [ $copy ] );

		return true;
	}

	/**
	 * Mark the copies of a save whose source could not be read, as OptOutMemo::read() does: for Check stock, and on the
	 * tax list when the save shares tax fields.
	 *
	 * @param array<mixed> $ids       Group members.
	 * @param int          $source_id The saved product or variation.
	 * @param array<mixed> $fields    The save's fields.
	 * @return void
	 */
	private static function note_unread( array $ids, int $source_id, array $fields ): void {
		$copies = array_values( array_diff( array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ), [ 0, $source_id ] ) );

		self::skipped( $copies, $fields );
	}

	/**
	 * Mark copies a save could not bring in step on $fields: for Check stock for other fields, on the tax list for tax ones.
	 *
	 * @param list<int>    $copies Copy product or variation IDs.
	 * @param array<mixed> $fields The fields not copied.
	 * @return void
	 */
	private static function skipped( array $copies, array $fields ): void {
		$fields = array_filter( $fields, 'is_string' );

		if ( [] === $copies || [] === $fields ) {
			return;
		}

		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::note( [] === array_diff( $fields, self::TAX_KEYS ) ? [] : $copies );
		self::mark( $copies, $fields );
	}

	/**
	 * Whether a save writes only to the copies its saver may edit, and that saver (negated: the host refuses the saved
	 * product, so no copy). Orders, checkout, cron and WP-CLI without a user update every copy (owner L-7863 Q8).
	 *
	 * @internal Also CatalogTermSync's rule.
	 *
	 * @param int $product_id Saved product (a variation's parent).
	 * @return array{0: bool, 1: int}
	 */
	public static function rights_gate( int $product_id ): array {
		$saver = \PerfLocale\Util\ObjectPermission::saver( $product_id );

		return [ 0 !== $saver, $saver ];
	}

	/**
	 * The saver whose rights apply (negated: no copy), or zero for an ungated save.
	 *
	 * @param int $product_id Saved product (a variation's parent).
	 * @return int
	 */
	private static function gate_user( int $product_id ): int {
		return self::rights_gate( $product_id )[1];
	}

	/**
	 * Check a differing field under the copy lock. Only the affected saver can receive a notice.
	 *
	 * @param string             $field         Meta key.
	 * @param array<string, int> $savers        Last saver per key.
	 * @param int                $target_parent Copy product or variation parent.
	 * @param bool               $skipped       Whether this user's change was held on this copy.
	 * @param array<int, bool>   $rights        Saver => may edit, for this locked pass only (each ask switches user).
	 * @return bool
	 */
	private static function held_for( string $field, array $savers, int $target_parent, bool &$skipped, array &$rights ): bool {
		if ( in_array( $field, self::STOCK_KEYS, true ) ) {
			return false;
		}

		$user = $savers[ $field ] ?? null;

		if ( null === $user ) {
			return true;
		}

		if ( 0 === $user ) {
			return false;
		}

		// The host refused the saved product: no copy (ObjectPermission::saver()).
		if ( $user < 0 ) {
			$skipped = $skipped || get_current_user_id() === -$user;

			return true;
		}

		$rights[ $user ] ??= \PerfLocale\Helper::user_can_edit_object( $target_parent, $user );

		if ( $rights[ $user ] ) {
			return false;
		}

		$skipped = $skipped || get_current_user_id() === $user;

		return true;
	}

	/**
	 * Whether two meta values differ: scalars as the text meta stores, anything else serialized.
	 *
	 * @param mixed $a One value.
	 * @param mixed $b The other.
	 * @return bool
	 */
	private static function differs( mixed $a, mixed $b ): bool {
		if ( ( null === $a || is_scalar( $a ) ) && ( null === $b || is_scalar( $b ) ) ) {
			return (string) $a !== (string) $b;
		}

		return serialize( $a ) !== serialize( $b ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Comparison only.
	}

	/**
	 * Mark copies a save could not bring in step on tax fields, for Site Health and Check stock (StockDriftFlag's tax list).
	 *
	 * @param list<int>         $copies Copy product or variation IDs.
	 * @param array<int|string> $fields The fields it could not copy.
	 * @return void
	 */
	private static function mark( array $copies, array $fields ): void {
		if ( [] === $copies || [] === array_intersect( $fields, self::TAX_KEYS ) ) {
			return;
		}

		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::note( [], [], $copies );
	}

	/**
	 * Clear a copy from StockDriftFlag's tax list once this save copied every tax field in $need to it (none failed or held).
	 * Before the lookup refresh, which marks it again when it fails; true when it was listed, so its row is rebuilt.
	 *
	 * @param int                                          $copy   Copy product or variation ID.
	 * @param array<string,mixed>                          $values The save's source values.
	 * @param list<string>                                 $failed Fields whose write failed.
	 * @param array<string,true>                           $held   Fields the saver's rights held back.
	 * @param list<string>                                 $need   The tax fields this kind of product shares.
	 * @param array{count: int, last: int, tax: list<int>} $seen   tax_seen() before the copy lock.
	 * @return bool
	 */
	private static function unmark( int $copy, array $values, array $failed, array $held, array $need, array $seen ): bool {
		if ( [] !== array_diff( $need, array_keys( $values ) ) || [] !== array_intersect( $need, $failed ) || [] !== array_intersect_key( $held, array_flip( $need ) ) ) {
			return false;
		}

		require_once __DIR__ . '/StockDriftFlag.php';

		return StockDriftFlag::clear_tax( [ $copy ], $seen );
	}

	/**
	 * The drift flag, read before a copy's lock: a mark from a request that misses that lock comes later, so unmark() keeps it.
	 *
	 * @return array{count: int, last: int, ids: list<int>, refresh: list<int>, tax: list<int>, missed: array<int, array<string, string>>}
	 */
	private static function tax_seen(): array {
		require_once __DIR__ . '/StockDriftFlag.php';

		return StockDriftFlag::read();
	}

	/**
	 * A copy's values of $fields, read checked under its lock, or null (the copy is then marked, skipped(), and left alone): the meta
	 * cache can hold '' after a failed SELECT, and update_post_meta() compares against it. Drops that cache for the writes.
	 *
	 * @param int                   $copy    Copy product or variation ID.
	 * @param list<string>          $fields  Meta keys.
	 * @param array<string, string> $absent  Values of fields with no row (VARIATION_ABSENT).
	 * @param array<string, true>   $present Set to the fields the copy has a row for.
	 * @param-out array<string, true> $present
	 * @return array<string, mixed>|null
	 */
	private static function copy_values( int $copy, array $fields, array $absent, ?array &$present = [] ): ?array {
		$present = [];
		$current = [] === $fields ? [] : self::stored_meta( $copy, $fields, $absent, $present );

		if ( null === $current ) {
			self::skipped( [ $copy ], $fields );

			return null;
		}

		wp_cache_delete( $copy, 'post_meta' );

		return $current;
	}

	/**
	 * Copy shared physical fields to all language variants of a product: every field from the original, from a translation
	 * only what its save changed itself, and the shared stock.
	 *
	 * @param int                     $product_id Post ID of the saved product.
	 * @param array<int, string>|null $only_keys  Copy only these synced fields (a code save passes its changed keys); null: all.
	 * @param SaveRecord|null         $record     The save's record; a full copy takes the pending one.
	 * @return void
	 */
	public function sync_product_fields( int $product_id, ?array $only_keys = null, ?array $record = null ): void {
		// A full copy covers whatever a save of this product recorded.
		if ( null === $only_keys ) {
			$record = $this->take_record( $product_id );
		}

		// Cross-request lock: one INSERT on the UNIQUE option_name wins, the other request returns.
		if ( ! Lock::acquire( $this->sync->lock_name( $product_id ), InventorySync::LOCK_TTL_OUTER ) ) {
			$this->note_missed_save( $product_id, $product_id, $this->product_fields( $product_id ), [], $record );

			return;
		}

		$this->sync->begin_writes();

		try {
			$fields = $this->product_fields( $product_id );

			if ( null !== $only_keys ) {
				$fields = array_values( array_intersect( $fields, $only_keys ) );
			}

			if ( empty( $fields ) ) {
				return;
			}

			// A stock-managed sibling never takes the source's `_stock_status`: it re-derives it from its own quantity.
			// A full copy re-derives only where a stock field differs, so an in-sync sibling costs no query.
			$derive = [] !== array_intersect( $fields, [ '_manage_stock', '_backorders', '_stock_status' ] );

			$repo         = \PerfLocale\Plugin::get_instance()->group_repo();
			$translations = $repo->get_translations( $product_id, ObjectType::Post );

			// No sibling translations - nothing to sync.
			if ( count( $translations ) <= 1 ) {
				return;
			}

			$original     = self::original( $translations );
			$changed_keys = $product_id === $original ? null : ( $record['changed'] ?? [] );

			// A full copy also sends this translation's earlier changes that missed a copy.
			$flag   = null === $changed_keys || null !== $only_keys ? null : self::tax_seen();
			$missed = $flag['missed'][ $product_id ] ?? [];
			$fields = null === $changed_keys ? $fields : self::changed_fields( $fields, $changed_keys + $missed );

			if ( [] === $fields ) {
				return;
			}

			// The saved product's and the copies' flags as stored now, right before the writes (never a kept one).
			require_once __DIR__ . '/OptOutMemo.php';
			$stored = OptOutMemo::read( array_column( $translations, 'object_id' ) );

			if ( null === $stored || $this->sync->is_sync_opted_out( $product_id, 0, $stored ) ) {
				return;
			}

			// Collect meta values from the canonical (saved) product once; a failed read copies nothing (CODING-RULES A).
			$values = $this->read_source_values( $product_id, $fields, $derive );

			if ( null === $values ) {
				self::note_unread( array_column( $translations, 'object_id' ), $product_id, $fields );

				return;
			}

			$synced_ids = [];
			$savers     = null === $only_keys && null === $changed_keys ? null : ( $record['savers'] ?? null );
			$savers   ??= array_fill_keys( array_keys( $values ), self::gate_user( $product_id ) );
			$lost       = [];
			$held_any   = [];

			if ( null !== $changed_keys && [] !== $missed ) {
				$changed_keys += self::still_missed( $missed, $values );
				$values        = array_intersect_key( $values, array_fill_keys( self::changed_fields( array_keys( $values ), $changed_keys ), true ) );
				$savers       += array_fill_keys( array_keys( $values ), self::gate_user( $product_id ) );

				if ( [] === $values ) {
					self::settle( $product_id, $missed, [], [], [] );

					return;
				}
			}

			foreach ( $translations as $link ) {
				$sibling_id = (int) $link->object_id;

				if ( $sibling_id === $product_id || $this->sync->is_sync_opted_out( $sibling_id, 0, $stored ) ) {
					continue;
				}

				$seen   = null !== $flag && [] === array_intersect( self::TAX_KEYS, array_keys( $values ) ) ? $flag : self::tax_seen();
				$flag ??= $seen;

				// The sibling lock stops hooks fired by these writes from re-entering; a held one means another request syncs it,
				// maybe from another copy: marked, as this save's values may not reach it.
				if ( ! Lock::acquire( $this->sync->lock_name( $sibling_id ), InventorySync::LOCK_TTL_INNER ) ) {
					$own       = ( $changed_keys ?? [] ) + ( $record['changed'] ?? [] ) + self::still_missed( $seen['missed'][ $product_id ] ?? [], $values );
					$unwritten = self::recordable( self::unwritten( $sibling_id, $values, [], $changed_keys ), $own );

					// The tax list tells to save the original, which would undo a change that missed the original.
					if ( $sibling_id !== $original ) {
						self::mark( [ $sibling_id ], array_keys( $values ) );
						$unwritten = array_diff_key( $unwritten, array_flip( self::TAX_KEYS ) );
					}

					$lost += self::to_record( $unwritten, $savers, $product_id, [ $sibling_id, $original ] );
					continue;
				}

				try {
					$changed = false;
					$failed  = [];
					$present = [];
					$current = self::copy_values( $sibling_id, array_keys( $values ), [], $present );

					if ( null === $current ) {
						$held_any += $values;
						continue;
					}

					// A sibling that manages its stock, before and after this copy, owns `_stock`: only the stock hooks write it.
					// An absolute copy would overwrite an order's decrement not yet relayed to the source, losing that sale.
					// See docs-ai/11-code-rationale.md, "InventoryFieldSync: owned stock quantity".
					$manages = self::manages_stock( $sibling_id );
					$owned   = true === $manages
						&& ( ! array_key_exists( '_manage_stock', $values ) || 'yes' === $values['_manage_stock'] );

					$rederive       = null !== $only_keys;
					$stock_written  = false;
					$manage_written = false;
					$skipped        = false;
					$rights         = [];
					$held           = [];
					$priced         = array_filter( array_intersect( self::PRICE_KEYS, array_keys( $values ) ), static fn( string $key ): bool => self::differs( $current[ $key ] ?? null, $values[ $key ] ) );
					$derives        = [] === $priced ? false : self::derives_price( $product_id, $sibling_id );
					$hold_prices    = self::holds_prices( $values, $current, $changed_keys );
					$kept           = null === $changed_keys ? self::protects( $seen['missed'][ $sibling_id ] ?? [], $current, $record['changed'] ?? [] ) : [];
					$kept          += self::never_set( $values, $current, ( $changed_keys ?? [] ) + ( $record['changed'] ?? [] ) + self::still_missed( $seen['missed'][ $product_id ] ?? [], $values ) );

					foreach ( $values as $field => $value ) {
						if ( ( $owned && '_stock' === $field ) || self::ownership_unknown( $manages, (string) $field, $sibling_id ) ) {
							continue;
						}

						// Skip equal values (update_post_meta() returns false for them too); a missing `_tax_class` row is written,
						// as WooCommerce stores one for every product (must_exist_meta_keys).
						if ( ! self::differs( $current[ $field ] ?? null, $value ) && ( '_tax_class' !== $field || isset( $present[ $field ] ) ) ) {
							continue;
						}

						if ( isset( $kept[ $field ] ) || self::held_for( (string) $field, $savers, $sibling_id, $skipped, $rights ) ) {
							$held[ (string) $field ] = true;
							continue;
						}

						if ( false !== $derives && in_array( $field, $priced, true ) ) {
							$failed = null === $derives ? [ ...$failed, $field ] : $failed;
							continue;
						}

						if ( $hold_prices && in_array( $field, self::PRICE_KEYS, true ) ) {
							self::note_price_held( $product_id, (string) $field, $changed_keys, $savers );
							continue;
						}

						if ( in_array( $field, [ '_stock', '_stock_status', '_manage_stock', '_backorders' ], true ) ) {
							$rederive = true;
						}

						if ( $this->keeps_own_status( $derive, (string) $field, $sibling_id ) ) {
							continue;
						}

						// update_post_meta() unslashes; the value read from the
						// source is unslashed, so it is slashed for the write.
						// The value differs in the database, so false is a failed write.
						if ( false === update_post_meta( $sibling_id, $field, \PerfLocale\Helper::deep_slash( $value ) ) ) {
							$failed[] = $field;
							continue;
						}

						$changed = true;

						if ( '_stock' === $field ) {
							$stock_written = true;
						} elseif ( '_manage_stock' === $field ) {
							$manage_written = true;
						} elseif ( '_stock_status' === $field ) {
							StockStatusTerm::later( $sibling_id );
						}
					}

					if ( 'yes' === ( $values['_downloadable'] ?? '' ) && ! isset( $held['_downloadable'] ) && ! in_array( '_downloadable', $failed, true ) && self::fill_downloads( $product_id, $sibling_id, $savers, $sibling_id, $skipped, $rights ) ) {
						$changed = true;
					}

					if ( $skipped && \PerfLocale\Helper::user_can_view_object( $sibling_id ) ) {
						\PerfLocale\Translation\ContentSync::note_rights_skip( $product_id, $sibling_id );
					}

					self::skipped( [ $sibling_id ], $failed );
					$held_any += $held + array_flip( $failed );

					if ( null === $changed_keys && isset( $seen['missed'][ $sibling_id ] ) ) {
						self::settle( $sibling_id, array_diff_key( array_intersect_key( $seen['missed'][ $sibling_id ], $values ), array_flip( $failed ) ), $current, $held, [] );
					}

					$listed = self::unmark( $sibling_id, $values, $failed, $held, self::TAX_KEYS, $seen );

					if ( $derive && $rederive && $this->sync->refresh_derived_stock_status( $sibling_id ) ) {
						$changed = true;
					}

					// A partial copy counts a sibling only when it wrote something or it was on the tax list.
					if ( null !== $only_keys && ! $changed && ! $listed ) {
						continue;
					}

					// Raw meta writes bypass WC's change tracking: rebuild the lookup row under the held sibling lock.
					// Only a `_stock` write re-sets the quantity; a full copy that wrote `_manage_stock` sets the stock columns too.
					$this->sync->refresh_product_lookup( $sibling_id, $stock_written, null === $only_keys && $manage_written );

					// The copied setting can have made the sibling stock-managed;
					// its lookup row then needs its own quantity and status.
					if ( $derive && null !== $only_keys && 'yes' === (string) get_post_meta( $sibling_id, '_manage_stock', true ) ) {
						$this->sync->refresh_stock_lookup_columns( $sibling_id );
					}

					if ( [] === $failed ) {
						$synced_ids[] = $sibling_id;
					}
				} finally {
					Lock::release( $this->sync->lock_name( $sibling_id ) );
				}
			}

			if ( null !== $flag ) {
				$was = $flag['missed'][ $product_id ] ?? [];
				self::settle( $product_id, null === $only_keys ? $was : array_intersect_key( $was, $changed_keys ?? $values ), $values, $held_any, $lost );
			}

			if ( ! empty( $synced_ids ) ) {
				/**
				 * Fires after inventory sync completes.
				 *
				 * @hook perflocale/woocommerce/inventory_synced
				 */
				do_action( 'perflocale/woocommerce/inventory_synced', $product_id, $synced_ids, $fields );
			}
		} finally {
			$this->sync->end_writes();
			Lock::release( $this->sync->lock_name( $product_id ) );
			self::write_terms();
		}
	}

	/**
	 * Trigger sync when a product is saved via the WooCommerce REST API.
	 *
	 * @param \WC_Product $product Saved product object.
	 * @return void
	 */
	public function sync_on_rest_save( \WC_Product $product ): void {
		unset( $this->flow_claims[ $product ] );

		$this->sync_product_fields( $product->get_id() );
	}

	/**
	 * Trigger the variation field sync for REST variation saves.
	 *
	 * @param \WC_Product $variation Saved variation object.
	 * @return void
	 */
	public function sync_on_rest_variation_save( \WC_Product $variation ): void {
		unset( $this->flow_claims[ $variation ] );

		$this->sync_variation_fields( $variation->get_id() );
	}

	/**
	 * Trigger sync after a products-list Quick Edit / Bulk Edit save.
	 *
	 * @param \WC_Product $product Saved product.
	 * @return void
	 */
	public function sync_on_quick_or_bulk_edit( \WC_Product $product ): void {
		// Bulk Edit's stock change fires set_stock, which normally consumed the delta; taking it again lets none outlive this save.
		$this->sync->take_stock_delta( $product->get_id() );

		$this->sync_product_fields( $product->get_id() );

		// The parent copy carries only its derived status: sync each variation this edit changed, then roll the sibling
		// parents up once so their status comes from their own children again.
		$blog       = get_current_blog_id();
		$product_id = $product->get_id();
		$children   = $this->quick_edit_children[ $blog ][ $product_id ] ?? [];

		unset( $this->quick_edit_children[ $blog ][ $product_id ] );

		if ( [] === $children ) {
			return;
		}

		// An untranslated product has no sibling variations. Checking here
		// keeps each child's sync from taking its lock only to find that out.
		$repo = \PerfLocale\Plugin::get_instance()->group_repo();

		if ( count( $repo->get_translations( \PerfLocale\Util\Scalar::int( $product_id ), ObjectType::Post ) ) <= 1 ) {
			return;
		}

		$touched = [];

		foreach ( array_keys( $children ) as $variation_id ) {
			$touched += $this->sync_variation_fields( (int) $variation_id, false );
		}

		if ( [] !== $touched ) {
			$this->rollup_now( array_keys( $touched ) );
		}
	}

	/**
	 * Record a variation whose stock status a Quick/Bulk Edit of its parent changed, for sync_on_quick_or_bulk_edit().
	 * InventorySync::note_quick_edit_child() calls it inside those edits only.
	 *
	 * Only one that does not manage stock: a managed variation's status follows its quantity, which the stock hooks sync.
	 *
	 * @param int|string $variation_id Variation ID.
	 * @param mixed      $status       New stock status (unused; the sync reads the saved meta).
	 * @param mixed      $variation    Saved variation object.
	 * @return void
	 */
	public function note_quick_edit_child( $variation_id, $status = '', $variation = null ): void {
		unset( $status );

		if ( ! $variation instanceof \WC_Product_Variation ) {
			$variation = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $variation_id ) : null;
		}

		if ( ! $variation instanceof \WC_Product_Variation || $variation->managing_stock() ) {
			return;
		}

		$parent_id = $variation->get_parent_id();

		if ( $parent_id <= 0 ) {
			return;
		}

		$this->quick_edit_children[ get_current_blog_id() ][ $parent_id ][ $variation->get_id() ] = true;
	}

	/**
	 * Trigger sync for a product or variation row written by the WooCommerce CSV importer.
	 *
	 * A translated catalog syncs siblings per row; perflocale/woocommerce/sync_on_import can skip that for a later resync.
	 *
	 * @param \WC_Product          $product Imported product object.
	 * @param array<string, mixed> $data    Row data (ProductCsv's decision travels in it).
	 * @return void
	 */
	public function sync_on_import( $product, $data = [] ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$id = (int) $product->get_id();
		unset( $this->flow_claims[ $product ] );

		if ( ! self::syncs_import( $product ) ) {
			$this->forget_record( get_current_blog_id(), $id );

			return;
		}

		// A row of an importer that skips WooCommerce's own row filters has no ProductCsv.
		$csv = class_exists( ProductCsv::class, false );

		if ( $csv && ProductCsv::settle_row( $this->sync, $product, $data ) ) {
			$this->forget_record( get_current_blog_id(), $id );
		} elseif ( $product instanceof \WC_Product_Variation ) {
			$this->sync_variation_fields( $id );
		} else {
			$this->sync_product_fields( $id );
		}

		if ( $csv ) {
			ProductCsv::settle_freed( $this->sync, $product );
		}
	}

	/**
	 * A variation's own attributes.
	 *
	 * @internal Also ProductCsv's.
	 *
	 * @param object $variation Variation.
	 * @return array<string, string>
	 */
	public static function attributes( object $variation ): array {
		$out = [];

		foreach ( method_exists( $variation, 'get_attributes' ) ? (array) $variation->get_attributes() : [] as $name => $value ) {
			$out[ (string) $name ] = \PerfLocale\Util\Scalar::str( $value );
		}

		return $out;
	}

	/**
	 * Whether a CSV import row of this product takes part in the sync.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return bool
	 */
	public static function syncs_import( \WC_Product $product ): bool { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		/**
		 * Return false to skip sibling sync during CSV imports; a translation's row then keeps its own prices and stock too.
		 * Asked before the save with the stored product (a translation's row only) and after it with the imported one.
		 *
		 * @hook perflocale/woocommerce/sync_on_import
		 */
		return (bool) apply_filters( 'perflocale/woocommerce/sync_on_import', true, $product );
	}

	/**
	 * Copy an edited variation's shared fields to the matching variation of each sibling parent, then roll those up.
	 *
	 * Matched as in the order stock path: exact attribute set under the linked parent, a diverged sibling skipped, never guessed.
	 * The source parent is left alone: WC's own save runs WC_Product_Variable::sync() for it.
	 *
	 * @param int                     $variation_id   Saved variation ID.
	 * @param bool                    $rollup_parents Roll touched sibling parents up inline (bulk edit passes false, rolls up once).
	 * @param array<int, string>|null $only_keys      Copy only these synced fields (a code save passes its changed keys); null: all.
	 * @param SaveRecord|null         $record         The save's record; a full copy takes the pending one.
	 * @param int                     $only_copy      Write this copy only, its own stock quantity too (take_from()); 0: every copy.
	 * @param bool                    $keep_stock     With $only_copy: leave its own stock quantity, as in a copy to all.
	 * @return array<int, true> Touched sibling parent IDs (keys).
	 */
	public function sync_variation_fields( int $variation_id, bool $rollup_parents = true, ?array $only_keys = null, ?array $record = null, int $only_copy = 0, bool $keep_stock = false ): array {
		if ( null === $only_keys && 0 === $only_copy && class_exists( ProductCsv::class, false ) && ProductCsv::take_settled( $variation_id ) ) {
			return [];
		}

		// A full copy covers whatever a save of this variation recorded.
		if ( null === $only_keys && 0 === $only_copy ) {
			$record = $this->take_record( $variation_id );
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return [];
		}

		$variation = wc_get_product( $variation_id );

		if ( ! $variation instanceof \WC_Product_Variation ) {
			return [];
		}

		$parent_id = $variation->get_parent_id();

		if ( $parent_id <= 0 ) {
			return [];
		}

		if ( ! Lock::acquire( $this->sync->lock_name( $variation_id ), InventorySync::LOCK_TTL_OUTER ) ) {
			$this->note_missed_save( $variation_id, \PerfLocale\Util\Scalar::int( $parent_id ), $this->variation_fields( $variation_id ), self::VARIATION_ABSENT, $record );

			return [];
		}

		$this->sync->begin_writes();

		try {
			$fields = 0 === $only_copy ? $this->variation_fields( $variation_id ) : $this->filled_fields( $variation_id ) ?? $this->variation_fields( $variation_id );

			if ( null !== $only_keys ) {
				$fields = array_values( array_intersect( $fields, $only_keys ) );
			}

			if ( empty( $fields ) ) {
				return [];
			}

			// See sync_product_fields(): a stock-managed sibling keeps the
			// status its own quantity gives it.
			$derive = 0 !== $only_copy || [] !== array_intersect( $fields, [ '_manage_stock', '_backorders', '_stock_status' ] );

			$repo        = \PerfLocale\Plugin::get_instance()->group_repo();
			$parent_sibs = $repo->get_translations( \PerfLocale\Util\Scalar::int( $parent_id ), ObjectType::Post );

			if ( count( $parent_sibs ) <= 1 ) {
				return [];
			}

			$original     = self::original( $parent_sibs );
			$changed_keys = 0 !== $only_copy || \PerfLocale\Util\Scalar::int( $parent_id ) === $original ? null : ( $record['changed'] ?? [] );

			// A full copy also sends this translation's earlier changes that missed a copy.
			$flag   = null === $changed_keys || null !== $only_keys ? null : self::tax_seen();
			$missed = $flag['missed'][ $variation_id ] ?? [];
			$fields = null === $changed_keys ? $fields : self::changed_fields( $fields, $changed_keys + $missed );

			if ( [] === $fields ) {
				return [];
			}

			$saved_parent    = \PerfLocale\Util\Scalar::int( $parent_id );
			$synced_ids      = [];
			$touched_parents = [];
			$in_tab          = $rollup_parents && self::in_variations_tab();
			$copy_parents    = array_values( array_diff( array_map( static fn( mixed $link ): int => is_object( $link ) ? \PerfLocale\Util\Scalar::int( $link->object_id ?? 0 ) : 0, $parent_sibs ), [ $saved_parent ] ) );

			// Before anything is matched, as in the stock path: another process may have changed the kept matches.
			require_once __DIR__ . '/OptOutMemo.php';
			$this->sync->match_with_current_epochs( [ $saved_parent, ...$copy_parents ], null, $variation_id );
			$src_attrs = $this->sync->normalise_variation_attrs( self::attributes( $variation ), $saved_parent );

			// As in sync_variation_stock(): the copy parents matched and the flags as stored now. A variation opt-out
			// blocks incoming writes too.
			[ $stored, $matched, $src_attrs, $unsure ] = OptOutMemo::match( $this->sync, $copy_parents, $src_attrs, [], $variation_id, $saved_parent );

			if ( null === $stored || $this->sync->is_sync_opted_out( $variation_id, is_int( $parent_id ) ? $parent_id : null, $stored ) ) {
				return [];
			}

			// Not written: a translation's own change is on record, and the original's next save sends every value.
			if ( [] !== $unsure ) {
				self::skipped( $unsure, $fields );
				$this->note_missed_save( $variation_id, $saved_parent, $fields, self::VARIATION_ABSENT, $record );
			}

			$values = $this->read_source_values( $variation_id, $fields, $derive, self::VARIATION_ABSENT );

			if ( null === $values ) {
				self::note_unread( array_values( $matched ), $variation_id, $fields );

				return [];
			}

			// A variation is edited through its product: the rights are the copy product's (as WooCommerce's screen).
			$savers       = null === $only_keys && null === $changed_keys ? null : ( $record['savers'] ?? null );
			$savers     ??= array_fill_keys( array_keys( $values ), 0 === $only_copy ? self::gate_user( $saved_parent ) : 0 );
			$lost         = [];
			$held_any     = [];

			if ( null !== $changed_keys && [] !== $missed ) {
				$changed_keys += self::still_missed( $missed, $values );
				$values        = array_intersect_key( $values, array_fill_keys( self::changed_fields( array_keys( $values ), $changed_keys ), true ) );
				$savers       += array_fill_keys( array_keys( $values ), self::gate_user( $saved_parent ) );

				if ( [] === $values ) {
					self::settle( $variation_id, $missed, [], [], [] );

					return [];
				}
			}

			$sends = $this->drives( $variation );

			foreach ( $matched as $sib_parent_id => $sib_variation_id ) {
				if ( $sib_variation_id <= 0 || $sib_variation_id === $variation_id || ( 0 !== $only_copy && $sib_variation_id !== $only_copy ) || $this->sync->is_sync_opted_out( $sib_parent_id, 0, $stored ) || $this->sync->is_sync_opted_out( $sib_variation_id, $sib_parent_id, $stored ) ) {
					continue;
				}

				if ( ! $sends ) {
					self::mark( [ $sib_variation_id ], array_keys( $values ) );
					continue;
				}

				$seen   = null !== $flag && [] === array_intersect( self::TAX_KEYS, array_keys( $values ) ) ? $flag : self::tax_seen();
				$flag ??= $seen;

				if ( ! Lock::acquire( $this->sync->lock_name( $sib_variation_id ), InventorySync::LOCK_TTL_INNER ) ) {
					$own       = ( $changed_keys ?? [] ) + ( $record['changed'] ?? [] ) + self::still_missed( $seen['missed'][ $variation_id ] ?? [], $values );
					$unwritten = self::recordable( self::unwritten( $sib_variation_id, $values, self::VARIATION_ABSENT, $changed_keys ), $own );

					// The tax list tells to save the original, which would undo a change that missed the original.
					if ( $sib_parent_id !== $original ) {
						self::mark( [ $sib_variation_id ], array_keys( $values ) );
						$unwritten = array_diff_key( $unwritten, array_flip( self::TAX_KEYS ) );
					}

					$lost += self::to_record( $unwritten, $savers, $saved_parent, [ $sib_parent_id, $original ] );
					continue;
				}

				try {
					$changed = false;
					$failed  = [];
					$current = self::copy_values( $sib_variation_id, array_keys( $values ), self::VARIATION_ABSENT );

					if ( null === $current ) {
						$held_any += $values;
						continue;
					}

					// See sync_product_fields(): a sibling that manages its stock owns `_stock`.
					// A parent-managed variation stores 'no' here and takes the source's value.
					$manages = self::manages_stock( $sib_variation_id );
					$owned   = ( 0 === $only_copy || $keep_stock ) && true === $manages
						&& ( ! array_key_exists( '_manage_stock', $values ) || 'yes' === $values['_manage_stock'] );

					$rederive       = null !== $only_keys;
					$stock_written  = false;
					$manage_written = false;
					$skipped        = false;
					$rights         = [];
					$held           = [];
					$hold_prices    = self::holds_prices( $values, $current, $changed_keys );
					$kept           = null === $changed_keys && 0 === $only_copy ? self::protects( $seen['missed'][ $sib_variation_id ] ?? [], $current, $record['changed'] ?? [] ) : [];
					// What an earlier save emptied counts as emptied too, when it is on record as missed.
					$kept += self::never_set( $values, $current, ( $changed_keys ?? [] ) + ( $record['changed'] ?? [] ) + ( 0 === $only_copy ? self::still_missed( $seen['missed'][ $variation_id ] ?? [], $values ) : [] ) );

					foreach ( $values as $field => $value ) {
						if ( ( $owned && '_stock' === $field ) || self::ownership_unknown( $manages, (string) $field, $sib_variation_id ) ) {
							continue;
						}

						// Skip equal values: update_post_meta() returns false for them too.
						if ( ! self::differs( $current[ $field ] ?? null, $value ) ) {
							continue;
						}

						if ( isset( $kept[ $field ] ) || self::held_for( (string) $field, $savers, $sib_parent_id, $skipped, $rights ) ) {
							$held[ (string) $field ] = true;
							continue;
						}

						if ( $hold_prices && in_array( $field, self::PRICE_KEYS, true ) ) {
							self::note_price_held( $saved_parent, (string) $field, $changed_keys, $savers );
							continue;
						}

						if ( in_array( $field, [ '_stock', '_stock_status', '_manage_stock', '_backorders' ], true ) ) {
							$rederive = true;
						}

						if ( $this->keeps_own_status( $derive, (string) $field, $sib_variation_id ) ) {
							continue;
						}

						// update_post_meta() unslashes; the value read from the
						// source is unslashed, so it is slashed for the write.
						// The value differs in the database, so false is a failed write.
						if ( false === update_post_meta( $sib_variation_id, $field, \PerfLocale\Helper::deep_slash( $value ) ) ) {
							$failed[] = $field;
							continue;
						}

						$changed = true;

						if ( '_stock' === $field ) {
							$stock_written = true;
						} elseif ( '_manage_stock' === $field ) {
							$manage_written = true;
						} elseif ( '_stock_status' === $field ) {
							StockStatusTerm::later( $sib_variation_id );
						}
					}

					if ( 'yes' === ( $values['_downloadable'] ?? '' ) && ! isset( $held['_downloadable'] ) && ! in_array( '_downloadable', $failed, true ) && self::fill_downloads( $variation_id, $sib_variation_id, $savers, $sib_parent_id, $skipped, $rights ) ) {
						$changed = true;
					}

					if ( $skipped && \PerfLocale\Helper::user_can_view_object( $sib_parent_id ) ) {
						\PerfLocale\Translation\ContentSync::note_rights_skip( $saved_parent, $sib_parent_id );
					}

					self::skipped( [ $sib_variation_id ], $failed );
					$held_any += $held + array_flip( $failed );

					if ( null === $changed_keys && isset( $seen['missed'][ $sib_variation_id ] ) ) {
						self::settle( $sib_variation_id, array_diff_key( array_intersect_key( $seen['missed'][ $sib_variation_id ], $values ), array_flip( $failed ) ), $current, $held, [] );
					}

					$listed = self::unmark( $sib_variation_id, $values, $failed, $held, [ '_tax_class' ], $seen );

					if ( $derive && $rederive && $this->sync->refresh_derived_stock_status( $sib_variation_id ) ) {
						$changed = true;
					}

					if ( ! $changed && ! $listed ) {
						continue;
					}

					// Raw meta writes bypass WC's change tracking: rebuild the lookup row as in sync_product_fields().
					$this->sync->refresh_product_lookup( $sib_variation_id, $stock_written, null === $only_keys && $manage_written );

					if ( $derive && null !== $only_keys && 'yes' === (string) get_post_meta( $sib_variation_id, '_manage_stock', true ) ) {
						$this->sync->refresh_stock_lookup_columns( $sib_variation_id );
					}

					if ( [] === $failed ) {
						$synced_ids[] = $sib_variation_id;
					}

					$touched_parents[ $sib_parent_id ] = true;
				} finally {
					Lock::release( $this->sync->lock_name( $sib_variation_id ) );
				}
			}

			if ( null !== $flag && 0 === $only_copy ) {
				$was = $flag['missed'][ $variation_id ] ?? [];
				self::settle( $variation_id, null === $only_keys ? $was : array_intersect_key( $was, $changed_keys ?? $values ), $values, $held_any, $lost );
			}

			if ( $rollup_parents && $touched_parents !== [] ) {
				$in_tab ? $this->hold_tab_parents( array_keys( $touched_parents ) ) : $this->rollup_now( array_keys( $touched_parents ) );
			}

			if ( ! empty( $synced_ids ) ) {
				/**
				 * Fires after inventory sync completes.
				 *
				 * @hook perflocale/woocommerce/inventory_synced
				 */
				do_action( 'perflocale/woocommerce/inventory_synced', $variation_id, $synced_ids, $fields );
			}

			return $touched_parents;
		} finally {
			$this->sync->end_writes();
			Lock::release( $this->sync->lock_name( $variation_id ) );
			self::write_terms();
		}
	}

	/**
	 * Give a translation's variation that matches one of the original for the first time the values filled in there; no other
	 * language is written. Whoever saved it may edit it, so no further right is asked.
	 *
	 * @param int  $source     Variation of the original.
	 * @param int  $copy       The translation's variation.
	 * @param int  $parent     Its product.
	 * @param bool $keep_stock Whether it had a stock number of its own before (ProductCsv::keeps_stock()): sales may be in it, so it stays.
	 * @return bool Whether both are in step, a kept number aside; if not, "Check stock" is told.
	 */
	public function take_from( int $source, int $copy, int $parent, bool $keep_stock = false ): bool {
		$fields   = $this->filled_fields( $source );
		$unread   = null === $fields;
		$fields ??= $this->variation_fields( $source );
		$typed    = [] === $fields ? [] : self::stored_meta( $copy, $fields, self::VARIATION_ABSENT );

		// Twice: a sale of the original between the read and the write.
		for ( $try = 0; $try < 2; ++$try ) {
			$this->queue_sibling_rollups( array_keys( $this->sync_variation_fields( $source, false, null, null, $copy, $keep_stock ) ) );

			$values  = [] === $fields ? [] : self::stored_meta( $source, $fields, self::VARIATION_ABSENT );
			$current = [] === $fields ? [] : self::stored_meta( $copy, $fields, self::VARIATION_ABSENT );
			$kept    = $keep_stock && 'yes' === ( $current['_manage_stock'] ?? '' ) ? [ '_stock' => true ] : [];

			if ( ! $unread && null !== $values && null !== $current && [] === array_diff_key( self::out_of_step( $values, $current ), $kept, self::never_set( $values, $current, [] ) ) ) {
				if ( null !== $typed && [] !== array_diff( array_intersect_key( array_diff_key( self::out_of_step( $values, $typed ), $kept, self::never_set( $values, $typed, [] ) ), array_flip( self::TYPED_KEYS ) ), [ '' ] ) ) {
					self::tell_replaced( [] !== $kept );
				}

				if ( [] !== $kept ) {
					self::note_kept_stock( $copy, $source );
				}

				return true;
			}
		}

		require_once __DIR__ . '/StockDriftFlag.php';
		StockDriftFlag::note( [ $copy ] );

		return false;
	}

	/**
	 * What take_from() fills in: a managed quantity too, which the stock hooks share whatever the field filter says.
	 *
	 * @param int $source Variation of the original.
	 * @return list<string>|null Null when it could not be read whether the original manages a quantity.
	 */
	private function filled_fields( int $source ): ?array {
		$fields = $this->variation_fields( $source );

		if ( in_array( '_stock', $fields, true ) || ! $this->sync->sync_enabled() ) {
			return $fields;
		}

		$number = self::stock_number( $source );

		return null === $number ? null : ( '' === $number ? $fields : [ '_stock', ...$fields ] );
	}

	/**
	 * The managed stock number of a variation as stored.
	 *
	 * @param int $id Variation.
	 * @return string|null '' when it manages none, null when unreadable.
	 */
	public static function stock_number( int $id ): ?string {
		$stored = self::stored_meta( $id, [ '_manage_stock', '_stock' ] );

		return null === $stored ? null : ( 'yes' === $stored['_manage_stock'] && is_numeric( $stored['_stock'] ) ? (string) (float) $stored['_stock'] : '' );
	}

	/**
	 * Tell "Check stock" of a kept number that differs from the original's: the shop owner decides which one is right.
	 *
	 * @param int $copy   The translation's variation.
	 * @param int $source Variation of the original.
	 * @return void
	 */
	public static function note_kept_stock( int $copy, int $source ): void {
		$number = self::stock_number( $source );

		// An original that tracks nothing has no number to compare.
		if ( '' !== $number && ( null === $number || self::stock_number( $copy ) !== $number ) ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( [ $copy ] );
		}
	}

	/**
	 * The match_sibling_variation() answer when no other child of $parent_id has the signature, or none that can be bought; -1 when one does.
	 *
	 * @param InventorySync         $sync      The stock mirror.
	 * @param int                   $parent_id Parent (variable) product id.
	 * @param array<string, string> $src_attrs Normalised source variation attributes.
	 * @return int Child variation id, 0 for none, -1 for two or more.
	 */
	public static function match_unique_variation( InventorySync $sync, int $parent_id, array $src_attrs ): int {
		$id = $sync->match_sibling_variation( $parent_id, $src_attrs );

		return $id > 0 && true === ( InventorySync::$variation_dups[ get_current_blog_id() ][ $parent_id ][ (string) wp_json_encode( $src_attrs ) ] ?? null ) ? -1 : $id;
	}

	/**
	 * Whether a product's kept map stands after a save of this variation: it names the variation for the attributes stored now, and
	 * no signature belongs to two (else the children's order, which a save can change, decides). Only in the Variations tab, which
	 * saves them one after another: a long process may meet rows written past WordPress.
	 *
	 * @internal For InventorySync::forget_variation_map().
	 *
	 * @param int $variation_id Saved variation.
	 * @param int $parent_id    Its product.
	 * @return bool
	 */
	public function map_stands( int $variation_id, int $parent_id ): bool {
		if ( ! doing_action( 'wp_ajax_woocommerce_save_variations' ) ) {
			return false;
		}

		$blog = get_current_blog_id();
		$map  = InventorySync::$variation_maps[ $blog ][ $parent_id ] ?? [];

		return [] !== $map && [] === ( InventorySync::$variation_dups[ $blog ][ $parent_id ] ?? null )
			&& $variation_id === ( $map[ (string) $this->sync->variation_signature( $variation_id, $parent_id ) ] ?? 0 );
	}

	/**
	 * Whether a variation sets the shared fields and the stock of the other languages: of several with the same attributes
	 * the one saved or set last does, but not one the product no longer offers beside one it does (VariationDouble).
	 *
	 * @param \WC_Product_Variation $variation Saved variation, or the one whose stock was set.
	 * @return bool
	 */
	public function drives( \WC_Product_Variation $variation ): bool { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		$parent = \PerfLocale\Util\Scalar::int( $variation->get_parent_id() ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$attrs  = $this->sync->normalise_variation_attrs( self::attributes( $variation ), $parent );

		return $this->sync->match_sibling_variation( $parent, $attrs ) === \PerfLocale\Util\Scalar::int( $variation->get_id() ) // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			|| false !== ( InventorySync::$variation_dups[ get_current_blog_id() ][ $parent ][ (string) wp_json_encode( $attrs ) ] ?? null );
	}

	/**
	 * What of a missed copy goes on record. Never filled in is not emptied: on record, the next save would empty the copy.
	 *
	 * @param array<string, mixed> $unwritten unwritten().
	 * @param array<string, true>  $own       Keys the save changed itself, or that are on record already.
	 * @return array<string, mixed>
	 */
	private static function recordable( array $unwritten, array $own ): array {
		return array_filter( $unwritten, static fn( mixed $value, string $key ): bool => isset( $own[ $key ] ) || ( '' !== $value && '_manage_stock' !== $key ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Fields never filled in on the source, which leave a filled one of the copy alone unless the save itself emptied them.
	 * Prices and stock are one thing each. Without either the variation is as created, and its other fields are no choice.
	 *
	 * @param array<string, mixed> $values  The source's values.
	 * @param array<string, mixed> $current The copy's.
	 * @param array<string, true>  $own     Keys the save changed itself.
	 * @return array<string, true>
	 */
	private static function never_set( array $values, array $current, array $own ): array {
		$blank = static fn( array $of, string $key ): bool => '' === ( $of[ $key ] ?? '' );
		$price = $blank( $values, '_regular_price' ) && $blank( $values, '_sale_price' );
		// A mirrored sale leaves a number on one that tracks nothing.
		$stock = $blank( $values, '_stock' ) || 'yes' !== ( $values['_manage_stock'] ?? 'yes' );
		$out   = [];

		if ( $price && $stock && isset( $values['_regular_price'], $values['_stock'] ) ) {
			// An empty tax class is a choice: WooCommerce's Standard.
			$new = [ '_tax_class' => 'parent' ] + array_fill_keys( [ '_virtual', '_downloadable' ], 'no' ) + array_fill_keys( array_keys( $values ), '' );
			$out = array_diff_key( array_fill_keys( array_keys( array_intersect_assoc( array_filter( $values, static fn( mixed $value ): bool => null === $value || is_scalar( $value ) ), $new ) ), true ), array_flip( self::PRICE_KEYS ), array_flip( self::STOCK_KEYS ) );
		}

		if ( $price && [] === array_intersect_key( $own, array_flip( self::PRICE_KEYS ) ) && ! ( $blank( $current, '_regular_price' ) && $blank( $current, '_sale_price' ) ) ) {
			$out += array_fill_keys( self::PRICE_KEYS, true );
		}

		if ( $stock && ! isset( $own['_manage_stock'] ) && 'yes' === ( $current['_manage_stock'] ?? '' ) && ! $blank( $current, '_stock' ) ) {
			$out += array_fill_keys( self::STOCK_KEYS, true );
		}

		return array_diff_key( $out, $own );
	}

	/**
	 * A copy's values that are not the source's. A managed status follows its own quantity; WooCommerce below 10.8 stores
	 * a quantity as 8.000000.
	 *
	 * @param array<string, mixed> $values  The source's values.
	 * @param array<string, mixed> $current The copy's.
	 * @return array<string, string>
	 */
	private static function out_of_step( array $values, array $current ): array {
		if ( 'yes' === ( $values['_manage_stock'] ?? '' ) ) {
			unset( $values['_stock_status'] );
		}

		if ( is_numeric( $values['_stock'] ?? null ) && is_numeric( $current['_stock'] ?? null ) && (float) $values['_stock'] === (float) $current['_stock'] ) {
			unset( $values['_stock'] );
		}

		$out = [];

		foreach ( $values as $key => $value ) {
			if ( self::differs( $current[ $key ] ?? null, $value ) ) {
				$out[ $key ] = \PerfLocale\Util\Scalar::str( $current[ $key ] ?? '' );
			}
		}

		return $out;
	}

	/**
	 * Tell the person on the product screen that typed values were replaced, where WooCommerce lists what it did not save.
	 *
	 * @param bool $stock_kept Whether the variation kept its own stock.
	 * @return void
	 */
	private static function tell_replaced( bool $stock_kept ): void {
		if ( ! doing_action( 'wp_ajax_woocommerce_save_variations' ) || ! class_exists( \WC_Admin_Meta_Boxes::class, false ) ) {
			return;
		}

		$text = $stock_kept
			? esc_html__( 'The original product already has this variation, so the values filled in there, such as the price, were used instead of the ones you entered.', 'perflocale' )
			: esc_html__( 'The original product already has this variation, so the values filled in there, such as price and stock, were used instead of the ones you entered.', 'perflocale' );

		if ( ! in_array( $text, (array) \WC_Admin_Meta_Boxes::$meta_box_errors, true ) ) {
			\WC_Admin_Meta_Boxes::add_error( $text );
		}
	}

	/**
	 * rollup_sibling_parents() at once; a parent another request holds is tried again at the end of this request.
	 *
	 * @param array<int, int> $parent_ids Sibling parent IDs.
	 * @return void
	 */
	private function rollup_now( array $parent_ids ): void {
		$busy = $this->rollup_sibling_parents( $parent_ids );

		// queue_sibling_rollups() runs at once in the two cases left out.
		if ( [] !== $busy && ! doing_action( 'shutdown' ) && ! ( is_multisite() && ms_is_switched() ) ) {
			$this->queue_sibling_rollups( $busy );
		}
	}

	/**
	 * Rebuild the derived aggregates of sibling variable parents whose children were just synced.
	 *
	 * Locked so a hook fired inside the rollup bails. A parent another request holds is skipped and returned:
	 * run_deferred_rollups() tries it again.
	 *
	 * @param array<int, int> $parent_ids Sibling parent IDs to roll up.
	 * @return list<int> Parents skipped as busy.
	 */
	private function rollup_sibling_parents( array $parent_ids ): array {
		$busy = [];

		foreach ( $parent_ids as $sib_parent_id ) {
			$sib_parent_id = (int) $sib_parent_id;

			if ( $sib_parent_id <= 0 ) {
				continue;
			}

			if ( ! Lock::acquire( $this->sync->lock_name( $sib_parent_id ), InventorySync::LOCK_TTL_INNER ) ) {
				$busy[] = $sib_parent_id;
				continue;
			}

			$this->sync->begin_writes();

			try {
				self::read_parent_again( $sib_parent_id );
				\WC_Product_Variable::sync( $sib_parent_id );

				if ( function_exists( 'wc_delete_product_transients' ) ) {
					wc_delete_product_transients( $sib_parent_id );
				}
			} finally {
				$this->sync->end_writes();
				Lock::release( $this->sync->lock_name( $sib_parent_id ) );
			}
		}

		return $busy;
	}
}
