<?php
/**
 * WooCommerce products in several languages: import rows, and variations that match the original for the first time.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a row of a WooCommerce product import means, and the language side of saving it; loaded by the first row, and by
 * a save that creates a variation or changes its attributes (watch_match()).
 *
 * Languages share SKU and GTIN, so these prove the product, never the language. Only an ID of this shop does: the row's own,
 * or the parent's as id:N. What is not proven fails the row; a lone row with only a SKU means the original.
 *
 * @internal Internal to PerfLocale; not a public API.
 *
 * @phpstan-type Cells array{id: int, parent_by_id: bool, files?: bool, key?: string, importer?: string, links?: array<int, object>, given?: array{0: mixed, 1: mixed}}
 * @phpstan-type Said array{rows: array<string, true>, ids: array<int, array<string, true>>}
 * @phpstan-type Found array{batch: array<string, Said>, file: array<string, Said>}
 */
final class ProductCsv {

	/**
	 * Row key: what the file itself says, as WooCommerce overwrites it. Then: the original followed before the save, 0 for none.
	 */
	private const CELLS = 'perflocale_cells';

	/**
	 * Key of a product's own row with namesakes() for keep_terms().
	 */
	private const NAMES = 'perflocale_names';
	private const ROW   = 'perflocale_row';

	/**
	 * What a batch or file says about a SKU or GTIN it does not have (in_file()).
	 */
	private const NOTHING = [
		'rows' => [],
		'ids'  => [],
	];

	/**
	 * Cells and SKU or GTIN of the row being parsed (cells()), until note_cells() takes them.
	 *
	 * @var array{0: Cells, 1: string, 2: string}|null
	 */
	private static ?array $cells = null;

	/**
	 * Importers whose rows are asked about => the name their rows carry: a row can be stored, an object in it could not.
	 *
	 * @var \WeakMap<\WC_Product_Importer, string>|null
	 */
	private static ?\WeakMap $importers = null;

	/**
	 * What the file says about the SKUs and GTINs of a batch (look()), per importer; false when it was not read.
	 *
	 * @var \WeakMap<object, Found|false>|null
	 */
	private static ?\WeakMap $found = null;

	/**
	 * The languages of the parents a batch names, per importer.
	 *
	 * @var \WeakMap<object, array<int, array<int, object>>>|null
	 */
	private static ?\WeakMap $parents = null;

	/**
	 * The last "blog:product" namesakes() read, and its answer: the rows of a product come together.
	 *
	 * @var array{0: string, 1: array<string, array<int, array<string, string>>>}|null
	 */
	private static ?array $namesakes = null;

	/**
	 * Products a row is saving => whether their stock was kept from the other languages. Weak: a failed save leaves nothing.
	 *
	 * @var \WeakMap<object, bool>|null
	 */
	private static ?\WeakMap $saving = null;

	/**
	 * Variations being saved in a way that can make a pair => the original's variation they had before (null: unread), and
	 * once asked the one they have now. `own`: keeps_stock().
	 *
	 * @var \WeakMap<object, array{was: int|null, own: bool, source?: int}>|null
	 */
	private static ?\WeakMap $matching = null;

	/**
	 * Variations this request created: a number typed there was never sold from.
	 *
	 * @var \WeakMap<object, true>|null
	 */
	private static ?\WeakMap $created = null;

	/**
	 * Variations a row is saving that keep their own stock when they match another one of the original (keeps_stock()).
	 *
	 * @var \WeakMap<object, true>|null
	 */
	private static ?\WeakMap $keeping = null;

	/**
	 * Variations a row is saving with other attributes => the ones they had (settle_freed()).
	 *
	 * @var \WeakMap<object, array<string, string>>|null
	 */
	private static ?\WeakMap $freed = null;

	/**
	 * "blog:variation" whose flow still runs its own full copy, which sends nothing.
	 *
	 * @var array<string, true>
	 */
	private static array $settled = [];

	/**
	 * "blog:parent" => variations that fitted more than one, and whether each keeps its own stock: another save of the
	 * request can make them clear.
	 *
	 * @var array<string, array<int, bool>>
	 */
	private static array $unclear = [];

	/**
	 * WooCommerce's product import screen, first step: say which rows count, when the shop has several languages.
	 *
	 * @return void
	 */
	public static function import_screen(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Which step is shown; WooCommerce's own test. sanitize_key() is the sanitiser.
		$step = isset( $_REQUEST['step'] ) ? sanitize_key( Scalar::str( wp_unslash( $_REQUEST['step'] ) ) ) : 'upload';

		if ( 'upload' === $step && null !== InventorySyncHooks::instance() && count( \PerfLocale\Plugin::get_instance()->lang_repo()->get_active() ) > 1 ) {
			// The form itself has no hook.
			add_action( 'admin_notices', [ self::class, 'print_notice' ] );
		}
	}

	/**
	 * Print the import screen's notice. Without Inventory Sync or Price Sync each language has its own stock or price.
	 *
	 * @return void
	 */
	public static function print_notice(): void {
		$plugin = \PerfLocale\Plugin::get_instance();
		$set    = $plugin->has( 'settings' ) ? $plugin->get( 'settings' ) : null;
		$shared = (bool) InventorySyncHooks::instance()?->sync_enabled() && ( null === $set || ! method_exists( $set, 'get' ) || (bool) $set->get( 'wc_sync_prices', true ) );
		$text   = $shared ? [ esc_html__( 'Change prices and stock on the original product\'s row.', 'perflocale' ) ] : [];
		$text[] = esc_html__( 'Keep the ID column.', 'perflocale' );
		$text[] = esc_html__( 'Without it, a row changes the original product, also its name and description, when languages share the SKU.', 'perflocale' );

		wp_admin_notice( implode( ' ', $text ), [ 'type' => 'info' ] );
	}

	/**
	 * Read a row's own cells before WooCommerce parses them.
	 *
	 * @param mixed $row  Raw row (woocommerce_product_importer_before_set_parsed_data).
	 * @param mixed $keys Column index => field.
	 * @return void
	 */
	public static function read_cells( $row, $keys = [] ): void {
		self::$cells = self::cells( $row, $keys );

		self::$cells[0]['files'] = is_array( $keys ) && [] !== preg_grep( '/^downloads:/', array_filter( $keys, 'is_string' ) );

		add_filter( 'woocommerce_product_importer_parsed_data', [ self::class, 'note_cells' ], PHP_INT_MAX, 2 );
	}

	/**
	 * A raw row's ID (0: empty, -1: not a number), whether its parent is named as id:N; its SKU, else GTIN, as rows are
	 * compared by it; its other values; the SKU or GTIN as WooCommerce looks for it.
	 *
	 * @param mixed $row  Raw row.
	 * @param mixed $keys Column index => field.
	 * @return array{0: Cells, 1: string, 2: string, 3: string}
	 */
	private static function cells( $row, $keys ): array {
		$text = [];

		foreach ( is_array( $row ) && is_array( $keys ) ? $row : [] as $index => $cell ) {
			$text[ Scalar::str( is_array( $keys ) ? $keys[ $index ] ?? '' : '' ) ] = Scalar::str( $cell );
		}

		// Columns the import leaves out.
		unset( $text[''] );

		$id  = trim( $text['id'] ?? '' );
		$sku = self::sku( $text['sku'] ?? '' );
		$key = '' !== $sku ? self::sku_key( $sku ) : self::gtin_key( $text['global_unique_id'] ?? '' );

		return [
			[
				'id'           => absint( $id ) > 0 || '' === $id || is_numeric( $id ) ? absint( $id ) : -1,
				// WooCommerce's own test (parse_relative_field()).
				'parent_by_id' => 1 === preg_match( '/^id:\d+$/', $text['parent_id'] ?? '' ),
			],
			$key,
			implode( "\0", array_diff_key( $text, [ 'id' => 1 ] ) ),
			'' !== $sku ? $sku : (string) preg_replace( '/[^0-9Xx\-]/', '', $text['global_unique_id'] ?? '' ),
		];
	}

	/**
	 * A SKU as rows are compared by it; 's:' for none.
	 *
	 * @param string $sku SKU cell.
	 * @return string
	 */
	private static function sku_key( string $sku ): string {
		return 's:' . strtolower( self::sku( $sku ) );
	}

	/**
	 * A SKU cell without the quote WooCommerce's export puts before = + - @ (unescape_data()).
	 *
	 * @param string $sku SKU cell.
	 * @return string
	 */
	private static function sku( string $sku ): string {
		// Nothing to clean in most: every batch reads the whole file.
		if ( 1 === preg_match( '/^[\w.\-]*$/D', $sku ) ) {
			return $sku;
		}

		// Before 11.1 WooCommerce looks for the SKU as written.
		$version = defined( 'WC_VERSION' ) ? constant( 'WC_VERSION' ) : '';
		$cleans  = is_string( $version ) && version_compare( $version, '11.1', '>=' );
		$sku     = (string) preg_replace( "/^'(?=[=+\-@])/", '', $cleans ? $sku : trim( $sku ) );

		return $cleans ? sanitize_text_field( $sku ) : $sku;
	}

	/**
	 * A GTIN as rows are compared by it; '' for none.
	 *
	 * @param string $gtin GTIN cell.
	 * @return string
	 */
	private static function gtin_key( string $gtin ): string {
		$gtin = (string) preg_replace( '/[^0-9x]/', '', strtolower( $gtin ) );

		return '' === $gtin ? '' : 'g:' . $gtin;
	}

