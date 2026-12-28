<?php
/**
 * Trial runs of a format through PHP's own vsprintf() and a port of core's wp_sprintf() loop.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The formatters as the judge of "does it throw": pure, no WordPress calls, no filters.
 *
 * Cold: loaded by Placeholders only (not in the classmap). sizes() runs first, so no trial can allocate a huge width.
 *
 * @since 1.0.8.3
 * @internal
 */
final class FormatTrial {

	/** Most arguments tried; also the width, precision and argnum allowed without the original using larger ones. */
	public const CAP = 99;

	/** An original with a larger width, precision or argnum is not trial-run: every form with a `%` is refused. */
	public const HARD = 4096;

	/** Longest head (flags, digits, `.`, `$`, `*`, `'c` pairs) read after one `%`. */
	public const HEAD = 32;

	/** Most bytes one trial may allocate for widths: count of `%` times the allowed width. */
	public const BUDGET = 1048576;

	/** ASCII letters, read with strspn(): the plugin does not require ext-ctype. */
	private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

	/**
	 * Whether vsprintf() throws for these arguments; notices stay silent.
	 *
	 * @param string            $format Format.
	 * @param array<int, int|string> $args   Arguments.
	 * @return bool
	 */
	public static function throws( string $format, array $args ): bool {
		return '' !== self::run( static fn() => vsprintf( $format, $args ) );
	}

