<?php
/**
 * Account mails in the recipient's language: profile language, else the default language's locale.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Mail;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A locale window around one covered mail: on the front end get_locale() is the visitor's language, which core uses
 * for a recipient without a profile language. Cold: PSR-4 fallback, loaded by the first UserMailHooks callback.
 *
 * @since 1.0.8.1
 */
final class UserMailLocale {

	/**
	 * Update fields an account change's own save carries (the new password hash, the new email).
	 */
	private const MARK_KEYS = [
		'user_pass'  => 1,
		'user_email' => 1,
	];

	/**
	 * Whether a window is open.
	 *
	 * @var bool
	 */
	private static bool $open = false;

	/**
	 * The open window's locale.
	 *
	 * @var string
	 */
	private static string $target = '';

	/**
	 * Whether switch_to_locale() pushed a frame for the window (false: nothing to pop).
	 *
	 * @var bool
	 */
	private static bool $pushed = false;

	/**
	 * Whether the `locale` filter holds the target (no frame pushed, get_locale() differs).
	 *
	 * @var bool
	 */
	private static bool $held = false;

	/**
	 * Whether the router language is overridden.
	 *
	 * @var bool
	 */
	private static bool $routed = false;

	/**
	 * Router language before the window.
	 *
	 * @var object|null
	 */
	private static ?object $previous = null;

	/**
	 * Whether the shutdown safety net is registered.
	 *
	 * @var bool
	 */
	private static bool $net = false;

	/**
	 * A flow waiting for its user row save (core switches right after it): context, id, and the key login or the
	 * account-change values the save must carry.
	 *
	 * @var array{context?: string, id?: int, login?: string, armed?: bool, mark?: array<string, mixed>}
	 */
	private static array $pending = [];

	/**
	 * Account-change mails not built yet ('password', 'email').
	 *
	 * @var array<string, true>
	 */
	private static array $changes = [];

	/**
	 * Password reset (send_retrieve_password_email): open after the key is saved.
	 *
	 * @param mixed $send  Whether core sends it.
	 * @param mixed $login The login.
	 * @param mixed $user  The recipient.
	 * @return mixed $send unchanged.
	 */
	public static function reset_send( mixed $send, mixed $login = '', mixed $user = null ): mixed {
		unset( $login );
		self::key_flow( 'password_reset', (bool) $send, $user );

		return $send;
	}

	/**
	 * New-user mail to the user (wp_send_new_user_notification_to_user): open after the key is saved.
	 *
	 * @param mixed $send Whether core sends it.
	 * @param mixed $user The new user.
	 * @return mixed $send unchanged.
	 */
	public static function new_user_send( mixed $send, mixed $user = null ): mixed {
		self::key_flow( 'new_user', true === $send, $user );

		return $send;
	}

	/**
	 * New-user mail to the site admin (wp_send_new_user_notification_to_admin): core's recipient is the user with the
	 * admin email.
	 *
	 * @param mixed $send Whether core sends it.
	 * @param mixed $user The new user.
	 * @return mixed $send unchanged.
	 */
	public static function admin_send( mixed $send, mixed $user = null ): mixed {
		unset( $user );
		self::close();
		self::$pending = [];

		if ( true === $send ) {
			$admin_email = get_option( 'admin_email' );
			$admin       = is_string( $admin_email ) ? get_user_by( 'email', $admin_email ) : false;
			self::open( 'new_user_admin', $admin instanceof \WP_User ? $admin : null );
		}

		return $send;
	}

	/**
	 * The reset key of the pending flow is being saved (retrieve_password_key).
	 *
	 * @param mixed $login The login.
	 * @return void
	 */
	public static function key_made( mixed $login = '' ): void {
		if ( isset( self::$pending['login'] ) && self::$pending['login'] === $login ) {
			self::$pending['armed'] = true;
		}
	}

