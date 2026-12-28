<?php
/**
 * String translations saved or imported by a writer without unfiltered_html.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

defined( 'ABSPATH' ) || exit;

/**
 * Stopgap (L-9224) for core printing some translations raw in a double-quoted attribute (admin-bar.php `value="'
 * . __( 'Search' )`); REMOVE it when MUST #10 lands (L-9225). Loaded by writers, and by map and file builds for a value
 * with a `"`, `&` or backslash (L-10896).
 *
 * @since 1.0.8.1
 */
final class UntrustedTranslation {

	/** The encoded `<`, `>`, `"` and `'` that html_entity_decode() turns back (regex); esc_html() of WordPress 6.4 undoes an `&amp;` before. */
	private const LT = '&(?:amp;)*(?:lt|#0*60|#[xX]0*3[cC]);';
	private const GT = '(?:&(?:amp;)*(?:gt|#0*62|#[xX]0*3[eE]);|>)';
	private const DQ = '&(?:amp;)*(?:quot|#0*34|#[xX]0*22);';
	private const SQ = '&(?:amp;)*#(?:0*39|[xX]0*27);';

	/** A backslash, raw or encoded (regex). */
	private const SLASH = '(?:\\\\|&(?:amp;)*(?:bsol|#0*92|#[xX]0*5[cC]);)';

	/**
	 * A run of backslashes (1) before a character code as JSON and scripts write it, octal too: 2 the start of one, empty
	 * too, that a filled placeholder, an entity, a tag or text joined after the value can finish; 3 to 6 a whole one.
	 */
	private const CODE = '/(' . self::SLASH . '++)(?:(u[0-9a-fA-F]{0,3}|u\{[0-9a-fA-F]*|x[0-9a-fA-F]?|[0-7]{0,2})(?=[%&<]|$)|u([0-9a-fA-F]{4})|u\{0*([0-9a-fA-F]{1,6})\}|x([0-9a-fA-F]{2})|([0-3][0-7]{2}|[0-7]{2}))/D';

	/** U+2060, invisible: `<` before it never opens a tag. */
	private const JOINER = "\u{2060}";

	/**
	 * Whether the acting writer keeps its bytes: `unfiltered_html`, or WP-CLI without a user (shell access).
	 *
	 * @return bool
	 */
	public static function trusted(): bool {
		return current_user_can( 'unfiltered_html' ) || ( defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id() );
	}

	/**
	 * Kses with the post allowlist (only with `<`: kses would encode `&` and `>`), then quotes().
	 *
	 * @param string $value       Translation as supplied.
	 * @param string $original    The string's original; '' when unknown (strict).
	 * @param int    $language_id The translation's language, for its quote marks; 0 when unknown.
	 * @return string
	 */
	public static function clean( string $value, string $original = '', int $language_id = 0 ): string {
		return self::quotes( str_contains( $value, '<' ) ? wp_kses_post( $value ) : $value, $original, $language_id );
	}

	/**
	 * A kses'd or tag-free value that opens no tag and closes no attribute the original does not, also after one entity
	 * decode (WP_Scripts::localize()): a raw or encoded `"` the original lacks becomes the language's own quote mark, a tag
	 * holding such a raw one becomes text, and an encoded `<` that could open a tag gets a word joiner after it. NUL bytes go,
	 * and backslashes as unescaped() says.
	 *
	 * @param string $value       Kses'd or tag-free translation.
	 * @param string $original    The string's original; '' when unknown (strict).
	 * @param int    $language_id The translation's language, for its quote marks; 0 when unknown.
	 * @return string
	 */
	public static function quotes( string $value, string $original = '', int $language_id = 0 ): string {
		// NUL ends a plural form in the translation files (TranslationFileLoader splits on it).
		$value = str_replace( "\0", '', $value );

		// Themes print translations inside a block comment's JSON, which decodes once more.
		if ( false !== strpbrk( $value, '\\&' ) ) {
			$value = self::unescaped( $value, $original );
		}

		if ( ! str_contains( $value, '"' ) && 1 !== preg_match( '/' . self::LT . '|' . self::DQ . '|' . self::SQ . '/', $value ) ) {
			return $value;
		}

		$raw  = str_contains( $original, '"' );
		$text = implode( '|', array_filter( [ $raw ? '' : '"', 1 === preg_match( '/' . self::DQ . '/', $original ) ? '' : self::DQ ] ) );
		$out  = '';
		$last = '';

		// Tags (odd parts) split as wp_kses_split() splits them; a failed split makes every tag text.
		$parts = preg_split( '%(<!--.*?(?:-->|$)|<[^>]*(?:>|$))%s', $value, -1, PREG_SPLIT_DELIM_CAPTURE );

		foreach ( false === $parts ? [ self::as_text( $value ) ] : $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$out .= self::joined( self::marked( $part, $text, $language_id, str_starts_with( $last, '</' ) ), $original );
			} elseif ( str_contains( $original, $part ) ) {
				$out .= $part;
			} elseif ( ! $raw && str_contains( $part, '"' ) ) {
				$out .= self::joined( self::marked( self::as_text( $part ), $text, $language_id ), $original );
			} else {
				// No encoded quote may close an attribute of a kept tag, whatever the original holds.
				$part = self::marked( $part, self::DQ, $language_id );
				$part = str_contains( $part, "'" ) ? (string) preg_replace( '/' . self::SQ . '/', '’', $part ) : $part;
				// An element's attribute values stay closed (kses quotes each), so its URLs keep their bytes.
				$out .= 1 === preg_match( '%^</?[a-zA-Z][^>]*>$%D', $part ) ? $part : self::joined( $part, $original );
			}

			$last = $part;
		}

