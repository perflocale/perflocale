<?php
/**
 * The rewrite of one template's menu and pattern references, planned from its bytes.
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
 * Pure: bytes, intent and records in; new bytes and records out. Tokenises once and derives what it may rewrite from
 * those same tokens, so every compare-and-set attempt plans again on the bytes it read.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-import-type Token from BlockGrammar
 * @phpstan-import-type Entry from RefRecord
 * @phpstan-import-type Box from RefRecord
 * @phpstan-import-type Rewritten from RefRecord
 * @phpstan-type Pair array{block: string, from: int, to: int, src: int}
 * @phpstan-type View array{block: string, ref: int, occ: int, slot: array{int, int}|null, fp: string|null}
 * @phpstan-type Plan array{outcome: string, bytes: string, cause: string, references: int, entries: list<Entry>, rewritten: array<string, mixed>|null, fallback: array<string, mixed>|null}
 */
final class RefPlan {

	/** Outcomes. */
	public const CHANGED     = 'changed';
	public const NOTHING     = 'nothing';
	public const UNDECIDABLE = 'undecidable';

	/** Core blocks that reference a post by `ref`, without namespace. */
	public const BLOCKS = [ 'navigation', 'block' ];

	/** Intent kinds. */
	private const KINDS = [ 'forward', 'back', 'left', 'restore' ];

	/** Most REWRITTEN_META entries kept (100 per block name, as before). */
	private const RECORD_LIMIT = 200;

	/**
	 * Plan one container's rewrite.
	 *
	 * @since 1.0.8.1
	 * @param string       $bytes  Container content as read.
	 * @param array<mixed> $intent {kind, container, pairs: list of {block, from, to, src?}}.
	 * @param array<mixed> $record {rewritten?: its REWRITTEN_META, fallback?: the translation's FALLBACK_META}.
	 * @return Plan
	 */
	public static function make( string $bytes, array $intent, array $record ): array {
		$kind      = is_string( $intent['kind'] ?? null ) ? $intent['kind'] : '';
		$container = is_int( $intent['container'] ?? null ) ? $intent['container'] : 0;
		$pairs     = self::pairs( $intent['pairs'] ?? null );
		$single    = in_array( $kind, [ 'back', 'restore' ], true );

		if ( ! in_array( $kind, self::KINDS, true ) || null === $pairs || ( $single && ( 1 !== count( $pairs ) || $container <= 0 ) ) ) {
			return self::undecidable( $bytes, 'record' );
		}

		$pre      = md5( $bytes );
		$recorded = RefRecord::rewritten( $record['rewritten'] ?? null );
		$rewrite  = null === $recorded ? null : RefRecord::rewritten_now( $recorded, $pre );

		if ( null === $rewrite ) {
			return self::undecidable( $bytes, 'record' );
		}

		$box = null;

		if ( $single ) {
			$fallback = RefRecord::fallback( $record['fallback'] ?? null );
			$source   = 'back' === $kind ? $pairs[0]['to'] : $pairs[0]['from'];

			if ( null === $fallback || ( 'restore' === $kind && [] !== $fallback['containers'] && $fallback['source'] !== $source ) ) {
				return self::undecidable( $bytes, 'record' );
			}

			$box = RefRecord::box_now( $fallback['source'] === $source ? ( $fallback['containers'][ $container ] ?? null ) : null, $pre );

			if ( 'restore' === $kind && null === $box ) {
				return self::result( self::NOTHING, $bytes );
			}
		}

		// A key may spell "ref" with \u escapes: only bytes with neither form skip the grammar.
		if ( ! str_contains( $bytes, '"ref"' ) && ! str_contains( $bytes, '\\u' ) ) {
			return self::result( self::NOTHING, $bytes );
		}

		$tokens = BlockGrammar::reference_ready() ? BlockGrammar::tokens( $bytes ) : null;
		$views  = null === $tokens ? null : self::views( $bytes, $tokens );

		if ( null === $tokens || null === $views ) {
			return self::undecidable( $bytes, 'grammar' );
		}

		if ( BlockGrammar::site_parser_replaced() && true !== BlockGrammar::site_agrees( $bytes, $tokens ) ) {
			return self::undecidable( $bytes, 'parser' );
		}

		// A restore never settles a container whose block names the source in bytes it cannot rewrite.
		if ( 'restore' === $kind ) {
			foreach ( $views as $view ) {
				if ( null === $view['slot'] && $view['block'] === $pairs[0]['block'] && $view['ref'] === $pairs[0]['from'] ) {
					return self::undecidable( $bytes, 'grammar' );
				}
			}
		}

		$granted = self::granted( $kind, $pairs, $views, $rewrite, $box, $bytes, $tokens, $pre );

		if ( is_string( $granted ) ) {
			return self::undecidable( $bytes, $granted );
		}

		// Token index => the pair that rewrites it.
		$changes = [];

		foreach ( $views as $k => $view ) {
			$pair = self::pair_for( $pairs, $view );

			if ( null !== $pair && null !== $view['slot'] && isset( $granted[ $k ] ) ) {
				$changes[ $k ] = $pair;
			}
		}

		if ( [] === $changes ) {
			return self::result( self::NOTHING, $bytes );
		}

		$after = self::splice( $bytes, $views, $changes );
		$post  = md5( $after );
		$made  = [];

		foreach ( $changes as $k => $pair ) {
			$made[] = [
				'fp'  => (string) $views[ $k ]['fp'],
				'src' => $views[ $k ]['ref'],
				'to'  => $pair['to'],
			];
		}

		$fallback = null;

		if ( 'back' === $kind ) {
			$old = self::box_entries( $box, $pairs[0], $views, $bytes, $tokens );

			if ( is_string( $old ) ) {
				return self::undecidable( $bytes, $old );
			}

			$fallback = RefRecord::stage_box( $box, $pre, $post, self::unmixed( array_merge( $old, $made ), $views, $changes ) );
		}

		return [
			'outcome'    => self::CHANGED,
			'bytes'      => $after,
			'cause'      => '',
			'references' => self::references( $views, $changes ),
			'entries'    => $made,
			'rewritten'  => RefRecord::stage_rewritten( $rewrite, $pre, $post, self::rewritten_entries( $rewrite, $views, $changes ) ),
			'fallback'   => $fallback,
		];
	}

