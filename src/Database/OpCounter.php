<?php
/**
 * A counter row that only grows, written by compare-and-set as "<spent>.<op>": the number and this call's operation id.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A grant needs proof that this statement ran, or the row reading back this call's exact value: wpdb resends a write
 * after a lost reply, and another writer may store the same sum. The value stays numeric for released readers
 * (1.0.8.1 reads "40.<op>" as 40). Cold: send admission only.
 *
 * @since 1.0.8.3
 */
final class OpCounter {

	/**
	 * Compare-and-set tries per add (the row's creation included), as wpdb's reconnect_retries.
	 */
	private const TRIES = 5;

	/**
	 * The stored value as spent and raw bytes; null for anything else (negative, padded, exponent, empty).
	 *
	 * @param string $raw Stored value.
	 * @return array{spent: int, raw: string}|null
	 */
	public static function parse( string $raw ): ?array {
		// Digits only, never (int) of a float: '99999999.999999999' is 99999999. A 1.0.8.1 float form ("45.0") parses.
		if ( 1 !== preg_match( '/\A(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?\z/', $raw, $m ) || (string) (int) $m[1] !== $m[1] ) {
			return null;
		}

		return [
			'spent' => (int) $m[1],
			'raw'   => $raw,
		];
	}

	/**
	 * The row as stored, read past every cache.
	 *
	 * @param \wpdb  $db      Database.
	 * @param string $table   Options table.
	 * @param string $name    Row name.
	 * @param string $invalid The log line for a row that is no count (%s: the name); '' for the monthly counter's.
	 * @return array{spent: int, raw: string}|false|null False: proven no row; null: unread or not a counter value.
	 */
	public static function read( \wpdb $db, string $table, string $name, string $invalid = '' ): array|false|null {
		$sql  = $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name );
		$rows = Readback::select( $db, is_string( $sql ) ? $sql : null );

		if ( null === $rows || count( $rows ) > 1 ) {
			return null;
		}

		if ( [] === $rows ) {
			return false;
		}

		$value = $rows[0]['option_value'] ?? null;
		$row   = is_string( $value ) ? self::parse( $value ) : null;

		// A row read but no counter: every capped send refuses on it until it is deleted, so name it once.
		if ( null === $row ) {
			self::note_invalid( $name, $invalid );
		}

