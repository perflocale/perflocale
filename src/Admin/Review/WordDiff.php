<?php
/**
 * Word diff of two lists of text segments, for the Review update screen's Visual view.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

use PerfLocale\Resync\DiffBudget;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lines the segments up and diffs the words of each changed pair with core's diff engine (`wp-includes/wp-diff.php`,
 * the files `wp_text_diff()` loads). As core's revisions table: a changed or removed segment is a removed line on the
 * left (`<del>` words), a changed or added one an added line on the right (`<ins>` words). Each call is charged to the
 * screen's DiffBudget first.
 *
 * @phpstan-import-type Segment from BlockTexts
 * @phpstan-type Shown array{kind: string, html: string, line: string}
 */
final class WordDiff {

	/** Share of changed text above which a pair shows as a whole removal and addition (core's split view threshold). */
	private const THRESHOLD = 0.6;

	/**
	 * Constructor.
	 *
	 * @param DiffBudget $budget The screen's diff budget.
	 */
	public function __construct( private DiffBudget $budget ) {}

	/**
	 * The screen's diff budget, for another view's diff on the same screen.
	 *
	 * @return DiffBudget
	 */
	public function budget(): DiffBudget {
		return $this->budget;
	}

	/**
	 * Both sides as escaped HTML segments; null when the pair is over the budget (the caller shows plain text).
	 *
	 * @param array<int, array{kind: string, text: string}> $left  Earlier segments.
	 * @param array<int, array{kind: string, text: string}> $right Later segments.
	 * @phpstan-param list<Segment> $left
	 * @phpstan-param list<Segment> $right
	 * @return array{0: list<array{kind: string, html: string, line: string}>, 1: list<array{kind: string, html: string, line: string}>}|null
	 * @phpstan-return array{0: list<Shown>, 1: list<Shown>}|null
	 */
	public function segments( array $left, array $right ): ?array {
		$lk = array_map( static fn( array $s ): string => $s['kind'] . "\x1F" . $s['text'], $left );
		$rk = array_map( static fn( array $s ): string => $s['kind'] . "\x1F" . $s['text'], $right );

		if ( $lk === $rk ) {
			return [ self::plain( $left ), self::plain( $right ) ];
		}

		if ( ! $this->budget->take( implode( "\n", array_column( $left, 'text' ) ), implode( "\n", array_column( $right, 'text' ) ) ) || ! self::load() ) {
			return null;
		}

		$out = [ [], [] ];
		$i   = 0;
		$j   = 0;

		$edits = ( new \Text_Diff( 'auto', [ $lk, $rk ] ) )->getDiff();

		foreach ( is_array( $edits ) ? $edits : [] as $op ) {
			if ( ! $op instanceof \Text_Diff_Op ) {
				continue;
			}

			$orig  = is_array( $op->orig ) ? count( $op->orig ) : 0;
			$final = is_array( $op->final ) ? count( $op->final ) : 0;
			$a     = array_slice( $left, $i, $orig );
			$b     = array_slice( $right, $j, $final );
			$i    += $orig;
			$j    += $final;

			if ( $op instanceof \Text_Diff_Op_copy ) {
				array_push( $out[0], ...self::plain( $a ) );
				array_push( $out[1], ...self::plain( $b ) );
				continue;
			}

			// A changed run pairs its segments in order; a pair too different shows as a whole removal and addition.
			$right_of = [];

			foreach ( $a as $f => $seg ) {
				if ( isset( $b[ $f ] ) ) {
					[ $l, $r, $whole ] = self::words( $seg['text'], $b[ $f ]['text'] );
					$out[0][]          = $whole ? self::line( $seg, 'removed' ) : self::shown( $seg['kind'], $l, 'removed' );
					$right_of[ $f ]    = $whole ? self::line( $b[ $f ], 'added' ) : self::shown( $b[ $f ]['kind'], $r, 'added' );
					continue;
				}

				$out[0][] = self::line( $seg, 'removed' );
			}

			foreach ( $b as $f => $seg ) {
				$out[1][] = $right_of[ $f ] ?? self::line( $seg, 'added' );
			}
		}

		return $out;
	}

	/**
	 * Two strings word by word: the left with `<del>`, the right with `<ins>`; null over the budget.
	 *
	 * @param string $left  Earlier text.
	 * @param string $right Later text.
	 * @return array{0: string, 1: string}|null
	 */
	public function text( string $left, string $right ): ?array {
		if ( $left === $right ) {
			return [ esc_html( $left ), esc_html( $right ) ];
		}

		if ( ! $this->budget->take( $left, $right ) || ! self::load() ) {
			return null;
		}

		[ $l, $r, $whole ] = self::words( $left, $right );

		return $whole ? [ self::mark( 'del', esc_html( $left ) ), self::mark( 'ins', esc_html( $right ) ) ] : [ $l, $r ];
	}

	/**
	 * Segments without changes, escaped.
	 *
	 * @param array<int, array{kind: string, text: string}> $segments Segments.
	 * @return list<array{kind: string, html: string, line: string}>
	 */
	public static function plain( array $segments ): array {
		return array_values( array_map( static fn( array $s ): array => self::shown( $s['kind'], esc_html( $s['text'] ) ), $segments ) );
	}

	/**
	 * Every segment of a block that is only on one side, as added or removed lines.
	 *
	 * @param array<int, array{kind: string, text: string}> $segments Segments.
	 * @param string                                        $line     'added' or 'removed'.
	 * @return list<array{kind: string, html: string, line: string}>
	 */
	public static function lines( array $segments, string $line ): array {
		return array_values( array_map( static fn( array $s ): array => self::line( $s, $line ), $segments ) );
	}

