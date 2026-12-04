<?php
/**
 * Block delimiter reader that follows the loaded core parser.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads block delimiters as the loaded WP_Block_Parser does: through core's WP_Block_Processor when that parser uses it
 * (7.2+), else with the regex of 6.4-7.1. Loaded on first use by cold readers only.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-type Token array{kind: string, closer: bool, void: bool, name: string, ns_given: bool, start: int, end: int, json: array{int, int}|null, attrs: array<mixed>|null, consumed: bool}
 */
final class BlockGrammar {

	/** WP_Block_Parser::next_token()'s delimiter regex in WordPress 6.4.15 and 7.1.5, byte for byte. */
	public const REGEX = '/<!--[ \t\f\r\n]+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)[ \t\f\r\n]+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}[ \t\f\r\n]+\/?-->).)*+)?}[ \t\f\r\n]+)?(?P<void>\/)?-->/s';

	/** The plugin's own delimiter regex before 1.0.8.1 (PCRE \s takes a vertical tab too): how stored menu records counted. */
	private const LEGACY_REGEX = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/** Grammar modes; legacy is never the loaded core's. */
	public const MODE_PROCESSOR = 'processor';
	public const MODE_REGEX     = 'regex';
	public const MODE_UNKNOWN   = 'unknown';
	public const MODE_LEGACY    = 'legacy';

	/** Token kinds. */
	public const OPENER = 'opener';
	public const CLOSER = 'closer';
	public const VOID   = 'void';

	/** Delimiter whitespace of both grammars. */
	private const WHITESPACE = " \t\n\r\f";

	/** Read as [core/a, core/c] by the regex grammar and as [freeform, core/c] by the processor grammar. */
	private const PROBE = '<!-- wp:a {"b":"-->"} /--><!-- wp:c /-->';

	/**
	 * Conclusive mode of this process; 'unknown' is never kept, so a later call retries.
	 *
	 * @var string|null
	 */
	private static ?string $mode = null;

	/**
	 * Mode set by tests.
	 *
	 * @var string|null
	 */
	private static ?string $forced = null;

	/**
	 * The grammar of the loaded core parser.
	 *
	 * @return string One of the MODE_* constants.
	 */
	public static function mode(): string {
		if ( null !== self::$forced ) {
			return self::$forced;
		}

		if ( null !== self::$mode ) {
			return self::$mode;
		}

		if ( ! class_exists( '\WP_Block_Parser', false ) ) {
			return self::MODE_UNKNOWN;
		}

		try {
			$tree = ( new \WP_Block_Parser() )->parse( self::PROBE );
		} catch ( \Throwable $e ) {
			return self::MODE_UNKNOWN;
		}

		$shape = [];

		foreach ( $tree as $block ) {
			$shape[] = [ $block['blockName'] ?? null, $block['innerHTML'] ?? null ];
		}

		if ( [ [ 'core/a', '' ], [ 'core/c', '' ] ] === $shape ) {
			self::$mode = self::MODE_REGEX;
		} elseif ( [ [ null, '<!-- wp:a {"b":"-->"} /-->' ], [ 'core/c', '' ] ] === $shape && class_exists( '\WP_Block_Processor', false ) && class_exists( '\WP_HTML_Span', false ) ) {
			self::$mode = self::MODE_PROCESSOR;
		}

		return self::$mode ?? self::MODE_UNKNOWN;
	}

	/**
	 * Whether a write that depends on the site's parser may run: core's grammar is known, or no core parser is loaded.
	 *
	 * @return bool
	 */
	public static function reference_ready(): bool {
		return self::MODE_UNKNOWN !== self::mode() || ! class_exists( '\WP_Block_Parser', false );
	}

	/**
	 * Test seam: force a mode (null clears it and the memo).
	 *
	 * @param string|null $mode Mode or null.
	 * @return void
	 */
	public static function force( ?string $mode ): void {
		self::$forced = $mode;
		self::$mode   = null;
	}

