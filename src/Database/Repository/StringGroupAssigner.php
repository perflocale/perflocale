<?php
/**
 * A new string group for one string.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Write-path half of {@see TranslationGroupRepository::assign_new_string_group()}, loaded on first use (the repository
 * loads on every page).
 *
 * @internal
 */
final class StringGroupAssigner {

	/**
	 * INSERT a string group (mint()), then point the string at it.
	 *
	 * @param \wpdb                $wpdb           Database.
	 * @param int                  $string_id      Row in the `strings` table.
	 * @param bool                 $in_transaction Inside the caller's transaction: nothing follows a failed statement, no reclaim.
	 * @param ConnectionGuard|null $guard          The caller's open unit: every write carries its marker.
	 * @param int|null             $from           The group the caller read: the string moves only while it names it.
	 * @return int The new group id, or 0 when the string could not be moved.
	 */
	public static function assign( \wpdb $wpdb, int $string_id, bool $in_transaction, ?ConnectionGuard $guard = null, ?int $from = null ): int {
		$cond = null === $guard ? '' : $guard->condition();

		if ( $string_id <= 0 ) {
			return 0;
		}

		$group_id = self::mint( $wpdb, $in_transaction, $guard );

		if ( $group_id <= 0 ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Self-heal write, keyed on the primary key; the guard's condition is built by the guard.
		$where   = null === $from ? [ 'id' => $string_id ] : [
			'id'       => $string_id,
			'group_id' => $from,
		];
		$updated = '' === $cond
			? $wpdb->update( Schema::table( 'strings' ), [ 'group_id' => $group_id ], $where, [ '%d' ], array_fill( 0, count( $where ), '%d' ) )
			: $wpdb->query( $wpdb->prepare( 'UPDATE %i SET group_id = %d WHERE id = %d', Schema::table( 'strings' ), $group_id, $string_id ) . ( null === $from ? '' : (string) $wpdb->prepare( ' AND group_id = %d', $from ) ) . ' AND ' . $cond );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_int( $updated ) || $updated < 1 ) {
			if ( ! ( false === $updated && $in_transaction ) ) {
				self::delete_group( $wpdb, $group_id, $cond );
			}

			return 0;
		}

		TranslationGroupRepository::remember_string_group( $group_id );

		return $group_id;
	}

	/**
	 * INSERT a string group under an id no string and no link names yet (theirs would serve or replace this string's):
	 * else the group goes above every group id, `strings.group_id` and link group id.
	 *
	 * @param \wpdb                $wpdb           Database.
	 * @param bool                 $in_transaction Inside the caller's transaction: nothing follows a failed statement, no reclaim.
	 * @param ConnectionGuard|null $guard          The caller's open unit: every write carries its marker.
	 * @return int The new group id, or 0.
	 */
	public static function mint( \wpdb $wpdb, bool $in_transaction, ?ConnectionGuard $guard = null ): int {
		$groups = Schema::table( 'translation_groups' );
		$cond   = null === $guard ? '' : $guard->condition();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Self-heal write; there is no cache to consult.
		$inserted = null === $guard ? $wpdb->insert( $groups, [ 'type' => ObjectType::String->value ], [ '%s' ] ) : $guard->insert( $groups, [ 'type' => ObjectType::String->value ], [ '%s' ] );

		// insert_id only after a confirmed INSERT: on a failed one it can still hold a prior row's id.
		$group_id = $inserted ? (int) $wpdb->insert_id : 0;

		if ( $group_id <= 0 ) {
			return 0;
		}

		if ( ! self::unclaimed( $wpdb, $group_id, $cond, $guard ) ) {
			// Inside a transaction nothing follows a failed statement.
			if ( $group_id > 0 && ! $in_transaction ) {
				self::delete_group( $wpdb, $group_id, $cond );
			}

			return 0;
		}

		return $group_id;
	}

