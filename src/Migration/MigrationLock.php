<?php
/**
 * One lock shared by every import from WPML, Polylang and TranslatePress.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Migration;

use PerfLocale\Background\JobLock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets only one import (any source, CLI, inline or job) run at a time on a blog, and none beside a data import.
 *
 * Two imports at once split translation sets over several groups; the lock is per blog (options table).
 * Lifetimes, heartbeat and loss: docs-ai/11-code-rationale.md, "MigrationLock: lifetime and lost lock".
 */
final class MigrationLock {

	/**
	 * JobLock type key.
	 */
	public const TYPE = 'migration_import';

	/**
	 * Lock lifetime after the last heartbeat, in seconds.
	 */
	public const HEARTBEAT_TTL = 900;

	/**
	 * Lock lifetime for an import without a heartbeat, in seconds.
	 */
	public const DEFAULT_TTL = 4 * HOUR_IN_SECONDS;

	/**
	 * Minimum seconds between two heartbeat writes.
	 */
	private const HEARTBEAT_INTERVAL = 30;

	/**
	 * Blog ids whose lock this process holds.
	 *
	 * @var array<int, true>
	 */
	private static array $held = [];

	/**
	 * Whether the shutdown release is registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Run an import while holding the lock.
	 *
	 * `$import` gets a heartbeat to call after each batch; it throws once the lock is lost.
	 * Never exit inside `$import` (WP_CLI::error(), wp_die()): exit skips `finally`.
	 *
	 * @template T
	 * @param callable(callable():void):T $import    The import.
	 * @param bool                        $heartbeat Whether `$import` calls the heartbeat.
	 * @return T
	 * @throws MigrationLockedException When another migration or a data import runs, or from the heartbeat when the import lost it.
	 */
	public static function run( callable $import, bool $heartbeat = false ): mixed {
		$ttl = $heartbeat ? self::HEARTBEAT_TTL : self::DEFAULT_TTL;

		if ( ! JobLock::acquire_type( self::TYPE, $ttl ) ) {
			throw new MigrationLockedException( esc_html( self::locked_message() ) );
		}

		$blog_id                = get_current_blog_id();
		self::$held[ $blog_id ] = true;

		if ( ! self::$shutdown_registered ) {
			register_shutdown_function( [ self::class, 'release_held' ] );
			self::$shutdown_registered = true;
		}

		$last = time();
		$beat = static function () use ( &$last ): void {
			$now = time();

			if ( $now - $last < self::HEARTBEAT_INTERVAL ) {
				return;
			}

			// $last stays put on a lost lock, so every later heartbeat of the run throws too.
			if ( ! JobLock::refresh_type( self::TYPE, self::HEARTBEAT_TTL ) ) {
				throw new MigrationLockedException( esc_html( self::lost_message() ) );
			}

			$last = $now;
		};

		try {
			// A data import holds its own lock (an unread one counts as held); it asks for this one too, so never both
			// run. A URL-slug write holds it briefly: three tries, a second apart.
			for ( $try = 1; \PerfLocale\Admin\ImportLock::running(); ++$try ) {
				if ( $try >= 3 ) {
					throw new MigrationLockedException( esc_html( self::locked_message( \PerfLocale\Concurrency\Lock::remaining( \PerfLocale\Admin\ImportLock::OPTION_LOCK ) ?? 0 ) ) );
				}

				sleep( 1 );
			}

			return $import( $beat );
		} finally {
			JobLock::release_type( self::TYPE );
			unset( self::$held[ $blog_id ] );
		}
	}

	/**
	 * Seconds until the lock expires, or 0 when no import holds it; 1 when the read failed (counts as held). Read past
	 * the options cache: the row is written with raw SQL.
	 *
	 * @return int
	 */
	public static function seconds_remaining(): int {
		$wpdb = \PerfLocale\Admin\Typed::wpdb();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::option_name() ) );

		if ( '' !== $wpdb->last_error ) {
			return 1;
		}

		return self::remaining_of( is_string( $stored ) ? $stored : null );
	}

	/**
	 * The lock's option name.
	 *
	 * @return string
	 */
	public static function option_name(): string {
		return JobLock::TYPE_PREFIX . self::TYPE;
	}

	/**
	 * Seconds left on the lock option's stored value.
	 *
	 * @param string|null $stored The option's value (null: no row).
	 * @return int
	 */
	public static function remaining_of( ?string $stored ): int {
		if ( null === $stored || '' === $stored ) {
			return 0;
		}

		return max( 0, (int) strtok( $stored, '|' ) - time() );
	}

	/**
	 * The message shown when an import is refused because another one runs.
	 *
	 * @param int|null $seconds Seconds the other one's lock has left; null: this lock's.
	 * @return string
	 */
	public static function locked_message( ?int $seconds = null ): string {
		$minutes = max( 1, (int) ceil( ( $seconds ?? self::seconds_remaining() ) / MINUTE_IN_SECONDS ) );

		return sprintf(
			/* translators: %d: minutes until the lock of an import that stopped unexpectedly expires */
			_n(
				'Another import is already running. Try again when it has finished. If it stopped unexpectedly, it is released within %d minute.',
				'Another import is already running. Try again when it has finished. If it stopped unexpectedly, it is released within %d minutes.',
				$minutes,
				'perflocale'
			),
			$minutes
		);
	}

	/**
	 * The message of an import stopped because its lock was lost.
	 *
	 * @return string
	 */
	public static function lost_message(): string {
		return __( 'The import stopped because another import took over its lock, or the lock was removed, while it was running. What it imported so far is kept. Run the import again when no other import is running; what is already imported is skipped.', 'perflocale' );
	}

	/**
	 * Release the lock of an import that did not reach its `finally`.
	 *
	 * Shutdown function. JobLock releases only the value this process stamped, never a taken-over lock.
	 *
	 * @return void
	 */
	public static function release_held(): void {
		$blog_id = get_current_blog_id();

		if ( isset( self::$held[ $blog_id ] ) ) {
			JobLock::release_type( self::TYPE );
			unset( self::$held[ $blog_id ] );
		}
	}
}
