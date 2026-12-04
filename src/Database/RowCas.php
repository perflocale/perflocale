<?php
/**
 * Guarded writes on resync_state and pending_changes rows.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One guarded write on one row: the owner's lock renewed, then ONE statement that lands only while every column it
 * sets still holds the observed bytes and the lock row still holds the renewed value; anything but "exactly one row by
 * this statement" is decided by one read-back (a failed read is `unknown`, never a grant).
 *
 * @phpstan-import-type Fp from CasSeen
 * @since 1.0.8.1
 */
final class RowCas {

	/** Long values up to this many (server-counted) units are guarded by their full HEX(), longer ones by LENGTH + MD5. */
	public const HEX_MAX = 4096;

	/**
	 * Statements per kind since the last reset (query budgets).
	 *
	 * @var array<string, int>
	 */
	private static array $counts = [];

	/**
	 * Refusal reasons already logged in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $noted = [];

	/**
	 * Verified read of one row with every column's fingerprint.
	 *
	 * @param CasTable                  $table Table.
	 * @param array<string, int|string> $key   Value per key column.
	 * @param list<string>|null         $raw   Columns whose values the caller decodes; null: all.
	 * @return CasSeen|null|false Null: no row; false: not read (busy).
	 */
	public static function observe( CasTable $table, array $key, ?array $raw = null ): CasSeen|null|false {
		self::count( 'observe' );
		$read = self::read( $table, $key, $raw, null );

		return is_array( $read ) ? $read[0] : $read;
	}

