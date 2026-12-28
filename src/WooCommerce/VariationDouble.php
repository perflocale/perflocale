<?php
/**
 * Of several variations of a product with the same identity, the one that can be bought.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when a product has such variations, and when a product's type or attribute terms are written.
 */
final class VariationDouble {

	/**
	 * The one variation whose attribute values the product itself offers: a value left over from another language cannot be
	 * chosen in the shop.
	 *
	 * @param int       $parent_id Product.
	 * @param list<int> $ids       Its variations with the same identity.
	 * @return int|null 0 when none or several are offered: nothing tells them apart; null when the read failed.
	 */
	public static function offered( int $parent_id, array $ids ): ?int {
		return self::of_each( $parent_id, [ $ids ] )[0] ?? null;
	}

	/**
	 * offered() for several identities of one product, with one read.
	 *
	 * @template T of array-key
	 * @param int                 $parent_id Product.
	 * @param array<T, list<int>> $same      Its variations by identity.
	 * @return array<T, int>|null Null when the read failed.
	 */
	public static function of_each( int $parent_id, array $same ): ?array {
		// Read directly: a term query is filtered by the visitor's language.
		$rows = AttributeSlugRepair::rows(
			'SELECT x.taxonomy, t.slug FROM %i r INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i t ON t.term_id = x.term_id WHERE r.object_id = %d',
			[ AttributeSlugRepair::db()->term_relationships, AttributeSlugRepair::db()->term_taxonomy, AttributeSlugRepair::db()->terms, $parent_id ]
		);

		if ( null === $rows ) {
			return null;
		}

		$offers = [];

		foreach ( $rows as $row ) {
			$offers[ Scalar::str( $row['taxonomy'] ?? '' ) ][ Scalar::str( $row['slug'] ?? '' ) ] = true;
		}

		return array_map(
			static function ( array $ids ) use ( $parent_id, $offers ): int {
				$found = array_values( array_filter( $ids, static fn( int $id ): bool => self::fits( $parent_id, $id, static fn( string $taxonomy ): array => $offers[ $taxonomy ] ?? [] ) ) );

				return 1 === count( $found ) ? $found[0] : 0;
			},
			$same
		);
	}

	/**
	 * A product's variation map with the offered one of each signature several variations have. After a failed read it names
	 * none of them, so a stored map is matched again, and Check stock is told.
	 *
	 * @param int                      $parent_id Product.
	 * @param array<string, int>       $map       Signature => its first variation.
	 * @param array<string, list<int>> $same      Signature => the further ones.
	 * @param array<string, bool>      $dups      Receives those signatures: false when one is offered, true when nothing tells them apart.
	 * @return array<string, int>
	 */
	public static function settle( int $parent_id, array $map, array $same, array &$dups ): array {
		foreach ( $same as $sig => $others ) {
			$same[ $sig ] = [ $map[ $sig ], ...$others ];
		}

		$right = self::of_each( $parent_id, $same );

		foreach ( $same as $sig => $ids ) {
			$dups[ $sig ] = 0 === ( $right[ $sig ] ?? 0 );

			if ( null === $right ) {
				unset( $map[ $sig ] );
			} elseif ( $right[ $sig ] > 0 ) {
				$map[ $sig ] = $right[ $sig ];
			}
		}

		if ( null === $right ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( array_merge( ...array_values( $same ) ) );
		}

		return $map;
	}

	/**
	 * Whether a product has other terms of a taxonomy than before (`set_object_terms`).
	 *
	 * @param mixed $tt_ids     Term taxonomy ids set.
	 * @param mixed $append     Whether they were added to the ones before.
	 * @param mixed $old_tt_ids The ones before.
	 * @param bool  $had        False too when there were none before.
	 * @return bool
	 */
	public static function terms_changed( mixed $tt_ids, mixed $append, mixed $old_tt_ids, bool $had ): bool {
		$old = array_values( wp_parse_id_list( is_array( $old_tt_ids ) ? $old_tt_ids : [] ) );
		$new = array_values( wp_parse_id_list( is_array( $tt_ids ) ? $tt_ids : [] ) );

		if ( $append ) {
			$new = array_values( array_unique( array_merge( $old, $new ) ) );
		}

		sort( $old );
		sort( $new );

		return $old !== $new && ( ! $had || [] !== $old );
	}

