<?php
/**
 * Who may send through a provider other than the selected one.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One rule for the REST routes and the queued string job: '' or the selected provider for anyone, another one only for
 * manage_options (it may be paid or send text to a third party the site did not choose).
 *
 * @since 1.0.8.1
 */
final class ProviderChoice {

	/**
	 * Whether the current user may use this provider id.
	 *
	 * @param string $id Sanitized provider id; '' = the selected one.
	 * @return bool
	 */
	public static function allowed( string $id ): bool {
		return '' === $id || current_user_can( 'manage_options' ) || \PerfLocale\Plugin::get_instance()->settings()->get_mt_provider() === $id;
	}
}
