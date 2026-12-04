<?php
/**
 * Settings > URL & Routing domain rows, loaded only by that screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/DomainHost.php';

/**
 * The form's domain rows: each printed row posts its value and the value it was printed with (the set signed as one
 * token). Only a row whose posted bytes differ from the printed ones is a change; DomainGuard applies the changes under
 * the settings lock (compare-and-set per row) and judges the result. Refused when the form is not as printed or a
 * typed value is no host.
 *
 * @since 1.0.8.1
 * @internal
 */
final class DomainRows {

	/** Per-user record of the last refused save: [ redirect id, reason, ...details ]. */
	private const NOTICE = 'perflocale_domain_shared_';

	/**
	 * Changed rows of this request's form: slug => [ canonical host ('' deletes), value it was printed with ].
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private static array $rows = [];

	/**
	 * The last refusal: a DomainGuard reason ([ 'busy' ], [ 'shared', slug, slug, host ], ...) or [ 'invalid', slug,
	 * DomainHost reason ]; [] when none.
	 *
	 * @var array<int, string>
	 */
	private static array $refused = [];

	/**
	 * Whether this request's form is waiting for its write (the next settings update reports its refusal here).
	 *
	 * @var bool
	 */
	private static bool $waiting = false;

	/**
	 * Active language rows read now, past every cache; null when the read failed or did not run as sent.
	 *
	 * @return array<int, object>|null
	 */
	public static function active(): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$rows = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT * FROM %i WHERE is_active = 1 ORDER BY sort_order ASC, id ASC', \PerfLocale\Database\Schema::table( 'languages' ) ) );

