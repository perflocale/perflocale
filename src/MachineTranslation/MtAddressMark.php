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
 * address whose mark verifies. The mark (HMAC with wp_salt) is written when a super admin or WP-CLI saves the address.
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
	 */
	private const PROVIDERS = [
		'libretranslate'  => [ 'mt_libre_url', 'mt_libre_api_key' ],
		'external_agency' => [ 'mt_agency_url', 'mt_agency_api_key' ],
		'microsoft'       => [ 'mt_microsoft_endpoint', 'mt_microsoft_api_key' ],
	];

	/**
	 * The marks after a save, judged inside the settings lock against the stored row.
	 *
	 * A super admin or WP-CLI marks each address the save carries; any other actor drops the mark of an address it changes.
	 *
	 * @param array<string, mixed> $current   Stored settings.
	 * @param array<string, mixed> $sanitized The update's values, after the address rules.
	 * @return array<string, mixed> $sanitized, with the marks when they changed.
	 */
	public static function on_save( array $current, array $sanitized ): array {
		$stored  = is_array( $current[ self::SETTING ] ?? null ) ? $current[ self::SETTING ] : [];
		$marks   = $stored;
		$trusted = ( defined( 'WP_CLI' ) && WP_CLI ) || is_super_admin();

		foreach ( self::PROVIDERS as $provider => [ $url_key ] ) {
			if ( ! array_key_exists( $url_key, $sanitized ) ) {
				continue;
			}

			$url = is_string( $sanitized[ $url_key ] ) ? $sanitized[ $url_key ] : '';

			if ( $trusted && '' !== trim( $url ) ) {
				$marks[ $provider ] = self::mark( $provider, $url );
			} elseif ( $sanitized[ $url_key ] !== ( $current[ $url_key ] ?? '' ) ) {
				unset( $marks[ $provider ] );
			}
		}

		if ( $marks !== $stored ) {
			$sanitized[ self::SETTING ] = $marks;
		}

		return $sanitized;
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

		// The Microsoft endpoint has no constant: only a network admin's save confirms it.
		if ( '' === $constant ) {
			return sprintf(
				/* translators: %1$s: provider name */
				__( 'Machine translation refused: the network supplies the %1$s API key, and the %1$s endpoint of this site was not saved by a network admin. Ask a network admin to save it in the Machine Translation settings of this site.', 'perflocale' ),
				$name
			);
		}

		return sprintf(
			/* translators: 1: provider name, 2: constant name */
			__( 'Machine translation refused: the network supplies the %1$s API key, and the %1$s URL of this site was not saved by a network admin. Ask a network admin to save the URL in the Machine Translation settings of this site, or to define %2$s.', 'perflocale' ),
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
