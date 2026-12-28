<?php
/**
 * PerfLocale WooCommerce addon: product writes, loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product writes of the WooCommerce addon: what a new product translation copies (type, catalog terms, variations,
 * lookup row), machine translation of variation texts, and the shared-SKU sibling check.
 */
final class PerfLocaleWooCommerceProducts {

	/**
	 * Product type mirror_product_type() gave each translation created in this request.
	 * Keyed "<blog id>:<post id>"; refresh_copy_lookup_row() reads and clears it.
	 *
	 * @var array<string, string>
	 */
	private array $created_product_types = [];

	/**
	 * Products per site-estimate read: bounds the variation texts held at once, as core chunks ID lists.
	 *
	 * @var int
	 */
	private const ESTIMATE_CHUNK = 100;

	/**
	 * The addon's term translation manager.
	 *
	 * @var \Closure(): \PerfLocale\Translation\TermTranslationManager
	 */
	private \Closure $term_manager;

	/**
	 * Constructor.
	 *
	 * @param \Closure(): \PerfLocale\Translation\TermTranslationManager $term_manager The addon's term translation manager.
	 */
	public function __construct( \Closure $term_manager ) {
		$this->term_manager = $term_manager;
	}

	/**
	 * Give a freshly-created product translation the SOURCE's product_type.
	 *
	 * The product_type taxonomy is internal and no copy carries it; without it wc_get_product() loads
	 * a WC_Product_Simple. Priority 15: before the variation clone (20) loads the product.
	 * Also mirrors visibility, shipping class and brand through mirror_catalog_terms().
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @param string $target_slug Target language slug (unused: product_type is never translated).
	 * @param int    $source_id   Source post ID.
	 * @return void
	 */
	public function mirror_product_type( $new_id, $object_type, $target_slug, $source_id ): void {
		if ( 'post' !== (string) $object_type ) {
			return;
		}

		$new_id    = (int) $new_id;
		$source_id = (int) $source_id;

		if ( $new_id <= 0 || $source_id <= 0 || 'product' !== get_post_type( $source_id ) ) {
			return;
		}

		$types = wp_get_object_terms( $source_id, 'product_type', [ 'fields' => 'slugs' ] );

		// No product_type term means simple, for the source and the translation alike.
		if ( ! is_wp_error( $types ) && $types !== [] ) {
			// Not translated: these slugs are machinery, and translated ones resolve no product class.
			wp_set_object_terms( $new_id, array_map( 'strval', $types ), 'product_type' );
			$this->created_product_types[ get_current_blog_id() . ':' . $new_id ] = (string) reset( $types );
		}

		$this->mirror_catalog_terms( $new_id, $source_id );

		// WC caches a product's type on first load; a published translation was loaded before it had
		// the term, so drop the cached 'simple'.
		if ( class_exists( \WC_Cache_Helper::class ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $new_id );
		}
	}

