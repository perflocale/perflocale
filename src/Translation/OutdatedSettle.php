<?php
/**
 * The Outdated mark after PerfLocale wrote a translation from a known source text.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Schema;
use PerfLocale\Enum\TranslationStatus;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A machine translation or an XLIFF import holds the mark during its save (ContentChangeDetector::hold_flag()) and settles
 * it here: cleared only while the source still holds the text the translation was made from. Loaded by those writers only.
 *
 * @since 1.0.8.3
 */
final class OutdatedSettle {

	/**
	 * The stored hash of a source, read before its text is used: older than the text where the text changed without a save
	 * (a site move by SQL).
	 *
	 * @param int $source_id Source post id.
	 * @return string|null '' for none, null when the read failed.
	 */
	public static function stored_hash( int $source_id ): ?string {
		global $wpdb;
		/** @var \wpdb $wpdb */

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The detector's last write, past every cache.
		$rows = $wpdb->query( (string) $wpdb->prepare( 'SELECT content_hash FROM %i WHERE object_type = %s AND object_id = %d LIMIT 1', Schema::table( 'content_hashes' ), 'post', $source_id ) );

		if ( ! is_int( $rows ) ) {
			return null;
		}

		return 0 === $rows ? '' : Scalar::str( Scalar::prop( $wpdb->last_result[0] ?? null, 'content_hash' ) );
	}

	/**
	 * Clear a translation's Outdated mark after a write made from $source, only while the source's row and stored hash are
	 * unchanged and no Sync Fields mark keeps it. A failed read or write keeps it.
	 *
	 * @param \WP_Post    $source         The source as the translation was made from.
	 * @param int         $translation_id Translation id.
	 * @param string      $target_lang    Its language slug.
	 * @param string|null $seen           stored_hash() from before the write; null: only the hash of $source counts.
	 * @return void
	 */
	public static function settle( \WP_Post $source, int $translation_id, string $target_lang, ?string $seen ): void {
		global $wpdb;
		/** @var \wpdb $wpdb */

		$plugin   = \PerfLocale\Plugin::get_instance();
		$language = Scalar::int( Scalar::prop( $plugin->lang_repo()->find_by_slug( $target_lang ), 'id' ) );
		$link     = $language > 0 ? $plugin->group_repo()->get_link_state( $translation_id, $language ) : null;

		if ( null === $link || TranslationStatus::NeedsUpdate->value !== $link['status'] ) {
			return;
		}

		// An unpublished or never hashed source has no stored hash to tell: its row does.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The stored row: another request may have saved it.
		$now = $wpdb->get_row( (string) $wpdb->prepare( 'SELECT post_title, post_content, post_excerpt FROM %i WHERE ID = %d', $wpdb->posts, $source->ID ), ARRAY_A );

		if ( ! is_array( $now ) || '' !== $wpdb->last_error
			|| [ $now['post_title'] ?? null, $now['post_content'] ?? null, $now['post_excerpt'] ?? null ] !== [ $source->post_title, $source->post_content, $source->post_excerpt ]
			|| ContentSync::keeps_needs_update( $translation_id ) ) {
			return;
		}

		( new \PerfLocale\Database\Repository\TranslationGroupWrites( $plugin->cache() ) )->clear_needs_update_if_source(
			$translation_id,
			$language,
			'publish' === get_post_status( $translation_id ) ? TranslationStatus::Published->value : TranslationStatus::Empty->value,
			$source->ID,
			ContentChangeDetector::post_hash( $source ),
			StateHash::legacy_post( $source->post_title, $source->post_content, $source->post_excerpt ),
			$seen
		);
	}
}