	/**
	 * UPDATE the given columns while each holds its observed bytes and the owner holds its lock.
	 *
	 * @param CasTable             $table Table.
	 * @param CasOwner             $owner Lock renewed right before the statement.
	 * @param CasSeen              $seen  The row as observed (or as this request's last write left it).
	 * @param array<string, mixed> $set   New value per column.
	 * @return CasResult
	 */
	public static function update( CasTable $table, CasOwner $owner, CasSeen $seen, array $set ): CasResult {
		$after = self::plan( $table, $set, $seen );

		if ( is_string( $after ) ) {
			return self::refused( $after );
		}

		$moves = array_filter( $after, static fn ( ?array $fp, string $column ): bool => null === $fp || $fp !== $seen->fp[ $column ], ARRAY_FILTER_USE_BOTH );

		// A statement that changes no byte-stable column would count as matched-but-unchanged (FOUND_ROWS, SQLite).
		if ( [] === array_filter( $moves ) ) {
			if ( [] !== $moves ) {
				return self::refused( 'no byte-stable change' );
			}

			// Nothing to send: the renew proves this owner's lease still stands over the Seen.
			return $owner->renew() ? new CasResult( CasResult::DONE, 'noop', $seen ) : new CasResult( CasResult::NOT_OWNER );
		}

		$key = self::where( $table, $seen->key );

		if ( null === $key ) {
			return self::refused( 'a key column the table does not have' );
		}

		$db = self::db();

		if ( null === $db || ! $owner->renew() ) {
			return new CasResult( CasResult::NOT_OWNER );
		}

		[ $where, $args ] = $key;
		$sets             = [];
		$vals             = [];

		foreach ( array_keys( $after ) as $column ) {
			[ $sql, $arg ] = self::value( $table, $column, $set[ $column ] );
			$sets[]        = $column . ' = ' . $sql;
			$vals          = array_merge( $vals, $arg );
		}

		[ $guard, $gargs ] = self::guard( $table, $seen, array_keys( $after ) );
		[ $lock, $largs ]  = self::lock_guard( $db, $owner );
		$sql               = self::prepare( $db, 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE ' . $where . $guard . $lock, array_merge( [ $table->table() ], $vals, $args, $gargs, $largs ) );

		$sent = self::send( $db, $sql );

		if ( 'landed' === $sent ) {
			return new CasResult( CasResult::DONE, 'statement', new CasSeen( $seen->key, array_merge( $seen->fp, $after ), array_merge( $seen->row, $set ) ) );
		}

		return self::settle( $table, $seen->key, $after, $owner, 'update', $sent, $seen );
	}

	/**
	 * DELETE the row while every column holds its observed bytes (positive proof) and the owner holds its lock.
	 *
	 * @param CasTable $table Table.
	 * @param CasOwner $owner Lock renewed right before the statement.
	 * @param CasSeen  $seen  The row as observed.
	 * @return CasResult
	 */
	public static function delete( CasTable $table, CasOwner $owner, CasSeen $seen ): CasResult {
		$columns = array_values( array_diff( array_keys( $table->columns ), $table->key ) );

		foreach ( $columns as $column ) {
			if ( ! $seen->knows( $column ) ) {
				return self::refused( 'delete without the fingerprint of ' . $column );
			}
		}

		if ( self::in_transaction() ) {
			return self::refused( 'inside a transaction' );
		}

		$key = self::where( $table, $seen->key );

		if ( null === $key ) {
			return self::refused( 'a key column the table does not have' );
		}

		$db = self::db();

		if ( null === $db || [] === $seen->key || ! $owner->renew() ) {
			return new CasResult( CasResult::NOT_OWNER );
		}

		[ $where, $args ]  = $key;
		[ $guard, $gargs ] = self::guard( $table, $seen, $columns );
		[ $lock, $largs ]  = self::lock_guard( $db, $owner );
		$sql               = self::prepare( $db, 'DELETE FROM %i WHERE ' . $where . $guard . $lock, array_merge( [ $table->table() ], $args, $gargs, $largs ) );

		$sent = self::send( $db, $sql );

		return 'landed' === $sent ? new CasResult( CasResult::DONE, 'statement' ) : self::settle( $table, $seen->key, [], $owner, 'delete', $sent, $seen );
	}

	/**
	 * INSERT a row the caller observed absent; the table's unique key decides a race or a resend.
	 *
	 * @param CasTable             $table Table with a unique key other than `id`.
	 * @param CasOwner             $owner Lock renewed right before the statement.
	 * @param array<string, mixed> $row   Every column but `id`.
	 * @return CasResult `missed`: no row after the statement.
	 */
	public static function insert( CasTable $table, CasOwner $owner, array $row ): CasResult {
		if ( [ 'id' ] === $table->key ) {
			return self::refused( 'insert into a table without a unique key' );
		}

		$missing = array_diff( array_keys( $table->columns ), [ 'id' ], array_keys( $row ) );

		if ( [] !== $missing || isset( $row['id'] ) ) {
			return self::refused( 'insert without ' . implode( ', ', $missing ) );
		}

		$names = self::names( $table, array_keys( $row ) );

		if ( null === $names ) {
			return self::refused( 'insert of a column the table does not have' );
		}

		$key  = [];
		$kfps = [];

		// A key must fit its column and be byte-stable: the read-back finds the row by it.
		foreach ( $table->key as $column ) {
			$value = $row[ $column ];
			$fp    = self::after_fp( $table->columns[ $column ], $value );

			if ( ! is_array( $fp ) || ! ( is_int( $value ) || is_string( $value ) ) ) {
				return self::refused( 'key ' . $column . ' does not fit the column' );
			}

			$key[ $column ]  = $value;
			$kfps[ $column ] = $fp;
		}

		$after = self::plan( $table, array_diff_key( $row, array_flip( $table->key ) ), null );

		if ( is_string( $after ) ) {
			return self::refused( $after );
		}

		$db = self::db();

		if ( null === $db || ! $owner->renew() ) {
			return new CasResult( CasResult::NOT_OWNER );
		}

		$vals = [];
		$args = [];

		// Each value named after its column (the AST driver fails some unnamed literal lists), without AS: the 2.2.x
		// translator binds no string literal after an AS.
		foreach ( $names as $column ) {
			[ $sql, $arg ] = self::value( $table, $column, $row[ $column ] );
			$vals[]        = $sql . ' ' . $column;
			$args          = array_merge( $args, $arg );
		}

		// One row from the lock row itself (unique option_name): the guard without FROM DUAL, the same text on every engine.
		$guard = $owner->guard_row() ?? [ '', '' ];
		$sql   = self::prepare( $db, 'INSERT INTO %i (' . implode( ', ', $names ) . ') SELECT ' . implode( ', ', $vals ) . ' FROM %i WHERE option_name = %s AND option_value = %s', array_merge( [ $table->table() ], $args, [ $db->options, $guard[0], $guard[1] ] ) );

		$sent = self::send( $db, $sql );

		if ( 'landed' === $sent && $db->insert_id > 0 ) {
			$fp = $after + $kfps + [ 'id' => [ 'int', (int) $db->insert_id ] ];

			return new CasResult( CasResult::DONE, 'statement', new CasSeen( $key, $fp, $row + [ 'id' => (int) $db->insert_id ] ) );
		}

		return self::settle( $table, $key, $after, $owner, 'insert', $sent );
	}

	/**
	 * Statements per kind since the last reset (observe, renew, cas, readback).
	 *
	 * @param bool $reset Whether to start counting again.
	 * @return array<string, int>
	 */
	public static function counts( bool $reset = false ): array {
		$counts = self::$counts;

		if ( $reset ) {
			self::$counts = [];
		}

		return $counts;
	}

	/**
	 * Count one statement of a kind.
	 *
	 * @param string $kind Kind.
	 * @return void
	 */
	public static function count( string $kind ): void {
		self::$counts[ $kind ] = ( self::$counts[ $kind ] ?? 0 ) + 1;
	}

	/**
	 * After-image fingerprints of the columns a write sets, checked against the spec and the Seen.
	 *
	 * @param CasTable             $table Table.
	 * @param array<string, mixed> $set   Value per column.
	 * @param CasSeen|null         $seen  Null for an insert.
	 * @return array<string, array<int, int|string>|null>|string Fingerprint per column (null: not byte-stable), or why refused.
	 * @phpstan-return array<literal-string, Fp|null>|string
	 */
	private static function plan( CasTable $table, array $set, ?CasSeen $seen ): array|string {
		if ( self::in_transaction() ) {
			return 'inside a transaction';
		}

		if ( [] === $set ) {
			return 'nothing to set';
		}

		$after = [];

		foreach ( $set as $column => $value ) {
			$name = $table->column( $column );

			if ( null === $name || ( null !== $seen && $table->fixed( $name ) ) ) {
				return 'column ' . $column . ' cannot be set';
			}

			if ( null !== $seen && ! $seen->knows( $name ) ) {
				return 'no observed fingerprint for ' . $name;
			}

			$fp = self::after_fp( $table->columns[ $name ], $value );

			if ( false === $fp ) {
				return 'value of ' . $name . ' does not fit the column';
			}

			$after[ $name ] = $fp;
		}

		return [] === array_filter( $after ) ? 'no byte-stable column' : $after;
	}

	/**
	 * The fingerprint the server will read for a value this request writes, when PHP can know it.
	 *
	 * @param array{0: string, 1: bool, 2: int, 3: bool} $spec  Column spec.
	 * @param mixed                                      $value Value.
	 * @return array<int, int|string>|null|false Null: not byte-stable (unknown); false: does not fit the column.
	 * @phpstan-return Fp|null|false
	 */
	private static function after_fp( array $spec, mixed $value ): array|null|false {
		[ $kind, $nullable, $width, $char ] = $spec;

		if ( null === $value ) {
			return $nullable ? [ 'null' ] : false;
		}

		if ( CasTable::INT === $kind ) {
			return is_int( $value ) && $value >= 0 ? [ 'int', $value ] : false;
		}

		if ( ! is_string( $value ) || ( CasTable::SHORT === $kind && strlen( $value ) > $width ) ) {
			return false;
		}

		// ASCII bytes are the same in latin1, utf8mb3 and utf8mb4, and LENGTH() counts them alike on every engine.
		$stable = 1 === preg_match( '/^[\x20-\x7E]*$/D', $value ) && ! ( $char && str_ends_with( $value, ' ' ) );

		if ( CasTable::DATE === $kind ) {
			$stable = 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value );
		}

		if ( ! $stable ) {
			return null;
		}

		return CasTable::LONG === $kind && strlen( $value ) > self::HEX_MAX ? [ 'md5', strlen( $value ), md5( $value ) ] : [ 'hex', strtoupper( bin2hex( $value ) ) ];
	}

