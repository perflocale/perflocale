<?php
/**
 * The Integrations form's save: a compare-and-write of one add-on entry under the settings lock.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Addon\AddonSchemaManager;
use PerfLocale\Addon\AddonSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin-only, loaded on first use by the form render and its save handler.
 *
 * @since 1.0.8.1
 */
final class AddonSettingsSave {

	/**
	 * Why the last save() stored nothing: 'changed', or AddonSettings::last_failure().
	 *
	 * @var string
	 */
	private static string $failure = '';

	/**
	 * Token of the add-on entry a form was rendered from: 'absent' or 24 hex chars.
	 *
	 * Keyed: the entry holds passwords and the token is printed into the page.
	 *
	 * @param array<mixed> $entry Stored entry ([] when missing).
	 */
	public static function token( array $entry ): string {
		return [] === $entry ? 'absent' : substr( hash_hmac( 'sha256', serialize( $entry ), wp_salt( 'nonce' ) ), 0, 24 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hashed only, never unserialized.
	}

	/**
	 * Start a form save: re-read the stored entry past the caches, before any sanitize_callback reads it through the memo.
	 *
	 * @param string $addon_id The addon's get_id() value.
	 * @return string|null Token of the entry this request read; null when the read failed or the entry is malformed.
	 */
	public static function begin( string $addon_id ): ?string {
		wp_cache_delete( AddonSettings::OPTION, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ AddonSettings::OPTION ] ) ) {
			\PerfLocale\Database\NotOptions::unlist( [ AddonSettings::OPTION ] );
		}

		AddonSettings::reset_static_caches();

		if ( AddonSettings::read_failed( $addon_id ) ) {
			return null;
		}

		return self::token( AddonSettings::get_addon( $addon_id ) );
	}

	/**
	 * The posted token, raw: 'absent' or 24 hex chars, else '' (never matches).
	 *
	 * @param mixed $raw $_POST['perflocale_state'] as received.
	 */
	public static function parse_token( mixed $raw ): string {
		return is_string( $raw ) && 1 === preg_match( '/\A(?:absent|[0-9a-f]{24})\z/', $raw ) ? $raw : '';
	}

	/**
	 * Write the form's values over the stored entry when it is still the one the form showed ($if_state) and this request read ($seen).
	 *
	 * Equal state matches: a re-sent POST after another admin restored the exact entry the form showed is written again
	 * (accepted ABA, design r3 section 2).
	 *
	 * @param string               $addon_id The addon's get_id() value.
	 * @param array<string, mixed> $values   Submitted settings; other stored keys stay.
	 * @param array<string, mixed> $keep     Keys whose stored value stays, even when also in $values; the value is the fallback when none is stored.
	 * @param string               $if_state The form's token; '' never matches.
	 * @param string               $seen     begin()'s token: the entry the sanitizers read.
	 * @return bool True when written or already stored; false otherwise (see last_failure()).
	 */
	public static function save( string $addon_id, array $values, array $keep, string $if_state, string $seen ): bool {
		self::$failure = '';

		if ( ! AddonSchemaManager::validate_addon_id( $addon_id ) ) {
			return false;
		}

		$changed    = false;
		$unreadable = false;
		$saved      = AddonSettings::persist_with_mutator(
			static function ( array $all ) use ( $addon_id, $values, $keep, $if_state, $seen, &$changed, &$unreadable ): ?array {
				$entry = array_key_exists( $addon_id, $all ) ? $all[ $addon_id ] : [];

				// Present but not an array: unreadable, never "absent" (CODING-RULES A).
				if ( ! is_array( $entry ) ) {
					$unreadable = true;
					return null;
				}

				$next = array_merge( $entry, array_diff_key( $values, $keep ), array_diff_key( $keep, $entry ) );

				// Already stored (a re-sent POST whose reply was lost): saved, before the token is judged.
				if ( maybe_serialize( $next ) === maybe_serialize( $entry ) ) {
					return null;
				}

				$token = self::token( $entry );

				if ( ! hash_equals( $token, $seen ) || ! hash_equals( $token, $if_state ) ) {
					$changed = true;
					return null;
				}

				$all[ $addon_id ] = $next;
				return $all;
			},
			$addon_id
		);

		if ( $unreadable ) {
			self::$failure = 'unreadable';
			AddonSettings::log_rejection( 'save', $addon_id, 'entry_malformed' );
			return false;
		}

		if ( $changed ) {
			self::$failure = 'changed';
			AddonSettings::log_rejection( 'save', $addon_id, 'state_changed' );
			return false;
		}

		self::$failure = $saved ? '' : AddonSettings::last_failure();

		return $saved;
	}

	/**
	 * Why the last save() stored nothing: 'changed', an AddonSettings::last_failure() reason, or ''.
	 */
	public static function last_failure(): string {
		return self::$failure;
	}
}
