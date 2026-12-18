<?php
/**
 * Microsoft Translator endpoint: the setting and filter, limited to Microsoft hosts.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The host the Microsoft key is sent to: the global host, a geography host or one Azure resource host, over https.
 *
 * @since 1.0.8.2
 */
final class MicrosoftEndpoint {

	public const SETTING = 'mt_microsoft_endpoint';

	public const GLOBAL_HOST = 'api.cognitive.microsofttranslator.com';

	/**
	 * The global and geography hosts of Translator v3 (learn.microsoft.com, "Region support for Azure Translator").
	 */
	private const SERVICE_HOSTS = [
		self::GLOBAL_HOST,
		'api-nam.cognitive.microsofttranslator.com',
		'api-apc.cognitive.microsofttranslator.com',
		'api-eur.cognitive.microsofttranslator.com',
	];

	/**
	 * A resource (custom domain) host: one DNS label before this suffix.
	 */
	private const RESOURCE_SUFFIX = '.cognitiveservices.azure.com';

	/**
	 * The path Microsoft documents for a resource host, which the form also accepts (and drops).
	 */
	private const RESOURCE_PATH = '/translator/text/v3.0';

	/**
	 * The stored form of `$value`: '' (the global host), 'https://<allowed host>', or null when it is not allowed.
	 *
	 * The global host is stored as '', so typing it is no address change (the key stays).
	 *
	 * @param mixed $value Entered or stored value.
	 * @return string|null
	 */
	public static function canonical( mixed $value ): ?string {
		$url = self::allowed_url( $value );

		return 'https://' . self::GLOBAL_HOST === $url ? '' : $url;
	}

	/**
	 * 'https://<allowed host>', '' for an empty value, or null when it is not allowed.
	 *
	 * Decoded and trimmed as a browser reads a URL; only https, an allowed host, and no port, userinfo, query or fragment.
	 *
	 * @param mixed $value Entered, stored or filtered value.
	 * @return string|null
	 */
	private static function allowed_url( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$url = strtolower( \PerfLocale\Resync\MarkupRemoval::url_target( $value ) );

		if ( '' === $url ) {
			return '';
		}

		if ( 1 !== preg_match( '~\Ahttps://([a-z0-9.-]{1,253})(/[a-z0-9./]*)?\z~', $url, $m ) ) {
			return null;
		}

		$host  = $m[1];
		$path  = rtrim( $m[2] ?? '', '/' );
		$parts = wp_parse_url( $url );

		// Parsed the same way by core: no part the pattern did not see.
		if ( ! is_array( $parts ) || ( $parts['host'] ?? '' ) !== $host || [] !== array_intersect_key( $parts, array_flip( [ 'port', 'user', 'pass', 'query', 'fragment' ] ) ) ) {
			return null;
		}

		$resource = self::is_resource_host( $host );

		if ( ! $resource && ! in_array( $host, self::SERVICE_HOSTS, true ) ) {
			return null;
		}

		if ( '' !== $path && ! ( $resource && self::RESOURCE_PATH === $path ) ) {
			return null;
		}

		return 'https://' . $host;
	}

	/**
	 * The translate URL (without its language arguments) for this site's endpoint.
	 *
	 * @param Settings $settings Settings.
	 * @param string   $region   The Ocp-Apim-Subscription-Region value.
	 * @return string
	 * @throws \RuntimeException When the setting or the filter gives a value outside the allowed hosts.
	 */
	public static function translate_url( Settings $settings, string $region ): string {
		$stored = self::canonical( $settings->get( self::SETTING, '' ) );

		if ( null === $stored ) {
			throw new \RuntimeException( esc_html__( 'Microsoft Translator refused: the Endpoint setting is not a Microsoft Translator address. Leave it empty, or enter the endpoint of your Azure resource (https://<resource>.cognitiveservices.azure.com), in the Machine Translation settings.', 'perflocale' ) );
		}

		/**
		 * Filters the Microsoft Translator endpoint. Only Microsoft hosts are accepted: the global host, the geography
		 * hosts (api-nam, api-apc, api-eur) and https://<resource>.cognitiveservices.azure.com; any other value stops the send.
		 *
		 * @hook  perflocale/mt/microsoft/endpoint
		 * @since 1.0.8.2
		 *
		 * @param string $url    Endpoint, https://host without a path; the global host when the setting is empty.
		 * @param string $region The region sent with the key.
		 * @return string
		 */
		$url = self::allowed_url( apply_filters( 'perflocale/mt/microsoft/endpoint', '' === $stored ? 'https://' . self::GLOBAL_HOST : $stored, $region ) );

		if ( null === $url || '' === $url ) {
			throw new \RuntimeException( esc_html( sprintf( /* translators: %s: filter name */ __( 'Microsoft Translator refused: the %s filter returned an address that is not a Microsoft Translator endpoint.', 'perflocale' ), 'perflocale/mt/microsoft/endpoint' ) ) );
		}

		return $url . ( self::is_resource_host( (string) substr( $url, 8 ) ) ? self::RESOURCE_PATH : '' ) . '/translate?api-version=3.0';
	}

	/**
	 * The host translate_url() sends to, or '' when it would refuse.
	 *
	 * @param Settings $settings Settings.
	 * @return string
	 */
	public static function host( Settings $settings ): string {
		try {
			$host = wp_parse_url( self::translate_url( $settings, \PerfLocale\Util\Scalar::str( $settings->get( 'mt_microsoft_region', 'global' ) ) ), PHP_URL_HOST );

			return is_string( $host ) ? $host : '';
		} catch ( \RuntimeException $e ) {
			unset( $e );

			return '';
		}
	}

	/**
	 * True for <label>.cognitiveservices.azure.com with one ASCII DNS label (no punycode).
	 *
	 * @param string $host Lowercase host.
	 * @return bool
	 */
	private static function is_resource_host( string $host ): bool {
		if ( ! str_ends_with( $host, self::RESOURCE_SUFFIX ) ) {
			return false;
		}

		$label = substr( $host, 0, -strlen( self::RESOURCE_SUFFIX ) );

		return 1 === preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label ) && ! str_starts_with( $label, 'xn--' );
	}
}
