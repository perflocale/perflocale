<?php
/**
 * XLIFF import: whether a unit changes the source's block structure, block attributes or shortcodes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Xliff;

use PerfLocale\MachineTranslation\BlockStructureGuard;
use PerfLocale\MachineTranslation\HeldMarkup;
use PerfLocale\Resync\BlockJson;
use PerfLocale\Resync\MarkupRemoval;
use PerfLocale\Resync\WriteTripwire;
use PerfLocale\Translation\BlockAttributeSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A file's text keeps the source's blocks (same delimiters and attribute keys; only the attributes MT translates may
 * change, inside the MT allowlist) and adds no registered shortcode, outside the delimiters or in all, as the MT path
 * requires of a provider. Cold: the import path loads it through the PSR-4 fallback.
 *
 * @phpstan-import-type Delimiter from BlockStructureGuard
 */
final class ImportStructure {

	/** Nesting read in block attributes; deeper values must be byte-equal to the source's. */
	private const DEPTH = 16;

	/** Attribute keys that hold a URL by name: a URL suffix, or an HTML URL attribute's name. */
	private const URL_KEY = '/(href|src|srcset|url|urls|uri|link|links)$|^(action|formaction|poster|cite|background|ping|longdesc|usemap)$/i';

	/** Marks a nested object in typed attributes (attrs()); NUL keeps it apart from any key a JSON text may hold. */
	private const OBJECT_KEY = "\0o";

	/** Key of a number's text in typed attributes (attrs()); a property name may not start with NUL. */
	private const NUMBER_KEY = "\x01n";

	/**
	 * Whether an imported content or excerpt changes the source's structure (a failed read counts as a change).
	 *
	 * @param string $text    Imported text.
	 * @param string $source  The source post's stored text.
	 * @param bool   $trusted Whether the source's own markup counts as kept (SourceTrust).
	 * @return bool
	 */
	public static function changes( string $text, string $source, bool $trusted ): bool {
		$src = BlockStructureGuard::delimiters( $source );
		$out = BlockStructureGuard::delimiters( $text );

		if ( null === $src || null === $out || count( $src ) !== count( $out ) ) {
			return true;
		}

		foreach ( $src as $i => $s ) {
			$o = $out[ $i ];

			if ( $s['kind'] !== $o['kind'] || $s['name'] !== $o['name'] ) {
				return true;
			}

			$old = substr( $source, $s['start'], $s['end'] - $s['start'] );
			$new = substr( $text, $o['start'], $o['end'] - $o['start'] );

			if ( 'end' === $s['kind'] || ( $trusted && $old === $new ) ) {
				continue;
			}

			// What core's block-attribute kses changes for a low saver is no source byte the file may keep.
			if ( ! $trusted && 'core/template-part' === $o['name'] && self::core_empties_tag( $o['decoded'] ?? [], 0 ) ) {
				return true;
			}

			$a = self::attrs( $s, $source );
			$b = self::attrs( $o, $text );

			// JSON that does not decode is only accepted as the source's own bytes.
			if ( null === $a || null === $b ) {
				if ( $old !== $new ) {
					return true;
				}

				continue;
			}

			$names = BlockAttributeSource::comment_text_names( $s['name'], $a );

			if ( count( $a ) !== count( $b ) || [] !== array_diff_key( $b, $a ) ) {
				return true;
			}

			foreach ( $b as $key => $value ) {
				// A link keeps its exact bytes: any other spelling of the target is refused.
				$prose = in_array( $key, $names, true ) && ! self::is_url( $s['name'], (string) $key, $a[ $key ], $value );

				if ( ! self::kept( $a[ $key ], $value, $trusted, 0, $prose ) ) {
					return true;
				}
			}

			if ( self::moves_shortcode( $a, $b ) ) {
				return true;
			}
		}

		return self::adds_shortcode_anywhere( $source, $text, $src, $out );
	}

