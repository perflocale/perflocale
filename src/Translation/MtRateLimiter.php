<?php
/**
 * Machine-translation rate admission.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Concurrency\Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place that admits machine-translation requests, so every entry point shares the per-user and site budgets.
 *
 * The admit() call is not a query: it increments both counters when it allows, so call it once per request,
 * right before the request proceeds.
 */
final class MtRateLimiter {

	/**
	 * Transient key prefix for the per-user window; renaming it would hand every user a fresh window.
	 */
	private const USER_KEY_PREFIX = 'perflocale_mt_rl_';

	/** Transient key for the site-wide window. */
	private const SITE_KEY = 'perflocale_mt_rl_site';

	/**
	 * Lock name serialising the read-check-write; global, not per-user, because the site counter needs it too.
	 */
	private const LOCK_NAME = 'mt_rl_global';

	/** Seconds the lock may be held. */
	private const LOCK_TTL = 5;

	/**
	 * The stored window when well formed and unexpired (int count >= 0, plausible int start), else a fresh one.
	 *
	 * @param mixed $stored Raw transient value.
	 * @param int   $now    Current timestamp.
	 * @param int   $window Window length in seconds.
	 * @return array{count: int, window_start: int}
	 */
	private static function sane_window( $stored, int $now, int $window ): array {
		$fresh = [
			'count'        => 0,
			'window_start' => $now,
		];

		if ( ! is_array( $stored ) || ! isset( $stored['count'], $stored['window_start'] ) ) {
			return $fresh;
		}

		$count = $stored['count'];
		$start = $stored['window_start'];

		// is_int, not is_numeric: this class never writes "5" or 5.0, so those are corruption.
		if ( ! is_int( $count ) || $count < 0 || ! is_int( $start ) ) {
			return $fresh;
		}

		// A start in the future or not above 0 is not one this code wrote.
		if ( $start > $now || $start <= 0 ) {
			return $fresh;
		}

		if ( $now - $start >= $window ) {
			return $fresh;
		}

		return [
			'count'        => $count,
			'window_start' => $start,
		];
	}

	/**
	 * Whether the last database statement failed (a transient read that went to its option row).
	 *
	 * @return bool
	 */
	private static function db_failed(): bool {
		global $wpdb;

		return $wpdb instanceof \wpdb && '' !== (string) $wpdb->last_error;
	}

	/**
	 * The refusal when the counters could not be read or written.
	 *
	 * @return \WP_Error
	 */
	private static function unavailable(): \WP_Error {
		return new \WP_Error(
			'rate_limit_unavailable',
			__( 'The machine translation rate limit could not be checked, so nothing was sent. Retry shortly.', 'perflocale' ),
			[
				'status'      => 429,
				'retry_after' => 2,
			]
		);
	}