	/**
	 * Clone a variable product's variations onto its freshly-created translation.
	 *
	 * SKUs are copied verbatim (siblings share inventory), so unique-SKU validation is suspended for
	 * the clone; attribute options and values map to the target language's terms. Idempotent.
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @param string $target_slug Target language slug.
	 * @param int    $source_id   Source post ID.
	 * @return void
	 */
	public function clone_product_variations( $new_id, $object_type, $target_slug, $source_id ): void {
		if ( 'post' !== (string) $object_type || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		if ( 'product' !== get_post_type( (int) $source_id ) ) {
			return;
		}

		try {
			$source = wc_get_product( (int) $source_id );

			if ( ! $source instanceof \WC_Product || ! $source->is_type( 'variable' ) ) {
				return;
			}

			// Set the type to variable BEFORE loading the target, so WC returns the right class.
			wp_set_object_terms( (int) $new_id, 'variable', 'product_type' );

			$target = wc_get_product( (int) $new_id );

			if ( ! $target instanceof \WC_Product_Variable ) {
				return;
			}

			// Idempotency: never duplicate existing children.
			if ( [] !== $target->get_children() ) {
				return;
			}

			// Taxonomy attribute options must name the TARGET language's terms: the dropdown offers only terms
			// in both the options and the product's (sibling) terms, so source options leave it empty.
			$target->set_attributes( $this->translate_attribute_options( $source->get_attributes(), (string) $target_slug ) );
			$target->save();

			// Translation siblings share SKUs by design; suspend WC's
			// unique-SKU validation for the duration of the clone only.
			add_filter( 'wc_product_has_unique_sku', '__return_false', 999 );
			require_once dirname( __DIR__, 2 ) . '/src/Translation/KsesFailed.php';
			$refused = [];

			$sync  = \PerfLocale\WooCommerce\InventorySyncHooks::instance();
			$pairs = [];

			try {
				if ( null !== $sync ) {
					$sync->cloning_into = (int) $new_id;
				}

				foreach ( $source->get_children() as $variation_id ) {
					// Read as stored now: a sale since this request first read it would be undone in the copy.
					wp_cache_delete( (int) $variation_id, 'post_meta' );
					$sv = wc_get_product( (int) $variation_id );

					if ( ! $sv instanceof \WC_Product_Variation ) {
						continue;
					}

					// WooCommerce 10.5+ can answer with the object it kept.
					$sv->get_data_store()->read( $sv );

					$nv = new \WC_Product_Variation();
					$nv->set_parent_id( (int) $new_id );
					// Values are term slugs and move with the parent's options: find_matching_product_variation()
					// matches the posted attribute_pa_* value against this meta.
					$nv->set_attributes( $this->translate_variation_attributes( $sv->get_attributes(), (string) $target_slug ) );
					$nv->set_status( $sv->get_status() );
					$nv->set_regular_price( (string) $sv->get_regular_price( 'edit' ) );
					$nv->set_sale_price( (string) $sv->get_sale_price( 'edit' ) );
					// Copy the sale window: without _sale_price_dates_to the sale never ends (or a future one starts today).
					$nv->set_date_on_sale_from( $sv->get_date_on_sale_from( 'edit' ) );
					$nv->set_date_on_sale_to( $sv->get_date_on_sale_to( 'edit' ) );
					$nv->set_manage_stock( (bool) $sv->get_manage_stock( 'edit' ) );
					$nv->set_backorders( (string) $sv->get_backorders( 'edit' ) );
					$nv->set_low_stock_amount( $sv->get_low_stock_amount( 'edit' ) );

					if ( $sv->get_manage_stock( 'edit' ) ) {
						$nv->set_stock_quantity( $sv->get_stock_quantity( 'edit' ) );
					}

					$nv->set_stock_status( (string) $sv->get_stock_status( 'edit' ) );
					$nv->set_virtual( (bool) $sv->get_virtual( 'edit' ) );
					$nv->set_downloadable( (bool) $sv->get_downloadable( 'edit' ) );

					if ( $sv->get_downloadable( 'edit' ) ) {
						// Without the files, the downloadable flag grants no download permission at purchase.
						$nv->set_downloads( $sv->get_downloads() );
						$nv->set_download_limit( $sv->get_download_limit( 'edit' ) );
						$nv->set_download_expiry( $sv->get_download_expiry( 'edit' ) );
					}

					$nv->set_weight( (string) $sv->get_weight( 'edit' ) );
					$nv->set_length( (string) $sv->get_length( 'edit' ) );
					$nv->set_width( (string) $sv->get_width( 'edit' ) );
					$nv->set_height( (string) $sv->get_height( 'edit' ) );
					$nv->set_tax_class( (string) $sv->get_tax_class( 'edit' ) );
					// Per-variation shipping class (e.g. "bulky") - without it the
					// clone falls back to the parent/none and is charged wrong.
					$nv->set_shipping_class_id( (int) $sv->get_shipping_class_id( 'edit' ) );
					$nv->set_menu_order( (int) $sv->get_menu_order( 'edit' ) );
					$nv->set_image_id( (int) $sv->get_image_id( 'edit' ) );
					// Description seeds the translation; the translator owns it after. WooCommerce's own rule for every user.
					// One kses cannot clean (it failed) is not copied as '': the variation is cloned without it, the reason recorded.
					try {
						$nv->set_description( \PerfLocale\Translation\KsesFailed::unless_cleaned( 'wp_kses_post', (string) $sv->get_description( 'edit' ) ) );
					} catch ( \PerfLocale\Translation\KsesFailed $e ) {
						$refused[] = $e->getMessage();
					}

					$sku = (string) $sv->get_sku( 'edit' );

					if ( '' !== $sku ) {
						$nv->set_sku( $sku );
					}

					$nv->save();

					if ( true === $sv->get_manage_stock( 'edit' ) ) {
						$pairs[ (int) $variation_id ] = (int) $nv->get_id();
					}

					require_once __DIR__ . '/PerfLocaleWooCommerceVariationText.php';
					\PerfLocaleWooCommerceVariationText::keep_backslashes( $nv );
				}
			} finally {
				remove_filter( 'wc_product_has_unique_sku', '__return_false', 999 );

				if ( null !== $sync ) {
					$sync->cloning_into = 0;
					\PerfLocale\WooCommerce\StockCreateRace::flag_unequal( $pairs, (int) $source_id, (int) $new_id, $sync );
				}
			}

			if ( [] !== $refused ) {
				\PerfLocale\MachineTranslation\MetaTranslator::record_meta_errors( (int) $new_id, array_values( array_unique( $refused ) ) );
			}

			// Rebuild the parent's price range / stock rollups + lookup row.
			\WC_Product_Variable::sync( (int) $new_id );

			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( (int) $new_id );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'PerfLocale WC: variation clone failed for translation ' . (int) $new_id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Build the wc_product_meta_lookup row of a freshly-created, non-variable product translation.
	 *
	 * Translations skip WC's CRUD create, so they get no row (wrong price sort, no SKU search). Built
	 * from meta by the data store's update_lookup_table(); never a CRUD save (save hooks) or
	 * wc_update_product_stock() (its sibling mirror could overwrite a concurrent sale).
	 *
	 * @param int    $new_id      Newly created translation post ID.
	 * @param string $object_type Object type ('post' for post translations).
	 * @return void
	 */
	public function refresh_copy_lookup_row( $new_id, $object_type ): void {
		if ( 'post' !== (string) $object_type || ! function_exists( 'WC' ) || ! class_exists( \WC_Data_Store::class ) || ! class_exists( \WC_Product_Factory::class ) ) {
			return;
		}

		$new_id = (int) $new_id;
		$key    = get_current_blog_id() . ':' . $new_id;
		$type   = $this->created_product_types[ $key ] ?? null;

		unset( $this->created_product_types[ $key ] );

		if ( $new_id <= 0 || 'product' !== get_post_type( $new_id ) ) {
			return;
		}

		try {
			$type = $type ?? \WC_Product_Factory::get_product_type( $new_id );

			if ( ! is_string( $type ) || $type === '' || 'variable' === $type ) {
				return;
			}

			$store = \WC_Data_Store::load( 'product-' . sanitize_key( $type ) );

			if ( version_compare( (string) WC()->version, '10.8.0', '>=' ) ) {
				$store->refresh_product_lookup_table( $new_id );
			} else {
				$this->write_lookup_row( $store, $new_id );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'PerfLocale WC: lookup row rebuild failed for translation ' . $new_id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Machine-translate a translated product's variation descriptions and local attribute options.
	 *
	 * Only values still holding the source's copy, never Sync Fields or emptied keys. Translated options
	 * are mirrored to the variation values with a translated => original map, so stock sync keeps
	 * pairing variations. Failures never fail the post translation; in a job a stop reaches the job.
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
		$source_id = (int) $source_id;
		$target_id = is_array( $result ) ? (int) ( $result['post_id'] ?? 0 ) : 0;

		if ( $source_id <= 0 || $target_id <= 0 || $source_id === $target_id || '' === (string) $target_slug || '' === (string) $source_slug ) {
			return;
		}

		// Type from the passed source post: by ID it can cost a query, as the sibling sync of the
		// translation's save drops the source from the post cache.
		$post_type = ( $source_post instanceof \WP_Post && (int) $source_post->ID === $source_id )
			? (string) $source_post->post_type
			: get_post_type( $source_id );

		if ( 'product' !== $post_type || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$source = wc_get_product( $source_id );
		$target = wc_get_product( $target_id );

		if ( ! $source instanceof \WC_Product || ! $target instanceof \WC_Product ) {
			return;
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->get( 'settings' );
		$errors   = [];

		[ $sends_descriptions, $sends_options ] = self::sends( $plugin->settings() );

		$pairs        = $sends_descriptions && $source instanceof \WC_Product_Variable && $target instanceof \WC_Product_Variable
			? $this->variation_pairs( $source, $target, (string) $target_slug )
			: [];
		$descriptions = [] === $pairs ? [] : $this->seeded_variation_descriptions( $pairs, self::source_descriptions( $source ) );
		$options      = ! $sends_options || isset( \PerfLocale\Translation\ContentSync::seed_cleared_keys( $target_id )['_product_attributes'] )
			? []
			: $this->seeded_local_options( $target, $source_id, $target_id, self::source_local_options( $source ) );

		if ( [] === $descriptions && [] === $options ) {
			return;
		}

		// The job's service keeps each paid answer for the next run.
		if ( ! $service instanceof \PerfLocale\MachineTranslation\TranslationService ) {
			try {
				$service = new \PerfLocale\MachineTranslation\TranslationService( $settings, $plugin->get( 'cache' ) );
			} catch ( \Throwable $e ) {
				return;
			}
		}

		// One check for both batches, so a limit that covers only one of them
		// sends neither.
		$needed = 0;

		foreach ( $descriptions as $text ) {
			$needed += \PerfLocale\Util\Utf8::length( $text );
		}

		foreach ( $options as $list ) {
			foreach ( $list as $option ) {
				$needed += \PerfLocale\Util\Utf8::length( $option );
			}
		}

		// A run's character limit (its open total or a request cap: AbstractProvider::send_left()) covers both batches the same way.
		$left = \PerfLocale\MachineTranslation\AbstractProvider::send_left();

		// A job's kept_batch() checks only the unanswered requests, and its refusal stops the job.
		if ( ! $service->refusal_stops() && $service->would_exceed_limit( $needed ) ) {
			$descriptions = [];
			$options      = [];
			$errors[]     = sprintf(
				/* translators: %1$s: Characters required, %2$s: Monthly limit */
				__( 'Monthly character limit would be exceeded (~%1$s characters required, limit %2$s). Translation blocked to prevent overage charges.', 'perflocale' ),
				number_format_i18n( $needed ),
				number_format_i18n( (int) $settings->get( 'mt_monthly_char_limit', 500000 ) )
			);
		} elseif ( null !== $left && $needed > $left ) {
			$descriptions = [];
			$options      = [];
			$errors[]     = sprintf(
				/* translators: %1$s: Characters required, %2$s: Characters the run may still send */
				__( 'This run\'s character limit would be exceeded (~%1$s characters required, %2$s left). Nothing was sent.', 'perflocale' ),
				number_format_i18n( $needed ),
				number_format_i18n( $left )
			);
		}

		// Nested on the parent product with the enclosing trigger: it cannot widen it, and alone (no trigger) it refuses.
		$close = \PerfLocale\MachineTranslation\SendGate::open( \PerfLocale\MachineTranslation\SendOrigin::post( $source_id, \PerfLocale\MachineTranslation\SendGate::trigger() ) );

		try {
			if ( [] !== $descriptions ) {
				$errors = array_merge( $errors, $this->write_variation_descriptions( $service, $descriptions, (string) $source_slug, (string) $target_slug, (string) $provider_id ) );
			}

			if ( [] !== $options ) {
				$errors = array_merge( $errors, $this->write_local_options( $service, $source_id, $target_id, $options, (string) $source_slug, (string) $target_slug, (string) $provider_id ) );
			}
		} finally {
			$close();
		}

		if ( [] !== $errors ) {
			$message = sprintf(
				/* translators: %s: the reasons, separated by " | ". */
				__( 'Variation descriptions or attribute options were not translated: %s', 'perflocale' ),
				implode( ' | ', array_unique( $errors ) )
			);

			\PerfLocale\MachineTranslation\MetaTranslator::record_meta_errors( $target_id, [ $message ] );

			/** This action is documented in src/MachineTranslation/MetaTranslator.php */
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $target_id, [ '_variation_description', '_product_attributes' ], $message );
		}
	}

	/**
	 * Whether every OTHER product or variation holding a lookup value is a translation sibling.
	 *
	 * WC's own lookups return only the lowest matching id, which cannot tell the sibling case apart.
	 *
	 * @param string $column     'sku' or 'global_unique_id'.
	 * @param string $value      The value being validated.
	 * @param int    $product_id The product under validation.
	 * @return bool True when at least one other holder exists and all are siblings.
	 */
	public function siblings_own_all_holders( string $column, string $value, int $product_id ): bool {
		$holders = $this->lookup_value_holders( $column, $value, $product_id );

		if ( $holders === [] ) {
			// WC reported a conflict but the lookup table lists no other holder
			// (e.g. its row is not built yet): defer to WC's own decision.
			return false;
		}

		$plugin = \PerfLocale\Plugin::get_instance();
		$repo   = new \PerfLocale\Database\Repository\TranslationGroupRepository( $plugin->get( 'cache' ) );

		foreach ( $holders as $holder_id ) {
			if ( ! $this->is_translation_sibling( $product_id, $holder_id, $repo ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Give a freshly-created product translation the source's visibility, shipping class and brand terms.
	 *
	 * WC reads these props from non-translatable taxonomies alone. Operator flags are copied; outofstock
	 * and rated-N come from the translation's own meta, as update_visibility() derives them. Written
	 * directly: a CRUD save() would fire every save listener mid-create.
	 *
	 * @param int $new_id    Newly created translation post ID.
	 * @param int $source_id Source post ID.
	 * @return void
	 */
	private function mirror_catalog_terms( int $new_id, int $source_id ): void {
		$plugin       = \PerfLocale\Plugin::get_instance();
		$translatable = $plugin->has( 'settings' ) ? (array) $plugin->get( 'settings' )->get_translatable_taxonomies() : [];

		if ( taxonomy_exists( 'product_visibility' ) && ! in_array( 'product_visibility', $translatable, true ) ) {
			$flags = wp_get_object_terms( $source_id, 'product_visibility', [ 'fields' => 'slugs' ] );

			if ( ! is_wp_error( $flags ) ) {
				$terms = array_values( array_intersect( [ 'featured', 'exclude-from-search', 'exclude-from-catalog' ], array_map( 'strval', $flags ) ) );

				if ( 'outofstock' === (string) get_post_meta( $new_id, '_stock_status', true ) ) {
					$terms[] = 'outofstock';
				}

				// 0 on a new translation (ForeignStateKeys), unless another plugin gave it one.
				$rating = min( 5, (int) round( (float) get_post_meta( $new_id, '_wc_average_rating', true ) ) );

				if ( $rating > 0 ) {
					$terms[] = 'rated-' . $rating;
				}

				wp_set_object_terms( $new_id, $terms, 'product_visibility' );
			}
		}

		foreach ( [ 'product_shipping_class', 'product_brand' ] as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) || in_array( $taxonomy, $translatable, true ) ) {
				continue;
			}

			$term_ids = wp_get_object_terms( $source_id, $taxonomy, [ 'fields' => 'ids' ] );

			if ( ! is_wp_error( $term_ids ) ) {
				wp_set_object_terms( $new_id, array_map( 'intval', $term_ids ), $taxonomy );
			}
		}
	}

	/**
	 * Write a product's wc_product_meta_lookup row through its data store on WooCommerce below 10.8.
	 *
	 * Calls the protected update_lookup_table() (what 10.8's refresh_product_lookup_table() wraps)
	 * through closures scoped to the declaring classes; no action fires and no meta is written.
	 *
	 * @param \WC_Data_Store $store      Wrapper from WC_Data_Store::load().
	 * @param int            $product_id Product ID.
	 * @return void
	 * @throws \RuntimeException When the wrapper has no store instance or the
	 *                           store is not a WC_Data_Store_WP.
	 */
	private function write_lookup_row( \WC_Data_Store $store, int $product_id ): void {
		if ( ! property_exists( \WC_Data_Store::class, 'instance' ) || ! class_exists( \WC_Data_Store_WP::class ) ) {
			throw new \RuntimeException( 'WooCommerce has no data store instance' );
		}

		$read = \Closure::bind(
			static function ( \WC_Data_Store $wrapper ): mixed {
				return $wrapper->instance;
			},
			null,
			\WC_Data_Store::class
		);
		/**
		 * The store object the wrapper resolved. WooCommerce documents the
		 * property as a WC_Data_Store.
		 *
		 * @var object|null $instance
		 */
		$instance = $read( $store );

		if ( ! $instance instanceof \WC_Data_Store_WP ) {
			throw new \RuntimeException( 'the product data store is not a WC_Data_Store_WP' );
		}

		$write = \Closure::bind(
			static function ( \WC_Data_Store_WP $data_store, int $id ): void {
				$data_store->update_lookup_table( $id, 'wc_product_meta_lookup' );
			},
			null,
			\WC_Data_Store_WP::class
		);
		$write( $instance, $product_id );
	}

	/**
	 * Pair each source variation with the translation's variation of the same attributes.
	 *
	 * Taxonomy values map to target terms; local values read through the translated => original map.
	 *
	 * @param \WC_Product_Variable $source      Source product.
	 * @param \WC_Product_Variable $target      Translated product.
	 * @param string               $target_slug Target language slug.
	 * @return array<int, int> source variation id => target variation id.
	 */
	private function variation_pairs( \WC_Product_Variable $source, \WC_Product_Variable $target, string $target_slug ): array {
		$source_children = array_map( 'intval', $source->get_children() );
		$target_children = array_map( 'intval', $target->get_children() );

		if ( [] === $source_children || [] === $target_children ) {
			return [];
		}

		_prime_post_caches( array_merge( $source_children, $target_children ), false, true );

		$local = get_post_meta( $target->get_id(), \PerfLocale\WooCommerce\InventorySync::LOCAL_ATTR_SOURCE_META, true );
		$local = is_array( $local ) ? $local : [];

		$exact        = [];
		$by_signature = [];

		foreach ( $target_children as $child_id ) {
			$child = wc_get_product( $child_id );

			if ( ! $child instanceof \WC_Product_Variation ) {
				continue;
			}

			$attrs = [];
			$held  = $child->get_attributes();

			// Both sides as target terms: a copy can still hold a source term's slug.
			$terms = $this->translate_variation_attributes( $held, $target_slug );

			foreach ( $terms as $key => $value ) {
				$key   = (string) $key;
				$value = \PerfLocale\Util\Scalar::str( $value );

				// A digits-only original ("1000") is stored as an int.
				if ( isset( $local[ $key ][ $value ] ) && ( is_string( $local[ $key ][ $value ] ) || is_int( $local[ $key ][ $value ] ) ) ) {
					$value = (string) $local[ $key ][ $value ];
				}

				$attrs[ $key ] = $value;
			}

			ksort( $attrs );
			$sig = (string) wp_json_encode( $attrs );

			if ( ! isset( $by_signature[ $sig ] ) ) {
				$by_signature[ $sig ] = $child_id;
			}

			// The one that holds the target terms themselves goes first.
			if ( ! isset( $exact[ $sig ] ) && $terms === $held ) {
				$exact[ $sig ] = $child_id;
			}
		}

		$pairs = [];

		foreach ( $source_children as $child_id ) {
			$child = wc_get_product( $child_id );

			if ( ! $child instanceof \WC_Product_Variation ) {
				continue;
			}

			$attrs = array_map( [ \PerfLocale\Util\Scalar::class, 'str' ], $this->translate_variation_attributes( $child->get_attributes(), $target_slug ) );
			ksort( $attrs );
			$sig = (string) wp_json_encode( $attrs );

			if ( isset( $by_signature[ $sig ] ) ) {
				$pairs[ $child_id ] = $exact[ $sig ] ?? $by_signature[ $sig ];
			}
		}

		return $pairs;
	}

	/**
	 * Paired variations whose translation still holds the source's description, not emptied there.
	 *
	 * @param array<int, int>    $pairs      source variation id => target variation id.
	 * @param array<int, string> $candidates source_descriptions() of the source.
	 * @return array<int, string> target variation id => source description.
	 */
	private function seeded_variation_descriptions( array $pairs, array $candidates ): array {
		$out = [];

		foreach ( $pairs as $source_vid => $target_vid ) {
			$text = $candidates[ $source_vid ] ?? null;
			$tv   = null === $text ? null : wc_get_product( $target_vid );

			if ( ! $tv instanceof \WC_Product_Variation || (string) $tv->get_description( 'edit' ) !== $text ) {
				continue;
			}

			if ( isset( \PerfLocale\Translation\ContentSync::seed_cleared_keys( $target_vid )['_variation_description'] ) ) {
				continue;
			}

			$out[ $target_vid ] = $text;
		}

		return $out;
	}

	/**
	 * Local attributes whose options the translation still holds as the source's copy.
	 *
	 * @param \WC_Product                        $target     Translated product.
	 * @param int                                $source_id  Source product id.
	 * @param int                                $target_id  Its id.
	 * @param array<string, array<int, string>> $candidates source_local_options() of the source.
	 * @return array<string, array<int, string>> attribute key => source options.
	 */
	private function seeded_local_options( \WC_Product $target, int $source_id, int $target_id, array $candidates ): array {
		if ( [] === $candidates ) {
			return [];
		}

		$target_attrs = self::local_options( $target->get_attributes() );
		$known        = self::local_map( $target_id );
		$theirs       = self::local_map( $source_id );
		$out          = [];

		foreach ( $candidates as $key => $options ) {
			if ( null !== self::extras( $target_attrs[ $key ] ?? null, $options, (string) $key, $known, $theirs ) ) {
				$out[ $key ] = $options;
			}
		}

		return $out;
	}

	/**
	 * The source's non-blank variation descriptions: what a translation can still hold as its copy.
	 *
	 * @param \WC_Product $source Source product.
	 * @return array<int, string> source variation id => description.
	 */
	private static function source_descriptions( \WC_Product $source ): array { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$out      = [];
		$children = $source instanceof \WC_Product_Variable ? $source->get_children() : []; // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)

		foreach ( is_array( $children ) ? $children : [] as $vid ) {
			$vid       = \PerfLocale\Util\Scalar::int( $vid );
			$variation = wc_get_product( $vid );
			$text      = $variation instanceof \WC_Product_Variation ? (string) $variation->get_description( 'edit' ) : '';

			if ( '' !== trim( $text ) ) {
				$out[ $vid ] = $text;
			}
		}

		return $out;
	}

	/**
	 * The source's local attribute options: what a translation can still hold as its copy.
	 *
	 * @param \WC_Product $source Source product.
	 * @return array<string, array<int, string>> attribute key => options.
	 */
	private static function source_local_options( \WC_Product $source ): array { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$out = [];

		foreach ( $source->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || $attribute->is_taxonomy() ) {
				continue;
			}

			$key     = sanitize_title( $attribute->get_name() );
			$options = array_values( array_map( 'strval', $attribute->get_options() ) );

			if ( '' !== $key && [] !== $options ) {
				$out[ $key ] = $options;
			}
		}

		return $out;
	}

	/**
	 * Whether product MT sends variation descriptions and local options: Sync Fields copy a mirrored key instead.
	 *
	 * @param \PerfLocale\Settings $settings Settings.
	 * @return array{0: bool, 1: bool} [descriptions, options].
	 */
	private static function sends( \PerfLocale\Settings $settings ): array {
		/** This filter is documented in src/Translation/ContentSync.php */
		$mirror_variation = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', (array) $settings->get( 'sync_fields', [] ), 'product_variation' );
		/** This filter is documented in src/Translation/ContentSync.php */
		$mirror_product = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', (array) $settings->get( 'sync_fields', [] ), 'product' );

		return [
			! in_array( '_variation_description', array_map( 'strval', $mirror_variation ), true ),
			! in_array( '_product_attributes', array_map( 'strval', $mirror_product ), true ),
		];
	}

	/**
	 * Count the characters translate_variation_texts() can send with each product of a page: every candidate it selects
	 * from, read in two queries per chunk of products (`perflocale/mt/estimate_extra_chars`).
	 *
	 * An upper bound: the translation's own state only removes candidates, and its copy holds them on creation.
	 *
	 * @param array<int, string>|mixed $types Post type by source post ID.
	 * @param callable|mixed           $add   add( int $post_id, ?int $chars, int $texts ); null = unread.
	 * @return void
	 */
	public function estimate_extra_chars( $types = [], $add = null ): void {
		global $wpdb;

		$ids = is_array( $types ) && is_callable( $add ) && function_exists( 'wc_get_text_attributes' ) ? array_keys( $types, 'product', true ) : [];

		if ( [] === $ids || ! $wpdb instanceof \wpdb ) {
			return;
		}

		[ $sends_descriptions, $sends_options ] = self::sends( \PerfLocale\Plugin::get_instance()->settings() );

		foreach ( array_chunk( $ids, self::ESTIMATE_CHUNK ) as $chunk ) {
			$read = self::chunk_chars( $wpdb, $chunk, $sends_descriptions, $sends_options );

			foreach ( $chunk as $id ) {
				// A failed read is unknown, never 0 (CODING-RULES A).
				$add( $id, null === $read ? null : ( $read[0][ $id ] ?? 0 ), $read[1][ $id ] ?? 0 );
			}
		}
	}

	/**
	 * Characters, and number of texts (each is a call of its own), of the variation descriptions and local options of one chunk
	 * of products, by product ID.
	 *
	 * @param \wpdb      $wpdb               Database.
	 * @param list<int>  $ids                Product IDs.
	 * @param bool       $sends_descriptions Count variation descriptions.
	 * @param bool       $sends_options      Count local attribute options.
	 * @return array{0: array<int, int>, 1: array<int, int>}|null Null when a read failed.
	 */
	private static function chunk_chars( \wpdb $wpdb, array $ids, bool $sends_descriptions, bool $sends_options ): ?array {
		$ph    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$chars = [];
		$texts = [];

		if ( $sends_descriptions ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per id.
			// The children get_children() lists (WooCommerce reads publish and private variations).
			$rows = \PerfLocale\Database\Readback::select(
				$wpdb,
				$wpdb->prepare(
					"SELECT p.post_parent AS product_id, m.meta_value AS text FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_variation_description'
					 WHERE p.post_parent IN ({$ph}) AND p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private')",
					array_merge( [ $wpdb->posts, $wpdb->postmeta ], $ids )
				)
			);
			// phpcs:enable

			if ( null === $rows ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$text = \PerfLocale\Util\Scalar::str( $row['text'] ?? '' );

				if ( '' !== trim( $text ) ) {
					$id           = \PerfLocale\Util\Scalar::int( $row['product_id'] ?? 0 );
					$chars[ $id ] = ( $chars[ $id ] ?? 0 ) + \PerfLocale\Util\Utf8::length( $text );
					$texts[ $id ] = ( $texts[ $id ] ?? 0 ) + 1;
				}
			}

			unset( $rows );
		}

		if ( $sends_options ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per id.
			$rows = \PerfLocale\Database\Readback::select(
				$wpdb,
				$wpdb->prepare( "SELECT post_id AS product_id, meta_value FROM %i WHERE meta_key = '_product_attributes' AND post_id IN ({$ph})", array_merge( [ $wpdb->postmeta ], $ids ) )
			);
			// phpcs:enable

			if ( null === $rows ) {
				return null;
			}

			// Local attributes as WooCommerce reads them (WC_Product_Data_Store_CPT::read_attributes()); taxonomy ones are terms.
			foreach ( $rows as $row ) {
				$meta = maybe_unserialize( \PerfLocale\Util\Scalar::str( $row['meta_value'] ?? '' ) );
				$id   = \PerfLocale\Util\Scalar::int( $row['product_id'] ?? 0 );

				foreach ( is_array( $meta ) ? $meta : [] as $attribute ) {
					$attribute = (array) $attribute;

					if ( ! empty( $attribute['is_taxonomy'] ) || '' === sanitize_title( \PerfLocale\Util\Scalar::str( $attribute['name'] ?? '' ) ) ) {
						continue;
					}

					foreach ( \PerfLocale\Util\Scalar::strings( wc_get_text_attributes( is_string( $attribute['value'] ?? null ) ? $attribute['value'] : '' ) ) as $option ) {
						$chars[ $id ] = ( $chars[ $id ] ?? 0 ) + \PerfLocale\Util\Utf8::length( $option );
						$texts[ $id ] = ( $texts[ $id ] ?? 0 ) + 1;
					}
				}
			}
		}

		return [ $chars, $texts ];
	}

	/**
	 * Throw a job's stop on (a slice deadline, or a cap refusal the job stops at), as MetaTranslator does.
	 *
	 * @param \PerfLocale\MachineTranslation\TranslationService $service MT service.
	 * @param \Throwable                                       $e       Failure of a batch.
	 * @return void
	 * @throws \Throwable $e when it stops the job.
	 */
	private static function rethrow_stop( \PerfLocale\MachineTranslation\TranslationService $service, \Throwable $e ): void {
		if ( ( $e instanceof \PerfLocale\MachineTranslation\DeadlineReachedException && $service->resumes_after() ) || ( $e instanceof \PerfLocale\MachineTranslation\NotSentException && $service->refusal_stops() ) ) {
			throw $e;
		}
	}

	/**
	 * Translate and write variation descriptions (HTML, placeholders masked).
	 *
	 * @param \PerfLocale\MachineTranslation\TranslationService $service      MT service.
	 * @param array<int, string>                                $descriptions target variation id => source description.
	 * @param string                                            $source_slug  Source language slug.
	 * @param string                                            $target_slug  Target language slug.
	 * @param string                                            $provider_id  Provider id.
	 * @return array<int, string> Error reasons.
	 */
	private function write_variation_descriptions( \PerfLocale\MachineTranslation\TranslationService $service, array $descriptions, string $source_slug, string $target_slug, string $provider_id ): array {
		require_once dirname( __DIR__, 2 ) . '/src/Translation/KsesFailed.php';

		$masked = [];
		$errors = [];

		// A description kses cannot clean (it failed) is that variation's error, unsent and kept.
		foreach ( $descriptions as $vid => $text ) {
			try {
				$masked[ $vid ] = \PerfLocale\Translation\PlaceholderMasker::mask( $text );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$errors[] = $e->getMessage();
			}
		}

		if ( [] === $masked ) {
			return $errors;
		}

		/* translators: %d: variation ID */
		$labels = array_map( static fn( int $vid ): string => sprintf( __( 'variation #%d description', 'perflocale' ), $vid ), array_keys( $masked ) );

		try {
			$out = $service->translate_batch_texts( array_values( array_map( static fn( array $m ): string => (string) $m[0], $masked ) ), $source_slug, $target_slug, $provider_id, false, 'html', $labels );
		} catch ( \Throwable $e ) {
			self::rethrow_stop( $service, $e );

			return array_merge( $errors, [ $e->getMessage() ] );
		}

		$i = 0;

		foreach ( $masked as $vid => $m ) {
			$translated = (string) ( $out[ $i ] ?? '' );
			++$i;

			if ( '' === trim( $translated ) ) {
				$errors[] = 'empty translation';
				continue;
			}

			$kept = false;

			try {
				// The MT allowlist with the placeholders back, the source's own held elements kept.
				$restored = \PerfLocale\MachineTranslation\TranslationService::sanitize_mt_value_kept( \PerfLocale\Translation\PlaceholderMasker::restore( $translated, $m[1] ), $descriptions[ $vid ], $kept );
				$lost     = ! \PerfLocale\Translation\PlaceholderMasker::preserves_placeholders( $descriptions[ $vid ], $restored );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$errors[] = $e->getMessage();
				continue;
			}

			if ( $lost ) {
				$errors[] = 'placeholder lost';
				continue;
			}

			// A description in block markup keeps its block structure, as
			// post content does; the variation keeps its description otherwise.
			$structure = \PerfLocale\MachineTranslation\BlockStructureGuard::mismatch( $descriptions[ $vid ], $restored );

			if ( '' !== $structure ) {
				$errors[] = $structure;
				continue;
			}

			// The provider wait can be long: a description someone changed
			// meanwhile is theirs.
			clean_post_cache( $vid );
			$variation = wc_get_product( $vid );

			if ( ! $variation instanceof \WC_Product_Variation || (string) $variation->get_description( 'edit' ) !== $descriptions[ $vid ] ) {
				continue;
			}

			// Kept source markup under WooCommerce's own rule for a variation description (wp_kses_post() for every user).
			try {
				$value = $kept ? \PerfLocale\Translation\KsesFailed::unless_cleaned( 'wp_kses_post', $restored ) : $restored;
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$errors[] = $e->getMessage();
				continue;
			}

			$variation->set_description( $value );
			$variation->save();
			require_once __DIR__ . '/PerfLocaleWooCommerceVariationText.php';
			\PerfLocaleWooCommerceVariationText::keep_backslashes( $variation );
		}

		return $errors;
	}

	/**
	 * Translate a product's local attribute options; write them to the parent and its variations' values.
	 *
	 * @param \PerfLocale\MachineTranslation\TranslationService $service     MT service.
	 * @param int                                               $source_id   Source product id.
	 * @param int                                               $target_id   Translated product id.
	 * @param array<string, array<int, string>>                 $options     attribute key => source options.
	 * @param string                                            $source_slug Source language slug.
	 * @param string                                            $target_slug Target language slug.
	 * @param string                                            $provider_id Provider id.
	 * @return array<int, string> Error reasons.
	 */
	private function write_local_options( \PerfLocale\MachineTranslation\TranslationService $service, int $source_id, int $target_id, array $options, string $source_slug, string $target_slug, string $provider_id ): array {
		$target = wc_get_product( $target_id );

		if ( ! $target instanceof \WC_Product ) {
			return [];
		}

		$values = self::local_values( $target instanceof \WC_Product_Variable ? $target->get_children() : [], false );

		if ( null === $values ) {
			return [ self::unread() ];
		}

		$known  = self::local_map( $target_id );
		$theirs = self::local_map( $source_id );

		// An attribute whose variations hold a value that is not one of its options (an older slug form, a hand edit)
		// keeps its options: moving the options without those values would unpair the variations.
		foreach ( $options as $key => $list ) {
			if ( ! self::values_fit( $values, (string) $key, $list, $known, $theirs ) ) {
				unset( $options[ $key ] );
			}
		}

		if ( [] === $options ) {
			return [];
		}

		$flat   = [];
		$labels = [];

		// The send gate cleans an untrusted product's options; the options themselves stay the keys of the map below.
		foreach ( $options as $key => $list ) {
			$position = 0;

			foreach ( $list as $option ) {
				$flat[] = $option;
				/* translators: 1: attribute key, 2: option position, 3: number of options */
				$labels[] = sprintf( __( 'attribute %1$s option %2$d of %3$d', 'perflocale' ), $key, ++$position, count( $list ) );
			}
		}

		try {
			$out = $service->translate_batch_texts( $flat, $source_slug, $target_slug, $provider_id, false, 'text', $labels );
		} catch ( \Throwable $e ) {
			self::rethrow_stop( $service, $e );

			return [ $e->getMessage() ];
		}

		// The original of each option, through the source's own map when the
		// source is itself a translated copy, so every copy maps to one value.
		$source_map = self::local_map( $source_id );
		$maps       = [];
		$renames    = [];
		$errors     = [];
		$i          = 0;

		foreach ( $options as $key => $list ) {
			$translated = [];
			$seen       = [];
			$usable     = true;

			foreach ( $list as $option ) {
				// WooCommerce joins local options with "|".
				$t = trim( str_replace( '|', '/', sanitize_text_field( (string) ( $out[ $i ] ?? '' ) ) ) );
				++$i;
				$fold = wc_strtolower( $t );

				if ( '' === $t || isset( $seen[ $fold ] ) ) {
					$usable = false;
					continue;
				}

				$seen[ $fold ]         = true;
				$translated[ $option ] = $t;
			}

			// A translation equal to another option of the attribute would make a variation's value ambiguous on a retry.
			$folded = array_map( [ \PerfLocale\Util\Utf8::class, 'lower' ], $list );

			foreach ( $translated as $option => $t ) {
				$at = array_search( \PerfLocale\Util\Utf8::lower( $t ), $folded, true );

				if ( false !== $at && \PerfLocale\Util\Utf8::lower( (string) $option ) !== $folded[ $at ] ) {
					$usable = false;
				}
			}

			if ( ! $usable ) {
				$errors[] = sprintf(
					/* translators: %s: product attribute name. */
					__( 'attribute "%s" kept its options (a translated option was empty, repeated or another of its options)', 'perflocale' ),
					$key
				);
				continue;
			}

			$renames[ $key ] = $translated;

			// A digits-only option is an int key here and in a stored map: the original is written as a string.
			foreach ( $translated as $option => $t ) {
				$original           = $source_map[ $key ][ $option ] ?? $option;
				$maps[ $key ][ $t ] = is_string( $original ) || is_int( $original ) ? (string) $original : (string) $option;
			}
		}

		if ( [] === $renames ) {
			return $errors;
		}

		// The parent holds the sent and the translated options while the variations move, and is narrowed only after
		// every variation reads back translated: a failure at any step leaves each variation on one of its options.
		$union    = [];
		$moves    = [];
		$variable = false;

		foreach ( [ 'union', 'narrow' ] as $phase ) {
			// The provider wait (or the union step) can be long: the product, its variations and the map again, past the
			// caches; an attribute changed meanwhile is someone else's and keeps its options.
			clean_post_cache( $target_id );
			$target = wc_get_product( $target_id ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)

			if ( ! $target instanceof \WC_Product ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
				$errors[] = self::unread();

				// The union phase has moved no variation yet: nothing to sync.
				return 'narrow' === $phase ? self::settled( $target_id, $variable, $errors ) : $errors;
			}

			$variable = $target instanceof \WC_Product_Variable;
			$values   = self::local_values( $variable ? $target->get_children() : [], true ); // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
			$stored   = self::stored_map( $target_id );

			if ( null === $values || null === $stored ) {
				$errors[] = self::unread();

				return self::settled( $target_id, $variable && 'narrow' === $phase, $errors );
			}

			$held = $target->get_attributes();
			$now  = self::local_options( $held );
			$set  = [];

			foreach ( $renames as $key => $translated ) {
				$final = array_values( $translated );

				if ( 'union' === $phase ) {
					$extra = self::extras( $now[ $key ] ?? null, $options[ $key ], (string) $key, $stored, $source_map );
					$kept  = null === $extra || ! self::values_fit( $values, (string) $key, $options[ $key ], $stored, $source_map ) || ! self::clear_of( $extra, $translated, (string) $key, $options[ $key ], $stored, $source_map );
				} else {
					$kept = ! in_array( $now[ $key ] ?? null, [ $union[ $key ] ?? null, $final ], true ) || ! self::all_in( $values, (string) $key, $final );
				}

				if ( $kept ) {
					unset( $renames[ $key ], $maps[ $key ] );
					$errors[] = sprintf(
						/* translators: %s: product attribute name. */
						__( 'attribute "%s" kept its options (it changed while it was translated)', 'perflocale' ),
						$key
					);
					continue;
				}

				if ( 'union' === $phase ) {
					$union[ $key ] = array_values( array_unique( array_merge( $now[ $key ] ?? [], $final ) ) );

					foreach ( $values as $child_id => $attrs ) {
						$option = self::source_option( (string) $key, $attrs[ $key ] ?? '', $options[ $key ], $stored, $source_map );

						if ( null !== $option && isset( $translated[ $option ] ) && $attrs[ $key ] !== $translated[ $option ] ) {
							$moves[ $child_id ][ $key ] = $translated[ $option ];
						}
					}
				} elseif ( $now[ $key ] !== $final ) {
					$set[ $key ] = $final;
				}
			}

			if ( [] === $renames ) {
				return self::settled( $target_id, $variable && 'narrow' === $phase, $errors );
			}

			if ( 'union' === $phase ) {
				// The map first, so a sync fired by the saves below already pairs the renamed variations; merged per
				// attribute, so a value an earlier try wrote still maps back.
				$merged = $stored;

				foreach ( $maps as $key => $map ) {
					$merged[ $key ] = array_replace( is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : [], $map );
				}

				if ( $merged !== $stored && ! self::save_map( $target_id, $merged, $stored ) ) {
					$errors[] = __( 'attribute options kept (their map was not saved)', 'perflocale' );

					return $errors;
				}

				foreach ( $union as $key => $list ) {
					if ( [] !== $moves && $list !== $now[ $key ] ) {
						$set[ $key ] = $list;
					} else {
						$union[ $key ] = $now[ $key ];
					}
				}
			}

			if ( [] !== $set ) {
				// New attribute objects: WooCommerce records a change only when the
				// array it is given differs from the one it holds, and the objects
				// get_attributes() returns are the held ones.
				$attributes = [];

				foreach ( is_iterable( $held ) ? $held : [] as $name => $attribute ) {
					if ( $attribute instanceof \WC_Product_Attribute && ! $attribute->is_taxonomy() && isset( $set[ sanitize_title( $attribute->get_name() ) ] ) ) {
						$attribute = clone $attribute;
						$attribute->set_options( $set[ sanitize_title( $attribute->get_name() ) ] );
					}

					$attributes[ $name ] = $attribute;
				}

				$target->set_attributes( $attributes );

				try {
					$saved = $target->save();
				} catch ( \Throwable $e ) {
					$saved = 0;
				}

				if ( ! is_int( $saved ) || $saved <= 0 ) {
					$errors[] = __( 'attribute options kept (the product save failed)', 'perflocale' );

					return self::settled( $target_id, $variable, $errors );
				}
			}

			// save() returns the id even when the meta write failed: the parent as stored must hold every list (the union
			// before the first variation moves, the translated lists after); the union phase has moved nothing yet.
			$wrote = 'union' === $phase ? ( [] !== $moves ? $union : [] ) : $set;

			if ( [] !== $wrote ) {
				clean_post_cache( $target_id );
				$parent = wc_get_product( $target_id ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)

				if ( ! $parent instanceof \WC_Product ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
					$errors[] = self::unread();

					return 'union' === $phase ? $errors : self::settled( $target_id, $variable, $errors );
				}

				$persisted = self::local_options( $parent->get_attributes() ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

				foreach ( $wrote as $key => $list ) {
					if ( ( $persisted[ $key ] ?? null ) !== $list ) {
						$errors[] = __( 'attribute options kept (the product save failed)', 'perflocale' );

						return 'union' === $phase ? $errors : self::settled( $target_id, $variable, $errors );
					}
				}
			}

			if ( 'narrow' === $phase ) {
				return self::settled( $target_id, $variable, $errors );
			}

			$complete = true;

			// Each variation as read right after the provider wait, only this write's values moved.
			foreach ( $moves as $child_id => $move ) {
				clean_post_cache( $child_id );
				$child = wc_get_product( $child_id );
				$saved = 0;

				if ( $child instanceof \WC_Product_Variation ) {
					$child->set_attributes( array_replace( $values[ $child_id ], $move ) );

					try {
						$saved = $child->save();
					} catch ( \Throwable $e ) {
						$saved = 0;
					}
				}

				if ( ! is_int( $saved ) || $saved <= 0 ) {
					$complete = false;
					$errors[] = sprintf(
						/* translators: %d: variation ID */
						__( 'variation #%d kept its attribute values (its save failed)', 'perflocale' ),
						$child_id
					);
				}
			}

			if ( ! $complete ) {
				return self::settled( $target_id, $variable, $errors );
			}
		}

		return $errors;
	}

	/**
	 * Whether every variation value of an attribute is empty or one of $allowed.
	 *
	 * @param array<int, array<string>> $values  Variation values.
	 * @param string                    $key     Attribute key.
	 * @param array<int, string>        $allowed Translated options.
	 * @return bool
	 */
	private static function all_in( array $values, string $key, array $allowed ): bool {
		foreach ( $values as $attrs ) {
			if ( '' !== ( $attrs[ $key ] ?? '' ) && ! in_array( $attrs[ $key ], $allowed, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sync a variable product's price and stock data and drop its transients after the writes; returns $errors.
	 *
	 * @param int                $target_id Translated product id.
	 * @param bool               $variable  A variable product.
	 * @param array<int, string> $errors    Error reasons.
	 * @return array<int, string>
	 */
	private static function settled( int $target_id, bool $variable, array $errors ): array {
		if ( $variable ) {
			\WC_Product_Variable::sync( $target_id );
		}

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $target_id );
		}

		return $errors;
	}

	/**
	 * The reason for options kept when the product, a variation or the map could not be read.
	 *
	 * @return string
	 */
	private static function unread(): string {
		return __( 'attribute options kept (the product, a variation or the option map could not be read)', 'perflocale' );
	}

	/**
	 * Variation attribute values: variation id => key => value.
	 *
	 * @param mixed $children Variation ids (WC_Product_Variable::get_children()).
	 * @param bool  $fresh    Read each variation past the post cache.
	 * @return array<int, array<string>>|null Null when a listed variation could not be read.
	 */
	private static function local_values( $children, bool $fresh ): ?array {
		$values = [];

		foreach ( is_array( $children ) ? array_map( 'intval', $children ) : [] as $child_id ) {
			if ( $fresh ) {
				clean_post_cache( $child_id );
			}

			$child = wc_get_product( $child_id );

			if ( ! $child instanceof \WC_Product_Variation ) {
				return null;
			}

			$values[ $child_id ] = array_map( 'strval', $child->get_attributes() );
		}

		return $values;
	}

	/**
	 * The options a product holds past the sent ones: [] when it holds exactly those; the rest when an earlier try left
	 * the sent options followed by translations that map back to them (see write_local_options()); null otherwise.
	 *
	 * @param mixed                    $now        The attribute's options now.
	 * @param array<int, string>       $sent       Source options.
	 * @param string                   $key        Attribute key.
	 * @param array<int|string, mixed> $target_map The target's map.
	 * @param array<int|string, mixed> $source_map The source's map.
	 * @return array<int, string>|null
	 */
	private static function extras( $now, array $sent, string $key, array $target_map, array $source_map ): ?array {
		if ( ! is_array( $now ) || array_slice( $now, 0, count( $sent ) ) !== $sent ) {
			return null;
		}

		$extra = [];

		foreach ( array_slice( $now, count( $sent ) ) as $option ) {
			if ( ! is_string( $option ) || in_array( $option, $sent, true ) || null === self::source_option( $key, $option, $sent, $target_map, $source_map ) ) {
				return null;
			}

			$extra[] = $option;
		}

		return $extra;
	}

	/**
	 * Whether no new translation equals an option an earlier try left for another source option.
	 *
	 * @param array<int, string>       $extra      Options past the sent ones (extras()).
	 * @param array<string, string>    $translated source option => translation.
	 * @param string                   $key        Attribute key.
	 * @param array<int, string>       $sent       Source options.
	 * @param array<int|string, mixed> $target_map The target's map.
	 * @param array<int|string, mixed> $source_map The source's map.
	 * @return bool
	 */
	private static function clear_of( array $extra, array $translated, string $key, array $sent, array $target_map, array $source_map ): bool {
		foreach ( $extra as $option ) {
			$for = self::source_option( $key, $option, $sent, $target_map, $source_map );

			foreach ( $translated as $source => $t ) {
				if ( \PerfLocale\Util\Utf8::lower( $t ) === \PerfLocale\Util\Utf8::lower( $option ) && (string) $source !== $for ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Local attribute options: attribute key => options.
	 *
	 * @param mixed $attributes A product's attributes (WC_Product::get_attributes()).
	 * @return array<string, array<int, string>>
	 */
	private static function local_options( $attributes ): array {
		$out = [];

		foreach ( is_iterable( $attributes ) ? $attributes : [] as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && ! $attribute->is_taxonomy() ) {
				$out[ sanitize_title( $attribute->get_name() ) ] = array_values( array_map( 'strval', $attribute->get_options() ) );
			}
		}

		return $out;
	}

	/**
	 * A product's translated => original option map (InventorySync::LOCAL_ATTR_SOURCE_META).
	 *
	 * @param int $product_id Product id.
	 * @return array<int|string, mixed>
	 */
	private static function local_map( int $product_id ): array {
		$map = get_post_meta( $product_id, \PerfLocale\WooCommerce\InventorySync::LOCAL_ATTR_SOURCE_META, true );

		return is_array( $map ) ? $map : [];
	}

	/**
	 * The target's map read past the caches ([] when absent), or null when the read failed.
	 *
	 * @param int $product_id Product id.
	 * @return array<int|string, mixed>|null
	 */
	private static function stored_map( int $product_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		require_once dirname( __DIR__, 2 ) . '/src/Translation/SourceTrust.php';

		// One IN () key: the shape MetaTranslator's reads use.
		$rows = \PerfLocale\Translation\SourceTrust::stored_rows( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN (%s) ORDER BY meta_id ASC', $wpdb->postmeta, $product_id, \PerfLocale\WooCommerce\InventorySync::LOCAL_ATTR_SOURCE_META ) );

		if ( null === $rows ) {
			return null;
		}

		$rows = \PerfLocale\Database\MetaRows::only( $rows, \PerfLocale\WooCommerce\InventorySync::LOCAL_ATTR_SOURCE_META );
		$map  = isset( $rows[0]['meta_value'] ) && is_string( $rows[0]['meta_value'] ) ? maybe_unserialize( $rows[0]['meta_value'] ) : [];

		return is_array( $map ) ? $map : [];
	}

	/**
	 * Write the map only over the value read ($stored; added when there was none); a lost reply that stored it counts.
	 *
	 * @param int                      $product_id Product id.
	 * @param array<int|string, mixed> $map        New map.
	 * @param array<int|string, mixed> $stored     Map as read.
	 * @return bool
	 */
	private static function save_map( int $product_id, array $map, array $stored ): bool {
		$key  = \PerfLocale\WooCommerce\InventorySync::LOCAL_ATTR_SOURCE_META;
		$done = [] === $stored ? \PerfLocale\Database\MetaRows::add( $product_id, $key, wp_slash( $map ) ) : update_post_meta( $product_id, $key, wp_slash( $map ), $stored );

		if ( false !== $done ) {
			return true;
		}

		wp_cache_delete( $product_id, 'post_meta' );

		return self::stored_map( $product_id ) === $map;
	}

	/**
	 * Whether every variation value of an attribute is empty or one of its options (see source_option()).
	 *
	 * @param array<int, array<string>> $values     Variation values.
	 * @param string                    $key        Attribute key.
	 * @param array<int, string>        $sent       Source options.
	 * @param array<int|string, mixed>  $target_map The target's map.
	 * @param array<int|string, mixed>  $source_map The source's map.
	 * @return bool
	 */
	private static function values_fit( array $values, string $key, array $sent, array $target_map, array $source_map ): bool {
		foreach ( $values as $attrs ) {
			$value = $attrs[ $key ] ?? '';

			if ( '' !== $value && null === self::source_option( $key, $value, $sent, $target_map, $source_map ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The source option a variation value stands for: the option itself, or one the target's map names for a value
	 * an earlier write translated; null for any other value.
	 *
	 * @param string                   $key        Attribute key.
	 * @param string                   $value      Variation value.
	 * @param array<int, string>       $sent       Source options.
	 * @param array<int|string, mixed> $target_map The target's map.
	 * @param array<int|string, mixed> $source_map The source's map.
	 * @return string|null
	 */
	private static function source_option( string $key, string $value, array $sent, array $target_map, array $source_map ): ?string {
		if ( in_array( $value, $sent, true ) ) {
			return $value;
		}

		$own      = $target_map[ $key ] ?? null;
		$original = is_array( $own ) ? ( $own[ $value ] ?? null ) : null;

		// A digits-only original ("1000") is stored as an int.
		if ( ! is_string( $original ) && ! is_int( $original ) ) {
			return null;
		}

		$original = (string) $original;
		$theirs   = $source_map[ $key ] ?? null;

		foreach ( $sent as $option ) {
			$mapped = is_array( $theirs ) ? ( $theirs[ $option ] ?? $option ) : $option;

			if ( ( is_string( $mapped ) || is_int( $mapped ) ) && (string) $mapped === $original ) {
				return $option;
			}
		}

		return null;
	}

	/**
	 * Map a variable product's taxonomy attribute options onto the target language's sibling terms.
	 *
	 * @param array<int|string, mixed> $attributes  WC_Product_Attribute set.
	 * @param string                   $target_slug Target language slug.
	 * @return array<int|string, mixed>
	 */
	private function translate_attribute_options( array $attributes, string $target_slug ): array {
		if ( $target_slug === '' ) {
			return $attributes;
		}

		$manager = ( $this->term_manager )();

		foreach ( $attributes as $attribute ) {
			// Custom attributes carry literal strings, not term IDs: there is no sibling to map.
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->is_taxonomy() ) {
				continue;
			}

			$mapped  = [];
			$changed = false;

			foreach ( $attribute->get_options() as $term_id ) {
				$sibling = $manager->get_translation_id( (int) $term_id, $target_slug );

				if ( $sibling !== null && $sibling > 0 ) {
					$mapped[] = $sibling;
					$changed  = true;
					continue;
				}

				// Untranslated term: keep the source term so the option is still offered.
				$mapped[] = (int) $term_id;
			}

			if ( $changed ) {
				$attribute->set_options( $mapped );
			}
		}

		return $attributes;
	}

	/**
	 * Map a variation's attribute values onto the target language's sibling term slugs.
	 *
	 * So they keep matching the parent's translated options.
	 *
	 * @param mixed  $attributes  WC_Product_Variation::get_attributes(): attribute key => term slug.
	 * @param string $target_slug Target language slug.
	 * @return array<array-key, mixed> The same, values other than a known term's slug as given.
	 * @throws \UnexpectedValueException When a filter left no array: such a variation must not be copied as "any".
	 */
	private function translate_variation_attributes( mixed $attributes, string $target_slug ): array {
		if ( ! is_array( $attributes ) ) {
			throw new \UnexpectedValueException( 'The attributes of a variation are not an array.' );
		}

		if ( $target_slug === '' ) {
			return $attributes;
		}

		$manager = ( $this->term_manager )();

		foreach ( $attributes as $taxonomy => $slug ) {
			// "Any <attribute>" is stored as an empty value - keep it empty.
			if ( ! is_string( $slug ) || $slug === '' ) {
				continue;
			}

			$name = \PerfLocale\WooCommerce\AttributeTaxonomy::name( (string) $taxonomy );

			if ( $name === '' ) {
				continue;
			}

			$term = get_term_by( 'slug', $slug, $name );

			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$sibling_id = $manager->get_translation_id( (int) $term->term_id, $target_slug );

			if ( $sibling_id === null || $sibling_id <= 0 ) {
				continue;
			}

			$sibling = get_term( $sibling_id );

			if ( $sibling instanceof \WP_Term ) {
				$attributes[ $taxonomy ] = $sibling->slug;
			}
		}

		return $attributes;
	}

	/**
	 * Whether $holder_id is $product_id in another language: a linked sibling or its variation.
	 *
	 * Variations are not group-linked, but WC validates their SKUs and GTINs too.
	 *
	 * @param int                                                          $product_id Product under validation.
	 * @param int                                                          $holder_id  Other holder of the value.
	 * @param \PerfLocale\Database\Repository\TranslationGroupRepository    $repo       Group repository.
	 * @return bool
	 */
	private function is_translation_sibling( int $product_id, int $holder_id, \PerfLocale\Database\Repository\TranslationGroupRepository $repo ): bool {
		foreach ( $repo->get_translations( $product_id, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
			if ( (int) $link->object_id === $holder_id ) {
				return true;
			}
		}

		$parent        = wp_get_post_parent_id( $product_id );
		$holder_parent = wp_get_post_parent_id( $holder_id );

		// Two variations of one product, never translations of each other (the parent's links hold the parent itself).
		if ( $parent === $holder_parent ) {
			return false;
		}

		if ( $parent > 0 && $holder_parent > 0 ) {
			foreach ( $repo->get_translations( $parent, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
				if ( (int) $link->object_id === $holder_parent ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Every product or variation except $product_id holding $value in a lookup-table column.
	 *
	 * WC's is_existing_sku() query without its LIMIT 1.
	 *
	 * @param string $column     'sku' or 'global_unique_id'.
	 * @param string $value      The value to match.
	 * @param int    $product_id The product to exclude.
	 * @return int[]
	 */
	private function lookup_value_holders( string $column, string $value, int $product_id ): array {
		global $wpdb;

		// $column is interpolated as a SQL identifier - restrict it to the two
		// known lookup columns so it can never carry arbitrary input.
		if ( ! in_array( $column, [ 'sku', 'global_unique_id' ], true ) ) {
			return [];
		}

		// wp_slash() matches WC's own lookup parameter handling. Write context only (product save),
		// so no result cache.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT lookup.product_id
				FROM {$wpdb->posts} AS posts
				INNER JOIN %i AS lookup ON posts.ID = lookup.product_id
				WHERE posts.post_type IN ( 'product', 'product_variation' )
				AND posts.post_status != 'trash'
				AND lookup.%i = %s
				AND lookup.product_id <> %d",
				$wpdb->prefix . 'wc_product_meta_lookup',
				$column,
				wp_slash( $value ),
				$product_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array_map( 'intval', (array) $ids );
	}
}
