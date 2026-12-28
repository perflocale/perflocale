<?php
/**
 * Resync: the block-by-block comparison of two versions of a post's content.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lines up the blocks of two contents (same bytes first, then by name, order and text similarity) and marks each
 * added, removed, changed or same; a changed block with inner blocks compares those too. Rows keep each block's bytes
 * and its path key ({@see Segmentation::path_key()}: later side, earlier side for a removed row).
 * Work is bounded: over a limit the result says so and holds no rows.
 *
 * @phpstan-type Row array{status: string, name: string|null, before: string|null, now: string|null, own: array{string, string}|null, children: list<array<string, mixed>>, path: string}
 * @phpstan-type Result array{mode: string, rows: list<Row>}
 * @phpstan-import-type Prepared from \PerfLocale\Strings\TextSimilarity as ScoreText
 */
final class BlockCompare {

	/** Row states. */
	public const SAME    = 'same';
	public const ADDED   = 'added';
	public const REMOVED = 'removed';
	public const CHANGED = 'changed';

	/** Result modes: blocks compared; no blocks on either side; not readable as blocks; over a limit. */
	public const MODE_BLOCKS     = 'blocks';
	public const MODE_CLASSIC    = 'classic';
	public const MODE_UNREADABLE = 'unreadable';
	public const MODE_TOO_LARGE  = 'too_large';

	/** Bytes of both contents together above which no comparison is made. */
	public const MAX_BYTES = 500000;

	/** Blocks of both contents, at every depth, above which no comparison is made. */
	public const MAX_BLOCKS = 1000;

	/** Matching cells (unmatched sibling blocks before x now) one list pair may use; MAX_BLOCKS keeps the sum below it. */
	public const MAX_CELLS = 250000;

	/** Similarity scores one comparison may run while pairing; then pairing falls back to name and order. */
	public const MAX_SCORES = 5000;

	/** Bytes of a block its similarity score reads. */
	public const SCORE_BYTES = 8000;

	/**
	 * Scores left in the comparison under way.
	 *
	 * @var int
	 */
	private static int $scores = self::MAX_SCORES;

	/**
	 * Compare two contents.
	 *
	 * @param string $before The earlier content.
	 * @param string $now    The later content.
	 * @return array<string, mixed>
	 * @phpstan-return Result
	 */
	public static function compare( string $before, string $now ): array {
		if ( strlen( $before ) + strlen( $now ) > self::MAX_BYTES ) {
			return self::result( self::MODE_TOO_LARGE );
		}

		$a = BlockScanner::scan( $before );
		$b = BlockScanner::scan( $now );

		if ( ! $a->supported || ! $b->supported ) {
			return self::result( self::MODE_UNREADABLE );
		}

		$va = self::visible( $a );
		$vb = self::visible( $b );

		if ( self::count( $va ) + self::count( $vb ) > self::MAX_BLOCKS ) {
			return self::result( self::MODE_TOO_LARGE );
		}

		if ( ! self::has_block( $va ) && ! self::has_block( $vb ) ) {
			return self::result( self::MODE_CLASSIC );
		}

		self::$scores = self::MAX_SCORES;
		$rows         = self::align( $a, $va, $b, $vb );

		return null === $rows ? self::result( self::MODE_TOO_LARGE ) : self::result( self::MODE_BLOCKS, $rows );
	}

	/**
	 * A result.
	 *
	 * @param string            $mode Mode.
	 * @param array<int, mixed> $rows Rows.
	 * @phpstan-param list<Row> $rows
	 * @return array<string, mixed>
	 * @phpstan-return Result
	 */
	private static function result( string $mode, array $rows = [] ): array {
		return [
			'mode' => $mode,
			'rows' => $rows,
		];
	}

	/**
	 * Nodes at every depth.
	 *
	 * @param array<int, BlockNode> $nodes Nodes.
	 * @return int
	 */
	private static function count( array $nodes ): int {
		$n = count( $nodes );

		foreach ( $nodes as $node ) {
			$n += self::count( $node->children );
		}

		return $n;
	}

