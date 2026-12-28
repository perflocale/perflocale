<?php
/**
 * Thrown when kses could not clean a source's bytes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kses gave no string, or '' it cannot show was a success (a PCRE limit; core's pre_kses chain turns its null into
 * ''), or a text cut short (7.2's parser stops at some elements, and the text behind is gone): the
 * caller refuses, never writes the uncleaned bytes, '' or the cut text. Loaded by require_once at each check.
 */
final class KsesFailed extends \RuntimeException {

	/** getCode() of a text cut short; 0 is a server limit. */
	private const CUT = 1;

	/** Text kses keeps: a run that removed all of the input leaves exactly this. */
	private const MARKER = 'pflkses';

	/**
	 * $kses( $input ), or this exception when kses failed.
	 *
	 * @param callable(string): mixed $kses  The caller's own kses call.
	 * @param string                  $input The bytes given to kses.
	 * @return string
	 * @throws self When kses gave no string, a text cut short, or '' while the same kses on the marked input does not leave the marker.
	 */
	public static function unless_cleaned( callable $kses, string $input ): string {
		$clean = $kses( $input );

		// 7.2+: whole only when text put behind the input comes out too.
		if ( is_string( $clean ) && function_exists( 'wp_sanitize_html_kses' ) && str_contains( $input, '<' ) && ! self::reads_to_the_end( $kses, $input, $clean ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter: its old parser has no such stop, only a limit.
			throw apply_filters( 'wp_kses_force_legacy_parser', true ) ? self::limit() : self::cut();
		}

		if ( is_string( $clean ) && '' !== trim( $clean ) ) {
			return $clean;
		}

		// '' is a result only when one successful run removed the whole input: a failure loses the marker too.
		$probe = is_string( $clean ) ? $kses( self::MARKER . $input ) : null;

		if ( is_string( $probe ) && self::MARKER === trim( $probe ) ) {
			return $clean;
		}

		throw self::limit();
	}

	/**
	 * Refuse post columns the acting user's save would not store whole. Before a text is paid for: without a user, or for
	 * one without `unfiltered_html`, core's kses runs over a trusted source's text too.
	 *
	 * @param array<string, string> $columns Column => text.
	 * @param int                   $post_id The post saved (0: a new one).
	 * @return void
	 * @throws self When one would be cut short or lost.
	 */
	public static function unless_stored( array $columns, int $post_id ): void {
		foreach ( $columns as $column => $text ) {
			self::unless_cleaned( static fn( string $value ): mixed => sanitize_post_field( $column, wp_slash( $value ), $post_id, 'db' ), $text );
		}
	}

	/**
	 * Whether kses keeps a word put behind the input: one more than its result holds, as the text, or the cleaning by
	 * joining its pieces, can hold it too.
	 *
	 * @param callable(string): mixed $kses  The caller's own kses call.
	 * @param string                  $input The bytes given to kses.
	 * @param string                  $clean Its result.
	 * @return bool
	 */
	private static function reads_to_the_end( callable $kses, string $input, string $clean ): bool {
		// The `>` ends a tag the input stops in, which hides no text; an open quote, comment or text-only element does.
		$probe = $kses( $input . '> ' . self::MARKER );

		return is_string( $probe ) && substr_count( $probe, self::MARKER ) > substr_count( $clean, self::MARKER );
	}

	/**
	 * The reason code of a refused change, row or run.
	 *
	 * @return string 'kses_cut' for a text cut short, else 'kses_failed'.
	 */
	public function reason(): string {
		return self::CUT === $this->getCode() ? 'kses_cut' : 'kses_failed';
	}

	/**
	 * The exception for a text cut short.
	 *
	 * @return self
	 */
	public static function cut(): self {
		return new self( esc_html( self::cut_text() ), self::CUT );
	}

	/**
	 * What a person does about a text cut short.
	 *
	 * @return string
	 */
	public static function cut_text(): string {
		return __( 'This original contains HTML that WordPress cannot filter completely. Check it and translate this part by hand.', 'perflocale' );
	}

	/**
	 * The exception for a server limit.
	 *
	 * @return self
	 */
	public static function limit(): self {
		return new self( esc_html__( 'Not saved: the text could not be cleaned of disallowed markup (a server limit was reached).', 'perflocale' ) );
	}
}
