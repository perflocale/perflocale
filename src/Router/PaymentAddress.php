<?php
/**
 * Language in the addresses handed to a payment service.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only when a payment callback's address is built (LanguageRouter::language_route()).
 *
 * @internal
 */
final class PaymentAddress {

	/**
	 * Whether the address names the page's language: not a default language that a bare address already means (folder mode with
	 * the default's folder hidden, query mode), whatever a cookie or browser says.
	 *
	 * @return bool
	 */
	public static function names_language(): bool {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->settings();
		$mode     = $settings->get_url_mode();

		if ( 'query' !== $mode && ( 'subdirectory' !== $mode || ! $settings->hide_default_prefix() ) ) {
			return true;
		}

		$router = $plugin->router();

		return $router->get_current_slug() !== ( $router->get_default_language()->slug ?? null );
	}
}
