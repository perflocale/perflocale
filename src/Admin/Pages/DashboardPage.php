<?php
/**
 * Dashboard admin page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the PerfLocale dashboard with the translation progress overview.
 */
final class DashboardPage {

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings instance.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Render the dashboard page (the markup is View\DashboardView's).
	 *
	 * @return void
	 */
	public function render(): void {
		( new \PerfLocale\Admin\View\DashboardView( $this->settings ) )->render();
	}

	/**
	 * Drafts, Pending and Outdated (also "published but outdated") count every author's posts: core's edit.php threshold.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function may_see_status( string $post_type ): bool {
		$pto      = get_post_type_object( $post_type );
		$edit_cap = $pto ? ( $pto->cap->edit_posts ?? null ) : null;

		return is_string( $edit_cap ) && current_user_can( $edit_cap );
	}

	/**
	 * Private posts of others that this user may not read, as core's wp_count_posts( $type, 'readable' ) leaves them out:
	 * one rule for the numbers and the lists behind them.
	 *
	 * @param array<int, string> $post_types Post types.
	 * @return array{user: int, hide: array<string, array<int, string>>} `hide`: type => private statuses; [] when all are readable.
	 */
	public static function private_rules( array $post_types ): array {
		$hide = [];

		foreach ( $post_types as $post_type ) {
			$pto = get_post_type_object( $post_type );
			$cap = $pto && ! empty( $pto->map_meta_cap ) ? ( $pto->cap->read_private_posts ?? null ) : null;

			if ( is_string( $cap ) && ! current_user_can( $cap ) ) {
				$hide[ $post_type ] = array_values( array_map( 'strval', get_post_stati( [ 'private' => true ] ) ) );
			}
		}

		return [
			'user' => get_current_user_id(),
			'hide' => $hide,
		];
	}
}
