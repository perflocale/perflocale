<?php
/**
 * Atomic cross-request locks for critical sections.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Concurrency;

use PerfLocale\Database\Readback;
use PerfLocale\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic, TTL-bounded cross-request lock: an `INSERT IGNORE` of a wp_options row holding `<expiry>|<token>`.
 *
 * Not add_option(): its ON DUPLICATE KEY UPDATE can let two callers both succeed. Release and expired takeover are
 * compare-and-set on the stored value, so a holder past its TTL never deletes its successor's row. Acquiring does not
 * refresh `notoptions`; see docs-ai/11-code-rationale.md, "Lock: row protocol and option caches".
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class Lock {

	/**
	 * Prefix for lock option names.
	 */
	private const PREFIX = 'perflocale_lock_';

	/**
	 * Cron hook used by the expired-lock cleanup job.
	 */
	public const CLEANUP_HOOK = 'perflocale_lock_cleanup';

	/**
	 * Separator between the expiry and the per-acquire token; no token ever contains it.
	 */
	private const DELIMITER = '|';

	/**
	 * Locks this request holds: "blog:option name" => the exact stored value (the CAS value for release()).
	 *
	 * A second acquire() of a held lock returns false. Keyed by blog: each blog has its own options table.
	 *
	 * @var array<string, string>
	 */
	private static array $owned = [];

	/**
	 * After a failed renew(): "blog:option name" => [ value stamped last, value the renewal tried ], for regain().
	 *
	 * @var array<string, list<string>>
	 */
	private static array $lost = [];

	/**
	 * Per-blog key for the {@see $owned} map.
	 *
	 * @param string $key Lock option name (already DB-prefixed).
	 * @return string
	 */
	private static function owned_key( string $key ): string {
		return ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . ':' . $key;
	}

	/**
	 * Seconds until a held lock self-expires, or 0 when it is not held (or the row could not be read: see remaining()).
	 *
	 * Only the acquiring process can release(), so a run that fatals holds its lock until the TTL:
	 * callers show this wait. Reads the row itself; the options cache may not have it.
	 *
	 * @param string $name Lock name (unprefixed, as passed to acquire()).
	 * @return int Seconds remaining, 0 when free or already expired.
	 */
	public static function seconds_remaining( string $name ): int {
		return self::remaining( $name ) ?? 0;
	}

	/**
	 * Seconds until the lock self-expires, 0 when free, null when the row could not be read (never "free": rule A).
	 *
	 * @since 1.0.8.1
	 *
	 * @param string $name Lock name.
	 * @return int|null
	 */
	public static function remaining( string $name ): ?int {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::PREFIX . $name );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$value = $rows[0]['option_value'] ?? null;

		return is_string( $value ) ? self::seconds_left( $value, time() ) : 0;
	}

	/**
	 * Delete a lock row only when it is expired or malformed, compared by the value read, so a takeover in between stays.
	 *
	 * @since 1.0.8.1
	 *
	 * @param string $name Lock name.
	 * @return int|null 0 when no row is left, the seconds its holder still has, or null when a read or the delete failed.
	 */
	public static function clear_expired( string $name ): ?int {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$key   = self::PREFIX . $name;
		$value = self::stored( $wpdb, $key );

		if ( ! is_string( $value ) ) {
			return $value;
		}

		$left = self::seconds_left( $value, time() );

		if ( $left > 0 ) {
			return $left;
		}

		$drop = $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $key, $value );
		$done = self::write( $wpdb, is_string( $drop ) ? $drop : null );
		self::invalidate_option_caches( $key );

		if ( ! is_int( $done ) ) {
			return null;
		}

		if ( 1 === $done ) {
			return 0;
		}

		// 0 rows: the row changed since the read (a takeover, or wpdb's resend after a lost reply): gone is 0, a holder its
		// seconds, anything else unknown.
		$after = self::stored( $wpdb, $key );
		$left  = is_string( $after ) ? self::seconds_left( $after, time() ) : 0;

		return 0 === $after ? 0 : ( $left > 0 ? $left : null );
	}

	/**
	 * One lock row's stored value read past every cache.
	 *
	 * @param \wpdb  $wpdb Database.
	 * @param string $key  Lock option name.
	 * @return string|int|null The value; 0 when there is no row; null when the read failed.
	 */
	private static function stored( \wpdb $wpdb, string $key ): string|int|null {
		$sql  = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $key );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		if ( [] === $rows ) {
			return 0;
		}

		$value = $rows[0]['option_value'] ?? null;

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Seconds another request must still wait before it may take over a stored value: its expiry second counts as held
	 * (acquire()); 0 when expired or unparseable. The holder itself treats that second as lapsed (Readback::row()).
	 *
	 * @param string $stored Raw option_value.
	 * @param int    $now    Unix time.
	 * @return int
	 */
	private static function seconds_left( string $stored, int $now ): int {
		$expiry = self::parse_expiry( $stored );

		return $expiry > 0 && $expiry >= $now ? max( 1, $expiry - $now ) : 0;
	}

	/**
	 * Attempt to atomically acquire a named lock.
	 *
	 * @phpstan-impure
	 * @param string $name Lock name (will be prefixed to avoid collisions).
	 * @param int    $ttl Seconds until the lock self-expires (frees it after a crash).
	 * @return bool True if the lock was acquired.
	 */
	public static function acquire( string $name, int $ttl = 15 ): bool {
		global $wpdb;

		$key       = self::PREFIX . $name;
		$owned_key = self::owned_key( $key );

		// Held by this request: refuse re-entry without a query, unless our expiry has passed.
		if ( isset( self::$owned[ $owned_key ] ) ) {
			$owned_expiry = self::parse_expiry( (string) self::$owned[ $owned_key ] );
			if ( $owned_expiry > 0 && $owned_expiry <= time() ) {
				unset( self::$owned[ $owned_key ] );
			} else {
				return false;
			}
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$expires = time() + max( 1, $ttl );
		$value   = self::format_value( $expires, self::generate_token() );
		$insert  = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $key, $value, 'no' );

		// The unique option_name key lets exactly one concurrent INSERT IGNORE affect a row; 0 rows is unknown (a resend).
		$proof = self::settle( $wpdb, $key, $value, $expires, $insert, self::write( $wpdb, $insert ) );

		if ( 'no_row' === $proof['reason'] ) {
			// Released between the INSERT and the read: one more INSERT, then one read.
			$proof = self::settle( $wpdb, $key, $value, $expires, $insert, self::write( $wpdb, $insert ) );
		} elseif ( 'other_owner' === $proof['reason'] ) {
			$stored        = $proof['row']['option_value'] ?? null;
			$stored        = is_string( $stored ) ? $stored : '';
			$stored_expiry = self::parse_expiry( $stored );

			// Live, or unparseable (treated as live: never take over an unexpected row).
			if ( $stored_expiry <= 0 || self::seconds_left( $stored, $proof['read_at'] ) > 0 ) {
				return false;
			}

			// Expired: CAS takeover, matching only the expired value read above, so one contender wins.
			$update = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $key, $stored );
			$proof  = self::settle( $wpdb, $key, $value, $expires, $update, self::write( $wpdb, $update ) );
		}

		if ( ! $proof['held'] ) {
			return false;
		}

		// Only assignments between the verdict and the return (the caches were dropped before the verdict).
		self::$owned[ $owned_key ] = $value;

		return true;
	}

	/**
	 * acquire(), tried again every 0.1 s until $left seconds are used up.
	 *
	 * @phpstan-impure
	 * @param float $left Seconds the caller may still wait; reduced by the time this took.
	 */
	public static function acquire_within( string $name, int $ttl, float &$left ): bool {
		while ( $left > 0 ) {
			$from = hrtime( true );
			usleep( 100000 );
			$held  = self::acquire( $name, $ttl );
			$left -= ( hrtime( true ) - $from ) / 1e9;

			if ( $held ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Release a lock this request acquired; a no-op for any other lock.
	 *
	 * @phpstan-impure
	 * @param string $name Lock name.
	 * @return void
	 */
	public static function release( string $name ): void {
		global $wpdb;

		$key         = self::PREFIX . $name;
		$owned_key   = self::owned_key( $key );
		$owned_value = self::$owned[ $owned_key ] ?? null;
		unset( self::$owned[ $owned_key ] );

		if ( $owned_value === null ) {
			return;
		}

		// Deletes only our stamped value: a lock taken over after our TTL is left alone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$key,
				$owned_value
			)
		);
		self::invalidate_option_caches( $key );
	}

	/**
	 * The option name and stored value of a lock this request holds, or null.
	 *
	 * @param string $name Lock name.
	 * @return array{0: string, 1: string}|null
	 */
	public static function row( string $name ): ?array {
		$key   = self::PREFIX . $name;
		$value = self::$owned[ self::owned_key( $key ) ] ?? null;

		return null === $value ? null : [ $key, $value ];
	}

	/**
	 * Move a held lock's expiry to $ttl seconds from the current time (CAS: a lock taken over is not touched).
	 *
	 * Lets a long run keep a short TTL, so a crashed one still frees the lock soon.
	 *
	 * @phpstan-impure
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds from the current time.
	 * @return bool False when this request does not hold the lock.
	 */
	public static function extend( string $name, int $ttl ): bool {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$key       = self::PREFIX . $name;
		$owned_key = self::owned_key( $key );
		$owned     = self::$owned[ $owned_key ] ?? null;

		if ( null === $owned ) {
			return false;
		}

		$expires = time() + max( 1, $ttl );
		$value   = self::format_value( $expires, self::generate_token() );
		$sql     = $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, $key, $owned );

		if ( ! self::settle( $wpdb, $key, $value, $expires, $sql, self::write( $wpdb, $sql ) )['held'] ) {
			return false;
		}

		self::$owned[ $owned_key ] = $value;

		return true;
	}

	/**
	 * Like extend(), but a failed renewal forgets the lock (release() then deletes nothing) and keeps both values for regain().
	 *
	 * @phpstan-impure
	 * @since 1.0.8
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds from the current time.
	 * @return bool False when this request no longer holds the lock: the caller must stop acting as its owner.
	 */
	public static function renew( string $name, int $ttl ): bool {
		$key       = self::PREFIX . $name;
		$owned_key = self::owned_key( $key );
		$owned     = self::$owned[ $owned_key ] ?? null;

		if ( null === $owned ) {
			return false;
		}

		$value = self::format_value( time() + max( 1, $ttl ), self::generate_token() );

		if ( self::swap( $key, $owned, $value ) ) {
			self::$owned[ $owned_key ] = $value;

			return true;
		}

		unset( self::$owned[ $owned_key ] );
		self::$lost[ $owned_key ] = [ $owned, $value ];

		return false;
	}

	/**
	 * Take back a lock whose renew() just failed: CAS over either kept value (the UPDATE failed, or committed and lost
	 * its answer), else acquire(). A lock another process holds matches neither and is never taken.
	 *
	 * @phpstan-impure
	 * @since 1.0.8
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds from the current time.
	 * @return bool True when this request holds the lock again.
	 */
	public static function regain( string $name, int $ttl ): bool {
		$key       = self::PREFIX . $name;
		$owned_key = self::owned_key( $key );
		$kept      = isset( self::$owned[ $owned_key ] ) ? [] : ( self::$lost[ $owned_key ] ?? [] );

		unset( self::$lost[ $owned_key ] );

		foreach ( $kept as $stamped ) {
			$value = self::format_value( time() + max( 1, $ttl ), self::generate_token() );

			if ( self::swap( $key, $stamped, $value ) ) {
				self::$owned[ $owned_key ] = $value;

				return true;
			}
		}

		return self::acquire( $name, $ttl );
	}

	/**
	 * Compare-and-set one lock row from $from to $to; the option caches are dropped either way.
	 *
	 * @param string $key  Lock option name.
	 * @param string $from Expected stored value.
	 * @param string $to   New value.
	 * @return bool True when exactly one row changed.
	 */
	private static function swap( string $key, string $from, string $to ): bool {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$sql = $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $to, $key, $from );

		return self::settle( $wpdb, $key, $to, self::parse_expiry( $to ), $sql, self::write( $wpdb, $sql ) )['held'];
	}

	/**
	 * Run one guarded lock write.
	 *
	 * @param \wpdb       $wpdb Database.
	 * @param string|null $sql  What prepare() returned, passed on as is.
	 * @return int|bool|null What wpdb::query() returned; null when prepare() refused it.
	 */
	private static function write( \wpdb $wpdb, $sql ): int|bool|null {
		if ( null === $sql || '' === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller.
		return $wpdb->query( $sql );
	}

	/**
	 * Whether a lock write of $value holds: the option caches are dropped first (the one step that may block), then its
	 * own answer, else one read-back, judged by the clock after both (a write wpdb resent after a lost reply counts 0
	 * rows). Each value carries a fresh token, so only this call wrote it. A value of ours that lapsed before the
	 * verdict is deleted again (CAS on our value): another request may take the row now.
	 *
	 * @param \wpdb         $wpdb    Database.
	 * @param string        $key     Lock option name.
	 * @param string        $value   Value this call wrote.
	 * @param int           $expires Its expiry.
	 * @param mixed         $sql     The write as prepared.
	 * @param int|bool|null $rows    The write's answer.
	 * @return array{held: bool, reason: string, row: array<string, mixed>|null, read_at: int}
	 */
	private static function settle( \wpdb $wpdb, string $key, string $value, int $expires, $sql, int|bool|null $rows ): array {
		self::invalidate_option_caches( $key );

		$proof = Readback::written( $wpdb, is_string( $sql ) ? $sql : null, $rows, $expires );

		if ( 'unknown' === $proof['reason'] ) {
			$read  = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key );
			$proof = Readback::row(
				$wpdb,
				is_string( $read ) ? $read : null,
				static fn( array $row ): bool => ( $row['option_value'] ?? null ) === $value,
				static fn( array $row ): int => self::parse_expiry( is_string( $row['option_value'] ?? null ) ? $row['option_value'] : '' )
			);
		}

		if ( 'expired' === $proof['reason'] ) {
			$drop = $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $value );
			self::write( $wpdb, is_string( $drop ) ? $drop : null );
			self::invalidate_option_caches( $key );
		}

		return $proof;
	}

	/**
	 * Run a callable under a lock, released in a finally block.
	 *
	 * @phpstan-impure
	 * @param string   $name Lock name.
	 * @param int      $ttl TTL in seconds.
	 * @param callable $callback Callback to run when the lock is held.
	 * @return mixed Callback return value, or null when the lock was busy (return a non-null sentinel to tell them apart).
	 */
	public static function with( string $name, int $ttl, callable $callback ): mixed {
		// Same-request re-entry with the same name is a caller bug: the inner acquire() fails and returns null.
		static $held = [];

		// Keyed by blog like $owned: the same name on another blog is another row, so nesting it is legitimate.
		$held_key = self::owned_key( $name );

		if ( isset( $held[ $held_key ] ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html(
					sprintf(
						/* translators: %s is the lock name. */
						__( 'Lock::with( "%s", ... ) cannot be re-entered for the same lock name in the same request - the inner acquire() will fail (returning null) and the outer release() will run at the wrong time. Refactor to flatten the nested critical section.', 'perflocale' ),
						$name
					)
				),
				'1.0.0'
			);
		}

		if ( ! self::acquire( $name, $ttl ) ) {
			return null;
		}

		$held[ $held_key ] = true;
		$blog_id           = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		try {
			return $callback();
		} finally {
			unset( $held[ $held_key ] );

			// A callback that left the blog: release the row of the blog that took it, then come back.
			$moved = $blog_id > 0 && (int) get_current_blog_id() !== $blog_id;

			if ( $moved ) {
				switch_to_blog( $blog_id );
			}

			self::release( $name );

			if ( $moved ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Delete expired and malformed lock rows that crashed requests left (daily cron).
	 *
	 * @return int Number of rows deleted.
	 */
	public static function reap_expired(): int {
		if ( \PerfLocale\Plugin::is_uninstalling() ) {
			return 0;
		}

		// For the Jobs page's last-run record.
		$started_at = time();

		global $wpdb;

		$now    = time();
		$prefix = self::PREFIX;

		// Keeps only live `<expiry>|<token>` rows: acquire() never takes over a malformed row, so this clears it.
		// `\\\\` here is MySQL `\\`, REGEXP `\`; INSTR()/SUBSTR(), not SUBSTRING_INDEX(), for the SQLite integration.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options}
				WHERE option_name LIKE %s
				AND NOT (
					option_value REGEXP '^[0-9]+\\\\|'
					AND CAST(CASE WHEN INSTR(option_value, '|') > 0 THEN SUBSTR(option_value, 1, INSTR(option_value, '|') - 1) ELSE option_value END AS UNSIGNED) >= %d
				)",
				$wpdb->esc_like( $prefix ) . '%',
				$now
			)
		);

		if ( $deleted > 0 ) {
			wp_cache_delete( 'alloptions', 'options' );

			// Forget the expired locks just deleted (other processes find out by CAS).
			$now_check = time();
			foreach ( self::$owned as $ok => $val ) {
				$exp = self::parse_expiry( (string) $val );
				if ( $exp > 0 && $exp <= $now_check ) {
					unset( self::$owned[ $ok ] );
				}
			}
		}

		\PerfLocale\Background\BackgroundEvents::record_run( self::CLEANUP_HOOK, $started_at );

		return $deleted;
	}

	/**
	 * Build the stored value: `"<expiry>|<token>"`.
	 *
	 * @param int    $expires Unix timestamp at which the lock auto-expires.
	 * @param string $token   Per-acquire random hex string.
	 * @return string
	 */
	private static function format_value( int $expires, string $token ): string {
		return $expires . self::DELIMITER . $token;
	}

	/**
	 * Generate a per-acquire token, unique within one lock's TTL.
	 *
	 * @return string 16 hex characters (uniqid() text without an entropy source); never contains {@see DELIMITER}.
	 */
	private static function generate_token(): string {
		try {
			return bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			// No OS entropy source: weaker, still unique enough for one lock row.
			return uniqid( '', true ) . dechex( (int) ( microtime( true ) * 1e6 ) );
		}
	}

	/**
	 * Expiry timestamp of a stored `<expiry>|<token>` value; 0 when unparseable (callers treat it as live).
	 *
	 * @param string $stored Raw option_value.
	 * @return int Unix timestamp, or 0 if unparseable.
	 */
	private static function parse_expiry( string $stored ): int {
		$delim_pos = strpos( $stored, self::DELIMITER );

		if ( $delim_pos === false ) {
			return 0;
		}

		$prefix = substr( $stored, 0, $delim_pos );

		// Not ctype_digit(): ext-ctype is missing on some builds and WordPress polyfills none of it.
		if ( $prefix === '' || ! Helper::is_ascii_digits( $prefix ) ) {
			return 0;
		}

		return (int) $prefix;
	}

	/**
	 * Drop the per-key options cache entry of a lock row written with raw SQL.
	 *
	 * Not `notoptions`: dropping it sends every absent-option read to the database, site-wide under a persistent
	 * cache. Not `alloptions`: lock rows are never autoloaded. See docs-ai/11-code-rationale.md, "Lock: row protocol and option caches".
	 *
	 * @param string $key Option name (prefixed).
	 * @return void
	 */
	private static function invalidate_option_caches( string $key ): void {
		wp_cache_delete( $key, 'options' );
	}
}