	/**
	 * The delimiters of a text, lazily. The generator returns false when the regex failed (PCRE limit), which ends the
	 * walk there as core's 7.1 parser does.
	 *
	 * @param string      $html Text.
	 * @param string|null $mode Grammar; null: the loaded core's (regex when unknown).
	 * @return \Generator<int, array<string, mixed>, mixed, bool>
	 * @phpstan-return \Generator<int, Token, mixed, bool>
	 */
	public static function each( string $html, ?string $mode = null ): \Generator {
		$mode ??= self::mode();
		$depth = 0;
		$open  = true;

		if ( self::MODE_PROCESSOR === $mode ) {
			$processor = new \WP_Block_Processor( $html );

			while ( $processor->next_delimiter() ) {
				$span   = $processor->get_span();
				$type   = $processor->get_delimiter_type();
				$closer = $processor->has_closing_flag();
				$kind   = \WP_Block_Processor::VOID === $type ? self::VOID : ( \WP_Block_Processor::CLOSER === $type ? self::CLOSER : self::OPENER );

				if ( null === $span ) {
					return true;
				}

				$text  = substr( $html, $span->start, $span->length );
				$json  = self::json_range( $text, $span->start );
				$attrs = self::CLOSER === $kind ? null : ( $processor->allocate_and_return_parsed_attributes() ?? ( JSON_ERROR_NONE === $processor->get_last_json_error() ? [] : null ) );
				$name  = (string) $processor->get_block_type();

				[ $depth, $open, $consumed ] = self::consume( $kind, $depth, $open );

				yield [
					'kind'     => $kind,
					'closer'   => $closer,
					'void'     => self::VOID === $kind,
					'name'     => $name,
					'ns_given' => self::namespace_given( $text ),
					'start'    => $span->start,
					'end'      => $span->start + $span->length,
					'json'     => $json,
					'attrs'    => $attrs,
					'consumed' => $consumed,
				];
			}

			return true;
		}

		$offset = 0;
		$regex  = self::MODE_LEGACY === $mode ? self::LEGACY_REGEX : self::REGEX;

		while ( true ) {
			$m     = [];
			$found = preg_match( $regex, $html, $m, PREG_OFFSET_CAPTURE, $offset );

			if ( false === $found ) {
				return false;
			}

			if ( 1 !== $found ) {
				return true;
			}

			$start  = (int) $m[0][1];
			$end    = $start + strlen( $m[0][0] );
			$closer = -1 !== $m['closer'][1];
			$void   = isset( $m['void'] ) && -1 !== $m['void'][1];
			$kind   = $void ? self::VOID : ( $closer ? self::CLOSER : self::OPENER );
			$given  = -1 !== $m['namespace'][1];
			$json   = null;
			$attrs  = self::CLOSER === $kind ? null : [];

			if ( isset( $m['attrs'] ) && -1 !== $m['attrs'][1] ) {
				$json = [ (int) $m['attrs'][1], (int) $m['attrs'][1] + strlen( rtrim( $m['attrs'][0], self::WHITESPACE ) ) ];

				// 7.1 decodes the group with its trailing whitespace (a form feed there fails).
				if ( self::CLOSER !== $kind ) {
					$decoded = json_decode( $m['attrs'][0], true );
					$attrs   = is_array( $decoded ) ? $decoded : null;
				}
			}

			[ $depth, $open, $consumed ] = self::consume( $kind, $depth, $open );

			yield [
				'kind'     => $kind,
				'closer'   => $closer,
				'void'     => $void,
				'name'     => ( $given ? $m['namespace'][0] : 'core/' ) . $m['name'][0],
				'ns_given' => $given,
				'start'    => $start,
				'end'      => $end,
				'json'     => $json,
				'attrs'    => $attrs,
				'consumed' => $consumed,
			];

			$offset = $end;
		}
	}

	/**
	 * All delimiters of a text.
	 *
	 * @param string      $html Text.
	 * @param string|null $mode Grammar; null: the loaded core's.
	 * @return list<array<string, mixed>>|null Null when the regex failed.
	 * @phpstan-return list<Token>|null
	 */
	public static function tokens( string $html, ?string $mode = null ): ?array {
		$walk = self::each( $html, $mode );
		$out  = [];

		foreach ( $walk as $token ) {
			$out[] = $token;
		}

		return $walk->getReturn() ? $out : null;
	}

	/**
	 * The text with chosen delimiters rewritten; every other byte kept.
	 *
	 * @param string   $html          Text.
	 * @param callable $rewrite       Token and its bytes to the new bytes.
	 * @param bool     $consumed_only Only delimiters core's parser consumes.
	 * @return string|null Null when the regex failed.
	 * @phpstan-param callable(Token, string): string $rewrite
	 */
	public static function replace( string $html, callable $rewrite, bool $consumed_only ): ?string {
		$tokens = self::tokens( $html );

		if ( null === $tokens ) {
			return null;
		}

		$out    = '';
		$offset = 0;

		foreach ( $tokens as $t ) {
			if ( $consumed_only && ! $t['consumed'] ) {
				continue;
			}

			$out   .= substr( $html, $offset, $t['start'] - $offset ) . $rewrite( $t, substr( $html, $t['start'], $t['end'] - $t['start'] ) );
			$offset = $t['end'];
		}

		return $out . substr( $html, $offset );
	}

	/**
	 * Whether the parser keeps an inner chunk: 7.2 keeps any non-empty one; 7.1 keeps a nested block's trailing chunk
	 * always and others when not empty() (so "0" is dropped).
	 *
	 * @param string $chunk           Chunk.
	 * @param bool   $nested_trailing Trailing chunk of an inner block.
	 * @return bool
	 */
	public static function keeps_chunk( string $chunk, bool $nested_trailing ): bool {
		if ( self::MODE_PROCESSOR === self::mode() ) {
			return '' !== $chunk;
		}

		return $nested_trailing || ( '' !== $chunk && '0' !== $chunk );
	}

	/**
	 * The json_decode() flags of the active attribute decode (7.2 substitutes invalid UTF-8).
	 *
	 * @return int
	 */
	public static function decode_flags(): int {
		return self::MODE_PROCESSOR === self::mode() ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
	}