	/**
	 * Whether a rebuilt text adds, removes or reorders blocks, or adds a registered shortcode; block attributes may change
	 * (a failed read counts as adding).
	 *
	 * @param string $source The source text.
	 * @param string $text   The text rebuilt from it.
	 * @return bool
	 */
	public static function adds_block_or_shortcode( string $source, string $text ): bool {
		$src   = BlockStructureGuard::delimiters( $source );
		$out   = BlockStructureGuard::delimiters( $text );
		$names = static fn( array $d ): array => [ $d['kind'], $d['name'] ];

		return null === $src || null === $out || array_map( $names, $src ) !== array_map( $names, $out ) || self::adds_shortcode_anywhere( $source, $text, $src, $out );
	}

	/**
	 * Whether the text adds a registered shortcode: as stored, outside the delimiters, or as the page reads it.
	 *
	 * @param string                $source Source text.
	 * @param string                $text   Imported text.
	 * @param array<int, Delimiter> $src    The source's delimiters.
	 * @param array<int, Delimiter> $out    The text's delimiters.
	 * @return bool
	 */
	private static function adds_shortcode_anywhere( string $source, string $text, array $src, array $out ): bool {
		// Delimiters are inert comments: a shortcode moved out of one, or JSON-escaped in an attribute a block renders, would run.
		return self::adds_shortcode( $source, $text )
			|| self::adds_shortcode( MarkupRemoval::decode( self::outside( $source, $src ) ), MarkupRemoval::decode( self::outside( $text, $out ) ) )
			|| self::adds_shortcode( self::rendered( $source, $src ), self::rendered( $text, $out ) );
	}

