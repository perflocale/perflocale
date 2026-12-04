<?php
/**
 * WooCommerce: exchange rates set for another store currency, for the admin notice and Site Health.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by the admin notice and Site Health only: MultiCurrency runs on every shop request.
 *
 * @since 1.0.8.1
 */
final class CurrencyRebased {

	/**
	 * Currencies whose rate was set for another store currency and that no synced rate prices (MultiCurrency::load_currencies()).
	 *
	 * @param mixed  $currencies wc_currencies.
	 * @param mixed  $rates      Synced rates (ExchangeRateSync::RATES_OPTION), [] with auto-sync off.
	 * @param mixed  $last       Last-sync record (ExchangeRateSync::LAST_SYNC_OPTION), [] with auto-sync off.
	 * @param string $base       Store currency now.
	 * @return array<string, string> Currency code => the store currency its rate was set for.
	 */
	public static function rebased_codes( mixed $currencies, mixed $rates, mixed $last, string $base ): array {
		$codes = [];

		foreach ( '' !== $base && is_array( $currencies ) ? $currencies : [] as $slug => $data ) {
			if ( ! is_array( $data ) || ! is_string( $data['currency_code'] ?? null ) || '' === $data['currency_code'] ) {
				continue;
			}

			$code     = sanitize_text_field( $data['currency_code'] );
			$row_base = MultiCurrency::row_base( $data, $base );

			if ( $code !== $base && $row_base !== $base && ( ! empty( $data['manual_rate'] ) || null === MultiCurrency::synced_rate( $rates, $last, sanitize_key( (string) $slug ), $code, $base ) ) ) {
				$codes[ $code ] = $row_base;
			}
		}

		return $codes;
	}

	/**
	 * The admin text for rebased_codes(): what the shopper sees and what to do.
	 *
	 * @param array<string, string> $rebased rebased_codes().
	 * @param string                $base    Store currency now.
	 * @return string Plain text.
	 */
	public static function rebased_text( array $rebased, string $base ): string {
		return sprintf(
			/* translators: 1: comma-separated currency codes, 2: the store currency (or currencies) the rates were set for, 3: the store currency now. */
			__( 'The exchange rates for %1$s were set when the store currency was %2$s. The store currency is now %3$s, so these languages show prices in %3$s. Enter their rates for %3$s in the PerfLocale currency settings and save.', 'perflocale' ),
			implode( ', ', array_keys( $rebased ) ),
			implode( ', ', array_unique( array_values( $rebased ) ) ),
			$base
		);
	}
}
