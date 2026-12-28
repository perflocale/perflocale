<?php
/**
 * Alt text of the images in post content, sent with the content and written back.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads each `<img>` alt with a letter (not under translate="no", not in markup held back from the provider), as HTML
 * text to send, and sets the answers on the same images of the translated content. Providers leave attribute values alone in HTML mode. An alt equal to a block
 * comment value (a cover's `alt`) stays: the editor rebuilds the image from that value and would flag the block.
 */
final class InlineImageAlt {

	/**
	 * Depth of block attributes read for comment values.
	 */
	private const DEPTH = 4;

	/**
	 * Elements without a closing tag: translate="no" on one covers nothing else.
	 */
	private const VOID = [ 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR' ];

	/**
	 * Added after the content before parsing (as TranslationService::emptied_elements()): ends any open tag, value or
	 * quote, so core 6.4-6.6 neither throws nor reads past the end. A tag reaching into it was unclosed: ignored.
	 */
	private const END = "x\"'>";

	/**
	 * Core's bookmarks property, read once per request.
	 *
	 * @var \ReflectionProperty|null
	 */
	private static ?\ReflectionProperty $marks = null;

	/**
	 * Every image's src (null: none), in order.
	 *
	 * @var list<string|null>
	 */
	private array $sources = [];

	/**
	 * Image position => alt text sent, as HTML text.
	 *
	 * @var array<int, string>
	 */
	private array $sent = [];

	/**
	 * The alts to send in a content, or null when it has none.
	 *
	 * @param string $html Content as sent.
	 * @return self|null Also null when its block comments or held ranges cannot be read.
	 */
	public static function collect( string $html ): ?self {
		if ( false === stripos( $html, '<img' ) ) {
			return null;
		}

		// Held units and every shortcode opening tag (text shortcodes too: write() would break their quoting) keep their alts.
		$held = ShortcodeMask::held_ranges( $html, true, BlockDelimiterMask::ranges( $html ) );

		if ( null === $held ) {
			return null;
		}

		usort( $held, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		$comment = [];

		if ( \PerfLocale\Util\BlockGrammar::may_hold( $html ) ) {
			$tokens = BlockStructureGuard::delimiters( $html );

			if ( null === $tokens ) {
				return null;
			}

			foreach ( $tokens as $t ) {
				if ( $t['attrs'] && ! is_array( $t['decoded'] ) ) {
					return null;
				}

				self::strings( $t['decoded'] ?? [], $comment, self::DEPTH );
			}
		}

		try {
			return self::read( $html, $held, $comment );
		} catch ( \ValueError $e ) {
			// Last resort if core still fails on this markup: no alts, the content goes as before.
			return null;
		}
	}

	/**
	 * The alts of a content, given its sorted held ranges and block comment values.
	 *
	 * @param string                      $html    Content as sent.
	 * @param list<array{0: int, 1: int}> $held    Held ranges, sorted by start.
	 * @param array<string, true>         $comment Block comment values.
	 * @return self|null
	 */
	private static function read( string $html, array $held, array $comment ): ?self {
		$self      = new self();
		$zone      = '';
		$depth     = 0;
		$next      = 0;
		$reach     = 0;
		$len       = strlen( $html );
		$processor = new \WP_HTML_Tag_Processor( $html . self::END );

		while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$span = self::span( $processor );

			if ( null !== $span && $span[1] > $len ) {
				break;
			}

			$tag    = (string) $processor->get_tag();
			$closer = $processor->is_tag_closer();

			if ( 'IMG' === $tag && ! $closer ) {
				$src             = $processor->get_attribute( 'src' );
				$self->sources[] = is_string( $src ) ? $src : null;
			}

			// Tags come in document order: one pass over the sorted ranges; $reach = furthest end of those started.
			$at = $span[0] ?? -1;

			for ( ; isset( $held[ $next ] ) && $held[ $next ][0] <= $at; ++$next ) {
				$reach = max( $reach, $held[ $next ][1] );
			}

			if ( $at < 0 || $at < $reach ) {
				continue;
			}

			// Inside a translate="no" element: only its own closing tag (same name, same depth) ends it.
			if ( '' !== $zone ) {
				$depth += $tag === $zone ? ( $closer ? -1 : 1 ) : 0;
				$zone   = $depth > 0 ? $zone : '';
				continue;
			}

			if ( $closer ) {
				continue;
			}

			if ( 'no' === strtolower( trim( (string) $processor->get_attribute( 'translate' ) ) ) ) {
				$zone  = in_array( $tag, self::VOID, true ) ? '' : $tag;
				$depth = 1;
				continue;
			}

			$alt = 'IMG' === $tag ? $processor->get_attribute( 'alt' ) : null;

			// A held range starting inside the tag (a shortcode in its alt) keeps the alt: compare spans, $held[ $next ] starts after $at.
			$alt = isset( $held[ $next ] ) && $held[ $next ][0] < ( $span[1] ?? PHP_INT_MAX ) ? null : $alt;

			if ( is_string( $alt ) && ! isset( $comment[ $alt ] ) && 1 === preg_match( '/\p{L}/u', $alt ) ) {
				$self->sent[ count( $self->sources ) - 1 ] = htmlspecialchars( $alt, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
			}
		}

		return [] === $self->sent ? null : $self;
	}

	/**
	 * Byte offsets of the processor's current tag: start (`<`) and end (after `>`), or null. Bookmarks hold them, as
	 * WP_HTML_Processor reads them; 6.4 spans hold the offset of `>`, 6.5+ a length.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor on a tag.
	 * @return array{0: int, 1: int}|null
	 */
	private static function span( \WP_HTML_Tag_Processor $processor ): ?array {
		if ( ! $processor->set_bookmark( 'pfl-at' ) ) {
			return null;
		}

		self::$marks ??= new \ReflectionProperty( \WP_HTML_Tag_Processor::class, 'bookmarks' );
		$all           = self::$marks->getValue( $processor );
		$processor->release_bookmark( 'pfl-at' );
		$span  = is_array( $all ) && isset( $all['pfl-at'] ) && is_object( $all['pfl-at'] ) ? get_object_vars( $all['pfl-at'] ) : [];
		$start = $span['start'] ?? null;
		$end   = isset( $span['length'] ) && is_int( $span['length'] ) && is_int( $start ) ? $start + $span['length'] : null;
		$end ??= isset( $span['end'] ) && is_int( $span['end'] ) ? $span['end'] + 1 : null;

		return is_int( $start ) && is_int( $end ) ? [ $start, $end ] : null;
	}

	/**
	 * Whether the processor's current tag reaches into the added END (it was unclosed in the content).
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor on a tag.
	 * @param int                    $len       Content length.
	 * @return bool
	 */
	private static function beyond( \WP_HTML_Tag_Processor $processor, int $len ): bool {
		return ( self::span( $processor )[1] ?? 0 ) > $len;
	}

	/**
	 * Collect the string values of block attributes, down to $depth levels.
	 *
	 * @param array<mixed>        $attrs Attributes.
	 * @param array<string, true> $into  Values found.
	 * @param int                 $depth Levels left.
	 * @return void
	 */
	private static function strings( array $attrs, array &$into, int $depth ): void {
		foreach ( $attrs as $value ) {
			if ( is_string( $value ) ) {
				$into[ $value ] = true;
			} elseif ( is_array( $value ) && $depth > 1 ) {
				self::strings( $value, $into, $depth - 1 );
			}
		}
	}

	/**
	 * The distinct texts to send, in order.
	 *
	 * @return list<string>
	 */
	public function texts(): array {
		return array_values( array_unique( $this->sent ) );
	}

	/**
	 * Characters of a content's alt texts as sent.
	 *
	 * @param string $html Content.
	 * @return int
	 */
	public static function chars( string $html ): int {
		return (int) array_sum( array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], self::collect( $html )?->texts() ?? [] ) );
	}

