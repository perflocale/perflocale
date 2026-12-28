<?php
/**
 * The record of PerfLocale's last automatic write of a translation's text.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post meta on a translation: md5 of the title, content and excerpt PerfLocale last wrote ("<t>:<c>:<e>", '' for a
 * column with no record). A machine translation replaces only columns that still match (TranslationService).
 * Loaded by require_once on write paths only.
 *
 * @since 1.0.8.3
 */
final class WrittenRecord {

	/** The post meta key. */
	public const KEY = '_perflocale_mt_written';

	/** The columns recorded, in the value's order. */
	public const COLUMNS = [ 'post_title', 'post_content', 'post_excerpt' ];

	/**
	 * A translation's record per column (md5, '' for none), read past the cache; null when the read failed.
	 * A value of another shape counts as no record.
	 *
	 * @param int $translation_id Translation post.
	 * @return array<string, string>|null
	 */
	public static function read( int $translation_id ): ?array {
		$read = \PerfLocale\Database\MetaRows::read( $translation_id, self::KEY );

		if ( null === $read ) {
			return null;
		}

		return array_combine( self::COLUMNS, self::parts( $read['rows'][0]['value'] ?? '' ) ?? [ '', '', '' ] );
	}

	/**
	 * A stored value's three parts; null for another shape.
	 *
	 * @param mixed $value Stored value.
	 * @return array{0: string, 1: string, 2: string}|null
	 */
	private static function parts( mixed $value ): ?array {
		return is_string( $value ) && 1 === preg_match( '/^((?:[0-9a-f]{32})?):((?:[0-9a-f]{32})?):((?:[0-9a-f]{32})?)$/D', $value, $m ) ? [ $m[1], $m[2], $m[3] ] : null;
	}

	/**
	 * A stored value after PerfLocale itself changed the content it names; null when it does not name $old (a person's
	 * edit, no content record, another shape), so nothing is to change.
	 *
	 * @param string $raw Stored value.
	 * @param string $old Content before.
	 * @param string $new Content after.
	 * @return string|null
	 */
	public static function rewritten( string $raw, string $old, string $new ): ?string {
		$parts = self::parts( $raw );

		if ( null === $parts || '' === $parts[1] || ! hash_equals( $parts[1], md5( $old ) ) ) {
			return null;
		}

		$parts[1] = md5( $new );

		return implode( ':', $parts );
	}

	/**
	 * Record a write: $columns get the md5 of what the row stores now, the others keep their last record. A failed
	 * read, or a column that does not hold $written's bytes (another save since, or not in $written), records '' (unknown).
	 *
	 * @param int                        $translation_id Translation post.
	 * @param list<string>               $columns        Columns the write wrote.
	 * @param array<string, string>|null $written        The bytes the write sent; null only right after our own insert.
	 * @return void
	 */
	public static function record( int $translation_id, array $columns, ?array $written = null ): void {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row as stored after every save hook.
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_content, post_excerpt FROM %i WHERE ID = %d', $wpdb->posts, $translation_id ), ARRAY_A );
		$row    = is_array( $row ) && '' === $wpdb->last_error ? $row : null;
		$record = self::read( $translation_id ) ?? array_fill_keys( self::COLUMNS, '' );

		foreach ( array_intersect( self::COLUMNS, $columns ) as $column ) {
			$value             = null === $row ? null : ( is_string( $row[ $column ] ?? null ) ? $row[ $column ] : '' );
			$record[ $column ] = null === $value || ( null !== $written && ( $written[ $column ] ?? null ) !== $value ) ? '' : md5( $value );
		}

		\PerfLocale\Database\MetaRows::put( $translation_id, self::KEY, implode( ':', $record ) );
	}

	/**
	 * Why a write of $columns would lose text: 'edited' (a column changed since the record), 'unknown' (no record) or
	 * '' (each matches its record, or has no text and is no recorded title or excerpt).
	 *
	 * @param array<string, string> $stored  Title, content and excerpt as stored.
	 * @param array<string, string> $record  As read().
	 * @param list<string>          $columns Columns the write would replace.
	 * @return string
	 */
	public static function edited( array $stored, array $record, array $columns ): string {
		$why = '';

		foreach ( array_intersect( self::COLUMNS, $columns ) as $column ) {
			$value = $stored[ $column ] ?? '';
			$hash  = $record[ $column ] ?? '';

			// No text holds nothing to lose, but a person who cleared a recorded title or excerpt meant it; an empty
			// content is an empty translation, which the fill exists to fill.
			if ( '' === trim( $value ) && ( '' === $hash || 'post_content' === $column ) ) {
				continue;
			}

			if ( '' === $hash ) {
				$why = '' === $why ? 'unknown' : $why;
			} elseif ( ! hash_equals( $hash, md5( $value ) ) ) {
				$why = 'edited';
			}
		}

		return $why;
	}
}
