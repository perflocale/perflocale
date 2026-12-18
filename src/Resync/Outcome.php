<?php
/**
 * The outcome of one pair.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What PairRunner::run() did for one (source, language) pair, with the figures a run result sums up.
 */
final class Outcome {

	/**
	 * Seconds before a job looks again at a breaker with no cooldown left (half-open, probed elsewhere).
	 */
	public const BREAKER_RECHECK = 30;

	/**
	 * Constructor.
	 *
	 * @param string             $status         applied, held, unchanged, outdated (nothing to write; the sync stays incomplete), confirmed, held_same, skipped_decided, missing, empty, target_gone, no_source, out_of_scope, skipped_permission, forbidden, no_base, unsupported, compose_error, needs_estimate, mt_unavailable (nothing written), limit, failed, stale, busy or unavailable.
	 * @param string             $reason         Why: the policy's reason for a held change, the engine's reason for an error, '' otherwise.
	 * @param int                $translation_id The translation, 0 when none was resolved.
	 * @param int                $change_id      The applied or held row, 0 when none.
	 * @param string             $decision       The policy's decision, '' when none was taken.
	 * @param array<string, int> $counts         The proposal's counts.
	 * @param array<int, string> $flags          The proposal's flags.
	 * @param int                $mt_chars       Characters sent to machine translation.
	 * @param int                $mt_requests    Provider requests made.
	 * @param string             $mt_unavailable Why MT was unavailable to a pair that needed it (mt_disabled, no_capability, no_provider); '' otherwise.
	 * @param int                $retry_at       Unix time a `deferred` / `provider_wait` pair may be sent again; 0 otherwise.
	 * @phpstan-param list<string> $flags
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $reason = '',
		public readonly int $translation_id = 0,
		public readonly int $change_id = 0,
		public readonly string $decision = '',
		public readonly array $counts = [],
		public readonly array $flags = [],
		public readonly int $mt_chars = 0,
		public readonly int $mt_requests = 0,
		public readonly string $mt_unavailable = '',
		public readonly int $retry_at = 0
	) {}

	/**
	 * This outcome carrying at least a spend already made ({@see UnitTranslator::$sent}): a paid call is counted on every exit.
	 *
	 * @since 1.0.8.2
	 * @param int $chars    Characters sent.
	 * @param int $requests Requests made.
	 * @return self
	 */
	public function with_spend( int $chars, int $requests ): self {
		if ( $chars <= $this->mt_chars && $requests <= $this->mt_requests ) {
			return $this;
		}

		return new self( $this->status, $this->reason, $this->translation_id, $this->change_id, $this->decision, $this->counts, $this->flags, max( $chars, $this->mt_chars ), max( $requests, $this->mt_requests ), $this->mt_unavailable, $this->retry_at );
	}

	/**
	 * A provider failure a resumable job waits out (open breaker, rate-limit or pacing wait) as `deferred` /
	 * `provider_wait`; null when it is a failure (no such job, or the breaker opened for a refused key).
	 *
	 * @since 1.0.8.1
	 * @param \Throwable $e              What the provider call threw.
	 * @param int        $translation_id The translation, 0 when none.
	 * @param int        $mt_chars       Characters sent before it.
	 * @param int        $mt_requests    Requests made before it.
	 * @return self|null
	 */
	public static function provider_wait( \Throwable $e, int $translation_id, int $mt_chars = 0, int $mt_requests = 0 ): ?self {
		if ( ! \PerfLocale\MachineTranslation\CallDeadline::resumable() ) {
			return null;
		}

		if ( $e instanceof \PerfLocale\Concurrency\BreakerOpenException ) {
			$status = \PerfLocale\Concurrency\Breaker::status( $e->get_breaker_key() );

			if ( 'auth' === ( $status['reason'] ?? '' ) ) {
				return null;
			}

			// A half-open breaker another request probes has no cooldown left: look again after BREAKER_RECHECK.
			$at = time() + max( self::BREAKER_RECHECK, \PerfLocale\Util\Scalar::int( $status['cooldown_remaining'] ?? 0 ) );
		} elseif ( $e instanceof \PerfLocale\MachineTranslation\DeadlineReachedException && $e->paced() && '' === $e->job_stop() ) {
			$at = max( time() + 1, $e->retry_at() );
		} else {
			return null;
		}

		// The site's own pacing is flagged: it never counts toward ContentResyncJob::MAX_PROVIDER_WAITS.
		$flags = $e instanceof \PerfLocale\MachineTranslation\DeadlineReachedException && $e->pacing() ? [ 'pacing' ] : [];

		return new self( 'deferred', 'provider_wait', $translation_id, 0, '', [], $flags, $mt_chars, $mt_requests, '', $at );
	}

	/**
	 * Whether the translation was written.
	 *
	 * @return bool
	 */
	public function wrote(): bool {
		return 'applied' === $this->status;
	}

	/**
	 * Whether a change row was recorded (applied or held).
	 *
	 * @return bool
	 */
	public function recorded(): bool {
		return 'applied' === $this->status || 'held' === $this->status;
	}
}
