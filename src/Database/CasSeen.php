<?php
/**
 * One row as RowCas observed it.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fingerprints of a row's columns (server-read, or computed for byte-stable values this request wrote) and its values.
 *
 * Fingerprint per column: ['null'], ['int', n], ['hex', HEX] or ['md5', length, md5]; null: unknown (re-observe first).
 *
 * @phpstan-type Fp array{0: 'null'}|array{0: 'int', 1: int}|array{0: 'hex', 1: string}|array{0: 'md5', 1: int, 2: string}
 * @since 1.0.8.1
 */
final class CasSeen {

	/**
	 * Seen row.
	 *
	 * @param array<string, int|string>        $key Key column values.
	 * @param array<string, array<int, int|string>|null> $fp  Fingerprint per column.
	 * @phpstan-param array<string, Fp|null> $fp
	 * @param array<string, mixed>             $row Values as read (or written); a column not fetched is absent.
	 */
	public function __construct( public readonly array $key, public readonly array $fp, public readonly array $row ) {}

	/**
	 * A column's value as read or written.
	 *
	 * @param string $column Column.
	 * @return mixed Null for NULL or not fetched.
	 */
	public function value( string $column ): mixed {
		return $this->row[ $column ] ?? null;
	}

	/**
	 * Whether the column's fingerprint is known (a write may guard it).
	 *
	 * @param string $column Column.
	 * @return bool
	 */
	public function knows( string $column ): bool {
		return isset( $this->fp[ $column ] );
	}
}