	/**
	 * Read one row with its fingerprints (and the lock row's value when an owner is given).
	 *
	 * @param CasTable                  $table Table.
	 * @param array<string, int|string> $key   Value per key column.
	 * @param list<string>|null         $raw   Columns to fetch as values; null: all.
	 * @param CasOwner|null             $owner Owner whose lock value to read along.
	 * @return array{0: CasSeen, 1: string|null}|null|false Null: no row; false: not read.
	 */
	private static function read( CasTable $table, array $key, ?array $raw, ?CasOwner $owner ): array|null|false {
		$db    = self::db();
		$key_w = self::where( $table, $key );
		$fetch = null === $raw ? [] : self::names( $table, $raw );

		if ( null === $db || array_keys( $key ) !== $table->key || null === $key_w || null === $fetch ) {
			return false;
		}

		// HyperDB / LudicrousDB: a replica could read a landed write back as another.
		if ( method_exists( $db, 'send_reads_to_masters' ) ) {
			$db->send_reads_to_masters();
		}

		$cols = null === $raw ? [ '*' ] : array_values( array_unique( array_merge( $table->key, $fetch ) ) );
		$args = [];

		foreach ( $table->columns as $column => [ $kind, $nullable ] ) {
			$cols[] = match ( $kind ) {
				CasTable::INT  => $column . ' AS i_' . $column,
				CasTable::LONG => 'CASE WHEN LENGTH( ' . $column . ' ) <= ' . self::HEX_MAX . ' THEN HEX( ' . $column . ' ) END AS h_' . $column . ', LENGTH( ' . $column . ' ) AS l_' . $column . ', MD5( ' . self::md5_arg( $column, $nullable ) . ' ) AS m_' . $column,
				default        => 'HEX( ' . $column . ' ) AS h_' . $column,
			};

			if ( $nullable ) {
				$cols[] = $column . ' IS NULL AS n_' . $column;
			}
		}

		$name = $owner?->guard_row()[0] ?? null;

		if ( null !== $name ) {
			$cols[] = '( SELECT option_value FROM %i WHERE option_name = %s ) AS cas_lock';
			$args   = [ $db->options, $name ];
		}

		[ $where, $wargs ] = $key_w;
		$rows              = Readback::select( $db, self::prepare( $db, 'SELECT ' . implode( ', ', $cols ) . ' FROM %i WHERE ' . $where . ' LIMIT 2', array_merge( $args, [ $table->table() ], $wargs ) ) );

		if ( null === $rows || count( $rows ) > 1 ) {
			return false;
		}

		if ( [] === $rows ) {
			return null;
		}

		$got = $rows[0];
		$fp  = [];

		foreach ( $table->columns as $column => [ $kind, $nullable ] ) {
			$one = self::read_fp( $kind, $nullable, $got, $column );

			if ( null === $one ) {
				return false;
			}

			$fp[ $column ] = $one;
		}

		$values = array_filter( $got, static fn ( string $col ): bool => isset( $table->columns[ $col ] ), ARRAY_FILTER_USE_KEY );
		$lock   = isset( $got['cas_lock'] ) && is_string( $got['cas_lock'] ) ? $got['cas_lock'] : null;

		return [ new CasSeen( $key, $fp, $values ), $lock ];
	}