	/**
	 * After the terms a product offers for a global attribute were written: when they are others, delete its stored
	 * variation map if that names one of several with one signature.
	 *
	 * @param mixed  $product_id Product.
	 * @param mixed  $tt_ids     Term taxonomy ids set.
	 * @param mixed  $append     Whether they were added to the ones before.
	 * @param mixed  $old_tt_ids The ones before.
	 * @return bool Whether they are others: what this request matched by them is to be dropped, stored or not.
	 */
	public static function offer_changed( mixed $product_id, mixed $tt_ids, mixed $append, mixed $old_tt_ids ): bool {
		if ( ! self::terms_changed( $tt_ids, $append, $old_tt_ids, false ) ) {
			return false;
		}

		$stored = get_transient( InventorySync::STORED_MAP_PREFIX . Scalar::int( $product_id ) );

		if ( is_array( $stored ) && isset( $stored['o'] ) ) {
			delete_transient( InventorySync::STORED_MAP_PREFIX . Scalar::int( $product_id ) );
		}

		return true;
	}

	/**
	 * Attribute terms were taken from a product directly (`deleted_term_relationships`): as offer_changed(), for which no
	 * `set_object_terms` comes then.
	 *
	 * @param mixed $object_id Object.
	 * @param mixed $tt_ids    Term taxonomy ids taken away.
	 * @param mixed $taxonomy  Taxonomy.
	 * @return void
	 */
	public static function after_terms_removed( $object_id, $tt_ids = [], $taxonomy = '' ): void {
		if ( str_starts_with( Scalar::str( $taxonomy ), 'pa_' ) ) {
			InventorySyncHooks::forget_after_product_type_terms( $object_id, [], [], $taxonomy, false, $tt_ids );
		}
	}

	/**
	 * Whether the product offers the variation's values, by the product's terms this request holds. A query only when it
	 * holds none.
	 *
	 * @param int $parent_id Product.
	 * @param int $id        Its variation.
	 * @return bool
	 */
	public static function sold( int $parent_id, int $id ): bool {
		$held = true;
		$fits = self::fits(
			$parent_id,
			$id,
			static function ( string $taxonomy ) use ( $parent_id, &$held ): array {
				$terms = get_object_term_cache( $parent_id, $taxonomy );
				$held  = $held && is_array( $terms );

				return is_array( $terms ) ? array_fill_keys( array_map( [ Scalar::class, 'str' ], array_values( wp_list_pluck( $terms, 'slug' ) ) ), true ) : [];
			}
		);

		return $held ? $fits : (int) self::offered( $parent_id, [ $id ] ) > 0;
	}

	/**
	 * Whether each global attribute the variation has a value for is offered with it.
	 *
	 * @param int                                   $parent_id Product.
	 * @param int                                   $id        Its variation.
	 * @param \Closure(string): array<string, mixed> $offers    Taxonomy => the slugs offered, as keys.
	 * @return bool
	 */
	private static function fits( int $parent_id, int $id, \Closure $offers ): bool {
		$attributes = get_post_meta( $parent_id, '_product_attributes', true );

		foreach ( is_array( $attributes ) ? $attributes : [] as $key => $attribute ) {
			$value = is_array( $attribute ) && ! empty( $attribute['is_taxonomy'] ) && ! empty( $attribute['is_variation'] ) ? Scalar::str( get_post_meta( $id, 'attribute_' . $key, true ) ) : '';

			if ( '' !== $value && ! isset( $offers( AttributeTaxonomy::name( (string) $key ) )[ $value ] ) ) {
				return false;
			}
		}

		return is_array( $attributes );
	}
}
