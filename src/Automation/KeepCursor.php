<?php
/**
 * The continuation token of a bulk Keep.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Automation;

use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An opaque `next` for KeepDecision::held(): the walk's position sealed with sodium secretbox (WordPress loads
 * sodium_compat when the extension is missing), so a token never shows a change id. It opens only for the same site,
 * user and scope within TTL seconds. Loaded only by a bulk Keep.
 *
 * @since 1.0.8.1
 */
final class KeepCursor {

	/** The answer of held() to a token that does not open. */
	public const INVALID = 'invalid_cursor';

	/** Seconds a token stays valid. */
	private const TTL = 3600;

	/** Longest token accepted (a real one is about 170 characters). */
	private const MAX = 512;

	/**
	 * The query a token is bound to.
	 *
	 * @param array<int, int> $source_ids   Sources as the caller passed them.
	 * @param array<int, int> $language_ids Languages as the caller passed them.
	 * @return string Hex digest.
	 */
	public static function scope( array $source_ids, array $language_ids ): string {
		sort( $source_ids, SORT_NUMERIC );
		sort( $language_ids, SORT_NUMERIC );

		return StateHash::plain( 'held', implode( ',', array_unique( $source_ids ) ), implode( ',', array_unique( $language_ids ) ) );
	}

	/**
	 * Seal a position.
	 *
	 * @param int      $after The last change id the walk read.
	 * @param string   $scope scope().
	 * @param int|null $now   Unix time (null: now).
	 * @return string|null Null when it could not be sealed.
	 */
	public static function seal( int $after, string $scope, ?int $now = null ): ?string {
		$key = self::key();

		if ( null === $key || $after <= 0 ) {
			return null;
		}

		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $after . '|' . ( ( $now ?? time() ) + self::TTL ) . '|' . $scope, $nonce, $key );
		} catch ( \Throwable $e ) {
			return null;
		}

		return rtrim( strtr( base64_encode( $nonce . $box ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ciphertext to URL-safe text.
	}

	/**
	 * The position of a token sealed for this site, user and scope, not expired.
	 *
	 * @param string   $token Token.
	 * @param string   $scope scope().
	 * @param int|null $now   Unix time (null: now).
	 * @return int|null Null: forged, changed, expired, or for another site, user or scope.
	 */
	public static function open( string $token, string $scope, ?int $now = null ): ?int {
		$key = self::key();

		if ( null === $key || strlen( $token ) > self::MAX || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $token ) ) {
			return null;
		}

		$raw = base64_decode( strtr( $token, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- seal()'s own encoding.

		if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( ! is_string( $plain ) || 1 !== preg_match( '/^([1-9][0-9]{0,18})\|([0-9]{1,19})\|([0-9a-f]{64})$/', $plain, $m ) ) {
			return null;
		}

		return hash_equals( $m[3], $scope ) && (int) $m[2] >= ( $now ?? time() ) ? (int) $m[1] : null;
	}

	/**
	 * This site's and user's key: an HMAC under the auth salt (secret, set in wp-config or generated and stored by core).
	 *
	 * @return string|null 32 bytes; null without a salt.
	 */
	private static function key(): ?string {
		$salt = wp_salt( 'auth' );

		if ( '' === $salt ) {
			return null;
		}

		$key = hex2bin( StateHash::keyed( $salt, 'perflocale_keep_next', (string) get_current_blog_id(), (string) get_current_user_id() ) );

		return is_string( $key ) && 32 === strlen( $key ) ? $key : null;
	}
}
