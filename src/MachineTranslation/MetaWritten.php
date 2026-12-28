<?php
/**
 * The record of the meta values PerfLocale last wrote to a translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post meta on a translation, one row per field: "<kind>:<sha256 of the source value>:<sha256 of the value
 * stored>:<meta key>", kind c (copied) or t (translated). Hashes as ReSync's fields_owned. One row per field, so writers
 * of different fields never overwrite each other. Loaded by require_once on write paths only.
 *
 * @since 1.0.8.3
 */
final class MetaWritten {

	/** The post meta key. */
	public const KEY = '_perflocale_meta_written';

	/** Kind of a value copied from the source. */
	public const COPIED = 'c';

	/** Kind of a value translated (sent or decided by ReSync). */
	public const SENT = 't';

	/** No record for the field. */
	public const NONE = 'none';

	/** The field changed since PerfLocale wrote it: a person's value. */
	public const EDITED = 'edited';

	/** PerfLocale's value, and the source changed since. */
	public const STALE = 'stale';

	/** PerfLocale's copy of the current source. */
	public const COPY = 'copy';

	/** PerfLocale's translation of the current source: nothing to send. */
	public const SETTLED = 'settled';

	/**
	 * Recorded rows per field; a row of another shape is no record.
	 *
	 * @param array<int, string|null> $rows Raw meta_value rows of KEY.
	 * @return array<string, list<array{0: string, 1: string, 2: string}>> Field => [kind, src, out] per row.
	 */
	public static function parse( array $rows ): array {
		$out = [];

		foreach ( $rows as $row ) {
			if ( is_string( $row ) && 1 === preg_match( '/^([ct]):([0-9a-f]{64}):([0-9a-f]{64}):(.+)$/sD', $row, $m ) ) {
				$out[ $m[4] ][] = [ $m[1], $m[2], $m[3] ];
			}
		}

		return $out;
	}

	/**
	 * What a field's record says about its value now.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $entries The field's parsed rows.
	 * @param string                                       $source  The source's value now.
	 * @param string                                       $target  The translation's value now.
	 * @return string NONE, EDITED, STALE, COPY or SETTLED.
	 */
	public static function verdict( array $entries, string $source, string $target ): string {
		if ( [] === $entries ) {
			return self::NONE;
		}

		$now     = [ hash( 'sha256', $source ), hash( 'sha256', $target ) ];
		$verdict = self::EDITED;

		// Two rows for a field (a stop inside put(), or two writes at once): one that matches both values decides.
		foreach ( $entries as [ $kind, $src, $written ] ) {
			if ( $now[1] !== $written ) {
				continue;
			}

			if ( $now[0] !== $src ) {
				$verdict = self::EDITED === $verdict ? self::STALE : $verdict;
			} elseif ( self::SENT === $kind ) {
				return self::SETTLED;
			} else {
				$verdict = self::COPY;
			}
		}

		return $verdict;
	}

	/**
	 * A value as the meta API stores it: the key's sanitize callback may clean it on save (SEO plugins do).
	 *
	 * @param int    $post_id Translation post.
	 * @param string $key     Field.
	 * @param string $value   The value handed to the write.
	 * @return string
	 */
	public static function as_stored( int $post_id, string $key, string $value ): string {
		$stored = sanitize_meta( $key, $value, 'post', (string) get_object_subtype( 'post', $post_id ) );

		return is_scalar( $stored ) ? (string) $stored : $value;
	}

	/**
	 * Record what PerfLocale wrote to fields, from the values read back now; a field that no longer holds the value given
	 * (another save since) or a failed read records nothing, so the field reads as a person's.
	 *
	 * @param int                                                   $post_id Translation post.
	 * @param array<string, array{0: string, 1: string, 2: string}> $writes  Field => [kind, source value, value as stored].
	 * @return void
	 */
	public static function note( int $post_id, array $writes ): void {
		if ( $post_id <= 0 || [] === $writes ) {
			return;
		}

		$now = MetaTranslator::read_rows( $post_id, array_merge( array_map( 'strval', array_keys( $writes ) ), [ self::KEY ] ) );

		if ( null === $now ) {
			return;
		}

		$recorded = self::rows_by_field( $now[ self::KEY ] ?? [] );

		foreach ( $writes as $key => [ $kind, $source, $written ] ) {
			$key  = (string) $key;
			$rows = $now[ $key ] ?? [];

			if ( 1 !== count( $rows ) || ! is_string( $rows[0] ) || maybe_unserialize( $rows[0] ) !== $written ) {
				continue;
			}

			self::put( $post_id, $key, $kind . ':' . hash( 'sha256', $source ) . ':' . hash( 'sha256', $written ) . ':' . $key, $recorded[ $key ] ?? [] );
		}
	}

