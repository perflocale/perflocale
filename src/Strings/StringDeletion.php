<?php
/**
 * The one way string rows are deleted.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\OptionRead;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes string rows in one transaction, under the caller's lock, by id AND hash and every predicate that made them
 * eligible, re-read in the transaction; a row that no longer matches is kept, any failed read deletes nothing.
 * Cold: loaded on the first delete (GC, scope sync, registration), never on a page view.
 */
final class StringDeletion {

	/**
	 * Delete the request's rows that still match it, with their translations and the string groups they leave empty.
	 *
	 * @param \wpdb               $db      Database.
	 * @param StringDeleteRequest $request Rows and proof.
	 * @return StringDeleteResult
	 */
	public static function delete( \wpdb $db, StringDeleteRequest $request ): StringDeleteResult {
		$hashes = [];
		$groups = [];

		foreach ( $request->rows as $row ) {
			$id = Scalar::int( $row['id'] );

			if ( $id > 0 && '' !== $row['original_hash'] ) {
				$hashes[ $id ] = $row['original_hash'];
				$groups[ $id ] = Scalar::int( $row['group_id'] );
			}
		}

		if ( [] === $hashes ) {
			return new StringDeleteResult( StringDeleteResult::DELETED );
		}

		$nested = null !== $request->nested_guard;
		$guard  = null;

		if ( ! $nested ) {
			$guard = ConnectionGuard::applies() ? new ConnectionGuard( 'string_tx' ) : null;

			if ( null !== $guard && ! $guard->begin() ) {
				$guard = null;

				if ( ConnectionGuard::reconnects() ) {
					return StringDeleteResult::refused( 'write_failed' );
				}
			}

			if ( false === self::run( $db, 'START TRANSACTION' ) ) {
				$guard?->end();

				return StringDeleteResult::refused( 'write_failed' );
			}
		}

		$condition = $nested ? (string) $request->nested_guard : ( null === $guard ? '' : $guard->condition() );
		$result    = self::delete_in_transaction( $db, $request, $hashes, $groups, '' === $condition ? '' : ' AND ' . $condition );

		if ( $nested ) {
			return $result;
		}

		$commit = $result->deleted() && $result->strings > 0;
		$done   = $commit && ( null === $guard || $guard->kept() ) && false !== self::run( $db, 'COMMIT' );

		// After the COMMIT too: one resent on a new connection committed nothing (the server rolled the unit back).
		$done = $done && ( null === $guard || $guard->kept() );

		$guard?->end();

		if ( ! $done ) {
			self::run( $db, 'ROLLBACK' );
		}

		return $commit && ! $done ? StringDeleteResult::refused( 'write_failed' ) : $result;
	}

	/**
	 * Why string rows may not be deleted on these tables, or null when they may: the four string tables and the options
	 * table (the anchor of the locking reads) must be InnoDB; SQLite is transactional. Read again on every call.
	 *
	 * Called inside the deleting transaction: the tables are opened first, so their metadata locks last until it ends and
	 * no ALTER ... ENGINE can complete between this read and the COMMIT.
	 *
	 * @param \wpdb $db Database.
	 * @return string|null The reason, or null.
	 */
	public static function engine_refusal( \wpdb $db ): ?string {
		if ( ! ConnectionGuard::applies() ) {
			return null;
		}

		$tables = [
			Schema::table( 'strings' ),
			Schema::table( 'string_translations' ),
			Schema::table( 'translation_groups' ),
			Schema::table( 'translation_links' ),
			$db->options,
		];
		$failed = __( 'Nothing was changed: the storage engine of the string tables could not be read. The next sync tries again.', 'perflocale' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared here; read through query() so a failure is not "none".
		$pin = $db->prepare( 'SELECT 1 FROM %i, %i, %i, %i, %i LIMIT 0', ...$tables );

		if ( ! is_string( $pin ) || '' === $pin || ! is_int( $db->query( $pin ) ) ) {
			return $failed;
		}

		$sql  = $db->prepare(
			"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_NAME IN (%s, %s, %s, %s, %s)",
			...$tables
		);
		$read = is_string( $sql ) && '' !== $sql ? $db->query( $sql ) : false;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_int( $read ) ) {
			return $failed;
		}

		// Compared without case: with lower_case_table_names the server answers a capitalised prefix in lower case.
		$innodb = array_flip( array_map( 'strtolower', Scalar::strings( $db->get_col() ) ) );

		foreach ( $tables as $table ) {
			if ( ! isset( $innodb[ strtolower( $table ) ] ) ) {
				return __( 'Nothing was changed: the string tables do not all use the InnoDB storage engine, so a removal could not be undone after a failure. Convert them to InnoDB.', 'perflocale' );
			}
		}

		return null;
	}

