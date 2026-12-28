<?php
/**
 * The found-rows count store: which requests may store, and the write; loaded on a cache miss only.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Frontend\HreflangStoreProof;
use PerfLocale\Router\LanguageRouter;
use PerfLocale\Router\UrlConverter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes PostQueryFilter's found-rows entries for the canonical listing only.
 */
final class FoundRowsStore {

	/**
	 * PostQueryFilter's found-rows cache group.
	 *
	 * @var string
	 */
	private const FOUND_ROWS_GROUP = 'perflocale_found_rows';

	/**
	 * Store entries when may_store() admits this request.
	 *
	 * @param \WP_Query          $query   This request's main query.
	 * @param CacheManager       $cache   Cache manager.
	 * @param array<string, int> $entries Value by key in the found-rows group.
	 * @return void
	 */
	public static function store( \WP_Query $query, CacheManager $cache, array $entries ): void {
		if ( [] !== $entries && self::may_store( $query ) ) {
			self::write( $cache, $entries );
		}
	}

	/**
	 * Whether this request may store found-rows entries: the optimized main listing at its own URL (HreflangStoreProof).
	 * Elsewhere visitor-chosen vars (author=-N, cat=-a,-b) would store an entry per value, so those requests only count.
	 *
	 * @param \WP_Query $query This request's main query.
	 * @return bool
	 */
	public static function may_store( \WP_Query $query ): bool {
		if ( ! $query->get( 'perflocale_optimize_found_rows' ) || ! $query->is_main_query() ) {
			return false;
		}

		$plugin    = \PerfLocale\Plugin::get_instance();
		$converter = $plugin->has( 'url_converter' ) ? $plugin->get( 'url_converter' ) : null;
		$router    = $plugin->has( 'router' ) ? $plugin->get( 'router' ) : null;

		if ( ! $converter instanceof UrlConverter || ! $router instanceof LanguageRouter ) {
			return false;
		}

		require_once dirname( __DIR__ ) . '/Frontend/HreflangStoreProof.php';

		return HreflangStoreProof::may_store_counts( $converter, $router->get_current_slug() );
	}

	/**
	 * Store found-rows entries for an hour.
	 * Without an object cache: one upsert of the exact rows set_transient() writes (value + timeout, not autoloaded).
	 *
	 * @param CacheManager       $cache   Cache manager.
	 * @param array<string, int> $entries Value by key in the found-rows group.
	 * @return void
	 */
	private static function write( CacheManager $cache, array $entries ): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		if ( wp_using_ext_object_cache() ) {
			foreach ( $entries as $key => $value ) {
				$cache->set( (string) $key, $value, HOUR_IN_SECONDS, self::FOUND_ROWS_GROUP );
			}

			return;
		}

		$expires   = (string) ( time() + HOUR_IN_SECONDS );
		$row_count = 0;
		$args      = [ $wpdb->options ];
		$written   = [];

		foreach ( $entries as $key => $value ) {
			$name = $cache->derive_transient_key( (string) $key, self::FOUND_ROWS_GROUP );
			$rows = [
				'_transient_' . $name         => (string) maybe_serialize( [ 'v' => $value ] ),
				'_transient_timeout_' . $name => $expires,
			];

			$cache->set_static( (string) $key, $value, self::FOUND_ROWS_GROUP );

			foreach ( $rows as $option => $option_value ) {
				++$row_count;
				$written[ $option ] = $option_value;
				array_push( $args, $option, $option_value );
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One (%s, %s, 'off') tuple per row, all values bound; the table name through %i.
		$sql = $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES ' . implode( ', ', array_fill( 0, $row_count, "(%s, %s, 'off')" ) ) . ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)', ...$args );

		if ( null === $sql ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above.
		$wpdb->query( $sql );

		// Written without update_option(): sync the options cache and its negative cache.
		foreach ( $written as $option => $option_value ) {
			wp_cache_set( $option, $option_value, 'options' );
		}

		// Read-only gate: NotOptions loads only when a written row is listed.
		$listed = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $listed ) && [] !== array_intersect_key( $listed, $written ) ) {
			\PerfLocale\Database\NotOptions::unlist( array_keys( $written ) );
		}
	}
}