	/**
	 * The `ref` of one delimiter, or 0 when it is not an opening (or void, without the closing flag) delimiter of that
	 * core block with a numeric top-level `ref`.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $token A BlockGrammar token.
	 * @param string               $block Block name without namespace.
	 * @return int
	 * @phpstan-param Token $token
	 */
	public static function token_ref( array $token, string $block ): int {
		if ( $token['closer'] || 'core/' . $block !== $token['name'] ) {
			return 0;
		}

		$attrs = $token['attrs'];
		$ref   = is_array( $attrs ) ? ( $attrs['ref'] ?? null ) : null;

		return is_int( $ref ) || ( is_string( $ref ) && \PerfLocale\Helper::is_ascii_digits( $ref ) ) ? (int) $ref : 0;
	}

	/**
	 * Token indexes that may be rewritten, or the cause when that cannot be decided.
	 *
	 * @param string                    $kind    Intent kind.
	 * @param array<int, mixed>         $pairs   Pairs.
	 * @param array<int, mixed>         $views   Ref delimiters.
	 * @param array<string, mixed>      $rewrite REWRITTEN_META as it applies now.
	 * @param array<string, mixed>|null $box     The container's FALLBACK_META box as it applies now.
	 * @param string                    $bytes   Content.
	 * @param array<int, mixed>         $tokens  Its tokens.
	 * @param string                    $pre     Its md5.
	 * @return array<int, true>|string
	 * @phpstan-param list<Pair> $pairs
	 * @phpstan-param list<View> $views
	 * @phpstan-param Rewritten $rewrite
	 * @phpstan-param Box|null $box
	 * @phpstan-param list<Token> $tokens
	 */
	private static function granted( string $kind, array $pairs, array $views, array $rewrite, ?array $box, string $bytes, array $tokens, string $pre ): array|string {
		$all = array_fill_keys( array_keys( $views ), true );

		if ( 'forward' === $kind ) {
			if ( null !== $rewrite['legacy'] ) {
				$allow = RefLegacy::not_switched_back( $rewrite['legacy'], self::names( $views ) );

				return array_filter( $all, static fn( int $k ): bool => $allow( $views[ $k ]['block'], $views[ $k ]['occ'], $views[ $k ]['ref'] ), ARRAY_FILTER_USE_KEY );
			}

			$back = self::switched_back( $rewrite['entries'], $views );

			return array_filter( $all, static fn( int $k ): bool => ! isset( $back[ $views[ $k ]['block'] ][ $views[ $k ]['ref'] ] ), ARRAY_FILTER_USE_KEY );
		}

		if ( 'restore' !== $kind ) {
			return $all;
		}

		$pair = $pairs[0];

		if ( null === $box ) {
			return [];
		}

		if ( null !== $box['legacy'] ) {
			$at = RefLegacy::restore_allowed( $box['legacy'], $pair['from'], $bytes, $tokens, $pair['block'] );

			return is_string( $at ) ? $at : array_filter( $all, static fn( int $k ): bool => $views[ $k ]['block'] === $pair['block'] && isset( $at[ $views[ $k ]['occ'] ] ), ARRAY_FILTER_USE_KEY );
		}

		// Multiset rule: a delimiter group grants only while it holds as many delimiters as entries were recorded.
		$want = [];

		foreach ( $box['entries'] as $entry ) {
			if ( $entry['src'] === $pair['to'] && $entry['to'] === $pair['from'] ) {
				$want[ $entry['fp'] ] = ( $want[ $entry['fp'] ] ?? 0 ) + 1;
			}
		}

		$count  = [];
		$naming = [];

		foreach ( $views as $view ) {
			if ( null !== $view['fp'] ) {
				$count[ $view['fp'] ]  = ( $count[ $view['fp'] ] ?? 0 ) + 1;
				$naming[ $view['fp'] ] = ( $naming[ $view['fp'] ] ?? 0 ) + ( $view['ref'] === $pair['from'] ? 1 : 0 );
			}
		}

		// Every recorded delimiter must still name the source; content unchanged since the write: a grammar change may
		// count other delimiters, so those naming the source decide.
		$same   = $box['post'] === $pre;
		$groups = [];

		foreach ( $want as $fp => $n ) {
			if ( ( $naming[ $fp ] ?? 0 ) === $n && ( $same || ( $count[ $fp ] ?? 0 ) === $n ) ) {
				$groups[ $fp ] = true;
			}
		}

		return array_filter( $all, static fn( int $k ): bool => null !== $views[ $k ]['fp'] && isset( $groups[ $views[ $k ]['fp'] ] ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Block name => sources a user switched back to: a group with an entry naming no delimiter that holds the id written,
	 * while a delimiter of that group names the entry's source.
	 *
	 * @param array<int, mixed> $entries REWRITTEN_META entries.
	 * @param array<int, mixed> $views   Ref delimiters.
	 * @return array<string, array<int, true>>
	 * @phpstan-param list<Entry> $entries
	 * @phpstan-param list<View> $views
	 */
	private static function switched_back( array $entries, array $views ): array {
		$written = [];

		foreach ( $entries as $entry ) {
			if ( $entry['src'] !== $entry['to'] ) {
				$written[ $entry['fp'] ][ $entry['src'] ][] = $entry['to'];
			}
		}

		$back = [];

		foreach ( $written as $fp => $sources ) {
			foreach ( $sources as $src => $tos ) {
				$held   = 0;
				$naming = [];

				foreach ( $views as $view ) {
					if ( $view['fp'] === $fp ) {
						$held += in_array( $view['ref'], $tos, true ) ? 1 : 0;

						if ( $view['ref'] === $src ) {
							$naming[] = $view['block'];
						}
					}
				}

				if ( count( $tos ) > $held ) {
					foreach ( $naming as $block ) {
						$back[ $block ][ $src ] = true;
					}
				}
			}
		}

		return $back;
	}

	/**
	 * The FALLBACK_META entries a back write adds to: the box's, a v1 box converted on these bytes by its own rule.
	 *
	 * @param array<string, mixed>|null $box    Box as it applies now.
	 * @param array<string, mixed>      $pair   The back pair (from: removed translation, to: source).
	 * @param array<int, mixed>         $views  Ref delimiters.
	 * @param string                    $bytes  Content.
	 * @param array<int, mixed>         $tokens Its tokens.
	 * @return list<Entry>|string
	 * @phpstan-param Box|null $box
	 * @phpstan-param Pair $pair
	 * @phpstan-param list<View> $views
	 * @phpstan-param list<Token> $tokens
	 */
	private static function box_entries( ?array $box, array $pair, array $views, string $bytes, array $tokens ): array|string {
		if ( null === $box ) {
			return [];
		}

		// A group's earlier entries stay only while exactly as many of its delimiters name their source: else a
		// restore or a user changed it, and an editor's own source reference must never count as one written here.
		if ( null === $box['legacy'] ) {
			$naming = [];
			$held   = [];

			foreach ( $views as $view ) {
				if ( null !== $view['fp'] ) {
					$naming[ $view['fp'] ][ $view['ref'] ] = ( $naming[ $view['fp'] ][ $view['ref'] ] ?? 0 ) + 1;
				}
			}

			foreach ( $box['entries'] as $entry ) {
				$held[ $entry['fp'] ][ $entry['to'] ] = ( $held[ $entry['fp'] ][ $entry['to'] ] ?? 0 ) + 1;
			}

			return array_values( array_filter( $box['entries'], static fn( array $entry ): bool => ( $naming[ $entry['fp'] ][ $entry['to'] ] ?? 0 ) === $held[ $entry['fp'] ][ $entry['to'] ] ) );
		}

		$at = RefLegacy::restore_allowed( $box['legacy'], $pair['to'], $bytes, $tokens, $pair['block'] );

		if ( is_string( $at ) ) {
			return $at;
		}

		$out = [];

		foreach ( $views as $view ) {
			if ( $view['block'] === $pair['block'] && isset( $at[ $view['occ'] ] ) && null !== $view['fp'] ) {
				$out[] = [
					'fp'  => $view['fp'],
					'src' => $pair['from'],
					'to'  => $pair['to'],
				];
			}
		}

		return $out;
	}

	/**
	 * Box entries whose group holds, after the write, exactly as many delimiters naming their source: a group with more
	 * also holds an editor's own source reference, which a restore after an edit could take.
	 *
	 * @param array<int, mixed> $entries Entries after the write.
	 * @param array<int, mixed> $views   Ref delimiters before it.
	 * @param array<int, Pair>  $changes Token index => pair.
	 * @return list<Entry>
	 * @phpstan-param list<Entry> $entries
	 * @phpstan-param list<View> $views
	 */
	private static function unmixed( array $entries, array $views, array $changes ): array {
		$naming = [];
		$held   = [];

		foreach ( $views as $k => $view ) {
			if ( null !== $view['fp'] ) {
				$ref                           = isset( $changes[ $k ] ) ? $changes[ $k ]['to'] : $view['ref'];
				$naming[ $view['fp'] ][ $ref ] = ( $naming[ $view['fp'] ][ $ref ] ?? 0 ) + 1;
			}
		}

		foreach ( $entries as $entry ) {
			$held[ $entry['fp'] ][ $entry['to'] ] = ( $held[ $entry['fp'] ][ $entry['to'] ] ?? 0 ) + 1;
		}

		return array_values( array_filter( $entries, static fn( array $entry ): bool => ( $naming[ $entry['fp'] ][ $entry['to'] ] ?? 0 ) === $held[ $entry['fp'] ][ $entry['to'] ] ) );
	}

	/**
	 * REWRITTEN_META entries after a write: one per rewritten delimiter, then each earlier entry while an unclaimed
	 * delimiter of its group names its source or the id written (else it is dropped), in document order.
	 *
	 * @param array<string, mixed> $rewrite Record as it applies now.
	 * @param array<int, mixed>    $views   Ref delimiters.
	 * @param array<int, Pair>     $changes Token index => pair.
	 * @return list<Entry>
	 * @phpstan-param Rewritten $rewrite
	 * @phpstan-param list<View> $views
	 */
	private static function rewritten_entries( array $rewrite, array $views, array $changes ): array {
		$old = $rewrite['entries'];

		if ( null !== $rewrite['legacy'] ) {
			$old   = [];
			$names = self::names( $views );
			$at    = [];

			foreach ( $views as $view ) {
				$at[ $view['block'] ][ $view['occ'] ] = $view;
			}

			foreach ( self::BLOCKS as $block ) {
				foreach ( RefLegacy::matched( $rewrite['legacy'][ $block ] ?? [], $names[ $block ] ?? [] ) as $occurrence => $entry ) {
					$fp = $at[ $block ][ $occurrence ]['fp'] ?? null;

					if ( null !== $fp ) {
						$old[] = [
							'fp'  => $fp,
							'src' => $entry[0],
							'to'  => $entry[1],
						];
					}
				}
			}
		}

		$by = [];

		foreach ( $changes as $k => $pair ) {
			$by[ $k ] = [
				'fp'  => (string) $views[ $k ]['fp'],
				'src' => $pair['src'] > 0 ? $pair['src'] : $pair['from'],
				'to'  => $pair['to'],
			];
		}

		foreach ( $old as $entry ) {
			foreach ( $views as $k => $view ) {
				$named = isset( $changes[ $k ] ) ? $changes[ $k ]['to'] : $view['ref'];

				if ( ! isset( $by[ $k ] ) && $view['fp'] === $entry['fp'] && ( $named === $entry['src'] || $named === $entry['to'] ) ) {
					$by[ $k ] = $entry;
					break;
				}
			}
		}

		ksort( $by );

		return array_slice( array_values( $by ), 0, self::RECORD_LIMIT );
	}

	/**
	 * The consumed delimiters naming a post by `ref`, with the bytes of that number when it may be rewritten; null on a
	 * regex failure.
	 *
	 * @param string            $bytes  Content.
	 * @param array<int, mixed> $tokens Its tokens.
	 * @return list<View>|null
	 * @phpstan-param list<Token> $tokens
	 */
	private static function views( string $bytes, array $tokens ): ?array {
		$out = [];
		$occ = [];

		foreach ( $tokens as $token ) {
			if ( ! $token['consumed'] ) {
				continue;
			}

			foreach ( self::BLOCKS as $block ) {
				$ref = self::token_ref( $token, $block );

				if ( $ref <= 0 ) {
					continue;
				}

				$slot = self::slot( $bytes, $token, $ref );

				if ( false === $slot ) {
					return null;
				}

				$occ[ $block ] = ( $occ[ $block ] ?? -1 ) + 1;
				$out[]         = [
					'block' => $block,
					'ref'   => $ref,
					'occ'   => $occ[ $block ],
					'slot'  => null === $slot ? null : [ $slot[0], $slot[1] ],
					'fp'    => null === $slot ? null : $slot[2],
				];
				break;
			}
		}

		return $out;
	}

	/**
	 * Offset and length of a delimiter's top-level ref number, and the md5 of the delimiter with it masked to 0; null when
	 * it is not rewritable ("ref" twice, or the one literal is not the top-level key), false on a regex failure.
	 *
	 * @param string               $bytes Content.
	 * @param array<string, mixed> $token Delimiter.
	 * @param int                  $ref   Its token_ref().
	 * @return array{int, int, string}|false|null
	 * @phpstan-param Token $token
	 */
	private static function slot( string $bytes, array $token, int $ref ): array|false|null {
		if ( null === $token['json'] ) {
			return null;
		}

		$json = substr( $bytes, $token['json'][0], $token['json'][1] - $token['json'][0] );

		if ( 1 !== substr_count( $json, '"ref"' ) ) {
			return null;
		}

		$m     = [];
		$found = preg_match( '/"ref"\s*:\s*("?)([0-9]+)\1(?![0-9])/', $json, $m, PREG_OFFSET_CAPTURE );

		if ( false === $found ) {
			return false;
		}

		if ( 1 !== $found || (string) $ref !== $m[2][0] ) {
			return null;
		}

		// `"ref":7` never touches `"ref":70`: the digits must be the number core read.
		$length = 2 * strlen( $m[1][0] ) + strlen( $m[2][0] );
		$at     = $m[0][1] + strlen( $m[0][0] ) - $length;
		$was    = json_decode( $json, true, 512, BlockGrammar::decode_flags() );
		$now    = json_decode( substr_replace( $json, '0', $at, $length ), true, 512, BlockGrammar::decode_flags() );

		if ( ! is_array( $was ) || ! is_array( $now ) || ! array_key_exists( 'ref', $was ) ) {
			return null;
		}

		$was['ref'] = 0;

		if ( $was !== $now ) {
			return null;
		}

		$start = $token['json'][0] + $at;
		$fp    = md5( substr( $bytes, $token['start'], $start - $token['start'] ) . '0' . substr( $bytes, $start + $length, $token['end'] - $start - $length ) );

		return [ $start, $length, $fp ];
	}

	/**
	 * The bytes with each change's number replaced; every other byte kept.
	 *
	 * @param string            $bytes   Content.
	 * @param array<int, mixed> $views   Ref delimiters.
	 * @param array<int, Pair>  $changes Token index => pair.
	 * @return string
	 * @phpstan-param list<View> $views
	 */
	private static function splice( string $bytes, array $views, array $changes ): string {
		$out    = '';
		$offset = 0;

		foreach ( $views as $k => $view ) {
			if ( ! isset( $changes[ $k ] ) || null === $view['slot'] ) {
				continue;
			}

			$out   .= substr( $bytes, $offset, $view['slot'][0] - $offset ) . $changes[ $k ]['to'];
			$offset = $view['slot'][0] + $view['slot'][1];
		}

		return $out . substr( $bytes, $offset );
	}

	/**
	 * Ids no longer named after the write, per block name, summed.
	 *
	 * @param array<int, mixed> $views   Ref delimiters.
	 * @param array<int, Pair>  $changes Token index => pair.
	 * @return int
	 * @phpstan-param list<View> $views
	 */
	private static function references( array $views, array $changes ): int {
		$before = [];
		$after  = [];

		foreach ( $views as $k => $view ) {
			$before[ $view['block'] ][ $view['ref'] ] = true;
			$after[ $view['block'] ][ isset( $changes[ $k ] ) ? $changes[ $k ]['to'] : $view['ref'] ] = true;
		}

		$out = 0;

		foreach ( $before as $block => $ids ) {
			$out += count( array_diff_key( $ids, $after[ $block ] ?? [] ) );
		}

		return $out;
	}

	/**
	 * Block name => ( occurrence => id named ).
	 *
	 * @param array<int, mixed> $views Ref delimiters.
	 * @return array<string, array<int, int>>
	 * @phpstan-param list<View> $views
	 */
	private static function names( array $views ): array {
		$out = [];

		foreach ( $views as $view ) {
			$out[ $view['block'] ][ $view['occ'] ] = $view['ref'];
		}

		return $out;
	}

	/**
	 * The first pair that rewrites a delimiter.
	 *
	 * @param array<int, mixed>    $pairs Pairs.
	 * @param array<string, mixed> $view  Delimiter.
	 * @return Pair|null
	 * @phpstan-param list<Pair> $pairs
	 * @phpstan-param View $view
	 */
	private static function pair_for( array $pairs, array $view ): ?array {
		foreach ( $pairs as $pair ) {
			if ( $pair['block'] === $view['block'] && $pair['from'] === $view['ref'] ) {
				return $pair;
			}
		}

		return null;
	}

	/**
	 * The intent's pairs; null when any is not {block, from, to, src?} with distinct positive ids.
	 *
	 * @param mixed $raw Intent pairs.
	 * @return list<Pair>|null
	 */
	private static function pairs( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || [] === $raw ) {
			return null;
		}

		$out = [];

		foreach ( $raw as $pair ) {
			$block = is_array( $pair ) ? ( $pair['block'] ?? null ) : null;
			$from  = is_array( $pair ) ? ( $pair['from'] ?? null ) : null;
			$to    = is_array( $pair ) ? ( $pair['to'] ?? null ) : null;
			$src   = is_array( $pair ) ? ( $pair['src'] ?? 0 ) : 0;

			if ( ! in_array( $block, self::BLOCKS, true ) || ! is_int( $from ) || ! is_int( $to ) || ! is_int( $src ) || $from <= 0 || $to <= 0 || $from === $to || $src < 0 ) {
				return null;
			}

			$out[] = [
				'block' => $block,
				'from'  => $from,
				'to'    => $to,
				'src'   => $src,
			];
		}

		return $out;
	}

	/**
	 * An UNDECIDABLE plan: nothing written, every record kept.
	 *
	 * @param string $bytes Content.
	 * @param string $cause grammar, parser or record.
	 * @return Plan
	 */
	private static function undecidable( string $bytes, string $cause ): array {
		return self::result( self::UNDECIDABLE, $bytes, $cause );
	}

	/**
	 * A plan that writes nothing.
	 *
	 * @param string $outcome NOTHING or UNDECIDABLE.
	 * @param string $bytes   Content.
	 * @param string $cause   Cause of an UNDECIDABLE.
	 * @return Plan
	 */
	private static function result( string $outcome, string $bytes, string $cause = '' ): array {
		return [
			'outcome'    => $outcome,
			'bytes'      => $bytes,
			'cause'      => $cause,
			'references' => 0,
			'entries'    => [],
			'rewritten'  => null,
			'fallback'   => null,
		];
	}
}
