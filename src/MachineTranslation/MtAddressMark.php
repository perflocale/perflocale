<?php
/**
 * Multisite: which LibreTranslate, agency or Microsoft Translator address may receive a provider key the network supplies.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Settings;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A network-supplied key (env, constant or Connectors) goes only to an address from a constant or env, or to a stored
 * address whose mark verifies. The mark (HMAC with wp_salt) is written when a super admin types the address on the
 * settings screen or ticks its box there; no other save writes one.
 *
 * @since 1.0.8.1
 */
final class MtAddressMark {

	/**
	 * Settings key holding provider id => mark; secret class, so never exported or imported.
	 */
	public const SETTING = 'mt_address_auth';

	/**
	 * Provider id => [address setting, key setting].
	 *
	 * @internal Also SettingsPage.
	 */
	public const PROVIDERS = [
		'libretranslate'  => [ 'mt_libre_url', 'mt_libre_api_key' ],
		'external_agency' => [ 'mt_agency_url', 'mt_agency_api_key' ],
		'microsoft'       => [ 'mt_microsoft_endpoint', 'mt_microsoft_api_key' ],
	];

	/**
	 * Whether the last save carried a box for an address that is no longer the stored one.
	 *
	 * @var bool
	 */
	private static bool $box_unfit = false;

	/**
	 * The marks after a save, judged inside the settings lock against the stored row.
	 *
	 * A changed address loses its mark. $allow marks one for a super admin: typed and stored by this save, or its box
	 * ticked while the address stored is the one the box was printed for.
	 *
	 * @param array<string, mixed>       $current   Stored settings.
	 * @param array<string, mixed>       $sanitized The update's values, after the address rules.
	 * @param array<array-key, mixed>    $allow     Provider id => true (typed on the screen) or the posted box value; anything else marks nothing.
	 * @return array<string, mixed> $sanitized, with the marks when they changed.
	 */
	public static function on_save( array $current, array $sanitized, array $allow = [] ): array {
		$stored   = is_array( $current[ self::SETTING ] ?? null ) ? $current[ self::SETTING ] : [];
		$marks    = $stored;
		$approver = [] !== $allow && self::approver();

		self::$box_unfit = false;

		foreach ( self::PROVIDERS as $provider => [ $url_key ] ) {
			$saved = array_key_exists( $url_key, $sanitized );
			$was   = $current[ $url_key ] ?? '';
			$now   = $saved ? $sanitized[ $url_key ] : $was;
			$by    = $allow[ $provider ] ?? false;

			if ( $now !== $was ) {
				unset( $marks[ $provider ] );
			}

			if ( ! $approver || ! is_string( $now ) || '' === trim( $now ) ) {
				continue;
			}

			if ( ( true === $by && $saved ) || ( is_string( $by ) && hash_equals( self::box_value( $provider, $now ), $by ) ) ) {
				$marks[ $provider ] = self::mark( $provider, $now );
			} elseif ( is_string( $by ) ) {
				self::$box_unfit = true;
			}
		}

		if ( $marks !== $stored ) {
			$sanitized[ self::SETTING ] = $marks;
		}

		return $sanitized;
	}

	/**
	 * Whether the last save carried a box for an address that is no longer the stored one: it approved nothing.
	 *
	 * @param bool|null $set An earlier answer to put back (SettingsWriter).
	 * @return bool
	 */
	public static function box_unfit( ?bool $set = null ): bool {
		return self::$box_unfit = $set ?? self::$box_unfit;
	}

