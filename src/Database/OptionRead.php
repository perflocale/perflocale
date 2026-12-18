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
	 * get_option(), with its default confirmed past the caches: core answers a failed read with the default too
	 * (wp-includes/option.php get_option()).
	 *
	 * @param string $option  Option name.
	 * @param mixed  $default Value for an absent row.
	 * @return mixed The value, $default when the row is absent, null when the read failed.
	 */
	public static function value_or_null( string $option, mixed $default ): mixed {
		$value = get_option( $option, $default );

		if ( $value !== $default ) {
			return $value;
		}

		$row = self::of( $option );

		if ( $row->failed ) {
			return null;
		}

		return null === $row->bytes ? $default : maybe_unserialize( $row->bytes );
	}

	/**
	 * Whether the row is proven absent (false when the read failed).
	 *
	 * @return bool
	 */
	public function absent(): bool {
		return ! $this->failed && null === $this->bytes;
	}

	/**
	 * The current blog's stored role map past every cache: [] when the row is absent, null when it is unread or not an
	 * array. Core's WP_Roles has no unread state (class-wp-roles.php get_roles_data()).
	 *
	 * @return array<mixed>|null
	 */
	public static function role_map(): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$row = self::of( $wpdb->get_blog_prefix( get_current_blog_id() ) . 'user_roles' );

		if ( $row->failed ) {
			return null;
		}

		$map = null === $row->bytes ? [] : maybe_unserialize( $row->bytes );

		return is_array( $map ) ? $map : null;
	}
}
