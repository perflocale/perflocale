<?php
/**
 * The Strings editor's live placeholder check: the save's own verdict, read only.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers POST perflocale/v1/strings/placeholder-check, so the editor shows what a save would refuse; writes nothing.
 *
 * Cold: loaded by the route's callback only (not in the classmap). The original and context come from the row, never
 * the request.
 *
 * @since 1.0.8.3
 * @internal
 */
final class PlaceholderCheck {

	/** Most forms one request may send (a language has at most six plural forms). */
	private const MAX_FORMS = 6;

	/**
	 * The first form a save would refuse, as { reason, message }; reason '' when none.
	 *
	 * @param \WP_REST_Request $request Request (string_id, language_id, forms[]).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function answer( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$string_id   = max( 0, \PerfLocale\Util\Scalar::int( $request->get_param( 'string_id' ) ) );
		$language_id = max( 0, \PerfLocale\Util\Scalar::int( $request->get_param( 'language_id' ) ) );
		$forms       = $request->get_param( 'forms' );

		if ( $string_id < 1 || ! is_array( $forms ) || count( $forms ) > self::MAX_FORMS ) {
			return new \WP_Error( 'perflocale_bad_request', __( 'The check needs a string and up to six translation forms.', 'perflocale' ), [ 'status' => 400 ] );
		}

		$row = self::row( $string_id );

		if ( null === $row ) {
			return new \WP_Error( 'perflocale_string_unread', __( 'The string could not be read. Reload the page and try again.', 'perflocale' ), [ 'status' => 404 ] );
		}

		// The save refuses a restricted domain's strings; so does its check.
		if ( Domains::is_restricted( $row['domain'] ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You do not have permission to perform this action.', 'perflocale' ), [ 'status' => rest_authorization_required_code() ] );
		}

		require_once __DIR__ . '/Placeholders.php';

		foreach ( $forms as $form ) {
			// As the save stores it (AdminForms::process_string_translations()).
			$form             = is_string( $form ) ? wp_kses_post( $form ) : '';
			[ $why, $plural ] = '' === $form ? [ '', false ] : Placeholders::row_verdict( $row['domain'], $row['context'], $row['original'], [ $form ], $language_id, $string_id );

			if ( '' !== $why ) {
				return new \WP_REST_Response(
					[
						'reason'  => $why,
						'message' => Placeholders::message( $why, $row['original'], $form, $plural ),
					]
				);
			}
		}

		return new \WP_REST_Response(
			[
				'reason'  => '',
				'message' => '',
			]
		);
	}

	/**
	 * The string row's domain, context and original; null when the read failed or found none.
	 *
	 * @param int $string_id String id.
	 * @return array{domain: string, context: string, original: string}|null
	 */
	private static function row( int $string_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row by primary key, read now.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT domain, context, original FROM %i WHERE id = %d', \PerfLocale\Database\Schema::table( 'strings' ), $string_id ), ARRAY_A );

		if ( ! is_array( $row ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return [
			'domain'   => \PerfLocale\Util\Scalar::str( $row['domain'] ?? null ),
			'context'  => \PerfLocale\Util\Scalar::str( $row['context'] ?? null ),
			'original' => \PerfLocale\Util\Scalar::str( $row['original'] ?? null ),
		];
	}
}
