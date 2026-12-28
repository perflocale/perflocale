<?php
/**
 * Post meta of other plugins that is one post's own state, never a translation's.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Readback;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keys that name another object or record what a plugin already did with this post.
 * The one list for the translation copy, Sync Fields and its settings screen; outside the class map, so required where used.
 */
final class ForeignStateKeys {

	/**
	 * Keys the copy leaves out. A translation holding the first two is republished over the original by Duplicate Post.
	 */
	public const KEYS = [
		// Yoast Duplicate Post: Utils::get_default_filtered_meta_names().
		'_dp_original',
		'_dp_is_rewrite_republish_copy',
		'_dp_has_rewrite_republish_copy',
		'_dp_has_been_republished',
		'_dp_creation_date_gmt',
		// Google for WooCommerce: what it leaves out of a duplicated product; `_wc_gla_visibility` is a choice and is copied.
		'_wc_gla_google_ids',
		'_wc_gla_synced_at',
		'_wc_gla_sync_status',
		'_wc_gla_mc_status',
		'_wc_gla_errors',
		'_wc_gla_failed_sync_attempts',
		'_wc_gla_sync_failed_at',
		// Jetpack Social.
		'_publicize_pending',
		'_publicize_done_external',
		'_publicize_shares',
		// MonsterInsights.
		'_monsterinsights_sitenote_id',
		// WPML: action "ignore" in its own wpml-config.xml.
		'_icl_lang_duplicate_of',
		'_wpml_original_post_id',
		'_alp_processed',
		'_icl_translator_note',
		// WooCommerce: the product's own reviews per star; a new product has no such row. Its other counts: PRODUCT_KEYS.
		'_wc_rating_count',
	];

	/**
	 * WooCommerce's counts, on a product only: Sync Fields leaves them alone and the copy starts them at 0, as a new
	 * product has them, because lists by sales or rating leave out a product without the row.
	 */
	public const PRODUCT_KEYS = [ 'total_sales', '_wc_average_rating', '_wc_review_count' ];

	/**
	 * Key prefixes the copy leaves out (Jetpack Social's "already shared" flags, one per connection).
	 */
	public const PREFIXES = [ '_wpas_done_' ];

	/**
	 * Whether a meta key is on the list.
	 *
	 * @param string $key     Meta key.
	 * @param int    $post_id Post that holds it, for PRODUCT_KEYS; 0 when none is known.
	 * @return bool
	 */
	public static function has( string $key, int $post_id = 0 ): bool {
		if ( in_array( $key, self::KEYS, true ) || ( $post_id > 0 && in_array( $key, self::PRODUCT_KEYS, true ) && 'product' === get_post_type( $post_id ) ) ) {
			return true;
		}

		foreach ( self::PREFIXES as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Decide a Duplicate Post rewrite mark before a save: it stays only when the original names this post as its rewrite.
	 *
	 * Duplicate Post writes that note in the step that makes a rewrite, one per original; a translation only copied the mark.
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null True without a mark (none, or taken off); false for the real rewrite; null when a read or the delete failed.
	 */
	public static function settle_rewrite( int $post_id ): ?bool {
		global $wpdb;

		$marked = self::is_marked( $post_id );

		if ( null === $marked || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		if ( ! $marked ) {
			// Another request may have taken it off after this one cached the meta.
			wp_cache_delete( $post_id, 'post_meta' );

			return true;
		}

		// One row per note, one with a null note when the original has none, no row when the original is gone. A trashed original counts.
		$notes = Readback::select(
			$wpdb,
			$wpdb->prepare(
				'SELECT n.meta_value FROM %i o INNER JOIN %i p ON p.ID = o.meta_value LEFT JOIN %i n ON n.post_id = p.ID AND n.meta_key = %s WHERE o.post_id = %d AND o.meta_key = %s',
				$wpdb->postmeta,
				$wpdb->posts,
				$wpdb->postmeta,
				'_dp_has_rewrite_republish_copy',
				$post_id,
				'_dp_original'
			)
		);

		if ( null === $notes ) {
			return null;
		}

		if ( in_array( (string) $post_id, array_column( $notes, 'meta_value' ), true ) ) {
			return false;
		}

		delete_post_meta( $post_id, '_dp_is_rewrite_republish_copy' );
		wp_cache_delete( $post_id, 'post_meta' );

		// The mark without its original would keep the post from ever going live.
		if ( false !== self::is_marked( $post_id ) ) {
			return null;
		}

		delete_post_meta( $post_id, '_dp_original' );
		// Duplicate Post's cleanup address deletes any post that holds it.
		delete_post_meta( $post_id, '_dp_has_been_republished' );
		PostTranslationWrites::note_copy_step(
			$post_id,
			[
				'step'    => 'rewrite_mark',
				'message' => '',
			]
		);

		return true;
	}

	/**
	 * Whether the table holds the rewrite mark for a post, as Duplicate Post reads it (the number 1).
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null Null when the read failed.
	 */
	private static function is_marked( int $post_id ): ?bool {
		global $wpdb;

		$rows = $wpdb instanceof \wpdb ? Readback::select( $wpdb, $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $post_id, '_dp_is_rewrite_republish_copy' ) ) : null;

		return null === $rows ? null : in_array( '1', array_column( $rows, 'meta_value' ), true );
	}
}
