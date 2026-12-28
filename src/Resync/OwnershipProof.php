<?php
/**
 * The one decision whether a state record proves which parts of a translation ReSync wrote.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A record proves ownership only when its map decodes, names this language and a current hash, carries a valid seal
 * and covers every part of the document with that hash; else every present part is a person's. Loaded by a ReSync
 * run, Keep and capture only. The seal guards against partial, filtered, legacy and relinked reads, not against a
 * writer that knows the formula.
 */
final class OwnershipProof {

	/** The seal entry `[SEAL, h]`. */
	public const SEAL = 's';

	/** The writer seal's extra input: an older version reads such a map as unsealed (held). */
	private const WRITER = 'written';

	/** Block nesting parallel_origins() walks; a deeper document gets no origin. */
	private const DEPTH = 16;

	/**
	 * The proof of a state row for the live translation.
	 *
	 * @param array<string, mixed>|null $row         The state row as read (`block_map` a string, or null when missing); null for none.
	 * @param int                       $language_id The pair's language.
	 * @param array<string, mixed>      $live        title, content, excerpt, hash, post_type; optional `seg` (the content's Segmentation) and `source` (title, excerpt).
	 * @param callable                  $history     The revision with a recorded hash ({@see PersonMarks::revision()}).
	 * @phpstan-param callable(string): array{0: array{title: string, content: string, excerpt: string}|null, 1: bool, 2: bool} $history
	 * @return Proof
	 */
	public static function prove( ?array $row, int $language_id, array $live, callable $history ): Proof {
		$decoded  = null === $row ? null : PendingChangeRepository::decode_strict( $row['block_map'] ?? null );
		$recorded = null === $row ? '' : Scalar::str( $row['translation_hash'] ?? '' );
		$parts    = self::parts( $live );
		$segment  = self::segment( $live, $language_id );
		$source   = self::source( $live );
		$seg      = ( $live['seg'] ?? null ) instanceof Segmentation ? $live['seg'] : null;
		$unsealed = self::sealed( $row, $language_id, $decoded );

		if ( null === $unsealed ) {
			return self::unknown( $parts, $decoded ?? [], $segment, $source, $seg, false );
		}

		[ $entries, $written ] = $unsealed;

		$same    = $recorded === Scalar::str( $live['hash'] ?? '' );
		$doc     = $parts;
		$doc_seg = $seg;

		if ( ! $same ) {
			[ $doc, $cut, $failed ] = $history( $recorded );

			if ( $failed ) {
				return new Proof( Proof::FAILED, [], [], null, true, false, true );
			}

			if ( null === $doc ) {
				return self::unknown( $parts, $decoded ?? [], $segment, $source, $seg, $cut );
			}

			$doc_seg = null;
		}

		if ( ! self::covers( $entries, $doc, $doc_seg, $segment ) ) {
			return self::unknown( $parts, $decoded ?? [], $segment, $source, $seg, false );
		}

		$marks = $same ? PersonBlocks::carry( $entries ) : PersonMarks::judge( $parts, $entries, $doc, $segment, $source, $seg );
		$flag  = PersonBlocks::flag( $marks );

		return new Proof( Proof::PROVEN, $entries, $marks, $doc, false, $same, '1' === $flag, $written );
	}

	/**
	 * Whether a state row proves the live translation is the text a machine write recorded ({@see Proof::grants()}).
	 *
	 * @param array<string, mixed>|null $row         The state row; null for none.
	 * @param int                       $language_id The pair's language.
	 * @param array<string, mixed>      $live        {@see self::live()}.
	 * @return bool
	 */
	public static function grants( ?array $row, int $language_id, array $live ): bool {
		if ( null === $row || Scalar::str( $row['translation_hash'] ?? '' ) !== Scalar::str( $live['hash'] ?? '' ) ) {
			return false;
		}

		// Equal hashes never walk the history.
		return self::prove( $row, $language_id, $live, static fn(): array => [ null, false, true ] )->grants();
	}