	/**
	 * Whether core empties a template part's `tagName` at any depth (filter_block_kses_value() with
	 * filter_block_core_template_part_attributes(), 'post' allowlist); too deep counts as emptied.
	 *
	 * @param array<mixed> $attrs Decoded attributes.
	 * @param int          $depth Nesting so far.
	 * @return bool
	 */
	private static function core_empties_tag( array $attrs, int $depth ): bool {
		if ( ! function_exists( 'filter_block_core_template_part_attributes' ) ) {
			return false;
		}

		foreach ( $attrs as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( $depth >= self::DEPTH || self::core_empties_tag( $value, $depth + 1 ) ) {
					return true;
				}
			} elseif ( 'tagName' === $key && ! empty( $value ) && ( ! is_string( $value ) || '' === filter_block_core_template_part_attributes( $value, 'tagName', 'post' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an attribute holds a URL by its role (key, schema) or its value: such a value may never change.
	 *
	 * @param string $block Block name.
	 * @param string $key   Attribute key.
	 * @param mixed  $old   Source value.
	 * @param mixed  $new   Imported value.
	 * @return bool
	 */
	private static function is_url( string $block, string $key, mixed $old, mixed $new ): bool {
		$def = BlockAttributeSource::schema( $block )[ $key ] ?? null;

		if ( 1 === preg_match( self::URL_KEY, $key ) || ( is_array( $def ) && ( in_array( $def['attribute'] ?? null, [ 'href', 'src' ], true ) || 'uri' === ( $def['format'] ?? null ) ) ) ) {
			return true;
		}

		foreach ( [ $old, $new ] as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}

			// A relative reference or any scheme with a body; "Price:" or "Note: text" stay text.
			if ( in_array( MarkupRemoval::scheme( trim( MarkupRemoval::decode( $value ) ) ), [ 'http', 'https', 'ftp', 'mailto', 'tel', 'sms', 'data', 'file', 'javascript', 'vbscript' ], true ) || 1 === preg_match( '#^(//|/\S*$|\.\.?/|[?\#]\S*$|[a-z][a-z0-9+.\-]*:\S+$)#i', MarkupRemoval::url_target( $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an attribute string holds a registered shortcode more often than the source's same key, raw or decoded: a
	 * count per block would let one move to an attribute the block runs. Nested strings are byte-equal (kept()).
	 *
	 * @param array<mixed> $old Source attributes.
	 * @param array<mixed> $new Imported attributes.
	 * @return bool
	 */
	private static function moves_shortcode( array $old, array $new ): bool {
		foreach ( $new as $key => $value ) {
			$was = is_string( $old[ $key ] ?? null ) ? $old[ $key ] : '';

			if ( is_string( $value ) && ( self::adds_shortcode( $was, $value ) || self::adds_shortcode( MarkupRemoval::decode( $was ), MarkupRemoval::decode( $value ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The text as the rendered page reads it: outside the delimiters, plus every attribute string decoded as the block parser
	 * does; character references decoded as a browser does.
	 *
	 * @param string                $text       Text.
	 * @param array<int, Delimiter> $delimiters Its delimiters, in order.
	 * @return string
	 */
	private static function rendered( string $text, array $delimiters ): string {
		$view = self::outside( $text, $delimiters );

		foreach ( $delimiters as $d ) {
			$view .= self::strings( self::attrs( $d, $text ) ?? [], 0 );
		}

		return MarkupRemoval::decode( $view );
	}

	/**
	 * The strings of decoded attributes, one per line, to DEPTH (deeper values must be byte-equal, see kept()).
	 *
	 * @param array<mixed> $attrs Attributes.
	 * @param int          $depth Nesting so far.
	 * @return string
	 */
	private static function strings( array $attrs, int $depth ): string {
		$out = '';

		foreach ( $attrs as $value ) {
			if ( is_string( $value ) ) {
				$out .= "\n" . $value;
			} elseif ( is_array( $value ) && $depth < self::DEPTH ) {
				$out .= self::strings( $value, $depth + 1 );
			}
		}

		return $out;
	}

	/**
	 * The text without its block delimiters, as the rendered content joins it.
	 *
	 * @param string                                  $text       Text.
	 * @param array<int, array{start: int, end: int}> $delimiters Its delimiters, in order.
	 * @return string
	 */
	private static function outside( string $text, array $delimiters ): string {
		$out = '';
		$at  = 0;

		foreach ( $delimiters as $d ) {
			$out .= substr( $text, $at, $d['start'] - $at );
			$at   = $d['end'];
		}

		return $out . substr( $text, $at );
	}

	/**
	 * A delimiter's attributes as core decodes them: [] without JSON or for a closer, null when they do not decode.
	 *
	 * Typed for the compare: a nested object carries OBJECT_KEY (so `{}` is not `[]`) and a number is [NUMBER_KEY => its
	 * text] (so two big integers that round to one float differ). JSON that spells either key counts only as its bytes.
	 *
	 * @param array<string, mixed> $delimiter A {@see BlockStructureGuard::delimiters()} token.
	 * @param string               $html      The text the token was read from.
	 * @return array<mixed>|null
	 * @phpstan-param Delimiter $delimiter
	 */
	private static function attrs( array $delimiter, string $html ): ?array {
		if ( 'end' === $delimiter['kind'] || null === $delimiter['json'] ) {
			return [];
		}

		// Core does not decode it: compared as bytes only.
		if ( null === $delimiter['decoded'] ) {
			return null;
		}

		$json = substr( $html, $delimiter['json'][0], $delimiter['json'][1] - $delimiter['json'][0] );

		if ( false !== stripos( $json, '\\u0001' ) || BlockJson::deeper_than( $json, self::DEPTH * 4 ) ) {
			return null;
		}

		$typed = preg_replace_callback(
			'/"(?:[^"\\\\]|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/s',
			static fn( array $t ): string => '"' === $t[0][0] ? $t[0] : '{"\\u0001n":"' . $t[0] . '"}',
			$json
		);
		$obj   = is_string( $typed ) ? BlockJson::decode( $typed ) : null;

		return null === $obj ? null : (array) self::typed( $obj, true );
	}

	/**
	 * A decoded value with each nested object marked and each number as its text (attrs()).
	 *
	 * @param mixed $value Decoded value.
	 * @param bool  $top   Whether this is the attributes object itself (left unmarked).
	 * @return mixed
	 */
	private static function typed( mixed $value, bool $top = false ): mixed {
		if ( $value instanceof \stdClass ) {
			$vars = get_object_vars( $value );

			if ( 1 === count( $vars ) && is_string( $vars[ self::NUMBER_KEY ] ?? null ) ) {
				return $vars;
			}

			$out = $top ? [] : [ self::OBJECT_KEY => true ];

			foreach ( $vars as $key => $item ) {
				$out[ $key ] = self::typed( $item );
			}

			return $out;
		}

		return is_array( $value ) ? array_map( [ self::class, 'typed' ], $value ) : $value;
	}

	/**
	 * Whether a new attribute value keeps the old one's shape: same keys, same values, text that MT translates ($text)
	 * changed only inside the allowlist.
	 *
	 * @param mixed $old     Source value.
	 * @param mixed $new     Imported value.
	 * @param bool  $trusted Whether the source's own text counts as kept.
	 * @param int   $depth   Nesting so far.
	 * @param bool  $text    Whether this string may change (a URL, id or setting may not).
	 * @return bool
	 */
	private static function kept( mixed $old, mixed $new, bool $trusted, int $depth, bool $text ): bool {
		if ( is_string( $new ) ) {
			if ( ! is_string( $old ) || ( ! $text && $old !== $new ) ) {
				return false;
			}

			if ( $trusted && $old === $new ) {
				return true;
			}

			require_once __DIR__ . '/../MachineTranslation/HeldMarkup.php';

			return ! HeldMarkup::adds_markup( $new, $trusted ? $old : '' ) && ! WriteTripwire::script_url( $new );
		}

		if ( is_array( $new ) ) {
			if ( ! is_array( $old ) || count( $old ) !== count( $new ) || [] !== array_diff_key( $new, $old ) ) {
				return false;
			}

			if ( $depth >= self::DEPTH ) {
				return $old === $new;
			}

			foreach ( $new as $key => $value ) {
				if ( ! self::kept( $old[ $key ], $value, $trusted, $depth + 1, false ) ) {
					return false;
				}
			}

			return true;
		}

		return $old === $new;
	}

	/**
	 * Whether the text holds a registered shortcode more often than the source; an unreadable text counts as adding.
	 *
	 * @param string $source Source text.
	 * @param string $text   Imported text.
	 * @return bool
	 */
	public static function adds_shortcode( string $source, string $text ): bool {
		$tags = array_values( array_filter( array_map( 'strval', array_keys( (array) ( $GLOBALS['shortcode_tags'] ?? [] ) ) ), static fn( string $t ): bool => '' !== $t ) );

		if ( [] === $tags || ! str_contains( $text, '[' ) || ! function_exists( 'get_shortcode_regex' ) ) {
			return false;
		}

		$regex = '/' . get_shortcode_regex( $tags ) . '/s';
		$old   = self::shortcodes( $source, $regex, 0 );
		$new   = self::shortcodes( $text, $regex, 0 );

		if ( null === $old || null === $new ) {
			return true;
		}

		foreach ( $new as $tag => $count ) {
			if ( $count > ( $old[ $tag ] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Registered shortcode tags of a text by name, enclosed ones included ([[tag]] is text); null when the match fails.
	 *
	 * @param string $text  Text.
	 * @param string $regex Core's shortcode expression.
	 * @param int    $depth Nesting so far.
	 * @return array<string, int>|null
	 */
	private static function shortcodes( string $text, string $regex, int $depth ): ?array {
		if ( ! str_contains( $text, '[' ) ) {
			return [];
		}

		if ( $depth >= self::DEPTH || false === preg_match_all( $regex, $text, $matches, PREG_SET_ORDER ) ) {
			return null;
		}

		$counts = [];

		foreach ( $matches as $m ) {
			if ( '[' === $m[1] && ']' === $m[6] ) {
				continue;
			}

			$counts[ $m[2] ] = ( $counts[ $m[2] ] ?? 0 ) + 1;
			$inner           = self::shortcodes( (string) ( $m[5] ?? '' ), $regex, $depth + 1 );

			if ( null === $inner ) {
				return null;
			}

			foreach ( $inner as $tag => $count ) {
				$counts[ $tag ] = ( $counts[ $tag ] ?? 0 ) + $count;
			}
		}

		return $counts;
	}
}