	/**
	 * Attach the cells to the parsed row, and to one that proves no language what meant() asks the file with.
	 *
	 * @param mixed $data     Parsed row; WooCommerce also filters all rows at once, with no row being parsed.
	 * @param mixed $importer The importer.
	 * @return mixed
	 */
	public static function note_cells( $data, $importer = null ) {
		if ( ! is_array( $data ) || null === self::$cells ) {
			return $data;
		}

		[ $cells, $key ] = self::$cells;
		self::$cells     = null;

		if ( 0 === $cells['id'] && $importer instanceof \WC_Product_Importer && 'variation' === ( $data['type'] ?? '' ) && Scalar::int( $data['id'] ?? 0 ) <= 0 ) {
			try {
				$named = Scalar::int( $data['parent_id'] ?? 0 );

				if ( $named > 0 ) {
					self::$parents              ??= new \WeakMap();
					self::$parents[ $importer ] ??= [];

					if ( ! isset( self::$parents[ $importer ][ $named ] ) ) {
						self::$parents[ $importer ][ $named ] = self::links( $named );
					}

					$cells['links'] = self::$parents[ $importer ][ $named ];

					// WooCommerce checks a new variation's value next; prepare_row() decides again for the product the row means.
					if ( count( $cells['links'] ) > 1 && isset( $data['raw_attributes'] ) ) {
						$given          = $data['raw_attributes'];
						$data           = self::as_offered( $data, $named );
						$cells['given'] = [ $given, $data['raw_attributes'] ?? null ];
					}
				}
			} catch ( \RuntimeException ) {
				// Thrown here it would end the batch: prepare_row() reads again, and fails the row.
				unset( $cells['links'] );
			}
		}

		if ( $cells['id'] <= 0 && ! $cells['parent_by_id'] && $importer instanceof \WC_Product_Importer ) {
			self::$importers              ??= new \WeakMap();
			self::$importers[ $importer ] ??= bin2hex( random_bytes( 8 ) );
			$cells['key']                   = $key;
			$cells['importer']              = self::$importers[ $importer ];
		}

		$data[ self::CELLS ] = $cells;

		return $data;
	}





	/**
	 * One attribute of a parsed row, as WooCommerce finds it in the product: name, value, whether it is a global one.
	 *
	 * @param mixed        $one Attribute of the row.
	 * @param array<mixed> $has The product's attributes.
	 * @return array{0: string, 1: string, 2: bool}|null Null when the product does not have it.
	 */
	private static function given( $one, array $has ): ?array {
		$one  = is_array( $one ) ? $one : [];
		$name = Scalar::str( $one['name'] ?? '' );
		$key  = sanitize_title( $name );

		if ( ! empty( $one['taxonomy'] ) && function_exists( 'wc_get_attribute_taxonomies' ) && function_exists( 'wc_attribute_taxonomy_name' ) && function_exists( 'wc_attribute_taxonomy_id_by_name' ) ) {
			$slug     = array_search( $name, array_column( (array) wc_get_attribute_taxonomies(), 'attribute_label', 'attribute_name' ), true );
			$taxonomy = Scalar::str( wc_attribute_taxonomy_name( false === $slug ? $name : (string) $slug ) );
			$key      = wc_attribute_taxonomy_id_by_name( $taxonomy ) > 0 ? sanitize_title( $taxonomy ) : $key;
		}

		$attribute = $has[ $key ] ?? null;

		return is_object( $attribute ) && method_exists( $attribute, 'get_name' ) && method_exists( $attribute, 'is_taxonomy' )
			? [ Scalar::str( $attribute->get_name() ), Scalar::str( current( (array) ( $one['value'] ?? [] ) ) ), (bool) $attribute->is_taxonomy() ]
			: null;
	}

	/**
	 * The term WooCommerce's importer takes for a value.
	 *
	 * @param string $value    Value.
	 * @param string $taxonomy Taxonomy.
	 * @param string $by       'name' or 'slug'.
	 * @return \WP_Term|null
	 * @throws \RuntimeException When it was not read.
	 */
	private static function term( string $value, string $taxonomy, string $by = 'name' ): ?\WP_Term {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$term = get_term_by( $by, $value, $taxonomy );

		if ( ! $term instanceof \WP_Term && '' !== $wpdb->last_error ) {
			self::refuse_unread();
		}

		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * A variation's row with the slug of the term its product offers wherever WooCommerce, which looks a value up by its
	 * name, would store another language's term of that name. WooCommerce keeps a slug as it is.
	 *
	 * @param array<mixed> $data   Parsed row.
	 * @param int          $parent Its product, translated.
	 * @return array<mixed>
	 * @throws \RuntimeException When a read failed.
	 */
	private static function as_offered( array $data, int $parent ): array {
		$given   = is_array( $data['raw_attributes'] ?? null ) ? $data['raw_attributes'] : [];
		$offered = [] === $given ? [] : self::namesakes( $parent );
		$product = [] === $offered ? null : self::product( $parent );

		if ( [] !== $offered && null === $product ) {
			self::refuse_unread();
		}

		$has = null !== $product && method_exists( $product, 'get_attributes' ) ? (array) $product->get_attributes() : [];

		foreach ( $given as $at => $one ) {
			[ $taxonomy, $value ] = self::given( $one, $has ) ?? [ '', '' ];

			$slug = '' !== $value && isset( $offered[ $taxonomy ] ) ? self::kept( $offered[ $taxonomy ], self::term( $value, $taxonomy ), $value, $taxonomy ) : '';

			// A term can also be named like that slug.
			if ( '' !== $slug && ( self::term( $slug, $taxonomy )->slug ?? sanitize_title( $slug ) ) === $slug ) {
				$given[ $at ] = [ 'value' => [ $slug ] ] + (array) $one;
			}
		}

		return [] === $given ? $data : [ 'raw_attributes' => $given ] + $data;
	}

	/**
	 * Keep the terms a translated product offers when its own row names them: WooCommerce would take another language's
	 * term of that name, also as the default value. By ID, as WooCommerce makes a new term of a slug here.
	 *
	 * @param mixed $product Object WooCommerce saves next.
	 * @param mixed $data    Its row.
	 * @return mixed
	 * @throws \RuntimeException When a term was not read; WooCommerce lists the row as failed.
	 */
	public static function keep_terms( $product, $data = [] ) {
		$data = is_array( $data ) ? $data : [];

		/** @var array<string, array<int, array<string, string>>> $names namesakes(), from prepare_row(). */
		$names = is_array( $data[ self::NAMES ] ?? null ) ? $data[ self::NAMES ] : [];

		if ( [] === $names || ! is_object( $product ) || ! method_exists( $product, 'get_attributes' ) || ! method_exists( $product, 'get_default_attributes' ) || ! method_exists( $product, 'set_default_attributes' ) ) {
			return $product;
		}

		$has = (array) $product->get_attributes( 'edit' );

		foreach ( $has as $attribute ) {
			if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'get_name' ) || ! method_exists( $attribute, 'get_options' ) || ! method_exists( $attribute, 'set_options' ) ) {
				continue;
			}

			$taxonomy = Scalar::str( $attribute->get_name() );

			if ( isset( $names[ $taxonomy ] ) ) {
				$options = (array) $attribute->get_options();

				foreach ( $options as $at => $option ) {
					$slug           = is_string( $option ) ? self::kept( $names[ $taxonomy ], self::term( $option, $taxonomy ), $option, $taxonomy ) : '';
					$options[ $at ] = '' !== $slug ? self::term( $slug, $taxonomy, 'slug' )->term_id ?? $option : $option;
				}

				$attribute->set_options( $options );
			}
		}

		$defaults = (array) $product->get_default_attributes( 'edit' );

		foreach ( (array) ( $data['raw_attributes'] ?? [] ) as $one ) {
			$taxonomy = self::given( $one, $has )[0] ?? '';

			if ( isset( $names[ $taxonomy ], $defaults[ $taxonomy ] ) ) {
				$slug                  = Scalar::str( $defaults[ $taxonomy ] );
				$defaults[ $taxonomy ] = self::kept( $names[ $taxonomy ], self::term( $slug, $taxonomy, 'slug' ), Scalar::str( is_array( $one ) ? $one['default'] ?? '' : '' ), $taxonomy ) ?: $slug; // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- '': WooCommerce's is right.
			}
		}

		$product->set_default_attributes( $defaults );

