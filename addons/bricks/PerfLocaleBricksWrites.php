<?php
/**
 * PerfLocale Bricks addon: write-path work, loaded only after a mirror.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bricks' generated CSS for a translation whose Bricks rows a mirror just changed; a new translated template's conditions.
 */
final class PerfLocaleBricksWrites {

	/**
	 * Rebuild the target's CSS file from its own rows, as Bricks' own save_post does (one file per post).
	 *
	 * Best effort: a rebuild never breaks the save that mirrored (Bricks' API may change); Bricks does nothing
	 * unless its CSS loading method is External files.
	 *
	 * @param int                $target_id   Translation that received the mirror.
	 * @param array<int, string> $mirror_keys Meta keys that were mirrored.
	 * @return void
	 */
	public function rebuild_css( int $target_id, array $mirror_keys ): void {
		$bricks_keys = [
			'_bricks_page_content',
			PerfLocaleBricks::key( 'BRICKS_DB_PAGE_CONTENT', '_bricks_page_content_2' ),
			PerfLocaleBricks::key( 'BRICKS_DB_PAGE_SETTINGS', '_bricks_page_settings' ),
			PerfLocaleBricks::key( 'BRICKS_DB_PAGE_HEADER', '_bricks_page_header_2' ),
			PerfLocaleBricks::key( 'BRICKS_DB_PAGE_FOOTER', '_bricks_page_footer_2' ),
		];

		if ( array_intersect( $bricks_keys, $mirror_keys ) === [] ) {
			return;
		}

		$area_of   = [ '\Bricks\Templates', 'get_template_type' ];
		$rows_of   = [ '\Bricks\Database', 'get_data' ];
		$generate  = [ '\Bricks\Assets_Files', 'generate_post_css_file' ];
		$is_bricks = [ '\Bricks\Helpers', 'render_with_bricks' ];

		if ( ! is_callable( $area_of ) || ! is_callable( $rows_of ) || ! is_callable( $generate ) ) {
			return;
		}

		global $post;

		$saved_post = $post;
		$assets_id  = property_exists( 'Bricks\Assets', 'post_id' ) ? \Bricks\Assets::$post_id : null;

		try {
			if ( is_callable( $is_bricks ) && ! $is_bricks( $target_id ) ) {
				return;
			}

			// The same area Bricks' save_post passes ('' for a page, the template type for a template).
			$area     = $area_of( $target_id );
			$area     = is_string( $area ) ? $area : '';
			$elements = $rows_of( $target_id, $area );

			// Dynamic data in the generated CSS reads the global post: the target's, as in Bricks' own rebuild.
			$post = get_post( $target_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in finally.
			$generate( $target_id, $area, is_array( $elements ) ? $elements : [] );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only note of a skipped rebuild.
				error_log( 'PerfLocale: Bricks CSS rebuild skipped for post ' . $target_id . ': ' . $e->getMessage() );
			}
		} finally {
			$post = $saved_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global set above.

			if ( null !== $assets_id ) {
				\Bricks\Assets::$post_id = $assets_id;
			}
		}
	}

	/**
	 * A new translation of a Bricks template keeps no copy of its source's display conditions, as Bricks' own
	 * duplicate does: without PerfLocale only the source then matches; with it the translation inherits them.
	 *
	 * Only right after the Translate copy (`perflocale/translation/created`), so the conditions are the copied ones.
	 *
	 * @param int $post_id New translation.
	 * @return void
	 */
	public function drop_copied_conditions( int $post_id ): void {
		$key = '_bricks_template_settings';

		if ( PerfLocaleBricks::key( 'BRICKS_DB_TEMPLATE_SLUG', 'bricks_template' ) !== get_post_type( $post_id ) ) {
			return;
		}

		$settings = get_post_meta( $post_id, $key, true );

		if ( ! is_array( $settings ) || ! array_key_exists( 'templateConditions', $settings ) ) {
			return;
		}

		$kept = $settings;
		unset( $kept['templateConditions'] );

		// Compare-and-set: a write that runs twice, or races an edit, changes nothing the second time.
		update_post_meta( $post_id, $key, wp_slash( $kept ), $settings );
	}
}