	/**
	 * Smallest argument count for which vsprintf() does not throw (ints), or null when CAP ints still throw.
	 *
	 * @param string $format Format.
	 * @return int|null
	 */
	public static function need( string $format ): ?int {
		if ( self::throws( $format, array_fill( 0, self::CAP, 1 ) ) ) {
			return null;
		}

		// More arguments never make it throw: search the smallest, starting at the usual answer (one per `%`).
		$guess = min( self::CAP, substr_count( $format, '%' ) );
		[ $lo, $hi ] = self::throws( $format, array_fill( 0, $guess, 1 ) ) ? [ $guess + 1, self::CAP ] : [ 0, $guess ];

		while ( $lo < $hi ) {
			$mid = intdiv( $lo + $hi, 2 );

			if ( self::throws( $format, array_fill( 0, $mid, 1 ) ) ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}

		return $lo;
	}

	/**
	 * The `*` arguments among the first $n: index => whether -1 is allowed there (a `*` precision of %g, %G, %h, %H).
	 *
	 * @param string $format Format that does not throw with $n ints.
	 * @param int    $n      Argument count.
	 * @return array<int, bool>
	 */
	public static function stars( string $format, int $n ): array {
		// A value of `*` must be an int, so a string throws only there; no throw with all strings = no `*`.
		if ( $n < 1 || ! self::throws( $format, array_fill( 0, $n, 'x' ) ) ) {
			return [];
		}

		$out = [];

		for ( $i = 0; $i < $n; $i++ ) {
			$args       = array_fill( 0, $n, 1 );
			$args[ $i ] = 'x';

			if ( self::throws( $format, $args ) ) {
				$args[ $i ] = -1;
				$out[ $i ]  = ! self::throws( $format, $args );
			}
		}

		return $out;
	}

	/**
	 * Core's wp_sprintf() loop (formatting.php, WP 6.4-7.2): null when a fragment throws in sprintf().
	 *
	 * A fragment starting `%l` is read as wp_sprintf_l() replacing it; no filter runs (no __() on the serve path).
	 *
	 * @param string $pattern Format.
	 * @return array{lists: array<string, true>, tag: bool}|null lists: argument keys read as `%l`; tag: a `%l` followed by
	 *         an ASCII letter (`%link%`), so not a list.
	 */
	public static function wp( string $pattern ): ?array {
		$len   = strlen( $pattern );
		$start = 0;
		$next  = 0;
		$lists = [];
		$tag   = false;

		while ( $len > $start ) {
			// The last byte is copied as is: a trailing `%` is literal.
			if ( $len - 1 === $start ) {
				break;
			}

			if ( '%%' === substr( $pattern, $start, 2 ) ) {
				$start += 2;
				continue;
			}

			$end = strpos( $pattern, '%', $start + 1 );
			$end = false === $end ? $len : $end;

			if ( '%' === $pattern[ $start ] ) {
				$fragment = substr( $pattern, $start, $end - $start );

				if ( 1 === preg_match( '/^%(\d+)\$/', $fragment, $m ) ) {
					$key      = ltrim( $m[1], '0' );
					$fragment = str_replace( '%' . $m[1] . '$', '%', $fragment );
				} else {
					$key = (string) ( ++$next );
				}

				if ( str_starts_with( $fragment, '%l' ) ) {
					$lists[ $key ] = true;
					$tag           = $tag || ( isset( $fragment[2] ) && 1 === strspn( $fragment[2], self::LETTERS ) );
				} elseif ( '' !== self::run( static fn() => sprintf( $fragment, 'x' ) ) ) {
					return null;
				}
			}

			$start = $end;
		}

		return [
			'lists' => $lists,
			'tag'   => $tag,
		];
	}

	/**
	 * Whether a `%` piece is a real token: sprintf() with three ints prints it or wants more arguments.
	 *
	 * @param string $piece From one `%` up to the next.
	 * @return bool
	 */
	public static function token( string $piece ): bool {
		$why = self::run( static fn() => sprintf( $piece, 1, 1, 1 ) );

		return '' === $why || \ArgumentCountError::class === $why;
	}

	/**
	 * Resource pre-check, before any trial: per `%` its head (at most HEAD + 1 bytes read).
	 *
	 * @param string $text Text.
	 * @return array{max: int, letter: bool, long: bool} max: largest number in a head; letter: a number over CAP followed
	 *         by an ASCII letter; long: a head over HEAD bytes.
	 */
	public static function sizes( string $text ): array {
		$out = [
			'max'    => 0,
			'letter' => false,
			'long'   => false,
		];
		$len = strlen( $text );
		$at  = strpos( $text, '%' );

		while ( false !== $at ) {
			if ( $at + 1 < $len && '%' === $text[ $at + 1 ] ) {
				$at = strpos( $text, '%', $at + 2 );
				continue;
			}

			$end = $at + 1;

			while ( true ) {
				$end += strspn( $text, '-+ 0123456789.$*', $end, self::HEAD + 1 );

				if ( $end - $at > self::HEAD ) {
					$out['long'] = true;
					break;
				}

				if ( $end + 1 < $len && "'" === $text[ $end ] ) {
					$end += 2;
					continue;
				}

				break;
			}

			$head   = substr( $text, $at + 1, min( $end, $len ) - $at - 1 );
			$letter = $end < $len && 1 === strspn( $text[ $end ], self::LETTERS );

			// A `'x` pad byte is no digit of a width (`%'910s` pads with 9 to 10).
			if ( 0 < preg_match_all( '/\d+/', (string) preg_replace( "/'./s", '', $head ), $m ) ) {
				foreach ( $m[0] as $digits ) {
					$digits     = ltrim( $digits, '0' );
					$n          = strlen( $digits ) > 6 ? PHP_INT_MAX : (int) $digits;
					$out['max'] = max( $out['max'], $n );

					$out['letter'] = $out['letter'] || ( $n > self::CAP && $letter );
				}
			}

			$at = strpos( $text, '%', $at + 1 );
		}

		return $out;
	}

	/**
	 * Run a formatter call: '' when it returns, else the class of what it threw (any Throwable: a failed check never
	 * grants).
	 *
	 * @param callable $call Call.
	 * @return string
	 */
	private static function run( callable $call ): string {
		// Notices (precision over 53, array to string) are not throws and must not reach the page or the log.
		set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- For this one call; restored in finally.

		try {
			$call();

			return '';
		} catch ( \Throwable $e ) {
			return get_class( $e );
		} finally {
			restore_error_handler();
		}
	}
}
