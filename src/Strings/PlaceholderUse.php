<?php
/**
 * Whether a translation does with an argument what its original does not.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

defined( 'ABSPATH' ) || exit;

/**
 * The part of the placeholder check (Placeholders::verdict()) about markup: kses and UntrustedTranslation read a
 * translation before the caller's sprintf() fills it, so a placeholder can print a lone `<` (`%c`, `%.1s` of a link) or
 * put a visitor's text into an address. Judged against the original, argument by argument.
 *
 * Cold: loaded by Placeholders only for a value that needs it (not in the classmap).
 *
 * @since 1.0.8.3
 * @internal
 */
final class PlaceholderUse {

	/** 1 argnum, 2 flags and pads (never `%`, so the scan is linear), 3 width, 4 its star's argnum, 5 precision, 6 its star's argnum, 7 conversion (`l`: wp_sprintf()'s list). */
	private const TOKEN = '/%(?:%|(?:(\d+)\$)?((?:[-+ 0]|\'[^%])*)(\d+|\*(?:(\d+)\$)?)?(\.(?:\*(?:(\d+)\$)?|\d*))?(l?[bcdeEfFgGhHosuxX]|l))/s';

	/** Attributes holding words, which a translation may change around the argument. */
	private const WORDS = [ 'title', 'alt', 'placeholder', 'label', 'aria-label', 'aria-description' ];