	/**
	 * Password change notice (send_password_change_email).
	 *
	 * @param mixed $send     Whether core sends it.
	 * @param mixed $user     The user before the update.
	 * @param mixed $userdata The update.
	 * @return mixed $send unchanged.
	 */
	public static function password_change_send( mixed $send, mixed $user = null, mixed $userdata = null ): mixed {
		self::change( 'password', $send, $user, $userdata );

		return $send;
	}

	/**
	 * Email change notice (send_email_change_email).
	 *
	 * @param mixed $send     Whether core sends it.
	 * @param mixed $user     The user before the update.
	 * @param mixed $userdata The update.
	 * @return mixed $send unchanged.
	 */
	public static function email_change_send( mixed $send, mixed $user = null, mixed $userdata = null ): mixed {
		self::change( 'email', $send, $user, $userdata );

		return $send;
	}

	/**
	 * A user row was saved (profile_update): open the pending flow's window when this is its save.
	 *
	 * @param mixed $user_id  The user.
	 * @param mixed $old      The user before the save.
	 * @param mixed $userdata The data saved.
	 * @return void
	 */
	public static function saved( mixed $user_id = 0, mixed $old = null, mixed $userdata = null ): void {
		unset( $old );
		$p = self::$pending;

		if ( ! isset( $p['context'], $p['id'] ) || ! is_numeric( $user_id ) || (int) $user_id !== $p['id'] ) {
			return;
		}

		if ( isset( $p['login'] ) ) {
			if ( empty( $p['armed'] ) ) {
				return;
			}
		} else {
			// An account change: only the save that carries its new password or email (a failed save leaves it pending).
			foreach ( $p['mark'] ?? [] as $key => $value ) {
				if ( ! is_array( $userdata ) || ( $userdata[ $key ] ?? null ) !== $value ) {
					return;
				}
			}
		}

		self::$pending = [];
		$user          = get_userdata( $p['id'] );

		if ( $user instanceof \WP_User ) {
			self::open( $p['context'], $user );
		}
	}

	/**
	 * Password reset message (retrieve_password_message): core returns before the mail when it is empty.
	 *
	 * @param mixed $message The message.
	 * @return mixed $message unchanged.
	 */
	public static function reset_message( mixed $message = '' ): mixed {
		if ( empty( $message ) ) {
			self::built();
		}

		return $message;
	}

	/**
	 * A covered mail is built (its *_email filter, before wp_mail()): close the window.
	 *
	 * @param mixed $email The mail arguments.
	 * @return mixed $email unchanged.
	 */
	public static function built( mixed $email = null ): mixed {
		self::close();
		self::$pending = [];

		return $email;
	}

	/**
	 * The password change notice is built (password_change_email).
	 *
	 * @param mixed $email The mail arguments.
	 * @return mixed $email unchanged.
	 */
	public static function password_change_built( mixed $email = null ): mixed {
		self::change_built( 'password' );

		return $email;
	}

	/**
	 * The email change notice is built (email_change_email).
	 *
	 * @param mixed $email The mail arguments.
	 * @return mixed $email unchanged.
	 */
	public static function email_change_built( mixed $email = null ): mixed {
		self::change_built( 'email' );

		return $email;
	}

	/**
	 * Comment notifications (comment_post, before core's priority 10): one window in the default language; core
	 * switches to each recipient's profile language inside it.
	 *
	 * @param mixed $comment_id The comment.
	 * @param mixed $approved   Its approval status.
	 * @return void
	 */
	public static function comment_open( mixed $comment_id = 0, mixed $approved = null ): void {
		unset( $comment_id );
		self::close();
		$approved = is_scalar( $approved ) ? (string) $approved : '';

		if ( ( '0' === $approved && get_option( 'moderation_notify' ) ) || ( '1' === $approved && get_option( 'comments_notify' ) ) ) {
			self::open( 'comment', null );
		}
	}

