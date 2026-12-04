<?php
/**
 * Name step of new term siblings, shared by the taxonomy bulk tool and `wp perflocale terms reconcile`.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\MachineTranslation\TranslationService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local WordPress translation first, then batched MT; only for siblings the caller just inserted.
 *
 * @internal
 */
final class TermNames {

	/**
	 * Find a local WordPress translation for a string across all loaded text domains.
	 *
	 * A locale WordPress cannot switch to counts as a miss.
	 *
	 * @param string $text   Original text to translate.
	 * @param string $locale Target WordPress locale (e.g., 'de_DE', 'ar').
	 * @return string Translated text, or empty string if no local translation found.
	 */
	public static function local( string $text, string $locale ): string {
		// switch_to_locale() returns false without pushing a frame both when the locale is already
		// current and when it has no language pack; in the second case $l10n answers in the current
		// locale, and callers would save that as the target's title or name.
		$switched = switch_to_locale( $locale );

		if ( ! $switched && determine_locale() !== $locale ) {
			return '';
		}

		$result = '';

		global $l10n;

		if ( is_array( $l10n ) ) {
			foreach ( $l10n as $translations ) {
				$translated = is_object( $translations ) && method_exists( $translations, 'translate' ) ? $translations->translate( $text ) : '';

				if ( is_string( $translated ) && $translated !== $text && $translated !== '' ) {
					$result = $translated;
					break;
				}
			}
		}

		// Pop only a frame this call pushed.
		if ( $switched ) {
			restore_previous_locale();
		}

		return $result;
	}

	/**
	 * Batched MT rename, one call per (language, taxonomy, 50-term chunk); a refused chunk keeps its source names.
	 *
	 * @param array<array<array<int, string>>> $pending     Target slug => taxonomy => new term id => source name.
	 * @param TranslationService               $service     MT service.
	 * @param string                           $source_lang Source language slug.
	 * @param (callable(): bool)|null          $admit       Asked before each call; false sends nothing more.
	 * @return bool Whether any name was machine-translated.
	 */
	public static function machine( array $pending, TranslationService $service, string $source_lang, ?callable $admit = null ): bool {
		$used = false;

		foreach ( $pending as $lang_slug => $by_taxonomy ) {
			foreach ( $by_taxonomy as $taxonomy => $pending_terms ) {
				// A name without a letter keeps its source, unsent.
				$source_names = array_values( array_filter( array_unique( array_map( 'strval', $pending_terms ) ), static fn( string $name ): bool => TranslationService::sends_item( $name, 'term_name', (string) $lang_slug ) ) );
				$name_map     = [];

				foreach ( array_chunk( $source_names, 50 ) as $chunk ) {
					// Refused: no name is sent in this run, every term keeps its source name.
					if ( null !== $admit && ! $admit() ) {
						return $used;
					}

					// Each chunk is checked against the monthly limit.
					try {
						$translated_chunk = \PerfLocale\MachineTranslation\SendGate::within(
							\PerfLocale\MachineTranslation\SendOrigin::site( 'term' ),
							fn() => $service->translate_batch_texts( $chunk, $source_lang, (string) $lang_slug, '', false, 'text' )
						);
					} catch ( \Throwable $e ) {
						continue;
					}

					$n = min( count( $chunk ), count( $translated_chunk ) );

					for ( $i = 0; $i < $n; $i++ ) {
						$translated = trim( (string) ( $translated_chunk[ $i ] ?? '' ) );

						if ( $translated !== '' && $translated !== $chunk[ $i ] ) {
							$name_map[ $chunk[ $i ] ] = $translated;
						}
					}
				}

				if ( empty( $name_map ) ) {
					continue;
				}

				foreach ( $pending_terms as $new_id => $source_name ) {
					if ( ! isset( $name_map[ $source_name ] ) ) {
						continue;
					}

					$mt_result = wp_update_term( $new_id, (string) $taxonomy, [ 'name' => wp_slash( $name_map[ $source_name ] ) ] );

					if ( is_wp_error( $mt_result ) ) {
						if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
							// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic; MT name not applied, term keeps its source name.
							error_log( sprintf( 'PerfLocale migration: MT term-name update failed for term %d: %s', (int) $new_id, $mt_result->get_error_message() ) );
						}
					} else {
						$used = true;
					}
				}
			}
		}

		return $used;
	}
}
