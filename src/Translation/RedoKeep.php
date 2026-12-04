<?php
/**
 * A stopped creation's redo: the copy steps keep the featured image and each taxonomy's terms the translation holds.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only by a redo (TranslationService and XliffImporter complete_creation()); the copy steps ask it while it runs.
 *
 * @internal
 */
final class RedoKeep {

	/**
	 * By "blog:post" while run() runs: what the translation holds (true: unknown, so everything) and the steps kept.
	 * 'mixed': taxonomies holding the insert placeholder beside other terms (a stop or a partial copy): kept, reported failed.
	 *
	 * @var array<string, array{held: array{image: bool, taxonomies: array<string, true>, mixed: array<string, true>, row: array{type: string, status: string}}|true, kept: array<string, true>, reported: array<string, true>}>
	 */
	private static array $runs = [];

	/**
	 * By "blog:post": taxonomies whose copy failed in a run of this process; a later run (the retry) keeps them reported.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static array $failed = [];

	/**
	 * Run the copy steps on $post_id so they never replace its featured image or a taxonomy's terms it holds: a person
	 * may have set them since, through a path that leaves the posts row unchanged.
	 *
	 * @param int                     $post_id  The translation.
	 * @param callable(): mixed       $copy     The copy steps.
	 * @param array<int, string>|null $kept     Set to the steps kept: 'featured_image', 'taxonomy_terms'.
	 * @param array<int, string>|null $reported Set to the kept steps also reported failed.
	 * @return mixed What $copy returned.
	 */
	public static function run( int $post_id, callable $copy, ?array &$kept = null, ?array &$reported = null ): mixed {
		$key = get_current_blog_id() . ':' . $post_id;

		self::$runs[ $key ] = [
			'held'     => self::held_by( $post_id ) ?? true,
			'kept'     => [],
			'reported' => [],
		];

		try {
			return $copy();
		} finally {
			$kept     = array_keys( self::$runs[ $key ]['kept'] );
			$reported = array_keys( self::$runs[ $key ]['reported'] );
			unset( self::$runs[ $key ] );
		}
	}

	/**
	 * Whether a run() keeps this step on $post_id; a kept step is recorded.
	 *
	 * @param int         $post_id  The translation.
	 * @param string      $step     'featured_image' or 'taxonomy_terms'.
	 * @param string|null $taxonomy The taxonomy, for 'taxonomy_terms'.
	 * @return bool
	 */
	public static function keeps( int $post_id, string $step, ?string $taxonomy = null ): bool {
		$key = get_current_blog_id() . ':' . $post_id;
		$run = self::$runs[ $key ] ?? null;

		if ( null === $run ) {
			return false;
		}

		$held  = $run['held'];
		$keeps = true === $held || ( null === $taxonomy ? $held['image'] : isset( $held['taxonomies'][ $taxonomy ] ) || isset( $held['mixed'][ $taxonomy ] ) );

		if ( $keeps ) {
			$run['kept'][ $step ] = true;

			if ( null !== $taxonomy && self::fails( $post_id, $taxonomy ) ) {
				$run['reported'][ $step ] = true;
			}

			self::$runs[ $key ] = $run;
		}

		return $keeps;
	}

	/**
	 * Whether a run() reports $taxonomy's kept terms on $post_id as not copied: the placeholder is beside other terms, or
	 * an earlier run's copy of it failed (a kept step is not proven complete).
	 *
	 * @param int    $post_id  The translation.
	 * @param string $taxonomy The taxonomy.
	 * @return bool
	 */
	public static function fails( int $post_id, string $taxonomy ): bool {
		$key  = get_current_blog_id() . ':' . $post_id;
		$held = self::$runs[ $key ]['held'] ?? null;

		return null !== $held && ( isset( self::$failed[ $key ][ $taxonomy ] ) || ( is_array( $held ) && isset( $held['mixed'][ $taxonomy ] ) ) );
	}

	/**
	 * In a run(), record that $post_id's $taxonomy copy failed (a source term got no translation).
	 *
	 * @param int    $post_id  The translation.
	 * @param string $taxonomy The taxonomy.
	 * @return bool Whether a run() recorded it; false outside one.
	 */
	public static function fail( int $post_id, string $taxonomy ): bool {
		$key = get_current_blog_id() . ':' . $post_id;

		if ( ! isset( self::$runs[ $key ] ) ) {
			return false;
		}

		self::$failed[ $key ][ $taxonomy ] = true;

		return true;
	}

