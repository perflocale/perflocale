<?php
/**
 * The rows of the Review update screen's Visual view.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

use PerfLocale\Admin\ReviewBlocks;
use PerfLocale\Resync\BlockCompare;
use PerfLocale\Resync\PersonBlocks;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Joins the block comparison, the payload's block map (person marks, origins) and its parts into flat display rows.
 * A part finds its block through its origin; a part without one (older rows, guessed pairs) by its text, as before.
 * Pure: no database read.
 *
 * @phpstan-import-type Row from BlockCompare
 * @phpstan-type Item array{type: string, status: string, label: string, inside: string, before: string|null, now: string|null, own: bool, parts: list<array<mixed>>, items: list<array{label: string, now: string}>}
 */
final class BlockRows {

	/** Row states beyond BlockCompare's. */
	public const PERSON_KEPT     = 'person_kept';
	public const PERSON_REPLACED = 'person_replaced';

	/**
	 * Display rows.
	 *
	 * @var list<array<string, mixed>>
	 * @phpstan-var list<Item>
	 */
	public array $items = [];

	/**
	 * Parts no row shows: loose content parts, and every title, excerpt and field part.
	 *
	 * @var list<array<mixed>>
	 */
	public array $other = [];

	/**
	 * Rows per state, and 'same' for the unchanged blocks.
	 *
	 * @var array{changed: int, added: int, removed: int, person: int, same: int}
	 */
	public array $counts = [
		'changed' => 0,
		'added'   => 0,
		'removed' => 0,
		'person'  => 0,
		'same'    => 0,
	];

	/**
	 * Output paths a person wrote.
	 *
	 * @var array<string, true>
	 */
	private array $marks = [];

	/**
	 * Parts per output path (by origin).
	 *
	 * @var array<string, list<int>>
	 */
	private array $by_path = [];

	/**
	 * Indexes of the parts matched by text, in order.
	 *
	 * @var list<int>
	 */
	private array $loose = [];

	/**
	 * Parts already shown.
	 *
	 * @var array<int, true>
	 */
	private array $used = [];

	/**
	 * The content parts.
	 *
	 * @var array<int, array<mixed>>
	 */
	private array $parts = [];

	/**
	 * Build the rows.
	 *
	 * @param array<int, array<string, mixed>> $rows      BlockCompare rows (earlier = the live translation).
	 * @phpstan-param list<Row> $rows
	 * @param array<int, mixed>                $block_map The payload's block map ([] when none).
	 * @param array<int, mixed>                $parts     The payload's parts.
	 */
	public function __construct( array $rows, array $block_map, array $parts ) {
		$origins = [];

		foreach ( $block_map as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry[0] ?? null ) || PersonBlocks::MARK === $entry[0] ) {
				continue;
			}

			if ( PersonBlocks::MARK === ( $entry[3] ?? null ) ) {
				$this->marks[ $entry[0] ] = true;
			}

			$origin = Scalar::str( $entry[2] ?? '' );

