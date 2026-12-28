<?php
/**
 * The pending-change reads of admin screens.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The reads an edit screen, the Translations page and the Strings page run with Content ReSync on, apart from
 * PendingChangeRepository and ChangeService so those screens do not load them.
 *
 * @since 1.0.8
 */
final class PendingChangeReads {

	/** PendingChangeRepository::STATUS_PENDING; naming the constant would load the repository. */
	private const PENDING = 'pending';

	/**
	 * Whether this blog has the automation tables (database version 2 or later).
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return Scalar::int( get_option( 'perflocale_db_version', 0 ) ) >= 2;
	}

	/**
	 * The pending row of each of several objects of one type, narrow, in one statement on the `target` index.
	 *
	 * @param string            $object_type Object type.
	 * @param array<int, mixed> $object_ids  Object ids.
	 * @return array<int, array{id: int, object_id: int, language_id: int, source_id: int, reason: string}> Keyed by object id.
	 */
	public static function for_objects( string $object_type, array $object_ids ): array {
		global $wpdb;

		$ids = [];

		foreach ( $object_ids as $id ) {
			$id = Scalar::int( $id );

			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		if ( [] === $ids || ! $wpdb instanceof \wpdb ) {
			return [];
		}

		$ids = array_values( $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, object_id, language_id, source_id, reason FROM %i WHERE object_type = %s AND object_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND status = %s ORDER BY id',
				array_merge( [ Schema::table( 'pending_changes' ), $object_type ], $ids, [ self::PENDING ] )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		$out = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$object_id = Scalar::int( $row['object_id'] ?? 0 );

			$out[ $object_id ] = [
				'id'          => Scalar::int( $row['id'] ?? 0 ),
				'object_id'   => $object_id,
				'language_id' => Scalar::int( $row['language_id'] ?? 0 ),
				'source_id'   => Scalar::int( $row['source_id'] ?? 0 ),
				'reason'      => Scalar::str( $row['reason'] ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * Held post updates in id order, narrow, for a bulk Keep: on `source_status` with sources, else `status_decided`.
	 *
	 * @since 1.0.8.1
	 *
	 * @param array<int, int> $source_ids   Sources ([] = all).
	 * @param array<int, int> $language_ids Languages ([] = all).
	 * @param int             $limit        Most rows.
	 * @param int             $after        Only ids above this one.
	 * @param string          $reason       Only this reason ('' = any); `!` before it: any other reason.
	 * @return list<array{id: int, reason: string, object_type: string, object_id: int, source_id: int}>|null Null when the read failed.
	 */
	public static function post_holds( array $source_ids, array $language_ids, int $limit, int $after = 0, string $reason = '' ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sources = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $source_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		$langs   = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $language_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		$sql     = 'SELECT id, reason, object_id, source_id FROM %i WHERE status = %s AND decided_at IS NULL AND object_type = %s AND id > %d';
		$values  = [ Schema::table( 'pending_changes' ), self::PENDING, 'post', max( 0, $after ) ];

		if ( [] !== $sources ) {
			$sql   .= ' AND source_id IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ')';
			$values = array_merge( $values, $sources );
		}

		if ( [] !== $langs ) {
			$sql   .= ' AND language_id IN (' . implode( ',', array_fill( 0, count( $langs ), '%d' ) ) . ')';
			$values = array_merge( $values, $langs );
		}

		if ( '' !== $reason ) {
			$sql     .= str_starts_with( $reason, '!' ) ? ' AND reason <> %s' : ' AND reason = %s';
			$values[] = ltrim( $reason, '!' );
		}

		$values[] = max( 1, $limit );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN lists are placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id LIMIT %d', $values ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			$out[] = [
				'id'          => Scalar::int( $row['id'] ?? 0 ),
				'reason'      => Scalar::str( $row['reason'] ?? '' ),
				'object_type' => 'post',
				'object_id'   => Scalar::int( $row['object_id'] ?? 0 ),
				'source_id'   => Scalar::int( $row['source_id'] ?? 0 ),
			];
		}

		return $out;
	}

	/**
	 * Translations of these posts marked Outdated without a held update: a bulk Keep has nothing to decide on them.
	 *
	 * @since 1.0.8.3
	 *
	 * @param array<int, int> $source_ids   Posts, any member of their groups.
	 * @param array<int, int> $language_ids Target languages.
	 * @return list<int>|null Post ids; null when the read failed.
	 */
	public static function flagged_without_hold( array $source_ids, array $language_ids ): ?array {
		global $wpdb;

		$sources = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $source_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
		$langs   = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $language_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( ! $wpdb instanceof \wpdb || [] === $sources || [] === $langs ) {
			return [];
		}

		$links = Schema::table( 'translation_links' );
		$sql   = 'SELECT DISTINCT t.object_id FROM %i s INNER JOIN %i t ON t.group_id = s.group_id AND t.type = %s AND t.status = %s'
			. ' LEFT JOIN %i p ON p.object_type = %s AND p.object_id = t.object_id AND p.status = %s AND p.decided_at IS NULL'
			. ' WHERE s.type = %s AND p.id IS NULL AND s.object_id IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ')'
			. ' AND t.language_id IN (' . implode( ',', array_fill( 0, count( $langs ), '%d' ) ) . ')';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN lists are placeholders only.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( [ $links, $links, 'post', 'needs_update', Schema::table( 'pending_changes' ), 'post', self::PENDING, 'post' ], $sources, $langs ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return '' !== $wpdb->last_error ? null : array_values( array_map( [ Scalar::class, 'int' ], $ids ) );
	}

	/**
	 * The newest pending string changes with payload, for the Strings review list.
	 *
	 * @param int                $limit           Most rows.
	 * @param array<int, string> $exclude_domains Domains left out.
	 * @return list<array{id: int, object_id: int, language_id: int, payload: array<mixed>, reason: string, created_at: string}>
	 */
	public static function strings( int $limit, array $exclude_domains = [] ): array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return [];
		}

		$exclude = array_values( array_filter( $exclude_domains, static fn ( string $d ): bool => '' !== $d ) );
		$table   = Schema::table( 'pending_changes' );
		$pending = self::PENDING;

		if ( [] === $exclude ) {
			$sql    = 'SELECT id, object_id, language_id, payload, reason, created_at FROM %i WHERE status = %s AND decided_at IS NULL AND object_type = %s ORDER BY id DESC LIMIT %d';
			$values = [ $table, $pending, 'string', max( 1, $limit ) ];
		} else {
			$sql    = 'SELECT p.id, p.object_id, p.language_id, p.payload, p.reason, p.created_at FROM %i p INNER JOIN %i s ON s.id = p.object_id'
				. ' WHERE p.status = %s AND p.decided_at IS NULL AND p.object_type = %s AND CAST(s.domain AS BINARY) NOT IN (' . implode( ',', array_fill( 0, count( $exclude ), 'CAST(%s AS BINARY)' ) ) . ') ORDER BY p.id DESC LIMIT %d';
			$values = array_merge( [ $table, Schema::table( 'strings' ), $pending, 'string' ], $exclude, [ max( 1, $limit ) ] );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The domain list is placeholders only.
		$prepared = $wpdb->prepare( $sql, $values );

		// The domain exclusion counts only when this SELECT ran: a cancelled one leaves another query's rows.
		$rows = [] === $exclude ? $wpdb->get_results( $prepared, ARRAY_A ) : Readback::select( $wpdb, is_string( $prepared ) ? $prepared : null );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		$out = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$payload = is_string( $row['payload'] ?? null ) && '' !== $row['payload'] ? json_decode( $row['payload'], true ) : null;

			$out[] = [
				'id'          => Scalar::int( $row['id'] ?? 0 ),
				'object_id'   => Scalar::int( $row['object_id'] ?? 0 ),
				'language_id' => Scalar::int( $row['language_id'] ?? 0 ),
				'payload'     => is_array( $payload ) ? $payload : [],
				'reason'      => Scalar::str( $row['reason'] ?? '' ),
				'created_at'  => Scalar::str( $row['created_at'] ?? '' ),
			];
		}

		return $out;
	}
}