	/**
	 * One column's fingerprint from the read; null when the read is not well formed (counts as not read).
	 *
	 * @param string               $kind     Column kind.
	 * @param bool                 $nullable Whether NULL is allowed.
	 * @param array<string, mixed> $got      The row read.
	 * @param string               $column   Column.
	 * @return array<int, int|string>|null
	 * @phpstan-return Fp|null
	 */
	private static function read_fp( string $kind, bool $nullable, array $got, string $column ): ?array {
		// SQLite hex(NULL) is '' and its md5(NULL) md5(''): NULL is read only by IS NULL.
		if ( $nullable && in_array( $got[ 'n_' . $column ] ?? null, [ 1, '1' ], true ) ) {
			return [ 'null' ];
		}

		if ( CasTable::INT === $kind ) {
			$int = $got[ 'i_' . $column ] ?? null;

			return is_int( $int ) || ( is_string( $int ) && Helper::is_ascii_digits( $int ) ) ? [ 'int', (int) $int ] : null;
		}

		$hex = $got[ 'h_' . $column ] ?? null;

		if ( is_string( $hex ) && 1 === preg_match( '/^(?:[0-9A-Fa-f]{2})*$/D', $hex ) ) {
			return [ 'hex', strtoupper( $hex ) ];
		}

		$len = $got[ 'l_' . $column ] ?? null;
		$md5 = $got[ 'm_' . $column ] ?? null;

		if ( CasTable::LONG === $kind && null === $hex && ( is_int( $len ) || ( is_string( $len ) && Helper::is_ascii_digits( $len ) ) ) && is_string( $md5 ) && 1 === preg_match( '/^[0-9a-fA-F]{32}$/D', $md5 ) && (int) $len > self::HEX_MAX ) {
			return [ 'md5', (int) $len, strtolower( $md5 ) ];
		}

		return null;
	}

