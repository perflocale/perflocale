<?php
/**
 * Verified replacement of one mirror meta key on a sibling.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\MetaRows;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A row is deleted only by an id read as this post's row of this key, and an old one only once the new rows are read back
 * complete; any write may run twice and a lost reply proves nothing, so the table decides. Loaded by require_once.
 */
final class MirrorRows {

	/** Answers of decide(): write the target, leave it although it differs, or nothing to do. */
	public const SEND = 1;
	public const KEEP = 2;
	public const SAME = 3;

	/** Who gives the value: a translation's changed field, an own save that aligns the others, or the original to the saved post. */
	public const CHANGE = 1;
	public const ALIGN  = 2;
	public const TAKE   = 3;

	/**
	 * The row in which ACF keeps the layout data of a Flexible Content field.
	 *
	 * @param string $field Meta key of the field.
	 */
	public static function layout_key( string $field ): string {
		return '_' . $field . '_layout_meta';
	}

	/**
	 * Fields with their layout rows.
	 *
	 * @param array<int, string> $fields Meta keys.
	 * @return array<int, string>
	 */
	public static function with_layout_keys( array $fields ): array {
		return array_values( array_unique( [ ...$fields, ...array_map( self::layout_key( ... ), $fields ) ] ) );
	}

	/**
	 * Whether a sync may write its value over another post's: only over nothing, or over the value the source itself held
	 * before this request changed it. Without that proof it replaces only in ALIGN and TAKE, and never deletes.
	 *
	 * @param array<int, string>|null $source Source's rows as the table holds them now; null: unread.
	 * @param array<int, string>|null $target Target's rows, the same.
	 * @param array<int, string>|null $before Source's rows as the group last got them; null: no change noted, or unread.
	 * @param int                     $mode   CHANGE, ALIGN or TAKE.
	 * @param bool                    $noted  Whether a note on the target names the field; true also when its mark is unread.
	 * @return int SEND, KEEP or SAME.
	 */
	public static function decide( ?array $source, ?array $target, ?array $before, int $mode, bool $noted ): int {
		if ( null === $source || null === $target || $noted ) {
			return self::KEEP;
		}

		$none  = self::hash( [] );
		$gives = self::hash( $source );
		$holds = self::hash( $target );

		if ( $gives === $holds ) {
			return self::SAME;
		}

		if ( $none === $holds ) {
			return self::SEND;
		}

		if ( $none === $gives || self::CHANGE === $mode ) {
			return null !== $before && self::hash( $before ) === $holds ? self::SEND : self::KEEP;
		}

		return self::SEND;
	}