	/**
	 * Whether $form uses an argument in a way $original does not: only a part of it or padded (`%.1s`, `%c`, `%'x9s`),
	 * as text where the original prints a number (`%s` for `%d` drops the cast), inside a tag at another place, or as a piece of an entity.
	 *
	 * @param string $original The row's original.
	 * @param string $form     Translation or plural form.
	 * @param bool   $plural   Whether the caller may print the count though $original has no `%`.
	 * @return bool
	 */
	public static function differs( string $original, string $form, bool $plural ): bool {
		// `&#%d;` prints the character the argument names.
		preg_match_all( '/&(?:amp;)*[#0-9A-Za-z]*%(?!%)/', $form, $entities );

		foreach ( $entities[0] as $piece ) {
			if ( ! str_contains( $original, $piece ) ) {
				return true;
			}
		}

		$source = self::tokens( $original );
		$tokens = self::tokens( $form );
		$parts  = array_column( $source, 'spec', 'spec' );
		$types  = [];

		foreach ( $source as $at => $token ) {
			if ( ! Placeholders::prose_at( $original, $at ) ) {
				$types[ $token['arg'] ][ $token['type'] ] = true;
			}
		}

		// "50 % cheaper" is no placeholder, unless the caller prints a count with an original that has no `%`.
		$prose = Placeholders::prose_only( $original ) && ( ! $plural || str_contains( $original, '%' ) );

		foreach ( $tokens as $at => $token ) {
			// With a count `% c` prints a character, so a plural keeps it only where the original has it.
			if ( $prose && Placeholders::prose_at( $form, $at ) && ( ! $plural || 'c' !== $token['type'] || isset( $parts[ $token['spec'] ] ) ) ) {
				unset( $tokens[ $at ] );
			} elseif ( ! $token['whole'] && ! isset( $parts[ $token['spec'] ] ) ) {
				return true;
			} elseif ( 's' === $token['type'] && isset( $types[ $token['arg'] ] ) && ! isset( $types[ $token['arg'] ]['s'] ) ) {
				return true;
			}
		}

		$known = [];

		foreach ( self::places( $original, $source ) as [ $place, $lead ] ) {
			$known[ $place ][ $lead ] = true;
		}

		foreach ( self::places( $form, $tokens ) as [ $place, $lead, $free ] ) {
			if ( ! isset( $known[ $place ][ $lead ] ) && ! ( $free && isset( $known[ $place ] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The placeholders of a text by offset, numbered as sprintf() numbers them.
	 *
	 * @param string $text Original or translation.
	 * @return array<int, array{arg: int, size: int, type: string, whole: bool, spec: string}> `size` in bytes; `whole`: prints all of its
	 *                                                                                         argument, or a number.
	 */
	private static function tokens( string $text ): array {
		preg_match_all( self::TOKEN, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$out  = [];
		$next = 0;

		foreach ( $found as $match ) {
			$token = array_column( $match, 0 );

			if ( '%%' === $token[0] ) {
				continue;
			}

			// A star without a number takes the next argument, before the value does.
			/** @var array{string, string, string, string, string, string, string, string} $token Group 7 matched, so all before it are there. */
			$width = str_starts_with( $token[3], '*' ) ? '*' . ( '' !== $token[4] ? (int) $token[4] : ++$next ) : $token[3];
			$point = str_starts_with( $token[5], '.*' ) ? '.*' . ( '' !== $token[6] ? (int) $token[6] : ++$next ) : $token[5];
			$arg   = '' !== $token[1] ? (int) $token[1] : ++$next;
			$type  = ltrim( $token[7], 'l' );

			$out[ $match[0][1] ] = [
				'arg'   => $arg,
				'size'  => strlen( $token[0] ),
				'type'  => $type,
				'whole' => 'c' !== $type && ! str_contains( $token[2], "'" ) && ( 's' !== $type || '' === $point ),
				'spec'  => $arg . '|' . $token[2] . $width . $point . $type,
			];
		}

		return $out;
	}

	/**
	 * Where each placeholder inside a tag stands.
	 *
	 * @param string                                                                          $text   Original or translation.
	 * @param array<int, array{arg: int, size: int, type: string, whole: bool, spec: string}> $tokens tokens().
	 * @return list<array{0: string, 1: string, 2: bool}> Place (tag, attribute, argument), the text before it in the
	 *                                                    attribute, and whether that text may differ from the original's.
	 */
	private static function places( string $text, array $tokens ): array {
		if ( ! str_contains( $text, '<' ) ) {
			return [];
		}

		// Tags split as UntrustedTranslation::quotes() splits them.
		preg_match_all( '%<!--.*?(?:-->|$)|<[^>]*(?:>|$)%s', $text, $tags, PREG_OFFSET_CAPTURE );
		$out = [];
		$at  = key( $tokens );

		foreach ( $tags[0] as [ $tag, $start ] ) {
			while ( null !== $at && $at < $start ) {
				next( $tokens );
				$at = key( $tokens );
			}

			// Argument numbers in place of the placeholders: `%s` and `%1$s` compare equal.
			$name   = 1 === preg_match( '%^</?([a-z][a-z0-9-]*)%i', $tag, $m ) ? strtolower( $m[1] ) : '';
			$end    = $start + strlen( $tag );
			$before = '';
			$from   = 0;

			while ( null !== $at && $at < $end ) {
				$token   = $tokens[ $at ];
				$before .= substr( $tag, $from, $at - $start - $from );
				$from    = $at - $start + $token['size'];

				if ( 1 === preg_match( '%^((?:[^"\']|"[^"]*"|\'[^\']*\')*)\s([^\s"\'<>/=]+)\s*=\s*(?:"([^"]*)|\'([^\']*))$%D', $before, $m ) ) {
					/** @var array{0: string, 1: string, 2: string, 3: string, 4?: string} $m Group 4 matched only when it is there. */
					$attribute = strtolower( $m[2] );
					$lead      = $m[4] ?? $m[3];
					$free      = in_array( $attribute, self::WORDS, true ) || 1 === preg_match( '%[/?#]%', $lead );
					$out[]     = [ $name . ' ' . $attribute . ' ' . $token['arg'], $lead, $free ];
				} else {
					// Among the attributes, in the tag's name or unquoted: only behind the same bytes.
					$out[] = [ $before . ' ' . $token['arg'], '', false ];
				}

				$before .= '%' . $token['arg'];
				next( $tokens );
				$at = key( $tokens );
			}
		}

		return $out;
	}
}
