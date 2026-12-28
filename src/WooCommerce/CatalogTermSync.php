<?php
/**
 * WooCommerce: a later change of the original product's shipping class, brand or catalog flags reaches its translations.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Enum\ObjectType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooked on set_object_terms by class name, only while wc_sync_catalog_terms is on, by TermAssignmentFilter (writes only).
 *
 * One way, as Content ReSync: only the default-language product sends; a translation's own change stays its own.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class CatalogTermSync {

	/** The operator's visibility flags; outofstock and rated-N are derived from each product's own meta. */
	private const FLAGS = [ 'featured', 'exclude-from-search', 'exclude-from-catalog' ];

	/**
	 * True while this class writes a translation's terms: those writes are not mirrored again.
	 *
	 * @var bool
	 */
	private static bool $busy = false;

	/**
	 * Copy a change of the original's shipping class, brand or visibility flags to its translations.
	 *
	 * @param int|string   $object_id  Object ID.
	 * @param mixed        $terms      Terms as passed (unused).
	 * @param array<mixed> $tt_ids     Term taxonomy IDs set.
	 * @param string       $taxonomy   Taxonomy.
	 * @param bool         $append     Whether the terms were appended.
	 * @param array<mixed> $old_tt_ids Term taxonomy IDs before.
	 * @return void
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old_tt_ids = [] ): void {
		if ( self::$busy || ! in_array( $taxonomy, [ 'product_shipping_class', 'product_brand', 'product_visibility' ], true ) ) {
			return;
		}

		$old     = wp_parse_id_list( (array) $old_tt_ids );
		$new     = $append ? wp_parse_id_list( array_merge( $old, (array) $tt_ids ) ) : wp_parse_id_list( (array) $tt_ids );
		$changed = array_merge( array_diff( $new, $old ), array_diff( $old, $new ) );
		$flags   = [];

		// Only a change; for visibility only a flag's (WooCommerce rewrites outofstock on every stock change).
		if ( 'product_visibility' === $taxonomy ) {
			$ids = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : [];

			foreach ( self::FLAGS as $flag ) {
				$flags[ $flag ] = is_array( $ids ) && is_numeric( $ids[ $flag ] ?? null ) ? (int) $ids[ $flag ] : 0;
			}

			$changed = array_intersect( $changed, array_filter( $flags ) );
		}

		// The create copies these itself; a switched blog's groups are not this blog's.
		if ( [] === $changed || doing_action( 'perflocale/translation/created' ) || ( is_multisite() && ms_is_switched() ) ) {
			return;
		}

		$id = (int) $object_id;

		if ( 'product' !== get_post_type( $id ) ) {
			return;
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->has( 'settings' ) ? $plugin->get( 'settings' ) : null;
		$repo     = $plugin->has( 'group_repo' ) ? $plugin->get( 'group_repo' ) : null;
		$default  = $plugin->has( 'lang_repo' ) ? $plugin->lang_repo()->get_default() : null;
		$default  = is_object( $default ) && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';

		// A translatable taxonomy holds each language's own term: nothing to copy.
		if ( '' === $default || ! $settings instanceof \PerfLocale\Settings || ! $repo instanceof \PerfLocale\Database\Repository\TranslationGroupRepository
			|| in_array( $taxonomy, $settings->get_translatable_taxonomies(), true ) ) {
			return;
		}

		$original = 0;
		$siblings = [];

		foreach ( $repo->get_translations( $id, ObjectType::Post ) as $link ) {
			$other = is_object( $link ) && is_numeric( $link->object_id ?? null ) ? (int) $link->object_id : 0;

			if ( $other <= 0 ) {
				continue;
			}

			if ( ( $link->language_slug ?? '' ) === $default ) {
				$original = $other;
			} elseif ( $other !== $id ) {
				$siblings[] = $other;
			}
		}

		if ( $original !== $id || [] === $siblings ) {
			return;
		}

		// The opt-out flags as stored now; a failed read writes nothing. Opted out: neither sends nor receives.
		require_once __DIR__ . '/OptOutMemo.php';
		$stored = OptOutMemo::stored( array_merge( [ $id ], $siblings ) );
		$cache  = $plugin->get( 'cache' );

		if ( null === $stored || ! $cache instanceof \PerfLocale\Cache\CacheManager ) {
			return;
		}

		$sync = new InventorySync( $cache );

		if ( $sync->is_sync_opted_out( $id, 0, $stored ) ) {
			return;
		}

		$siblings = array_filter( $siblings, static fn( int $sibling ): bool => ! $sync->is_sync_opted_out( $sibling, 0, $stored ) );
		$source   = 'product_visibility' === $taxonomy ? array_keys( array_intersect( $flags, $new ) ) : self::terms_of( $id, $taxonomy, false );

		if ( null === $source ) {
			return;
		}

		[ $gated, $user ] = InventoryFieldSync::rights_gate( $id );
		self::$busy       = true;

		try {
			foreach ( $siblings as $sibling ) {
				self::mirror( $id, $sibling, $taxonomy, $source, $gated && ( $user < 0 || ! \PerfLocale\Helper::user_can_edit_object( $sibling, $user ) ) );
			}
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * Give one translation the terms; a translation that holds them already is not written, nor one the saver may not
	 * edit (counted for the save notice when the saver may see it).
	 *
	 * @param int          $original The saved original.
	 * @param int          $sibling  Translation product ID.
	 * @param string       $taxonomy Taxonomy.
	 * @param array<mixed> $source   Term IDs, or the flag slugs for product_visibility.
	 * @param bool         $blocked  Whether the saver may not edit the translation.
	 * @return void
	 */
	private static function mirror( int $original, int $sibling, string $taxonomy, array $source, bool $blocked ): void {
		$visibility = 'product_visibility' === $taxonomy;
		$held       = self::terms_of( $sibling, $taxonomy, $visibility );

		if ( null === $held || 'product' !== get_post_type( $sibling ) ) {
			return;
		}

		$slugs = static fn( array $values ): array => array_values( array_filter( $values, 'is_string' ) );
		$held  = $visibility ? $slugs( $held ) : wp_parse_id_list( $held );
		$want  = $visibility ? array_merge( array_values( array_diff( $held, self::FLAGS ) ), $slugs( $source ) ) : wp_parse_id_list( $source );

		sort( $held );
		sort( $want );

		if ( $held === $want ) {
			return;
		}

		if ( $blocked ) {
			// The notice must not reveal a copy the saver may not see.
			if ( \PerfLocale\Helper::user_can_view_object( $sibling ) ) {
				\PerfLocale\Translation\ContentSync::note_rights_skip( $original, $sibling );
			}

			return;
		}

		// Core's replace ignores a failed relationship INSERT and still removes the old terms: add, prove, then replace.
		// Twice (an add of held terms writes nothing), so one lost write or proof read does not leave old and new held.
		$add = array_values( array_diff( $want, $held ) );

		foreach ( [ 1, 2 ] as $try ) {
			$held = [] === $add || ! is_wp_error( wp_add_object_terms( $sibling, $add, $taxonomy ) ) ? self::terms_of( $sibling, $taxonomy, $visibility ) : null;
			$held = null === $held ? null : ( $visibility ? $slugs( $held ) : wp_parse_id_list( $held ) );

			if ( null !== $held && [] === array_diff( $add, $held ) ) {
				break;
			}
		}

		if ( null !== $held && [] === array_diff( $add, $held ) ) {
			wp_set_object_terms( $sibling, $want, $taxonomy );
			$held = [] === array_diff( $held, $want ) ? $held : self::terms_of( $sibling, $taxonomy, $visibility );
			$held = null === $held ? null : ( $visibility ? $slugs( $held ) : wp_parse_id_list( $held ) );
		}

		if ( null === $held || [] !== array_diff( $want, $held ) || [] !== array_diff( $held, $want ) ) {
			self::report( $sibling, $taxonomy );
		}

		// As WooCommerce's own product save: cached product data and the featured list.
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $sibling );
		}

		if ( class_exists( \WC_Cache_Helper::class ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $sibling );
		}
	}

	/**
	 * Log a translation the mirror could not give the original's terms; it may hold the old and the new ones (two
	 * shipping classes), so the line is written without WP_DEBUG too.
	 *
	 * @param int    $sibling  Translation product ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	private static function report( int $sibling, string $taxonomy ): void {
		error_log( sprintf( 'PerfLocale CatalogTermSync: translation %2$d does not hold the original\'s %1$s terms: a write or its check failed. Check that translation\'s terms.', $taxonomy, $sibling ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * A product's term ids (or slugs) in $taxonomy, read past the caches; null when the read failed.
	 *
	 * Core's WP_Term_Query answers a failed read with no terms (and caches that), which the mirror would copy as a removal.
	 *
	 * @param int    $object_id Product ID.
	 * @param string $taxonomy  Taxonomy.
	 * @param bool   $slugs     Slugs instead of ids.
	 * @return array<int, int|string>|null
	 */
	private static function terms_of( int $object_id, string $taxonomy, bool $slugs ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT tt.term_id, t.slug FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $object_id, $taxonomy );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		return null === $rows ? null : array_map( static fn( array $row ): int|string => $slugs ? \PerfLocale\Util\Scalar::str( $row['slug'] ?? null ) : \PerfLocale\Util\Scalar::int( $row['term_id'] ?? null ), $rows );
	}
}
