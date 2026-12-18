<?php
/**
 * The sprintf() grammar of string translations: the Strings chips and the write paths' refusal.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What PHP's sprintf()/vsprintf() accept, and which stored translations would make them throw on a visitor's page.
 *
 * Cold: loaded by the Strings screen, imports, jobs and CLI, and by the serving paths only for a value with a `%`
 * (not in the classmap). TOKEN feeds strings-validate.js.
 *
 * @since 1.0.8.2
 * @internal
 */
final class Placeholders {

	/**
	 * One token as PHP 8 reads it, without delimiters (shared with JS): 1 argnum, 2 flags, 3/4 `*` width and its argnum,
	 * 5 width, 6/7 `*` precision and its argnum, 8 precision, 9 conversion. Zeros are flags, so each token has one parse.
	 */
	public const TOKEN = '%(?:%|(?:(\d+)\$)?([-+ 0]*(?:\'[\s\S][-+ 0]*)*)(?:(\*)(?:(\d+)\$)?|([1-9]\d*))?(?:\.(?:(\*)(?:(\d+)\$)?|(\d*)))?l?([bcdeEfFgGhHosuxX%]))';

	/** Width or precision allowed without the original using a larger one: PHP allocates the width per call. */
	public const MAX_SIZE = 99;

	/** PHP's INT_MAX: a larger argnum, width or precision throws. */
	private const INT_MAX = 2147483647;

	/**
	 * Distinct placeholders of a text in order of first occurrence, without `%%` (the editor's chips).
	 *
	 * @param string $text Original or translation.
	 * @return array<int, string>
	 */
	public static function extract( string $text ): array {
		$out = [];

		foreach ( self::scan( $text )[0] as $token ) {
			if ( '%%' !== $token[0] ) {
				$out[ $token[0] ] = true;
			}
		}

		return array_keys( $out );
	}

	/**
	 * Why storing $form for $original would make the caller's sprintf() throw, or '' when it would not.
	 *
	 * Only what throws is refused (a missing or retyped placeholder never does); an empty form always passes.
	 *
	 * @param string $original    The row's original (singular row for form 0, plural row for forms 1..N).
	 * @param string $form        The value about to be stored.
	 * @param int    $language_id Target language, for the filter.
	 * @return string '', 'invalid', 'extra', 'width', 'star' or a reason the filter added.
	 */
	public static function refusal( string $original, string $form, int $language_id = 0 ): string {
		$why = self::verdict( $original, $form );

		if ( '' !== $why ) {
			return $why;
		}

		/**
		 * Filter a translation the placeholder check accepted, before a write path stores it. Return a non-empty string to
		 * refuse it (the reason shown); any other type is reported and ignored. A filter cannot accept what the check refused.
		 *
		 * @hook  perflocale/strings/placeholder_refusal
		 * @since 1.0.8.2
		 *
		 * @param string $reason      '' (accepted).
		 * @param string $original    The row's original.
		 * @param string $form        The value about to be stored.
		 * @param int    $language_id Target language ID.
		 * @return string
		 */
		$filtered = apply_filters( 'perflocale/strings/placeholder_refusal', '', $original, $form, $language_id );

		return self::filtered_reason( $filtered );
	}

	/**
	 * The filter's result as a reason: a string as returned; anything else reported once and ignored ('').
	 *
	 * @param mixed $returned What the callbacks returned.
	 * @return string
	 */
	private static function filtered_reason( mixed $returned ): string {
		return is_string( $returned ) ? $returned : \PerfLocale\Util\FilterReturn::rejected( 'perflocale/strings/placeholder_refusal', $returned, '' );
	}

	/**
	 * The first refusal() among the non-empty forms of one row, or ''.
	 *
	 * @param string        $original    The row's original.
	 * @param array<string> $forms       Every form the row will store.
	 * @param int           $language_id Target language.
	 * @return string
	 */
	public static function refusal_forms( string $original, array $forms, int $language_id = 0 ): string {
		foreach ( $forms as $form ) {
			$why = '' === $form ? '' : self::refusal( $original, $form, $language_id );

			if ( '' !== $why ) {
				return $why;
			}
		}

		return '';
	}

