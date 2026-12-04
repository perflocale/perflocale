<?php
/**
 * Characters-per-minute pacing of provider requests, and the growing wait after a 429 without Retry-After.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One transient per provider: its sends of the last minute and how many 429s without Retry-After came in a row.
 * Loaded by make_request() in jobs and when pacing is on. A failed read paces less; it never grants access.
 */
final class ProviderPace {
	/**
	 * Lowest and highest characters per minute the setting stores; 0 is off.
	 */
	public const MIN = 1000;
	public const MAX = 10000000;

	/**
	 * First wait after a 429 without Retry-After in a job, doubled for each further one in a row.
	 */
	public const STRIKE_WAIT = 30;

	/**
	 * 429s without Retry-After in a row a job waits for; after them each one fails as before (breaker record).
	 */
	public const MAX_STRIKES = 6;

	/**
	 * Seconds a run of 429s is remembered without a new one.
	 */
	private const STRIKE_TTL = 3600;

	/**
	 * The window the limit counts in, in seconds.
	 */
	private const WINDOW = 60;

	/**
	 * Most sends kept for the window; dropping older ones only paces less.
	 */
	private const LOG_MAX = 200;

	/**
	 * Transient name prefix, followed by the provider id.
	 */
	private const PREFIX = 'perflocale_mt_pace_';

	/**
	 * The stored characters per minute: 0 (off) or MIN to MAX.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function value( mixed $value ): int {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}

		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 1 ) {
			return 0;
		}

		return (int) max( self::MIN, min( self::MAX, (float) $value ) );
	}

	/**
	 * Whether this run may wait before a request: WP-CLI, a worker job or a resumable slice, never an interactive request.
	 *
	 * @return bool
	 */
	public static function waits(): bool {
		if ( CallDeadline::interactive() ) {
			return false;
		}

		return ( CallDeadline::$cli ?? 'cli' === PHP_SAPI ) || CallDeadline::resumable()
			|| ( class_exists( \PerfLocale\Background\WorkerRunner::class, false ) && \PerfLocale\Background\WorkerRunner::executing() );
	}

	/**
	 * Seconds until $chars fit the provider's last minute at $limit characters per minute (0: now). A send larger than
	 * the limit waits for an empty minute.
	 *
	 * @param string $provider Provider id.
	 * @param int    $chars    Characters to send.
	 * @param int    $limit    Characters per minute.
	 * @param float  $now      Unix time.
	 * @return float
	 */
	public static function wait( string $provider, int $chars, int $limit, float $now ): float {
		$log  = self::read( $provider, $now )['log'];
		$used = array_sum( array_column( $log, 1 ) );
		$free = $now;

		foreach ( $log as [ $at, $sent ] ) {
			if ( $used + $chars <= $limit ) {
				break;
			}

			$used -= $sent;
			$free  = $at + self::WINDOW;
		}

		return max( 0.0, $free - $now );
	}

	/**
	 * Record a send of $chars at $now in the provider's last minute.
	 *
	 * @param string $provider Provider id.
	 * @param int    $chars    Characters sent.
	 * @param float  $now      Unix time.
	 * @return void
	 */
	public static function sent( string $provider, int $chars, float $now ): void {
		$state          = self::read( $provider, $now );
		$state['log'][] = [ $now, max( 0, $chars ) ];
		$state['log']   = array_slice( $state['log'], -self::LOG_MAX );

		self::write( $provider, $state );
	}

	/**
	 * Count a 429 without Retry-After: the seconds to wait before the next try, null once MAX_STRIKES came in a row.
	 *
	 * @param string $provider Provider id.
	 * @param int    $cap      Longest wait in seconds.
	 * @param float  $now      Unix time.
	 * @return int|null
	 */
	public static function strike( string $provider, int $cap, float $now ): ?int {
		$state            = self::read( $provider, $now );
		$state['strikes'] = min( self::MAX_STRIKES + 1, $state['strikes'] + 1 );

		self::write( $provider, $state );

		return $state['strikes'] > self::MAX_STRIKES ? null : (int) min( max( 1, $cap ), self::STRIKE_WAIT * ( 2 ** ( $state['strikes'] - 1 ) ) );
	}

	/**
	 * An answered request ends a run of 429s.
	 *
	 * @param string $provider Provider id.
	 * @param float  $now      Unix time.
	 * @return void
	 */
	public static function answered( string $provider, float $now ): void {
		$state = self::read( $provider, $now );

		if ( $state['strikes'] > 0 ) {
			$state['strikes'] = 0;
			self::write( $provider, $state );
		}
	}

	/**
	 * The provider's state: its sends of the last minute, oldest first, and its 429s in a row. A missing, unreadable
	 * or malformed state is an empty minute with no 429s.
	 *
	 * @param string $provider Provider id.
	 * @param float  $now      Unix time.
	 * @return array{log: list<array{0: float, 1: int}>, strikes: int}
	 */
	private static function read( string $provider, float $now ): array {
		$stored  = get_transient( self::PREFIX . sanitize_key( $provider ) );
		$stored  = is_array( $stored ) ? $stored : [];
		$log     = [];
		$strikes = is_int( $stored['strikes'] ?? null ) ? $stored['strikes'] : 0;

		foreach ( is_array( $stored['log'] ?? null ) ? $stored['log'] : [] as $send ) {
			$at    = is_array( $send ) && is_numeric( $send[0] ?? null ) ? (float) $send[0] : null;
			$chars = is_array( $send ) && is_int( $send[1] ?? null ) ? $send[1] : null;

			// Only sends of the last minute count; one from the future is a moved clock, not a pace.
			if ( null !== $at && null !== $chars && $at > $now - self::WINDOW && $at <= $now + 1 ) {
				$log[] = [ $at, max( 0, $chars ) ];
			}
		}

		usort( $log, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		return [
			'log'     => array_slice( $log, -self::LOG_MAX ),
			'strikes' => max( 0, min( self::MAX_STRIKES + 1, $strikes ) ),
		];
	}

	/**
	 * Store the state as long as it matters: a minute for the sends, STRIKE_TTL for a run of 429s.
	 *
	 * @param string                                                  $provider Provider id.
	 * @param array{log: list<array{0: float, 1: int}>, strikes: int} $state    State.
	 * @return void
	 */
	private static function write( string $provider, array $state ): void {
		set_transient( self::PREFIX . sanitize_key( $provider ), $state, $state['strikes'] > 0 ? self::STRIKE_TTL : self::WINDOW + 5 );
	}
}