	/**
	 * Record a ReSync field write as PerfLocale's translation of the base's source values.
	 *
	 * @param int                        $post_id     Translation post.
	 * @param string                     $base_fields The base's `fields` column (the source snapshot the write follows).
	 * @param array<string, string|null> $stored      The fields as the write stored them.
	 * @param array<int, string>         $keys        Fields the write wrote.
	 * @return void
	 */
	public static function note_resync( int $post_id, string $base_fields, array $stored, array $keys ): void {
		$from   = \PerfLocale\Resync\Store::decode_fields( $base_fields )['values'];
		$writes = [];

		foreach ( $keys as $key ) {
			if ( is_string( $from[ $key ] ?? null ) && is_string( $stored[ $key ] ?? null ) ) {
				$writes[ $key ] = [ self::SENT, $from[ $key ], $stored[ $key ] ];
			}
		}

		self::note( $post_id, $writes );
	}

	/**
	 * Record fields copied from a source post as PerfLocale's copies: a single string value on both posts, the same bytes
	 * (a value changed on the way, or written by another plugin, is not PerfLocale's copy).
	 *
	 * @param int                $post_id   Translation post.
	 * @param int                $source_id Post the values were copied from.
	 * @param array<int, string> $keys      Fields copied.
	 * @return void
	 */
	public static function note_copies( int $post_id, int $source_id, array $keys ): void {
		if ( [] === $keys ) {
			return;
		}

		$source = MetaTranslator::read_rows( $source_id, $keys );

		if ( null === $source ) {
			return;
		}

		$writes = [];

		foreach ( $keys as $key ) {
			$rows  = $source[ $key ] ?? [];
			$value = 1 === count( $rows ) && is_string( $rows[0] ) ? maybe_unserialize( $rows[0] ) : null;

			// note() records it only while the translation holds the same bytes.
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$writes[ $key ] = [ self::COPIED, $value, $value ];
			}
		}

		self::note( $post_id, $writes );
	}

	/**
	 * Raw record rows per field, as stored.
	 *
	 * @param array<int, string|null> $rows Raw meta_value rows of KEY.
	 * @return array<string, list<string>>
	 */
	private static function rows_by_field( array $rows ): array {
		$out = [];

		foreach ( $rows as $row ) {
			$field = is_string( $row ) && 1 === preg_match( '/^[ct]:[0-9a-f]{64}:[0-9a-f]{64}:(.+)$/sD', $row, $m ) ? $m[1] : null;

			if ( null !== $field ) {
				$out[ $field ][] = $row;
			}
		}

		return $out;
	}

	/**
	 * Store a field's row, then drop its older rows: a stop between the two leaves both, and the reader takes the one
	 * that matches the value. Run twice, the add makes a twin of the same row, which reads the same.
	 *
	 * @param int                $post_id Translation post.
	 * @param string             $key     Field.
	 * @param string             $row     The new row.
	 * @param array<int, string> $old     The field's rows as read.
	 * @return void
	 */
	private static function put( int $post_id, string $key, string $row, array $old ): void {
		if ( [ $row ] === array_values( array_unique( $old ) ) ) {
			return;
		}

		// wp_slash: the meta API unslashes the value.
		if ( ! in_array( $row, $old, true ) && false === add_post_meta( $post_id, self::KEY, wp_slash( $row ) ) ) {
			return;
		}

		foreach ( array_unique( $old ) as $stale ) {
			if ( $stale !== $row ) {
				delete_post_meta( $post_id, self::KEY, wp_slash( $stale ) );
			}
		}
	}
}