	/**
	 * Whether any node is a block.
	 *
	 * @param array<int, BlockNode> $nodes Top-level nodes.
	 * @return bool
	 */
	private static function has_block( array $nodes ): bool {
		foreach ( $nodes as $node ) {
			if ( ! $node->is_freeform() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The top-level nodes without whitespace-only HTML (the line breaks between blocks).
	 *
	 * @param BlockTree $tree Tree.
	 * @return list<BlockNode>
	 */
	private static function visible( BlockTree $tree ): array {
		$out = [];

		foreach ( $tree->nodes as $node ) {
			if ( ! $node->is_freeform() || '' !== trim( $tree->slice( $node->range() ) ) ) {
				$out[] = $node;
			}
		}

		return $out;
	}

	/**
	 * Rows for two lists of sibling nodes; null when a list pair is over the cell limit.
	 *
	 * @param BlockTree             $ta Earlier tree.
	 * @param array<int, BlockNode> $a  Earlier nodes.
	 * @param BlockTree             $tb Later tree.
	 * @param array<int, BlockNode> $b  Later nodes.
	 * @return list<Row>|null
	 */
	private static function align( BlockTree $ta, array $a, BlockTree $tb, array $b ): ?array {
		$a     = array_values( $a );
		$b     = array_values( $b );
		$ka    = array_map( static fn( BlockNode $n ): string => $ta->slice( $n->range() ), $a );
		$kb    = array_map( static fn( BlockNode $n ): string => $tb->slice( $n->range() ), $b );
		$pairs = \PerfLocale\Util\Lcs::pairs( $ka, $kb, self::MAX_CELLS );

		if ( null === $pairs ) {
			return null;
		}

		// Each pair of equal blocks closes a gap of unmatched ones; the end of both lists closes the last.
		$na      = count( $a );
		$pairs[] = [ $na, count( $b ) ];
		$rows    = [];
		$i       = 0;
		$j       = 0;

		foreach ( $pairs as [ $pi, $pj ] ) {
			$gap = self::gap( $ta, array_slice( $a, $i, $pi - $i ), $tb, array_slice( $b, $j, $pj - $j ) );

			if ( null === $gap ) {
				return null;
			}

			array_push( $rows, ...$gap );

			if ( $pi < $na ) {
				$rows[] = self::row( self::SAME, $a[ $pi ]->name, $ka[ $pi ], $kb[ $pj ], $b[ $pj ] );
			}

			$i = $pi + 1;
			$j = $pj + 1;
		}

		return $rows;
	}

	/**
	 * Rows for a gap between matches: an earlier block pairs as changed with the first later block of its name, or with
	 * a later one of its name whose text is a clear edit of it when the first is not (a block inserted before an
	 * edited one); the rest are removed or added. Null when a list pair is over the cell limit.
	 *
	 * @param BlockTree             $ta Earlier tree.
	 * @param array<int, BlockNode> $a  Earlier nodes of the gap.
	 * @param BlockTree             $tb Later tree.
	 * @param array<int, BlockNode> $b  Later nodes of the gap.
	 * @return list<Row>|null
	 */
	private static function gap( BlockTree $ta, array $a, BlockTree $tb, array $b ): ?array {
		$rows  = [];
		$j     = 0;
		$nb    = count( $b );
		$texts = [];

		foreach ( $a as $old ) {
			$k = $j;

			while ( $k < $nb && $b[ $k ]->name !== $old->name ) {
				++$k;
			}

			if ( $k === $nb ) {
				$rows[] = self::row( self::REMOVED, $old->name, $ta->slice( $old->range() ), null, $old );
				continue;
			}

			$k = self::closer( $ta, $old, $tb, $b, $k, $texts );

			for ( ; $j < $k; $j++ ) {
				$rows[] = self::row( self::ADDED, $b[ $j ]->name, null, $tb->slice( $b[ $j ]->range() ), $b[ $j ] );
			}

			$row = self::changed( $ta, $old, $tb, $b[ $k ] );

			if ( null === $row ) {
				return null;
			}

			$rows[] = $row;
			$j      = $k + 1;
		}

		for ( ; $j < $nb; $j++ ) {
			$rows[] = self::row( self::ADDED, $b[ $j ]->name, null, $tb->slice( $b[ $j ]->range() ), $b[ $j ] );
		}

		return $rows;
	}

	/**
	 * The later block an earlier one pairs with: the first of its name ($first) unless that is no clear edit of it and a
	 * later one of its name is (the most similar); $first when the score budget runs out or no candidate is clear.
	 *
	 * @param BlockTree                   $ta    Earlier tree.
	 * @param BlockNode                   $old   Earlier node.
	 * @param BlockTree                   $tb    Later tree.
	 * @param array<int, BlockNode>       $b     Later nodes of the gap.
	 * @param int                         $first Index of the first later node of the same name.
	 * @param array<int, ScoreText>       $texts Prepared texts of the later nodes, filled on first use.
	 * @return int
	 */
	private static function closer( BlockTree $ta, BlockNode $old, BlockTree $tb, array $b, int $first, array &$texts ): int {
		$nb = count( $b );

		if ( $first + 1 >= $nb || self::$scores <= 0 ) {
			return $first;
		}

		$mine = \PerfLocale\Strings\TextSimilarity::prepare( self::head( $ta->slice( $old->range() ) ) );
		$best = $first;
		$high = -1.0;

		for ( $k = $first; $k < $nb; $k++ ) {
			if ( $b[ $k ]->name !== $old->name ) {
				continue;
			}

			if ( --self::$scores < 0 ) {
				return $first;
			}

			$texts[ $k ] ??= \PerfLocale\Strings\TextSimilarity::prepare( self::head( $tb->slice( $b[ $k ]->range() ) ) );
			$score         = \PerfLocale\Strings\TextSimilarity::score_prepared( $mine, $texts[ $k ] );

			if ( $k === $first && $score >= \PerfLocale\Strings\TextSimilarity::EDIT_THRESHOLD ) {
				return $first;
			}

			if ( $score >= \PerfLocale\Strings\TextSimilarity::EDIT_THRESHOLD && $score > $high ) {
				$best = $k;
				$high = $score;
			}
		}

		return $best;
	}

	/**
	 * The first bytes of a block for scoring, cut before a UTF-8 continuation byte.
	 *
	 * @param string $bytes Block bytes.
	 * @return string
	 */
	private static function head( string $bytes ): string {
		if ( strlen( $bytes ) <= self::SCORE_BYTES ) {
			return $bytes;
		}

		$cut = self::SCORE_BYTES;

		while ( $cut > 0 && 0x80 === ( ord( $bytes[ $cut ] ) & 0xC0 ) ) {
			--$cut;
		}

		return substr( $bytes, 0, $cut );
	}

	/**
	 * A changed pair; a block with inner blocks on either side compares them, and its own markup when that differs.
	 *
	 * @param BlockTree $ta  Earlier tree.
	 * @param BlockNode $old Earlier node.
	 * @param BlockTree $tb  Later tree.
	 * @param BlockNode $new Later node.
	 * @return Row|null
	 */
	private static function changed( BlockTree $ta, BlockNode $old, BlockTree $tb, BlockNode $new ): ?array {
		$row = self::row( self::CHANGED, $old->name, $ta->slice( $old->range() ), $tb->slice( $new->range() ), $new );

		if ( $old->is_freeform() || ( [] === $old->children && [] === $new->children ) ) {
			return $row;
		}

		$children = self::align( $ta, $old->children, $tb, $new->children );

		if ( null === $children ) {
			return null;
		}

		$own_a = self::own( $ta, $old );
		$own_b = self::own( $tb, $new );

		$row['children'] = $children;
		$row['own']      = $own_a === $own_b ? null : [ $own_a, $own_b ];

		return $row;
	}

	/**
	 * A block's markup without its inner blocks.
	 *
	 * @param BlockTree $tree Tree.
	 * @param BlockNode $node Node.
	 * @return string
	 */
	private static function own( BlockTree $tree, BlockNode $node ): string {
		$out = null === $node->open ? '' : $tree->slice( $node->open );

		foreach ( $node->chunks as $chunk ) {
			$out .= $tree->slice( $chunk );
		}

		return $out . ( null === $node->close ? '' : $tree->slice( $node->close ) );
	}

	/**
	 * One row.
	 *
	 * @param string      $status State.
	 * @param string|null $name   Block name; null for HTML outside blocks.
	 * @param string|null $before Earlier bytes; null when added.
	 * @param string|null $now    Later bytes; null when removed.
	 * @param BlockNode   $node   The node the row's path names.
	 * @return Row
	 */
	private static function row( string $status, ?string $name, ?string $before, ?string $now, BlockNode $node ): array {
		return [
			'status'   => $status,
			'name'     => $name,
			'before'   => $before,
			'now'      => $now,
			'own'      => null,
			'children' => [],
			'path'     => Segmentation::path_key( $node ),
		];
	}
}
