<?php
/**
 * Translation reads that tell "no links" from "not read".
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

use PerfLocale\Enum\ObjectType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The group repository with a tri-state translations read, for decisions a failed read must not widen.
 * Loaded on first use only (coupon restriction lists).
 *
 * @since 1.0.8.3
 */
class KnownTranslationReads extends TranslationGroupRepository {

	/**
	 * Whether a SELECT failed since the last known_translations() began.
	 *
	 * @var bool
	 */
	private bool $read_failed = false;

	/**
	 * An object's translation links: the list, [] when read and none, or null when a read failed (nothing was cached).
	 *
	 * @param int        $object_id Object ID.
	 * @param ObjectType $type      Object type.
	 * @return array<mixed>|null
	 */
	public function known_translations( int $object_id, ObjectType $type ): ?array {
		$this->read_failed = false;
		$links             = $this->get_translations( $object_id, $type );

		// A link list comes from one successful SELECT; only [] is ambiguous (get_translations() answers [] on a failure).
		return [] === $links && $this->read_failed() ? null : $links;
	}

	/**
	 * Whether a SELECT failed since known_translations() began (a method: static analysis cannot see select_rows() set it).
	 *
	 * @return bool
	 */
	private function read_failed(): bool {
		return $this->read_failed;
	}

	/**
	 * The parent's read, noting a failure.
	 *
	 * @param string|null $sql Prepared SELECT.
	 * @return array<\stdClass>|null
	 */
	protected function select_rows( ?string $sql ): ?array {
		$rows = parent::select_rows( $sql );

		if ( null === $rows ) {
			$this->note_failed_read();
		}

		return $rows;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function note_failed_read(): void {
		$this->read_failed = true;
	}
}