	/**
	 * Cheap prefilter: whether a text can hold a delimiter at all (any whitespace after the comment start).
	 *
	 * @param string $html Text.
	 * @return bool
	 */
	public static function may_hold( string $html ): bool {
		return str_contains( $html, 'wp:' ) && str_contains( $html, '<!--' );
	}

	/**
	 * The one delimiter a text is exactly, else null.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>|null
	 * @phpstan-return Token|null
	 */
	public static function one( string $text ): ?array {
		$tokens = self::tokens( $text );

		return null !== $tokens && 1 === count( $tokens ) && 0 === $tokens[0]['start'] && strlen( $text ) === $tokens[0]['end'] ? $tokens[0] : null;
	}

	/**
	 * Whether block_parser_class names another class than core's parser (read per call: it can change in a request).
	 *
	 * @return bool
	 */
	public static function site_parser_replaced(): bool {
		if ( ! function_exists( 'apply_filters' ) ) {
			return false;
		}

		$class = apply_filters( 'block_parser_class', 'WP_Block_Parser' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, read as parse_blocks() reads it.

		return ! is_string( $class ) || 'wp_block_parser' !== strtolower( ltrim( $class, '\\' ) );
	}

	/**
	 * Whether the site's parser (parse_blocks()) reads the same blocks, names and depths in order, as this reader; null
	 * when this reader failed (a PCRE failure): a failed read, never a disagreement that leaves the content as it is.
	 *
	 * @param string                          $doc    Document.
	 * @param list<array<string, mixed>>|null $tokens Its tokens() when the caller has them; null: read here.
	 * @return bool|null
	 * @phpstan-param list<Token>|null $tokens
	 */
	public static function site_agrees( string $doc, ?array $tokens = null ): ?bool {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return false;
		}

		$tokens ??= self::tokens( $doc );

		if ( null === $tokens ) {
			return null;
		}

		$mine  = [];
		$depth = 0;

		foreach ( $tokens as $t ) {
			if ( ! $t['consumed'] ) {
				break;
			}

			if ( self::CLOSER === $t['kind'] ) {
				--$depth;
				continue;
			}

			$mine[] = [ $depth, $t['name'] ];
			$depth += self::OPENER === $t['kind'] ? 1 : 0;
		}

		$theirs = [];
		self::walk( parse_blocks( $doc ), 0, $theirs );

		return $mine === $theirs;
	}

	/**
	 * Depth and name of every named block, in document order, to 64 levels.
	 *
	 * @param mixed                   $blocks Parsed blocks.
	 * @param int                     $depth  Depth.
	 * @param list<array{int, mixed}> $out    Collected.
	 * @return void
	 */
	private static function walk( mixed $blocks, int $depth, array &$out ): void {
		if ( ! is_array( $blocks ) || $depth > 64 ) {
			return;
		}

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( null !== ( $block['blockName'] ?? null ) ) {
				$out[] = [ $depth, $block['blockName'] ];
			}

			self::walk( $block['innerBlocks'] ?? [], $depth + 1, $out );
		}
	}

	/**
	 * Depth bookkeeping as core's parser: a closer with no open block stops it (the rest is freeform).
	 *
	 * @param string $kind  Token kind.
	 * @param int    $depth Open blocks before the token.
	 * @param bool   $open  Whether core still consumes tokens.
	 * @return array{int, bool, bool} Depth after, still consuming after, this token consumed.
	 */
	private static function consume( string $kind, int $depth, bool $open ): array {
		if ( ! $open ) {
			return [ $depth, false, false ];
		}

		if ( self::CLOSER === $kind ) {
			return 0 === $depth ? [ 0, false, false ] : [ $depth - 1, true, true ];
		}

		return [ $depth + ( self::OPENER === $kind ? 1 : 0 ), true, true ];
	}

	/**
	 * The JSON range of a matched processor delimiter: first '{' to the last '}' before the whitespace, '/' and '-->'
	 * (the processor's own json_at/json_length rule; core keeps them private).
	 *
	 * @param string $text  Delimiter bytes.
	 * @param int    $start Its offset.
	 * @return array{int, int}|null
	 */
	private static function json_range( string $text, int $start ): ?array {
		$open = strpos( $text, '{' );

		if ( false === $open ) {
			return null;
		}

		$tail = substr( $text, 0, -3 );
		$tail = rtrim( str_ends_with( $tail, '/' ) ? substr( $tail, 0, -1 ) : $tail, self::WHITESPACE );

		return '}' === substr( $tail, -1 ) ? [ $start + $open, $start + strlen( $tail ) ] : null;
	}

	/**
	 * Whether the delimiter spells a namespace (core normalizes the name).
	 *
	 * @param string $text Delimiter bytes.
	 * @return bool
	 */
	private static function namespace_given( string $text ): bool {
		$at = strpos( $text, 'wp:' );

		if ( false === $at ) {
			return false;
		}

		$name = substr( $text, $at + 3, strcspn( $text, self::WHITESPACE, $at + 3 ) );

		return str_contains( $name, '/' );
	}
}
