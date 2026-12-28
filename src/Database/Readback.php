<?php
/**
 * Proof that a read or write was this statement's and this call's own (locks, leases, read-backs after a lost reply).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only `held` grants; every other reason, a failed or cancelled read included, is not held (CODING-RULES A). Cold:
 * admin, job, CLI and write paths only. The clock is read after the reply, so a slow reply cannot grant a lapsed lease.
 *
 * @phpstan-type Proof array{held: bool, reason: string, row: array<string, mixed>|null, read_at: int}
 */
final class Readback {

	/**
	 * The rows of exactly this SELECT, or null when it did not run as sent: a `query` filter cancelled it (wpdb returns
	 * false and keeps the previous statement's rows) or rewrote it, wpdb was not ready, or it reported an error.
	 *
	 * @param \wpdb       $db  Database.
	 * @param string|null $sql Prepared SELECT; null or '' when prepare() refused it.
	 * @return list<array<string, mixed>>|null
	 */
	public static function select( \wpdb $db, ?string $sql ): ?array {
		if ( null === $sql || '' === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Callers pass prepared SQL; read past every cache.
		$ran   = $db->query( $sql );
		$error = $db->last_error;
		$query = $db->last_query;
		$rows  = $db->last_result;

		// Not this statement (cancelled: the previous one's rows are left; rewritten; wpdb not ready).
		if ( ! self::ran( $db, $sql, $query ) ) {
			self::note_unread( $sql, $query );

			return null;
		}

		if ( ! is_int( $ran ) || '' !== $error || ! is_array( $rows ) || count( $rows ) !== $ran ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			$cols = [];

			foreach ( (array) $row as $col => $value ) {
				$cols[ (string) $col ] = $value;
			}

			$out[] = $cols;
		}

		return $out;
	}

	/**
	 * The one value of a single-row COUNT(*) that ran as sent (select()), or null.
	 *
	 * @param \wpdb       $db  Database.
	 * @param string|null $sql Prepared COUNT(*).
	 * @return int|null
	 */
	public static function count( \wpdb $db, ?string $sql ): ?int {
		$rows  = self::select( $db, $sql );
		$value = null !== $rows && 1 === count( $rows ) ? ( array_values( $rows[0] )[0] ?? null ) : null;

		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Whether the one row $sql reads is this call's own and, with $expires, still live by a clock read after the reply.
	 *
	 * @param \wpdb         $db      Database.
	 * @param string|null   $sql     Prepared SELECT of at most one row.
	 * @param callable      $owns    fn( array $row ): bool, a byte-exact compare of the identity and this call's value.
	 * @param callable|null $expires fn( array $row ): int, the stored row's expiry (0: unparseable); null: no lease.
	 * @return Proof
	 *
	 * @phpstan-param callable(array<string, mixed>): bool $owns
	 * @phpstan-param (callable(array<string, mixed>): int)|null $expires
	 */
	public static function row( \wpdb $db, ?string $sql, callable $owns, ?callable $expires = null ): array {
		$rows = self::select( $db, $sql );
		$now  = time();

		if ( null === $rows ) {
			return self::proof( false, 'unknown', null, $now );
		}

		if ( [] === $rows ) {
			return self::proof( false, 'no_row', null, $now );
		}

		if ( 1 !== count( $rows ) ) {
			return self::proof( false, 'ambiguous', null, $now );
		}

		$row = $rows[0];

		if ( ! $owns( $row ) ) {
			return self::proof( false, 'other_owner', $row, $now );
		}

		if ( null !== $expires ) {
			$at = $expires( $row );

			if ( $at <= 0 ) {
				return self::proof( false, 'not_held', $row, $now );
			}

			if ( $at <= $now ) {
				return self::proof( false, 'expired', $row, $now );
			}
		}

		return self::proof( true, 'held', $row, $now );
	}

	/**
	 * A guarded write's own answer: one row from this very statement and a lease still live after the reply is held;
	 * one row past its expiry is expired (the caller drops its own value); 0 rows, a failure or another statement's
	 * answer (a filter rewrote the write) or a reported error is unknown (CODING-RULES F: read it back with row()).
	 *
	 * @param \wpdb         $db      Database.
	 * @param string|null   $sql     The write as prepared.
	 * @param int|bool|null $rows    What wpdb::query() returned.
	 * @param int           $expires The written value's expiry.
	 * @return Proof
	 */
	public static function written( \wpdb $db, ?string $sql, int|bool|null $rows, int $expires ): array {
		$ran = self::wrote( $db, $sql, $rows );
		$now = time();

		if ( ! $ran ) {
			return self::proof( false, 'unknown', null, $now );
		}

		return $expires > $now ? self::proof( true, 'held', null, $now ) : self::proof( false, 'expired', null, $now );
	}

	/**
	 * Whether this very write changed one row: one row, no error, and wpdb ran exactly $sql (a filter's rewrite fails).
	 *
	 * @param \wpdb         $db   Database.
	 * @param string|null   $sql  The write as prepared.
	 * @param int|bool|null $rows What wpdb::query() returned.
	 * @return bool
	 */
	public static function wrote( \wpdb $db, ?string $sql, int|bool|null $rows ): bool {
		return null !== $sql && '' !== $sql && 1 === $rows && '' === $db->last_error && self::ran( $db, $sql, $db->last_query );
	}

	/**
	 * Whether wpdb ran exactly $sql (Rule S): byte-equal after core's placeholder escape is removed, else equal once
	 * plain comments and whitespace outside quoted tokens are dropped from both (what the server drops too). A
	 * statement norm() cannot read as every server does is compared byte for byte only.
	 *
	 * @internal Also the own-statement check of WpmlBatchTx (COMMIT, ROLLBACK, SET).
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $sql   The statement as prepared.
	 * @param mixed  $query wpdb::$last_query after it.
	 * @return bool
	 */
	public static function ran( \wpdb $db, string $sql, mixed $query ): bool {
		if ( ! is_string( $query ) ) {
			return false;
		}

		$sent = $db->remove_placeholder_escape( $sql );

		if ( $sent === $query ) {
			return true;
		}

		$norm = self::norm( $sent );

		return null !== $norm && $norm === self::norm( $query );
	}

	/**
	 * The statement with plain comments and whitespace outside quoted tokens reduced to one space (none beside a comma or
	 * a parenthesis), ends trimmed and one trailing `;` dropped. Null when it holds what MySQL, MariaDB or SQLite read
	 * otherwise than this scanner: a backslash (SQL mode), NUL (SQLite stops there), a byte >= 0x80 (charset trail
	 * bytes), outside quotes `#`, `[`, `--` without a blank, an unterminated comment, or a `/*!`, `/*M!` or `/*+` comment.
	 *
	 * @param string $sql Statement.
	 * @return string|null
	 */
	private static function norm( string $sql ): ?string {
		if ( 1 === preg_match( '/[\\\\\x00\x80-\xff]/', $sql ) ) {
			return null;
		}

		$out   = '';
		$gap   = false;
		$len   = strlen( $sql );
		$blank = " \t\n\r\f\v";
		$tight = ',()';

		for ( $i = 0; $i < $len; ) {
			$c = $sql[ $i ];

			if ( '/' === $c && '*' === ( $sql[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $sql, '*/', $i + 2 );

				if ( false === $close || self::runs( $sql, $i ) ) {
					return null;
				}

				$gap = true;
				$i   = $close + 2;
				continue;
			}

			if ( '-' === $c && '-' === ( $sql[ $i + 1 ] ?? '' ) ) {
				if ( ! str_contains( " \t\n", $sql[ $i + 2 ] ?? 'x' ) ) {
					return null;
				}

				$eol = strpos( $sql, "\n", $i );
				$gap = true;
				$i   = false === $eol ? $len : $eol + 1;
				continue;
			}

			if ( '#' === $c || '[' === $c ) {
				return null;
			}

			if ( str_contains( $blank, $c ) ) {
				$gap = true;
				++$i;
				continue;
			}

			$end = $i + 1;

			// A quoted token is copied byte for byte; a doubled quote stays inside it.
			if ( '\'' === $c || '"' === $c || '`' === $c ) {
				while ( $end < $len ) {
					if ( $c === $sql[ $end ] ) {
						if ( $c === ( $sql[ $end + 1 ] ?? '' ) ) {
							$end += 2;
							continue;
						}

						++$end;
						break;
					}

					++$end;
				}
			}

			$space = $gap && '' !== $out && ! str_contains( $tight, substr( $out, -1 ) ) && ! str_contains( $tight, $c );
			$out  .= ( $space ? ' ' : '' ) . substr( $sql, $i, $end - $i );
			$gap   = false;
			$i     = min( $end, $len );
		}

		return str_ends_with( $out, ';' ) ? rtrim( substr( $out, 0, -1 ) ) : $out;
	}

	/**
	 * Whether the comment opening at $at is one the server runs or reads: `/*!`, `/*M!` or `/*+`.
	 *
	 * @param string $sql Statement.
	 * @param int    $at  Offset of `/*`.
	 * @return bool
	 */
	private static function runs( string $sql, int $at ): bool {
		$next = substr( $sql, $at + 2, 2 );

		return '' === $next || '!' === $next[0] || '+' === $next[0] || 'M!' === $next;
	}

	/**
	 * One error_log line per request for a read a `query` filter cancelled or rewrote (callers then defer); none when
	 * wpdb recorded no statement at all.
	 *
	 * @param string $sql   The read as prepared.
	 * @param mixed  $query wpdb::$last_query after it.
	 * @return void
	 */
	private static function note_unread( string $sql, mixed $query ): void {
		static $noted = false;

		if ( $noted || ! is_string( $query ) || ! function_exists( 'error_log' ) ) {
			return;
		}

		$noted = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: a deferral loop must be traceable.
		error_log( '[PerfLocale] a database read was cancelled or changed by a query filter and counts as unread: ' . substr( $sql, 0, 80 ) );
	}

	/**
	 * One proof.
	 *
	 * @param bool                      $held    Granted.
	 * @param string                    $reason  held, no_row, other_owner, expired, not_held, ambiguous or unknown.
	 * @param array<string, mixed>|null $row     The row read.
	 * @param int                       $read_at The clock after the reply.
	 * @return Proof
	 */
	private static function proof( bool $held, string $reason, ?array $row, int $read_at ): array {
		return [
			'held'    => $held,
			'reason'  => $reason,
			'row'     => $row,
			'read_at' => $read_at,
		];
	}
}
