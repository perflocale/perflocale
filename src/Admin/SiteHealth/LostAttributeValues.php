<?php
/**
 * Site Health test: translated variations that may have lost their attribute value.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\SiteHealth;

use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;
use PerfLocale\WooCommerce\AttributeSlugRepair;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Before 1.0.8.3 a save of a copy stored "Any" for an attribute with a non-Latin name: its price is asked for every choice
 * and it shares no stock. A person can have meant it, so this only lists. Outside the class map: Site Health only.
 *
 * @since 1.0.8.3
 */
final class LostAttributeValues {

	/** Products listed. */
	private const CAP = 20;

	/** Translation groups compared at once, and the seconds for all: the only limit, as every read is bounded. */
	private const CHUNK   = 20;
	private const SECONDS = 5.0;

	/**
	 * Run the test.
	 *
	 * @return array<string, mixed>
	 */
	public static function test(): array {
		[ $found, $failed, $all ] = self::find();

		$label = __( 'Product variations have their values in every language', 'perflocale' );
		$text  = '<p>' . esc_html__( 'No product has a variation set to "Any" where the same product in another language has a value.', 'perflocale' ) . '</p>';
		$stock = '';

		if ( [] !== $found ) {
			$shown = array_slice( $found, 0, self::CAP );
			$items = '';
			_prime_post_caches( $shown, false, false );
			// Site Health can be open to a role that may not see these products.
			$shown = array_filter( $shown, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) );
			$more  = count( $found ) - count( $shown );

			foreach ( $shown as $id ) {
				$items .= '<li><a href="' . esc_url( (string) get_edit_post_link( $id, 'raw' ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a> (#' . $id . ')</li>';
			}

			$label = __( 'Some product variations may have lost their value', 'perflocale' );
			$text  = '<p>' . esc_html__( 'These products have a variation set to "Any" where the same product in another language has a value. A customer may pay the price of another choice, and the two do not share their stock.', 'perflocale' ) . '</p>' . ( '' === $items ? '' : '<ul>' . $items . '</ul>' )
				/* translators: %d: number of further products. */
				. ( $more > 0 ? '<p>' . esc_html( sprintf( _n( 'and %d more', 'and %d more', $more, 'perflocale' ), $more ) ) . '</p>' : '' )
				. ( $all ? '' : '<p>' . esc_html__( 'There may be more.', 'perflocale' ) . '</p>' )
				. '<p>' . esc_html__( 'If you did not choose "Any" yourself, open the Variations tab, choose the value again and save. Then run Check stock, because the stock may differ by now.', 'perflocale' ) . '</p>';
			$stock = '<p><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=woocommerce' ) ) . '">' . esc_html__( 'Check stock', 'perflocale' ) . '</a></p>';
		} elseif ( $failed ) {
			$label = __( 'Could not check the product variations in every language', 'perflocale' );
			$text  = '<p>' . esc_html__( 'The database did not answer. Open this page again later.', 'perflocale' ) . '</p>';
		} elseif ( ! $all ) {
			$label = __( 'Not every product was checked for lost variation values', 'perflocale' );
			$text  = '<p>' . esc_html__( 'The shop has more products than this page can check in a few seconds. Look at the Variations tab of your translated products: "Any" should be there only where you chose it.', 'perflocale' ) . '</p>';
		}

		return [
			'label'       => $label,
			'status'      => [] === $found && ! $failed && $all ? 'good' : 'recommended',
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => $text,
			'actions'     => $stock,
			'test'        => 'perflocale_lost_attribute_values',
		];
	}