	/**
	 * Whether serving any of a row's forms for $original could make the caller's sprintf() throw: the built-in check
	 * without the filter, for the read paths (a row stored before the write check, or by another writer).
	 *
	 * @param string        $original The row's original.
	 * @param array<string> $forms    Every form the row serves.
	 * @return bool
	 */
	public static function unsafe( string $original, array $forms ): bool {
		foreach ( $forms as $form ) {
			if ( '' !== self::verdict( $original, $form ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The reason as the person reads it (also sent to strings-validate.js).
	 *
	 * @param string $reason A refusal() result.
	 * @return string
	 */
	public static function message( string $reason ): string {
		return match ( $reason ) {
			'invalid'  => __( 'it has a percent sign that is not a placeholder (write a percent sign as %%)', 'perflocale' ),
			'extra'    => __( 'it uses a placeholder the original does not have', 'perflocale' ),
			'width'    => __( 'a placeholder width or precision is too large', 'perflocale' ),
			'star'     => __( 'a * width or precision is on another placeholder than in the original', 'perflocale' ),
			'original' => __( 'its original could not be read', 'perflocale' ),
			default    => __( 'a check on this site refused it', 'perflocale' ),
		};
	}

	/**
	 * The built-in verdict (refusal() without the filter).
	 *
	 * @param string $original Original.
	 * @param string $form     Non-empty form.
	 * @return string
	 */
	private static function verdict( string $original, string $form ): string {
		if ( '' === $form ) {
			return '';
		}

		$source = self::args( $original );

		// An original sprintf() throws on is never passed to it (wp_sprintf %l, strftime, %tag%): as core, no check.
		if ( ! $source['ok'] ) {
			return '';
		}

		// A `%%` shows the original goes through printf: a format taking no argument.
		$format = $source['sure'] || str_contains( $original, '%%' );
		$target = self::args( $form );

		// Prose (no sure token, or not a format at all): a form without a sure token is prose too.
		if ( ! $format && ! $target['sure'] ) {
			return '';
		}

		if ( ! $target['ok'] ) {
			return 'invalid';
		}

		// Prose allows one argument: the count of an _n() pair ("One item" -> "%d товар").
		if ( $target['need'] > ( $format ? $source['need'] : 1 ) ) {
			return 'extra';
		}

		if ( $target['size'] > max( self::MAX_SIZE, $format ? $source['size'] : 0 ) ) {
			return 'width';
		}

		return [] === array_diff_key( $target['stars'], $format ? $source['stars'] : [] ) ? '' : 'star';
	}

	/**
	 * What a text takes as a sprintf() format.
	 *
	 * @param string $text Format.
	 * @return array{ok: bool, sure: bool, need: int, size: int, stars: array<int, true>} ok false where PHP throws for
	 *         any argument count; need the highest argument number; size the largest width or precision.
	 */
	public static function args( string $text ): array {
		[ $tokens, $ok ] = self::scan( $text );
		$out             = [
			'ok'    => $ok,
			'sure'  => false,
			'need'  => 0,
			'size'  => 0,
			'stars' => [],
		];
		$next            = 1;

		foreach ( $tokens as [ $raw, $m, $end ] ) {
			if ( '%%' === $raw ) {
				continue;
			}

			// PHP takes the `*` width, then the `*` precision, then the value (numbered or next).
			foreach ( [ [ 3, 4 ], [ 6, 7 ], [ 9, 1 ] ] as [ $part, $num ] ) {
				if ( null === $m[ $part ] ) {
					continue;
				}

				$n           = null === $m[ $num ] ? $next++ : self::number( $m[ $num ] );
				$out['ok']   = $out['ok'] && $n >= 1 && $n < self::INT_MAX;
				$out['need'] = max( $out['need'], $n );

				if ( 9 !== $part ) {
					$out['stars'][ $n ] = true;
				}
			}

			$out['size'] = max( $out['size'], self::number( $m[5] ?? '' ), self::number( $m[8] ?? '' ) );
			$out['sure'] = $out['sure'] || ! self::prose( $raw, $m, substr( $text, $end, 1 ) );
		}

		return $out;
	}

	/**
	 * Every token that parses, and whether every `%` does.
	 *
	 * @param string $text Text.
	 * @return array{0: array<int, array{0: string, 1: array<int, string|null>, 2: int}>, 1: bool} [ raw, groups, end ].
	 */
	private static function scan( string $text ): array {
		$tokens = [];
		$ok     = true;
		$at     = strpos( $text, '%' );

		while ( false !== $at ) {
			if ( 1 === preg_match( '/\G' . self::TOKEN . '/', $text, $m, PREG_UNMATCHED_AS_NULL, $at ) ) {
				$end      = $at + strlen( (string) $m[0] );
				$tokens[] = [ (string) $m[0], array_pad( $m, 10, null ), $end ];
				$at       = strpos( $text, '%', $end );
				continue;
			}

			$ok = false;
			$at = strpos( $text, '%', $at + 1 );
		}

		return [ $tokens, $ok ];
	}

	/**
	 * Whether a token reads as prose: a bare space flag whose conversion letter runs into a word ("50% off", "50 % de",
	 * "50 % d'un").
	 *
	 * @param string                  $raw  Token.
	 * @param array<int, string|null> $m    Its groups.
	 * @param string                  $next The byte after it.
	 * @return bool
	 */
	private static function prose( string $raw, array $m, string $next ): bool {
		return null === $m[1] && '' !== (string) $m[2] && '' === trim( (string) $m[2], ' ' )
			&& $raw === '%' . $m[2] . $m[9] && self::letter( (string) $m[9] )
			&& ( self::letter( $next ) || "'" === $next || ( '' !== $next && ord( $next ) >= 0x80 ) );
	}

	/**
	 * Whether a byte is an ASCII letter (ctype_alpha() without ext-ctype, which the plugin does not require).
	 *
	 * @param string $c One byte or ''.
	 * @return bool
	 */
	private static function letter( string $c ): bool {
		return 1 === strlen( $c ) && 1 === strspn( $c, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz' );
	}

	/**
	 * A digit run as PHP's strtol() caps it here; '' is 0.
	 *
	 * @param string|null $digits Digits.
	 * @return int
	 */
	private static function number( ?string $digits ): int {
		$digits = ltrim( (string) $digits, '0' );

		return strlen( $digits ) > 10 ? PHP_INT_MAX : (int) $digits;
	}
}
