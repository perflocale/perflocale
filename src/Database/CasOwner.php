<?php
/**
 * The target lock a RowCas write must own.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

use PerfLocale\Concurrency\Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A lock renewed right before each write; its row value then guards the statement itself.
 *
 * @since 1.0.8.1
 */
final class CasOwner {

	/**
	 * The lock row value the last renew wrote; null while not owned.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private ?array $row = null;

	/**
	 * Owner.
	 *
	 * @param string $lock     Lock name.
	 * @param int    $ttl      Seconds per renew.
	 * @param bool   $put_back Whether a lost lock may be regained (only to put back this request's own write).
	 */
	private function __construct( public readonly string $lock, public readonly int $ttl, public readonly bool $put_back ) {}

	/**
	 * A target lock.
	 *
	 * @param string $lock     Lock name.
	 * @param int    $ttl      Seconds per renew.
	 * @param bool   $put_back Whether a lost lock may be regained (put-backs only, never a forward write).
	 * @return self
	 */
	public static function target( string $lock, int $ttl, bool $put_back = false ): self {
		return new self( $lock, $ttl, $put_back );
	}

	/**
	 * Renew (or, for a put-back, regain) the lock now; also before a side effect outside RowCas (link flag, post write).
	 *
	 * @return bool Whether this request owns it; false: write nothing.
	 */
	public function renew(): bool {
		$this->row = null;
		RowCas::count( 'renew' );

		if ( '' === $this->lock || ! ( Lock::renew( $this->lock, $this->ttl ) || ( $this->put_back && Lock::regain( $this->lock, $this->ttl ) ) ) ) {
			return false;
		}

		$this->row = Lock::row( $this->lock );

		return null !== $this->row;
	}

	/**
	 * Option name and value the last renew wrote, for the statement's EXISTS guard.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public function guard_row(): ?array {
		return $this->row;
	}
}
