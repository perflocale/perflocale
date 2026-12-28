<?php
/**
 * WP-admin Dashboard widget: translation overview at a glance.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget with the active languages and translation coverage.
 */
final class DashboardWidget {

	private const WIDGET_ID = 'perflocale_dashboard_overview';

	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Registers the dashboard-setup hook.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_dashboard_setup', [ $this, 'maybe_add_widget' ] );
	}

	/**
	 * Adds the widget when the setting is on and the user may manage languages.
	 *
	 * @return void
	 */
	public function maybe_add_widget(): void {
		if ( ! (bool) $this->settings->get( 'dashboard_widget_enabled', false ) ) {
			return;
		}

		if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'PerfLocale', 'perflocale' ),
			[ $this, 'render' ]
		);
	}

	/**
	 * Render the widget body (the markup is View\WidgetView's).
	 *
	 * @return void
	 */
	public function render(): void {
		( new View\WidgetView( $this->settings ) )->render();
	}
}