	/**
	 * Set the answers on the translated content's images, matched by position and src; any other image count or src
	 * order leaves the content as it is. An answer without text keeps that image's alt.
	 *
	 * @param string                $html    Translated content.
	 * @param array<string, string> $answers Answer by text sent (texts()).
	 * @return string
	 */
	public function write( string $html, array $answers ): string {
		try {
			$out = $this->rewrite( $html, $answers );
		} catch ( \ValueError $e ) {
			// Last resort if core still fails on this markup: the content stays as the provider returned it.
			return $html;
		}

		return str_ends_with( $out, self::END ) ? substr( $out, 0, -strlen( self::END ) ) : $html;
	}

	/**
	 * The images of $html . END with their answers set (write() strips END).
	 *
	 * @param string                $html    Translated content.
	 * @param array<string, string> $answers Answer by text sent.
	 * @return string With END.
	 */
	private function rewrite( string $html, array $answers ): string {
		$len       = strlen( $html );
		$processor = new \WP_HTML_Tag_Processor( $html . self::END );
		$sources   = [];

		while ( $processor->next_tag( [ 'tag_name' => 'img' ] ) && ! self::beyond( $processor, $len ) ) {
			$src       = $processor->get_attribute( 'src' );
			$sources[] = is_string( $src ) ? $src : null;
		}

		if ( $sources !== $this->sources ) {
			return $html . self::END;
		}

		$processor = new \WP_HTML_Tag_Processor( $html . self::END );
		$at        = -1;
		$last      = count( $sources ) - 1;

		// The same images as counted above (an unclosed one is last); no bookmarks once attributes change.
		while ( $at < $last && $processor->next_tag( [ 'tag_name' => 'img' ] ) ) {
			++$at;

			if ( ! isset( $this->sent[ $at ] ) ) {
				continue;
			}

			// Runs after kses: tags dropped, references decoded as a browser does (one shared helper); set_attribute() escapes.
			$alt = \PerfLocale\Resync\MarkupRemoval::decode( wp_strip_all_tags( $answers[ $this->sent[ $at ] ] ?? '' ) );

			if ( 1 === preg_match( '/\p{L}/u', $alt ) ) {
				$processor->set_attribute( 'alt', $alt );
			}
		}

		return $processor->get_updated_html();
	}
}
