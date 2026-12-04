<?php
/**
 * Read-only rules of the template reference records written before format 2.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

use PerfLocale\Util\BlockGrammar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Position-based (v1) FALLBACK_META and REWRITTEN_META, read with the rules they were written for. Never written.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-import-type Token from BlockGrammar
 * @phpstan-type Identity array{sum: string, fp: array<int, string>, grammar?: mixed}
 * @phpstan-type Box array{at: list<int>, blocks: Identity|null}
 * @phpstan-type Rewritten array<string, array<int, array{0: int, 1: int}>>
 */
final class RefLegacy {

	/**
	 * A v1 FALLBACK_META read as before 1.0.8.1, except that a present grammar tag is kept as stored.
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $stored Stored value (no 'v' key).
	 * @return array{source: int, containers: array<int, Box>}
	 */
	public static function fallback_v1( array $stored ): array {
		$out = [
			'source'     => is_numeric( $stored['source'] ?? null ) ? (int) $stored['source'] : 0,
			'containers' => [],
		];

		$blocks = $stored['blocks'] ?? null;

		foreach ( is_array( $stored['containers'] ?? null ) ? $stored['containers'] : [] as $container => $at ) {
			if ( is_int( $container ) && $container > 0 && is_array( $at ) ) {
				// Stored blocks that are null or no list, or a null identity, are malformed: never the no-identity path.
				$present = array_key_exists( 'blocks', $stored ) && ( ! is_array( $blocks ) || array_key_exists( $container, $blocks ) );

				$out['containers'][ $container ] = [
					'at'     => array_values( array_map( 'intval', array_filter( $at, 'is_numeric' ) ) ),
					'blocks' => $present ? self::identity_v1( is_array( $blocks ) ? $blocks[ $container ] : null ) : null,
				];
			}
		}

		return $out;
	}

	/**
	 * A stored v1 identity. One malformed (null included) matches nothing (sum '', no fp), so it never falls back to
	 * positions; its grammar tag is kept.
	 *
	 * @param mixed $identity Stored identity.
	 * @return Identity
	 */
	private static function identity_v1( mixed $identity ): array {
		$out = self::identity( $identity, false ) ?? [
			'sum' => '',
			'fp'  => [],
		];

		if ( is_array( $identity ) && array_key_exists( 'grammar', $identity ) ) {
			$out['grammar'] = $identity['grammar'];
		}

		return $out;
	}

	/**
	 * A v1 container identity; null when it is not one. Strict: a format-2 copy holds no other key.
	 *
	 * @since 1.0.8.1
	 * @param mixed $identity Stored identity.
	 * @param bool  $strict   Refuse keys other than sum, fp and grammar.
	 * @return Identity|null
	 */
	public static function identity( mixed $identity, bool $strict ): ?array {
		if ( ! is_array( $identity ) || ! is_string( $identity['sum'] ?? null ) || ! is_array( $identity['fp'] ?? null ) ) {
			return null;
		}

		if ( $strict && [] !== array_diff( array_keys( $identity ), [ 'sum', 'fp', 'grammar' ] ) ) {
			return null;
		}

		$fp = [];

		foreach ( $identity['fp'] as $occurrence => $value ) {
			if ( is_int( $occurrence ) && is_string( $value ) ) {
				$fp[ $occurrence ] = $value;
			} elseif ( $strict ) {
				return null;
			}
		}

		$out = [
			'sum' => $identity['sum'],
			'fp'  => $fp,
		];

		if ( array_key_exists( 'grammar', $identity ) ) {
			$out['grammar'] = $identity['grammar'];
		}

		return $out;
	}

	/**
	 * A v1 REWRITTEN_META read as before 1.0.8.1: block name => ( occurrence => [ source, written ] ).
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $stored Stored value (no 'v' key).
	 * @return Rewritten
	 */
	public static function rewritten_v1( array $stored ): array {
		$out = [];

		foreach ( RefPlan::BLOCKS as $block ) {
			$entries = is_array( $stored[ $block ] ?? null ) ? $stored[ $block ] : [];

			foreach ( $entries as $occurrence => $entry ) {
				if ( is_int( $occurrence ) && $occurrence >= 0 && is_array( $entry ) && is_numeric( $entry[0] ?? null ) && is_numeric( $entry[1] ?? null ) ) {
					$out[ $block ][ $occurrence ] = [ (int) $entry[0], (int) $entry[1] ];
				}
			}
		}

		return $out;
	}

