<?php
/**
 * The answer of one RowCas write.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `done` means the row holds this write's after-image and this owner's lease stood at that proof (statement, read-back or renew).
 * `failed`: the database rejected the statement and the row read back is as the write found it.
 *
 * @since 1.0.8.1
 */
final class CasResult {

	public const DONE      = 'done';
	public const CHANGED   = 'changed';
	public const UNKNOWN   = 'unknown';
	public const NOT_OWNER = 'not_owner';
	public const REFUSED   = 'refused';
	public const MISSED    = 'missed';
	public const FAILED    = 'failed';

	/**
	 * Result.
	 *
	 * @param string       $status One of the constants.
	 * @param string       $by     For `done`: statement, readback or noop (noop: renewed, the row not read again).
	 * @param CasSeen|null $seen   The row after `done` (for the next write), else the row read back when there was one.
	 */
	public function __construct( public readonly string $status, public readonly string $by = '', public readonly ?CasSeen $seen = null ) {}

	/**
	 * Whether the row holds this write's after-image.
	 *
	 * @return bool
	 */
	public function done(): bool {
		return self::DONE === $this->status;
	}
}
