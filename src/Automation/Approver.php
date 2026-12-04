<?php
/**
 * Who approves held Content ReSync updates.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Automation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The approver check of every review decision ({@see ChangeService::decision_refusal()}). Loaded on first use.
 *
 * @since 1.0.8.1
 */
final class Approver {

	/**
	 * Whether the current user approves held updates: perflocale_approve_translations, a site administrator or a
	 * super admin (never locked out by a role editor that removed the capability).
	 *
	 * @return bool
	 */
	public static function current(): bool {
		return current_user_can( 'perflocale_approve_translations' ) || current_user_can( 'manage_options' ) || is_super_admin();
	}
}
