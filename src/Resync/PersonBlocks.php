<?php
/**
 * The blocks a person wrote or changed in a translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which translation blocks of a pair are a person's (not ReSync's own last output), judged by hash on the last write's
 * block map since two languages cannot be compared: marked entries, carried marks by own part, and after a person edit
 * any own part that differs from its record. Without a person edit or mark nothing runs. Text outside blocks has no
 * marks: a sticky pair ({@see self::FLAG}) counts every freeform unit the output drops (interim, holds more).
 */
final class PersonBlocks {

	/** The block map mark of an output block that keeps a person's text. */
	public const MARK = 'p';

	/** {@see self::part_own()} kinds: the title, the excerpt. */
	public const PART_TITLE   = 't';
	public const PART_EXCERPT = 'x';

	/** The sticky entry `[FLAG, '1'|'0']`: text outside blocks may hold a person's text ('1') or holds none ('0'). */
	public const FLAG = 'f';

	/**
	 * The person's translation blocks, by node id.
	 *
	 * @var array<int, true>
	 */
	private array $person;

	/**
	 * The new source's blocks by path key, built on first use.
	 *
	 * @var array<string, BlockNode>|null
	 */
	private ?array $source_blocks = null;

	/**
	 * Constructor.
	 *
	 * @param Prepared         $prepared The pair.
	 * @param array<int, true> $person   The person's translation blocks, by node id.
	 * @param bool                $sticky   Whether the pair is sticky and its translation has text outside blocks.
	 * @param array<string, true> $carried  The carried marks' own hashes.
	 */
	private function __construct( private readonly Prepared $prepared, array $person, private readonly bool $sticky = false, private readonly array $carried = [] ) {
		$this->person = $person;
	}

	/**
	 * The person's blocks of a pair.
	 *
	 * @param Prepared                 $prepared  The pair, with the block map of the last write in its options.
	 * @param bool                     $edited    Whether a person edited the translation since the last automatic write (rule 1).
	 * @param array<string, int>|null  $automatic For a translation without a block map, the own parts of the last automatic write's blocks with their counts ({@see self::owns()}); null when unknown.
	 * @param bool                     $sticky    Whether the run is sticky ({@see Proof::for_engine()}).
	 * @param array<mixed>             $marks     Carried marks this run found (a title or excerpt), read as the map's.
	 * @return self
	 * @phpstan-param list<list<string>> $marks
	 */
	public static function of( Prepared $prepared, bool $edited, ?array $automatic = null, bool $sticky = false, array $marks = [] ): self {
		$sticky  = $sticky && [] !== self::freeform_texts( $prepared->seg_t );
		$entries = [];
		$marked  = false;
		$carried = [];

		foreach ( array_merge( (array) ( $prepared->options['block_map'] ?? [] ), $marks ) as $entry ) {
			if ( self::is_carried( $entry ) ) {
				// A mark on a legacy-format anchor names no block this code can find: the blocks are judged as edited by a person
				// since the last automatic write.
				if ( StateHash::is_legacy( $entry[1], 16 ) ) {
					$edited = true;
				} else {
					$carried[ $entry[1] ] = true;
				}

				continue;
			}

			if ( ! is_array( $entry ) || count( $entry ) < 3 || ! isset( $entry[1], $entry[2] ) || ! is_string( $entry[1] ) || ! is_string( $entry[2] ) ) {
				continue;
			}

			// An entry without an origin (a recording's) is keyed by its translation path.
			$entries[ '' === $entry[2] ? "\0" . Scalar::str( $entry[0] ?? '' ) : $entry[2] ] ??= $entry;
			$marked = $marked || self::marked( $entry );
		}

		if ( ! $edited && ! $marked && [] === $carried ) {
			return new self( $prepared, [], $sticky );
		}

		$person = [];
		$tree   = $prepared->seg_t->tree;
		$known  = [] === $entries ? $automatic : null;
		$now    = null === $known ? [] : self::tally( $tree );

		foreach ( $prepared->alignment->pairs as [ $b, $t ] ) {
			if ( null === $t->name ) {
				continue;
			}

			$entry = $entries[ Segmentation::path_key( $b ) ] ?? $entries[ "\0" . Segmentation::path_key( $t ) ] ?? null;

			if ( null !== $entry && self::marked( $entry ) ) {
				$person[ spl_object_id( $t ) ] = true;
				continue;
			}

			if ( [] === $carried && ! $edited ) {
				continue;
			}

			$own = self::own( $t, $tree );

			if ( isset( $carried[ $own ] ) ) {
				$person[ spl_object_id( $t ) ] = true;
				continue;
			}

			if ( ! $edited ) {
				continue;
			}

			// A block whose own part appears more often than the write left it is a person's (equal hashes: all of them).
			if ( null !== $entry ? $own !== self::recorded_own( $entry ) : ( null === $known || ( $now[ $own ] ?? 0 ) > ( $known[ $own ] ?? 0 ) ) ) {
				$person[ spl_object_id( $t ) ] = true;
			}
		}

		return new self( $prepared, $person, $sticky, $carried );
	}

