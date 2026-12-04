<?php
/**
 * The person marks a recorded state keeps.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When a state records the live translation as it is (Keep, confirm, start from now), every named block, title or
 * excerpt a person changed since the last automatic write gets a carried mark and changed text outside blocks makes the
 * pair sticky, so a later update to it is held under "Always". Loaded only then and by the run's revision basis.
 */
final class PersonMarks {

	/** Most revisions one walk reads. */
	public const REVISIONS = 500;

	/** Seconds one walk spends. */
	public const SECONDS = 2.0;

	/** Revisions whose text sizes one statement of the walk reads. */
	public const PAGE = 20;

	/** Bytes of revision text one read of the walk asks for (a larger revision is read on its own). */
	public const BATCH_BYTES = 1048576;

	/**
	 * The marks a state recorded from the live translation keeps ({@see OwnershipProof::prove()}).
	 *
	 * @param \WP_Post                       $translation The translation as recorded.
	 * @param array<string, int|string>|null $prior       The state row before, null for none.
	 * @param int                            $language_id The pair's language.
	 * @param \WP_Post|null                  $source      The source; null when unknown.
	 * @return list<list<string>>|null Null when the history read failed.
	 */
	public static function derive( \WP_Post $translation, ?array $prior, int $language_id, ?\WP_Post $source = null ): ?array {
		$proof = OwnershipProof::prove( $prior, $language_id, OwnershipProof::live( $translation, $source ), OwnershipProof::history( $translation->ID ) );

		return Proof::FAILED === $proof->status ? null : $proof->marks;
	}

	/**
	 * The marks of a person-edited translation, pure: the map's marks, a carried mark for each named block, title or
	 * excerpt the last automatic write (its map's entries, else its document) did not leave, and `[FLAG, '1']` when text
	 * outside blocks is not that document's.
	 *
	 * @param array{title: string, content: string, excerpt: string}      $live    The translation now.
	 * @param array<mixed>                                                $map     The prior state's block map.
	 * @param array{title: string, content: string, excerpt: string}|null $doc     The last automatic write's document; null when unknown.
	 * @param array<string, mixed>                                        $segment Segmenter options (`post_type` included).
	 * @param array{title: string, content: string, excerpt: string}|null $source  The source; null when unknown.
	 * @param Segmentation|null                                           $seg     The live content's segmentation, when at hand.
	 * @return list<list<string>>
	 */
	public static function judge( array $live, array $map, ?array $doc, array $segment, ?array $source = null, ?Segmentation $seg = null ): array {
		$marks  = PersonBlocks::carry( $map );
		$person = self::part_marks( $live, $doc, Scalar::str( $segment['post_type'] ?? 'post' ), $source );
		$now    = null === $seg ? self::parts( $live['content'], $segment ) : self::of_tree( $seg->tree, $seg );

		if ( null !== $now ) {
			$was    = null === $doc ? null : self::parts( $doc['content'], $segment );
			$blocks = PersonBlocks::recorded_owns( $map ) ?? ( null === $was ? null : $was['blocks'] );

			if ( self::added( $now['units'], null === $was ? [] : $was['units'] ) ) {
				$person[] = [ PersonBlocks::FLAG, '1' ];
			}

			// Counted: equal hashes cannot be told apart, so a hash present more often than recorded marks all of its blocks.
			foreach ( $now['blocks'] as $own => $n ) {
				if ( null === $blocks || $n > ( $blocks[ $own ] ?? 0 ) ) {
					$person[] = [ PersonBlocks::MARK, (string) $own ];
				}
			}
		}

		return PersonBlocks::carry( array_merge( $marks, $person ) );
	}

	/**
	 * The title and excerpt marks of a person-edited translation: each one the last automatic write did not leave (unknown:
	 * each present one). An emptied one is marked too (its empty text), so the engine's refill waits for review; with that
	 * write unknown, an empty one is, unless the source's is empty too (nothing a refill would replace).
	 *
	 * @param array{title: string, content: string, excerpt: string}      $live   The translation now.
	 * @param array{title: string, content: string, excerpt: string}|null $doc    The last automatic write's document; null when unknown.
	 * @param string                                                      $type   The post type.
	 * @param array{title: string, content: string, excerpt: string}|null $source The source; null when unknown.
	 * @return list<list<string>>
	 */
	public static function part_marks( array $live, ?array $doc, string $type, ?array $source = null ): array {
		$out  = [];
		$then = $doc ?? $source;

		foreach ( [ PersonBlocks::PART_TITLE => 'title', PersonBlocks::PART_EXCERPT => 'excerpt' ] as $kind => $key ) {
			$has = static fn( string $text ): bool => null !== ( PersonBlocks::PART_TITLE === $kind ? Segmenter::segment_title( $text, $type ) : Segmenter::segment_excerpt( $text ) );

			if ( $has( $live[ $key ] ) ? null === $doc || $doc[ $key ] !== $live[ $key ] : null === $then || $has( $then[ $key ] ) ) {
				$out[] = [ PersonBlocks::MARK, PersonBlocks::part_own( $kind, $live[ $key ] ) ];
			}
		}

		return $out;
	}

