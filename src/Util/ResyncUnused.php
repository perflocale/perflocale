<?php
/**
 * Proof that this blog holds no Content ReSync row a permanent post delete would clean up.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The per-blog marker BootstrapWrites reads from alloptions; loaded only by activation, upgrades and ReSync row writes.
 *
 * @since 1.0.8.3
 */
final class ResyncUnused {

	/** '1' (autoloaded): no resync_base, resync_state or post pending_changes row. Absent or anything else: unproven. */
	public const OPTION = 'perflocale_resync_unused';

	/**
	 * Set the marker where ReSync was never on and its tables hold no such row, checked again after the write; drop it
	 * otherwise (an older version, downgraded to, writes rows without dropping it).
	 *
	 * @return bool Whether the marker stands.
	 */
	public static function verify(): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || ! self::proven( $wpdb ) ) {
			self::clear();

			return false;
		}

		update_option( self::OPTION, '1', true );

		// A first ReSync row from a request that read alloptions before this write does not drop the marker.
		if ( self::proven( $wpdb ) ) {
			return isset( wp_load_alloptions()[ self::OPTION ] );
		}

		delete_option( self::OPTION );

		return false;
	}

	/**
	 * Blogs whose marker this request deleted inside a transaction: a rollback may have put it back.
	 *
	 * @var array<int, true>
	 */
	private static array $deleted = [];

	/**
	 * Blogs whose marker row this request read as absent; only verify() sets it again, and it shows in alloptions then.
	 *
	 * @var array<int, true>
	 */
	private static array $read_absent = [];

	/**
	 * Drop the marker before a ReSync row write; idempotent, so a write that runs twice is fine.
	 *
	 * @return bool False while the marker may still stand: the caller writes nothing.
	 */
	public static function clear(): bool {
		global $wpdb;

		$blog = get_current_blog_id();

		if ( isset( self::$deleted[ $blog ] ) ) {
			if ( self::absent( $wpdb ) ) {
				// Read outside every transaction: the delete is committed, later writes need no read.
				if ( ! self::in_transaction() ) {
					unset( self::$deleted[ $blog ] );
					self::$read_absent[ $blog ] = true;
				}

				return true;
			}
		} else {
			$all = wp_load_alloptions();

			// A failed read answers [] (core caches it); a site's list is never empty, so refuse.
			if ( [] === $all ) {
				return false;
			}

			if ( ! isset( $all[ self::OPTION ] ) ) {
				// A persistent cache can keep a list from a delete another request rolled back: there the row decides.
				if ( ! wp_using_ext_object_cache() || isset( self::$read_absent[ $blog ] ) ) {
					return true;
				}

				if ( self::absent( $wpdb ) ) {
					self::$read_absent[ $blog ] = true;

					return true;
				}
			}
		}

		// A delete outside a transaction commits on its own: nothing can put the row back.
		if ( self::in_transaction() ) {
			self::$deleted[ $blog ] = true;
		} else {
			unset( self::$deleted[ $blog ] );
		}

		if ( delete_option( self::OPTION ) ) {
			return true;
		}

		// Also false when the row was already gone (another request, or a lost reply's first send).
		if ( ! self::absent( $wpdb ) ) {
			return false;
		}

		wp_cache_delete( 'alloptions', 'options' );

		return true;
	}

	/**
	 * After a COMMIT of rows written behind clear()'s cached list: drop a marker a concurrent verify() set meanwhile.
	 *
	 * @return bool False when the marker may still stand.
	 */
	public static function confirm_cleared(): bool {
		global $wpdb;

		if ( self::absent( $wpdb ) ) {
			return true;
		}

		// Present, or the read failed: never trusted.
		delete_option( self::OPTION );

		return self::absent( $wpdb );
	}

	/**
	 * Whether a plugin transaction is open (ResyncRepository::in_writes(), without loading that class).
	 *
	 * @return bool
	 */
	private static function in_transaction(): bool {
		if ( class_exists( \PerfLocale\Database\Repository\ResyncRepository::class, false ) ) {
			return \PerfLocale\Database\Repository\ResyncRepository::in_writes();
		}

		return ( class_exists( \PerfLocale\Database\Repository\TranslationGroupWrites::class, false ) && \PerfLocale\Database\Repository\TranslationGroupWrites::in_transaction() )
			|| ( class_exists( \PerfLocale\Database\ConnectionGuard::class, false ) && \PerfLocale\Database\ConnectionGuard::in_transaction() );
	}

	/**
	 * Whether the marker row is gone, read past every cache; a failed read is not.
	 *
	 * @param mixed $wpdb Database.
	 * @return bool
	 */
	private static function absent( mixed $wpdb ): bool {
		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$sql = $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION );

		return [] === Readback::select( $wpdb, is_string( $sql ) ? $sql : null );
	}

	/**
	 * Tables at this build's version, ReSync off and never on, and no row in them, read past the caches; a failed read proves nothing.
	 *
	 * @param \wpdb $wpdb Database.
	 * @return bool
	 * @phpstan-impure Reads the tables again; verify() calls it before and after its write.
	 */
	private static function proven( \wpdb $wpdb ): bool {
		if ( ! \PerfLocale\Resync\Store::has_tables() || false !== ResyncSwitch::fresh() ) {
			return false;
		}

		$reads = [
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, ResyncSwitch::OFF_OPTION ),
			$wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::table( 'resync_base' ) ),
			$wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::table( 'resync_state' ) ),
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE object_type = %s LIMIT 1', Schema::table( 'pending_changes' ), 'post' ),
		];

		foreach ( $reads as $sql ) {
			if ( [] !== Readback::select( $wpdb, is_string( $sql ) ? $sql : null ) ) {
				return false;
			}
		}

		return true;
	}
}
