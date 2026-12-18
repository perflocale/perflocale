<?php
/**
 * Capability checks for a saved user id, loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A saved user id that no longer exists holds no rights.
 *
 * Core's user_can() makes a missing id the anonymous user, whose has_cap() asks is_super_admin( 0 ): the current user.
 */
final class StoredUser {

	/**
	 * Whether the saved user exists and holds the capability.
	 *
	 * @since 1.0.8.3
	 * @param int    $user_id    Saved user id.
	 * @param string $capability Capability.
	 * @param mixed  ...$args    Object id and other capability args.
	 * @return bool
	 */
	public static function can( int $user_id, string $capability, mixed ...$args ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		// Only multisite lends a missing id rights (has_cap()'s super admin rule); single site gives it none.
		if ( is_multisite() && false === get_userdata( $user_id ) ) {
			return false;
		}

		return user_can( $user_id, $capability, ...$args );
	}
}