	/**
	 * The own hash of a title or excerpt as a carried mark's second item: framed with its kind and "v2"-prefixed, so it
	 * never equals a block's own part and never reads as a legacy anchor.
	 *
	 * @param string $kind PART_TITLE or PART_EXCERPT.
	 * @param string $text The text as stored.
	 * @return string
	 */
	public static function part_own( string $kind, string $text ): string {
		return substr( StateHash::stored( $kind, $text ), 0, 16 );
	}

	/**
	 * How many marked titles or excerpts the proposal replaces.
	 *
	 * @param string $title   The proposal's title.
	 * @param string $excerpt The proposal's excerpt.
	 * @return int
	 */
	public function parts_changed( string $title, string $excerpt ): int {
		$count = 0;

		foreach ( [ self::PART_TITLE => [ 'title', $title ], self::PART_EXCERPT => [ 'excerpt', $excerpt ] ] as $kind => [ $key, $now ] ) {
			$text = Scalar::str( $this->prepared->translation[ $key ] ?? '' );

			if ( $now !== $text && isset( $this->carried[ self::part_own( $kind, $text ) ] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The title and excerpt entries of an output's block map: a carried mark for one the output still holds, else a part
	 * entry `[PART_TITLE|PART_EXCERPT, own]` for a non-empty one (the machine's).
	 *
	 * @param string $title   The output's title.
	 * @param string $excerpt The output's excerpt.
	 * @return list<list<string>>
	 */
	public function part_entries( string $title, string $excerpt ): array {
		$out = [];

		foreach ( [ self::PART_TITLE => $title, self::PART_EXCERPT => $excerpt ] as $kind => $text ) {
			$own = self::part_own( $kind, $text );

			if ( isset( $this->carried[ $own ] ) ) {
				$out[] = [ self::MARK, $own ];
			} elseif ( '' !== $text ) {
				$out[] = [ $kind, $own ];
			}
		}

		return $out;
	}

	/**
	 * Whether a translation unit is a marked title or excerpt.
	 *
	 * @param Unit $unit Translation unit.
	 * @return bool
	 */
	private function marks_part( Unit $unit ): bool {
		if ( Unit::KIND_FIELD !== $unit->kind ) {
			return false;
		}

		$kind = match ( $unit->role ) {
			Keys::ROLE_TITLE   => self::PART_TITLE,
			Keys::ROLE_EXCERPT => self::PART_EXCERPT,
			default            => null,
		};

		return null !== $kind && isset( $this->carried[ self::part_own( $kind, $unit->text ) ] );
	}

	/**
	 * The own parts a block map's unmarked entries recorded (what that write left), with how often each; null for a map
	 * without entries.
	 *
	 * @param array<mixed> $block_map A block map.
	 * @return array<string, int>|null
	 */
	public static function recorded_owns( array $block_map ): ?array {
		$out   = [];
		$found = false;

		foreach ( $block_map as $entry ) {
			if ( ! is_array( $entry ) || count( $entry ) < 3 || ! is_string( $entry[1] ?? null ) ) {
				continue;
			}

			$found = true;

			if ( ! self::marked( $entry ) && '' !== self::recorded_own( $entry ) ) {
				$out[ self::recorded_own( $entry ) ] = ( $out[ self::recorded_own( $entry ) ] ?? 0 ) + 1;
			}
		}

		return $found ? $out : null;
	}

	/**
	 * The FLAG value of a block map ('1' when both appear); null when it has none.
	 *
	 * @param array<mixed> $block_map A block map.
	 * @return string|null
	 */
	public static function flag( array $block_map ): ?string {
		$out = null;

		foreach ( $block_map as $entry ) {
			if ( is_array( $entry ) && 2 === count( $entry ) && self::FLAG === ( $entry[0] ?? null ) && in_array( $entry[1] ?? null, [ '0', '1' ], true ) ) {
				$out = '1' === $entry[1] ? '1' : ( $out ?? '0' );
			}
		}

		return $out;
	}

	/**
	 * How many freeform units of a sticky pair's translation the output no longer holds, counted per text (changed,
	 * removed, or a dropped translation-only unit).
	 *
	 * @param Segmentation $output The output's segmentation.
	 * @return int
	 */
	public function sticky_changed( Segmentation $output ): int {
		return $this->sticky ? count( $this->dropped( $output ) ) : 0;
	}

	/**
	 * The FLAG entry an output's block map gets: none without text outside blocks; '1' when a sticky run's output keeps
	 * any of the translation's freeform units ({@see self::dropped()}), else '0'.
	 *
	 * @param Segmentation $output The output's segmentation.
	 * @return list<string>|null
	 */
	public function flag_entry( Segmentation $output ): ?array {
		if ( [] === self::freeform_texts( $output ) ) {
			return null;
		}

		$reused = $this->sticky && count( $this->dropped( $output ) ) < count( self::freeform_units( $this->prepared->seg_t ) );

		return [ self::FLAG, $reused ? '1' : '0' ];
	}

	/**
	 * The translation's freeform units the output no longer holds, each copy once; same text is Keys::same() on both
	 * sides (the composer may re-quote an attribute; escaped text is no tag).
	 *
	 * @param Segmentation $output The output's segmentation.
	 * @return list<Unit>
	 */
	private function dropped( Segmentation $output ): array {
		$left = [];

		foreach ( self::freeform_units( $output ) as $unit ) {
			$key          = Keys::same( $unit );
			$left[ $key ] = ( $left[ $key ] ?? 0 ) + 1;
		}

		$out = [];

		foreach ( self::freeform_units( $this->prepared->seg_t ) as $unit ) {
			$key = Keys::same( $unit );

			if ( ( $left[ $key ] ?? 0 ) > 0 ) {
				--$left[ $key ];
				continue;
			}

			$out[] = $unit;
		}

		return $out;
	}

	/**
	 * The text identities (Keys::same()) of a segmentation's units outside blocks, with how often each appears.
	 *
	 * @param Segmentation $seg A segmentation.
	 * @return array<string, int>
	 */
	public static function freeform_texts( Segmentation $seg ): array {
		$out = [];

		foreach ( self::freeform_units( $seg ) as $unit ) {
			$key         = Keys::same( $unit );
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}

		return $out;
	}

	/**
	 * A segmentation's units outside blocks that hold text, in order.
	 *
	 * @param Segmentation $seg A segmentation.
	 * @return list<Unit>
	 */
	private static function freeform_units( Segmentation $seg ): array {
		$out = [];

		foreach ( $seg->units as $unit ) {
			if ( null !== $unit->node && null === $unit->node->name && '' !== trim( $unit->text ) ) {
				$out[] = $unit;
			}
		}

		return $out;
	}

	/**
	 * The own parts of a document's named blocks with how often each appears: what an automatic write without a block
	 * map wrote.
	 *
	 * @param string $content A post content.
	 * @return array<string, int>|null Null for a document the scanner does not support.
	 */
	public static function owns( string $content ): ?array {
		$tree = BlockScanner::scan( $content );

		return $tree->supported ? self::tally( $tree ) : null;
	}

	/**
	 * A tree's named blocks' own parts with how often each appears.
	 *
	 * @param BlockTree $tree A scanned tree.
	 * @return array<string, int>
	 */
	public static function tally( BlockTree $tree ): array {
		$out   = [];
		$stack = $tree->nodes;

		while ( [] !== $stack ) {
			$node = array_pop( $stack );

			if ( null !== $node->name ) {
				$own         = self::own( $node, $tree );
				$out[ $own ] = ( $out[ $own ] ?? 0 ) + 1;
			}

			foreach ( $node->children as $child ) {
				$stack[] = $child;
			}
		}

		return $out;
	}

	/**
	 * The marks of a block map as carried marks (`[MARK, own]`, each own part once) for a state whose map is dropped or
	 * unusable: a marked entry carries its recorded own part, a carried mark itself, the FLAG entry itself ('1' wins).
	 *
	 * @param array<mixed> $block_map A block map.
	 * @return list<list<string>>
	 */
	public static function carry( array $block_map ): array {
		$out = [];

		foreach ( $block_map as $entry ) {
			if ( self::is_carried( $entry ) ) {
				$out[ $entry[1] ] = true;
			} elseif ( is_array( $entry ) && count( $entry ) >= 3 && self::marked( $entry ) ) {
				$own = self::recorded_own( $entry );

				if ( '' !== $own ) {
					$out[ $own ] = true;
				}
			}
		}

		$list = [];

		foreach ( array_keys( $out ) as $own ) {
			$list[] = [ self::MARK, (string) $own ];
		}

		$flag = self::flag( $block_map );

		if ( null !== $flag ) {
			$list[] = [ self::FLAG, $flag ];
		}

		return $list;
	}

	/**
	 * The first 16 hex characters of a block's own canon (children counted, not read); for a childless block, its map hash.
	 *
	 * @param BlockNode $node Block.
	 * @param BlockTree $tree Its tree.
	 * @return string
	 */
	public static function own( BlockNode $node, BlockTree $tree ): string {
		return substr( Keys::canon_of( $node, $tree, [] ), 0, 16 );
	}

	/**
	 * A block map entry: `[t_path, hash16, b_path]`, plus the mark for one keeping a person's text; a block with children
	 * appends the mark or '' and its own part's hash ({@see self::own()}).
	 *
	 * @param string $path   Output block path key.
	 * @param string $hash16 Its canon hash prefix.
	 * @param string $origin The source block path key.
	 * @param bool   $person Whether it keeps a person's text.
	 * @param string $own    Its own part's hash; '' for a block without children.
	 * @return list<string>
	 */
	public static function entry( string $path, string $hash16, string $origin, bool $person, string $own ): array {
		if ( '' !== $own ) {
			return [ $path, $hash16, $origin, $person ? self::MARK : '', $own ];
		}

		return $person ? [ $path, $hash16, $origin, self::MARK ] : [ $path, $hash16, $origin ];
	}

	/**
	 * Source block path keys whose base partner the Aligner paired by a guess (`ambiguous` on the base block or on its
	 * translation partner).
	 *
	 * @return array<string, true>
	 */
	public function guessed(): array {
		$out = [];

		foreach ( $this->prepared->alignment->pairs as [ $b, $t ] ) {
			$n = $this->flagged( $b, $t ) ? $this->prepared->matching->source_of( $b ) : null;

			if ( null !== $n ) {
				$out[ Segmentation::path_key( $n ) ] = true;
			}
		}

		return $out;
	}

	/**
	 * Whether the Aligner paired two blocks by a guess (`ambiguous` on either side).
	 *
	 * @param BlockNode|null $b Base block; null when unknown.
	 * @param BlockNode      $t Translation block.
	 * @return bool
	 */
	private function flagged( ?BlockNode $b, BlockNode $t ): bool {
		$alignment = $this->prepared->alignment;

		return in_array( Aligner::FLAG_AMBIGUOUS, array_merge( null === $b ? [] : $alignment->base_flags[ Segmentation::path_key( $b ) ] ?? [], $alignment->translation_flags[ Segmentation::path_key( $t ) ] ?? [] ), true );
	}

	/**
	 * Whether an output block's text comes from a translation block paired by a guess or by position: a unit of its
	 * source block reused or near-matched from one; for a block without units, a container on such a pair (an anchor on
	 * it would prove its children's placement) or that partner's own part unchanged.
	 *
	 * @param string $origin The output block's source block path key.
	 * @param string $own    The output block's own part's hash (its map hash for a childless block).
	 * @return bool
	 */
	public function from_guess( string $origin, string $own ): bool {
		$n = $this->source_block( $origin );

		if ( null === $n ) {
			return false;
		}

		$units = $this->prepared->seg_n->units_of( $n );

		if ( [] === $units ) {
			$b = $this->prepared->matching->base_of( $n );
			$t = null === $b ? null : $this->prepared->alignment->translation_of( $b );

			return null !== $t && $this->guess( $b, $t ) && ( [] !== $n->children || self::own( $t, $this->prepared->seg_t->tree ) === $own );
		}

		foreach ( $units as $unit ) {
			$match = $this->prepared->matching->match_of( $unit );
			$t     = null !== $match && ( Matcher::STATUS_REUSED === $match->status || Matcher::STATUS_FUZZY === $match->status ) ? $match->translation?->node : null;

			if ( null !== $t && null !== $t->name && $this->guess( $this->prepared->alignment->base_of( $t ), $t ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a person's translation block sits on a pair made by a guess or by position.
	 *
	 * @return bool
	 */
	public function positional_person(): bool {
		foreach ( $this->prepared->alignment->pairs as [ $b, $t ] ) {
			if ( $this->has( $t ) && $this->guess( $b, $t ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a source block's base partner is paired by a guess or by position.
	 *
	 * @param string $origin Source block path key.
	 * @return bool
	 */
	public function on_guess( string $origin ): bool {
		$n = $this->source_block( $origin );
		$b = null === $n ? null : $this->prepared->matching->base_of( $n );
		$t = null === $b ? null : $this->prepared->alignment->translation_of( $b );

		return null !== $t && $this->guess( $b, $t );
	}

	/**
	 * Whether the Aligner paired a translation block by a guess or by position.
	 *
	 * @param BlockNode|null $b Its base partner; null when unknown.
	 * @param BlockNode      $t Translation block.
	 * @return bool
	 */
	private function guess( ?BlockNode $b, BlockNode $t ): bool {
		return isset( $this->prepared->alignment->positional[ Segmentation::path_key( $t ) ] ) || $this->flagged( $b, $t );
	}

	/**
	 * Whether the pair has no person's block and is not sticky.
	 *
	 * @return bool
	 */
	public function none(): bool {
		return [] === $this->person && ! $this->sticky;
	}

	/**
	 * Whether a translation block is a person's.
	 *
	 * @param BlockNode $node Translation block.
	 * @return bool
	 */
	public function has( BlockNode $node ): bool {
		return isset( $this->person[ spl_object_id( $node ) ] );
	}

	/**
	 * Whether an output block keeps a person's text: it carried T-only text from a person's block, it has no units and
	 * stands for a person's block, or one of its source block's units reused or near-matched a person's text.
	 *
	 * @param string         $origin  The output block's source block path key.
	 * @param BlockNode|null $carried The translation block it carried T-only text from; null when none.
	 * @return bool
	 */
	public function keeps( string $origin, ?BlockNode $carried = null ): bool {
		if ( $this->none() ) {
			return false;
		}

		if ( null !== $carried && $this->has( $carried ) ) {
			return true;
		}

		$n = $this->source_block( $origin );

		if ( null === $n ) {
			return false;
		}

		$units = $this->prepared->seg_n->units_of( $n );

		if ( [] === $units ) {
			$b = $this->prepared->matching->base_of( $n );
			$t = null === $b ? null : $this->prepared->alignment->translation_of( $b );

			return null !== $t && $this->has( $t );
		}

		foreach ( $units as $unit ) {
			$match = $this->prepared->matching->match_of( $unit );

			if ( null === $match || ( Matcher::STATUS_REUSED !== $match->status && Matcher::STATUS_FUZZY !== $match->status ) ) {
				continue;
			}

			$node = $match->translation?->node;

			if ( null !== $node && $this->has( $node ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many person's blocks the proposal changes or removes: the output's own part differs, or the source block is gone
	 * and no output block keeps it byte for byte (a moved block matches as removed and new, its text reused elsewhere).
	 *
	 * @param array<string, string> $own_by_origin The own part's hash of each output block, by its source block path key.
	 * @param bool                  $guessed       Count only blocks the Aligner paired by a guess or by position (guarded: nothing may land on them).
	 * @param bool                  $any_owner     Count every translation block, a person's or not (least trust: only proof places).
	 * @param array<string, string> $freeform      With $any_owner: {@see Composition::$freeform}; a freeform pair counts when its run's bytes change.
	 * @return int
	 */
	public function changed( array $own_by_origin, bool $guessed = false, bool $any_owner = false, array $freeform = [] ): int {
		if ( ! $any_owner && $this->none() ) {
			return 0;
		}

		$count = 0;
		$tree  = $this->prepared->seg_t->tree;

		foreach ( $this->prepared->alignment->pairs as [ $b, $t ] ) {
			if ( ( ! $any_owner && ! $this->has( $t ) ) || ( $guessed && ! $this->flagged( $b, $t ) && ! isset( $this->prepared->alignment->positional[ Segmentation::path_key( $t ) ] ) ) ) {
				continue;
			}

			$n   = $this->prepared->matching->source_of( $b );
			$own = self::own( $t, $tree );

			if ( null !== $n ) {
				// Freeform has no own-part hash: under least trust it counts when the output run's bytes differ from the
				// translation's (a run with no record counts).
				if ( $any_owner && null === $t->name ? ( $freeform[ Segmentation::path_key( $n ) ] ?? null ) !== Composer::freeform_hash( $tree->slice( $t->range() ) ) : ( $own_by_origin[ Segmentation::path_key( $n ) ] ?? null ) !== $own ) {
					++$count;
				}

				continue;
			}

			if ( ! $this->kept_elsewhere( $t, $own, $own_by_origin ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The parts that replace a person's text: changed units whose translation stands in a person's block, on a sticky
	 * pair outside blocks, or is a marked title or excerpt, by their {@see Matching::$units} index; a unit of a
	 * protected block is no part.
	 *
	 * @return list<int>
	 */
	public function units(): array {
		if ( $this->none() && [] === $this->carried ) {
			return [];
		}

		$out = [];

		foreach ( $this->prepared->matching->units as $index => $match ) {
			$t = $match->translation;

			if ( Matcher::STATUS_CHANGED !== $match->status || null === $t || $this->prepared->protected_elsewhere( $match->unit ) ) {
				continue;
			}

			$node = $t->node;

			if ( ( null !== $node && ( $this->has( $node ) || ( $this->sticky && null === $node->name ) ) ) || $this->marks_part( $t ) ) {
				$out[] = $index;
			}
		}

		return $out;
	}

	/**
	 * The units outside blocks of a sticky pair the output removes, for the Parts table: per text identity, the dropped
	 * copies less the changed parts listed for it (dropped() may pick any copy of a duplicate), taken from unlisted units.
	 *
	 * @param Segmentation $output The output's segmentation.
	 * @return list<Unit>
	 */
	public function removed( Segmentation $output ): array {
		if ( ! $this->sticky ) {
			return [];
		}

		$freeform = [];

		foreach ( self::freeform_units( $this->prepared->seg_t ) as $unit ) {
			$freeform[ spl_object_id( $unit ) ] = $unit;
		}

		$listed = [];
		$need   = [];

		foreach ( $this->units() as $index ) {
			$t = $this->prepared->matching->units[ $index ]->translation ?? null;

			// A block's unit with the same text is no copy of a freeform one.
			if ( null !== $t && isset( $freeform[ spl_object_id( $t ) ] ) ) {
				$listed[ spl_object_id( $t ) ] = true;
				$need[ Keys::same( $t ) ]      = ( $need[ Keys::same( $t ) ] ?? 0 ) - 1;
			}
		}

		foreach ( $this->dropped( $output ) as $unit ) {
			$need[ Keys::same( $unit ) ] = ( $need[ Keys::same( $unit ) ] ?? 0 ) + 1;
		}

		$out = [];

		foreach ( $freeform as $id => $unit ) {
			$key = Keys::same( $unit );

			if ( ! isset( $listed[ $id ] ) && ( $need[ $key ] ?? 0 ) > 0 ) {
				--$need[ $key ];
				$out[] = $unit;
			}
		}

		return $out;
	}

	/**
	 * Whether an output block keeps a person's block whose source is gone, byte for byte: the output block of a source
	 * block with a unit matched to that block's text has the same own part.
	 *
	 * @param BlockNode             $t             The person's translation block.
	 * @param string                $own           Its own part's hash.
	 * @param array<string, string> $own_by_origin The own part's hash of each output block, by its source block path key.
	 * @return bool
	 */
	private function kept_elsewhere( BlockNode $t, string $own, array $own_by_origin ): bool {
		foreach ( $this->prepared->matching->units as $match ) {
			if ( $match->translation?->node !== $t || null === $match->unit->node ) {
				continue;
			}

			if ( ( $own_by_origin[ Segmentation::path_key( $match->unit->node ) ] ?? null ) === $own ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A new source block by path key.
	 *
	 * @param string $path Path key.
	 * @return BlockNode|null
	 */
	private function source_block( string $path ): ?BlockNode {
		if ( null === $this->source_blocks ) {
			$this->source_blocks = [];

			foreach ( $this->prepared->seg_n->tree->nodes as $node ) {
				$this->index( $node );
			}
		}

		return $this->source_blocks[ $path ] ?? null;
	}

	/**
	 * Index a source subtree by path key.
	 *
	 * @param BlockNode $node Node.
	 * @return void
	 */
	private function index( BlockNode $node ): void {
		if ( null !== $node->name ) {
			$this->source_blocks[ Segmentation::path_key( $node ) ] = $node;
		}

		foreach ( $node->children as $child ) {
			$this->index( $child );
		}
	}

	/**
	 * Whether a map entry is a carried mark: `[MARK, own]`.
	 *
	 * @param mixed $entry Entry.
	 * @return bool
	 * @phpstan-assert-if-true array{0: string, 1: string} $entry
	 */
	private static function is_carried( mixed $entry ): bool {
		return is_array( $entry ) && 2 === count( $entry ) && self::MARK === ( $entry[0] ?? null ) && isset( $entry[1] ) && is_string( $entry[1] ) && '' !== $entry[1];
	}

	/**
	 * Whether a map entry is marked.
	 *
	 * @param array<mixed> $entry Entry.
	 * @return bool
	 */
	private static function marked( array $entry ): bool {
		return self::MARK === ( $entry[3] ?? null );
	}

	/**
	 * The own part's hash an entry recorded: its own hash when it has one, else its hash (a block without children).
	 *
	 * @param array<mixed> $entry Entry.
	 * @return string
	 */
	private static function recorded_own( array $entry ): string {
		if ( isset( $entry[4] ) && is_string( $entry[4] ) ) {
			return $entry[4];
		}

		return is_string( $entry[1] ?? null ) ? $entry[1] : '';
	}
}