	/**
	 * The occurrences a restore may point at the translation again, or why that cannot be decided: 'grammar' (the
	 * recorded grammar cannot read the content here) or 'record' (a grammar tag this version does not know).
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $box     The container's v1 record.
	 * @param int                  $source  The record's source.
	 * @param string               $content Content now.
	 * @param array<int, mixed>    $tokens  BlockGrammar::tokens( $content ).
	 * @param string               $block   Block name without namespace.
	 * @return array<int, true>|string
	 * @phpstan-param Box $box
	 * @phpstan-param list<Token> $tokens
	 */
	public static function restore_allowed( array $box, int $source, string $content, array $tokens, string $block ): array|string {
		$at       = $box['at'];
		$identity = $box['blocks'];

		if ( null !== $identity && array_key_exists( 'grammar', $identity ) && ! in_array( $identity['grammar'], [ BlockGrammar::MODE_PROCESSOR, BlockGrammar::MODE_REGEX ], true ) ) {
			return 'record';
		}

		$now = self::occurrences( $tokens, $block );

		// Occurrences count as the grammar that wrote the record did (none named: before 1.0.8.1).
		$written = is_string( $identity['grammar'] ?? null ) ? $identity['grammar'] : BlockGrammar::MODE_LEGACY;

		if ( $written !== self::grammar() ) {
			$recorded = self::recorded_occurrences( $content, $block, $written );

			if ( null === $recorded ) {
				return 'grammar';
			}

			if ( $recorded !== $now ) {
				return [];
			}
		}

		// No identity: by position, only while exactly the recorded blocks name the source.
		if ( null === $identity ) {
			$naming = array_keys( $now, $source, true );
			$want   = array_values( array_unique( $at ) );
			sort( $want );

			return $want === $naming ? array_fill_keys( $want, true ) : [];
		}

		$sum = self::masked_sum( $content, $tokens );
		$fps = self::fingerprints( $tokens, $block );

		if ( null === $sum || null === $fps ) {
			return 'grammar';
		}

		if ( $identity['sum'] === $sum ) {
			return array_fill_keys( $at, true );
		}

		$allowed = [];

		foreach ( $at as $occurrence ) {
			$fp    = $identity['fp'][ $occurrence ] ?? '';
			$found = '' === $fp ? [] : array_keys( $fps, $fp, true );

			if ( 1 === count( $found ) ) {
				$allowed[ $found[0] ] = true;
			}
		}

		return $allowed;
	}

	/**
	 * The forward filter of a v1 REWRITTEN_META: skips an occurrence its user switched back, and one without an entry
	 * naming a source another occurrence was switched back to.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed>           $record The record.
	 * @param array<string, array<int, int>> $names  Block name => ( occurrence => id named ).
	 * @return \Closure(string, int, int): bool
	 * @phpstan-param Rewritten $record
	 */
	public static function not_switched_back( array $record, array $names ): \Closure {
		$back = [];

		foreach ( RefPlan::BLOCKS as $block ) {
			$named            = $names[ $block ] ?? [];
			$record[ $block ] = self::matched( $record[ $block ] ?? [], $named );

			foreach ( $record[ $block ] as $occurrence => $entry ) {
				if ( self::switched_back( $record, $block, $occurrence, $named[ $occurrence ] ?? 0 ) ) {
					$back[ $block ][ $entry[0] ] = true;
				}
			}
		}

		return static fn( string $block, int $occurrence, int $ref ): bool => isset( $record[ $block ][ $occurrence ] )
			? ! self::switched_back( $record, $block, $occurrence, $ref )
			: ! isset( $back[ $block ][ $ref ] );
	}

	/**
	 * The entries of one block name matched to the content, since blocks added or removed before an occurrence shift it.
	 *
	 * @since 1.0.8.1
	 * @param array<int, array{0: int, 1: int}> $entries Occurrence => [ source, written ].
	 * @param array<int, int>                   $names   Occurrence => the id it names.
	 * @return array<int, array{0: int, 1: int}>
	 */
	public static function matched( array $entries, array $names ): array {
		$kept  = [];
		$moved = [];

		foreach ( $entries as $occurrence => $entry ) {
			$named = $names[ $occurrence ] ?? 0;

			if ( $named === $entry[0] || $named === $entry[1] ) {
				$kept[ $occurrence ] = $entry;
			} else {
				$moved[] = $entry;
			}
		}

		foreach ( $moved as $entry ) {
			foreach ( $names as $occurrence => $named ) {
				if ( ! isset( $kept[ $occurrence ] ) && ( $named === $entry[0] || $named === $entry[1] ) ) {
					$kept[ $occurrence ] = $entry;
					break;
				}
			}
		}

		// A block switched back while another was added naming the written id: the entry moves to the one naming the source.
		foreach ( $kept as $occurrence => $entry ) {
			if ( $entry[0] === $entry[1] || ( $names[ $occurrence ] ?? 0 ) !== $entry[1] ) {
				continue;
			}

			foreach ( $names as $other => $named ) {
				if ( $named === $entry[0] && ! isset( $kept[ $other ] ) ) {
					unset( $kept[ $occurrence ] );
					$kept[ $other ] = $entry;
					break;
				}
			}
		}

		ksort( $kept );

		return $kept;
	}