		return $out;
	}

	/**
	 * $value without the backslashes the original lacks that write a markup character as a code, or could once the value is
	 * filled and printed. Dropped, not replaced: right in HTML, scripts and plain text. One whose next characters exclude
	 * that stays: date formats (`j \d\e F`, `\u\m`), most paths and patterns. '' when nothing else was there.
	 *
	 * @param string $value    Translation with a backslash or `&`.
	 * @param string $original The string's original; '' when unknown (strict).
	 * @return string
	 */
	private static function unescaped( string $value, string $original ): string {
		// Again until nothing changes: a dropped backslash can join the text around it into another code.
		do {
			$before = $value;
			$value  = preg_replace_callback(
				self::CODE,
				static fn( array $found ): string => self::writes_markup( $found, $before, $original ) ? substr( $found[0][0], strlen( $found[1][0] ) ) : $found[0][0],
				$before,
				-1,
				$count,
				PREG_OFFSET_CAPTURE
			) ?? (string) preg_replace( '/' . self::SLASH . '/', '', $before );
		} while ( $value !== $before );

		return $value;
	}

	/**
	 * Whether a CODE match writes a character that is markup, or can still become one, and the original does not write it there.
	 *
	 * @param array<array{0: string, 1: int}> $found    The match, with offsets.
	 * @param string                          $value    The value it is in.
	 * @param string                          $original The string's original.
	 * @return bool
	 */
	private static function writes_markup( array $found, string $value, string $original ): bool {
		[ $code, $at ] = $found[0];
		$end           = $at + strlen( $code );
		$next          = $value[ $end ] ?? '';
		$hex           = ( $found[3][0] ?? '' ) . ( $found[4][0] ?? '' ) . ( $found[5][0] ?? '' );
		$octal         = $found[6][0] ?? '';

		// Only a start: the original must have it before the same end or placeholder. Of several placeholders another could stand here.
		if ( '' === $hex . $octal ) {
			if ( '' === $next ) {
				return ! self::holds( $original, $code, '$' );
			}

			return 1 !== substr_count( $original, '%' ) || 1 !== preg_match( '/\G%(?:\d+\$)?[a-zA-Z]/', $value, $placeholder, 0, $end )
				|| ! self::holds( $original, $code . $placeholder[0] );
		}

		$char = '' !== $octal ? octdec( $octal ) : hexdec( $hex );

		// `<` before a space, a digit or `=` opens no tag.
		if ( $char > 127 || ! str_contains( '<"&\':\\', chr( (int) $char ) ) || ( 60 === $char && 1 === preg_match( '/[\s\d=]/', $next ) ) ) {
			return false;
		}

		// `&` or a backslash before these could start an entity or another code.
		if ( ( 38 === $char || 92 === $char ) && 1 === preg_match( '/[#a-zA-Z0-9\\\\%&<]/', $next ) ) {
			return true;
		}

		// Of `<` only the original's whole tag stays.
		$tag = 60 === $char && str_contains( $original, $code ) ? preg_split( '/(?<=[>])|(?<=\\\\u003[eE])/', substr( $value, $end ), 2 )[0] ?? '' : '';

		return ! self::holds( $original, $code . $tag );
	}

	/**
	 * Whether $original has $code, which starts with a run of backslashes, with no longer run there.
	 *
	 * @param string $original The string's original.
	 * @param string $code     Code.
	 * @param string $after    Regex that must follow.
	 * @return bool
	 */
	private static function holds( string $original, string $code, string $after = '' ): bool {
		return str_contains( $original, $code ) && 1 === preg_match( '/(?<!\\\\|;)' . preg_quote( $code, '/' ) . $after . '/D', $original );
	}

	/**
	 * Markup shown as text.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	private static function as_text( string $markup ): string {
		return strtr(
			$markup,
			[
				'<' => '&lt;',
				'>' => '&gt;',
			]
		);
	}

	/**
	 * $text with every match of $quotes as the language's opening or closing mark (QuoteMarks, loaded only for a match).
	 *
	 * @param string $text        Text or one tag.
	 * @param string $quotes      Regex alternatives; '' for none.
	 * @param int    $language_id Language.
	 * @param bool   $after_tag   Whether $text follows a closing tag, so a mark at its start closes.
	 * @return string
	 */
	private static function marked( string $text, string $quotes, int $language_id, bool $after_tag = false ): string {
		return '' === $quotes ? $text : (string) preg_replace_callback(
			'/' . $quotes . '/',
			static function ( array $found ) use ( $text, $language_id, $after_tag ): string {
				require_once __DIR__ . '/QuoteMarks.php';

				$at    = (int) $found[0][1];
				$opens = 0 === $at ? ! $after_tag : 1 === preg_match( '/(?:[\s(\[{>]|=["\']?|\xC2\xA0|&nbsp;)$/D', substr( $text, max( 0, $at - 6 ), min( 6, $at ) ) );

				return QuoteMarks::of( $language_id )[ $opens ? 0 : 1 ];
			},
			$text,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
	}

	/**
	 * $text with a word joiner after each encoded `<` that a decode could turn into a tag, except a tag the original shows.
	 * `<` before a space, a digit or `=` opens none.
	 *
	 * @param string $text     Text.
	 * @param string $original The string's original.
	 * @return string
	 */
	private static function joined( string $text, string $original ): string {
		return (string) preg_replace_callback(
			'/(' . self::LT . ')(?![\s\d=]|' . self::JOINER . ')((?:[^&>]++|(?!' . self::LT . '|' . self::GT . ')&)*+' . self::GT . ')?/',
			static fn( array $found ): string => isset( $found[2] ) && str_contains( $original, $found[0] ) ? $found[0] : $found[1] . self::JOINER . ( $found[2] ?? '' ),
			$text
		);
	}

	/**
	 * A cell a source-text change carries (moved or copied), as it may be stored under the new original: its writer is
	 * unknown, so quotes() applies, and clean() when the actor lacks unfiltered_html (the least trusted of the two).
	 *
	 * @since 1.0.8.2
	 *
	 * @param string      $value       The carried translation.
	 * @param string|null $forms       Its extra_forms JSON, or null.
	 * @param string      $original    The destination's stored original.
	 * @param bool        $trusted     Whether the actor keeps its bytes ({@see self::trusted()}).
	 * @param int         $language_id The cell's language.
	 * @return array{0: string, 1: string|false|null} The value and the forms JSON to store; forms that are not a JSON list
	 *                                                of strings carry as null; false: sanitised forms cannot be encoded.
	 */
	public static function carried( string $value, ?string $forms, string $original, bool $trusted, int $language_id = 0 ): array {
		$safe = static fn( string $text ): string => $trusted ? self::quotes( $text, $original, $language_id ) : self::clean( $text, $original, $language_id );
		$list = null === $forms ? null : json_decode( $forms, true );

		// Not array_is_list(): Plugin Check flags it as WordPress 6.5.
		if ( ! is_array( $list ) || array_values( $list ) !== $list || array_filter( $list, 'is_string' ) !== $list ) {
			return [ $safe( $value ), null ];
		}

		$safe_list = array_map( $safe, $list );

		return [ $safe( $value ), $safe_list === $list ? $forms : \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( $safe_list ) ];
	}
}