	/**
	 * The products to list, whether a read failed, and whether everything was compared.
	 *
	 * @return array{list<int>, bool, bool}
	 */
	private static function find(): array {
		global $EZSQL_ERROR;

		// Core notes every failed statement here: the comparison reads terms and groups through caches.
		$errors = count( (array) $EZSQL_ERROR );
		$until  = microtime( true ) + self::SECONDS;
		$keys   = array_keys( AttributeSlugRepair::attributes() );
		$found  = [];
		$failed = false;
		$all    = true;

		foreach ( $keys as $key ) {
			$ends   = AttributeSlugRepair::ends( $key );
			$failed = $failed || null === $ends;

			for ( $after = $ends[0] ?? 0; $after < ( $ends[1] ?? 0 ); $after += AttributeSlugRepair::SPAN ) {
				$done   = microtime( true ) < $until ? self::window( $key, $keys, $after, $found, $until ) : false;
				$failed = $failed || null === $done;

				if ( true !== $done ) {
					$all = false;
					break 2;
				}
			}
		}

		sort( $found );

		return [ array_values( array_unique( $found ) ), $failed || count( (array) $EZSQL_ERROR ) !== $errors, $all ];
	}

	/**
	 * Compare the products with an "any" variation in one span of meta ids with the others of their translation group.
	 *
	 * @param string             $key   Attribute key.
	 * @param array<int, string> $keys  All attributes with a non-Latin name.
	 * @param int                $after Meta id to start after.
	 * @param array<int, int>    $found Products to list; added to.
	 * @param float              $until Time to stop at.
	 * @return bool|null False when the time was over; null when a read failed.
	 */
	private static function window( string $key, array $keys, int $after, array &$found, float $until ): ?bool {
		$rows = AttributeSlugRepair::rows( "SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = '' AND meta_id > %d AND meta_id <= %d", [ AttributeSlugRepair::db()->postmeta, 'attribute_' . $key, $after, $after + AttributeSlugRepair::SPAN ] );

		foreach ( array_chunk( array_column( $rows ?? [], 'post_id' ), self::CHUNK * 10 ) as $ids ) {
			$groups = self::groups( array_map( [ Scalar::class, 'int' ], $ids ) );

			foreach ( array_chunk( $groups ?? [], self::CHUNK, true ) as $chunk ) {
				$variations = AttributeSlugRepair::variations( array_keys( array_replace( ...array_column( $chunk, 1 ) ) ) );

				if ( null === $variations ) {
					return null;
				}

				foreach ( $chunk as [ $copies, $members ] ) {
					$sets = [];

					foreach ( array_keys( $members ) as $product ) {
						$sets[ $product ] = self::published( $variations, $product );
					}

					foreach ( array_intersect_key( $sets, $copies ) as $copy => $values ) {
						foreach ( array_diff_key( $sets, [ $copy => true ] ) as $others ) {
							if ( self::lost( $keys, $values, $others ) ) {
								$found[] = $copy;
							}
						}
					}
				}

				if ( microtime( true ) >= $until ) {
					return false;
				}
			}

			if ( null === $groups ) {
				return null;
			}
		}

		return null === $rows ? null : true;
	}

	/**
	 * The translation groups of these variations' products, with their products in active languages, none in the trash.
	 *
	 * @param array<int, int> $variations Variation ids.
	 * @return array<int, array{array<int, true>, array<int, true>}>|null Group => the variations' products, all products; null
	 *     when a read failed.
	 */
	private static function groups( array $variations ): ?array {
		$links  = Schema::table( 'translation_links' );
		$in     = AttributeSlugRepair::in( $variations );
		$rows   = AttributeSlugRepair::rows( "SELECT DISTINCT v.post_parent AS product_id, l.group_id FROM %i v INNER JOIN %i l ON l.type = 'post' AND l.object_id = v.post_parent WHERE v.ID IN ({$in}) AND v.post_type = 'product_variation' AND v.post_status = 'publish'", [ AttributeSlugRepair::db()->posts, $links, ...array_values( $variations ) ] );
		$copies = [];

		foreach ( $rows ?? [] as $row ) {
			$copies[ Scalar::int( $row['group_id'] ?? 0 ) ][ Scalar::int( $row['product_id'] ?? 0 ) ] = true;
		}

		if ( null === $rows || [] === $copies ) {
			return null === $rows ? null : [];
		}

		$in   = AttributeSlugRepair::in( $copies );
		$rows = AttributeSlugRepair::rows( "SELECT l.group_id, p.ID AS product_id FROM %i l INNER JOIN %i g ON g.id = l.language_id AND g.is_active = 1 INNER JOIN %i p ON p.ID = l.object_id AND p.post_type = 'product' AND p.post_status NOT IN ( 'trash', 'auto-draft' ) WHERE l.type = 'post' AND l.group_id IN ({$in})", [ $links, Schema::table( 'languages' ), AttributeSlugRepair::db()->posts, ...array_keys( $copies ) ] );

		$members = [];
		$out     = [];

		foreach ( $rows ?? [] as $row ) {
			$members[ Scalar::int( $row['group_id'] ?? 0 ) ][ Scalar::int( $row['product_id'] ?? 0 ) ] = true;
		}

		foreach ( $copies as $group => $products ) {
			if ( count( $members[ $group ] ?? [] ) > 1 ) {
				$out[ $group ] = [ $products, $members[ $group ] ];
			}
		}

		return null === $rows ? null : $out;
	}