	/**
	 * Replace the target's rows of $key by $values. True only when the final rows are exactly the new ones.
	 *
	 * @param int                     $target_id Sibling post.
	 * @param string                  $key       Meta key.
	 * @param array<array-key, mixed> $values    Source rows, unslashed.
	 * @param array<int, string>|null $judged    Target's rows the decision was made on; others mean another request wrote since.
	 * @return bool
	 */
	public static function replace( int $target_id, string $key, array $values, ?array $judged = null ): bool {
		$old = self::rows( $target_id, $key );

		if ( null === $old || ( null !== $judged && $judged !== $old ) ) {
			return false;
		}

		$answers = [];

		$pods_off = function_exists( 'pods_no_conflict_on' ) && PodsRelations::rows_begin();

		try {
			foreach ( $values as $value ) {
				$answer = self::answer( add_post_meta( $target_id, \PerfLocale\Helper::deep_slash( $key ), \PerfLocale\Helper::deep_slash( $value ) ) );

				if ( ! $answer ) {
					break;
				}

				$answers[] = $answer;
			}
		} finally {
			if ( $pods_off ) {
				PodsRelations::rows_end( $target_id );
			}
		}

		// Asked again when it fails once: only a read tells our rows from another's.
		$now = self::rows( $target_id, $key ) ?? self::rows( $target_id, $key );

		// Nothing was read, so nothing is proven to be ours: old and new rows stay, and the post is marked. A translation's end
		// with the original's next save; the original's own stay until someone changes the field there.
		if ( null === $now ) {
			return false;
		}

		$new  = array_diff_key( $now, $old );
		$ours = array_map( static fn( mixed $value ): string => Scalar::str( maybe_serialize( $value ) ), array_values( $values ) );
		$dups = [];
		$mine = [];

		// Core returns an `add_post_metadata` filter's answer as it is (Pods: the post id), so an answer is a meta id only when read here.
		foreach ( $answers as $answer ) {
			if ( is_int( $answer ) && isset( $new[ $answer ] ) ) {
				$mine[ $answer ] = true;
			}
		}

		$added   = array_keys( $mine );
		$handled = count( $added ) < count( $answers );
		$intact  = [] === array_diff_assoc( $old, $now );
		$ok      = count( $answers ) === count( $values );

		if ( $handled && $ok ) {
			// Another plugin stored the values: in the old rows, or in rows of its own beside them.
			if ( array_values( $now ) === $ours ) {
				return true;
			}

			$ok    = $intact && array_values( $new ) === $ours;
			$added = $ok ? array_keys( $new ) : $added;
		}

		// A row that is neither old nor returned is a resent insert when it holds one of the copied values.
		foreach ( array_diff_key( $new, array_flip( $added ) ) as $mid => $raw ) {
			if ( in_array( $raw, $ours, true ) ) {
				$dups[] = $mid;
			} else {
				$ok = false;
			}
		}

		// Another request changed an old row meanwhile: its value stays.
		$ok = $ok && $intact;

		if ( ! $ok ) {
			// A plugin that rewrote the old rows left nothing to go back to: what stands stays.
			self::delete( $handled && ! $intact ? [] : array_merge( $added, $dups ) );

			return false;
		}

		self::delete( array_merge( $dups, array_keys( $old ) ) );

		$final = self::rows( $target_id, $key );

		if ( null === $final || array_keys( $final ) === $added ) {
			return null !== $final;
		}

		// No old row went: the copy is taken back. Once one went, the complete copy stays and the next sync ends the rest.
		if ( [] === array_diff_key( $old, $final ) ) {
			self::delete( $added );
		}

		return false;
	}

	/**
	 * Write a source's value over a target's when decide() allows it, judged on the table's rows as they are now.
	 *
	 * @param int                      $source_id Post the value comes from.
	 * @param int                      $target_id Post written.
	 * @param string                   $key       Meta key.
	 * @param array<array-key, mixed>  $values    Rows to write, unslashed; none, or one empty row: a removal.
	 * @param list<array<int, string>> $befores   Source's earlier rows, as stored and as a copy would have sent them.
	 * @param int                      $mode      CHANGE, ALIGN or TAKE.
	 * @param bool                     $noted     As for decide().
	 * @param array<int, string>|null  $read      Set to the source's rows as read.
	 * @return int SEND only when the target was read back as written; KEEP; SAME.
	 */
	public static function put( int $source_id, int $target_id, string $key, array $values, array $befores, int $mode, bool $noted, ?array &$read = null ): int {
		$read   = self::rows( $source_id, $key );
		$target = self::rows( $target_id, $key );
		$before = $befores[0] ?? null;
		$none   = self::hash( [] );

		foreach ( null === $target ? [] : $befores as $rows ) {
			/** @var array<int, string> $target */
			$before = self::hash( $rows ) === self::hash( $target ) ? $rows : $before;
		}

		// The values come from the cache: a failed fill shows none where the table has some.
		if ( null !== $read && ( $none === self::hash( self::stored( $values ) ) ) !== ( $none === self::hash( $read ) ) ) {
			return self::KEEP;
		}

		$answer = self::decide( $read, $target, $before, $mode, $noted );

		if ( self::SEND !== $answer ) {
			return $answer;
		}

		/**
		 * Filters the rows of one mirrored meta key before they replace a sibling's.
		 *
		 * No array, or nothing for rows that hold a value, leaves the sibling as it is.
		 *
		 * @hook  perflocale/sync/mirror_meta_rows
		 * @since 1.0.8.3
		 *
		 * @param mixed              $rows      Rows to write (an array), unslashed; none, or one empty row: a removal.
		 * @param string             $key       Meta key.
		 * @param int                $target_id Sibling that receives them.
		 * @param int                $source_id Post they come from.
		 * @param array<int, string> $held      The sibling's rows as stored: meta id => value.
		 */
		$rows  = apply_filters( 'perflocale/sync/mirror_meta_rows', $values, $key, $target_id, $source_id, (array) $target );
		$empty = static fn( array $set ): bool => $none === self::hash( self::stored( $set ) );

		// Before the empty check: nothing over nothing is equal, not refused.
		if ( is_array( $rows ) && $rows !== $values && self::hash( self::stored( $rows ) ) === self::hash( (array) $target ) ) {
			return self::SAME;
		}

		if ( ! is_array( $rows ) || ( $empty( $rows ) && ! $empty( $values ) ) ) {
			return self::KEEP;
		}

		$values = $rows;

		return ( in_array( $values, [ [], [ '' ] ], true ) ? self::clear( $target_id, $key, $target ) : self::replace( $target_id, $key, $values, $target ) ) ? self::SEND : self::KEEP;
	}

