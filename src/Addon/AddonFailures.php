<?php
/**
 * Add-on boot failure counters.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Addon;

use PerfLocale\Concurrency\Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every write of the boot failure counters (boot, theme add-on boot, Retry, WP-CLI) is a change under one lock to a
 * fresh read, so concurrent writers never undo each other. Loaded on first use: boot calls it only when a counter changes.
 *
 * @internal
 * @since 1.0.8.1
 */
final class AddonFailures {

	/**
	 * Option holding add-on id => consecutive boot failures (autoloaded: boot reads it on every request).
	 *
	 * @var string
	 */
	public const OPTION = 'perflocale_addon_failures';

	/**
	 * Lock attempts before a change gives up as busy; a holder only reads and writes one row.
	 *
	 * @var int
	 */
	private const TRIES = 5;

	/**
	 * Write one boot pass's results, then its records: each failure counted and recorded, each booted add-on cleared.
	 *
	 * @param array<array-key, \Throwable> $failed  Add-on id => its boot failure.
	 * @param list<string>              $booted    Add-ons that booted with a counter set.
	 * @param array<mixed>              $seen      The counters this request read (the count to record when busy).
	 * @param int                       $threshold Quarantine threshold.
	 * @return void
	 */
	public static function after_boot( array $failed, array $booted, array $seen, int $threshold ): void {
		$fresh = self::change(
			static function ( array $map ) use ( $failed, $booted ): array {
				foreach ( array_keys( $failed ) as $id ) {
					$map[ $id ] = \PerfLocale\Util\Scalar::int( $map[ $id ] ?? 0 ) + 1;
				}

				foreach ( $booted as $id ) {
					unset( $map[ $id ] );
				}

				return $map;
			}
		);

		foreach ( $failed as $id => $e ) {
			AddonMigrationErrors::boot_failed( (string) $id, \PerfLocale\Util\Scalar::int( $fresh[ $id ] ?? \PerfLocale\Util\Scalar::int( $seen[ $id ] ?? 0 ) + 1 ), $threshold, $e );
		}

		// Not written: the counter stays, so its record does too; the next clean boot clears both.
		if ( null !== $fresh ) {
			foreach ( $booted as $id ) {
				AddonMigrationErrors::clear_stage( $id, 'boot' );
			}
		}
	}

	/**
	 * Retry: clear one add-on's counter and its boot records.
	 *
	 * @param string $id Add-on id.
	 * @return bool False when nothing was changed (busy, or the counters could not be read).
	 */
	public static function clear( string $id ): bool {
		$fresh = self::change(
			static function ( array $map ) use ( $id ): array {
				unset( $map[ $id ] );
				return $map;
			}
		);

		if ( null === $fresh ) {
			return false;
		}

		AddonMigrationErrors::clear_stage( $id, 'boot' );
		return true;
	}

	/**
	 * Apply $edit to the stored counters under the lock.
	 *
	 * @param callable(array<mixed>): array<mixed> $edit The change.
	 * @return array<mixed>|null The counters now stored, or null when nothing was written.
	 */
	private static function change( callable $edit ): ?array {
		for ( $try = 1; $try <= self::TRIES; ++$try ) {
			$out = Lock::with( 'addon_failures', 10, static fn(): array => [ self::change_held( $edit ) ] );

			if ( is_array( $out ) ) {
				return is_array( $out[0] ?? null ) ? $out[0] : null;
			}

			if ( $try < self::TRIES ) {
				usleep( 20000 );
			}
		}

		return null;
	}

	/**
	 * The change, with the lock held: read past every cache, edit, write.
	 *
	 * @param callable(array<mixed>): array<mixed> $edit The change.
	 * @return array<mixed>|null
	 */
	private static function change_held( callable $edit ): ?array {
		$old = self::read();

		// A failed read never counts as "no counters": writing then would release every quarantined add-on.
		if ( null === $old ) {
			return null;
		}

		$new = $edit( $old );

		if ( $new === $old ) {
			return $new;
		}

		// False also when the UPDATE ran twice after a lost reply (0 rows the second time): read back, it may be ours.
		if ( ! update_option( self::OPTION, $new, true ) && self::read() !== $new ) {
			return null;
		}

		return $new;
	}

	/**
	 * The stored counters, read from the database ([] when absent), or null when the read failed.
	 *
	 * @return array<mixed>|null
	 */
	private static function read(): ?array {
		global $wpdb;

		// Another request's write is not in this request's caches; the option is autoloaded, so alloptions goes too.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );

		// A `notoptions` entry from before another request created the row would hide it; only this name is unlisted.
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION ] ) ) {
			\PerfLocale\Database\NotOptions::unlist( [ self::OPTION ] );
		}

		$map = get_option( self::OPTION, false );

		// Core answers the default for a failed query as for a missing row; the query's error tells them apart.
		if ( false === $map ) {
			// Read as a property of any object: test doubles of wpdb may not declare it.
			return '' === \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $wpdb, 'last_error' ) ) ? [] : null;
		}

		return is_array( $map ) ? $map : [];
	}
}
