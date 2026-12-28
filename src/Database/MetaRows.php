<?php
/**
 * PerfLocale's own post meta rows, matched by their exact key.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The column's collation may match `meta_key = %s` with another key: rows are compared again in PHP, as get_post_meta()
 * does (in SQL: the key's bytes beside the indexed comparison). A row of another key is never deleted, and changed only
 * by put() after a failed read. Keys are unslashed. Cold: write, job, CLI and admin paths.
 *
 * @since 1.0.8.3
 * @internal
 */
final class MetaRows {

	/**
	 * The rows whose `meta_key` column is exactly $key.
	 *
	 * @param array<array-key, mixed> $rows Rows as arrays, with their meta_key.
	 * @param string                  $key  Meta key.
	 * @return list<array<array-key, mixed>>
	 */
	public static function only( array $rows, string $key ): array {
		$out = [];

		foreach ( $rows as $row ) {
			if ( is_array( $row ) && $key === ( $row['meta_key'] ?? null ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * A post's rows of exactly $key as stored now, oldest first; null when the read failed.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key.
	 * @return array{rows: list<array{id: int, value: string}>, other: bool}|null `other`: the statement also matched a row of
	 *                                                                              another key.
	 */
	public static function read( int $post_id, string $key ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$found = Readback::select( $wpdb, $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, $key ) );

		if ( null === $found ) {
			return null;
		}

		$own  = self::only( $found, $key );
		$rows = [];

		foreach ( $own as $row ) {
			$rows[] = [
				'id'    => Scalar::int( $row['meta_id'] ?? 0 ),
				'value' => Scalar::str( $row['meta_value'] ?? '' ),
			];
		}

		return [
			'rows'  => $rows,
			'other' => count( $own ) !== count( $found ),
		];
	}

	/**
	 * Store a string under exactly $key: core's update_post_meta(), or by row while a row of another key matches too. After
	 * a failed read core's call stores it: no record would be read as none.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key.
	 * @param string $value   Value (unslashed).
	 * @return void
	 */
	public static function put( int $post_id, string $key, string $value ): void {
		$read = self::read( $post_id, $key );

		if ( null === $read || ! $read['other'] ) {
			update_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
		} elseif ( [] === $read['rows'] ) {
			add_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
		} else {
			foreach ( $read['rows'] as $row ) {
				// By id core takes the value unslashed.
				update_metadata_by_mid( 'post', $row['id'], $value );
			}
		}
	}

	/**
	 * Core's add_post_meta( ..., true ), where only a row of exactly $key counts as present.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value (slashed).
	 * @return int|bool Meta id; false when the key has a row or the insert failed; true when a filter stored it itself.
	 */
	public static function add( int $post_id, string $key, mixed $value ): int|bool {
		$id = add_post_meta( $post_id, wp_slash( $key ), $value, true );

		if ( false === $id ) {
			$read = self::read( $post_id, $key );
			$id   = null !== $read && $read['other'] && [] === $read['rows'] ? add_post_meta( $post_id, wp_slash( $key ), $value ) : false;
		}

		/**
		 * An `add_post_metadata` filter may answer any type.
		 *
		 * @var mixed $id
		 */
		return is_int( $id ) ? $id : false !== $id;
	}

	/**
	 * Delete every row of exactly $key; nothing after a failed read.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public static function delete( int $post_id, string $key ): void {
		$read = self::read( $post_id, $key );

		if ( null !== $read && ! $read['other'] ) {
			delete_post_meta( $post_id, wp_slash( $key ) );
			return;
		}

		foreach ( $read['rows'] ?? [] as $row ) {
			delete_metadata_by_mid( 'post', $row['id'] );
		}
	}
}