	/**
	 * WooCommerce reset password mail (woocommerce_reset_password_notification, before WooCommerce's priority 10).
	 *
	 * @param mixed $login The login.
	 * @return void
	 */
	public static function wc_reset_open( mixed $login = '' ): void {
		self::close();
		$user = is_string( $login ) && '' !== $login ? get_user_by( 'login', $login ) : false;

		if ( $user instanceof \WP_User ) {
			self::open( 'wc_password_reset', $user );
		}
	}

	/**
	 * WooCommerce new account mail (woocommerce_created_customer_notification, before WooCommerce's priority 10).
	 *
	 * @param mixed $customer_id The new customer.
	 * @return void
	 */
	public static function wc_new_account_open( mixed $customer_id = 0 ): void {
		self::close();
		$user = is_numeric( $customer_id ) ? get_userdata( (int) $customer_id ) : false;

		if ( $user instanceof \WP_User ) {
			self::open( 'wc_new_account', $user );
		}
	}

	/**
	 * The window's locale for get_locale() while no frame could be pushed.
	 *
	 * @param mixed $locale The locale so far.
	 * @return mixed
	 */
	public static function hold( mixed $locale = '' ): mixed {
		return self::$open && '' !== self::$target ? self::$target : $locale;
	}

	/**
	 * Close the open window: pop only its own frame, put the router language back. Also the shutdown safety net.
	 *
	 * @return void
	 */
	public static function close(): void {
		if ( ! self::$open ) {
			return;
		}

		self::$open = false;

		try {
			if ( self::$pushed ) {
				self::$pushed = false;
				$switcher     = $GLOBALS['wp_locale_switcher'] ?? null;

				// WooCommerce's wc_restore_locale() pops without checking and may have popped this frame already.
				if ( $switcher instanceof \WP_Locale_Switcher && $switcher->get_switched_locale() === self::$target ) {
					restore_previous_locale();
				}
			}
		} finally {
			if ( self::$held ) {
				remove_filter( 'locale', [ self::class, 'hold' ], PHP_INT_MAX );
				self::$held = false;
			}

			self::$target = '';

			if ( self::$routed ) {
				self::$routed   = false;
				$previous       = self::$previous;
				self::$previous = null;
				Plugin::get_instance()->router()->override_current_language( $previous );
			}
		}
	}

	/**
	 * Start a flow that opens after its reset key is saved.
	 *
	 * @param string $context The mail.
	 * @param bool   $send    Whether core sends it.
	 * @param mixed  $user    The recipient.
	 * @return void
	 */
	private static function key_flow( string $context, bool $send, mixed $user ): void {
		self::close();
		self::$pending = [];

		if ( $send && $user instanceof \WP_User ) {
			self::$pending = [
				'context' => $context,
				'id'      => (int) $user->ID,
				'login'   => (string) $user->user_login,
				'armed'   => false,
			];
		}
	}

	/**
	 * Note an account-change mail core will send after the user row is saved.
	 *
	 * @param string $kind     'password' or 'email'.
	 * @param mixed  $send     Whether core sends it.
	 * @param mixed  $user     The user before the update.
	 * @param mixed  $userdata The update.
	 * @return void
	 */
	private static function change( string $kind, mixed $send, mixed $user, mixed $userdata ): void {
		$id = is_array( $user ) && is_numeric( $user['ID'] ?? null ) ? (int) $user['ID'] : 0;

		if ( empty( $send ) || $id <= 0 ) {
			return;
		}

		if ( 'account_change' !== ( self::$pending['context'] ?? '' ) || ( self::$pending['id'] ?? 0 ) !== $id ) {
			self::close();
			self::$changes = [];
			self::$pending = [
				'context' => 'account_change',
				'id'      => $id,
				'mark'    => is_array( $userdata ) ? array_intersect_key( $userdata, self::MARK_KEYS ) : [],
			];
		}

		self::$changes[ $kind ] = true;
	}