	/**
	 * The key predicate; null when a key column is not the table's.
	 *
	 * @param CasTable                  $table Table.
	 * @param array<string, int|string> $key   Value per key column.
	 * @return array{0: literal-string, 1: list<int|string>}|null
	 */
	private static function where( CasTable $table, array $key ): ?array {
		$parts = [];

		foreach ( array_keys( $key ) as $column ) {
			$name = $table->column( $column );

			if ( null === $name ) {
				return null;
			}

			$parts[] = $name . ( CasTable::INT === $table->columns[ $name ][0] ? ' = %d' : ' = %s' );
		}

		return [ implode( ' AND ', $parts ), array_values( $key ) ];
	}

	/**
	 * CasTable's own names of the caller's columns, in the caller's order; null when one is not the table's.
	 *
	 * @param CasTable          $table   Table.
	 * @param array<int|string> $columns Columns.
	 * @return list<literal-string>|null
	 */
	private static function names( CasTable $table, array $columns ): ?array {
		$names = [];

		foreach ( $columns as $column ) {
			$name = $table->column( $column );

			if ( null === $name ) {
				return null;
			}

			$names[] = $name;
		}

		return $names;
	}

	/**
	 * The byte guard of the given columns: each must still hold its observed fingerprint.
	 *
	 * @param CasTable             $table   Table.
	 * @param CasSeen              $seen    Observed row (every column given is known).
	 * @param list<literal-string> $columns Columns.
	 * @return array{0: literal-string, 1: list<int|string>}
	 */
	private static function guard( CasTable $table, CasSeen $seen, array $columns ): array {
		$sql  = '';
		$args = [];

		foreach ( $columns as $column ) {
			$fp  = $seen->fp[ $column ] ?? [ 'null' ];
			$not = $table->columns[ $column ][1] ? ' AND ' . $column . ' IS NOT NULL' : '';

			if ( 'null' === $fp[0] ) {
				$sql .= ' AND ' . $column . ' IS NULL';
			} elseif ( 'int' === $fp[0] ) {
				$sql   .= ' AND ' . $column . ' = %d';
				$args[] = $fp[1];
			} elseif ( 'hex' === $fp[0] ) {
				$sql   .= $not . ' AND HEX( ' . $column . ' ) = %s';
				$args[] = $fp[1];
			} else {
				$sql   .= $not . ' AND LENGTH( ' . $column . ' ) = %d AND MD5( ' . self::md5_arg( $column, $table->columns[ $column ][1] ) . ' ) = %s';
				$args[] = $fp[1];
				$args[] = $fp[2];
			}
		}

		return [ $sql, $args ];
	}

	/**
	 * MD5()'s argument: a nullable column through COALESCE (the SQLite drivers pass NULL to PHP md5(), deprecated).
	 *
	 * @param literal-string $column   Column.
	 * @param bool           $nullable Whether NULL is allowed.
	 * @return literal-string
	 */
	private static function md5_arg( string $column, bool $nullable ): string {
		return $nullable ? "COALESCE( {$column}, '' )" : $column;
	}