		return $product;
	}

	/**
	 * The one offered term a value names, as WordPress compares names: the database can call "Rose" and "Rosé" equal.
	 *
	 * @param array<int, array<string, string>> $names    namesakes() of the taxonomy.
	 * @param \WP_Term|null                     $term     Term WooCommerce takes.
	 * @param string                            $value    Value in the file.
	 * @param string                            $taxonomy Taxonomy.
	 * @return string Its slug, '' when WooCommerce's term stays.
	 */
	private static function kept( array $names, ?\WP_Term $term, string $value, string $taxonomy ): string {
		$name = strtolower( stripslashes( Scalar::str( sanitize_term_field( 'name', $value, 0, $taxonomy, 'db' ) ) ) );
		$same = array_keys( array_map( 'strtolower', $names[ $term->term_id ?? 0 ] ?? [] ), $name, true );

		return 1 === count( $same ) ? (string) $same[0] : '';
	}

	/**
	 * The terms a product does not offer that have the name of one it does, as the database compares names.
	 *
	 * @param int $parent Product.
	 * @return array<string, array<int, array<string, string>>> By taxonomy and the other term's ID: slug => name of each offered one.
	 * @throws \RuntimeException When they were not read.
	 */
	private static function namesakes( int $parent ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$key = get_current_blog_id() . ':' . $parent;

		if ( ( self::$namesakes[0] ?? '' ) !== $key ) {
			$out = [];

			foreach ( self::rows( $wpdb->prepare( 'SELECT x.taxonomy, t.slug, t.name, n.term_id FROM %i r INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.taxonomy LIKE %s INNER JOIN %i t ON t.term_id = x.term_id INNER JOIN %i n ON n.name = t.name AND n.term_id <> t.term_id INNER JOIN %i y ON y.term_id = n.term_id AND y.taxonomy = x.taxonomy LEFT JOIN %i o ON o.object_id = r.object_id AND o.term_taxonomy_id = y.term_taxonomy_id WHERE r.object_id = %d AND o.object_id IS NULL', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->esc_like( 'pa_' ) . '%', $wpdb->terms, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $parent ) ) as $row ) {
				$out[ Scalar::str( $row['taxonomy'] ?? '' ) ][ Scalar::int( $row['term_id'] ?? 0 ) ][ Scalar::str( $row['slug'] ?? '' ) ] = Scalar::str( $row['name'] ?? '' );
			}

			self::$namesakes = [ $key, $out ];
		}

		return self::$namesakes[1];
	}


	/**
	 * What the whole file says about a row's product, by its SKU and by its GTIN: the different rows that prove no language,
	 * and the IDs named beside it. The same line twice says one thing. The batch and the file are two answers, as an importer
	 * can change the rows it read. Nothing for a row carried out without its importer. Read once per batch, and only when a row needs it.
	 *
	 * @param array<mixed> $cells The row's cells.
	 * @param int          $meant The product it would change.
	 * @return array{batch: Said, file: Said} Rows by the hash of their values without the ID.
	 * @throws \RuntimeException When the file was not read to its end.
	 */
	private static function in_file( array $cells, int $meant ): array {
		$found = [];

		foreach ( self::$importers ?? [] as $importer => $name ) {
			if ( ( $cells['importer'] ?? '' ) === $name ) {
				self::$found              ??= new \WeakMap();
				self::$found[ $importer ] ??= self::look( $importer );
				$found                      = self::$found[ $importer ];
			}
		}

		if ( false === $found ) {
			self::refuse_unread();
		}

		$out  = [
			'batch' => self::NOTHING,
			'file'  => self::NOTHING,
		];
		$keys = [ Scalar::str( $cells['key'] ?? '' ), self::sku_key( Scalar::str( get_post_meta( $meant, '_sku', true ) ) ), self::gtin_key( Scalar::str( get_post_meta( $meant, '_global_unique_id', true ) ) ) ];

		foreach ( [ 'batch', 'file' ] as $where ) {
			foreach ( array_intersect_key( $found[ $where ] ?? [], array_flip( $keys ) ) as $said ) {
				$out[ $where ]['rows'] += $said['rows'];

				foreach ( $said['ids'] as $id => $rows ) {
					$out[ $where ]['ids'][ $id ] = ( $out[ $where ]['ids'][ $id ] ?? [] ) + $rows;
				}
			}
		}

		return $out;
	}

	/**
	 * Collect in_file()'s answers for every SKU and GTIN of the batch.
	 *
	 * @param \WC_Product_Importer $importer The importer.
	 * @return Found|false False when the file was not read to its end.
	 * @throws \RuntimeException When the products were not read.
	 */
	private static function look( \WC_Product_Importer $importer ): array|false {
		$batch = array_filter( (array) $importer->get_raw_data(), 'is_array' );
		$keys  = (array) $importer->get_mapped_keys();
		$asked = [];
		// WooCommerce finds a product by its GTIN since 11.2; before, such a row changes none.
		$gtin = method_exists( $importer, 'match_product_id_by_global_unique_id' );

		foreach ( $batch as $row ) {
			[ $cells, $key, , $value ] = self::cells( $row, $keys );

			if ( '' !== $key && ( $gtin || 's' === $key[0] ) && $cells['id'] <= 0 && ! $cells['parent_by_id'] ) {
				$asked[ $key ] = $value;
			}
		}

		$both  = $gtin && in_array( 'sku', $keys, true ) && in_array( 'global_unique_id', $keys, true );
		$empty = array_fill_keys( array_merge( array_keys( $asked ), $both ? self::other_keys( $asked ) : [] ), self::NOTHING );
		$found = [
			'batch' => $empty,
			'file'  => $empty,
		];

		$note = static function ( array $row, string $where = 'file' ) use ( $keys, &$found ): void {
			[ $cells, $key, $values ] = self::cells( $row, $keys );

			if ( ! isset( $found[ $where ][ $key ] ) || ( $cells['id'] <= 0 && $cells['parent_by_id'] ) ) {
				return;
			}

			if ( $cells['id'] > 0 ) {
				$found[ $where ][ $key ]['ids'][ $cells['id'] ][ md5( $values ) ] = true;
			} elseif ( count( $found[ $where ][ $key ]['rows'] ) < 2 ) {
				$found[ $where ][ $key ]['rows'][ md5( $values ) ] = true;
			}
		};

		foreach ( $batch as $row ) {
			$note( $row, 'batch' );
		}

		return self::each_file_row( $importer, $keys, static fn( string $key ): bool => isset( $empty[ $key ] ), $note ) ? $found : false;
	}

	/**
	 * Every SKU and GTIN of the products that have one of these: another row can name the same product by the other one.
	 *
	 * @param array<string, string> $asked Key => SKU or GTIN as WooCommerce looks for it.
	 * @return list<string> Keys.
	 * @throws \RuntimeException When they were not read.
	 */
	private static function other_keys( array $asked ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$out = [];

		foreach ( [
			's' => 'sku',
			'g' => 'global_unique_id',
		] as $kind => $column ) {
			$values = array_values( array_filter( $asked, static fn( string $key ): bool => $kind === $key[0], ARRAY_FILTER_USE_KEY ) );

			if ( [] === $values ) {
				continue;
			}

			$in = implode( ',', array_fill( 0, count( $values ), '%s' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is only %s.
			foreach ( self::rows( $wpdb->prepare( "SELECT DISTINCT m.meta_key, m.meta_value FROM %i l INNER JOIN %i m ON m.post_id = l.product_id AND m.meta_key IN ('_sku', '_global_unique_id') WHERE l.%i IN ({$in})", $wpdb->prefix . 'wc_product_meta_lookup', $wpdb->postmeta, $column, ...$values ) ) as $row ) {
				$value = Scalar::str( $row['meta_value'] ?? '' );
				$out[] = '_sku' === ( $row['meta_key'] ?? '' ) ? self::sku_key( $value ) : self::gtin_key( $value );
			}
		}

		return array_values( array_diff( $out, [ '', 's:' ] ) );
	}

	/**
	 * Read the rows of the importer's file, as its read_file() does: WooCommerce hands over one batch only.
	 *
	 * fgetcsv() is slow, so a line that is a whole row by itself is passed over when its SKU is not wanted.
	 *
	 * @param \WC_Product_Importer         $importer The importer.
	 * @param array<mixed>                 $keys     Column index => field.
	 * @param callable(string): bool       $wanted   Whether a SKU (sku_key()) matters.
	 * @param callable(array<mixed>): void $each     Called with every row that can matter.
	 * @return bool False when the file could not be read to its end; true without a file (another plugin's importer).
	 * @throws \RuntimeException When a cell could not be converted.
	 */
	private static function each_file_row( \WC_Product_Importer $importer, array $keys, callable $wanted, callable $each ): bool {
		// It has no getter.
		$file = Scalar::str( ( new \ReflectionProperty( $importer, 'file' ) )->getValue( $importer ) );

		if ( '' === $file ) {
			return true;
		}

		$params = $importer->get_params();
		$csv    = [ Scalar::str( $params['delimiter'] ?? ',' ), Scalar::str( $params['enclosure'] ?? '"' ), Scalar::str( $params['escape'] ?? "\0" ) ];
		$plain  = in_array( Scalar::str( $params['character_encoding'] ?? '' ), [ '', '0', 'UTF-8' ], true );

		if ( ! $plain && ! method_exists( $importer, 'adjust_character_encoding' ) ) {
			return false;
		}

		// WooCommerce's own conversion, as its read_file() uses it. It is private: a text it does not give counts as unread.
		$decode = $plain ? null : new \ReflectionMethod( $importer, 'adjust_character_encoding' );
		$utf8   = static function ( $cell ) use ( $importer, $decode ): string {
			try {
				$text = null === $decode ? Scalar::str( $cell ) : $decode->invoke( $importer, Scalar::str( $cell ) );
			} catch ( \Throwable ) {
				$text = null;
			}

			return is_string( $text ) ? $text : self::refuse_unread();
		};
		$line   = self::line_pattern( $keys, ...$csv );
		$gtin   = in_array( 'global_unique_id', $keys, true );

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.PHP.NoSilencedErrors.Discouraged -- Row by row, as WooCommerce reads it; a failed open is answered below.
		$handle = @fopen( $file, 'rb' );

		if ( false === $handle ) {
			return false;
		}

		fgetcsv( $handle, 0, ...$csv );

		while ( true ) {
			$text = '' === $line ? '' : fgets( $handle );

			if ( false === $text ) {
				break;
			}

			if ( '' !== $text ) {
				if ( 1 === preg_match( $line, $text, $m ) ) {
					$sku = self::sku_key( $utf8( str_starts_with( $m[1], $csv[1] ) ? str_replace( $csv[1] . $csv[1], $csv[1], substr( $m[1], 1, -1 ) ) : $m[1] ) );

					if ( 's:' === $sku ? ! $gtin : ! $wanted( $sku ) ) {
						continue;
					}
				}

				fseek( $handle, -strlen( $text ), SEEK_CUR );
			}

			$row = fgetcsv( $handle, 0, ...$csv );

			if ( false === $row ) {
				break;
			}

			$each( array_map( $utf8, $row ) );
		}

		$whole = feof( $handle );
		fclose( $handle );
		// phpcs:enable

		return $whole;
	}

	/**
	 * A pattern for a line that is one whole, well-formed row, with its SKU cell; '' when there can be none.
	 *
	 * @param array<mixed> $keys      Column index => field.
	 * @param string       $delimiter Delimiter.
	 * @param string       $quote     Enclosure.
	 * @param string       $escape    Escape character; WooCommerce uses none ("\0").
	 * @return string
	 */
	private static function line_pattern( array $keys, string $delimiter, string $quote, string $escape ): string {
		// Of several SKU columns the last one counts, as in cells().
		$at = array_keys( $keys, 'sku', true );

		if ( [] === $at || 1 !== strlen( $delimiter ) || 1 !== strlen( $quote ) || ! in_array( $escape, [ '', "\0" ], true ) ) {
			return '';
		}

		// Beside a NUL, WooCommerce's escape character, fgetcsv() finds other ends.
		$d    = preg_quote( $delimiter, '/' );
		$q    = preg_quote( $quote, '/' );
		$cell = "(?:{$q}(?:[^{$q}\\x00]++|{$q}{$q})*+{$q}|[^{$q}{$d}\r\n\\x00]*+)";

		return "/^(?:{$cell}{$d}){" . (int) end( $at ) . "}({$cell})(?:{$d}{$cell})*+\r?\n?$/D";
	}

	/**
	 * Decide which product and language a row means, before WooCommerce loads it: set its ID and its parent, and leave the
	 * shared values of a translation's row to the original's.
	 *
	 * @param mixed $data Parsed row (woocommerce_product_import_process_item_data).
	 * @return mixed
	 * @throws \RuntimeException When the meaning is not proven; WooCommerce lists the row as failed.
	 */
	public static function prepare_row( $data ) {
		$sync = InventorySyncHooks::instance();

		if ( ! is_array( $data ) || null === $sync ) {
			return $data;
		}

		$id    = Scalar::int( $data['id'] ?? 0 );
		$cells = is_array( $data[ self::CELLS ] ?? null ) ? $data[ self::CELLS ] : [];
		$cell  = Scalar::int( $cells['id'] ?? $id );
		$by_id = ! empty( $cells['parent_by_id'] );
		$named = Scalar::int( $data['parent_id'] ?? 0 );

		/** @var array<int, object>|null $read */
		$read = $cells['links'] ?? null;
		/** @var array{0: mixed, 1: mixed}|null $given */
		$given = $cells['given'] ?? null;

		unset( $data[ self::CELLS ] );

		// Unless another plugin changed them since.
		if ( null !== $given && ( $data['raw_attributes'] ?? null ) === $given[1] ) {
			$data['raw_attributes'] = $given[0];
		}

		// As WooCommerce does right after this filter.
		$sku = $id <= 0 ? Scalar::str( $data['sku'] ?? '' ) : '';
		$id  = '' !== $sku ? self::by_sku( $sku ) : $id;

		$type    = $id > 0 ? get_post_type( $id ) : false;
		$missing = ! in_array( $type, [ 'product', 'product_variation' ], true );

		if ( false === $type && $id > 0 && self::exists( $id ) ) {
			self::refuse_unread();
		}

		if ( $missing || in_array( get_post_status( $id ), [ 'importing', 'importing-cleanup' ], true ) ) {
			// WooCommerce before 11.4, and any version when the parent is named by ID, does not ask the SKU for such a row.
			$holder = $missing && $cell > 0 && '' !== Scalar::str( $data['sku'] ?? '' ) ? self::by_sku( Scalar::str( $data['sku'] ) ) : 0;

			// The SKU found it, so no type is an unread one.
			if ( $holder > 0 && false === get_post_type( $holder ) ) {
				self::refuse_unread();
			}

			if ( $holder > 0 && count( self::links( 'product_variation' === get_post_type( $holder ) ? (int) wp_get_post_parent_id( $holder ) : $holder ) ) > 1 ) {
				self::refuse_id( $cell );
			}

			// WooCommerce gives every ID a new product when it does not update; a parent named by ID is then still proven.
			return 'variation' === ( $data['type'] ?? '' ) && $named > 0 ? self::new_variation( $data, $named, $cell < 0 || ( $cell > 0 && ( $missing || ! $by_id ) ) ? $cell : 0, $read ) : $data;
		}

		$parent = 'product_variation' === $type ? (int) wp_get_post_parent_id( $id ) : 0;
		$links  = $parent > 0 && $parent === $named && null !== $read ? $read : self::links( $parent > 0 ? $parent : $id );
		$found  = $cell !== $id && ( $cell <= 0 || Scalar::int( get_post_meta( $id, '_original_id', true ) ) !== $cell );

		if ( count( $links ) <= 1 ) {
			return 'product_variation' === $type && $named > 0 && $named !== $parent ? self::move( $data, $named, $found ? $cell : 0 ) : $data;
		}

		$original = self::original( $links );

		if ( $found && 0 !== $cell ) {
			self::refuse_id( $cell );
		}

		if ( $found ) {
			// WooCommerce looks at the GTIN only when the row has neither ID nor SKU.
			$key        = '' !== $sku ? '_sku' : '_global_unique_id';
			$id         = $parent > 0 && $named > 0 && $named !== $parent && ( $by_id || ! isset( $links[ $named ] ) )
				? self::under( $sync, $key, $id, $parent, $links, $named )
				: ( $by_id && $named === $parent ? $id : self::meant( $sync, $key, $id, $parent, $links, $original, $cells ) );
			$parent     = $parent > 0 ? (int) wp_get_post_parent_id( $id ) : 0;
			$data['id'] = $id;
		}

		// Another language of its own product never becomes the parent, unless a row with an ID names it by ID.
		if ( $parent > 0 && $named !== $parent && isset( $links[ $named ] ) && ( $found || ! $by_id ) ) {
			$data['parent_id'] = $parent;
			$named             = $parent;
		}

		if ( $parent > 0 ) {
			$data = self::as_offered( $data, $named > 0 ? $named : $parent );
		} else {
			$names = isset( $data['raw_attributes'] ) ? self::namesakes( $id ) : [];

			// This row can change what the product offers.
			self::$namesakes = null;

			if ( [] !== $names ) {
				$data[ self::NAMES ] = $names;

				// Early: a shop's own filter has the last word.
				add_filter( 'woocommerce_product_import_pre_insert_product_object', [ self::class, 'keep_terms' ], 5, 2 );
			}
		}

		// Its language after the move counts, so settle_row() decides then.
		if ( $parent > 0 && $named > 0 && $named !== $parent ) {
			return self::announce( $data, 0 );
		}

		$source  = self::source( $sync, $id, $parent, $original );
		$product = $source > 0 ? self::product( $id ) : null;
		$follows = $product instanceof \WC_Product && InventoryFieldSync::syncs_import( $product ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		if ( $follows && $parent > 0 && is_array( $data['raw_attributes'] ?? null ) && self::leaves( $sync, $product, $parent, $original, $data['raw_attributes'] ) ) {
			$follows = false;
		}

		return self::announce( $follows ? $sync->fields()->without_shared( $data, $id, $parent > 0, $source, ! empty( $cells['files'] ) ) : $data, $follows ? $source : 0 );
	}

	/**
	 * Whether a row gives a translated variation other attributes, which none of the original has: its values are then its own.
	 *
	 * @param InventorySync $sync      The sync.
	 * @param object        $variation Variation as stored.
	 * @param int           $parent    Its product.
	 * @param int           $original  The product in the default language.
	 * @param array<mixed>  $given     Attributes of the row.
	 * @return bool
	 * @throws \RuntimeException When a read failed.
	 */
	private static function leaves( InventorySync $sync, object $variation, int $parent, int $original, array $given ): bool {
		$product = self::product( $parent );
		$has     = null !== $product && method_exists( $product, 'get_attributes' ) ? (array) $product->get_attributes() : self::refuse_unread();
		$was     = InventoryFieldSync::attributes( $variation );
		$out     = array_fill_keys( array_keys( $was ), '' );

		// As WooCommerce's set_variation_data() stores them.
		foreach ( $given as $one ) {
			[ $name, $value, $global ] = self::given( $one, $has ) ?? [ '', '', false ];

			if ( '' !== $name ) {
				$out[ sanitize_title( $name ) ] = $global && '' !== $value ? self::term( $value, $name )->slug ?? sanitize_title( $value ) : $value;
			}
		}

		$now = (string) wp_json_encode( $sync->normalise_variation_attrs( $out, $parent ) );

		if ( (string) wp_json_encode( $sync->normalise_variation_attrs( $was, $parent ) ) === $now ) {
			return false;
		}

		self::check_terms( $sync, [ array_combine( array_map( static fn( $key ): string => 'attribute_' . $key, array_keys( $out ) ), array_map( static fn( string $value ): array => [ $value ], array_values( $out ) ) ) ] );

		return ! in_array( $now, self::signatures( $sync, self::variations( $original, $original ), true ), true );
	}

	/**
	 * Hand the decision to the save in the row itself, so a row that fails leaves nothing behind.
	 *
	 * @param array<mixed> $data   Parsed row.
	 * @param int          $source The original it follows, 0 for none.
	 * @return array<mixed>
	 */
	private static function announce( array $data, int $source ): array {
		add_filter( 'woocommerce_product_import_pre_insert_product_object', [ self::class, 'watch_save' ], PHP_INT_MAX, 2 );

		return [ self::ROW => $source ] + $data;
	}

	/**
	 * The variation a row without an ID means when it names a parent that is not the one of the variation its SKU found.
	 *
	 * @param InventorySync      $sync   The sync.
	 * @param string             $key    Meta key of the SKU or GTIN that found it.
	 * @param int                $id     Variation found.
	 * @param int                $parent Its parent.
	 * @param array<int, object> $links  Its product in every language.
	 * @param int                $named  Parent the row names.
	 * @return int
	 * @throws \RuntimeException When the row does not say which language is meant.
	 */
	private static function under( InventorySync $sync, string $key, int $id, int $parent, array $links, int $named ): int {
		if ( isset( $links[ $named ] ) ) {
			$there = self::counterpart( $sync, $id, $parent, $named );

			if ( 0 === $there ) {
				throw new \RuntimeException( esc_html__( 'The parent of this row has no variation like the one its SKU or GTIN belongs to in another language, so nothing was changed. To add a new variation, give this row a SKU of its own.', 'perflocale' ) );
			}
		} else {
			// A move to another product: only a SKU of its own says which language moves.
			$there = self::shares_key( $sync, $key, $id, $parent, $links ) ? 0 : $id;
		}

		if ( $there <= 0 ) {
			self::refuse_variation();
		}

		return $there;
	}

	/**
	 * The row does not say which language's variation it means.
	 *
	 * @return never
	 * @throws \RuntimeException Always; WooCommerce lists the row as failed.
	 */
	private static function refuse_variation(): never {
		throw new \RuntimeException( esc_html__( 'The SKU or GTIN of this row belongs to a variation in several languages, and the row does not say which one is meant, so nothing was changed. Enter the ID of the variation.', 'perflocale' ) );
	}

	/**
	 * The variations of a product, in all its languages, that have the SKU or GTIN of this one, itself included.
	 *
	 * @param string    $key      Its meta key.
	 * @param int       $id       Variation.
	 * @param list<int> $products The product in every language.
	 * @return array<int, int> Variation ID => product ID.
	 * @throws \RuntimeException When they were not read.
	 */
	private static function holders( string $key, int $id, array $products ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$in   = implode( ',', array_fill( 0, count( $products ), '%d' ) );
		$have = [];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is only %d.
		foreach ( self::rows( $wpdb->prepare( "SELECT p.ID, p.post_parent, m.meta_value FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'product_variation' AND p.post_status IN ('publish', 'private') AND p.post_parent IN ({$in})", $wpdb->posts, $wpdb->postmeta, $key, ...$products ) ) as $row ) {
			$have[ strtolower( Scalar::str( $row['meta_value'] ?? '' ) ) ][ Scalar::int( $row['ID'] ?? 0 ) ] = Scalar::int( $row['post_parent'] ?? 0 );
		}

		foreach ( $have as $value => $of ) {
			if ( '' !== $value && isset( $of[ $id ] ) ) {
				return $of;
			}
		}

		return [];
	}

	/**
	 * The product a row means that has nothing but a SKU or GTIN: the original, unless the one found is out of the sync or
	 * the SKU is its own.
	 *
	 * @param InventorySync      $sync     The sync.
	 * @param string             $key      Meta key of the SKU or GTIN that found it.
	 * @param int                $id       Product or variation found.
	 * @param int                $parent   Its parent, 0 for a product.
	 * @param array<int, object> $links    The product in every language.
	 * @param int                $original The product in the default language, 0 for none.
	 * @param array<mixed>       $cells    The row's cells.
	 * @return int
	 * @throws \RuntimeException When nothing says which language the row is: the file has another one for the product, or the
	 *                           variation has no single counterpart and the original no single one with the SKU or GTIN.
	 */
	private static function meant( InventorySync $sync, string $key, int $id, int $parent, array $links, int $original, array $cells ): int {
		$shared = self::shares_key( $sync, $key, $id, $parent, $links );
		$source = $sync->sync_enabled() ? self::source( $sync, $id, $parent, $original ) : 0;
		$meant  = $source > 0 && self::shares_key( $sync, $key, $id, $parent, [ $original => true ] ) ? $source : $id;
		// WooCommerce can find the original first: then its translations are asked.
		$unsure = -1 === $source || ( ! $shared && $parent === $original && $sync->sync_enabled() && self::unsure( $sync, $id, $parent, $links ) );
		$all    = $parent > 0 && $unsure && ! $sync->is_sync_opted_out( $id, $parent ) ? self::holders( $key, $id, array_keys( $links ) ) : [];

		// Its size fits more than one, as between two rows that swap sizes: then only the SKU or GTIN pairs it.
		if ( [] !== array_diff( $all, [ $parent ] ) ) {
			$there = array_keys( $all, $original, true );

			if ( 1 !== count( $there ) ) {
				self::refuse_variation();
			}

			$shared = true;
			$meant  = $sync->is_sync_opted_out( $there[0], $original ) ? $id : $there[0];
		}

		$file  = $shared ? self::in_file( $cells, $meant ) : [];
		$named = [];
		$other = false;

		foreach ( $file as $said ) {
			$named += $said['ids'];
			$other  = $other || [] !== array_diff_key( $said['ids'][ $meant ] ?? [], $said['rows'] );
		}

		if ( [] !== $file && max( count( $file['batch']['rows'] ), count( $file['file']['rows'] ) ) > 1 ) {
			throw new \RuntimeException( esc_html__( 'Several rows without an ID have this SKU or GTIN, and it belongs to a product in several languages, so nothing was changed. Keep one row for it, or enter the ID in each row.', 'perflocale' ) );
		}

		// The product has a row of its own, with other values. Or its other languages have, and more than one language is left.
		if ( isset( $named[ $meant ] ) ? $other : ( [] !== $named && self::several_left( [] !== $all ? array_keys( $all ) : [ $id, ...self::sharing( $sync, $key, $id, $parent, $links ) ], $named ) ) ) {
			throw new \RuntimeException( esc_html__( 'This row has no ID, and another row with the same SKU or GTIN names this product or a translation of it by its ID, so nothing was changed for this row. Enter the ID of the product in the right language.', 'perflocale' ) );
		}

		return $meant;
	}

	/**
	 * Whether a variation's size fits more than one, here or in another language of its product.
	 *
	 * @param InventorySync     $sync   The sync.
	 * @param int               $id     Variation.
	 * @param int               $parent Its product.
	 * @param array<int, mixed> $links  The product's languages by product ID.
	 * @return bool
	 */
	private static function unsure( InventorySync $sync, int $id, int $parent, array $links ): bool {
		foreach ( array_diff( array_keys( $links ), [ $parent ] ) as $other ) {
			if ( self::counterpart( $sync, $id, $parent, $other ) < 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether another language has the SKU, or the GTIN, of this product or variation. Only the one that found the row counts,
	 * without regard to letter case, as WooCommerce's lookup in MySQL finds either.
	 *
	 * @param InventorySync    $sync   The sync.
	 * @param string           $key    Its meta key.
	 * @param int              $id     Product or variation.
	 * @param int              $parent Its parent, 0 for a product.
	 * @param array<int, mixed> $links Products to ask, by ID.
	 * @return bool
	 */
	private static function shares_key( InventorySync $sync, string $key, int $id, int $parent, array $links ): bool {
		foreach ( self::sharing( $sync, $key, $id, $parent, $links ) as $other ) {
			return $other > 0;
		}

		return false;
	}

	/**
	 * The product or variation in every other language that has its SKU, or its GTIN, one by one: see shares_key().
	 *
	 * @param InventorySync     $sync   The sync.
	 * @param string            $key    Its meta key.
	 * @param int               $id     Product or variation.
	 * @param int               $parent Its parent, 0 for a product.
	 * @param array<int, mixed> $links  Products to ask, by ID.
	 * @return \Generator<int, int>
	 */
	private static function sharing( InventorySync $sync, string $key, int $id, int $parent, array $links ): \Generator {
		$value = Scalar::str( get_post_meta( $id, $key, true ) );

		foreach ( array_diff( array_keys( $links ), [ $parent > 0 ? $parent : $id ] ) as $other ) {
			$other = self::counterpart( $sync, $id, $parent, $other );

			if ( $other > 0 && '' !== $value && 0 === strcasecmp( Scalar::str( get_post_meta( $other, $key, true ) ), $value ) ) {
				yield $other;
			}
		}
	}

	/**
	 * Whether the file names some languages of a product by ID and leaves several: a row without one can be any of these.
	 *
	 * @param list<int>        $all   The product in every language that has the SKU.
	 * @param array<int,mixed> $named By the IDs the file names beside it.
	 * @return bool
	 */
	private static function several_left( array $all, array $named ): bool {
		$left = array_diff( $all, array_keys( $named ) );

		return count( $left ) > 1 && count( $left ) < count( $all );
	}

	/**
	 * A variation of a product in one language goes to another product: the language it has there counts, after the save.
	 *
	 * @param array<mixed> $data  Parsed row.
	 * @param int          $named The other product.
	 * @param int          $cell  An ID this shop does not have, -1 for text, 0 when the ID is no problem.
	 * @return array<mixed>
	 * @throws \RuntimeException When that product has several languages and the ID is wrong.
	 */
	private static function move( array $data, int $named, int $cell ): array {
		if ( count( self::links( $named ) ) <= 1 ) {
			return self::announce( $data, 0 );
		}

		if ( 0 !== $cell ) {
			self::refuse_id( $cell, true );
		}

		return self::announce( self::as_offered( $data, $named ), 0 );
	}

	/**
	 * A new variation: under the parent the row names, as WooCommerce finds it.
	 *
	 * @param array<mixed> $data  Parsed row.
	 * @param int          $named Its parent.
	 * @param int          $cell  An ID this shop does not have, -1 for text, 0 when the ID is no problem.
	 * @param array<int, object>|null $links Its languages, when they were read.
	 * @return array<mixed>
	 * @throws \RuntimeException When the row cannot be placed safely.
	 */
	private static function new_variation( array $data, int $named, int $cell, ?array $links = null ): array {
		$links ??= self::links( $named );

		if ( count( $links ) <= 1 ) {
			return $data;
		}

		if ( 0 !== $cell ) {
			self::refuse_id( $cell, true );
		}

		return self::announce( self::as_offered( $data, $named ), 0 );
	}

	/**
	 * The ID cell is no product of this shop, and the SKU or parent cannot tell which language the row is.
	 *
	 * @param int  $cell   The ID, -1 for text.
	 * @param bool $parent Whether it is the parent that has several languages.
	 * @return never
	 * @throws \RuntimeException Always; WooCommerce lists the row as failed.
	 */
	private static function refuse_id( int $cell, bool $parent = false ): never {
		if ( $parent ) {
			throw new \RuntimeException(
				$cell > 0
					? esc_html__( 'The ID of this row does not exist in this shop, and its parent is a product in several languages, so nothing was changed. Enter the ID of the variation to change, or leave the ID empty to add a new one.', 'perflocale' )
					: esc_html__( 'The ID of this row is not a number, and its parent is a product in several languages, so nothing was changed. Enter the ID of the variation to change, or leave the ID empty to add a new one.', 'perflocale' )
			);
		}

		throw new \RuntimeException(
			$cell > 0
				? esc_html__( 'The ID of this row does not exist in this shop, and its SKU belongs to a product in several languages, so nothing was changed. Enter the ID of the product in the right language. If that product was deleted, remove this row.', 'perflocale' )
				: esc_html__( 'The ID of this row is not a number, and its SKU or GTIN belongs to a product in several languages, so nothing was changed. Enter the ID of the product in the right language.', 'perflocale' )
		);
	}

	/**
	 * Note the object a decided row is about to save: only its own stock is held.
	 *
	 * @param mixed $product Object WooCommerce saves next.
	 * @param mixed $data    Its row.
	 * @return mixed
	 */
	public static function watch_save( $product, $data = [] ) {
		if ( $product instanceof \WC_Product && is_array( $data ) && isset( $data[ self::ROW ] ) ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			self::$saving           ??= new \WeakMap();
			self::$saving[ $product ] = false;

			// A number in the row itself gives way to the original's, as in the row of a pair.
			if ( self::parent( $product ) > 0 && ! is_numeric( $data['stock_quantity'] ?? '' ) && self::keeps_stock( $product, Scalar::int( $data[ self::ROW ] ) ) ) {
				self::$keeping           ??= new \WeakMap();
				self::$keeping[ $product ] = true;
			}

			self::note_freed( $product );
		}

		return $product;
	}

	/**
	 * Note the attributes a variation has before a row gives it others under the same product: settle_freed() asks for them.
	 *
	 * @param object $variation Object WooCommerce saves next.
	 * @return void
	 */
	private static function note_freed( object $variation ): void {
		$changes = self::parent( $variation ) > 0 && self::id( $variation ) > 0 && method_exists( $variation, 'get_changes' ) ? (array) $variation->get_changes() : [];

		if ( isset( $changes['attributes'] ) && ! isset( $changes['parent_id'] ) && method_exists( $variation, 'get_data' ) ) {
			$had = [];

			foreach ( (array) ( ( (array) $variation->get_data() )['attributes'] ?? [] ) as $name => $value ) {
				$had[ (string) $name ] = Scalar::str( $value );
			}

			self::$freed             ??= new \WeakMap();
			self::$freed[ $variation ] = $had;
		}
	}

	/**
	 * Whether this very object is being saved by a translation's row, or matches the original for the first time: its stock
	 * never goes to the other languages.
	 * Another object of the same product (a sale, another plugin's save) is a stock change of its own.
	 *
	 * @param \WC_Product $product Product or variation whose stock changed.
	 * @return bool
	 */
	public static function holds( \WC_Product $product ): bool { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		if ( ! isset( self::$saving[ $product ] ) ) {
			return self::new_match( $product );
		}

		try {
			$owner    = $product instanceof \WC_Product_Variation ? self::parent( $product ) : self::id( $product ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			$original = $owner > 0 ? self::original( self::links( $owner ) ) : 0;
			$hold     = $original > 0 && $original !== $owner;
		} catch ( \RuntimeException ) {
			// Unread: it stays here, and "Check stock" is told, as settle_row() may not follow.
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( [ self::id( $product ) ] );
			$hold = true;
		}

		if ( $hold ) {
			self::$saving[ $product ] = true;
		}

		return $hold;
	}

	/**
	 * After the save: bring a translation in step with its original, so nothing goes from its row to other languages.
	 *
	 * @param InventorySync $sync    The sync.
	 * @param \WC_Product   $product Saved product or variation.
	 * @param mixed         $data    Its row.
	 * @return bool Whether the row is settled; false: its shared values are copied to the other languages as usual.
	 */
	public static function settle_row( InventorySync $sync, \WC_Product $product, $data ): bool { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		$before = is_array( $data ) ? $data[ self::ROW ] ?? null : null;

		if ( null === $before ) {
			return false;
		}

		$held   = self::$saving[ $product ] ?? false;
		$own    = self::$keeping[ $product ] ?? false;
		$id     = self::id( $product );
		$parent = $product instanceof \WC_Product_Variation ? self::parent( $product ) : 0; // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		unset( self::$saving[ $product ], self::$keeping[ $product ] );

		try {
			$links  = self::links( $parent > 0 ? $parent : $id );
			$source = count( $links ) > 1 ? self::source( $sync, $id, $parent, self::original( $links ) ) : 0;
		} catch ( \RuntimeException ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( [ $id ] );

			return true;
		}

		if ( 0 === $source ) {
			// Its size could not be stored: the held stock would reach the original by the object.
			if ( $held && $parent > 0 && self::claims_pair( $sync, $product ) ) {
				require_once __DIR__ . '/StockDriftFlag.php';
				StockDriftFlag::note( [ $id ] );

				return true;
			}

			if ( $held ) {
				$sync->sync_on_stock_change( $product );
			}

			return false;
		}

		if ( $source < 0 ) {
			// For settle_freed(), or a later save of this request.
			self::$unclear[ get_current_blog_id() . ':' . $parent ][ $id ] = $own;

			return true;
		}

		// It now follows another original: only this variation is written, as another language may have a stock of its own.
		if ( $parent > 0 && $source !== $before ) {
			$sync->fields()->take_from( $source, $id, $parent, $own && ! $held );

			return true;
		}

		if ( $parent > 0 ) {
			$sync->sync_variation_fields( $source );
		} else {
			$sync->sync_product_fields( $source );
		}

		// The field copy leaves a managed quantity alone; this row set one.
		if ( $held || $source !== $before ) {
			self::send_stock( $sync, $source );
		}

		return true;
	}

	/**
	 * Send the managed stock of a product or variation to the other languages.
	 *
	 * @param InventorySync $sync The sync.
	 * @param int           $id   Product or variation.
	 * @return void
	 */
	private static function send_stock( InventorySync $sync, int $id ): void {
		$from = self::product( $id );

		if ( $from instanceof \WC_Product && true === $from->get_manage_stock() ) { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
			$sync->sync_on_stock_change( $from );
		}
	}

	/**
	 * After a row gave its variation another size: the one other variation that has the old size was not clear until now, as
	 * when two sizes are swapped. It can have been saved in an earlier batch, so the database is asked.
	 *
	 * @param InventorySync $sync    The sync.
	 * @param object        $product Saved product or variation.
	 * @return void
	 */
	public static function settle_freed( InventorySync $sync, object $product ): void {
		$attrs = self::$freed[ $product ] ?? null;

		if ( null === $attrs ) {
			return;
		}

		unset( self::$freed[ $product ] );

		$id     = self::id( $product );
		$parent = self::parent( $product );

		try {
			$links    = self::links( $parent );
			$original = count( $links ) > 1 ? self::original( $links ) : 0;
			$there    = $original > 0 ? self::signatures( $sync, self::variations( $parent, $parent ), true ) : [];
			$free     = array_keys( $there, (string) wp_json_encode( $sync->normalise_variation_attrs( $attrs, $parent ) ), true );
			// One left alone with the value can be an old one nobody can choose, too.
			$other = self::only( $parent, $free, true );
			$other = $other !== $id ? $other : 0;
			$source   = $other > 0 ? self::source( $sync, $other, $parent, $original ) : 0;
		} catch ( \RuntimeException ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( [ $id ] );

			return;
		}

		if ( $source > 0 ) {
			$key = get_current_blog_id() . ':' . $parent;
			// Saved in an earlier batch: whether its number was ever the original's is not known, so it stays.
			$own = self::$unclear[ $key ][ $other ] ?? true;

			unset( self::$unclear[ $key ][ $other ] );
			$sync->fields()->take_from( $source, $other, $parent, $own );
		} elseif ( $other > 0 && $parent === $original ) {
			$sync->sync_variation_fields( $other );

			// Both sizes have another variation's stock now.
			foreach ( [ $other, $id ] as $moved ) {
				self::send_stock( $sync, $moved );
			}
		}
	}

	/**
	 * Before WooCommerce saves a new variation, or one whose attributes, product or status change: note which variation of
	 * the original it matches as stored, and attach what follows the save.
	 *
	 * @param \WC_Product_Variation $variation Variation about to be saved.
	 * @return void
	 */
	public static function watch_match( \WC_Product_Variation $variation ): void { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		$sync    = InventorySyncHooks::instance();
		$id      = self::id( $variation );
		$changes = $id > 0 ? (array) $variation->get_changes() : []; // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
		$public  = [ 'publish', 'private' ];
		$listed  = $id > 0 && ! isset( $changes['parent_id'] ) && ( ! isset( $changes['status'] ) || in_array( ( (array) $variation->get_data() )['status'] ?? '', $public, true ) ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		// An import row is settled by settle_row(); a new translation is copied from the original already.
		if ( null === $sync || $sync->writes_running() || ( $listed && ! isset( $changes['attributes'] ) ) || isset( self::$saving[ $variation ] ) || doing_action( 'perflocale/translation/created' ) ) {
			return;
		}

		$was = $listed ? self::source_now( $sync, $id, self::parent( $variation ) ) : 0;

		self::$matching             ??= new \WeakMap();
		self::$matching[ $variation ] = [
			'was' => $was,
			'own' => self::keeps_stock( $variation, $was ?? 0 ),
		];

		add_action( 'woocommerce_before_product_object_save', [ self::class, 'forget_match' ], PHP_INT_MIN );
		add_action( 'woocommerce_product_object_updated_props', [ self::class, 'drop_record' ], PHP_INT_MAX );
		// After the sync dropped its kept variation maps (10).
		add_action( 'woocommerce_after_product_object_save', [ self::class, 'settle_match' ], 11 );
	}

	/**
	 * Before any later save: what an earlier one of this object or variation left is over.
	 *
	 * @param mixed $product Product about to be saved.
	 * @return void
	 */
	public static function forget_match( $product ): void {
		if ( $product instanceof \WC_Product_Variation ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			unset( self::$matching[ $product ], self::$settled[ get_current_blog_id() . ':' . self::id( $product ) ] );
		}
	}

	/**
	 * A first match sends none of the changes the field sync just recorded.
	 *
	 * @param mixed $product Product being saved.
	 * @return void
	 */
	public static function drop_record( $product ): void {
		if ( $product instanceof \WC_Product && self::new_match( $product ) ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			InventorySyncHooks::forget_crud_update( self::id( $product ) );
		}
	}

	/**
	 * Whether the save running for this object pairs a translation's variation with one of the original for the first time,
	 * so that none of its values goes out. Asked once its attributes are written.
	 *
	 * @param object $product Variation being saved.
	 * @return bool
	 */
	private static function new_match( object $product ): bool {
		$open  = self::$matching;
		$match = $open[ $product ] ?? null;
		$sync  = InventorySyncHooks::instance();

		if ( null === $open || null === $match || null === $sync ) {
			return false;
		}

		if ( ! isset( $match['source'] ) ) {
			$id     = self::id( $product );
			$source = self::source_now( $sync, $id, self::parent( $product ) );
			$source = 0 === $source && self::claims_pair( $sync, $product ) ? null : $source;

			// Not known whether the pair is new: its values stay here, and it takes none.
			if ( null === $source || ( null === $match['was'] && 0 !== $source ) ) {
				require_once __DIR__ . '/StockDriftFlag.php';
				StockDriftFlag::note( [ $id ] );
				$source = -2;
			}

			$match['source']  = $source === $match['was'] && $source > 0 ? 0 : $source;
			$open[ $product ] = $match;
		}

		return 0 !== $match['source'];
	}

	/**
	 * Whether a variation about to be saved keeps its stock when it then matches one of the original: it has a managed number
	 * stored and matched none so far. One that changes from another size takes the stock of its new one.
	 *
	 * @param object $variation Variation before its save.
	 * @param int    $was       The original's variation it matches as stored; 0 or less: not known.
	 * @return bool
	 */
	private static function keeps_stock( object $variation, int $was ): bool {
		$id   = self::id( $variation );
		$sync = InventorySyncHooks::instance();

		self::$created ??= new \WeakMap();

		if ( $id <= 0 ) {
			self::$created[ $variation ] = true;
		}

		$changes = method_exists( $variation, 'get_changes' ) ? (array) $variation->get_changes() : [];

		// Only these can make a new match. Without Inventory Sync each language has its own stock.
		if ( $was > 0 || null === $sync || isset( self::$created[ $variation ] ) || [] === array_intersect_key( $changes, array_flip( [ 'attributes', 'parent_id', 'status' ] ) ) || ! $sync->sync_enabled() || '' === InventoryFieldSync::stock_number( $id ) ) {
			return false;
		}

		// Its stored size may fit one there all the same: another one here has that size too, or it changes product or status.
		try {
			$stored   = self::product( $id );
			$parent   = null === $stored ? 0 : self::parent( $stored );
			$original = $parent > 0 ? self::original( self::links( $parent ) ) : 0;

			return null === $stored || $original <= 0 || $original === $parent || InventoryFieldSync::match_unique_variation( $sync, $original, $sync->normalise_variation_attrs( InventoryFieldSync::attributes( $stored ), $parent ) ) <= 0;
		} catch ( \RuntimeException ) {
			return true;
		}
	}

	/**
	 * A WooCommerce product object's ID.
	 *
	 * @param object $product Product or variation.
	 * @return int
	 */
	private static function id( object $product ): int {
		return method_exists( $product, 'get_id' ) ? Scalar::int( $product->get_id() ) : 0;
	}

	/**
	 * Its parent's ID, 0 for a product.
	 *
	 * @param object $product Product or variation.
	 * @return int
	 */
	private static function parent( object $product ): int {
		return method_exists( $product, 'get_parent_id' ) ? Scalar::int( $product->get_parent_id() ) : 0;
	}

	/**
	 * Load a product.
	 *
	 * @param int $id Product or variation.
	 * @return object|null
	 */
	private static function product( int $id ): ?object {
		$product = wc_get_product( $id ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)

		return is_object( $product ) ? $product : null;
	}

	/**
	 * The product WooCommerce finds by a SKU.
	 *
	 * @param string $sku SKU.
	 * @return int 0 for none.
	 * @throws \RuntimeException When it was not looked up.
	 */
	private static function by_sku( string $sku ): int {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$id = Scalar::int( wc_get_product_id_by_sku( $sku ) ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)

		return $id > 0 || '' === $wpdb->last_error ? $id : self::refuse_unread();
	}

	/**
	 * Whether the object matches one of the original although its stored row does not: WooCommerce's write of the attributes
	 * failed, and the stock mirror goes by the object.
	 *
	 * @param InventorySync $sync    The sync.
	 * @param object        $product Variation being saved.
	 * @return bool
	 */
	private static function claims_pair( InventorySync $sync, object $product ): bool {
		$parent   = self::parent( $product );
		$original = InventoryFieldSync::original( \PerfLocale\Plugin::get_instance()->group_repo()->get_translations( $parent, ObjectType::Post ) );

		if ( $original <= 0 || $original === $parent || 'trash' === get_post_status( $original ) ) {
			return false;
		}

		$other = $sync->match_sibling_variation( $original, $sync->normalise_variation_attrs( InventoryFieldSync::attributes( $product ), $parent ) );

		return $other > 0 && ! $sync->is_sync_opted_out( self::id( $product ), $parent ) && ! $sync->is_sync_opted_out( $other, $original );
	}

	/**
	 * The variation of the original this one matches as stored now.
	 *
	 * @param InventorySync $sync   The sync.
	 * @param int           $id     Variation.
	 * @param int           $parent Its product.
	 * @return int|null As source(); null when it was not read.
	 */
	private static function source_now( InventorySync $sync, int $id, int $parent ): ?int {
		try {
			$links = $parent > 0 ? self::links( $parent ) : [];

			return count( $links ) > 1 ? self::source( $sync, $id, $parent, self::original( $links ) ) : 0;
		} catch ( \RuntimeException ) {
			return null;
		}
	}

	/**
	 * After WooCommerce saved a variation: one that matches the original for the first time takes its values, except for a
	 * stock number it had before.
	 *
	 * @param mixed $variation Saved product.
	 * @return void
	 */
	public static function settle_match( $variation ): void {
		$sync = InventorySyncHooks::instance();

		if ( null === $sync || ! $variation instanceof \WC_Product_Variation || ! isset( self::$matching[ $variation ] ) ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			return;
		}

		$new    = self::new_match( $variation );
		$source = self::$matching[ $variation ]['source'] ?? 0;
		$own    = self::$matching[ $variation ]['own'];
		$id     = self::id( $variation );
		$parent = self::parent( $variation );
		$key    = get_current_blog_id() . ':' . $parent;

		unset( self::$matching[ $variation ], self::$unclear[ $key ][ $id ] );

		if ( $new ) {
			self::$settled[ get_current_blog_id() . ':' . $id ] = true;
		}

		// WooCommerce's form for a new variation prints this object, and its next save compares with it.
		if ( $source > 0 && $sync->fields()->take_from( $source, $id, $parent, $own ) ) {
			$store = $variation->get_data_store(); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

			if ( is_object( $store ) && method_exists( $store, 'read' ) ) {
				$store->read( $variation );
			}
		}

		// Two sizes swapped in one form: the first one is clear only after the second.
		foreach ( self::$unclear[ $key ] ?? [] as $other => $keeps ) {
			$from = self::source_now( $sync, $other, $parent );

			if ( null !== $from && $from >= 0 ) {
				unset( self::$unclear[ $key ][ $other ] );
			}

			if ( null !== $from && $from > 0 ) {
				$sync->fields()->take_from( $from, $other, $parent, $keeps );
			}
		}

		if ( -1 === $source ) {
			self::$unclear[ $key ][ $id ] = $own;
		}
	}

	/**
	 * Whether the full copy a flow runs after a save has nothing to send: that save was a first match. Asked once.
	 *
	 * @param int $id Variation.
	 * @return bool
	 */
	public static function take_settled( int $id ): bool {
		$key   = get_current_blog_id() . ':' . $id;
		$found = isset( self::$settled[ $key ] );

		unset( self::$settled[ $key ] );

		return $found;
	}

	/**
	 * The original a translation takes its shared values from.
	 *
	 * @param InventorySync $sync     The sync.
	 * @param int           $id       Product or variation.
	 * @param int           $parent   Its parent, 0 for a product.
	 * @param int           $original The product in the default language, 0 for none.
	 * @return int 0 for none (the original itself, out of the sync, or no such variation there), -1 when it is not clear,
	 *             -2 when the only match is one its product does not offer.
	 * @throws \RuntimeException When the variations cannot be read.
	 */
	private static function source( InventorySync $sync, int $id, int $parent, int $original ): int {
		if ( $original === ( $parent > 0 ? $parent : $id ) ) {
			return 0;
		}

		$source = self::counterpart( $sync, $id, $parent, $original );

		// An old variation nobody can choose: nothing goes either way.
		if ( $source > 0 && $parent > 0 && 0 === self::only( $original, [ $source ], true ) ) {
			return -2;
		}

		return $source > 0 && ( $sync->is_sync_opted_out( $id, $parent ) || $sync->is_sync_opted_out( $source, $parent > 0 ? $original : 0 ) ) ? 0 : $source;
	}

	/**
	 * The same product or variation in another language.
	 *
	 * @param InventorySync $sync     The sync.
	 * @param int           $id       Product or variation.
	 * @param int           $parent   Its parent, 0 for a product.
	 * @param int           $original The product in that language, 0 for none.
	 * @return int 0 for none, -1 when more than one variation fits.
	 * @throws \RuntimeException When the variations cannot be read.
	 */
	private static function counterpart( InventorySync $sync, int $id, int $parent, int $original ): int {
		$status = $original > 0 ? get_post_status( $original ) : 'trash';

		if ( false === $status && self::exists( $original ) ) {
			self::refuse_unread();
		}

		if ( false === $status || 'trash' === $status ) {
			return 0;
		}

		if ( $parent <= 0 ) {
			return $original;
		}

		$variation = self::product( $id );

		if ( ! $variation instanceof \WC_Product_Variation ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			self::refuse_unread();
		}

		$attrs = $sync->normalise_variation_attrs( InventoryFieldSync::attributes( $variation ), $parent );
		$own   = InventoryFieldSync::match_unique_variation( $sync, $parent, $attrs );
		$other = InventoryFieldSync::match_unique_variation( $sync, $original, $attrs );

		// A failed WordPress read looks like a variation without attributes, so the rows themselves decide.
		if ( $own === $id && $other > 0 ) {
			$pair = self::signatures( $sync, [ $id => $parent, $other => $original ] );

			if ( $pair[ $id ] === $pair[ $other ] ) {
				return $other;
			}
		}

		$parents = self::variations( $parent, $original );
		$all     = self::signatures( $sync, $parents + [ $id => $parent ], true );
		$fits    = array_intersect_key( $parents, array_flip( array_keys( $all, $all[ $id ], true ) ) );
		$there   = array_keys( $fits, $original, true );

		if ( [] === $there ) {
			return 0;
		}

		$other = self::only( $original, $there );

		if ( 0 === $other || self::only( $parent, array_keys( $fits, $parent, true ) ) !== $id ) {
			return -1;
		}

		// The sync's kept maps missed the pair: it must find it after the save.
		$sync->forget_variation_map( $id );
		$sync->forget_variation_map( $other );

		return $other;
	}

	/**
	 * The one variation of these, all of one identity: of several, the one the shop sells (VariationDouble).
	 *
	 * @param int       $parent  Their product.
	 * @param list<int> $ids     Variations.
	 * @param bool      $offered Ask for a single one too.
	 * @return int 0 for none, or when nothing tells them apart.
	 * @throws \RuntimeException When the read failed: Check stock is told.
	 */
	private static function only( int $parent, array $ids, bool $offered = false ): int {
		if ( [] === $ids || ( ! $offered && 1 === count( $ids ) ) ) {
			return $ids[0] ?? 0;
		}

		$one = VariationDouble::offered( $parent, $ids );

		if ( null === $one ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( $ids );
			self::refuse_unread();
		}

		return $one;
	}


	/**
	 * Whether a post WordPress did not find is stored: then only WordPress' read of it failed.
	 *
	 * @param int $id Post.
	 * @return bool
	 * @throws \RuntimeException When this read failed too.
	 */
	private static function exists( int $id ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		return [] !== self::rows( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
	}

	/**
	 * The variations of two products, as WooCommerce lists them.
	 *
	 * @param int $one Variable product.
	 * @param int $two Variable product.
	 * @return array<int, int> Variation ID => product ID.
	 * @throws \RuntimeException When they were not read.
	 */
	private static function variations( int $one, int $two ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$out = [];

		foreach ( self::rows( $wpdb->prepare( "SELECT ID, post_parent FROM %i WHERE post_parent IN (%d, %d) AND post_type = 'product_variation' AND post_status IN ('publish', 'private')", $wpdb->posts, $one, $two ) ) as $row ) {
			$out[ Scalar::int( $row['ID'] ?? 0 ) ] = Scalar::int( $row['post_parent'] ?? 0 );
		}

		return $out;
	}

	/**
	 * Attribute signatures of variations as the sync matches them, from meta rows that were proven read.
	 *
	 * @param InventorySync   $sync    The sync.
	 * @param array<int, int> $parents Variation ID => product ID.
	 * @param bool            $terms   Whether to prove the reads behind global attributes too: without them two languages never match.
	 * @return array<int, string> By variation ID.
	 * @throws \RuntimeException When a read failed.
	 */
	private static function signatures( InventorySync $sync, array $parents, bool $terms = false ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$ids  = array_values( array_unique( array_merge( array_keys( $parents ), array_values( $parents ) ) ) );
		$meta = array_fill_keys( $ids, [] );
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out  = [];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is only %d.
		foreach ( self::rows( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ({$in}) ORDER BY meta_id", $wpdb->postmeta, ...$ids ) ) as $row ) {
			$meta[ Scalar::int( $row['post_id'] ?? 0 ) ][ Scalar::str( $row['meta_key'] ?? '' ) ][] = Scalar::str( $row['meta_value'] ?? '' );
		}

		// First, so a plugin that filters attributes is still heard.
		$read = static function ( $value, $id = 0, $key = '', $single = false ) use ( $meta ) {
			$id  = Scalar::int( $id );
			$key = Scalar::str( $key );

			if ( ! isset( $meta[ $id ] ) || '' === $key ) {
				return $meta[ $id ] ?? $value;
			}

			$found = array_map( 'maybe_unserialize', $meta[ $id ][ $key ] ?? [] );

			return $single && [] === $found ? '' : $found;
		};
		add_filter( 'get_post_metadata', $read, PHP_INT_MIN, 4 );

		try {
			foreach ( $parents as $id => $parent ) {
				$out[ $id ] = $sync->variation_signature( $id, $parent ) ?? self::refuse_unread();
			}
		} finally {
			remove_filter( 'get_post_metadata', $read, PHP_INT_MIN );
		}

		if ( $terms ) {
			self::check_terms( $sync, array_intersect_key( $meta, $parents ) );
		}

		return $out;
	}

	/**
	 * Refuse global attribute values whose translation group was not read: they then look like values of one language.
	 *
	 * @param InventorySync                                 $sync The sync.
	 * @param array<int, array<string, array<int, string>>> $meta Variation ID => meta key => values.
	 * @return void
	 * @throws \RuntimeException When one was not read.
	 */
	private static function check_terms( InventorySync $sync, array $meta ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$slugs = [];

		foreach ( $meta as $keys ) {
			foreach ( $keys as $key => $values ) {
				$taxonomy = str_starts_with( (string) $key, 'attribute_pa_' ) && '' !== $values[0] ? AttributeTaxonomy::name( substr( $key, 10 ) ) : '';

				if ( '' !== $taxonomy ) {
					$slugs[ $taxonomy ][ $values[0] ] = $values[0];
				}
			}
		}

		foreach ( $slugs as $taxonomy => $values ) {
			$in = implode( ',', array_fill( 0, count( $values ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is only %s.
			$rows = self::rows(
				$wpdb->prepare(
					"SELECT t.slug FROM %i t
					INNER JOIN %i tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
					INNER JOIN %i l ON l.object_id = t.term_id
					INNER JOIN %i g ON g.id = l.group_id AND g.type = %s
					WHERE t.slug IN ({$in})",
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$taxonomy,
					Schema::table( 'translation_links' ),
					Schema::table( 'translation_groups' ),
					ObjectType::Term->value,
					...array_values( $values )
				)
			);
			// phpcs:enable

			foreach ( $rows as $row ) {
				$slug = Scalar::str( $row['slug'] ?? '' );

				if ( isset( $values[ $slug ] ) && $sync->normalise_variation_attrs( [ $taxonomy => $slug ] )[ $taxonomy ] === $slug ) {
					self::refuse_unread();
				}
			}
		}
	}

	/**
	 * Rows of a read that must not fail unseen.
	 *
	 * @param mixed $sql Prepared SELECT.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When it failed.
	 */
	private static function rows( $sql ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		return Readback::select( $wpdb, is_string( $sql ) ? $sql : null ) ?? self::refuse_unread();
	}

	/**
	 * The product in the default language.
	 *
	 * @param array<int, object> $links links().
	 * @return int 0 when it has none.
	 * @throws \RuntimeException When the default language is unknown.
	 */
	private static function original( array $links ): int {
		$original = InventoryFieldSync::original( $links );

		if ( 0 === $original && null === \PerfLocale\Plugin::get_instance()->lang_repo()->get_default() ) {
			self::refuse_unread();
		}

		return $original;
	}

	/**
	 * A read this row depends on failed.
	 *
	 * @internal Also InventoryFieldSync's.
	 *
	 * @return never
	 * @throws \RuntimeException Always; WooCommerce lists the row as failed.
	 */
	public static function refuse_unread(): never {
		throw new \RuntimeException( esc_html__( 'The file or this row\'s product could not be read, so nothing was changed. Import the row again.', 'perflocale' ) );
	}

	/**
	 * The product in every language, read from the database: a failed read must not pass for "not translated".
	 *
	 * @param int $product_id Product.
	 * @return array<int, object{object_id: int, language_slug: string}> By product ID; [] when it is not translated.
	 * @throws \RuntimeException When the read failed.
	 */
	private static function links( int $product_id ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$links  = Schema::table( 'translation_links' );
		$groups = Schema::table( 'translation_groups' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers bound with %i.
		$sql = $wpdb->prepare(
			'SELECT l.object_id, lang.slug AS language_slug FROM %i s
			INNER JOIN %i g ON g.id = s.group_id AND g.type = %s
			INNER JOIN %i l ON l.group_id = s.group_id
			INNER JOIN %i lang ON lang.id = l.language_id
			WHERE s.object_id = %d',
			$links,
			$groups,
			ObjectType::Post->value,
			$links,
			Schema::table( 'languages' ),
			$product_id
		);
		$out = [];

		foreach ( self::rows( $sql ) as $row ) {
			$id         = Scalar::int( $row['object_id'] ?? 0 );
			$out[ $id ] = (object) [
				'object_id'     => $id,
				'language_slug' => is_string( $row['language_slug'] ?? null ) ? $row['language_slug'] : '',
			];
		}

		return $out;
	}
}
