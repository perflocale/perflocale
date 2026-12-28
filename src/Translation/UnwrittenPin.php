<?php
/**
 * Keeps the text columns a partial post update does not write (write paths only, required at first use).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the title, content and excerpt a PerfLocale save does not send as the row holds them at the save's own UPDATE
 * (SourceBoundWrite::keep_stored()): wp_update_post() would write its earlier read of them through the saver's kses.
 *
 * @since 1.0.8.3
 */
final class UnwrittenPin {

	/**
	 * The text columns core re-filters on every save.
	 */
	public const COLUMNS = [ 'post_title', 'post_content', 'post_excerpt' ];

	/**
	 * Arm the pin for the save of $post_id the caller starts next, at its own hook level.
	 *
	 * @param int                        $post_id  The post being saved.
	 * @param array<string, mixed>       $sent     The array the save sends: its keys are the columns written, so a
	 *                                             column sent is never pinned.
	 * @param array<string, string>|null $snapshot Column => bytes read before the save: only those columns are kept,
	 *                                             and later save filters see these bytes; null: the merged stored bytes.
	 * @return \Closure(): bool Removes the pin; true when a keep refused the save's UPDATE.
	 */
	public static function keep( int $post_id, array $sent, ?array $snapshot = null ): \Closure {
		$writes = [];
		$pin    = self::filter( $post_id, $sent, $snapshot, $writes );
		$check  = self::check( $post_id, $writes, SaveScope::depth() );

		add_filter( 'wp_insert_post_data', $pin, PHP_INT_MAX - 1, 3 );
		add_filter( 'wp_insert_attachment_data', $pin, PHP_INT_MAX - 1, 3 );
		add_action( 'wp_insert_post', $check, 10, 1 );

		return static function () use ( $pin, $check, &$writes ): bool {
			remove_filter( 'wp_insert_post_data', $pin, PHP_INT_MAX - 1 );
			remove_filter( 'wp_insert_attachment_data', $pin, PHP_INT_MAX - 1 );
			remove_action( 'wp_insert_post', $check, 10 );

			$refused = false;

			foreach ( $writes as $write ) {
				$write->disarm();
				$refused = $refused || $write->refused();
			}

			$writes = [];

			return $refused;
		};
	}

	/**
	 * The `wp_insert_post` callback: logs once when the save succeeded but a keep never saw its UPDATE (the columns
	 * were written as read, past kses).
	 *
	 * @param int                    $post_id The post being saved.
	 * @param list<SourceBoundWrite> $writes  The pin's final-write guards.
	 * @param int                    $depth   Hook depth at keep(): the armed save's own wp_insert_post runs one deeper.
	 * @return \Closure
	 */
	private static function check( int $post_id, array &$writes, int $depth ): \Closure {
		$blog   = get_current_blog_id();
		$logged = false;

		return static function ( $id ) use ( $post_id, $blog, $depth, &$writes, &$logged ): void {
			if ( $logged || ! is_numeric( $id ) || (int) $id !== $post_id || get_current_blog_id() !== $blog || SaveScope::depth() !== $depth + 1 ) {
				return;
			}

			foreach ( $writes as $write ) {
				if ( ! $write->sent() ) {
					$logged = true;

					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic at an unkept save.
					error_log( sprintf( 'PerfLocale: post %d was saved without keeping the columns it did not send.', $post_id ) );

					return;
				}
			}
		};
	}

	/**
	 * The `wp_insert_post_data` callback, for the first armed call only. Before ProtectedBlockSave::keep_on_save()
	 * (PHP_INT_MAX), which then sees a pinned content unchanged.
	 *
	 * @param int                        $post_id  The post being saved.
	 * @param array<string, mixed>       $sent     See keep().
	 * @param array<string, string>|null $snapshot See keep().
	 * @param list<SourceBoundWrite>     $writes   Set to the final-write guards the call arms (the caller disarms them).
	 * @return \Closure
	 */
	private static function filter( int $post_id, array $sent, ?array $snapshot, array &$writes ): \Closure {
		$blog    = get_current_blog_id();
		$depth   = SaveScope::depth();
		$columns = array_values( array_diff( self::COLUMNS, array_keys( $sent ) ) );
		$done    = false;

		if ( null !== $snapshot ) {
			$columns = array_values( array_intersect( $columns, array_keys( $snapshot ) ) );
		}

		return static function ( $data, $postarr = [], $unsanitized = [] ) use ( $post_id, $columns, $snapshot, $blog, $depth, &$writes, &$done ) {
			$id = is_array( $postarr ) ? ( $postarr['ID'] ?? 0 ) : 0;

			// The armed call only, as ProtectedBlockSave::is_armed_invocation() tells it.
			if ( $done || ! is_array( $data ) || ! is_numeric( $id ) || (int) $id !== $post_id || get_current_blog_id() !== $blog || SaveScope::depth() !== $depth + 1 ) {
				return $data;
			}

			$done = true;

			foreach ( $columns as $column ) {
				// What later filters and pre_post_update see; the UPDATE itself keeps the row's current bytes.
				if ( null !== $snapshot ) {
					$data[ $column ] = wp_slash( (string) $snapshot[ $column ] );
				} elseif ( is_array( $unsanitized ) && is_string( $unsanitized[ $column ] ?? null ) ) {
					$data[ $column ] = $unsanitized[ $column ];
				}

				$write = SourceBoundWrite::keep_stored( $column, $post_id );
				$write->arm();

				$writes[] = $write;
			}

			return $data;
		};
	}
}
