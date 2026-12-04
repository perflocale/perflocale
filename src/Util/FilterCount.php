<?php
/**
 * A limit or cost filter's whole-number answer.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cleans a count filter's answer so a malformed one (null, false, text, an array, a negative or a fraction) keeps the
 * default instead of becoming 0, which turns several limits off. Callers fire the hook literally (GATE-DOCS sees it).
 * Loaded only where such a limit is read.
 */
final class FilterCount {

	/**
	 * A count filter's answer: a whole number of 1 or more (an int, or a string of digits) is used; 0 only when $zero (the
	 * hook documents a meaning for it); anything else keeps the default.
	 *
	 * @param mixed $value    The filter's answer.
	 * @param int   $fallback The default, also passed to the filter.
	 * @param bool  $zero     Whether 0 is a documented answer.
	 * @return int
	 */
	public static function clamp( mixed $value, int $fallback, bool $zero = false ): int {
		if ( is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && ( $value > 0 || ( $zero && 0 === $value ) ) ? $value : $fallback;
	}

	/**
	 * A seconds filter's answer: a finite number of more than 0 (an int, a float or a numeric string) is used; 0 only when
	 * $zero; anything else keeps the default.
	 *
	 * @param mixed $value    The filter's answer.
	 * @param float $fallback The default, also passed to the filter.
	 * @param bool  $zero     Whether 0 is a documented answer.
	 * @return float
	 */
	public static function clamp_seconds( mixed $value, float $fallback, bool $zero = false ): float {
		if ( is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,9}(\.[0-9]{1,9})?\z/', $value ) ) {
			$value = (float) $value;
		}

		$ok = ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && ( $value > 0 || ( $zero && 0.0 === (float) $value ) );

		return $ok ? (float) $value : $fallback;
	}
}