		return $row;
	}

	/**
	 * One error_log line per request for a counter row that was read but holds no valid count.
	 *
	 * @param string $name    Row name.
	 * @param string $invalid The line (%s: the name); '' for the monthly counter's.
	 * @return void
	 */
	private static function note_invalid( string $name, string $invalid = '' ): void {
		static $noted = false;

		if ( $noted || ! function_exists( 'error_log' ) ) {
			return;
		}

		$noted = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: the row a capped send refuses on.
		error_log( sprintf( '' !== $invalid ? $invalid : '[PerfLocale] the machine-translation usage counter row %s holds no valid count, so sends under a monthly limit are refused. Delete it to start the month at 0.', $name ) );
	}

	/**
	 * Add $n under $cap with one operation id for every try.
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Options table.
	 * @param string $name  Row name.
	 * @param int    $n     Amount (> 0; else nothing is written).
	 * @param int    $cap   Cap, 0 for none.
	 * @param bool   $seed  Create a missing row at 0; false: a missing row is unknown (a run's lost charge row).
	 * @return bool|null True counted, false over the cap, null not counted or unknown.
	 */
	public static function add( \wpdb $db, string $table, string $name, int $n, int $cap, bool $seed = true ): ?bool {
		// A "0.<op>" row would be rewritten into exponent form by 1.0.8.1's "+ 0" seed on MySQL.
		if ( $n <= 0 ) {
			return null;
		}

		// Two halves: 10**18 is a float on 32-bit PHP.
		$op  = sprintf( '%09d%09d', random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
		$row = self::read( $db, $table, $name );

		for ( $try = 1; $try <= self::TRIES; $try++ ) {
			if ( null === $row ) {
				return null;
			}

			if ( false === $row ) {
				if ( ! $seed ) {
					return null;
				}

				self::seed( $db, $table, $name );
				$row = self::read( $db, $table, $name );
				continue;
			}

			if ( $row['spent'] > PHP_INT_MAX - $n ) {
				return null;
			}

			$sum = $row['spent'] + $n;

			if ( $cap > 0 && $sum > $cap ) {
				return false;
			}

			$mine = $sum . '.' . $op;
			$sql  = $db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $mine, $name, $row['raw'] );
			$sql  = is_string( $sql ) && '' !== $sql ? $sql : null;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The counter row past the object cache; prepared just above.
			$rows = null === $sql ? false : $db->query( $sql );

			if ( Readback::wrote( $db, $sql, $rows ) ) {
				return true;
			}

			// Unproven: our exact value read back is ours (a resent or lost-reply write); "was" again = ours did not land,
			// another value = another writer: try again from what is there. A landed write whose reply was lost and that
			// another writer then moved on is counted again: safe side, one field cannot tell it apart.
			$row = self::read( $db, $table, $name );

			if ( is_array( $row ) && $row['raw'] === $mine ) {
				return true;
			}
		}

		return null;
	}

	/**
	 * Raise the row to at least $target by compare-and-set to the target itself, so two raisers end at $target, not
	 * above it. A missing row is unknown (the caller seeds first).
	 *
	 * @param \wpdb  $db     Database.
	 * @param string $table  Options table.
	 * @param string $name   Row name.
	 * @param int    $target The count it must hold.
	 * @return bool|null True when it holds at least $target, null when that could not be made or proven.
	 */
	public static function raise( \wpdb $db, string $table, string $name, int $target ): ?bool {
		$op  = sprintf( '%09d%09d', random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
		$row = self::read( $db, $table, $name );

		for ( $try = 1; $try <= self::TRIES; $try++ ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			if ( $row['spent'] >= $target ) {
				return true;
			}

			$mine = $target . '.' . $op;
			$sql  = $db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $mine, $name, $row['raw'] );
			$sql  = is_string( $sql ) && '' !== $sql ? $sql : null;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The counter row past the object cache; prepared just above.
			$rows = null === $sql ? false : $db->query( $sql );

			if ( Readback::wrote( $db, $sql, $rows ) ) {
				return true;
			}

			$row = self::read( $db, $table, $name );

			if ( is_array( $row ) && $row['raw'] === $mine ) {
				return true;
			}
		}

		return null;
	}

	/**
	 * Add $n where nothing can be refused (no cap) after add() could not prove its count: a relative UPDATE that keeps
	 * the "<spent>.<op>" format, else create the row, else (another request created it meanwhile) the UPDATE once more.
	 * Only a row in the full counter grammar is written; a row that is no counter, or a write the database refused,
	 * counts nothing and is logged once (a capped send refuses on such a row until it is deleted). A resend may count
	 * twice (over, the safe side).
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Options table.
	 * @param string $name  Row name.
	 * @param int    $n     Amount (> 0; else nothing is written).
	 * @return void
	 */
	public static function add_relative( \wpdb $db, string $table, string $name, int $n ): void {
		if ( $n <= 0 ) {
			return;
		}

		$op  = sprintf( '%09d%09d', random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
		$v   = 'option_value';
		$int = "CASE WHEN INSTR( {$v}, '.' ) > 0 THEN SUBSTR( {$v}, 1, INSTR( {$v}, '.' ) - 1 ) ELSE {$v} END";
		$dig = $v;

		foreach ( [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.' ] as $c ) {
			$dig = "REPLACE( {$dig}, '{$c}', '' )";
		}

		// parse()'s grammar in portable SQL (no REGEXP): digits and at most one dot, not at the end; the integer part
		// 1-18 digits that CAST() round-trips (no padding); 1-18 fraction digits. The residual is tested in bytes
		// (HEX): SQLite's LENGTH() stops at a NUL, and PAD SPACE collations compare ' ' equal to ''. The sum in
		// parentheses: the SQLite drivers turn CONCAT() into ||.
		$sql = $db->prepare(
			"UPDATE %i SET option_value = CONCAT( ( CAST( {$int} AS UNSIGNED ) + %d ), '.', %s )
			 WHERE option_name = %s AND LENGTH( HEX( {$dig} ) ) = 0
			 AND LENGTH( {$v} ) - LENGTH( REPLACE( {$v}, '.', '' ) ) <= 1 AND {$v} NOT LIKE %s
			 AND LENGTH( {$int} ) <= 18 AND LENGTH( {$v} ) - LENGTH( {$int} ) <= 19
			 AND CONCAT( CAST( {$int} AS UNSIGNED ), '' ) = {$int}",
			$table,
			$n,
			$op,
			$name,
			'%.'
		);

		$sql    = is_string( $sql ) && '' !== $sql ? $sql : null;
		$update = self::run( $db, $sql );

		if ( 1 === $update ) {
			return;
		}

		// No row matched (absent, or no counter) or the answer was lost: create it only where none exists.
		$insert = $db->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $table, $name, $n . '.' . $op );
		$create = self::run( $db, is_string( $insert ) && '' !== $insert ? $insert : null );

		if ( 1 === $create ) {
			return;
		}

		// A request that created the row between our UPDATE and INSERT must not swallow this count.
		$again = self::run( $db, $sql );

		if ( 1 === $again ) {
			return;
		}

		// Three clean 0-row answers: a row exists and is no counter. Anything else: the database refused a write.
		self::note_uncounted( $name, $n, 0 === $update && 0 === $create && 0 === $again );
	}

	/**
	 * Run a counter write: 1 when this very statement changed one row, 0 when it ran and matched none with no error,
	 * -1 otherwise (an error, a lost answer, another statement).
	 *
	 * @param \wpdb       $db  Database.
	 * @param string|null $sql Prepared write.
	 * @return int
	 */
	private static function run( \wpdb $db, ?string $sql ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The counter row past the object cache; callers prepare it.
		$rows = null === $sql ? false : $db->query( $sql );

		if ( Readback::wrote( $db, $sql, $rows ) ) {
			return 1;
		}

		return null !== $sql && 0 === $rows && '' === $db->last_error && Readback::ran( $db, $sql, $db->last_query ) ? 0 : -1;
	}

	/**
	 * One error_log line per request for a no-cap count that could not be added (never silent).
	 *
	 * @param string $name    Row name.
	 * @param int    $n       Amount.
	 * @param bool   $invalid The row holds no valid count (else a write failed and the row is kept as it is).
	 * @return void
	 */
	private static function note_uncounted( string $name, int $n, bool $invalid ): void {
		static $noted = false;

		if ( $noted || ! function_exists( 'error_log' ) ) {
			return;
		}

		$noted = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: a usage count that could not be made.
		error_log(
			$invalid
				? sprintf( '[PerfLocale] %d machine-translation characters were sent but not counted: the counter row %s holds no valid count. Delete it to start the month at 0.', $n, $name )
				: sprintf( '[PerfLocale] %d machine-translation characters were sent but not counted: the counter row %s could not be written (database error); it is kept.', $n, $name )
		);
	}

	/**
	 * Create the row at $at, byte-preserving: a row another writer created first keeps its exact value. Callers re-read.
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Options table.
	 * @param string $name  Row name.
	 * @param int    $at    The count it starts at.
	 * @return void
	 */
	public static function seed( \wpdb $db, string $table, string $name, int $at = 0 ): void {
		$sql = $at > 0
			? $db->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $table, $name, (string) $at )
			: $db->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $table, $name );

		if ( is_string( $sql ) && '' !== $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- As above.
			$db->query( $sql );
		}
	}
}
