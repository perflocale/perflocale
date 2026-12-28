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
 *
 * @phpstan-type Mail array{run: string, level: int, pending: array{context?: string, id?: int, login?: string, armed?: bool, mark?: array<string, mixed>}, changes: array<string, true>, target: string, pushed: bool, held: bool, routed: bool, previous: object|null}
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
	 * The functions and actions the mails are sent from.
	 */
	private const RUNS = [ 'retrieve_password', 'wp_new_user_notification', 'wp_update_user', 'comment_post', 'woocommerce_reset_password_notification', 'woocommerce_created_customer_notification' ];

	/**
	 * The mails being built, a mail sent while another is built on top of it, as core stacks locale switches.
	 *
	 * run, level: the function or action it is sent from, and how many of those ran when it began (last()). pending, changes: a flow
	 * waiting for its user row save. target: the window's locale, '' while it has none; pushed: switch_to_locale() pushed a frame;
	 * held: the `locale` filter holds the target; routed: the router is overridden; previous: the router language before.
	 *
	 * @var array<int, Mail>
	 */
	private static array $mails = [];

	/**
	 * Whether the end-of-request safety net is registered.
	 *
	 * @var bool
	 */
	private static bool $net = false;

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
		self::end();

		if ( true === $send ) {
			self::begin();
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
		$i = self::last();

		if ( null !== $i && $login === ( self::$mails[ $i ]['pending']['login'] ?? null ) ) {
			self::$mails[ $i ]['pending']['armed'] = true;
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
		$i = self::last();
		$p = null === $i ? [] : self::$mails[ $i ]['pending'];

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

		self::$mails[ $i ]['pending'] = [];

		$user = get_userdata( $p['id'] );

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
	 * The mail of the running function or action is over: built (its *_email filter, before wp_mail()), sent (the actions, after
	 * priority 10), or left behind by an earlier run that threw (the first hook of a run).
	 *
	 * @param mixed $value The filtered value.
	 * @return mixed $value unchanged.
	 */
	public static function built( mixed $value = null ): mixed {
		self::end();

		return $value;
	}

	/**
	 * As built(), for actions.
	 *
	 * @return void
	 */
	public static function over(): void {
		self::end();
	}

	/**
	 * The password change notice is built (password_change_email).
	 *
	 * @param mixed $email The mail arguments.
	 * @return mixed $email with the site's address filled in.
	 */
	public static function password_change_built( mixed $email = null ): mixed {
		return self::change_built( 'password', $email );
	}

	/**
	 * The email change notice is built (email_change_email).
	 *
	 * @param mixed $email The mail arguments.
	 * @return mixed $email with the site's address filled in.
	 */
	public static function email_change_built( mixed $email = null ): mixed {
		return self::change_built( 'email', $email );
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
		self::end();
		$approved = is_scalar( $approved ) ? (string) $approved : '';

		if ( ( '0' === $approved && get_option( 'moderation_notify' ) ) || ( '1' === $approved && get_option( 'comments_notify' ) ) ) {
			self::begin();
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
		self::end();
		$user = is_string( $login ) && '' !== $login ? get_user_by( 'login', $login ) : false;

		if ( $user instanceof \WP_User ) {
			self::begin();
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
		self::end();
		$user = is_numeric( $customer_id ) ? get_userdata( (int) $customer_id ) : false;

		if ( $user instanceof \WP_User ) {
			self::begin();
			self::open( 'wc_new_account', $user );
		}
	}

	/**
	 * The window's locale for get_locale() while no frame is pushed (a later switch, core's per-recipient one too, wins).
	 *
	 * @param mixed $locale The locale so far.
	 * @return mixed
	 */
	public static function hold( mixed $locale = '' ): mixed {
		foreach ( is_locale_switched() ? [] : array_reverse( self::$mails ) as $mail ) {
			if ( $mail['held'] ) {
				return $mail['target'];
			}
		}

		return $locale;
	}

	/**
	 * The end of the request: close whatever a throw left open.
	 *
	 * @return void
	 */
	public static function close(): void {
		while ( [] !== self::$mails ) {
			self::pop();
		}
	}

	/**
	 * A new mail of the running function or action, on top of the one being built.
	 *
	 * @param array{context?: string, id?: int, login?: string, armed?: bool, mark?: array<string, mixed>} $pending The user row save it waits for, [] for none.
	 * @return void
	 */
	private static function begin( array $pending = [] ): void {
		$run           = self::runs()[0] ?? '';
		self::$mails[] = [
			'run'      => $run,
			'level'    => self::level( $run ),
			'pending'  => $pending,
			'changes'  => [],
			'target'   => '',
			'pushed'   => false,
			'held'     => false,
			'routed'   => false,
			'previous' => null,
		];

		if ( count( self::$mails ) > 1 ) {
			add_filter( 'home_url', [ self::class, 'before_address' ], PHP_INT_MIN );
		}

		if ( ! self::$net ) {
			register_shutdown_function( [ self::class, 'close' ] );
			self::$net = true;
		}
	}

	/**
	 * End the mail of the running function or action, and every mail whose own is over; the one it was sent in goes on.
	 *
	 * @return void
	 */
	private static function end(): void {
		$run = self::runs()[0] ?? '';
		$i   = self::last();

		while ( null !== $i && self::$mails[ $i ]['run'] === $run && self::$mails[ $i ]['level'] >= self::level( $run ) ) {
			self::pop();
			$i = self::last();
		}
	}

	/**
	 * The mail being built now, after closing those above it whose function or action no longer runs (a throw).
	 *
	 * @return int|null Its key in $mails.
	 */
	private static function last(): ?int {
		$i = array_key_last( self::$mails );

		while ( null !== $i && self::level( self::$mails[ $i ]['run'] ) < self::$mails[ $i ]['level'] ) {
			self::pop();
			$i = array_key_last( self::$mails );
		}

		return $i;
	}

	/**
	 * `home_url`, before the language host is put in, only while a mail is built inside another: one that threw is over.
	 *
	 * @param mixed $url The address.
	 * @return mixed $url unchanged.
	 */
	public static function before_address( mixed $url = '' ): mixed {
		self::last();

		return $url;
	}

	/**
	 * The RUNS on PHP's own call stack, innermost first. Not current_filter() or doing_action(): after a caught throw core's list of
	 * running hooks keeps the names for the rest of the request.
	 *
	 * @return list<string>
	 */
	private static function runs(): array {
		$runs = [];

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads which mail is being built; no output, only around a covered mail.
		foreach ( debug_backtrace( 0 ) as $frame ) {
			$name = in_array( $frame['function'], [ 'do_action', 'do_action_ref_array' ], true ) ? $frame['args'][0] ?? '' : $frame['function'];

			// Functions only: WooCommerce's My Account has a method retrieve_password() too.
			if ( ! isset( $frame['class'] ) && in_array( $name, self::RUNS, true ) ) {
				$runs[] = $name;
			}
		}

		return $runs;
	}

	/**
	 * How many runs of a function or action are on the call stack.
	 *
	 * @param string $run One of RUNS, '' for none.
	 * @return int
	 */
	private static function level( string $run ): int {
		return count( array_keys( self::runs(), $run, true ) );
	}

	/**
	 * Close the last mail's window: pop only its own frame, put the router language back. The mail below is as it was.
	 *
	 * @return void
	 */
	private static function pop(): void {
		/** @var Mail $mail Every caller has one open. */
		$mail     = array_pop( self::$mails );
		$switcher = $GLOBALS['wp_locale_switcher'] ?? null;

		try {
			// WooCommerce's wc_restore_locale() pops without checking and may have popped this frame already.
			if ( $mail['pushed'] && $switcher instanceof \WP_Locale_Switcher && $switcher->get_switched_locale() === $mail['target'] ) {
				restore_previous_locale();
			}
		} finally {
			if ( [] === array_filter( array_column( self::$mails, 'held' ) ) ) {
				remove_filter( 'locale', [ self::class, 'hold' ], PHP_INT_MAX );
			}

			if ( count( self::$mails ) < 2 ) {
				remove_filter( 'home_url', [ self::class, 'before_address' ], PHP_INT_MIN );
			}

			if ( $mail['routed'] ) {
				Plugin::get_instance()->router()->override_current_language( $mail['previous'] );
			}
		}

		$below = [] === self::$mails ? null : self::$mails[ array_key_last( self::$mails ) ];

		// The same pop may have taken the frame of the mail below, when both have one locale.
		if ( null !== $below && $below['pushed'] && $switcher instanceof \WP_Locale_Switcher && $switcher->get_switched_locale() !== $below['target'] && self::level( $below['run'] ) >= $below['level'] ) {
			// As open(): core skips a switch to the locale the router's language gives already, and leaves the text.
			$router   = Plugin::get_instance()->router();
			$language = $router->override_current_language( $below['previous'] );

			try {
				switch_to_locale( $below['target'] );
			} finally {
				$router->override_current_language( $language );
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
		self::end();

		if ( $send && $user instanceof \WP_User ) {
			self::begin(
				[
					'context' => $context,
					'id'      => (int) $user->ID,
					'login'   => (string) $user->user_login,
					'armed'   => false,
				]
			);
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

		// The password question comes first; the email one joins it in the same update.
		$i    = self::last();
		$last = null === $i ? null : self::$mails[ $i ];

		if ( 'email' !== $kind || null === $last || 'account_change' !== ( $last['pending']['context'] ?? '' ) || $last['level'] !== self::level( 'wp_update_user' ) || ( $last['pending']['id'] ?? 0 ) !== $id ) {
			self::end();
			self::begin(
				[
					'context' => 'account_change',
					'id'      => $id,
					'mark'    => is_array( $userdata ) ? array_intersect_key( $userdata, self::MARK_KEYS ) : [],
				]
			);
		}

		$i = array_key_last( self::$mails );

		if ( null !== $i ) {
			self::$mails[ $i ]['changes'][ $kind ] = true;
		}
	}

	/**
	 * One account-change mail is built: close after the last one. Core fills in ###SITEURL### after this filter, so it is done here.
	 *
	 * @param string $kind  'password' or 'email'.
	 * @param mixed  $email The mail arguments.
	 * @return mixed
	 */
	private static function change_built( string $kind, mixed $email ): mixed {
		$i = self::last();

		if ( is_array( $email ) && is_string( $email['message'] ?? null ) ) {
			$email['message'] = str_replace( '###SITEURL###', home_url(), $email['message'] );
		}

		if ( null !== $i ) {
			unset( self::$mails[ $i ]['changes'][ $kind ] );

			if ( [] === self::$mails[ $i ]['changes'] ) {
				self::end();
			}
		}

		return $email;
	}

	/**
	 * Note what the window of a mail that is still open did.
	 *
	 * @param int                                                                                       $i   The mail.
	 * @param array{target?: string, pushed?: bool, held?: bool, routed?: bool, previous?: object|null} $did What it did.
	 * @return void
	 */
	private static function note( int $i, array $did ): void {
		if ( isset( self::$mails[ $i ] ) ) {
			self::$mails[ $i ] = array_merge( self::$mails[ $i ], $did );
		}
	}

	/**
	 * Open a window for one mail, when it changes something.
	 *
	 * @param string        $context The mail.
	 * @param \WP_User|null $user    The recipient; null for a loop or no user.
	 * @return void
	 */
	private static function open( string $context, ?\WP_User $user ): void {
		$i = (int) array_key_last( self::$mails );

		try {
			$router = Plugin::get_instance()->router();
		} catch ( \Throwable $e ) {
			unset( $e );
			return;
		}

		$default = $router->get_default_language();
		$profile = null !== $user ? get_user_meta( $user->ID, 'locale', true ) : '';
		$target  = self::installed( [ is_string( $profile ) ? $profile : '', self::field( $default, 'locale' ) ] );

		// The links never use the request's language. Without an installed pack only the text stays as it is.
		$language = $default;
		foreach ( '' !== $target && self::field( $default, 'locale' ) !== $target ? $router->get_active_languages() : [] as $row ) {
			if ( self::field( $row, 'locale' ) === $target ) {
				$language = $row;
				break;
			}
		}

		$keep    = '' === $target;
		$target  = $keep ? get_locale() : $target;
		$already = determine_locale() === $target;

		if ( $already && get_locale() === $target && self::field( $router->get_current_language(), 'slug' ) === self::field( $language, 'slug' ) ) {
			return;
		}

		/**
		 * Whether a user mail's text keeps the language of the request that sends it instead of the recipient's. Its links
		 * use the recipient's or the default language either way.
		 *
		 * @hook perflocale/mail/use_request_language
		 * @since 1.0.8.1
		 *
		 * @param bool          $use_request Default false: the profile language, else the default language.
		 * @param string        $context     password_reset, new_user, new_user_admin, account_change, comment,
		 *                                   wc_password_reset or wc_new_account.
		 * @param \WP_User|null $recipient   The recipient; null for comment notifications or no user.
		 */
		if ( ! $keep && (bool) apply_filters( 'perflocale/mail/use_request_language', false, $context, $user ) ) {
			$target  = get_locale();
			$already = true;
		}

		self::note( $i, [ 'target' => $target ] );
		$done = false;

		try {
			// Before the router override: core skips a switch to the current locale. False pushed no frame; a listener that throws comes
			// after the push, and pop() takes only its own top frame.
			if ( ! $already ) {
				self::note( $i, [ 'pushed' => true ] );
				self::note( $i, [ 'pushed' => switch_to_locale( $target ) ] );
			}

			// Noted first: a listener of the override may throw.
			self::note( $i, [ 'previous' => $router->get_current_language(), 'routed' => true ] );
			$router->override_current_language( $language );

			// Already the request's locale (admin: the editor's profile language) but not get_locale(): hold it there.
			if ( $already && get_locale() !== $target ) {
				self::note( $i, [ 'held' => true ] );
				add_filter( 'locale', [ self::class, 'hold' ], PHP_INT_MAX );
			}

			$done = true;
		} finally {
			if ( ! $done ) {
				self::pop();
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
