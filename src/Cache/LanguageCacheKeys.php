<?php
/**
 * Keeps results WordPress and WooCommerce cache for every visitor apart by language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cache;

use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static callbacks registered by class name (Bootstrap, the WooCommerce add-on), so a page without one of these caches never
 * loads the class.
 *
 * @internal
 */
final class LanguageCacheKeys {

	/**
	 * WooCommerce's option name prefix of the category map, one option per hierarchical taxonomy.
	 */
	private const TERM_MAP_OPTION = 'wc_taxonomy_hierarchy_';

	/**
	 * WooCommerce's class that builds and stores the map.
	 */
	private const TERM_MAP_CLASS = 'Automattic\\WooCommerce\\Internal\\ProductFilters\\TaxonomyHierarchyData';

	/**
	 * Its private property with the map each taxonomy uses for the rest of the request.
	 */
	private const TERM_MAP_HELD = 'hierarchy_data';

	/**
	 * This request's maps by "<blog>:<taxonomy>": the whole one under '', and one per language that a filter showing empty terms lists.
	 *
	 * @var array<string, array<string, array<mixed>>>
	 */
	private static array $maps = [];

	/**
	 * The language the lists of this request are limited to, as a key (LanguageRouter::get_list_language_key()); '' while there is none.
	 *
	 * @return string
	 */
	private static function slug(): string {
		$plugin = Plugin::get_instance();

		return $plugin->has( 'router' ) ? $plugin->router()->get_list_language_key() : '';
	}

	/**
	 * Add the language to arguments that are part of a cache key, as a var no query reads.
	 *
	 * @param mixed $args Arguments.
	 * @return mixed
	 */
	public static function key_args( $args ) {
		$slug = self::slug();

		if ( is_array( $args ) && '' !== $slug ) {
			$args['perflocale_cache_language'] = $slug;
		}

		return $args;
	}

	/**
	 * The same for the query of a product block: its filter counts are cached under these vars.
	 *
	 * @param mixed $query Query vars.
	 * @return mixed
	 */
	public static function key_product_query( $query ) {
		return is_array( $query ) && in_array( 'product', (array) ( $query['post_type'] ?? '' ), true ) ? self::key_args( $query ) : $query;
	}

	/**
	 * Add the language to a WooCommerce widget's instance key, not to its base key: WooCommerce flushes by the base key.
	 *
	 * @param mixed $id Widget id with the URL scheme.
	 * @return mixed
	 */
	public static function key_widget( $id ) {
		$slug    = self::slug();
		$factory = $GLOBALS['wp_widget_factory'] ?? null;

		if ( ! is_string( $id ) || '' === $slug || ! $factory instanceof \WP_Widget_Factory ) {
			return $id;
		}

		return null === $factory->get_widget_object( (string) preg_replace( '~-https?$~', '', $id ) ) ? $id . '-' . $slug : $id;
	}

	/**
	 * Build WooCommerce's category map from every language's terms before its first use (it is stored once for all visitors, and
	 * the Category filter block fails on an empty one), and give each filter block the terms it lists.
	 *
	 * @param mixed $counts     Filter counts, returned unchanged.
	 * @param mixed $type       Filter type.
	 * @param mixed $query_vars Query vars (unused).
	 * @param mixed $extra      Extra arguments; 'taxonomy' names the taxonomy.
	 * @return mixed
	 */
	public static function share_term_map( $counts = null, $type = '', $query_vars = [], $extra = [] ) {
		$taxonomy = 'taxonomy' === $type && is_array( $extra ) ? ( $extra['taxonomy'] ?? '' ) : '';

		if ( ! is_string( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy ) || ! class_exists( self::TERM_MAP_CLASS )
			|| ! in_array( $taxonomy, Plugin::get_instance()->settings()->get_translatable_taxonomies(), true ) ) {
			return $counts;
		}

		$container = function_exists( 'wc_get_container' ) ? wc_get_container() : null;
		$maps      = is_object( $container ) && method_exists( $container, 'get' ) ? $container->get( self::TERM_MAP_CLASS ) : null;

		if ( ! is_object( $maps ) || ! method_exists( $maps, 'get_hierarchy_map' ) ) {
			return $counts;
		}

		$held = property_exists( $maps, self::TERM_MAP_HELD ) ? new \ReflectionProperty( $maps, self::TERM_MAP_HELD ) : null;
		$now  = $held?->getValue( $maps );
		$key  = get_current_blog_id() . ':' . $taxonomy;

		// WooCommerce dropped its map (a category changed) or never had one.
		if ( ! is_array( $now ) || ! isset( $now[ $taxonomy ] ) ) {
			unset( self::$maps[ $key ] );
		}

		if ( ! isset( self::$maps[ $key ][''] ) ) {
			// A copy without a map reads or builds the shared one: $maps may hold one language's list.
			$fresh = clone $maps;
			$held?->setValue( $fresh, [] );
			$whole = self::read_map( $fresh, $taxonomy );

			if ( is_array( $whole ) && is_array( $whole['tree'] ?? null ) ) {
				self::$maps[ $key ][''] = $whole;
			}
		}

		// No categories, or not read (the next filter asks again): the block needs the lists, empty ones too.
		$map = isset( self::$maps[ $key ][''] ) ? self::block_map( $key, $taxonomy ) : [
			'descendants' => [],
			'ancestors'   => [],
			'tree'        => [],
		];

		if ( null !== $held ) {
			// Set for every filter block: $maps answers each of them from this property.
			$held->setValue( $maps, [ $taxonomy => $map ] + ( is_array( $now ) ? $now : [] ) );

			return $counts;
		}

		// A WooCommerce that keeps its map elsewhere: the first filter's list holds for the page. With WP_DEBUG it reads no
		// option and builds this language's own map, which is right unless there are no terms in it.
		if ( defined( 'WP_DEBUG' ) && constant( 'WP_DEBUG' ) && [] !== ( self::listed_terms( $taxonomy ) ?? [] ) ) {
			return $counts;
		}

		$list = static fn() => $map;
		add_filter( 'option_' . self::TERM_MAP_OPTION . $taxonomy, $list );

		try {
			self::read_map( $maps, $taxonomy );
		} finally {
			remove_filter( 'option_' . self::TERM_MAP_OPTION . $taxonomy, $list );
		}

		return $counts;
	}