	/**
	 * One account-change mail is built: close after the last one.
	 *
	 * @param string $kind 'password' or 'email'.
	 * @return void
	 */
	private static function change_built( string $kind ): void {
		unset( self::$changes[ $kind ] );

		if ( [] === self::$changes ) {
			self::close();
			self::$pending = [];
		}
	}

	/**
	 * Open a window for one mail, when it changes something and the site did not ask for the request language.
	 *
	 * @param string        $context The mail.
	 * @param \WP_User|null $user    The recipient; null for a loop or no user.
	 * @return void
	 */
	private static function open( string $context, ?\WP_User $user ): void {
		self::close();

		try {
			$router = Plugin::get_instance()->router();
		} catch ( \Throwable $e ) {
			unset( $e );
			return;
		}

		$default = $router->get_default_language();
		$profile = null !== $user ? get_user_meta( $user->ID, 'locale', true ) : '';
		$target  = self::installed( [ is_string( $profile ) ? $profile : '', self::field( $default, 'locale' ) ] );

		if ( '' === $target ) {
			return;
		}

		$language = $default;
		foreach ( $router->get_active_languages() as $row ) {
			if ( self::field( $row, 'locale' ) === $target ) {
				$language = $row;
				break;
			}
		}

		$already = determine_locale() === $target;

		if ( $already && get_locale() === $target && self::field( $router->get_current_language(), 'slug' ) === self::field( $language, 'slug' ) ) {
			return;
		}

		/**
		 * Whether a user mail keeps the language of the request that sends it instead of the recipient's.
		 *
		 * @hook perflocale/mail/use_request_language
		 * @since 1.0.8.1
		 *
		 * @param bool          $use_request Default false: the profile language, else the default language.
		 * @param string        $context     password_reset, new_user, new_user_admin, account_change, comment,
		 *                                   wc_password_reset or wc_new_account.
		 * @param \WP_User|null $recipient   The recipient; null for comment notifications or no user.
		 */
		if ( (bool) apply_filters( 'perflocale/mail/use_request_language', false, $context, $user ) ) {
			return;
		}

		self::$open   = true;
		self::$target = $target;
		$done         = false;
		$tried        = false;

		try {
			// Before the router override: core skips a switch to the current locale. False pushed no frame.
			if ( ! $already ) {
				$tried        = true;
				self::$pushed = switch_to_locale( $target );
			}

			self::$previous = $router->override_current_language( $language );
			self::$routed   = true;

			// Already the request's locale (admin: the editor's profile language) but not get_locale(): hold it there.
			if ( ! self::$pushed && $already && get_locale() !== $target ) {
				add_filter( 'locale', [ self::class, 'hold' ], PHP_INT_MAX );
				self::$held = true;
			}

			if ( ! self::$net ) {
				register_shutdown_function( [ self::class, 'close' ] );
				self::$net = true;
			}

			$done = true;
		} finally {
			if ( ! $done ) {
				// A throw from a switch_locale listener comes after the push; close() pops only its own top frame.
				self::$pushed = self::$pushed || $tried;
				self::close();
			}
		}
	}

	/**
	 * The first installed locale of a list, as WP_Locale_Switcher counts them; '' when none is.
	 *
	 * @param string[] $locales Locales, preferred first.
	 * @return string
	 */
	private static function installed( array $locales ): string {
		$installed = array_merge( [ 'en_US' ], get_available_languages() );

		foreach ( $locales as $locale ) {
			if ( '' !== $locale && in_array( $locale, $installed, true ) ) {
				return $locale;
			}
		}

		return '';
	}

	/**
	 * A string field of a language row, '' when missing.
	 *
	 * @param object|null $row  The row.
	 * @param string      $name The field.
	 * @return string
	 */
	private static function field( ?object $row, string $name ): string {
		$value = null !== $row ? ( get_object_vars( $row )[ $name ] ?? null ) : null;

		return is_string( $value ) ? $value : '';
	}
}