	/**
	 * In a run(), give $post_id $taxonomy's copied terms without core's replace, whose own read of the old terms would
	 * delete a term written since: append them, then remove only the insert's proven placeholder, each checked by a read.
	 * Other terms are kept (recorded) and nothing is written; beside the placeholder they also fail, as a failed read does.
	 *
	 * @param int        $post_id  The translation.
	 * @param string     $taxonomy The taxonomy.
	 * @param array<int> $term_ids Copied term IDs.
	 * @return array<mixed>|\WP_Error|null Null outside a run (the caller replaces); [] when kept; a WP_Error when a read
	 *                                      failed, other terms are beside the placeholder, the terms did not land, the
	 *                                      placeholder stayed or other terms are kept where an earlier run's copy failed.
	 */
	public static function set_terms( int $post_id, string $taxonomy, array $term_ids ): array|\WP_Error|null {
		$key = get_current_blog_id() . ':' . $post_id;

		if ( ! isset( self::$runs[ $key ] ) ) {
			return null;
		}

		global $wpdb;
		$held = self::$runs[ $key ]['held'];

		if ( true === $held || ! $wpdb instanceof \wpdb ) {
			self::$runs[ $key ]['kept']['taxonomy_terms'] = true;

			return [];
		}

		$read  = static fn(): ?array => self::terms_in( $wpdb, $post_id, $held['row'], $taxonomy );
		$found = $read();

		if ( null === $found ) {
			return self::not_copied( $key, $taxonomy );
		}

		// Written since run() read it: a person's terms; beside the placeholder they may be a partial copy, never proven whole.
		if ( [] !== $found['other'] ) {
			$fails                         = [] !== $found['defaults'] || isset( self::$failed[ $key ][ $taxonomy ] );
			$run                           = self::$runs[ $key ];
			$run['kept']['taxonomy_terms'] = true;

			if ( $fails ) {
				$run['reported']['taxonomy_terms'] = true;
			}

			self::$runs[ $key ] = $run;

			return $fails ? self::not_copied( $key, $taxonomy ) : [];
		}

		$placeholder = array_diff( $found['defaults'], $term_ids );
		$assigned    = wp_set_object_terms( $post_id, $term_ids, $taxonomy, true );

		// Core skips a term deleted since and leaves its insert unchecked: read the result back.
		$found = is_array( $assigned ) && [] !== $assigned ? $read() : null;

		if ( null === $found || [] !== array_diff( $term_ids, $found['other'], $found['defaults'] ) ) {
			return self::not_copied( $key, $taxonomy );
		}

		$drop = array_values( array_diff( $found['defaults'], $term_ids ) );

		// A term beyond the copy where a placeholder is or was (written since the first read, or the placeholder swapped
		// by a set_object_terms listener such as TermAssignmentFilter): not proven, kept and reported as a mixed taxonomy.
		if ( ( [] !== $drop || [] !== $placeholder ) && [] !== array_diff( $found['other'], $term_ids ) ) {
			$run                               = self::$runs[ $key ];
			$run['kept']['taxonomy_terms']     = true;
			$run['reported']['taxonomy_terms'] = true;
			self::$runs[ $key ]                = $run;

			return self::not_copied( $key, $taxonomy );
		}

		if ( [] !== $drop ) {
			$removed = wp_remove_object_terms( $post_id, $drop, $taxonomy );

			// True does not prove it gone (a deleted_term_relationships listener may add it back); false may be a rerun.
			$after = is_wp_error( $removed ) ? null : $read();

			if ( null === $after || [] !== array_intersect( $drop, $after['defaults'] ) ) {
				return self::not_copied( $key, $taxonomy );
			}
		}

		unset( self::$failed[ $key ][ $taxonomy ] );

		return $term_ids;
	}

	/**
	 * The redo's term copy failure, recorded for a later run; the caller reports the step as failed.
	 *
	 * @param string $key      "blog:post".
	 * @param string $taxonomy The taxonomy.
	 * @return \WP_Error
	 */
	private static function not_copied( string $key, string $taxonomy ): \WP_Error {
		self::$failed[ $key ][ $taxonomy ] = true;

		return new \WP_Error( 'perflocale_terms_not_copied', sprintf( 'The %s terms were not copied, or the default term stayed.', $taxonomy ) );
	}

