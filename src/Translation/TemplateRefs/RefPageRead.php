<?php
/**
 * One typed read of a page of posts with their translation link.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Straight to the tables, never get_post(): only a clean read of no row proves a post gone.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-type PageRow array{id: int, type: string, status: string, content: string, language_id: int|null, group_id: int|null}
 */
final class RefPageRead {

	/**
	 * The posts by id; an id missing from the answer has no row (GONE). Null when the read failed or a post has two links.
	 *
	 * @since 1.0.8.1
	 * @param array<int|string> $ids Post ids.
	 * @return array<int, PageRow>|null
	 */
	public static function page( array $ids ): ?array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return [];
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in holds only %d placeholders.
		$sql = $wpdb->prepare(
			"SELECT p.ID, p.post_type, p.post_status, p.post_content, l.language_id, l.group_id FROM %i p LEFT JOIN %i l ON l.object_id = p.ID AND l.type = %s WHERE p.ID IN ($in) ORDER BY p.ID",
			array_merge( [ $wpdb->posts, Schema::table( 'translation_links' ), 'post' ], $ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			$id = is_numeric( $row['ID'] ?? null ) ? (int) $row['ID'] : 0;

			// Two links for one post: which language it is in is not known.
			if ( $id <= 0 || isset( $out[ $id ] ) || ! is_string( $row['post_type'] ?? null ) || ! is_string( $row['post_status'] ?? null ) || ! is_string( $row['post_content'] ?? null ) ) {
				return null;
			}

			$out[ $id ] = [
				'id'          => $id,
				'type'        => $row['post_type'],
				'status'      => $row['post_status'],
				'content'     => $row['post_content'],
				'language_id' => is_numeric( $row['language_id'] ?? null ) ? (int) $row['language_id'] : null,
				'group_id'    => is_numeric( $row['group_id'] ?? null ) ? (int) $row['group_id'] : null,
			];
		}

		return $out;
	}

	/**
	 * A translation group's posts: language id => post id. Null when the read failed or a language has two posts.
	 *
	 * @since 1.0.8.1
	 * @param int $group_id Group id.
	 * @return array<int, int>|null
	 */
	public static function members( int $group_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT object_id, language_id FROM %i WHERE group_id = %d AND type = %s ORDER BY object_id', Schema::table( 'translation_links' ), $group_id, 'post' );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			$id       = is_numeric( $row['object_id'] ?? null ) ? (int) $row['object_id'] : 0;
			$language = is_numeric( $row['language_id'] ?? null ) ? (int) $row['language_id'] : 0;

			if ( $id <= 0 || $language <= 0 || isset( $out[ $language ] ) ) {
				return null;
			}

			$out[ $language ] = $id;
		}

		return $out;
	}
}