	/**
	 * Whether a text outside blocks appears more often now than in the last automatic write (a duplicate counts).
	 *
	 * @param array<string, int> $now Text identities now, with how often each appears.
	 * @param array<string, int> $was Text identities then.
	 * @return bool
	 */
	private static function added( array $now, array $was ): bool {
		foreach ( $now as $text => $n ) {
			if ( $n > ( $was[ $text ] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A content's parts: its named blocks by own hash and its texts outside blocks, each with its count; null when not scannable.
	 *
	 * @param string               $content A post content.
	 * @param array<string, mixed> $segment Segmenter options.
	 * @return array{blocks: array<string, int>, units: array<string, int>}|null
	 */
	private static function parts( string $content, array $segment ): ?array {
		$tree = BlockScanner::scan( $content );

		return $tree->supported ? self::of_tree( $tree, Segmenter::segment( $tree, $segment ) ) : null;
	}

	/**
	 * A scanned content's parts ({@see self::parts()}).
	 *
	 * @param BlockTree    $tree A supported tree.
	 * @param Segmentation $seg  Its segmentation.
	 * @return array{blocks: array<string, int>, units: array<string, int>}|null
	 */
	private static function of_tree( BlockTree $tree, Segmentation $seg ): ?array {
		if ( ! $tree->supported ) {
			return null;
		}

		return [
			'blocks' => PersonBlocks::tally( $tree ),
			'units'  => PersonBlocks::freeform_texts( $seg ),
		];
	}

	/**
	 * The translation's revision with the recorded hash, walked newest first in size-bounded reads. No index gives
	 * that order, so ids are sorted without reading text; no revision enters the object cache.
	 *
	 * @param int    $translation_id The translation.
	 * @param string $recorded       The hash the last automatic write recorded.
	 * @param float  $deadline       Unix time with microseconds after which no further read starts.
	 * @param int    $max            The most revisions read.
	 * @return array{0: array{title: string, content: string, excerpt: string}|null, 1: bool, 2: bool} The matching revision (null: none read), whether the budget stopped the walk early, and whether a read failed.
	 */
	public static function revision( int $translation_id, string $recorded, float $deadline, int $max ): array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || $max < 1 ) {
			return [ null, false, false ];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The posts table is bound with %i and each id list is built of %d placeholders; a revision read here must not enter the object cache.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i USE INDEX FOR ORDER BY () WHERE post_parent = %d AND post_type = %s AND post_status = %s ORDER BY ID DESC LIMIT %d',
				$wpdb->posts,
				$translation_id,
				'revision',
				'inherit',
				$max + 1
			)
		);

		// A failed read is no "no revision": that would judge the person's text as ReSync's own.
		if ( self::failed( $wpdb ) ) {
			return [ null, true, true ];
		}

		$ids   = array_map( [ Scalar::class, 'int' ], (array) $ids );
		$older = count( $ids ) > $max;
		$read  = 0;

		foreach ( array_chunk( array_slice( $ids, 0, $max ), self::PAGE ) as $chunk ) {
			if ( $read > 0 && microtime( true ) >= $deadline ) {
				return [ null, true, false ];
			}

			$sizes = [];

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- bytes_sql() is one of two fixed strings.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, ' . PostReads::bytes_sql() . ' AS bytes FROM %i p WHERE p.ID IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( [ $wpdb->posts ], $chunk ) ), ARRAY_A );

			if ( ! is_array( $rows ) || self::failed( $wpdb ) ) {
				return [ null, true, true ];
			}

			foreach ( $rows as $row ) {
				$sizes[ Scalar::int( $row['ID'] ?? 0 ) ] = Scalar::int( $row['bytes'] ?? 0 );
			}

			$batches = [];
			$batch   = [];
			$bytes   = 0;

			foreach ( $chunk as $id ) {
				$size = $sizes[ $id ] ?? 0;

				if ( [] !== $batch && $bytes + $size > self::BATCH_BYTES ) {
					$batches[] = $batch;
					$batch     = [];
					$bytes     = 0;
				}

				$batch[] = $id;
				$bytes  += $size;
			}

			$batches[] = $batch;

			foreach ( $batches as $batch ) {
				if ( $read > 0 && microtime( true ) >= $deadline ) {
					return [ null, true, false ];
				}

				$read     += count( $batch );
				$revisions = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT ID, post_title, post_content, post_excerpt FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $batch ), '%d' ) ) . ') ORDER BY ID DESC',
						array_merge( [ $wpdb->posts ], $batch )
					),
					ARRAY_A
				);

				if ( ! is_array( $revisions ) || self::failed( $wpdb ) ) {
					return [ null, true, true ];
				}

				foreach ( $revisions as $revision ) {
					$doc = [
						'title'   => Scalar::str( $revision['post_title'] ?? '' ),
						'content' => Scalar::str( $revision['post_content'] ?? '' ),
						'excerpt' => Scalar::str( $revision['post_excerpt'] ?? '' ),
					];

					if ( Store::content_hash( $doc['title'], $doc['content'], $doc['excerpt'] ) === $recorded ) {
						return [ $doc, false, false ];
					}
				}

				unset( $revisions, $revision, $doc );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return [ null, $older, false ];
	}

	/**
	 * Whether the last query failed (read after each one: the next query clears it).
	 *
	 * @param \wpdb $wpdb Database.
	 * @return bool
	 * @phpstan-impure
	 */
	private static function failed( \wpdb $wpdb ): bool {
		return '' !== $wpdb->last_error;
	}
}
