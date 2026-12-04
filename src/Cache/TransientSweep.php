<?php
/**
 * The bulk delete of L3 transient rows (cache flushes); loaded on first use, never on a visitor request.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes cache transients by registered prefixes and names (CacheManager::flush_all(), group flushes).
 */
final class TransientSweep {

	/**
	 * Name prefixes of the patterned transients flush_all() deletes; must equal
	 * DataRegistry::flush_deleted_transient_prefixes() (unit tests check it).
	 *
	 * @var list<string>
	 */
	public const FLUSH_DELETED_PREFIXES = [
		'perflocale_dns6_',
		'perflocale_dns_',
		'perflocale_perflocale_',
		'perflocale_sh_mt_dns_',
		'perflocale_vcopy_',
		'perflocale_vsig_',
	];

	/**
	 * Delete the L3 transients named $names or starting with one of $prefixes, with their timeout twins.
	 *
	 * One SELECT and one bulk DELETE, never a per-row delete_transient() loop (thousands of hreflang rows on a
	 * crawled site). Names under a $keep prefix are neither deleted nor dropped from any cache.
	 *
	 * @param string[] $prefixes Transient-name prefixes (the option name without `_transient_`).
	 * @param string[] $names    Whole transient names.
	 * @param string[] $keep     Transient-name prefixes to keep.
	 * @return void
	 */
	public static function run( array $prefixes, array $names = [], array $keep = [] ): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$values        = [];
		$timeouts      = [];
		$exact         = [];
		$kept_values   = [];
		$kept_timeouts = [];

		foreach ( $prefixes as $prefix ) {
			$values[]   = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
			$timeouts[] = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
		}

		foreach ( $names as $name ) {
			$exact[] = '_transient_' . $name;
			$exact[] = '_transient_timeout_' . $name;
		}

		foreach ( $keep as $kept ) {
			$kept_values[]   = $wpdb->esc_like( '_transient_' . $kept ) . '%';
			$kept_timeouts[] = $wpdb->esc_like( '_transient_timeout_' . $kept ) . '%';
		}

		// Placeholders from counts: literal parts (PHPStan) joined by calls Plugin Check follows (no array_merge(), sprintf()
		// or literal at the end).
		$in           = [] === $exact ? '' : implode( '', [ 'option_name IN (', implode( ', ', array_fill( 0, count( $exact ), '%s' ) ), ')' ] );
		$any_value    = implode( ' OR ', array_filter( [ implode( ' OR ', array_fill( 0, count( $values ), 'option_name LIKE %s' ) ), $in ] ) );
		$any_row      = implode( ' OR ', array_filter( [ implode( ' OR ', array_fill( 0, 2 * count( $values ), 'option_name LIKE %s' ) ), $in ] ) );
		$not_values   = implode( '', array_fill( 0, count( $kept_values ), ' AND option_name NOT LIKE %s' ) );
		$not_timeouts = implode( '', array_fill( 0, count( $kept_timeouts ), ' AND option_name NOT LIKE %s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM %i WHERE ( {$any_value} ){$not_values}", $wpdb->options, ...$values, ...$exact, ...$kept_values )
		);
		$rows  = array_filter( (array) $found, static fn( $n ): bool => is_string( $n ) && ! str_starts_with( $n, '_transient_timeout_' ) );

		// prepare() gives null only for a malformed statement; query('')
		// then runs nothing.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE ( {$any_row} ){$not_values}{$not_timeouts}",
				$wpdb->options,
				...$values,
				...$timeouts,
				...$exact,
				...$kept_values,
				...$kept_timeouts
			) ?? ''
		);
		// phpcs:enable

		// With a drop-in, get_transient() reads the shared `transient` group, where the hand-rolled transients
		// (Site Health, add-on boot list, DNS) live: each swept row's object-cache copy goes too.
		$ext_cache = wp_using_ext_object_cache();
		$swept     = [];

		foreach ( $rows as $name ) {
			$name      = (string) $name;
			$transient = substr( $name, strlen( '_transient_' ) );
			$swept[]   = $name;
			$swept[]   = '_transient_timeout_' . $transient;

			wp_cache_delete( $name, 'options' );
			wp_cache_delete( '_transient_timeout_' . $transient, 'options' );

			if ( $ext_cache ) {
				wp_cache_delete( $transient, 'transient' );
			}
		}

		wp_cache_delete( 'alloptions', 'options' );
		\PerfLocale\Database\NotOptions::unlist( $swept );
	}
}
