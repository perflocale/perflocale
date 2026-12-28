<?php
/**
 * Classic content (no blocks) in the Review update screen's Visual view: its parts lined up side by side.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

use PerfLocale\Resync\BlockCompare;
use PerfLocale\Resync\DiffBudget;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits wpautop()'s output into its top-level elements and lines them up with core's Text_Diff. Each side is shown
 * as HTML through kses only: no shortcodes and no the_content filters, so no other plugin's code runs in the review.
 *
 * @since 1.0.8.3
 * @phpstan-type Pair array{status: string, before: string|null, now: string|null}
 */
final class ClassicDiff {

	/** Block-level elements: each top-level one is a part of its own. */
	private const BLOCK = 'address|article|aside|blockquote|details|div|dl|fieldset|figcaption|figure|footer|h[1-6]|header|hr|main|nav|ol|p|pre|section|table|ul';

	/** Tags left out of the shown HTML: form controls would sit inside the screen's own forms. */
	private const NO_TAGS = [ 'form', 'button', 'input', 'select', 'option', 'optgroup', 'textarea' ];

	/**
	 * The top-level parts of classic content after core's wpautop(); markup left open runs to the end as one part.
	 *
	 * @param string $content Classic content.
	 * @return list<string>
	 */
	public static function parts( string $content ): array {
		$html = wpautop( $content );
		$out  = [];

		if ( false === preg_match_all( '#<(/?)(' . self::BLOCK . ')\b[^>]*?(/?)>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return '' === trim( $html ) ? [] : [ trim( $html ) ];
		}

		// Open elements; a closing tag with no open match (wpautop leaves some) is skipped, not counted.
		$open  = [];
		$start = 0;

		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2][0] );

			if ( '/' !== $tag[1][0] && 'hr' !== $name && '/' !== $tag[3][0] ) {
				$open[] = $name;
				continue;
			}

			if ( '/' === $tag[1][0] ) {
				$at = array_keys( $open, $name, true );

				if ( [] === $at ) {
					continue;
				}

				// The innermost open element of that name closes, with anything left open inside it.
				array_splice( $open, (int) max( $at ) );
			}

			if ( [] === $open ) {
				$end   = $tag[0][1] + strlen( $tag[0][0] );
				$out[] = trim( substr( $html, $start, $end - $start ) );
				$start = $end;
			}
		}

		$out[] = trim( substr( $html, $start ) );

		return array_values( array_filter( $out, static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * The parts of both sides paired: same, changed, added or removed; null over the screen's diff budget.
	 *
	 * @param string     $before Earlier content.
	 * @param string     $now    Later content.
	 * @param DiffBudget $budget The screen's diff budget (charged per part, as a line diff).
	 * @return list<array{status: string, before: string|null, now: string|null}>|null
	 * @phpstan-return list<Pair>|null
	 */
	public static function pairs( string $before, string $now, DiffBudget $budget ): ?array {
		$left  = self::parts( $before );
		$right = self::parts( $now );
		$lk    = array_map( [ self::class, 'key' ], $left );
		$rk    = array_map( [ self::class, 'key' ], $right );

		if ( ! $budget->take( implode( "\n", $lk ), implode( "\n", $rk ) ) || ! self::load() ) {
			return null;
		}

		$out = [];
		$l   = 0;
		$r   = 0;

		$edits = ( new \Text_Diff( 'auto', [ $lk, $rk ] ) )->getDiff();

		foreach ( is_array( $edits ) ? $edits : [] as $op ) {
			if ( ! $op instanceof \Text_Diff_Op ) {
				continue;
			}

			$removed = is_array( $op->orig ) ? count( $op->orig ) : 0;
			$added   = is_array( $op->final ) ? count( $op->final ) : 0;

			if ( $op instanceof \Text_Diff_Op_copy ) {
				for ( $i = 0; $i < $removed; $i++ ) {
					$out[] = self::pair( BlockCompare::SAME, $left[ $l++ ], $right[ $r++ ] );
				}
				continue;
			}

			// A changed run pairs its parts in order; the longer side's rest is added or removed.
			for ( $i = 0; $i < max( $removed, $added ); $i++ ) {
				$b     = $i < $removed ? $left[ $l++ ] : null;
				$n     = $i < $added ? $right[ $r++ ] : null;
				$out[] = self::pair( null === $b ? BlockCompare::ADDED : ( null === $n ? BlockCompare::REMOVED : BlockCompare::CHANGED ), $b, $n );
			}
		}

		return $out;
	}

	/**
	 * One part as HTML for the screen: through kses for posts, without form controls and with its open tags closed. No
	 * style, class, id or data-*: a part may not cover the screen, pose as its notices or reach its scripts.
	 *
	 * @param string $part A part from parts().
	 * @return string
	 */
	public static function shown( string $part ): string {
		$allowed = [];

		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attrs ) {
			if ( is_array( $attrs ) && ! in_array( $tag, self::NO_TAGS, true ) ) {
				$allowed[ $tag ] = array_filter(
					$attrs,
					static fn( $name ): bool => ! in_array( $name, [ 'style', 'class', 'id' ], true ) && ! str_starts_with( (string) $name, 'data-' ),
					ARRAY_FILTER_USE_KEY
				);
			}
		}

		return force_balance_tags( wp_kses( $part, $allowed ) );
	}

	/**
	 * A part's name for its row heading, from its first tag.
	 *
	 * @param string $part A part.
	 * @return string
	 */
	public static function label( string $part ): string {
		$tag = 1 === preg_match( '#^\s*<([a-z][a-z0-9]*)#i', $part, $m ) ? strtolower( $m[1] ) : '';

		return match ( true ) {
			'p' === $tag                          => __( 'Paragraph', 'perflocale' ),
			1 === preg_match( '/^h[1-6]$/', $tag ) => __( 'Heading', 'perflocale' ),
			'ul' === $tag || 'ol' === $tag        => __( 'List', 'perflocale' ),
			'table' === $tag                      => __( 'Table', 'perflocale' ),
			'blockquote' === $tag                 => __( 'Quote', 'perflocale' ),
			default                               => __( 'Classic content', 'perflocale' ),
		};
	}

	/**
	 * A part's compare key: its markup with whitespace runs as one space (a reflowed line is no change).
	 *
	 * @param string $part A part.
	 * @return string
	 */
	private static function key( string $part ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', $part ) );
	}

	/**
	 * One pair.
	 *
	 * @param string      $status BlockCompare status.
	 * @param string|null $before Earlier part.
	 * @param string|null $now    Later part.
	 * @return array{status: string, before: string|null, now: string|null}
	 */
	private static function pair( string $status, ?string $before, ?string $now ): array {
		return [
			'status' => $status,
			'before' => $before,
			'now'    => $now,
		];
	}

	/**
	 * Core's diff engine, loaded as wp_text_diff() loads it.
	 *
	 * @return bool
	 */
	private static function load(): bool {
		if ( ! class_exists( 'Text_Diff', false ) && is_readable( ABSPATH . 'wp-includes/wp-diff.php' ) ) {
			require_once ABSPATH . 'wp-includes/wp-diff.php';
		}

		return class_exists( 'Text_Diff', false );
	}
}