	/**
	 * The ownership guard: the lock row still holds the value the renew just wrote (a takeover changes the token).
	 *
	 * @param \wpdb    $db    Database.
	 * @param CasOwner $owner Renewed owner.
	 * @return array{0: literal-string, 1: list<string>}
	 */
	private static function lock_guard( \wpdb $db, CasOwner $owner ): array {
		$row = $owner->guard_row() ?? [ '', '' ];

		return [ ' AND EXISTS ( SELECT 1 FROM %i WHERE option_name = %s AND option_value = %s )', [ $db->options, $row[0], $row[1] ] ];
	}

	/**
	 * SQL for one value.
	 *
	 * @param CasTable $table  Table.
	 * @param string   $column Column.
	 * @param mixed    $value  Value (checked by plan()).
	 * @return array{0: literal-string, 1: list<int|string>}
	 */
	private static function value( CasTable $table, string $column, mixed $value ): array {
		if ( null === $value ) {
			return [ 'NULL', [] ];
		}

		return CasTable::INT === $table->columns[ $column ][0] && is_int( $value ) ? [ '%d', [ $value ] ] : [ '%s', [ is_string( $value ) ? $value : '' ] ];
	}

	/**
	 * Run a write: `landed` (exactly one row changed by this very statement), `error` (an error that proves the server
	 * ran nothing), `unsure` (an error or a false answer that may hide a write the server ran or may still commit), or ''
	 * (no failure of its own: 0 rows, another statement's answer, nothing sent).
	 *
	 * @param \wpdb       $db  Database.
	 * @param string|null $sql Statement.
	 * @return string
	 */
	private static function send( \wpdb $db, ?string $sql ): string {
		if ( null === $sql ) {
			return '';
		}

		self::count( 'cas' );
		$before = $db->last_query;
		$sends  = $db->num_queries;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built by prepare() from the column specs.
		$rows = $db->query( $sql );

		if ( Readback::written( $db, $sql, $rows, PHP_INT_MAX )['held'] ) {
			return 'landed';
		}

		// wpdb resets last_query and last_error only when it sends: an emptied write keeps the previous statement's.
		if ( false !== $rows || $db->last_query === $before ) {
			return '';
		}

		// Only one send the server rejected before it ran: after wpdb's resend (2006) the first send may still commit.
		$code = '' === $db->last_error || 1 !== $db->num_queries - $sends ? '' : \PerfLocale\Util\DbErrorCode::of( (string) $db->last_error );

		return in_array( $code, [ 'syntax', 'missing_table', 'missing_column', 'denied', 'too_long', 'bad_value', 'not_null', 'key_too_long' ], true ) ? 'error' : 'unsure';
	}