	/**
	 * WooCommerce's map, built from every language's terms when none is stored.
	 *
	 * @param object $maps     WooCommerce's map object.
	 * @param string $taxonomy Taxonomy.
	 * @return mixed
	 */
	private static function read_map( object $maps, string $taxonomy ): mixed {
		$all = static fn( $args ) => is_array( $args ) ? [ 'perflocale_all_languages' => true ] + $args : $args;

		add_filter( 'get_terms_args', $all );

		try {
			return method_exists( $maps, 'get_hierarchy_map' ) ? $maps->get_hierarchy_map( $taxonomy ) : null;
		} finally {
			remove_filter( 'get_terms_args', $all );
		}
	}

	/**
	 * The map for the filter block being rendered: the whole one, or only the current language's terms when it shows empty ones.
	 *
	 * @param string $key      Key in $maps, whose whole map is there.
	 * @param string $taxonomy Taxonomy.
	 * @return array<mixed>
	 */
	private static function block_map( string $key, string $taxonomy ): array {
		$whole = self::$maps[ $key ][''];
		$tree  = $whole['tree'] ?? null;
		$slug  = self::slug();

		if ( '' === $slug || ! is_array( $tree ) || ! self::shows_empty() ) {
			return $whole;
		}

		if ( ! isset( self::$maps[ $key ][ $slug ] ) ) {
			$own = self::listed_terms( $taxonomy );

			// Not read: every term, not an empty filter.
			if ( null === $own ) {
				return $whole;
			}

			self::$maps[ $key ][ $slug ] = [ 'tree' => self::keep_terms( $tree, $own ) ] + $whole;
		}

		return self::$maps[ $key ][ $slug ];
	}

	/**
	 * Whether the block being rendered is a Category filter that shows empty terms.
	 *
	 * @return bool
	 */
	private static function shows_empty(): bool {
		$block = \WP_Block_Supports::$block_to_render;
		$attrs = 'woocommerce/product-filter-taxonomy' === ( $block['blockName'] ?? '' ) ? ( $block['attrs'] ?? null ) : null;

		return is_array( $attrs ) && false === ( $attrs['hideEmpty'] ?? true );
	}

	/**
	 * The current language's terms, and those without a language.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, int>|null Keyed by term id; null when the list could not be read.
	 */
	private static function listed_terms( string $taxonomy ): ?array {
		$ids = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
			]
		);

		return is_array( $ids ) ? array_flip( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * The listed terms of a term tree; one that is not listed takes its children with it.
	 *
	 * @param array<int|string, mixed> $tree  Terms by id, each with its 'children'.
	 * @param array<int, int>          $own   Listed terms, keyed by id.
	 * @param int                      $depth Level; deeper than 16 the tree is kept as it is.
	 * @return array<int|string, mixed>
	 */
	private static function keep_terms( array $tree, array $own, int $depth = 0 ): array {
		if ( $depth > 16 ) {
			return $tree;
		}

		$tree = array_intersect_key( $tree, $own );

		foreach ( $tree as $id => $term ) {
			$children = is_array( $term ) ? ( $term['children'] ?? null ) : null;

			if ( is_array( $term ) && is_array( $children ) ) {
				$term['children'] = self::keep_terms( $children, $own, $depth + 1 );
				$tree[ $id ]      = $term;
			}
		}

		return $tree;
	}

	/**
	 * Delete the category maps stored before the update: each holds one language's terms. WooCommerce builds them again.
	 *
	 * @return bool False when they could not be read or deleted.
	 */
	public static function forget_term_maps(): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Option names by prefix, once per update.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::TERM_MAP_OPTION ) . '%' ) );

		if ( '' !== $wpdb->last_error ) {
			return false;
		}

		foreach ( $names as $name ) {
			delete_option( Scalar::str( $name ) );

			if ( self::refused( $wpdb ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the last statement failed; a map that is already gone is no failure.
	 *
	 * @param \wpdb $db Database.
	 * @return bool
	 */
	private static function refused( \wpdb $db ): bool {
		return '' !== $db->last_error;
	}
}