			if ( '' !== $origin && ! isset( $origins[ $origin ] ) ) {
				$origins[ $origin ] = $entry[0];
			}
		}

		foreach ( $parts as $i => $part ) {
			if ( ! is_array( $part ) || ! self::is_content( $part ) ) {
				continue;
			}

			$this->parts[ $i ] = $part;
			$origin            = Scalar::str( $part['origin'] ?? '' );

			if ( '' !== $origin && isset( $origins[ $origin ] ) ) {
				$this->by_path[ $origins[ $origin ] ][] = $i;
			} else {
				$this->loose[] = $i;
			}
		}

		$this->walk( $rows, '' );

		foreach ( $parts as $i => $part ) {
			if ( is_array( $part ) && ! isset( $this->used[ $i ] ) ) {
				$this->other[] = $part;
			}
		}
	}

	/**
	 * Whether a part is block content (not the title, excerpt or a field).
	 *
	 * @param array<mixed> $part Part.
	 * @return bool
	 */
	public static function is_content( array $part ): bool {
		$role = Scalar::str( $part['role'] ?? '' );

		return ! in_array( $role, [ 'title', 'excerpt' ], true ) && ! str_starts_with( $role, 'meta:' );
	}

	/**
	 * Marked blocks in a content the block map describes, for a screen without rows (compared line by line).
	 *
	 * @param array<int, mixed> $block_map The payload's block map.
	 * @return int
	 */
	public static function marked( array $block_map ): int {
		$n = 0;

		foreach ( $block_map as $entry ) {
			$n += is_array( $entry ) && PersonBlocks::MARK !== ( $entry[0] ?? null ) && PersonBlocks::MARK === ( $entry[3] ?? null ) ? 1 : 0;
		}

		return $n;
	}

	/**
	 * Rows of one list of siblings; a changed container gives its own change, then its inner rows.
	 *
	 * @param array<mixed> $rows   Rows.
	 * @param string       $inside The container's label ('' at the top).
	 * @return void
	 */
	private function walk( array $rows, string $inside ): void {
		$run = [];

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$status = Scalar::str( $row['status'] ?? '' );
			$path   = Scalar::str( $row['path'] ?? '' );
			$label  = ReviewBlocks::label( $row['name'] ?? null );

			if ( BlockCompare::SAME === $status ) {
				if ( ! $this->is_marked( $path ) ) {
					$now = Scalar::str( $row['now'] ?? '' );

					if ( null !== ( $row['name'] ?? null ) || '' !== trim( $now ) ) {
						$run[] = [
							'label' => $label,
							'now'   => $now,
						];
					}

					continue;
				}

				$this->run( $run, $inside );
				$run = [];
				$this->add( self::PERSON_KEPT, $label, $inside, Scalar::str( $row['before'] ?? '' ), Scalar::str( $row['now'] ?? '' ), false, [] );
				continue;
			}

			$this->run( $run, $inside );
			$run      = [];
			$children = is_array( $row['children'] ?? null ) ? $row['children'] : [];

			// A list reads as one block: its items line up inside the row.
			if ( BlockCompare::CHANGED === $status && [] !== $children && 'core/list' !== ( $row['name'] ?? null ) ) {
				$own = is_array( $row['own'] ?? null ) ? $row['own'] : null;

				if ( null !== $own ) {
					$this->add( BlockCompare::CHANGED, $label, $inside, Scalar::str( $own[0] ?? '' ), Scalar::str( $own[1] ?? '' ), true, [] );
				}

				$this->walk( $children, $label );
				continue;
			}

			$before = is_string( $row['before'] ?? null ) ? $row['before'] : null;
			$now    = is_string( $row['now'] ?? null ) ? $row['now'] : null;
			$parts  = BlockCompare::REMOVED === $status ? $this->by_text( (string) $before, 'current', true ) : array_merge( $this->take( $path ), $this->take_inside( $children ), $this->by_text( (string) $now, 'proposed', false ) );
			$person = [] !== array_filter( $parts, static fn( array $p ): bool => true === ( $p['person'] ?? null ) );

			$this->add( $person ? self::PERSON_REPLACED : $status, $label, $inside, $before, $now, false, $parts );

			if ( $person ) {
				++$this->counts[ BlockCompare::REMOVED === $status ? 'removed' : 'changed' ];
			}
		}

		$this->run( $run, $inside );
	}

	/**
	 * Whether a person wrote this output block or one inside it.
	 *
	 * @param string $path The block's path key.
	 * @return bool
	 */
	private function is_marked( string $path ): bool {
		if ( '' === $path ) {
			return false;
		}

		if ( isset( $this->marks[ $path ] ) ) {
			return true;
		}

		foreach ( $this->marks as $mark => $_ ) {
			if ( str_starts_with( (string) $mark, $path . '.' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The parts the block map ties to an output block.
	 *
	 * @param string $path Output block path.
	 * @return list<array<mixed>>
	 */
	private function take( string $path ): array {
		$out = [];

		foreach ( $this->by_path[ $path ] ?? [] as $i ) {
			if ( ! isset( $this->used[ $i ] ) ) {
				$this->used[ $i ] = true;
				$out[]            = $this->parts[ $i ];
			}
		}

		return $out;
	}

	/**
	 * The parts of the blocks inside a row shown as one block (a list's items).
	 *
	 * @param array<mixed> $children Inner rows.
	 * @return list<array<mixed>>
	 */
	private function take_inside( array $children ): array {
		$out = [];

		foreach ( $children as $child ) {
			if ( is_array( $child ) && BlockCompare::REMOVED !== ( $child['status'] ?? '' ) ) {
				array_push( $out, ...$this->take( Scalar::str( $child['path'] ?? '' ) ), ...$this->take_inside( is_array( $child['children'] ?? null ) ? $child['children'] : [] ) );
			}
		}

		return $out;
	}

	/**
	 * The unplaced parts whose text a block's markup holds, in order (the fallback for parts without a known origin).
	 *
	 * @param string $markup  The block's markup.
	 * @param string $field   'proposed' (a later block) or 'current' (a removed one).
	 * @param bool   $removed Whether only removed parts match.
	 * @return list<array<mixed>>
	 */
	private function by_text( string $markup, string $field, bool $removed ): array {
		$out = [];

		foreach ( $this->loose as $i ) {
			$part = $this->parts[ $i ];
			$text = Scalar::str( $part[ $field ] ?? '' );

			if ( isset( $this->used[ $i ] ) || '' === $text || ( 'removed' === ( $part['status'] ?? '' ) ) !== $removed ) {
				continue;
			}

			if ( str_contains( $markup, $text ) || str_contains( $markup, esc_attr( $text ) ) ) {
				$this->used[ $i ] = true;
				$out[]            = $part;
			}
		}

		return $out;
	}

	/**
	 * One block row; counted by its state.
	 *
	 * @param string             $status State.
	 * @param string             $label  Block label.
	 * @param string             $inside Container label.
	 * @param string|null        $before Earlier markup.
	 * @param string|null        $now    Later markup.
	 * @param bool               $own    Whether this is a container's own markup.
	 * @param list<array<mixed>> $parts  The parts shown with it.
	 * @return void
	 */
	private function add( string $status, string $label, string $inside, ?string $before, ?string $now, bool $own, array $parts ): void {
		$this->items[] = [
			'type'   => 'block',
			'status' => $status,
			'label'  => $label,
			'inside' => $inside,
			'before' => $before,
			'now'    => $now,
			'own'    => $own,
			'parts'  => $parts,
			'items'  => [],
		];

		$key = [
			BlockCompare::CHANGED => 'changed',
			BlockCompare::ADDED   => 'added',
			BlockCompare::REMOVED => 'removed',
			self::PERSON_KEPT     => 'person',
		][ $status ] ?? '';

		if ( '' !== $key ) {
			++$this->counts[ $key ];
		}
	}

	/**
	 * A run of unchanged blocks as one row.
	 *
	 * @param list<array{label: string, now: string}> $run    Blocks.
	 * @param string                                  $inside Container label.
	 * @return void
	 */
	private function run( array $run, string $inside ): void {
		if ( [] === $run ) {
			return;
		}

		$this->items[] = [
			'type'   => 'run',
			'status' => BlockCompare::SAME,
			'label'  => '',
			'inside' => $inside,
			'before' => null,
			'now'    => null,
			'own'    => false,
			'parts'  => [],
			'items'  => $run,
		];

		$this->counts['same'] += count( $run );
	}
}