	/**
	 * The host the box names, or '' when it could mislead: a user part, or anything but ASCII name or IP characters.
	 *
	 * @param string $url Address as stored.
	 * @return string
	 */
	public static function box_host( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		$host  = is_array( $parts ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ? (string) ( $parts['host'] ?? '' ) : '';

		return 1 === preg_match( '/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])$/iD', $host ) ? $host : '';
	}

	/**
	 * The value of the box that approves the stored address, or '' when none is printed: nothing is held back, the user is
	 * no super admin, or the host cannot be named (box_host()).
	 *
	 * @param Settings $settings    Settings.
	 * @param string   $provider_id Provider id.
	 * @return string
	 */
	public static function box( Settings $settings, string $provider_id ): string {
		$url = isset( self::PROVIDERS[ $provider_id ] ) ? $settings->get( self::PROVIDERS[ $provider_id ][0], '' ) : '';

		return is_string( $url ) && '' !== self::box_host( $url ) && '' !== self::refusal( $settings, $provider_id, '' ) && self::approver() ? self::box_value( $provider_id, $url ) : '';
	}

	/**
	 * A box's value: it holds for this user, site, provider and address only.
	 *
	 * @param string $provider_id Provider id.
	 * @param string $url         Address as stored.
	 * @return string
	 */
	private static function box_value( string $provider_id, string $url ): string {
		return StateHash::keyed( wp_salt( 'nonce' ), 'perflocale-mt-address-allow', (string) get_current_blog_id(), (string) get_current_user_id(), $provider_id, $url );
	}

	/**
	 * Whether the current user is in the network's super admin list; an unread list is no (is_super_admin() falls back to "admin").
	 *
	 * @return bool
	 */
	private static function approver(): bool {
		require_once dirname( __DIR__ ) . '/Admin/SiteHealth/GeoDatabase.php';

		return true === \PerfLocale\Admin\SiteHealth\GeoDatabase::super_admin_read();
	}

	/**
	 * Why a request of this provider must not be sent, or '' when it may.
	 *
	 * @param Settings $settings    Settings.
	 * @param string   $provider_id Provider id.
	 * @param string   $name        Provider name for the message.
	 * @return string
	 */
	public static function refusal( Settings $settings, string $provider_id, string $name ): string {
		if ( ! isset( self::PROVIDERS[ $provider_id ] ) || ! is_multisite() ) {
			return '';
		}

		[ $url_key, $key_setting ] = self::PROVIDERS[ $provider_id ];

		if ( ! $settings->is_overridden( $key_setting ) || $settings->is_overridden( $url_key ) ) {
			return '';
		}

		$url = $settings->get( $url_key, '' );

		// An empty Microsoft endpoint is Microsoft's global host, not an address a site chose.
		if ( 'microsoft' === $provider_id && '' === $url ) {
			return '';
		}

		$marks = $settings->get( self::SETTING, [] );
		$mark  = is_array( $marks ) && is_string( $marks[ $provider_id ] ?? null ) ? $marks[ $provider_id ] : '';

		if ( is_string( $url ) && '' !== $mark && hash_equals( self::mark( $provider_id, $url ), $mark ) ) {
			return '';
		}

		$constant = $settings->get_constant_name( $url_key );

		// The Microsoft endpoint has no constant: only a network admin on the settings screen approves it.
		if ( '' === $constant ) {
			return sprintf(
				/* translators: %1$s: provider name */
				__( 'Machine translation refused: the network supplies the %1$s API key, but a network admin has not confirmed the %1$s endpoint saved on this site. To fix it, a network admin opens Settings → Integrations → Machine Translation on this site, ticks the box under the endpoint and saves.', 'perflocale' ),
				$name
			);
		}

		return sprintf(
			/* translators: 1: provider name, 2: constant name */
			__( 'Machine translation refused: the network supplies the %1$s API key, but a network admin has not confirmed the %1$s URL saved on this site. To fix it, a network admin opens Settings → Integrations → Machine Translation on this site, ticks the box under the URL and saves, or the network defines %2$s.', 'perflocale' ),
			$name,
			$constant
		);
	}

	/**
	 * Providers whose stored address would be refused now (Site Health): provider id => [name, URL constant].
	 *
	 * @param Settings $settings Settings.
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function unconfirmed( Settings $settings ): array {
		$out   = [];
		$names = [
			'libretranslate'  => 'LibreTranslate',
			'external_agency' => 'External Agency',
			'microsoft'       => 'Microsoft Translator',
		];

		foreach ( $names as $provider_id => $name ) {
			$url = $settings->get( self::PROVIDERS[ $provider_id ][0], '' );

			// A provider with no address sends nothing, so it has nothing to confirm.
			if ( is_string( $url ) && '' !== trim( $url ) && '' !== self::refusal( $settings, $provider_id, $name ) ) {
				$out[ $provider_id ] = [ $name, $settings->get_constant_name( self::PROVIDERS[ $provider_id ][0] ) ];
			}
		}

		return $out;
	}

	/**
	 * The mark of an address on this site.
	 *
	 * @param string $provider_id Provider id.
	 * @param string $url         Address as stored.
	 * @return string
	 */
	private static function mark( string $provider_id, string $url ): string {
		return StateHash::keyed( wp_salt( 'auth' ), 'perflocale-mt-address', (string) get_current_blog_id(), $provider_id, rtrim( trim( $url ), '/' ) );
	}
}