	/**
	 * A product's published variations as the stock sync compares them: every translation of a value is one value.
	 *
	 * @param array{array<int, array<int, array<string, string>>>, array<int, array<int, true>>} $variations AttributeSlugRepair::variations().
	 * @param int                                                                                $product    Product.
	 * @return list<array<string, string>>
	 */
	private static function published( array $variations, int $product ): array {
		$sync = \PerfLocale\WooCommerce\InventorySyncHooks::instance() ?? new \PerfLocale\WooCommerce\InventorySync( \PerfLocale\Plugin::get_instance()->cache() );
		$out  = [];

		foreach ( array_intersect_key( $variations[0][ $product ] ?? [], $variations[1][ $product ] ?? [] ) as $set ) {
			$attributes = [];

			foreach ( $set as $name => $value ) {
				$attributes[ substr( $name, 10 ) ] = $value;
			}

			$out[] = $sync->normalise_variation_attrs( $attributes, $product );
		}

		return $out;
	}

	/**
	 * Whether a variation of the other product has no partner in the copy, and the copy has one more with "any" in its place
	 * than the other product has: an "any" of the original is matched by one of the copy. One save emptied all such
	 * attributes of a variation, so "any" is put in for each choice of them.
	 *
	 * @param array<int, string>          $keys  All attributes with a non-Latin name.
	 * @param list<array<string, string>> $copy  The copy's variations.
	 * @param list<array<string, string>> $other The other product's.
	 * @return bool
	 */
	private static function lost( array $keys, array $copy, array $other ): bool {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Keys in this request only.
		$copies = array_count_values( array_map( 'serialize', $copy ) );
		$others = array_count_values( array_map( 'serialize', $other ) );

		foreach ( $other as $set ) {
			if ( isset( $copies[ serialize( $set ) ] ) ) {
				continue;
			}

			foreach ( self::choices( array_values( array_filter( $keys, static fn( string $key ): bool => '' !== ( $set[ $key ] ?? '' ) ) ) ) as $choice ) {
				$any = serialize( array_replace( $set, array_fill_keys( $choice, '' ) ) );

				if ( ( $copies[ $any ] ?? 0 ) > ( $others[ $any ] ?? 0 ) ) {
					return true;
				}
			}
		}
		// phpcs:enable

		return false;
	}

	/**
	 * Every choice of one or more of these attributes; of more than four only each alone and all together.
	 *
	 * @param array<int, string> $keys Attribute keys.
	 * @phpstan-param list<string> $keys
	 * @return list<non-empty-list<string>>
	 */
	private static function choices( array $keys ): array {
		$count = count( $keys );
		$out   = $count > 4 ? [ $keys ] : [];

		for ( $bits = 1; $bits < 2 ** $count; $count > 4 ? $bits *= 2 : ++$bits ) {
			$choice = array_values( array_filter( $keys, static fn( int $i ): bool => 0 !== ( $bits & ( 1 << $i ) ), ARRAY_FILTER_USE_KEY ) );

			if ( [] !== $choice ) {
				$out[] = $choice;
			}
		}

		return $out;
	}
}