	/**
	 * Rows as the table stores them.
	 *
	 * @param array<array-key, mixed> $values Rows, unserialized.
	 * @return list<string>
	 */
	public static function stored( array $values ): array {
		$out = [];

		foreach ( $values as $value ) {
			$raw   = maybe_serialize( $value );
			$out[] = is_scalar( $raw ) ? (string) $raw : '';
		}

		return $out;
	}

	/**
	 * Delete the target's rows of $key; put() has proven that they may go.
	 *
	 * @param int                     $target_id Post written.
	 * @param string                  $key       Meta key.
	 * @param array<int, string>|null $judged    As for replace().
	 * @return bool True when the target is verified empty.
	 */
	private static function clear( int $target_id, string $key, ?array $judged ): bool {
		$old = self::rows( $target_id, $key );

		if ( null === $old || $judged !== $old ) {
			return false;
		}

		self::delete( array_keys( $old ) );

		return [] === self::rows( $target_id, $key );
	}

	/**
	 * A post's rows of exactly $key, meta_id => stored value, past every cache, oldest first.
	 *
	 * @param int    $post_id Post.
	 * @param string $key     Meta key, byte-exact (the column's collation may fold case).
	 * @return array<int, string>|null Null when the read failed.
	 */
	public static function rows( int $post_id, string $key ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table as it is now, not a cached copy.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, $key ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$out = [];

		foreach ( MetaRows::only( $rows, $key ) as $row ) {
			$mid   = $row['meta_id'] ?? null;
			$value = $row['meta_value'] ?? '';

			// A row of the key without a usable id cannot be judged or deleted: the read proves nothing.
			if ( ! is_numeric( $mid ) ) {
				return null;
			}

			$out[ (int) $mid ] = is_string( $value ) ? $value : '';
		}

		return $out;
	}

	/**
	 * A labelled hash of stored rows; rows that all say "nothing here" (is_blank()) count as none.
	 *
	 * @param array<int, string> $rows Stored rows.
	 * @return string
	 */
	public static function hash( array $rows ): string {
		$valued = array_filter( $rows, static fn( string $row ): bool => ! self::is_blank( $row ) );

		return 'sha256:' . hash( 'sha256', maybe_serialize( [] === $valued ? [] : array_values( $rows ) ) );
	}

	/**
	 * Whether a stored value is '' or an array (serialized or JSON, $depth 0) without any other leaf. "0" and false are
	 * values, and so is what nests too deep to judge.
	 *
	 * @param mixed $value Stored value, or a leaf of it.
	 * @param int   $depth Nesting depth.
	 * @return bool
	 */
	public static function is_blank( mixed $value, int $depth = 0 ): bool {
		if ( 0 === $depth && is_string( $value ) && '' !== $value ) {
			$value = in_array( $value[0], [ '[', '{' ], true ) ? json_decode( $value, true ) : maybe_unserialize( $value );
			$value = is_array( $value ) ? $value : false;
		}

		if ( ! is_array( $value ) ) {
			return '' === $value;
		}

		foreach ( $value as $part ) {
			if ( $depth >= 16 || ! self::is_blank( $part, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete rows by id; the outcome is judged by the caller's next read.
	 *
	 * @param array<int, int> $ids Meta ids.
	 * @return void
	 */
	private static function delete( array $ids ): void {
		foreach ( $ids as $mid ) {
			delete_metadata_by_mid( 'post', $mid );
		}
	}

	/**
	 * An answer of add_post_meta() as what it is: a filter's value comes back unchanged, whatever core documents.
	 *
	 * @param mixed $answer Answer.
	 * @return mixed
	 */
	private static function answer( mixed $answer ): mixed {
		return $answer;
	}
}
