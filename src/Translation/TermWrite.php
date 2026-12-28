<?php
/**
 * A translation run's write to a term: only over what the run read there.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Readback;
use PerfLocale\MachineTranslation\ExpectedWrite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Name and description through wp_update_term(), each only while it holds what was read before the provider call; a
 * field someone saved since stays. ExpectedWrite binds core's own UPDATEs, as for posts.
 *
 * @internal
 * @since 1.0.8.3
 *
 * @phpstan-type Row array{tt_id: string, name: string, slug: string, description: string, parent: string}
 */
final class TermWrite {

	/**
	 * A term as stored, past every cache.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Taxonomy.
	 * @return Row|null Null when it is gone or could not be read.
	 */
	public static function read( int $term_id, string $taxonomy ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT tt.term_taxonomy_id AS tt_id, t.name, t.slug, tt.description, tt.parent FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE t.term_id = %d AND tt.taxonomy = %s', $wpdb->terms, $wpdb->term_taxonomy, $term_id, $taxonomy );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows || 1 !== count( $rows ) ) {
			return null;
		}

		$text = static fn( string $column ): string => \PerfLocale\Util\Scalar::str( $rows[0][ $column ] ?? '' );

		return [
			'tt_id'       => $text( 'tt_id' ),
			'name'        => $text( 'name' ),
			'slug'        => $text( 'slug' ),
			'description' => $text( 'description' ),
			'parent'      => $text( 'parent' ),
		];
	}

	/**
	 * Write the fields that still hold what $seen holds.
	 *
	 * @param int                                       $term_id  Term.
	 * @param string                                    $taxonomy Taxonomy.
	 * @param array{name?: string, description?: string} $fields   New values, unslashed.
	 * @param array<string, string>                     $seen     read() before the provider call.
	 * @return array{saved: list<string>, kept: list<string>, failed: list<string>}|\WP_Error|null Fields written, left as
	 *                                          someone saved them, and not stored; core's refusal; null when unread.
	 */
	public static function apply( int $term_id, string $taxonomy, array $fields, array $seen ): array|\WP_Error|null {
		$saved = [];
		$left  = array_keys( $fields );

		// Twice: a slug or description saved between the read and core's UPDATE stops it once.
		for ( $try = 0; $try < 2; $try++ ) {
			$now = self::read( $term_id, $taxonomy );

			if ( null === $now ) {
				return null;
			}

			$write = array_filter( $fields, static fn( string $field ): bool => $now[ $field ] === ( $seen[ $field ] ?? null ), ARRAY_FILTER_USE_KEY );

			if ( [] === $write ) {
				return [
					'saved'  => [],
					'kept'   => array_keys( $fields ),
					'failed' => [],
				];
			}

			$sent = self::send( $term_id, $taxonomy, $write, $now );

			if ( $sent instanceof \WP_Error ) {
				return $sent;
			}

			// Core splits a term two taxonomies share and goes on with its new id.
			$term_id = $sent['term_id'];
			$after   = self::read( $term_id, $taxonomy );

			if ( null === $after ) {
				return null;
			}

			$saved = array_values( array_filter( array_keys( $write ), static fn( string $field ): bool => $after[ $field ] === ( $sent[ $field ] ?? null ) ) );
			$left  = array_filter( array_keys( $write ), static fn( string $field ): bool => $after[ $field ] !== ( $sent[ $field ] ?? null ) && $after[ $field ] === $now[ $field ] );

			if ( [] === $left ) {
				break;
			}

			// Written already: the next try leaves them.
			$seen = array_merge( $seen, array_intersect_key( $after, array_flip( $saved ) ) );
		}

		return [
			'saved'  => $saved,
			'kept'   => array_values( array_diff( array_keys( $fields ), $saved, $left ) ),
			'failed' => array_values( $left ),
		];
	}

	/**
	 * One wp_update_term() whose two UPDATEs match the term only as $now holds it.
	 *
	 * @param int                   $term_id  Term.
	 * @param string                $taxonomy Taxonomy.
	 * @param array<string, string> $write    New values, unslashed.
	 * @param array<string, string> $now      read().
	 * @phpstan-param array{name?: string, description?: string} $write
	 * @phpstan-param Row           $now
	 * @return array{term_id: int, name?: string, description?: string}|\WP_Error The name and description as core sent
	 *                                                                            them, and the id core wrote to.
	 */
	private static function send( int $term_id, string $taxonomy, array $write, array $now ): array|\WP_Error {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$sent  = [];
		$bound = [
			$wpdb->terms         => [ 'term_id', (string) $term_id, ExpectedWrite::holds( 'name', $now['name'] ) . ' AND ' . ExpectedWrite::holds( 'slug', $now['slug'] ) ],
			$wpdb->term_taxonomy => [ 'term_taxonomy_id', $now['tt_id'], ExpectedWrite::holds( 'description', $now['description'] ) . ' AND `parent` = ' . (int) $now['parent'] ],
		];

		// On a charset MD5() cannot compare, core's UPDATE goes as it is, right after the read (as for posts).
		if ( null !== ExpectedWrite::unbound_charset() || ExpectedWrite::converts( $wpdb->terms, [ 'name', 'slug' ] ) || ExpectedWrite::converts( $wpdb->term_taxonomy, [ 'description' ] ) ) {
			$bound = [];
		}

		$query   = ExpectedWrite::level();
		$filter  = ExpectedWrite::level( 'wp_update_term_data' );
		$bind    = static function ( $sql ) use ( $bound, $query, $term_id ) {
			if ( ! is_string( $sql ) || ! ExpectedWrite::at( $query ) ) {
				return $sql;
			}

			foreach ( $bound as $table => [ $key, $id, $condition ] ) {
				$head = 'UPDATE `' . $table . '` SET ';

				if ( str_starts_with( ltrim( $sql ), $head ) ) {
					// Another row: core split a shared term. Its children's rows pass; the term's new row waits for the next try.
					if ( 1 === preg_match( '/ WHERE `' . $key . "` = '?(\d+)'?\s*\z/", $sql, $row ) && $row[1] !== $id ) {
						return 'term_taxonomy_id' === $key ? $sql : '';
					}

					$with = ExpectedWrite::bind( $sql, $head, [ ' WHERE `' . $key . '` = ' . $id, ' WHERE `' . $key . "` = '" . $id . "'" ], $condition );

					if ( null === $with ) {
						ExpectedWrite::refused( sprintf( 'the translation of term %d', $term_id ) );
					}

					return $with ?? '';
				}
			}

			return $sql;
		};
		$capture = static function ( $data, $id = 0, $tax = '', $args = [] ) use ( $filter, &$sent ) {
			if ( ExpectedWrite::at( $filter ) && is_array( $data ) && is_array( $args ) ) {
				$sent = [
					'name'        => \PerfLocale\Util\Scalar::str( $data['name'] ?? '' ),
					'description' => \PerfLocale\Util\Scalar::str( wp_unslash( $args['description'] ?? '' ) ),
				];
			}

			return $data;
		};

		// wp_update_term() writes back every field it reads: the stored term, not this request's copy.
		wp_cache_delete( $term_id, 'terms' );
		add_filter( 'query', $bind, PHP_INT_MAX );
		add_filter( 'wp_update_term_data', $capture, PHP_INT_MAX, 4 );

		try {
			$result = wp_update_term( $term_id, $taxonomy, wp_slash( $write ) );
		} finally {
			remove_filter( 'query', $bind, PHP_INT_MAX );
			remove_filter( 'wp_update_term_data', $capture, PHP_INT_MAX );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$out = [ 'term_id' => \PerfLocale\Util\Scalar::int( $result['term_id'] ?? $term_id ) ];

		if ( isset( $sent['name'], $sent['description'] ) ) {
			$out['name']        = $sent['name'];
			$out['description'] = $sent['description'];
		}

		return $out;
	}
}
