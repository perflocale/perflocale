<?php
/**
 * One option row read past every cache.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An option row as stored: found (its bytes), absent, or failed. A failed read is never absent (CODING-RULES A).
 */
final class OptionRead {

	/**
	 * A read result.
	 *
	 * @param string|null $bytes  The stored bytes; null when absent or failed.
	 * @param bool        $failed The query failed or reported an error: nothing is known.
	 */
	private function __construct( public readonly ?string $bytes, public readonly bool $failed ) {
	}

	/**
	 * Read one option row of the current blog.
	 *
	 * @param string $option Option name.
	 * @param bool   $locked A locking read (ConnectionGuard::lock_suffix()): inside a transaction it sees the latest row and holds it.
	 * @return self
	 */
	public static function of( string $option, bool $locked = false ): self {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return new self( null, true );
		}

		// One literal statement per lock (SQLite: no FOR UPDATE, see ConnectionGuard::lock_suffix()).
		if ( $locked && ConnectionGuard::applies() ) {
			$sql = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1 FOR UPDATE', $wpdb->options, $option );
		} else {
			$sql = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option );
		}

		// The rows of this statement only: a cancelled read (earlier rows left) or an error is failed, never absent.
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows || count( $rows ) > 1 ) {
			return new self( null, true );
		}

		if ( [] === $rows ) {
			return new self( null, false );
		}

		$bytes = $rows[0]['option_value'] ?? null;

		return is_string( $bytes ) ? new self( $bytes, false ) : new self( null, true );
	}

	/**
	 * Whether the row is proven absent (false when the read failed).
	 *
	 * @return bool
	 */
	public function absent(): bool {
		return ! $this->failed && null === $this->bytes;
	}
}
