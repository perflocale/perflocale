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
		$base  = MultiCurrency::base_code( $base );

		foreach ( '' !== $base && is_array( $currencies ) ? $currencies : [] as $slug => $data ) {
			$for = self::unpriced_for( $data, sanitize_key( (string) $slug ), $base, $rates, $last );

			if ( null !== $for && '' !== $for && $for !== $base ) {
				$codes[ MultiCurrency::row_code( (array) $data ) ] = $for;
			}
		}

		return $codes;
	}

	/**
	 * For a row MultiCurrency::row_rate() leaves unpriced: the store currency its number was set for ('' when none
	 * or invalid); null when the row is priced or has no currency.
	 *
	 * @param mixed  $data  Stored currency row.
	 * @param string $slug  Language slug.
	 * @param string $base  Store currency (MultiCurrency::base_code()).
	 * @param mixed  $rates Synced rates, [] with auto-sync off.
	 * @param mixed  $last  Last-sync record, [] with auto-sync off.
	 * @return string|null
	 */
	public static function unpriced_for( mixed $data, string $slug, string $base, mixed $rates, mixed $last ): ?string {
		if ( ! is_array( $data ) || '' === MultiCurrency::row_code( $data ) || null !== MultiCurrency::row_rate( $data, $slug, $base, true, $rates, $last ) ) {
			return null;
		}

		return null !== MultiCurrency::usable_rate( $data['exchange_rate'] ?? null ) ? MultiCurrency::base_code( $data['base_currency'] ?? null ) : '';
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