		return null === $rows ? null : array_map( static fn( array $row ): object => (object) $row, $rows );
	}

	/**
	 * The active languages and their stored domains for the form, both read now; null when either read failed (the form
	 * then prints no domain inputs).
	 *
	 * @return array{0: array<int, object>, 1: array<string, string>}|null
	 */
	public static function form(): ?array {
		$langs  = self::active();
		$stored = null === $langs ? null : self::stored();

		return null === $langs || null === $stored ? null : [ $langs, $stored ];
	}

	/**
	 * The signature of a printed set of rows (slug => value printed) for this user and site.
	 *
	 * @param array<string, string> $printed Slug => value printed.
	 * @return string
	 */
	public static function token( array $printed ): string {
		ksort( $printed, SORT_STRING );

		return \PerfLocale\Util\StateHash::keyed( wp_salt( 'nonce' ), 'perflocale-domain-rows', (string) get_current_user_id(), (string) get_current_blog_id(), (string) wp_json_encode( $printed ) );
	}

	/**
	 * Submit step: verify the printed set and keep the changed rows for the locked write. The domains are never taken
	 * from the tab values; a refused form also drops the URL mode.
	 *
	 * @param array<string, mixed> $values  Tab values.
	 * @param mixed                $posted  $_POST['language_domains'].
	 * @param mixed                $printed $_POST['language_domains_orig'].
	 * @param mixed                $token   $_POST['language_domains_token'].
	 * @return array<string, mixed>
	 */
	public static function judge( array $values, mixed $posted, mixed $printed, mixed $token ): array {
		self::$rows    = [];
		self::$refused = is_array( $posted ) ? self::take_rows( $posted, $printed, $token ) : [];
		self::$waiting = true;

		unset( $values['language_domains'] );

		if ( [] !== self::$refused ) {
			self::$rows = [];
			unset( $values['url_mode'] );
		}

		return $values;
	}

	/**
	 * The form's changed rows; [] outside the form's write.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function pending(): array {
		return self::$waiting ? self::$rows : [];
	}

	/**
	 * End of the form's write: keep its refusal for the notice; a later update in the same request gets no rows.
	 *
	 * @param array<int, string> $refusal Why the write left the domains and the mode out; [] when it did not.
	 * @return void
	 */
	public static function written( array $refusal ): void {
		if ( self::$waiting && [] === self::$refused ) {
			self::$refused = $refusal;
		}

		self::$waiting = false;
		self::$rows    = [];
	}

	/**
	 * Keep the rows whose posted bytes differ from the printed ones, when every row posted a text value and its printed
	 * value and the token signs that set: [] when kept, else [ 'changed' ] or [ 'invalid', slug, reason ].
	 *
	 * @param array<mixed> $posted  Slug => posted value.
	 * @param mixed        $printed Slug => value printed.
	 * @param mixed        $token   Token of the printed set.
	 * @return array<int, string>
	 */
	private static function take_rows( array $posted, mixed $printed, mixed $token ): array {
		$printed = is_array( $printed ) ? wp_unslash( $printed ) : [];
		$was     = [];

		foreach ( $posted as $slug => $value ) {
			$slug = (string) $slug;

			if ( sanitize_key( $slug ) !== $slug || ! is_string( $value ) || ! is_string( $printed[ $slug ] ?? null ) ) {
				return [ 'changed' ];
			}

			$was[ $slug ] = $printed[ $slug ];
		}

		// The token signs the whole printed set: a row that did not arrive or a rewritten printed value fails it.
		if ( ! is_string( $token ) || ! hash_equals( self::token( $was ), wp_unslash( $token ) ) ) {
			return [ 'changed' ];
		}

		$rows = [];

		foreach ( $posted as $slug => $value ) {
			$slug  = (string) $slug;
			$typed = is_string( $value ) ? wp_unslash( $value ) : null;

			if ( ! is_string( $typed ) ) {
				return [ 'changed' ];
			}

			// Raw bytes: an unchanged row is never parsed or rewritten, so a stored legacy value cannot block a save.
			if ( $typed === $was[ $slug ] ) {
				continue;
			}

			// Only a field submitted empty deletes; any typed text must be a host.
			[ $host, $reason ] = '' === $typed ? [ '', '' ] : DomainHost::parse( $typed );

			if ( null === $host ) {
				return [ 'invalid', $slug, $reason ];
			}

			$rows[ $slug ] = [ $host, $was[ $slug ] ];
		}

		self::$rows = $rows;

		return [];
	}

	/**
	 * The stored domains read now, past every cache; null when the settings row could not be read.
	 *
	 * @return array<string, string>|null
	 */
	private static function stored(): ?array {
		$row      = \PerfLocale\Database\OptionRead::of( 'perflocale_settings' );
		$settings = null === $row->bytes ? [] : maybe_unserialize( $row->bytes );

		if ( $row->failed || ! is_array( $settings ) ) {
			return null;
		}

		$out = [];

		foreach ( is_array( $settings['language_domains'] ?? null ) ? $settings['language_domains'] : [] as $slug => $host ) {
			if ( is_string( $host ) ) {
				$out[ (string) $slug ] = $host;
			}
		}

		return $out;
	}

	/**
	 * Keep the last refusal for this user's next Settings screen; the redirect argument naming it, or ''.
	 * Signed, so the screen shows the plain refusal for a real save whose record is missing and nothing for a forged one.
	 *
	 * @return string
	 */
	public static function redirect_arg(): string {
		if ( [] === self::$refused ) {
			return '';
		}

		$nonce = bin2hex( random_bytes( 6 ) );
		$id    = $nonce . self::mac( $nonce );
		set_transient( self::NOTICE . get_current_user_id(), array_merge( [ $id ], self::$refused ), 10 * MINUTE_IN_SECONDS );

		return $id;
	}

	/**
	 * The notice of the refusal a redirect argument names: '' for an id this site did not sign; its record's line, else
	 * the plain refusal (record not written, unreadable or replaced). Never deleted here (it expires).
	 *
	 * @param string $id Redirect argument.
	 * @return string
	 */
	public static function notice( string $id ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{12}([0-9a-f]{16})$/D', $id, $m ) || ! hash_equals( self::mac( substr( $id, 0, 12 ) ), $m[1] ) ) {
			return '';
		}

		$kept = get_transient( self::NOTICE . get_current_user_id() );
		$kept = is_array( $kept ) && ( $kept[0] ?? null ) === $id ? array_slice( $kept, 1 ) : [];

		if ( [ 'read' ] === $kept ) {
			return __( 'Domains and URL mode not saved: the language list could not be read. Try again. The URL mode and domains were not changed.', 'perflocale' );
		}

		$lang = 'invalid' === ( $kept[0] ?? null ) && is_string( $kept[1] ?? null ) ? \PerfLocale\Plugin::get_instance()->lang_repo()->find_by_slug( $kept[1] ) : null;

		if ( is_object( $lang ) && 'default_port' === ( $kept[2] ?? null ) ) {
			/* translators: %s: language name */
			return sprintf( __( 'Domains and URL mode not saved: the domain entered for %s ends in the default port (:80 or :443). Leave out the port. The URL mode and domains were not changed.', 'perflocale' ), LanguageLabel::get( $lang ) );
		}

		if ( is_object( $lang ) ) {
			/* translators: %s: language name */
			return sprintf( __( 'Domains and URL mode not saved: the domain entered for %s is not a valid host name. Enter it again or leave the field empty to remove it. The URL mode and domains were not changed.', 'perflocale' ), LanguageLabel::get( $lang ) );
		}

		if ( [ 'home_name' ] === $kept ) {
			return __( 'Domains and URL mode not saved: subdomain mode needs a site address with a domain name, and this site\'s address is an IP address or has no valid host name. The URL mode and domains were not changed.', 'perflocale' );
		}

		if ( 'filter' === ( $kept[0] ?? null ) && is_string( $kept[1] ?? null ) && '' !== $kept[1] ) {
			/* translators: %s: reason given by a site's own code */
			return sprintf( __( 'Domains and URL mode not saved: %s The URL mode and domains were not changed.', 'perflocale' ), $kept[1] );
		}

		if ( [ 'changed' ] === $kept ) {
			return __( 'Domains and URL mode not saved: the domains changed after this page was opened, or the form arrived incomplete. Reload the page and try again.', 'perflocale' );
		}

		if ( [ 'busy' ] === $kept ) {
			return __( 'Domains and URL mode not saved: the stored settings could not be read. Try again. The URL mode and domains were not changed.', 'perflocale' );
		}

		$repo  = \PerfLocale\Plugin::get_instance()->lang_repo();
		$first = is_string( $kept[1] ?? null ) ? $repo->find_by_slug( $kept[1] ) : null;
		$other = is_string( $kept[2] ?? null ) ? $repo->find_by_slug( $kept[2] ) : null;

		if ( 'changed' === ( $kept[0] ?? null ) && is_string( $kept[1] ?? null ) && is_object( $other ) && is_string( $kept[3] ?? null ) ) {
			/* translators: 1: domain, 2: language name (or slug when renamed), 3: language name */
			return sprintf( __( 'Domains and URL mode not saved: the domains changed after this page was opened: %1$s, which this page showed for %2$s, is now used by %3$s. Reload the page and try again.', 'perflocale' ), $kept[3], is_object( $first ) ? LanguageLabel::get( $first ) : $kept[1], LanguageLabel::get( $other ) );
		}

		if ( 'default_hidden' === ( $kept[0] ?? null ) && is_object( $first ) && is_object( $other ) && is_string( $kept[3] ?? null ) ) {
			/* translators: 1: language name, 2: domain, 3: default language name */
			return sprintf( __( 'Domains and URL mode not saved: %1$s would take %2$s, the site address that serves the default language %3$s, so %3$s could not be reached. Give %1$s its own domain, or give %3$s one first. The URL mode and domains were not changed.', 'perflocale' ), LanguageLabel::get( $first ), $kept[3], LanguageLabel::get( $other ) );
		}

		if ( 'shared' === ( $kept[0] ?? null ) && is_object( $first ) && is_object( $other ) && is_string( $kept[3] ?? null ) ) {
			/* translators: 1, 2: language names, 3: domain */
			return sprintf( __( 'Domains and URL mode not saved: %1$s and %2$s both use %3$s. Give each language its own domain. The URL mode and domains were not changed.', 'perflocale' ), LanguageLabel::get( $first ), LanguageLabel::get( $other ), $kept[3] );
		}

		return __( 'Domains and URL mode not saved. Try again. The URL mode and domains were not changed.', 'perflocale' );
	}

	/**
	 * The signature of a redirect id for this user and site.
	 *
	 * @param string $nonce Random part.
	 * @return string
	 */
	private static function mac( string $nonce ): string {
		return substr( \PerfLocale\Util\StateHash::keyed( wp_salt( 'nonce' ), 'perflocale-domain-notice', $nonce, (string) get_current_user_id(), (string) get_current_blog_id() ), 0, 16 );
	}
}
