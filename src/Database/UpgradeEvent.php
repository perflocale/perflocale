<?php
/**
 * Starts a pending upgrade on a site that only visitors open.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

use PerfLocale\Router\SiteLocaleFlush;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A page view queues one cron event; the event runs this site's upgrade and the rewrite flush it asks for.
 *
 * Bootstrap loads it only while the autoloaded version rows differ from the code.
 *
 * @since 1.0.8.3
 * @internal
 */
final class UpgradeEvent {

	/** The cron event (argument: the code's version, so a new release never waits behind an old event; core cron only: Action Scheduler may be missing or stuck). */
	public const HOOK = 'perflocale_upgrade';

	/** Failed tries after which the next ones run once a day. */
	private const MAX_TRIES = 24;

	/**
	 * Bind the event while the site is behind the code; nothing after a downgrade.
	 *
	 * @param array<array-key, mixed> $options The autoloaded options.
	 * @return void
	 */
	public static function register( array $options ): void {
		// A schema row that is not autoloaded is unknown, not behind.
		if ( self::behind( $options + [ 'perflocale_db_version' => self::db_version() ] ) ) {
			add_action( self::HOOK, [ self::class, 'run' ] );
			// After the services boot (0), before core spawns cron: this page view can also start it.
			add_action( 'init', [ self::class, 'queue' ], 1 );
		}
	}

	/**
	 * Queue the event unless one is queued for this version, the database is current (an old cached version), or Migrator
	 * is loaded: admin, REST and WP-CLI requests run the tasks themselves (a guest's leaves a schema step to a page view).
	 *
	 * @return void
	 */
	public static function queue(): void {
		if ( ! class_exists( Migrator::class, false ) ) {
			self::arm();
		}
	}

	/**
	 * Queue the event unless one is queued for this version or the database is current.
	 *
	 * @return void
	 */
	public static function arm(): void {
		if ( ! wp_installing() && false === wp_next_scheduled( self::HOOK, [ self::version() ] ) && true === self::pending() ) {
			// Another version's event may still wait for its daily try.
			wp_unschedule_hook( self::HOOK );
			wp_schedule_single_event( time(), self::HOOK, [ self::version() ] );
		}
	}

	/**
	 * The event: one try. The next one is queued first, so a killed run is not the last.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( false === wp_next_scheduled( self::HOOK, [ self::version() ] ) ) {
			wp_schedule_single_event( time() + self::delay(), self::HOOK, [ self::version() ] );
		}

		if ( UpgradeRunner::files_complete() && true === self::pending() ) {
			self::upgrade();
		}

		if ( false === self::pending() ) {
			wp_unschedule_hook( self::HOOK );
		}
	}

	/**
	 * The schema step, the upgrade tasks and the rewrite flush they ask for.
	 *
	 * @return void
	 */
	private static function upgrade(): void {
		// Owed before the first try starts: a run killed before the `rewrite` task leaves the flush to the next request.
		if ( self::version() !== ( self::entry( 'update' )['target'] ?? '' ) ) {
			update_option( 'perflocale_flush_rules', 1, true );
		}

		UpgradeRunner::pending( 'schema', false );
		UpgradeRunner::pending( 'update', null );

		$due = get_option( 'perflocale_flush_rules' );

		// Here, or the next visitor pays for it on init.
		if ( $due && is_scalar( $due ) ) {
			SiteLocaleFlush::flagged( (string) $due );
		}
	}

	/**
	 * What UpgradeRunner stored for a scope's tries; nothing when they were another version's.
	 *
	 * @param string $scope 'schema' or 'update'.
	 * @return array<array-key, mixed>
	 */
	private static function entry( string $scope ): array {
		$state = get_option( UpgradeRunner::STATE_OPTION );

		$entry = is_array( $state ) && is_array( $state[ $scope ] ?? null ) ? $state[ $scope ] : [];

		return self::version() === ( $entry['target'] ?? self::version() ) ? $entry : [];
	}

	/**
	 * Seconds to the try after this one: just past the runner's own backoff; a day after MAX_TRIES or a stopped step.
	 *
	 * @return int
	 */
	private static function delay(): int {
		$tries = 1;

		foreach ( [ 'schema', 'update' ] as $scope ) {
			$entry = self::entry( $scope );
			$tries = max( $tries, isset( $entry['manual'] ) ? self::MAX_TRIES : 1 + Scalar::int( $entry['attempts'] ?? 0 ) );
		}

		return $tries >= self::MAX_TRIES ? DAY_IN_SECONDS : 60 + max( 300, UpgradeRunner::delay( $tries ) );
	}

	/**
	 * The code's version.
	 *
	 * @return string
	 */
	private static function version(): string {
		return Scalar::str( constant( 'PERFLOCALE_VERSION' ) );
	}

	/**
	 * The code's schema version.
	 *
	 * @return int
	 */
	private static function db_version(): int {
		return Scalar::int( constant( 'PERFLOCALE_DB_VERSION' ) );
	}

	/**
	 * Whether these option rows are older than the code; a site without a version row was never set up.
	 *
	 * @param array<array-key, mixed> $rows Option name => value.
	 * @return bool
	 */
	private static function behind( array $rows ): bool {
		$version = Scalar::str( $rows['perflocale_version'] ?? '' );

		return '' !== $version && ( version_compare( $version, self::version(), '<' ) || Scalar::int( $rows['perflocale_db_version'] ?? 0 ) < self::db_version() );
	}

	/**
	 * Whether the stored rows are older than the code; null when they could not be read. When not, the cached copies
	 * that sent the request here are dropped.
	 *
	 * @return bool|null
	 */
	private static function pending(): ?bool {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// As UpgradeRunner::stored(): a replica may not have the version just written.
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached copy may be old.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name IN ( %s, %s )', $wpdb->options, 'perflocale_version', 'perflocale_db_version' ), ARRAY_A );

		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		if ( self::behind( array_column( $rows, 'option_value', 'option_name' ) ) ) {
			return true;
		}

		foreach ( [ 'alloptions', 'perflocale_version', 'perflocale_db_version' ] as $key ) {
			wp_cache_delete( $key, 'options' );
		}

		return false;
	}
}