	/**
	 * Whether string rows may be deleted on these tables ({@see self::engine_refusal()}).
	 *
	 * @param \wpdb $db Database.
	 * @return bool
	 */
	public static function engine_ok( \wpdb $db ): bool {
		return null === self::engine_refusal( $db );
	}

	/**
	 * Steps 1 and 3-7 inside the open transaction; any refusal leaves the rollback to the caller.
	 *
	 * @param \wpdb               $db      Database.
	 * @param StringDeleteRequest $request Request.
	 * @param array<int, string>  $hashes  Id => original_hash as read.
	 * @param array<int, int>     $groups  Id => group_id as read.
	 * @param string              $guarded ' AND <marker>' or ''.
	 * @return StringDeleteResult
	 */
	private static function delete_in_transaction( \wpdb $db, StringDeleteRequest $request, array $hashes, array $groups, string $guarded ): StringDeleteResult {
		$engine = self::engine_refusal( $db );

		if ( null !== $engine ) {
			return StringDeleteResult::refused( 'engine', $engine );
		}

		$refusal = self::proof_refusal( $request, $guarded );

		if ( '' !== $refusal ) {
			return StringDeleteResult::refused( $refusal );
		}

		[ $predicates, $values ] = self::predicates( $request );

		$table = Schema::table( 'strings' );
		$ids   = array_keys( $hashes );
		$id_ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$lock  = ConnectionGuard::applies() ? ' FOR UPDATE' : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholder lists and fixed predicate texts only; $lock and $guarded are fixed texts.
		$path = null !== $request->sources ? ', file_path' : '';
		$read = self::run( $db, $db->prepare( "SELECT id, original_hash{$path} FROM %i WHERE id IN ({$id_ph}){$predicates}", $table, ...$ids, ...$values ), $lock );

		if ( false === $read ) {
			return StringDeleteResult::refused( 'rows_unreadable' );
		}

		// The rows that still match: same id, same hash, every predicate (refreshed, re-hashed or protected ones are kept).
		$still = [];

		$read_hashes = $db->get_col( null, 1 );
		$read_paths  = '' !== $path ? $db->get_col( null, 2 ) : [];

		foreach ( $db->get_col( null, 0 ) as $i => $read_id ) {
			$id = Scalar::int( $read_id );

			// The source again byte for byte: the SQL re-read may compare case-blind.
			if ( null !== $request->sources && ! self::from_source( Scalar::str( $read_paths[ $i ] ?? '' ), $request->sources, $request->excluded ) ) {
				continue;
			}

			if ( isset( $hashes[ $id ] ) && Scalar::str( $read_hashes[ $i ] ?? '' ) === $hashes[ $id ] ) {
				$still[ $id ] = $hashes[ $id ];
			}
		}

		ksort( $still );
		$kept = array_values( array_diff( $ids, array_keys( $still ) ) );

		if ( [] === $still ) {
			return new StringDeleteResult( StringDeleteResult::DELETED, kept: $kept );
		}

		$s_ids   = array_keys( $still );
		$s_ph    = implode( ',', array_fill( 0, count( $s_ids ), '%d' ) );
		$h_ph    = implode( ',', array_fill( 0, count( $s_ids ), '%s' ) );
		$strings = self::run( $db, $db->prepare( "DELETE FROM %i WHERE id IN ({$s_ph}) AND original_hash IN ({$h_ph}){$predicates}", $table, ...$s_ids, ...array_values( $still ), ...$values ), $guarded );

		// Every row read must go: a mismatch (or a resent statement matching nothing) is unknown, so nothing commits.
		if ( count( $s_ids ) !== $strings ) {
			return StringDeleteResult::refused( false === $strings ? 'write_failed' : 'rows_changed' );
		}

		$translations = self::run( $db, $db->prepare( "DELETE FROM %i WHERE string_id IN ({$s_ph})", Schema::table( 'string_translations' ), ...$s_ids ), $guarded );

		if ( false !== $translations && $request->object_links && false === self::run( $db, $db->prepare( "DELETE FROM %i WHERE type = 'string' AND object_id IN ({$s_ph})", Schema::table( 'translation_links' ), ...$s_ids ), $guarded ) ) {
			$translations = false;
		}

		$emptied = 0;
		$g_ids        = array_values( array_unique( array_filter( array_map( static fn( int $id ): int => $groups[ $id ] ?? 0, $s_ids ) ) ) );

		if ( false !== $translations && [] !== $g_ids ) {
			$g_ph = implode( ',', array_fill( 0, count( $g_ids ), '%d' ) );

			// One table per DELETE: the SQLite integration's 2.2.x legacy driver rejects `DELETE g FROM` and a JOIN.
			$links = self::run(
				$db,
				$db->prepare(
					"DELETE FROM %i
					 WHERE group_id IN ({$g_ph})
					   AND group_id IN ( SELECT id FROM %i WHERE type = 'string' )
					   AND group_id NOT IN ( SELECT group_id FROM %i )",
					Schema::table( 'translation_links' ),
					...array_merge( $g_ids, [ Schema::table( 'translation_groups' ), $table ] )
				),
				$guarded
			);

			$emptied = false === $links ? false : self::run(
				$db,
				$db->prepare(
					"DELETE FROM %i
					 WHERE type = 'string' AND id IN ({$g_ph})
					   AND id NOT IN ( SELECT group_id FROM %i )
					   AND id NOT IN ( SELECT group_id FROM %i )",
					Schema::table( 'translation_groups' ),
					...array_merge( $g_ids, [ $table, Schema::table( 'translation_links' ) ] )
				),
				$guarded
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false === $translations || false === $emptied ) {
			return StringDeleteResult::refused( 'write_failed' );
		}

		// Again before COMMIT: a writer the DELETEs waited for may have committed meanwhile (on SQLite this closes the window).
		$refusal = self::proof_refusal( $request, $guarded );

		if ( '' !== $refusal ) {
			return StringDeleteResult::refused( $refusal );
		}

		return new StringDeleteResult( StringDeleteResult::DELETED, $strings, $translations, $emptied, $kept );
	}

	/**
	 * The lock row, the protected list and the caller checks, re-read in the transaction; '' when all hold.
	 *
	 * @param StringDeleteRequest $request Request.
	 * @param string              $guarded ' AND <marker>' or '', passed to each check for its own writes.
	 * @return string Refusal code, or ''.
	 */
	private static function proof_refusal( StringDeleteRequest $request, string $guarded ): string {
		if ( null !== $request->lock ) {
			$owner = OptionRead::of( $request->lock[0], true );

			if ( $owner->failed || $owner->bytes !== $request->lock[1] ) {
				return 'lock_lost';
			}
		}

		if ( null !== $request->protection ) {
			$list = OptionRead::of( Domains::PROTECTED_OPTION, true );

			if ( $list->failed ) {
				return 'list_unreadable';
			}

			if ( $list->bytes !== $request->protection['bytes'] ) {
				return 'list_changed';
			}

			$stored = Domains::decode_protected( $list );

			if ( null === $stored || [] !== array_diff( Domains::GC_PROTECTED, $stored ) || [] !== array_diff( $stored, $request->protection['domains'] ) ) {
				return 'list_unreadable';
			}
		}

		foreach ( $request->checks as $check ) {
			$held = $check( $guarded );

			if ( null === $held ) {
				return 'check_unreadable';
			}

			if ( true !== $held ) {
				return 'check_failed';
			}
		}

		return '';
	}

	/**
	 * Rows whose file_path is a PHP file in one of the sources a complete scan read (stored paths: a file or a folder),
	 * outside the folders it skipped. Rows without a path (PO import, registrations) or of a type the scanner does not
	 * read never match: no scan can prove them gone. SQL may compare case-blind and its skipped-folder test spans the
	 * whole path (keeps more), so callers also check from_source().
	 *
	 * @param array<int, string>      $sources  Stored paths of the scanned targets; none matches nothing.
	 * @param array<int, string>|null $excluded Folders the scan skipped (StringScanner::exclusion_list()); null matches nothing.
	 * @return array{0: literal-string, 1: list<int|string>}
	 */
	public static function source_predicate( array $sources, ?array $excluded ): array {
		$sources = array_values( array_filter( $sources, static fn( string $s ): bool => '' !== $s ) );

		if ( [] === $sources || null === $excluded ) {
			return [ ' AND 1 = 0', [] ];
		}

		$sql    = ' AND LOWER( SUBSTR( file_path, -4 ) ) = %s AND ( file_path IN (' . implode( ',', array_fill( 0, count( $sources ), '%s' ) ) . ')';
		$values = array_merge( [ '.php' ], $sources );

		foreach ( $sources as $source ) {
			$prefix   = rtrim( $source, '/' ) . '/';
			$sql     .= ' OR SUBSTR( file_path, 1, %d ) = %s';
			$values[] = mb_strlen( $prefix, 'UTF-8' );
			$values[] = $prefix;
		}

		$sql .= ' )';

		foreach ( $excluded as $part ) {
			$part = trim( $part, '/' );

			if ( '' !== $part ) {
				// LIKE wildcards in a folder name only widen what is kept.
				$sql     .= ' AND file_path NOT LIKE %s';
				$values[] = '%/' . $part . '/%';
			}
		}

		return [ $sql, $values ];
	}

	/**
	 * Whether a stored file_path lies in one of the sources, compared byte for byte, and not in a folder the scan skipped
	 * below that source (the scanner's own pattern; the type is source_predicate()'s).
	 *
	 * @param string                  $path     Stored file_path.
	 * @param array<int, string>      $sources  Stored paths of the scanned targets.
	 * @param array<int, string>|null $excluded Folders the scan skipped; null matches nothing.
	 * @return bool
	 */
	public static function from_source( string $path, array $sources, ?array $excluded ): bool {
		if ( null === $excluded ) {
			return false;
		}

		$pattern = StringScanner::exclusion_pattern( $excluded );

		foreach ( $sources as $source ) {
			if ( '' === $source ) {
				continue;
			}

			if ( $path === $source ) {
				return true;
			}

			$prefix = rtrim( $source, '/' ) . '/';

			if ( str_starts_with( $path, $prefix ) ) {
				return '' === $pattern || 0 === preg_match( $pattern, '/' . substr( $path, strlen( $prefix ) ) );
			}
		}

		return false;
	}

	/**
	 * The request's eligibility predicates: a placeholder fragment (' AND ...') and its values, in order.
	 *
	 * @param StringDeleteRequest $request Request.
	 * @return array{0: literal-string, 1: list<int|string>}
	 */
	private static function predicates( StringDeleteRequest $request ): array {
		$sql    = '';
		$values = [];

		if ( null !== $request->unseen_days ) {
			$sql     .= ' AND last_seen_at < DATE_SUB( NOW(), INTERVAL %d DAY )';
			$values[] = $request->unseen_days;
		}

		if ( null !== $request->seen_by ) {
			$sql     .= ' AND last_seen_at <= %s';
			$values[] = $request->seen_by;
		}

		$domains = null === $request->protection ? [] : $request->protection['domains'];

		if ( [] !== $domains ) {
			$placeholders = implode( ',', array_fill( 0, count( $domains ), '%s' ) );
			$sql         .= " AND domain NOT IN ({$placeholders})";
			$values       = array_merge( $values, $domains );
		}

		if ( [] !== $request->manual_contexts ) {
			$placeholders = implode( ',', array_fill( 0, count( $request->manual_contexts ), '%s' ) );
			$sql         .= " AND context NOT IN ({$placeholders})";
			$values       = array_merge( $values, $request->manual_contexts );
		}

		if ( null !== $request->sources ) {
			[ $source_sql, $source_values ] = self::source_predicate( $request->sources, $request->excluded );

			$sql   .= $source_sql;
			$values = array_merge( $values, $source_values );
		}

		if ( $request->untranslated ) {
			$sql     .= ' AND id NOT IN ( SELECT string_id FROM %i )';
			$values[] = Schema::table( 'string_translations' );
		}

		if ( $request->unlinked ) {
			$sql     .= ' AND group_id NOT IN ( SELECT group_id FROM %i )';
			$values[] = Schema::table( 'translation_links' );
		}

		return [ $sql, $values ];
	}

	/**
	 * Run a prepared statement with a fixed suffix; one prepare() could not build is a failed query.
	 *
	 * @param \wpdb       $db     Database.
	 * @param string|null $sql    The prepare() result.
	 * @param string      $suffix ' FOR UPDATE', the marker condition or ''.
	 * @return int|false Rows affected or read, or false.
	 */
	private static function run( \wpdb $db, ?string $sql, string $suffix = '' ): int|false {
		if ( ! is_string( $sql ) || '' === $sql ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() result; $suffix a fixed text.
		$result = $db->query( $sql . $suffix );

		// A transaction statement may answer true (the SQLite integration's drivers): it ran, no rows.
		return is_int( $result ) ? $result : ( true === $result ? 0 : false );
	}
}