	/**
	 * Whether a post has a featured image row, its type and status, and which taxonomies hold other terms than the
	 * placeholder, alone or beside it, from the tables; null when a read failed or the type or status is unknown.
	 *
	 * @param int $post_id Post.
	 * @return array{image: bool, taxonomies: array<string, true>, mixed: array<string, true>, row: array{type: string, status: string}}|null
	 */
	private static function held_by( int $post_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// The sealed insert row while a redo runs; a term-only write cannot change it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have written it.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_type, post_status FROM %i WHERE ID = %d', $wpdb->posts, $post_id ), ARRAY_A );

		if ( ! is_array( $row ) || '' !== self::db_error( $wpdb ) || ! is_string( $row['post_type'] ?? null ) || '' === $row['post_type'] || ! is_string( $row['post_status'] ?? null ) || '' === $row['post_status'] ) {
			return null;
		}

		$row = [
			'type'   => $row['post_type'],
			'status' => $row['post_status'],
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have written it.
		$image = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = '_thumbnail_id' LIMIT 1", $wpdb->postmeta, $post_id ), ARRAY_A );

		if ( ! is_array( $image ) || '' !== self::db_error( $wpdb ) ) {
			return null;
		}

		$defaults = self::insert_defaults( $wpdb, $post_id, $row );

		if ( null === $defaults ) {
			return null;
		}

		$other = array_filter( $defaults, static fn( array $found ): bool => [] !== $found['other'] );

		return [
			'image'      => [] !== $image,
			'taxonomies' => array_fill_keys( array_keys( array_filter( $other, static fn( array $found ): bool => [] === $found['defaults'] ) ), true ),
			'mixed'      => array_fill_keys( array_keys( array_filter( $other, static fn( array $found ): bool => [] !== $found['defaults'] ) ), true ),
			'row'        => $row,
		];
	}

	/**
	 * One taxonomy's insert defaults and other term IDs on a post; null when the read failed.
	 *
	 * @param \wpdb                               $wpdb     Database.
	 * @param int                                 $post_id  Post.
	 * @param array{type: string, status: string} $row      Its type and status, from its row.
	 * @param string                              $taxonomy The taxonomy.
	 * @return array{defaults: array<int, int>, other: array<int, int>}|null
	 */
	private static function terms_in( \wpdb $wpdb, int $post_id, array $row, string $taxonomy ): ?array {
		$found = self::insert_defaults( $wpdb, $post_id, $row, $taxonomy );

		return null === $found ? null : $found[ $taxonomy ] ?? [
			'defaults' => [],
			'other'    => [],
		];
	}

	/**
	 * By taxonomy (all, or $only) a post has terms in: the term IDs wp_insert_post() gave it on its own ('defaults')
	 * and every other term ID ('other'); null when the read failed.
	 *
	 * @param \wpdb                               $wpdb    Database.
	 * @param int                                 $post_id Post.
	 * @param array{type: string, status: string} $row     Its type and status, from its row.
	 * @param string|null                         $only    One taxonomy.
	 * @return array<string, array{defaults: array<int, int>, other: array<int, int>}>|null
	 */
	private static function insert_defaults( \wpdb $wpdb, int $post_id, array $row, ?string $only = null ): ?array {
		$sql = null === $only
			? $wpdb->prepare( 'SELECT tt.term_id, tt.taxonomy FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id )
			: $wpdb->prepare( 'SELECT tt.term_id, tt.taxonomy FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, $only );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Another request may have written it; prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) || '' !== self::db_error( $wpdb ) ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $term ) {
			if ( ! is_string( $term['taxonomy'] ?? null ) ) {
				continue;
			}

			$tax     = $term['taxonomy'];
			$term_id = is_numeric( $term['term_id'] ?? null ) ? (int) $term['term_id'] : 0;
			$found   = $out[ $tax ] ?? [
				'defaults' => [],
				'other'    => [],
			];

			$found[ CreationMark::is_insert_default( $row['type'], $row['status'], $tax, $term_id ) ? 'defaults' : 'other' ][] = $term_id;
			$out[ $tax ] = $found;
		}

		return $out;
	}

	/**
	 * The last query's error ('' when it succeeded).
	 *
	 * @phpstan-impure
	 * @param \wpdb $wpdb Database.
	 * @return string
	 */
	private static function db_error( \wpdb $wpdb ): string {
		return $wpdb->last_error;
	}
}
