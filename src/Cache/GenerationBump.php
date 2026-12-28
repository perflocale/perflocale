<?php
/**
 * The write of a cache group's generation bump (CacheManager::bump_group_generation()).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A group's L2 generation incremented in the database and read back. Its own class: CacheManager loads on every
 * request, a bump runs only on writes and flushes.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class GenerationBump {

	/**
	 * Increment the group's generation; update CacheManager's memo and moved-past flags (passed by reference).
	 *
	 * @param string            $group  Cache group.
	 * @param string            $option Its generation option.
	 * @param array<string,int> $memo   CacheManager::$gen_memo.
	 * @param array<int,true>   $past   CacheManager::$bumped_past.
	 * @return bool Whether the increment was written.
	 */
	public static function run( string $group, string $option, array &$memo, array &$past ): bool {
		global $wpdb;
		/** @var \wpdb $wpdb */

		$blog     = is_multisite() ? get_current_blog_id() : 0;
		$memo_key = $blog . ':' . $group;
		$previous = $memo[ $memo_key ] ?? null;

		// A stored value other than the memo (0: no row) is another process's bump; a failed read counts as one (it only
		// refreshes this process's copies at its next checkpoint).
		$select = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option );
		// get_var( null ) would return the previous query's result: a failed prepare() is a failed read.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$before = null === $previous || null === $select ? null : $wpdb->get_var( $select );
		$moved  = null !== $previous && ( '' !== $wpdb->last_error || (string) $previous !== (string) ( $before ?? '0' ) );
		$clock  = (int) ( microtime( true ) * 1000 );

		// Atomic in the DB (a long-lived worker's memo is stale): the larger of stored + 1 and the clock in ms, so a row
		// a DB restore set back jumps past every value used since (CASE: the SQLite drivers lack GREATEST()). A missing
		// row starts at the clock; the ON DUPLICATE branch keeps autoload 'yes', so l2_generation() costs no query.
		$insert = $wpdb->prepare(
			"INSERT INTO %i (option_name, option_value, autoload)
			 VALUES (%s, %s, 'yes')
			 ON DUPLICATE KEY UPDATE option_value = CASE WHEN option_value + 1 > %d THEN option_value + 1 ELSE %d END",
			$wpdb->options,
			$option,
			(string) $clock,
			$clock,
			$clock
		);
		// A failed prepare() is a failed write (nothing sent).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$bumped = null === $insert ? false : $wpdb->query( $insert );

		// Memoise the committed value, read past the stale options cache (the row was written by raw SQL).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$read      = null === $select ? null : $wpdb->get_var( $select );
		$committed = (int) $read;

		wp_cache_delete( $option, 'options' );

		// The proven value goes into the loaded alloptions list, as update_option() does. A persistent cache shares the
		// list: storing a copy there could put an older generation back over a newer one, so it is deleted.
		if ( false !== $bumped && $committed >= 1 && (string) $committed === $read && ! wp_using_ext_object_cache() ) {
			$alloptions = wp_cache_get( 'alloptions', 'options' );

			if ( is_array( $alloptions ) ) {
				$alloptions[ $option ] = $read;
				wp_cache_set( 'alloptions', $alloptions, 'options' );
			}
		} else {
			wp_cache_delete( 'alloptions', 'options' );
		}

		// Unlist only a created row (1 affected; an update gives 2): an existing one is autoloaded, and get_option()
		// reads alloptions before notoptions.
		if ( 1 === $bumped ) {
			\PerfLocale\Database\NotOptions::unlist( [ $option ] );
		}

		if ( $moved || ( null !== $previous && $committed !== max( $previous + 1, $clock ) ) ) {
			$past[ $blog ] = true;
		}

		$memo[ $memo_key ] = $committed;

		// A failed or malformed read-back (not a positive integer) is not memoised: the next l2_generation() reads the row.
		if ( $committed < 1 || (string) $committed !== $read ) {
			unset( $memo[ $memo_key ] );
		}

		return false !== $bumped;
	}
}
