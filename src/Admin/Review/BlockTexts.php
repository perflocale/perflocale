<?php
/**
 * The readable text of a block's markup, for the Review update screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits block markup into short text segments (paragraph, heading, list item, cell, caption, citation, code, media
 * file name and alt text). Text is decoded once and never holds markup; the caller escapes it.
 *
 * @phpstan-type Segment array{kind: string, text: string}
 */
final class BlockTexts {

	/** Tags that start a segment, by kind. */
	private const KINDS = [
		'p'          => 'p',
		'div'        => 'p',
		'blockquote' => 'p',
		'dt'         => 'p',
		'dd'         => 'p',
		'h1'         => 'h',
		'h2'         => 'h',
		'h3'         => 'h',
		'h4'         => 'h',
		'h5'         => 'h',
		'h6'         => 'h',
		'li'         => 'li',
		'td'         => 'cell',
		'th'         => 'cell',
		'figcaption' => 'caption',
		'caption'    => 'caption',
		'cite'       => 'cite',
		'pre'        => 'pre',
	];

	/** Tags whose content is never text. */
	private const SKIP = [ 'script', 'style', 'template', 'svg', 'math', 'noscript' ];

	/** Tags that name a media file. */
	private const MEDIA = [ 'img', 'video', 'audio', 'source', 'embed' ];

	/**
	 * Decode character references as the browser shows them; the one decoder of this screen.
	 *
	 * @param string $text Text without tags.
	 * @return string
	 */
	public static function decode( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The segments of a block's markup, in order; empty segments are dropped.
	 *
	 * @param string $markup Block markup (one block with its inner blocks).
	 * @return list<array{kind: string, text: string}>
	 * @phpstan-return list<Segment>
	 */
	public static function segments( string $markup ): array {
		$last = strrpos( $markup, '<!--' );

		// A comment that never closes is shown as it is: the split would scan to the end from each one (quadratic).
		$tokens = false !== $last && false === strpos( $markup, '-->', $last + 4 ) ? false : preg_split( '/(<!--.*?-->|<[^>]*>)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );

		if ( false === $tokens ) {
			return '' === trim( $markup ) ? [] : [ self::segment( 'p', $markup ) ];
		}

		$out     = [];
		$kind    = 'p';
		$text    = '';
		$ordered = 0;
		$skip    = '';

		foreach ( $tokens as $token ) {
			if ( '<' !== $token[0] || ! preg_match( '#^<(/?)([a-zA-Z][a-zA-Z0-9-]*)#', $token, $m ) ) {
				if ( '' === $skip && ! str_starts_with( $token, '<!--' ) ) {
					$text .= $token;
				}

				continue;
			}

			$close = '/' === $m[1];
			$tag   = strtolower( $m[2] );

			if ( '' !== $skip ) {
				$skip = $close && $tag === $skip ? '' : $skip;
				continue;
			}

			if ( in_array( $tag, self::SKIP, true ) ) {
				$skip = $close || str_ends_with( $token, '/>' ) ? '' : $tag;
				continue;
			}

			if ( 'br' === $tag ) {
				$text .= "\n";
				continue;
			}

			if ( 'ol' === $tag ) {
				$ordered += $close ? -1 : 1;
			}

			if ( ! $close && in_array( $tag, self::MEDIA, true ) ) {
				$out[] = self::flush( $kind, $text );
				$text  = '';
				$out[] = self::media( $token );
				continue;
			}

			if ( isset( self::KINDS[ $tag ] ) ) {
				$out[] = self::flush( $kind, $text );
				$text  = '';
				$kind  = $close ? 'p' : ( 'li' === self::KINDS[ $tag ] && $ordered > 0 ? 'oli' : self::KINDS[ $tag ] );
			}
		}

		$out[] = self::flush( $kind, $text );

		return array_values( array_filter( $out ) );
	}

	/**
	 * The plain text of markup on one line (tags dropped, entities decoded once, spaces folded).
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	public static function plain( string $markup ): string {
		return implode( ' ', array_column( self::segments( $markup ), 'text' ) );
	}

	/**
	 * A segment of collected text, or null when it holds none.
	 *
	 * @param string $kind Kind.
	 * @param string $text Raw text (character references not decoded yet).
	 * @return array{kind: string, text: string}|null
	 */
	private static function flush( string $kind, string $text ): ?array {
		$text = trim( self::fold( self::decode( $text ) ) );

		return '' === $text ? null : self::segment( 'pre' === $kind ? 'pre' : $kind, $text );
	}

	/**
	 * Spaces and line breaks folded as a browser shows them; an explicit line break (br) stays.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function fold( string $text ): string {
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( '/[ \t\r\f\v]+/u', ' ', $line ) ), explode( "\n", str_replace( "\r\n", "\n", $text ) ) );

		return implode( "\n", array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}

	/**
	 * One segment.
	 *
	 * @param string $kind Kind.
	 * @param string $text Text.
	 * @return array{kind: string, text: string}
	 */
	private static function segment( string $kind, string $text ): array {
		return [
			'kind' => $kind,
			'text' => $text,
		];
	}

	/**
	 * The media segment of an img, video, audio, source or embed tag: its file name and alt text.
	 *
	 * @param string $tag The opening tag.
	 * @return array{kind: string, text: string}|null
	 */
	private static function media( string $tag ): ?array {
		$src  = self::attr( $tag, 'src' );
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		$file = '' === $path ? '' : rawurldecode( basename( $path ) );
		$alt  = self::attr( $tag, 'alt' );
		$out  = [];

		if ( '' !== $file ) {
			/* translators: %s: a media file name such as "shop-front.jpg". */
			$out[] = sprintf( __( 'File: %s.', 'perflocale' ), $file );
		}

		if ( '' !== $alt ) {
			/* translators: %s: the image's alternative text. */
			$out[] = sprintf( __( 'Alt text: %s.', 'perflocale' ), $alt );
		}

		return [] === $out ? null : self::segment( 'media', implode( ' ', $out ) );
	}

	/**
	 * The link and media addresses in a part's markup, from attributes and block comments; the segments leave them out.
	 *
	 * @param string $markup Block or classic markup.
	 * @return list<string>
	 */
	public static function addresses( string $markup ): array {
		$found = [];

		if ( preg_match_all( '/\s(?:href|src|srcset|action|formaction|poster|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $markup, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as $m ) {
				$found[] = self::decode( $m[3] ?? $m[2] ?? $m[1] ?? '' );
			}
		}

		if ( preg_match_all( '#"\w*(?:url|href|src|link)"\s*:\s*("(?:[^"\\\\]|\\\\.)*")#i', $markup, $keys ) ) {
			foreach ( $keys[1] as $value ) {
				$found[] = json_decode( $value );
			}
		}

		return array_values( array_unique( array_filter( $found, static fn( mixed $url ): bool => is_string( $url ) && '' !== trim( $url ) ) ) );
	}

	/**
	 * One attribute's decoded value; '' when absent.
	 *
	 * @param string $tag  The opening tag.
	 * @param string $name Attribute name.
	 * @return string
	 */
	private static function attr( string $tag, string $name ): string {
		if ( ! preg_match( '/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $m ) ) {
			return '';
		}

		return trim( self::fold( self::decode( $m[1] . ( $m[2] ?? '' ) . ( $m[3] ?? '' ) ) ) );
	}
}
