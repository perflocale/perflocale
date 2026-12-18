<?php
/**
 * Merge import: the site rows whose stored hash is not their columns' hash, read once per import.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Admin;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Repository\StringRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded on a Merge's first strings row that its hash lookup misses. One keyset pass over the strings table keeps the
 * rows stored under another hash, keyed by their columns' hash; a file row's hash then names its candidates, which one
 * read by id confirms byte for byte. No switch-over state is trusted: a row can be stored under another hash at any id.
 */
final class ImportStringIdentity {

	/** Rows per pass read. */
	private const PAGE = 500;

	/** Most rows the map holds; past it each miss reads its (domain, context) group instead (exact, slower). */
	public const CAP = 50000;

	/**
	 * Columns' hash => ids stored under another hash; null until the pass ran.
	 *
	 * @var array<string, list<int>>|null
	 */
	private ?array $map = null;

	/**
	 * A pass read failed (a cancelled one included): every later miss answers null (a failed read is never "none").
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * The pass passed CAP rows: misses use $fallback.
	 *
	 * @var bool
	 */
	private bool $over = false;

	/**
	 * Set up for one import's strings table.
	 *
	 * @param string   $table    The strings table.
	 * @param \Closure $fallback The per-row group read (file row => id, 0 or null), used past CAP.
	 * @phpstan-param \Closure(array<string, mixed>): (int|null) $fallback
	 */
	public function __construct( private string $table, private \Closure $fallback ) {}

	/**
	 * The site row holding the file row's identity under another hash: its id, 0 for none, null when a read failed.
	 *
	 * @param array<string, mixed> $row  The file row (domain, context, original).
	 * @param string               $hash The row's computed hash (the importer's original_hash).
	 * @return int|null
	 */
	public function holder( array $row, string $hash ): ?int {
		if ( null === $this->map && ! $this->failed && ! $this->over ) {
			$this->pass();
		}

		if ( $this->failed ) {
			return null;
		}

		if ( $this->over ) {
			return ( $this->fallback )( $row );
		}

		$ids = $this->map[ $hash ] ?? [];

		return [] === $ids ? 0 : $this->confirm( $row, $ids );
	}

	/**
	 * Read every row by id, a page at a time, and keep those stored under another hash.
	 *
	 * @return void
	 */
	private function pass(): void {
		$wpdb  = Typed::wpdb();
		$map   = [];
		$count = 0;
		$after = 0;

		do {
			$read = Readback::select( $wpdb, $wpdb->prepare( 'SELECT id, domain, context, original, original_hash FROM %i WHERE id > %d ORDER BY id LIMIT %d', $this->table, $after, self::PAGE ) );

			if ( null === $read ) {
				$this->failed = true;

				return;
			}

			foreach ( $read as $r ) {
				$after = Typed::int( $r['id'] ?? null );
				$own   = StringRepository::compute_hash( Typed::str( $r['domain'] ?? '' ), Typed::str( $r['context'] ?? '' ), Typed::str( $r['original'] ?? '' ) );

				if ( Typed::str( $r['original_hash'] ?? '' ) !== $own ) {
					$map[ $own ][] = $after;
					++$count;
				}
			}

			if ( $count > self::CAP ) {
				$this->over = true;
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- One line per import.
				error_log( sprintf( 'PerfLocale import: more than %d strings are stored under another hash; the Merge reads each new string by its text.', self::CAP ) );

				return;
			}

			ImportLock::heartbeat();
			$full = self::PAGE === count( $read );
		} while ( $full );

		$this->map = $map;
	}

	/**
	 * Of the candidates, the byte-equal row under its own hash, else the lowest id; 0 when none still matches.
	 *
	 * @param array<string, mixed> $row The file row.
	 * @param int[]                $ids Candidate ids.
	 * @return int|null Null when the read failed.
	 */
	private function confirm( array $row, array $ids ): ?int {
		$wpdb = Typed::wpdb();

		[ $domain, $context, $text ] = [ Typed::str( $row['domain'] ?? '' ), Typed::str( $row['context'] ?? '' ), Typed::str( $row['original'] ?? '' ) ];

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One %d per id.
		$found = Readback::select( $wpdb, $wpdb->prepare( 'SELECT id, domain, context, original, original_hash FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id', $this->table, ...$ids ) );

		if ( null === $found ) {
			return null;
		}

		$hash  = StringRepository::compute_hash( $domain, $context, $text );
		$first = 0;

		foreach ( $found as $held ) {
			// A row holding the empty hash is never a candidate (ruling 72b6).
			if ( '' === Typed::str( $held['original_hash'] ?? null ) || Typed::str( $held['domain'] ?? null ) !== $domain || Typed::str( $held['context'] ?? null ) !== $context || Typed::str( $held['original'] ?? null ) !== $text ) {
				continue;
			}

			if ( Typed::str( $held['original_hash'] ?? null ) === $hash ) {
				return Typed::int( $held['id'] ?? null );
			}

			$first = 0 === $first ? Typed::int( $held['id'] ?? null ) : $first;
		}

		return $first;
	}
}
