<?php
/**
 * Typed reads and compare-and-set writes of the template reference records (post meta).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

use PerfLocale\Database\MetaRows;
use PerfLocale\Database\Readback;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads go to the table, never the meta cache. Every write matches the row's meta_id and the md5 of the bytes read, so a
 * stale or failed reader cannot replace or delete a record. The caller cleans the meta cache after a landed write.
 *
 * @since 1.0.8.1
 * @internal
 */
final class RefRecordStore {

	public const ERROR  = 'error';
	public const ABSENT = 'absent';
	public const ROW    = 'row';
	public const MANY   = 'many';

	/**
	 * Deepest nesting decode() accepts.
	 */
	private const DEPTH = 16;

	/**
	 * The one row of a record: 'error' on a failed read or more than one row, 'absent' on a clean read of none.
	 *
	 * @since 1.0.8.1
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param bool   $many    Answer 'many' for more than one row, for a caller that goes on without the record.
	 * @return array{state: string, meta_id: int, raw: string}
	 */
	public static function read( int $post_id, string $key, bool $many = false ): array {
		global $wpdb;

		$error = [
			'state'   => self::ERROR,
			'meta_id' => 0,
			'raw'     => '',
		];

		if ( ! $wpdb instanceof \wpdb || $post_id <= 0 || '' === $key ) {
			return $error;
		}

		$sql  = $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, $key );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		$rows = null === $rows ? null : MetaRows::only( $rows, $key );

		if ( null === $rows || count( $rows ) > 1 ) {
			return null !== $rows && $many ? [ 'state' => self::MANY ] + $error : $error;
		}

		if ( [] === $rows ) {
			return [
				'state'   => self::ABSENT,
				'meta_id' => 0,
				'raw'     => '',
			];
		}

		$id  = $rows[0]['meta_id'] ?? null;
		$raw = $rows[0]['meta_value'] ?? null;

		if ( ! is_numeric( $id ) || (int) $id <= 0 || ! is_string( $raw ) ) {
			return $error;
		}

		return [
			'state'   => self::ROW,
			'meta_id' => (int) $id,
			'raw'     => $raw,
		];
	}

	/**
	 * Add a record only while the post has none under the key.
	 *
	 * @since 1.0.8.1
	 * @param int    $post_id   Post id.
	 * @param string $key       Meta key.
	 * @param string $raw       Stored form (encode()).
	 * @param string $condition A transaction's ConnectionGuard condition; '' for none.
	 * @return int|null The new meta_id; 0 when a row exists now (or a resent insert found its own row: re-read); null on error.
	 */
	public static function insert( int $post_id, string $key, string $raw, string $condition = '' ): ?int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || $post_id <= 0 || '' === $key ) {
			return null;
		}

		// FROM (SELECT 1): the same text on MySQL, MariaDB and SQLite (no DUAL).
		$sql  = $wpdb->prepare(
			'INSERT INTO %i (post_id, meta_key, meta_value) SELECT %d, %s, %s FROM (SELECT 1) AS x WHERE NOT EXISTS (SELECT 1 FROM %i WHERE post_id = %d AND meta_key = %s AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY))',
			$wpdb->postmeta,
			$post_id,
			$key,
			$raw,
			$wpdb->postmeta,
			$post_id,
			$key,
			$key
		);
		$rows = self::write( $wpdb, $sql, $condition );

		if ( 1 !== $rows ) {
			return 0 === $rows ? 0 : null;
		}

		$id = (int) $wpdb->insert_id;

		return $id > 0 ? $id : null;
	}

	/**
	 * Replace a record's bytes only while the row still holds $old.
	 *
	 * @since 1.0.8.1
	 * @param int    $meta_id   Row read.
	 * @param string $old       Bytes read.
	 * @param string $bytes     New bytes.
	 * @param string $condition As insert().
	 * @return bool|null True replaced (or $old === $new); false not applied (or applied by a resent statement: re-read); null error.
	 */
	public static function replace( int $meta_id, string $old, string $bytes, string $condition = '' ): ?bool {
		global $wpdb;

		if ( $old === $bytes ) {
			return true;
		}

		if ( ! $wpdb instanceof \wpdb || $meta_id <= 0 ) {
			return null;
		}

		// MD5 of the stored bytes: the column's collation would also match a case-only difference.
		$rows = self::write( $wpdb, $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND MD5(meta_value) = %s', $wpdb->postmeta, $bytes, $meta_id, md5( $old ) ), $condition );

		return null === $rows ? null : 1 === $rows;
	}

	/**
	 * Delete a record only while the row still holds $old.
	 *
	 * @since 1.0.8.1
	 * @param int    $meta_id   Row read.
	 * @param string $old       Bytes read.
	 * @param string $condition As insert().
	 * @return bool|null As replace().
	 */
	public static function delete( int $meta_id, string $old, string $condition = '' ): ?bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || $meta_id <= 0 ) {
			return null;
		}

		$rows = self::write( $wpdb, $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND MD5(meta_value) = %s', $wpdb->postmeta, $meta_id, md5( $old ) ), $condition );

		return null === $rows ? null : 1 === $rows;
	}

	/**
	 * A stored record as an array: no objects, at most DEPTH levels; null for anything else.
	 *
	 * @since 1.0.8.1
	 * @param string $raw Stored bytes.
	 * @return array<mixed>|null
	 */
	public static function decode( string $raw ): ?array {
		if ( ! is_serialized( $raw ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- As core's maybe_unserialize(); malformed bytes answer false.
		$value = @unserialize(
			$raw,
			[
				'allowed_classes' => false,
				'max_depth'       => self::DEPTH,
			]
		);

		return is_array( $value ) ? $value : null;
	}

	/**
	 * The stored form core writes, so get_post_meta() still reads it.
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $value Record.
	 * @return string
	 */
	public static function encode( array $value ): string {
		return (string) maybe_serialize( $value );
	}

	/**
	 * Run one prepared write with the guard condition; rows affected, or null when it failed or another statement ran.
	 *
	 * @param \wpdb       $wpdb      Database.
	 * @param string|null $sql       Prepared statement.
	 * @param string      $condition As insert().
	 * @return int|null
	 */
	private static function write( \wpdb $wpdb, ?string $sql, string $condition ): ?int {
		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		$sql .= '' !== $condition ? ' AND ' . $condition : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above; $condition is ConnectionGuard's checked marker.
		$rows = $wpdb->query( $sql );

		// A `query` filter that cancelled or rewrote it: what ran is unknown.
		if ( ! is_int( $rows ) || '' !== $wpdb->last_error || ! Readback::ran( $wpdb, $sql, $wpdb->last_query ) ) {
			return null;
		}

		return $rows;
	}
}
