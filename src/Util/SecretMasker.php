<?php
/**
 * Redact credential-shaped runs from text that will be stored or displayed.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one credential-redaction rule for stored or shown third-party error text.
 *
 * It allowlists the safe shape: a 24+ character `[A-Za-z0-9_-]` run survives only as word-only snake_case (lowercase
 * letter segments of at most 16), like hook names; a digit anywhere, hex, UUIDs, `sk-` keys and unbroken tokens fail closed.
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class SecretMasker {

	/**
	 * Replace credential-shaped runs with `[REDACTED]`.
	 *
	 * @param string $text Text to sanitise. Returned unchanged when empty.
	 * @return string `[REDACTED]` alone when the match fails (fail closed).
	 */
	public static function mask( string $text ): string {
		if ( $text === '' ) {
			return $text;
		}

		$masked = preg_replace_callback(
			'/[A-Za-z0-9_\-]{24,}/',
			static function ( array $matches ): string {
				// No digit: generated lower-case keys hold digits, words joined by `_` do not.
				return 1 === preg_match( '/^[a-z]{1,16}(?:_[a-z]{1,16})+$/', $matches[0] )
					? $matches[0]
					: '[REDACTED]';
			},
			$text
		);

		return is_string( $masked ) ? $masked : '[REDACTED]';
	}

	/**
	 * Core's transport error codes (class-wp-http.php); another code can name a tenant or account.
	 */
	private const TRANSPORT_CODES = [ 'http_request_failed', 'http_request_not_executed', 'http_failure' ];

	/**
	 * A transport failure as stored text: its cURL error number or core's WP_Error code, never its message.
	 *
	 * The message can quote the URL (WP_Http's blocked-host error) or a local path (the CA bundle).
	 *
	 * @since 1.0.8.2
	 *
	 * @param \WP_Error $error Transport error.
	 * @return string
	 */
	public static function transport_text( \WP_Error $error ): string {
		if ( 1 === preg_match( '/^cURL error (\d+)\b/', $error->get_error_message(), $m ) ) {
			return sprintf( 'Request failed (cURL error %d).', (int) $m[1] );
		}

		$code = $error->get_error_code();

		return in_array( $code, self::TRANSPORT_CODES, true ) ? 'Request failed (' . $code . ').' : 'Request failed.';
	}
}