	/**
	 * A shown segment's text runs for a script to build as text: [ '' | 'ins' | 'del', decoded text ], without the
	 * screen-reader prefixes (the script adds its own).
	 *
	 * @param string $html A shown segment's html (escaped text, `<ins>`/`<del>` and the prefixes only).
	 * @return list<array{0: string, 1: string}>
	 */
	public static function runs( string $html ): array {
		$html  = (string) preg_replace( '#<span class="screen-reader-text">[^<]*</span>#', '', $html );
		$parts = preg_split( '#(</?(?:ins|del)>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out   = [];
		$tag   = '';

		foreach ( false === $parts ? [] : $parts as $part ) {
			if ( 1 === preg_match( '#^<(/?)(ins|del)>$#', $part, $m ) ) {
				$tag = '' === $m[1] ? $m[2] : '';
				continue;
			}

			$out[] = [ $tag, html_entity_decode( $part, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
		}

		return $out;
	}

	/**
	 * Core's inline word diff of one pair, split into the two sides, and whether it changed too much to mark words (then
	 * the caller shows a whole removal and a whole addition).
	 *
	 * @param string $left  Earlier text.
	 * @param string $right Later text.
	 * @return array{0: string, 1: string, 2: bool}
	 */
	private static function words( string $left, string $right ): array {
		$diff = ( new \WP_Text_Diff_Renderer_inline() )->render( new \Text_Diff( 'auto', [ [ $left ], [ $right ] ] ) );
		$diff = rtrim( $diff, "\n" );

		if ( preg_match_all( '!<ins>.*?</ins>|<del>.*?</del>!s', $diff, $m ) ) {
			$changed = strlen( wp_strip_all_tags( implode( ' ', $m[0] ) ) );
			$whole   = strlen( wp_strip_all_tags( $diff ) ) * 2 - $changed;

			if ( $whole > 0 && $changed / $whole > self::THRESHOLD ) {
				return [ '', '', true ];
			}
		}

		return [
			self::safe( (string) preg_replace( '!<ins>.*?</ins>!s', '', $diff ) ),
			self::safe( (string) preg_replace( '!<del>.*?</del>!s', '', $diff ) ),
			false,
		];
	}

	/**
	 * Core's fragment (text it encoded, `<del>`/`<ins>`) through wp_kses with only those two tags, then the
	 * screen-reader prefix in each.
	 *
	 * @param string $html Fragment.
	 * @return string
	 */
	private static function safe( string $html ): string {
		$html = wp_kses(
			$html,
			[
				'del' => [],
				'ins' => [],
			]
		);

		return str_replace( [ '<del>', '<ins>' ], [ self::prefix( 'del' ), self::prefix( 'ins' ) ], $html );
	}

	/**
	 * Escaped text wrapped whole in `<del>` or `<ins>`.
	 *
	 * @param string $tag  'del' or 'ins'.
	 * @param string $html Escaped text.
	 * @return string
	 */
	public static function mark( string $tag, string $html ): string {
		return self::prefix( $tag ) . $html . '</' . $tag . '>';
	}

	/**
	 * An opening `<del>`/`<ins>` with its screen-reader prefix (screen readers do not announce the tags).
	 *
	 * @param string $tag 'del' or 'ins'.
	 * @return string
	 */
	private static function prefix( string $tag ): string {
		return '<' . $tag . '>' . self::said( 'del' === $tag ? 'removed' : 'added' );
	}

	/**
	 * The screen-reader text of a change, as core's revisions table says it beside its +/- icons.
	 *
	 * @param string $line 'added' or 'removed'.
	 * @return string
	 */
	public static function said( string $line ): string {
		return '<span class="screen-reader-text">' . esc_html( 'removed' === $line ? __( 'Removed:', 'perflocale' ) : __( 'Added:', 'perflocale' ) ) . ' </span>';
	}

	/**
	 * A whole segment as an added or removed line: the line colour and screen-reader text, no word marks.
	 *
	 * @param array{kind: string, text: string} $seg  Segment.
	 * @param string                            $line 'added' or 'removed'.
	 * @return array{kind: string, html: string, line: string}
	 */
	private static function line( array $seg, string $line ): array {
		return self::shown( $seg['kind'], self::said( $line ) . esc_html( $seg['text'] ), $line );
	}

	/**
	 * One shown segment.
	 *
	 * @param string $kind Kind.
	 * @param string $html Escaped HTML.
	 * @param string $line '' (unchanged), 'added' or 'removed': the line colour.
	 * @return array{kind: string, html: string, line: string}
	 */
	private static function shown( string $kind, string $html, string $line = '' ): array {
		return [
			'kind' => $kind,
			'html' => $html,
			'line' => $line,
		];
	}

	/**
	 * Core's diff engine, loaded as wp_text_diff() loads it.
	 *
	 * @return bool
	 */
	private static function load(): bool {
		if ( ! class_exists( 'WP_Text_Diff_Renderer_inline', false ) && is_readable( ABSPATH . 'wp-includes/wp-diff.php' ) ) {
			require_once ABSPATH . 'wp-includes/wp-diff.php';
		}

		return class_exists( 'WP_Text_Diff_Renderer_inline', false ) && class_exists( 'Text_Diff', false );
	}
}
