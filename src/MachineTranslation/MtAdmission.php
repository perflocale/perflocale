<?php
/**
 * Service-side admission of a provider call under the monthly MT cap.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Before a provider call: a read-only pre-check; then any provider that is not built in is admitted, with one
 * conditional write, the exact text handed to it (a built-in provider admits each attempt in its transport).
 *
 * @since 1.0.8.1
 */
final class MtAdmission {

	/**
	 * Provider calls made in this request (calls()); a run's spend counts only calls that reached the provider.
	 *
	 * @var int
	 */
	private static int $calls = 0;

	/**
	 * The built-in providers, by exact class (a subclass is someone else's code).
	 */
	private const BUILT_IN = [
		Provider\DeepLProvider::class          => true,
		Provider\GoogleProvider::class         => true,
		Provider\MicrosoftProvider::class      => true,
		Provider\LibreTranslateProvider::class => true,
		Provider\ExternalAgencyProvider::class => true,
		Provider\WpAiClientProvider::class     => true,
	];

	/**
	 * The read-only pre-check of a call handed $chars characters; the budget it returns is the one call() admits on.
	 *
	 * @param Settings          $settings Settings.
	 * @param ProviderInterface $provider Provider about to be called.
	 * @param int               $chars    Characters handed to it (the masked text plus any billed context).
	 * @return MtBudget
	 * @throws NotSentException When the cap would be passed or could not be read.
	 */
	public static function check( Settings $settings, ProviderInterface $provider, int $chars ): MtBudget {
		$budget = MtBudget::of( $settings, $provider->get_id() );

		AbstractProvider::refuse_unread( $budget );

		if ( $chars > 0 && $budget->would_exceed( $chars, $unread ) ) {
			if ( $unread ) {
				NotSentException::refuse_unread();
			}

			$budget->limit_reached();

			throw new NotSentException( esc_html( AbstractProvider::over_cap( $chars, $budget->limit ) ) );
		}

		return $budget;
	}

	/**
	 * Run the provider call check() passed: a provider that is not built in is admitted $chars first.
	 *
	 * @template T
	 * @param MtBudget          $budget   check()'s budget.
	 * @param ProviderInterface $provider Provider called.
	 * @param int               $chars    check()'s characters.
	 * @param callable(): T     $call     The provider call.
	 * @return T What $call returns.
	 * @throws NotSentException When the cap would be passed or could not be counted (counted only after a send).
	 * @throws \PerfLocale\Concurrency\BreakerOpenException When the provider's breaker is open (counted only after a send).
	 * @throws \Throwable What $call throws (a provider failure, DeadlineReachedException), counted as a call.
	 */
	public static function call( MtBudget $budget, ProviderInterface $provider, int $chars, callable $call ): mixed {
		$sends = AbstractProvider::attempts();
		$ran   = false;

		try {
			$out = self::admitted(
				$budget,
				$provider,
				$chars,
				static function () use ( $call, &$ran ): mixed {
					$ran = true;

					return $call();
				}
			);
		} catch ( NotSentException | \PerfLocale\Concurrency\BreakerOpenException $e ) {
			// A refusal after a send is a paid call: a built-in admits each attempt, another provider cannot prove none went out.
			if ( $ran && ( ! isset( self::BUILT_IN[ $provider::class ] ) || AbstractProvider::attempts() > $sends ) ) {
				++self::$calls;
			}

			throw $e;
		} catch ( \Throwable $e ) {
			++self::$calls;

			throw $e;
		}

		++self::$calls;

		return $out;
	}

	/**
	 * Provider calls made in this request so far: refusals before any send excluded, failures included.
	 *
	 * @since 1.0.8.2
	 * @return int
	 */
	public static function calls(): int {
		return self::$calls;
	}

	/**
	 * The admitted call, uncounted (call() counts it).
	 *
	 * @template T
	 * @param MtBudget          $budget   check()'s budget.
	 * @param ProviderInterface $provider Provider called.
	 * @param int               $chars    check()'s characters.
	 * @param callable(): T     $call     The provider call.
	 * @return T
	 */
	private static function admitted( MtBudget $budget, ProviderInterface $provider, int $chars, callable $call ): mixed {
		if ( $chars <= 0 || isset( self::BUILT_IN[ $provider::class ] ) ) {
			return $call();
		}

		if ( $provider instanceof AbstractProvider ) {
			return AbstractProvider::prepaid( $provider, $budget, $chars, $call );
		}

		AbstractProvider::admit_in( $budget, $chars );

		return $call();
	}
}