	/**
	 * Point a string at a group just minted for it, only while it still names the group its caller read. When another
	 * writer repaired it first, the minted group goes while no link uses it and the winner's string group is returned.
	 *
	 * @param \wpdb $wpdb      Database.
	 * @param int   $string_id Row in the `strings` table.
	 * @param int   $from      The group the caller read.
	 * @param int   $to        The minted group; set to the id it moved to when a string names it, or 0 when that failed.
	 * @return int $to, the winner's string group, or 0 (failed, or the string holds no string group now).
	 */
	public static function repoint( \wpdb $wpdb, int $string_id, int $from, int &$to ): int {
		$strings = Schema::table( 'strings' );
		$groups  = Schema::table( 'translation_groups' );

		if ( ! self::unclaimed( $wpdb, $to, '', null ) ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Self-heal writes keyed on the primary key; identifiers bound with %i.
		$updated = $wpdb->update(
			$strings,
			[ 'group_id' => $to ],
			[
				'id'       => $string_id,
				'group_id' => $from,
			],
			[ '%d' ],
			[ '%d', '%d' ]
		);

		if ( is_int( $updated ) && $updated > 0 ) {
			return $to;
		}

		if ( false === $updated ) {
			return 0;
		}

		$sql = $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND NOT EXISTS ( SELECT 1 FROM %i WHERE group_id = %d )', $groups, $to, Schema::table( 'translation_links' ), $to );
		$wpdb->query( (string) $sql );

		$now = $wpdb->get_row( $wpdb->prepare( 'SELECT s.group_id, g.type FROM %i s LEFT JOIN %i g ON g.id = s.group_id WHERE s.id = %d', $strings, $groups, $string_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $now ) && ObjectType::String->value === ( $now['type'] ?? null ) && Scalar::int( $now['group_id'] ) !== $to ? Scalar::int( $now['group_id'] ) : 0;
	}

	/**
	 * Keep a minted group only while no string and no link names its id; else move it above every group id,
	 * `strings.group_id` and link group id. A read that did not run grants nothing.
	 *
	 * @param \wpdb                $wpdb     Database.
	 * @param int                  $group_id The minted group; set to its new id, or 0 when nothing is left to reclaim.
	 * @param string               $cond     The guard's condition, or ''.
	 * @param ConnectionGuard|null $guard    The caller's open unit.
	 * @return bool False when a statement failed or a read did not run.
	 */
	private static function unclaimed( \wpdb $wpdb, int &$group_id, string $cond, ?ConnectionGuard $guard ): bool {
		$groups  = Schema::table( 'translation_groups' );
		$strings = Schema::table( 'strings' );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Self-heal reads on the primary key and the group_id index; identifiers are bound with %i.
		$links   = Schema::table( 'translation_links' );
		$claimed = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d LIMIT 1', $strings, $group_id ) );
		$claimed = [] === $claimed ? \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT id FROM %i WHERE group_id = %d LIMIT 1', $links, $group_id ) ) : $claimed;

		if ( null === $claimed ) {
			return false;
		}

		if ( [] === $claimed ) {
			return true;
		}

		if ( false === self::delete_group( $wpdb, $group_id, $cond ) ) {
			$group_id = 0;

			return false;
		}

		$max_group = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT MAX(id) FROM %i', $groups ) );
		$max_named = null === $max_group ? null : \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT MAX(group_id) FROM %i', $strings ) );
		$max_link  = null === $max_named ? null : \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT MAX(group_id) FROM %i', $links ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( null === $max_group || null === $max_named || null === $max_link ) {
			$group_id = 0;

			return false;
		}

		$row = [
			'id'   => 1 + max( Scalar::int( array_values( $max_group[0] ?? [] )[0] ?? 0 ), Scalar::int( array_values( $max_named[0] ?? [] )[0] ?? 0 ), Scalar::int( array_values( $max_link[0] ?? [] )[0] ?? 0 ) ),
			'type' => ObjectType::String->value,
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Self-heal write by primary key.
		$group_id = ( null === $guard ? $wpdb->insert( $groups, $row, [ '%d', '%s' ] ) : $guard->insert( $groups, $row, [ '%d', '%s' ] ) ) ? $row['id'] : 0;

		return $group_id > 0;
	}

	/**
	 * Delete the group this method created, by primary key; with $cond, only on the unit's connection.
	 *
	 * @param \wpdb  $wpdb     Database.
	 * @param int    $group_id Group.
	 * @param string $cond     The guard's condition, or ''.
	 * @return int|bool Rows deleted; false on a database error.
	 */
	private static function delete_group( \wpdb $wpdb, int $group_id, string $cond ): int|bool {
		$groups = Schema::table( 'translation_groups' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reclaiming the group this method just created, by primary key; the guard's condition is built by the guard.
		return '' === $cond
			? $wpdb->delete( $groups, [ 'id' => $group_id ], [ '%d' ] )
			: $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $groups, $group_id ) . ' AND ' . $cond );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}
}