	/**
	 * Decide a write that did not answer "one row" by one read-back.
	 *
	 * @param CasTable                                   $table Table.
	 * @param array<string, int|string>                  $key   Row key.
	 * @param array<string, array<int, int|string>|null> $after After-image fingerprints (null: not byte-stable).
	 * @phpstan-param array<string, Fp|null> $after
	 * @param CasOwner                                   $owner Owner.
	 * @param string                                     $kind  update, delete or insert.
	 * @param string                                     $sent  send()'s answer.
	 * @param CasSeen|null                               $was   The row the update or delete was guarded by.
	 * @return CasResult
	 */
	private static function settle( CasTable $table, array $key, array $after, CasOwner $owner, string $kind, string $sent = '', ?CasSeen $was = null ): CasResult {
		self::count( 'readback' );
		$read = self::read( $table, $key, null, $owner );

		if ( false === $read ) {
			return new CasResult( CasResult::UNKNOWN );
		}

		if ( null === $read ) {
			return match ( $kind ) {
				'delete' => self::leased( $owner ) ? new CasResult( CasResult::DONE, 'readback' ) : new CasResult( CasResult::UNKNOWN ),
				'insert' => new CasResult( 'error' === $sent ? CasResult::FAILED : ( 'unsure' === $sent ? CasResult::UNKNOWN : CasResult::MISSED ) ),
				default  => new CasResult( CasResult::CHANGED ),
			};
		}

		[ $now, $lock ] = $read;
		$token          = $owner->guard_row()[1] ?? null;

		// Done only with this owner's lease in the same read: after a takeover the new owner may have written the same bytes.
		if ( 'delete' !== $kind && [] === array_filter( $after, static fn ( ?array $fp, string $column ): bool => null !== $fp && $fp !== $now->fp[ $column ], ARRAY_FILTER_USE_BOTH ) ) {
			return null !== $token && $lock === $token ? new CasResult( CasResult::DONE, 'readback', $now ) : new CasResult( CasResult::UNKNOWN, '', $now );
		}

		if ( $lock !== $token ) {
			return new CasResult( CasResult::NOT_OWNER, '', $now );
		}

		// A failed statement over the row as it was guarded: refused, or one that may still commit.
		if ( null !== $was && '' !== $sent && self::as_was( $was, $now, 'delete' === $kind ? null : array_keys( $after ) ) ) {
			return new CasResult( 'error' === $sent ? CasResult::FAILED : CasResult::UNKNOWN, '', $now );
		}

		return new CasResult( CasResult::CHANGED, '', $now );
	}

	/**
	 * Whether the columns the statement guarded still hold the Seen's bytes (its WHERE still matches them).
	 *
	 * @param CasSeen           $was     The Seen.
	 * @param CasSeen           $now     The row read back.
	 * @param list<string>|null $guarded The guarded columns; null: every column the Seen knows (a delete).
	 * @return bool
	 */
	private static function as_was( CasSeen $was, CasSeen $now, ?array $guarded ): bool {
		foreach ( null === $guarded ? $was->fp : array_intersect_key( $was->fp, array_flip( $guarded ) ) as $column => $fp ) {
			if ( null !== $fp && $fp !== ( $now->fp[ $column ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the lock row still holds this owner's renewed value, read after the row read-back (not read: false).
	 *
	 * @param CasOwner $owner Owner.
	 * @return bool
	 */
	private static function leased( CasOwner $owner ): bool {
		$db  = self::db();
		$row = $owner->guard_row();

		if ( null === $db || null === $row ) {
			return false;
		}

		self::count( 'readback' );
		$rows = Readback::select( $db, self::prepare( $db, 'SELECT option_value FROM %i WHERE option_name = %s', [ $db->options, $row[0] ] ) );

		return null !== $rows && 1 === count( $rows ) && ( $rows[0]['option_value'] ?? null ) === $row[1];
	}

	/**
	 * Prepare a statement.
	 *
	 * @param \wpdb            $db   Database.
	 * @param literal-string   $sql  Query with placeholders.
	 * @param list<int|string> $args Values.
	 * @return string|null
	 */
	private static function prepare( \wpdb $db, string $sql, array $args ): ?string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Identifiers come from CasTable; every value is a placeholder.
		$out = $db->prepare( $sql, $args );

		return is_string( $out ) && '' !== $out ? $out : null;
	}

	/**
	 * Whether a plugin transaction is open (a read-back there would read a snapshot).
	 *
	 * @return bool
	 */
	private static function in_transaction(): bool {
		return ResyncRepository::in_writes();
	}

	/**
	 * The database.
	 *
	 * @return \wpdb|null
	 */
	private static function db(): ?\wpdb {
		$db = $GLOBALS['wpdb'] ?? null;

		return $db instanceof \wpdb ? $db : null;
	}

	/**
	 * A programming error: logged once per reason, never a write.
	 *
	 * @param string $why Reason.
	 * @return CasResult
	 */
	private static function refused( string $why ): CasResult {
		if ( ! isset( self::$noted[ $why ] ) && function_exists( 'error_log' ) ) {
			self::$noted[ $why ] = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: a caller broke the RowCas contract.
			error_log( '[PerfLocale] a guarded row write was refused: ' . $why . '.' );
		}

		return new CasResult( CasResult::REFUSED, $why );
	}
}
