<?php
/**
 * The gate in front of an acting admin handler.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability first; any other method than POST goes to the read-only confirm page; a POST acts only on the body nonce.
 *
 * @internal
 */
final class PostGate {

	/**
	 * The nonce action of an operation on its target, bound to this site (core's nonce hash has no site in it).
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target values.
	 * @return string
	 */
	public static function action( string $op, int|string ...$target ): string {
		return 'perflocale_' . $op . '_' . get_current_blog_id() . ( [] === $target ? '' : '_' . implode( '_', $target ) );
	}

	/**
	 * The nonce of an operation on its target.
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target values.
	 * @return string
	 */
	public static function nonce( string $op, int|string ...$target ): string {
		return wp_create_nonce( self::action( $op, ...$target ) );
	}

	/**
	 * Print the hidden `_wpnonce` field of an operation on its target (no referer field).
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target values.
	 * @return void
	 */
	public static function field( string $op, int|string ...$target ): void {
		wp_nonce_field( self::action( $op, ...$target ), '_wpnonce', false );
	}

	/**
	 * Returns only for a POST whose body nonce verifies the operation on `$bound`; never acts on a GET (reload, prefetch,
	 * old link), which goes to the confirm page of the operation on `$bound + $extra`.
	 *
	 * @param string                    $op    Operation (Pages\ConfirmPage).
	 * @param array<string, int|string> $bound Target values the nonce binds, in order.
	 * @param bool                      $can   Whether the user may act on this target.
	 * @param array<string, int|string> $extra Other confirm page arguments (not bound).
	 * @return void
	 */
	public static function require_post( string $op, array $bound, bool $can, array $extra = [] ): void {
		if ( ! $can ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! self::is_post() ) {
			wp_safe_redirect( Pages\ConfirmPage::url( $op, $bound + $extra ), 303 );
			exit;
		}

		self::require_body_nonce( $op, ...array_values( $bound ) );
	}

	/**
	 * Dies unless the POST body nonce verifies the operation on its target (an address nonce never counts).
	 *
	 * @param string     $op        Operation.
	 * @param int|string ...$target Target values.
	 * @return void
	 */
	public static function require_body_nonce( string $op, int|string ...$target ): void {
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read for the check below (a nonce has no slashes); an address nonce never counts.
		$nonce = ! isset( $_GET['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ?? null ) ? sanitize_key( $_POST['_wpnonce'] ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::action( $op, ...$target ) ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403, 'back_link' => true ] );
		}
	}

	/**
	 * An admin-ajax tool's nonce action: its base bound to this site (a network shares one login).
	 *
	 * @param string $base Nonce action base.
	 * @return string
	 */
	public static function ajax_action( string $base ): string {
		return $base . '_' . get_current_blog_id();
	}

	/**
	 * The nonce of an admin-ajax tool (ajax_action()).
	 *
	 * @param string $base Nonce action base.
	 * @return string
	 */
	public static function ajax_nonce( string $base ): string {
		return wp_create_nonce( self::ajax_action( $base ) );
	}

	/**
	 * Returns only when the user may act and the POST body nonce verifies ajax_action( $base ); else a JSON 403.
	 *
	 * @param string $base  Nonce action base.
	 * @param bool   $can   Whether the user may act.
	 * @param string $field Body field of the nonce.
	 * @return void
	 */
	public static function require_ajax( string $base, bool $can, string $field = '_nonce' ): void {
		if ( ! $can ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'perflocale' ) ], 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read for the check below; an address nonce never counts.
		$nonce = ! isset( $_GET[ $field ] ) && self::is_post() && is_string( $_POST[ $field ] ?? null ) ? sanitize_key( $_POST[ $field ] ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::ajax_action( $base ) ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'perflocale' ) ], 403 );
		}
	}

	/**
	 * Whether the physical request method is POST (unreadable: no).
	 *
	 * @return bool
	 */
	public static function is_post(): bool {
		$method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with a literal.

		return is_string( $method ) && 'POST' === strtoupper( $method );
	}
}
