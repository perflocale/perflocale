<?php
/**
 * The hard-exclusion floor: values that never travel between languages, whatever a rule or filter says.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The password-hash check of the hard-exclusion floor; the 108x line's HardExclusions supersedes this file.
 */
final class HardExclusions {

	/**
	 * Whether a value is a WordPress password hash (phpass, bcrypt with or without `$wp`, argon2).
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function is_password_hash( mixed $value ): bool {
		if ( ! is_string( $value ) || '' === $value || '$' !== $value[0] || strlen( $value ) > 512 ) {
			return false;
		}

		return 1 === preg_match( '/^(?:\$[PH]\$[.\/0-9A-Za-z]{31}|(?:\$wp)?\$2[aby]\$\d{2}\$[.\/0-9A-Za-z]{53}|(?:\$wp)?\$argon2id?\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+\/]+\$[A-Za-z0-9+\/]+)\z/', $value );
	}
}