	/**
	 * Whether an occurrence names $source while its entry says another id was written there.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $record     The record, matched.
	 * @param string               $block      Block name without namespace.
	 * @param int                  $occurrence Occurrence.
	 * @param int                  $source     Id it names.
	 * @return bool
	 * @phpstan-param Rewritten $record
	 */
	public static function switched_back( array $record, string $block, int $occurrence, int $source ): bool {
		$entry = $record[ $block ][ $occurrence ] ?? null;

		return null !== $entry && $entry[0] === $source && $entry[1] !== $source;
	}

	/**
	 * The id each ref delimiter of one block name names, in order: occurrence => id.
	 *
	 * @since 1.0.8.1
	 * @param array<int, mixed> $tokens Tokens.
	 * @param string            $block  Block name without namespace.
	 * @return list<int>
	 * @phpstan-param list<Token> $tokens
	 */
	public static function occurrences( array $tokens, string $block ): array {
		$refs = [];

		foreach ( $tokens as $token ) {
			$ref = $token['consumed'] ? RefPlan::token_ref( $token, $block ) : 0;

			if ( $ref > 0 ) {
				$refs[] = $ref;
			}
		}

		return $refs;
	}

	/**
	 * Occurrences as a record's grammar counted them (legacy: every delimiter its regex read); null when that grammar
	 * cannot read the markup here (its classes are not loaded, or the regex failed).
	 *
	 * @since 1.0.8.1
	 * @param string $content Block markup.
	 * @param string $block   Block name without namespace.
	 * @param string $grammar A BlockGrammar mode.
	 * @return list<int>|null
	 */
	public static function recorded_occurrences( string $content, string $block, string $grammar ): ?array {
		if ( BlockGrammar::MODE_PROCESSOR === $grammar && ! ( class_exists( '\WP_Block_Processor', false ) && class_exists( '\WP_HTML_Span', false ) ) ) {
			return null;
		}

		$tokens = str_contains( $content, '"ref"' ) ? BlockGrammar::tokens( $content, $grammar ) : [];

		if ( null === $tokens ) {
			return null;
		}

		$refs = [];

		foreach ( $tokens as $token ) {
			$ref = BlockGrammar::MODE_LEGACY === $grammar || $token['consumed'] ? RefPlan::token_ref( $token, $block ) : 0;

			if ( $ref > 0 ) {
				$refs[] = $ref;
			}
		}

		return $refs;
	}

	/**
	 * Markup's md5 with the ref number of every consumed menu and pattern delimiter masked; null on a regex failure.
	 *
	 * @since 1.0.8.1
	 * @param string            $content Block markup.
	 * @param array<int, mixed> $tokens  BlockGrammar::tokens( $content ).
	 * @return string|null
	 * @phpstan-param list<Token> $tokens
	 */
	public static function masked_sum( string $content, array $tokens ): ?string {
		$out    = '';
		$offset = 0;

		foreach ( $tokens as $token ) {
			if ( ! $token['consumed'] ) {
				continue;
			}

			$text = substr( $content, $token['start'], $token['end'] - $token['start'] );

			foreach ( RefPlan::BLOCKS as $block ) {
				if ( RefPlan::token_ref( $token, $block ) > 0 ) {
					$text = preg_replace( '/("ref"\s*:\s*)"?[0-9]+"?/', '${1}0', $text );

					if ( null === $text ) {
						return null;
					}

					break;
				}
			}

			$out   .= substr( $content, $offset, $token['start'] - $offset ) . $text;
			$offset = $token['end'];
		}

		return md5( $out . substr( $content, $offset ) );
	}

	/**
	 * Per occurrence of one block name, the md5 of its attributes; null when they do not encode.
	 *
	 * @since 1.0.8.1
	 * @param array<int, mixed> $tokens Tokens.
	 * @param string            $block  Block name without namespace.
	 * @return list<string>|null
	 * @phpstan-param list<Token> $tokens
	 */
	public static function fingerprints( array $tokens, string $block ): ?array {
		$out = [];

		foreach ( $tokens as $token ) {
			if ( $token['consumed'] && RefPlan::token_ref( $token, $block ) > 0 ) {
				$json = wp_json_encode( $token['attrs'] );

				if ( ! is_string( $json ) ) {
					return null;
				}

				$out[] = md5( $json );
			}
		}

		return $out;
	}

	/**
	 * The grammar the readers use now: the loaded core's, the regex one while that is unknown.
	 *
	 * @since 1.0.8.1
	 * @return string
	 */
	public static function grammar(): string {
		return BlockGrammar::MODE_PROCESSOR === BlockGrammar::mode() ? BlockGrammar::MODE_PROCESSOR : BlockGrammar::MODE_REGEX;
	}
}