	/**
	 * A state row's map with the plain seal in place of the writer seal, as stored; null when it carries none.
	 *
	 * @param array<mixed> $row The state row.
	 * @return string|null
	 */
	public static function plain_map( array $row ): ?string {
		$sealed = self::sealed( $row, Scalar::int( $row['language_id'] ?? 0 ), PendingChangeRepository::decode_strict( $row['block_map'] ?? null ) );

		return null === $sealed || ! $sealed[1] ? null : Scalar::str( wp_json_encode( self::seal( $sealed[0], Scalar::str( $row['translation_hash'] ?? '' ) ), JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * The history reader prove() takes for a translation.
	 *
	 * @param int $translation_id The translation.
	 * @return callable(string): array{0: array{title: string, content: string, excerpt: string}|null, 1: bool, 2: bool}
	 */
	public static function history( int $translation_id ): callable {
		return static fn( string $recorded ): array => PersonMarks::revision( $translation_id, $recorded, microtime( true ) + PersonMarks::SECONDS, PersonMarks::REVISIONS );
	}

	/**
	 * The live parts of a post as prove() takes them.
	 *
	 * @param \WP_Post      $post   The translation.
	 * @param \WP_Post|null $source The source; null when unknown.
	 * @return array<string, mixed>
	 */
	public static function live( \WP_Post $post, ?\WP_Post $source = null ): array {
		return [
			'title'     => $post->post_title,
			'content'   => $post->post_content,
			'excerpt'   => $post->post_excerpt,
			'hash'      => Store::content_hash( $post->post_title, $post->post_content, $post->post_excerpt ),
			'post_type' => $post->post_type,
			'source'    => null === $source ? null : [
				'title'   => $source->post_title,
				'excerpt' => $source->post_excerpt,
			],
		];
	}

	/**
	 * The marks a state row's map carries, whatever it proves (pre-lock marks that only add).
	 *
	 * @param array<string, mixed>|null $row The state row; null for none.
	 * @return list<list<string>>
	 */
	public static function carried( ?array $row ): array {
		return PersonBlocks::carry( null === $row ? [] : ( PendingChangeRepository::decode_strict( $row['block_map'] ?? null ) ?? [] ) );
	}

	/**
	 * Keep's pre-lock marks: the state's carried marks, and f1 when the held payload's map is missing or does not decode.
	 *
	 * @param array<string, mixed>|null $state   The state row; null for none.
	 * @param string                    $payload The held row's payload.
	 * @return list<list<string>>
	 */
	public static function keep_marks( ?array $state, string $payload ): array {
		$marks = self::carried( $state );
		$held  = self::held_map( $payload );

		if ( ! is_array( $held ) ) {
			$marks[] = [ PersonBlocks::FLAG, '1' ];
		}

		return PersonBlocks::carry( $marks );
	}

	/**
	 * Keep's donor: the held payload's block map, whose origins are paths in the held row's source; null when it is
	 * missing, does not decode, is no list, or the payload lacks r5's mark (older rows have origins for guessed pairs).
	 *
	 * @param string $payload The held row's payload.
	 * @return array<mixed>|null
	 */
	public static function keep_donor( string $payload ): ?array {
		$decoded = PendingChangeRepository::decode_strict( $payload );
		$held    = true === ( $decoded['proven_origins'] ?? null ) ? ( $decoded['block_map'] ?? null ) : null;

		return is_array( $held ) && self::is_list( $held ) ? $held : null;
	}

	/**
	 * Whether keys are 0..n-1 in order, as array_is_list() (Plugin Check maps that to WordPress 6.5); stops at the first
	 * other key and copies nothing.
	 *
	 * @param array<mixed> $map An array.
	 * @return bool
	 */
	private static function is_list( array $map ): bool {
		$i = 0;

		foreach ( $map as $key => $_ ) {
			if ( $key !== $i++ ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A held payload's `block_map` as decoded (null when missing or the payload does not decode).
	 *
	 * @param string $payload The held row's payload.
	 * @return mixed
	 */
	private static function held_map( string $payload ): mixed {
		return PendingChangeRepository::decode_strict( $payload )['block_map'] ?? null;
	}

	/**
	 * How many source changes a held row could not place next to a person's text, or false when its guard cannot be
	 * read: a column that does not decode, or `unplaced` missing or unequal in payload and summary on an r5+ row.
	 * A 1.0.8.0 row (neither key, no `proven_origins`) answers 0.
	 *
	 * @param string $payload The held row's payload.
	 * @param string $summary The held row's summary.
	 * @return int|false
	 */
	public static function guard( string $payload, string $summary ): int|false {
		$held = PendingChangeRepository::decode_strict( $payload );
		$says = PendingChangeRepository::decode_strict( $summary );

		return null === $held || null === $says ? false : self::guard_of( $held, $says );
	}

	/**
	 * guard() of a payload and summary already decoded (a producer's proposal before it is stored).
	 *
	 * @param array<mixed> $held The payload.
	 * @param array<mixed> $says The summary.
	 * @return int|false
	 */
	public static function guard_of( array $held, array $says ): int|false {
		if ( ! array_key_exists( 'unplaced', $held ) && ! array_key_exists( 'unplaced', $says ) ) {
			return array_key_exists( 'proven_origins', $held ) ? false : 0;
		}

		$count = $held['unplaced'] ?? null;

		return is_int( $count ) && $count >= 0 && $count === ( $says['unplaced'] ?? null ) ? $count : false;
	}

	/**
	 * Alignment anchors from a state row: the block entries of a map whose seal holds for this pair, else none. They reach
	 * the Aligner only (engine option `anchor_map`, the rebase choice) and decide no ownership.
	 *
	 * @param array<string, mixed>|null $row         The state row; null for none.
	 * @param int                       $language_id The pair's language.
	 * @return array<mixed>
	 */
	public static function anchors( ?array $row, int $language_id ): array {
		$entries = self::sealed( $row, $language_id, null === $row ? null : PendingChangeRepository::decode_strict( $row['block_map'] ?? null ) );

		return null === $entries ? [] : array_values( array_filter( $entries[0], static fn( mixed $entry ): bool => is_array( $entry ) && count( $entry ) >= 3 ) );
	}

	/**
	 * A decoded map's entries without its seal when the map is a list recorded for this language under a current hash and
	 * its one seal verifies; else null (prove()'s static gate).
	 *
	 * @param array<mixed>|null $row         The state row; null for none.
	 * @param int               $language_id The pair's language.
	 * @param array<mixed>|null $decoded     The row's map, decoded once by the caller.
	 * @return array{0: list<mixed>, 1: bool}|null The entries and whether they carry the writer seal.
	 */
	private static function sealed( ?array $row, int $language_id, ?array $decoded ): ?array {
		$recorded = null === $row ? '' : Scalar::str( $row['translation_hash'] ?? '' );

		if ( null !== $decoded && self::is_list( $decoded ) && null !== $row && Scalar::int( $row['language_id'] ?? 0 ) === $language_id && '' !== $recorded && ! StateHash::is_legacy( $recorded ) ) {
			return self::unseal( $decoded, $recorded );
		}

		return null;
	}

	/**
	 * A map with its seal for the hash of the translation it describes (one seal, last).
	 *
	 * @param array<mixed> $map    A block map.
	 * @param string       $hash   The recorded translation hash.
	 * @param bool         $writer The writer seal: only for bytes a machine write handed to the save and the row still holds.
	 * @return list<mixed>
	 */
	public static function seal( array $map, string $hash, bool $writer = false ): array {
		$entries   = array_values( array_filter( $map, static fn( mixed $entry ): bool => ! self::is_seal( $entry ) ) );
		$entries[] = [ self::SEAL, self::seal_of( $entries, $hash, $writer ) ];

		return $entries;
	}

	/**
	 * A complete map of the live translation for a recording path: person parts get marks, the others entries.
	 *
	 * @param Proof|null           $proof       The proof of the live translation; null when the machine wrote every slot.
	 * @param array<string, mixed> $live        {@see self::live()}.
	 * @param int                  $language_id The pair's language.
	 * @param array<int, string>   $written     Slots (title, content, excerpt) the machine just wrote: its own.
	 * @param array<mixed>         $extra       Marks that only add (read before the lock).
	 * @param array<string, string> $origins    Proven origins by block path ({@see self::parallel_origins()}, {@see self::carried_origins()}).
	 * @return list<list<string>>
	 */
	public static function record_map( ?Proof $proof, array $live, int $language_id, array $written = [], array $extra = [], array $origins = [] ): array {
		$parts   = self::parts( $live );
		$all     = null === $proof ? [ 'title', 'content', 'excerpt' ] : $written;
		$marks   = PersonBlocks::carry( array_merge( null === $proof ? [] : $proof->marks, $extra ) );
		$person  = [];
		$content = in_array( 'content', $all, true );
		$out     = [];
		$used    = [];

		foreach ( $marks as $mark ) {
			if ( PersonBlocks::MARK === $mark[0] ) {
				$person[ $mark[1] ] = true;
			}
		}

		$tree = BlockScanner::scan( $parts['content'] );
		$free = false;

		if ( $tree->supported ) {
			foreach ( self::blocks( $tree ) as [ $path, $hash16, $own, $parent ] ) {
				$origin = $origins[ $path ] ?? '';

				if ( ! $content && isset( $person[ $own ] ) ) {
					// A person's block with a proven origin keeps it as a marked entry (an anchor, still the person's).
					$out[]        = '' === $origin ? [ PersonBlocks::MARK, $own ] : PersonBlocks::entry( $path, $hash16, $origin, true, $parent ? $own : '' );
					$used[ $own ] = true;
				} else {
					$out[] = PersonBlocks::entry( $path, $hash16, $origin, false, $parent ? $own : '' );
				}
			}

			$free = [] !== PersonBlocks::freeform_texts( Segmenter::segment( $tree, self::segment( $live, $language_id ) ) );
		}

		foreach ( [
			PersonBlocks::PART_TITLE   => 'title',
			PersonBlocks::PART_EXCERPT => 'excerpt',
		] as $kind => $slot ) {
			$own = PersonBlocks::part_own( $kind, $parts[ $slot ] );

			if ( ! in_array( $slot, $all, true ) && isset( $person[ $own ] ) ) {
				$out[]        = [ PersonBlocks::MARK, $own ];
				$used[ $own ] = true;
			} elseif ( '' !== $parts[ $slot ] ) {
				$out[] = [ $kind, $own ];
			}

			// A slot this call wrote is the machine's: its mark is not carried below.
			if ( in_array( $slot, $all, true ) ) {
				$used[ $own ] = true;
			}
		}

		// Marks naming no live part stay (they only add); a written content drops them.
		if ( ! $content ) {
			foreach ( array_keys( $person ) as $own ) {
				if ( ! isset( $used[ $own ] ) ) {
					$out[] = [ PersonBlocks::MARK, (string) $own ];
				}
			}
		}

		if ( $free ) {
			$out[] = [ PersonBlocks::FLAG, $content ? '0' : ( PersonBlocks::flag( $marks ) ?? '1' ) ];
		}

		return $out;
	}

	/**
	 * Origins of an MT write: when the stored text's named blocks match the source's one to one in document order (name,
	 * depth, parent pair), the k-th translation block's origin is the k-th source block's path; else none.
	 *
	 * @param string $source      The source content the call read.
	 * @param string $translation The content as stored.
	 * @return array<string, string>
	 */
	public static function parallel_origins( string $source, string $translation ): array {
		$s = self::shape( BlockScanner::scan( $source ) );
		$t = self::shape( BlockScanner::scan( $translation ) );

		if ( null === $s || null === $t || count( $s ) !== count( $t ) ) {
			return [];
		}

		$out = [];

		foreach ( $t as $k => [ $path, $name, $depth, $parent ] ) {
			if ( $name !== $s[ $k ][1] || $depth !== $s[ $k ][2] || $parent !== $s[ $k ][3] ) {
				return [];
			}

			$out[ $path ] = $s[ $k ][0];
		}

		return $out;
	}

	/**
	 * Origins a donor map proves for a live content: per canon hash, the donor's entries and the live blocks with that
	 * hash pair in order when their counts are equal; a hash with unequal counts gives none.
	 *
	 * @param string       $content The live content.
	 * @param array<mixed> $donor   A block map whose origins are paths in the base being recorded.
	 * @return array<string, string>
	 */
	public static function carried_origins( string $content, array $donor ): array {
		$tree = BlockScanner::scan( $content );

		if ( ! $tree->supported ) {
			return [];
		}

		$given = [];

		foreach ( $donor as $entry ) {
			if ( is_array( $entry ) && count( $entry ) >= 3 && count( $entry ) <= 5 && is_string( $entry[0] ?? null ) && is_string( $entry[1] ?? null ) && is_string( $entry[2] ?? null ) ) {
				$given[ $entry[1] ][] = $entry[2];
			}
		}

		$live = [];

		foreach ( self::blocks( $tree ) as [ $path, $hash16 ] ) {
			$live[ $hash16 ][] = $path;
		}

		$out = [];

		foreach ( $live as $hash16 => $paths ) {
			if ( count( $paths ) !== count( $given[ $hash16 ] ?? [] ) ) {
				continue;
			}

			foreach ( $paths as $k => $path ) {
				$out[ $path ] = $given[ $hash16 ][ $k ];
			}
		}

		return $out;
	}

	/**
	 * Origins a recording of the live content writes: the donor's, else the prior state's entries when its proof is
	 * PROVEN and it names the same source (same base, same paths); else none.
	 *
	 * @param Proof|null                $proof       The proof of the live translation under the state row read under the lock.
	 * @param array<string, mixed>|null $prior       That state row; null for none.
	 * @param string                    $source_hash The hash of the source being recorded as base.
	 * @param string                    $content     The live content.
	 * @param array<mixed>|null         $donor       A map proven for that same source (Keep's held proposal); null for none.
	 * @return array<string, string>
	 */
	public static function recorded_origins( ?Proof $proof, ?array $prior, string $source_hash, string $content, ?array $donor = null ): array {
		// Prior origins only from a map that proves for this pair (seal = consistency, not authenticity).
		if ( null === $donor && null !== $proof && Proof::PROVEN === $proof->status && null !== $prior && '' !== $source_hash && Scalar::str( $prior['source_hash'] ?? '' ) === $source_hash ) {
			$donor = array_values( array_filter( $proof->map, static fn( mixed $entry ): bool => is_array( $entry ) && count( $entry ) >= 3 ) );
		}

		return null === $donor ? [] : self::carried_origins( $content, $donor );
	}

	/**
	 * A proposal's map with each entry's hashes taken from the text a save stored, when its block paths match in order
	 * (kses or a save filter changed bytes); else the map as given (the next read is unknown: one hold).
	 *
	 * @param array<mixed> $map     The proposal's block map.
	 * @param string       $title   The stored title.
	 * @param string       $content The stored content.
	 * @param string       $excerpt The stored excerpt.
	 * @return array<mixed>
	 */
	public static function restamp( array $map, string $title, string $content, string $excerpt ): array {
		$tree = BlockScanner::scan( $content );

		if ( ! $tree->supported ) {
			return $map;
		}

		$blocks = self::blocks( $tree );
		$at     = [];

		foreach ( $map as $i => $entry ) {
			if ( is_array( $entry ) && count( $entry ) >= 3 ) {
				$at[] = $i;
			}
		}

		if ( count( $at ) !== count( $blocks ) ) {
			return $map;
		}

		foreach ( $at as $n => $i ) {
			if ( ! is_array( $map[ $i ] ) || ( $map[ $i ][0] ?? null ) !== $blocks[ $n ][0] ) {
				return $map;
			}
		}

		foreach ( $at as $n => $i ) {
			$entry    = (array) $map[ $i ];
			$entry[1] = $blocks[ $n ][1];

			if ( isset( $entry[4] ) ) {
				$entry[4] = $blocks[ $n ][2];
			}

			$map[ $i ] = $entry;
		}

		foreach ( $map as $i => $entry ) {
			if ( is_array( $entry ) && 2 === count( $entry ) && in_array( $entry[0] ?? null, [ PersonBlocks::PART_TITLE, PersonBlocks::PART_EXCERPT ], true ) ) {
				$map[ $i ] = [ $entry[0], PersonBlocks::part_own( (string) $entry[0], PersonBlocks::PART_TITLE === $entry[0] ? $title : $excerpt ) ];
			}
		}

		return $map;
	}

	/**
	 * The UNKNOWN proof: every present part a person's, plus any decodable map's marks.
	 *
	 * @param array{title: string, content: string, excerpt: string}      $parts   The live parts.
	 * @param array<mixed>                                                $map     The decoded map, [] when none.
	 * @param array<string, mixed>                                        $segment Segmenter options.
	 * @param array{title: string, content: string, excerpt: string}|null $source The source; null when unknown.
	 * @param Segmentation|null                                           $seg     The live content's segmentation, when at hand.
	 * @param bool                                                        $unread  Whether a cut walk left it unknown.
	 * @return Proof
	 */
	private static function unknown( array $parts, array $map, array $segment, ?array $source, ?Segmentation $seg, bool $unread ): Proof {
		// Only the map's marks: its hashes prove nothing here.
		return new Proof( Proof::UNKNOWN, [], PersonMarks::judge( $parts, PersonBlocks::carry( $map ), null, $segment, $source, $seg ), null, $unread, false, true );
	}

	/**
	 * A decoded map's entries without its seal; null without exactly one seal that verifies (a map written before r4
	 * has none: it proves nothing, A's Q1).
	 *
	 * @param array<mixed> $decoded  The decoded map.
	 * @param string       $recorded The recorded translation hash.
	 * @return array{0: list<mixed>, 1: bool}|null The entries and whether they carry the writer seal.
	 */
	private static function unseal( array $decoded, string $recorded ): ?array {
		$seals   = [];
		$entries = [];

		foreach ( $decoded as $entry ) {
			if ( self::is_seal( $entry ) ) {
				$seals[] = $entry[1] ?? null;
			} else {
				$entries[] = $entry;
			}
		}

		if ( 1 !== count( $seals ) || ! is_string( $seals[0] ) ) {
			return null;
		}

		$written = hash_equals( self::seal_of( $entries, $recorded, true ), $seals[0] );

		return $written || hash_equals( self::seal_of( $entries, $recorded ), $seals[0] ) ? [ $entries, $written ] : null;
	}

	/**
	 * Whether every part of a document is covered: each named block by an entry at its path with its hash or a mark of
	 * its own part, a non-empty title and excerpt by a part entry or a mark, text outside blocks by a FLAG.
	 *
	 * @param array<mixed>                                           $entries The map's entries.
	 * @param array{title: string, content: string, excerpt: string} $doc     The document.
	 * @param Segmentation|null                                      $seg     Its content's segmentation, when at hand.
	 * @param array<string, mixed>                                   $segment Segmenter options.
	 * @return bool
	 */
	private static function covers( array $entries, array $doc, ?Segmentation $seg, array $segment ): bool {
		$tree = null === $seg ? BlockScanner::scan( $doc['content'] ) : $seg->tree;

		if ( ! $tree->supported ) {
			return false;
		}

		$at     = [];
		$parts  = [];
		$marked = [];

		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && count( $entry ) >= 3 && is_string( $entry[0] ?? null ) && is_string( $entry[1] ?? null ) ) {
				$at[ $entry[0] ] = $entry[1];
			} elseif ( is_array( $entry ) && 2 === count( $entry ) && is_string( $entry[0] ?? null ) && is_string( $entry[1] ?? null ) ) {
				$parts[ $entry[0] . "\0" . $entry[1] ] = true;
			}
		}

		foreach ( PersonBlocks::carry( $entries ) as $mark ) {
			$marked[ $mark[1] ] = PersonBlocks::MARK === $mark[0];
		}

		foreach ( self::blocks( $tree ) as [ $path, $hash16, $own ] ) {
			if ( ( $at[ $path ] ?? null ) !== $hash16 && empty( $marked[ $own ] ) ) {
				return false;
			}
		}

		foreach ( [
			PersonBlocks::PART_TITLE   => 'title',
			PersonBlocks::PART_EXCERPT => 'excerpt',
		] as $kind => $slot ) {
			$own = PersonBlocks::part_own( $kind, $doc[ $slot ] );

			if ( '' !== $doc[ $slot ] && ! isset( $parts[ $kind . "\0" . $own ] ) && empty( $marked[ $own ] ) ) {
				return false;
			}
		}

		return null !== PersonBlocks::flag( $entries ) || [] === PersonBlocks::freeform_texts( $seg ?? Segmenter::segment( $tree, $segment ) );
	}

	/**
	 * A tree's named blocks in document order: path key, canon hash prefix, own part, whether it has children.
	 *
	 * @param BlockTree $tree A scanned tree.
	 * @return list<array{string, string, string, bool}>
	 */
	private static function blocks( BlockTree $tree ): array {
		$canons = [];
		$out    = [];

		foreach ( $tree->nodes as $node ) {
			self::canon( $node, $tree, $canons );
		}

		$walk = static function ( BlockNode $node ) use ( &$walk, &$out, $tree, $canons ): void {
			if ( null !== $node->name ) {
				$out[] = [ Segmentation::path_key( $node ), substr( $canons[ spl_object_id( $node ) ], 0, 16 ), PersonBlocks::own( $node, $tree ), [] !== $node->children ];
			}

			foreach ( $node->children as $child ) {
				$walk( $child );
			}
		};

		foreach ( $tree->nodes as $node ) {
			$walk( $node );
		}

		return $out;
	}

	/**
	 * A tree's named blocks in document order: path key, name, depth, index of the nearest named ancestor (-1 at the
	 * top); null when not supported or deeper than DEPTH.
	 *
	 * @param BlockTree $tree A scanned tree.
	 * @return list<array{string, string, int, int}>|null
	 */
	private static function shape( BlockTree $tree ): ?array {
		if ( ! $tree->supported ) {
			return null;
		}

		$out   = [];
		$stack = [];

		foreach ( array_reverse( $tree->nodes ) as $node ) {
			$stack[] = [ $node, 0, -1 ];
		}

		while ( [] !== $stack ) {
			[ $node, $depth, $parent ] = array_pop( $stack );

			if ( $depth > self::DEPTH ) {
				return null;
			}

			$at = $parent;

			if ( null !== $node->name ) {
				$at    = count( $out );
				$out[] = [ Segmentation::path_key( $node ), (string) $node->name, $depth, $parent ];
			}

			foreach ( array_reverse( $node->children ) as $child ) {
				$stack[] = [ $child, null === $node->name ? $depth : $depth + 1, $at ];
			}
		}

		return $out;
	}

	/**
	 * The canon of a node and its descendants, children first (as the engine's block map).
	 *
	 * @param BlockNode          $node   Node.
	 * @param BlockTree          $tree   Its tree.
	 * @param array<int, string> $canons Canon per node id, added to.
	 * @return string
	 */
	private static function canon( BlockNode $node, BlockTree $tree, array &$canons ): string {
		$children = [];

		foreach ( $node->children as $child ) {
			$children[] = self::canon( $child, $tree, $canons );
		}

		$canons[ spl_object_id( $node ) ] = Keys::canon_of( $node, $tree, $children );

		return $canons[ spl_object_id( $node ) ];
	}

	/**
	 * The seal of a map's entries for a translation hash.
	 *
	 * @param list<mixed> $entries The entries, seal removed, in order.
	 * @param string      $hash    The recorded translation hash.
	 * @param bool        $writer  The writer seal ({@see self::seal()}).
	 * @return string
	 */
	private static function seal_of( array $entries, string $hash, bool $writer = false ): string {
		// Plain json_encode: the canonical form must not depend on a filter.
		$json = (string) json_encode( $entries, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		return substr( $writer ? StateHash::plain( $hash, $json, self::WRITER ) : StateHash::plain( $hash, $json ), 0, 16 );
	}

	/**
	 * Whether a map entry is a seal.
	 *
	 * @param mixed $entry Entry.
	 * @return bool
	 * @phpstan-assert-if-true array<mixed> $entry
	 */
	private static function is_seal( mixed $entry ): bool {
		return is_array( $entry ) && 2 === count( $entry ) && self::SEAL === ( $entry[0] ?? null );
	}

	/**
	 * The title, content and excerpt of a live array.
	 *
	 * @param array<string, mixed> $live {@see self::live()}.
	 * @return array{title: string, content: string, excerpt: string}
	 */
	private static function parts( array $live ): array {
		return [
			'title'   => Scalar::str( $live['title'] ?? '' ),
			'content' => Scalar::str( $live['content'] ?? '' ),
			'excerpt' => Scalar::str( $live['excerpt'] ?? '' ),
		];
	}

	/**
	 * The source's title and excerpt as judge() takes them; null when unknown.
	 *
	 * @param array<string, mixed> $live {@see self::live()}.
	 * @return array{title: string, content: string, excerpt: string}|null
	 */
	private static function source( array $live ): ?array {
		$source = $live['source'] ?? null;

		return is_array( $source ) ? [
			'title'   => Scalar::str( $source['title'] ?? '' ),
			'content' => '',
			'excerpt' => Scalar::str( $source['excerpt'] ?? '' ),
		] : null;
	}

	/**
	 * Segmenter options for a live translation (the run's).
	 *
	 * @param array<string, mixed> $live        {@see self::live()}.
	 * @param int                  $language_id The pair's language.
	 * @return array<string, mixed>
	 */
	private static function segment( array $live, int $language_id ): array {
		return [
			'post_type'                      => Scalar::str( $live['post_type'] ?? 'post' ),
			Segmenter::OPTION_PATTERN_MARKED => PatternMarks::resolver( $language_id ),
		];
	}
}
