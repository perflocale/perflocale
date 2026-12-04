<?php
/**
 * Column specs of the two tables RowCas writes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every column of resync_state or pending_changes with its kind; pinned against SchemaWrites by a unit test.
 *
 * @since 1.0.8.1
 */
final class CasTable {

	public const INT   = 'int';
	public const DATE  = 'date';
	public const SHORT = 'short';
	public const LONG  = 'long';

	/**
	 * Spec.
	 *
	 * @param string                                                            $name    Table name without prefix.
	 * @param list<literal-string>                                              $key     Columns of the row's unique key.
	 * @param array<literal-string, array{0: string, 1: bool, 2: int, 3: bool}> $columns Kind, nullable, width, CHAR (trailing spaces cut).
	 */
	private function __construct( public readonly string $name, public readonly array $key, public readonly array $columns ) {}

	/**
	 * The resync_state table.
	 *
	 * @return self
	 */
	public static function state(): self {
		return new self(
			'resync_state',
			[ 'translation_id', 'object_type' ],
			[
				'id'                      => [ self::INT, false, 0, false ],
				'translation_id'          => [ self::INT, false, 0, false ],
				'source_id'               => [ self::INT, false, 0, false ],
				'language_id'             => [ self::INT, false, 0, false ],
				'base_id'                 => [ self::INT, false, 0, false ],
				'prev_base_id'            => [ self::INT, false, 0, false ],
				'source_hash'             => [ self::SHORT, false, 64, true ],
				'fields_hash'             => [ self::SHORT, false, 64, true ],
				'translation_hash'        => [ self::SHORT, false, 64, true ],
				'translation_fields_hash' => [ self::SHORT, false, 64, true ],
				'how'                     => [ self::SHORT, false, 20, false ],
				'base_quality'            => [ self::SHORT, false, 20, false ],
				'complete'                => [ self::INT, false, 0, false ],
				'fields_owned'            => [ self::LONG, false, 0, false ],
				'fields_unknown'          => [ self::LONG, false, 0, false ],
				'block_map'               => [ self::LONG, false, 0, false ],
				'intent'                  => [ self::LONG, false, 0, false ],
				'intent_at'               => [ self::DATE, true, 0, false ],
				'synced_at'               => [ self::DATE, false, 0, false ],
				'object_type'             => [ self::SHORT, false, 20, false ],
			]
		);
	}

	/**
	 * The pending_changes table.
	 *
	 * @return self
	 */
	public static function pending(): self {
		return new self(
			'pending_changes',
			[ 'id' ],
			[
				'id'              => [ self::INT, false, 0, false ],
				'area'            => [ self::SHORT, false, 32, false ],
				'object_type'     => [ self::SHORT, false, 20, false ],
				'object_id'       => [ self::INT, false, 0, false ],
				'source_id'       => [ self::INT, false, 0, false ],
				'language_id'     => [ self::INT, false, 0, false ],
				'origin'          => [ self::SHORT, false, 20, false ],
				'trigger_name'    => [ self::SHORT, false, 32, false ],
				'job_id'          => [ self::SHORT, false, 36, true ],
				'user_id'         => [ self::INT, false, 0, false ],
				'actor'           => [ self::SHORT, false, 8, false ],
				'decision'        => [ self::SHORT, false, 20, false ],
				'reason'          => [ self::SHORT, false, 40, false ],
				'status'          => [ self::SHORT, false, 20, false ],
				'payload'         => [ self::LONG, false, 0, false ],
				'summary'         => [ self::LONG, false, 0, false ],
				'base_hash'       => [ self::SHORT, false, 64, true ],
				'result_hash'     => [ self::SHORT, false, 64, true ],
				'result_status'   => [ self::SHORT, false, 20, false ],
				'result_modified' => [ self::DATE, true, 0, false ],
				'previous'        => [ self::LONG, true, 0, false ],
				'created_at'      => [ self::DATE, false, 0, false ],
				'decided_at'      => [ self::DATE, true, 0, false ],
				'decided_by'      => [ self::INT, false, 0, false ],
			]
		);
	}

	/**
	 * Prefixed table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return Schema::table( $this->name );
	}

	/**
	 * This spec's own name of a caller's column (RowCas builds SQL only from these), or null when the table has none.
	 *
	 * @param int|string $column Column.
	 * @return literal-string|null
	 */
	public function column( int|string $column ): ?string {
		foreach ( array_keys( $this->columns ) as $name ) {
			if ( $name === $column ) {
				return $name;
			}
		}

		return null;
	}

	/**
	 * Whether a key column is one RowCas may never set (`id` or the unique key).
	 *
	 * @param string $column Column.
	 * @return bool
	 */
	public function fixed( string $column ): bool {
		return 'id' === $column || in_array( $column, $this->key, true );
	}
}
