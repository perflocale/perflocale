<?php
/**
 * The one-time notice that suggests placing the language switcher.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Plugin;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cold: loaded on PerfLocale's own screens and by its two admin-post actions only.
 *
 * @since 1.0.8.1
 * @internal
 */
final class SwitcherNotice {

	/** The admin-post action of "Show it after the site title". */
	public const ACTION_ON = 'perflocale_switcher_after_title';

	/** The admin-post action of Dismiss. */
	public const ACTION_DISMISS = 'perflocale_switcher_notice_dismiss';

	/** User meta `<prefix><blog id>`: this user dismissed the notice on that blog (SiteCleanup repeats the literal). */
	public const DISMISSED_META_PREFIX = 'perflocale_switcher_notice_';

	/** Query arg set when the button's save was refused. */
	private const FAILED_ARG = 'perflocale_switcher_failed';

	/**
	 * `admin_notices` on a PerfLocale screen.
	 *
	 * @param string $page The screen's page slug.
	 * @return void
	 */
	public static function admin_notices( string $page ): void {
		$plugin = Plugin::get_instance();

		if ( ! self::shown( $plugin->settings(), count( $plugin->lang_repo()->get_active() ) ) ) {
			return;
		}

		$failed = isset( $_GET[ self::FAILED_ARG ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.

		echo self::html( $page, wp_is_block_theme(), $failed ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escapes.
	}

	/**
	 * Whether the notice shows: a manager, auto insert off, two languages or more, no menu or widget switcher, not dismissed.
	 *
	 * @param Settings $settings Settings.
	 * @param int      $active   Active languages.
	 * @return bool
	 */
	public static function shown( Settings $settings, int $active ): bool {
		return $active >= 2
			&& current_user_can( 'manage_options' )
			&& ! $settings->get( 'switcher_auto_insert', false )
			&& [] === (array) $settings->get( 'switcher_menu_locations', [] )
			&& '' === get_user_meta( get_current_user_id(), self::DISMISSED_META_PREFIX . get_current_blog_id(), true )
			&& false === is_active_widget( false, false, 'perflocale_switcher' );
	}

	/**
	 * The notice; the button only on a block theme (Block Hooks need block templates).
	 *
	 * @param string $page        The screen's page slug, where the forms return.
	 * @param bool   $block_theme Whether the active theme is a block theme.
	 * @param bool   $failed      Whether the last save was refused.
	 * @return string
	 */
	public static function html( string $page, bool $block_theme, bool $failed ): string {
		$links = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener">%2$s</a> | <a href="%3$s" target="_blank" rel="noopener">%4$s</a>',
			esc_url( 'https://perflocale.com/docs/language-switcher/#classic-menus' ),
			esc_html__( 'Add it to a menu', 'perflocale' ),
			esc_url( 'https://perflocale.com/docs/language-switcher/#gutenberg-block' ),
			esc_html__( 'Use the block or shortcode', 'perflocale' )
		);
		$on    = $block_theme ? '<button type="submit" form="perflocale-switcher-on" class="button button-primary">' . esc_html__( 'Show it after the site title', 'perflocale' ) . '</button> ' : '';
		$error = $failed ? '<p>' . esc_html__( 'The setting could not be saved. Try again.', 'perflocale' ) . '</p>' : '';

		return '<div class="notice notice-info"><p>' . esc_html__( 'Show the language switcher on your site.', 'perflocale' ) . '</p>' . $error
			. '<p>' . $on . $links . ' | <button type="submit" form="perflocale-switcher-dismiss" class="button-link">' . esc_html__( 'Dismiss', 'perflocale' ) . '</button></p>'
			. ( $block_theme ? self::form( 'perflocale-switcher-on', self::ACTION_ON, $page ) : '' )
			. self::form( 'perflocale-switcher-dismiss', self::ACTION_DISMISS, $page ) . '</div>';
	}

	/**
	 * A hidden form a button posts through form="".
	 *
	 * @param string $id     Form id.
	 * @param string $action admin-post action, also the nonce action.
	 * @param string $page   Page slug to return to.
	 * @return string
	 */
	private static function form( string $id, string $action, string $page ): string {
		return sprintf(
			'<form id="%1$s" method="post" action="%2$s" hidden><input type="hidden" name="action" value="%3$s">'
			. '<input type="hidden" name="page" value="%4$s"><input type="hidden" name="_wpnonce" value="%5$s"></form>',
			esc_attr( $id ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action ),
			esc_attr( $page ),
			esc_attr( wp_create_nonce( $action ) )
		);
	}

	/**
	 * POST only (admin-post.php): turn auto insert on, then back to the screen.
	 *
	 * @return void
	 */
	public static function handle_on(): void {
		$page = self::verified( self::ACTION_ON );
		$back = admin_url( 'admin.php?page=' . $page );

		// A second press saves nothing: update() is false then, but not refused.
		if ( ! Plugin::get_instance()->settings()->update( [ 'switcher_auto_insert' => true ] ) && ! Settings::last_update_was_noop() ) {
			$back = add_query_arg( [ self::FAILED_ARG => '1' ], $back );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * POST only (admin-post.php): hide the notice for this user on this blog, then back to the screen.
	 *
	 * @return void
	 */
	public static function handle_dismiss(): void {
		$page = self::verified( self::ACTION_DISMISS );

		update_user_meta( get_current_user_id(), self::DISMISSED_META_PREFIX . get_current_blog_id(), '1' );

		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	/**
	 * Stop unless this is a POST with $action's body nonce from a manager (a GET goes back); the PerfLocale page to return to.
	 *
	 * @param string $action admin-post action.
	 * @return string
	 */
	private static function verified( string $action ): string {
		// Capability first, then POST only; a nonce in an address never acts.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		$post = PostGate::is_post();

		// phpcs:disable WordPress.Security.NonceVerification -- Verified below; a GET only goes back.
		if ( $post ) {
			$page = isset( $_POST['page'] ) && is_string( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : '';
		} else {
			$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		}

		$page  = str_starts_with( $page, 'perflocale' ) ? $page : 'perflocale';
		$nonce = ! isset( $_GET['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ?? null ) ? sanitize_key( $_POST['_wpnonce'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- A nonce has no slashes.
		// phpcs:enable WordPress.Security.NonceVerification

		// Nothing acts on a GET: back to the screen the notice is on.
		if ( ! $post ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . $page ), 303 );
			exit;
		}

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403, 'back_link' => true ] );
		}

		return $page;
	}
}
