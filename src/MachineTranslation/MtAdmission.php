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

		if ( $chars > 0 && $budget->would_exceed( $chars ) ) {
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
	 * @throws NotSentException When the cap would be passed or could not be counted; $call is not run then.
	 * @throws \RuntimeException What $call throws (a provider failure, DeadlineReachedException).
	 */
	public static function call( MtBudget $budget, ProviderInterface $provider, int $chars, callable $call ): mixed {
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