	/**
	 * Decide whether one MT request may proceed, and count it if so.
	 *
	 * @param int $user_id Acting user.
	 * @return \WP_Error|null WP_Error when refused (429; `retry_after`: seconds), null when admitted.
	 */
	public static function admit( int $user_id ): ?\WP_Error {
		if ( $user_id <= 0 ) {
			// Callers' permission gates run first; no user means nothing to count.
			return null;
		}

		/**
		 * Filter the per-user hourly MT request ceiling.
		 * A value that is not a whole number of 1 or more keeps the default.
		 *
		 * @hook perflocale/mt/rate_limit
		 * @param int $limit Max requests per hour per user. Default 500.
		 */
		$limit = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/mt/rate_limit', 500 ), 500, false );

		/**
		 * Filter the site-wide hourly MT request ceiling, summed over all users; 0 disables it.
		 * A value that is not a whole number of 0 or more keeps the default.
		 *
		 * @hook perflocale/mt/rate_limit_site
		 * @param int $limit Max requests per hour, summed across all users. Default 5000.
		 */
		$site_limit = \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/mt/rate_limit_site', 5000 ), 5000, true );

		if ( $limit <= 0 && $site_limit <= 0 ) {
			return null; // Both caps disabled - no throttling.
		}

		$window   = HOUR_IN_SECONDS;
		$key      = self::USER_KEY_PREFIX . $user_id;
		$site_key = self::SITE_KEY;

		$result = Lock::with(
			self::LOCK_NAME,
			self::LOCK_TTL,
			static function () use ( $key, $site_key, $limit, $site_limit, $window ): \WP_Error|bool {
				$now = time();

				// A failed read is no fresh window: refused. $failed: the query reported an error (wpdb last_error);
				// null: an absent-looking counter whose options row could not be read (CODING-RULES A).
				$failed    = false;
				$user_read = self::counter( $key, $failed );
				$site_read = self::counter( $site_key, $failed );

				if ( null === $user_read || null === $site_read ) {
					return new \WP_Error(
						'rate_limit_unreadable',
						esc_html__( 'Machine translation rate-limit check could not read its counters. Retry shortly.', 'perflocale' ),
						[
							'status'      => 429,
							'retry_after' => 2,
						]
					);
				}

				if ( $failed ) {
					return self::unavailable();
				}

				// A corrupt window is reset and counted from zero, never compared or incremented as it is.
				$state      = self::sane_window( $user_read[0], $now, $window );
				$site_state = self::sane_window( $site_read[0], $now, $window );

				if ( $limit > 0 && (int) $state['count'] >= $limit ) {
					$retry_after = max( 1, $window - ( $now - (int) $state['window_start'] ) );

					return new \WP_Error(
						'rate_limited',
						sprintf(
							/* translators: 1: request limit, 2: retry-after seconds */
							__( 'Machine translation rate limit reached (%1$d/hour). Try again in %2$d seconds.', 'perflocale' ),
							$limit,
							$retry_after
						),
						[
							'status'      => 429,
							'retry_after' => $retry_after,
						]
					);
				}

				if ( $site_limit > 0 && (int) $site_state['count'] >= $site_limit ) {
					$retry_after = max( 1, $window - ( $now - (int) $site_state['window_start'] ) );

					return new \WP_Error(
						'rate_limited_site',
						sprintf(
							/* translators: 1: site-wide request limit, 2: retry-after seconds */
							__( 'Site-wide machine translation rate limit reached (%1$d/hour total). Try again in %2$d seconds.', 'perflocale' ),
							$site_limit,
							$retry_after
						),
						[
							'status'      => 429,
							'retry_after' => $retry_after,
						]
					);
				}

				++$state['count'];
				++$site_state['count'];

				// TTL past the window so the transient lasts until roll-over; sane_window() handles expiry. A window started
				// on an external-cache miss is added, never set, so a counter the miss hid (or a cache that is down) refuses.
				$ext  = wp_using_ext_object_cache();
				$user = false === $user_read[0] && $ext ? self::add( $key, $state, $window ) : set_transient( $key, $state, $window + 60 );
				$site = $user && ( false === $site_read[0] && $ext ? self::add( $site_key, $site_state, $window ) : set_transient( $site_key, $site_state, $window + 60 ) );

				// An uncounted request is refused (a resent write that matched 0 rows also lands here: counted, refused).
				if ( ! $site ) {
					return self::unavailable();
				}

				// Not null: Lock::with() returns null for a lock miss, so null would turn every success into a 429.
				return true;
			}
		);

		// Lock busy: fail closed, since an uncounted "allow" lets concurrent callers stampede past the cap.
		if ( null === $result ) {
			return new \WP_Error(
				'rate_limit_lock_busy',
				esc_html__( 'Machine translation rate-limit check is busy. Retry shortly.', 'perflocale' ),
				[
					'status'      => 429,
					'retry_after' => 2,
				]
			);
		}

		return $result instanceof \WP_Error ? $result : null;
	}

	/**
	 * A counter transient as [ value ]; null when its read failed. False from get_transient() is checked against the
	 * options row (a failed query also answers false), whose bytes are the counter when found; with an external object
	 * cache false stays a miss, which admit() never writes over.
	 *
	 * @param string $key    Transient name.
	 * @param bool   $failed Set when the transient read itself reported a database error.
	 * @return array{0: mixed}|null
	 */
	private static function counter( string $key, bool &$failed ): ?array {
		$value  = get_transient( $key );
		$failed = $failed || self::db_failed();

		if ( false !== $value || wp_using_ext_object_cache() ) {
			return [ $value ];
		}

		$row = \PerfLocale\Database\OptionRead::of( '_transient_' . $key );

		if ( $row->failed ) {
			return null;
		}

		return [ null === $row->bytes ? false : maybe_unserialize( $row->bytes ) ];
	}

	/**
	 * Add a counter where the external object cache holds none (as set_transient() stores it there); false when one
	 * exists or the cache is down.
	 *
	 * @param string                               $name   Transient name.
	 * @param array{count: int, window_start: int} $value  The new window.
	 * @param int                                  $window Window length in seconds.
	 * @return bool
	 */
	private static function add( string $name, array $value, int $window ): bool {
		return wp_cache_add( $name, $value, 'transient', $window + 60 );
	}
}
