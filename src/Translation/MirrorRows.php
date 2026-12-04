<?php
/**
 * Verified replacement of one mirror meta key on a sibling.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sibling's old rows go only by their ids, and only once the new rows are read back complete; any write may run
 * twice and a failed or lost reply proves nothing, so every outcome is judged by reading the table. Loaded by require_once.
 */
final class MirrorRows {

	/**
	 * Replace the target's rows of $key by $values. True only when the final rows are exactly the new ones.
	 *
	 * @param int                     $target_id Sibling post.
	 * @param string                  $key       Meta key.
	 * @param array<array-key, mixed> $values    Source rows, unslashed.
	 * @return bool
	 */
	public static function replace( int $target_id, string $key, array $values ): bool {
		$old = self::rows( $target_id, $key );

		if ( null === $old ) {
			return false;
		}

		$added = [];

		foreach ( $values as $value ) {
			$mid = add_post_meta( $target_id, $key, \PerfLocale\Helper::deep_slash( $value ) );

			if ( ! is_int( $mid ) || $mid < 1 ) {
				break;
			}

			$added[] = $mid;
		}

		$now  = self::rows( $target_id, $key );
		$ours = array_map( 'maybe_serialize', $values );
		$dups = [];
		$ok   = null !== $now && count( $added ) === count( $values );

		// A row that is neither old nor returned is a resent insert when it holds one of the copied values.
		foreach ( null === $now ? [] : array_diff_key( $now, $old, array_flip( $added ) ) as $mid => $raw ) {
			if ( in_array( $raw, $ours, true ) ) {
				$dups[] = $mid;
			} else {
				$ok = false;
			}
		}

		foreach ( $added as $mid ) {
			$ok = $ok && isset( $now[ $mid ] );
		}

		if ( ! $ok ) {
			self::delete( array_merge( $added, $dups ) );

			return false;
		}

		self::delete( array_merge( $dups, array_keys( $old ) ) );

		$final = self::rows( $target_id, $key );

		if ( null === $final || array_keys( $final ) === $added ) {
			return null !== $final;
		}

		// No old row went: the copy is taken back. Once one went, the complete copy stays and the next sync ends the rest.
		if ( [] === array_diff_key( $old, $final ) ) {
			self::delete( $added );
		}

		return false;
	}

	/**
	 * Delete the target's rows of $key when the source's table rows confirm it has none (or one empty row).
	 *
	 * @param int    $source_id Saved post.
	 * @param int    $target_id Sibling post.
	 * @param string $key       Meta key.
	 * @return bool True when the target is verified empty.
	 */
	public static function clear( int $source_id, int $target_id, string $key ): bool {
		$source = self::rows( $source_id, $key );

		// A failed read or rows a cached read missed are no proof of absence.
		if ( null === $source || ! ( [] === $source || ( 1 === count( $source ) && '' === reset( $source ) ) ) ) {
			return false;
		}

		$old = self::rows( $target_id, $key );

		if ( null === $old ) {
			return false;
		}

		self::delete( array_keys( $old ) );

		return [] === self::rows( $target_id, $key );
	}

	/**
	 * A post's rows of exactly $key, meta_id => stored value, past every cache, oldest first.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key, byte-exact (the column's collation may fold case).
	 * @return array<int, string>|null Null when the read failed.
	 */
	public static function rows( int $post_id, string $key ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table as it is now, not a cached copy.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, $key ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			if ( $key !== ( $row['meta_key'] ?? null ) ) {
				continue;
			}

			$mid   = $row['meta_id'] ?? null;
			$value = $row['meta_value'] ?? '';

			// A row of the key without a usable id cannot be judged or deleted: the read proves nothing.
			if ( ! is_numeric( $mid ) ) {
				return null;
			}

			$out[ (int) $mid ] = is_string( $value ) ? $value : '';
		}

		return $out;
	}

	/**
	 * Delete rows by id; the outcome is judged by the caller's next read.
	 *
	 * @param array<int, int> $ids Meta ids.
	 * @return void
	 */
	private static function delete( array $ids ): void {
		foreach ( $ids as $mid ) {
			delete_metadata_by_mid( 'post', $mid );
		}
	}
}
