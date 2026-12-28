<?php
/**
 * Hooks that send account mails in the recipient's language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers UserMailLocale's callbacks; that class loads when the first of them fires (PSR-4 fallback).
 *
 * @since 1.0.8.1
 */
final class UserMailHooks {

	/**
	 * Whether register() ran in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Add the hooks once per request. PHP_INT_MAX: a send flag is read after every other filter.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		$m = UserMailLocale::class;
		// The first hook of a run: nothing an earlier one left open (a throw) is still there.
		add_filter( 'lostpassword_user_data', [ $m, 'built' ], PHP_INT_MIN );
		add_filter( 'send_retrieve_password_email', [ $m, 'reset_send' ], PHP_INT_MAX, 3 );
		add_filter( 'retrieve_password_message', [ $m, 'reset_message' ], PHP_INT_MAX );
		add_filter( 'retrieve_password_notification_email', [ $m, 'built' ], PHP_INT_MAX );
		add_filter( 'wp_send_new_user_notification_to_admin', [ $m, 'admin_send' ], PHP_INT_MAX, 2 );
		add_filter( 'wp_new_user_notification_email_admin', [ $m, 'built' ], PHP_INT_MAX );
		add_filter( 'wp_send_new_user_notification_to_user', [ $m, 'new_user_send' ], PHP_INT_MAX, 2 );
		add_filter( 'wp_new_user_notification_email', [ $m, 'built' ], PHP_INT_MAX );
		add_action( 'retrieve_password_key', [ $m, 'key_made' ], PHP_INT_MAX );
		add_filter( 'send_password_change_email', [ $m, 'password_change_send' ], PHP_INT_MAX, 3 );
		add_filter( 'send_email_change_email', [ $m, 'email_change_send' ], PHP_INT_MAX, 3 );
		add_action( 'profile_update', [ $m, 'saved' ], PHP_INT_MAX, 3 );
		add_filter( 'password_change_email', [ $m, 'password_change_built' ], PHP_INT_MAX );
		add_filter( 'email_change_email', [ $m, 'email_change_built' ], PHP_INT_MAX );
		// Core and WooCommerce send these at priority 10.
		add_action( 'comment_post', [ $m, 'over' ], PHP_INT_MIN );
		add_action( 'comment_post', [ $m, 'comment_open' ], 9, 2 );
		add_action( 'comment_post', [ $m, 'over' ], 11 );
		add_action( 'woocommerce_reset_password_notification', [ $m, 'over' ], PHP_INT_MIN );
		add_action( 'woocommerce_reset_password_notification', [ $m, 'wc_reset_open' ], 9 );
		add_action( 'woocommerce_reset_password_notification', [ $m, 'over' ], 11 );
		add_action( 'woocommerce_created_customer_notification', [ $m, 'over' ], PHP_INT_MIN );
		add_action( 'woocommerce_created_customer_notification', [ $m, 'wc_new_account_open' ], 9 );
		add_action( 'woocommerce_created_customer_notification', [ $m, 'over' ], 11 );
	}
}
