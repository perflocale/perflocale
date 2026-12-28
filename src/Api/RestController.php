<?php
/**
 * Base REST API controller.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for PerfLocale REST API controllers: namespace, permission checks, responses.
 */
abstract class RestController extends \WP_REST_Controller {

	/**
	 * API namespace.
	 *
	 * @var non-falsy-string
	 */
	protected $namespace = 'perflocale/v1';

	/**
	 * Check if the current user can manage options (admin-level).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function admin_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Check if the current user can translate content.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function translate_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'perflocale_translate' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Check if the current user can use machine translation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function mt_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'perflocale_use_mt' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Check if the current user can manage languages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function languages_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Check if the current user can import/export data.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function import_export_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! current_user_can( 'perflocale_import_export' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to perform this action.', 'perflocale' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Format a success response.
	 *
	 * @param mixed $data    Response data.
	 * @param int   $status  HTTP status code.
	 * @return \WP_REST_Response
	 */
	protected function success( mixed $data, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response( $data, $status );
	}

	/**
	 * The request's provider id, or the refusal when ProviderChoice::allowed() says no.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Parameter name.
	 * @return string|\WP_Error Provider id ('' = the selected one), or the refusal.
	 */
	protected function requested_provider( \WP_REST_Request $request, string $param = 'provider' ): string|\WP_Error {
		$id = sanitize_key( \PerfLocale\Util\Scalar::str( $request->get_param( $param ) ) );

		if ( \PerfLocale\MachineTranslation\ProviderChoice::allowed( $id ) ) {
			return $id;
		}

		return $this->error( 'rest_forbidden_provider', __( 'Only an administrator can choose a provider other than the one selected in the settings.', 'perflocale' ), 403 );
	}

	/**
	 * Format an error response.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 * @return \WP_Error
	 */
	protected function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => $status ] );
	}

	/**
	 * A failed translation as an error; a 429 or an open breaker's 503 (not one without credit) also carries its wait as `retry_after` (seconds).
	 *
	 * @param string     $code Error code.
	 * @param \Throwable $e    What the translation threw.
	 * @return \WP_Error
	 */
	protected static function provider_error( string $code, \Throwable $e ): \WP_Error {
		$status = \PerfLocale\MachineTranslation\AbstractProvider::rest_status( $e );
		$data   = [ 'status' => $status ];

		if ( 429 === $status || ( 503 === $status && $e instanceof \PerfLocale\Concurrency\BreakerOpenException ) ) {
			$data['retry_after'] = \PerfLocale\MachineTranslation\AbstractProvider::rest_wait( $e );
		}

		return new \WP_Error( $code, $e->getMessage(), $data );
	}

	/**
	 * A 429 or 503 whose error data has `retry_after` as a response with that `Retry-After` header; the body is the error's,
	 * as WordPress sends it.
	 *
	 * @since 1.0.8.1
	 *
	 * @param \WP_REST_Response|\WP_Error $out Route result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected static function paced( \WP_REST_Response|\WP_Error $out ): \WP_REST_Response|\WP_Error {
		if ( ! $out instanceof \WP_Error ) {
			return $out;
		}

		$data = $out->get_error_data();
		$wait = is_array( $data ) && in_array( $data['status'] ?? null, [ 429, 503 ], true ) && is_int( $data['retry_after'] ?? null ) ? $data['retry_after'] : 0;

		if ( $wait < 1 || ! function_exists( 'rest_convert_error_to_response' ) ) {
			return $out;
		}

		$response = rest_convert_error_to_response( $out );
		$response->header( 'Retry-After', (string) $wait );

		return $response;
	}

	/**
	 * Whether the user may read every post's text (ObjectPermission::read_text()); primes 200 at a time.
	 *
	 * @param int[] $post_ids Post ids; ids below 1 are skipped.
	 * @return bool
	 */
	protected function can_read_posts( array $post_ids ): bool {
		$ids = array_values( array_unique( array_filter( $post_ids, static fn( int $id ): bool => $id > 0 ) ) );

		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );

			foreach ( $chunk as $pid ) {
				$post = get_post( $pid );

				if ( ! $post instanceof \WP_Post || ! \PerfLocale\Util\ObjectPermission::read_text( $post ) ) {
					return false;
				}
			}

			\PerfLocale\Cache\CacheManager::release_runtime_posts( $chunk );
		}

		return true;
	}

	/**
	 * Paginated response with core's `X-WP-Total` and `X-WP-TotalPages` headers.
	 *
	 * @param mixed $data     Response body.
	 * @param int   $total    Total number of rows matching the query.
	 * @param int   $per_page Rows per page (>= 1).
	 * @return \WP_REST_Response
	 */
	protected function paginated( mixed $data, int $total, int $per_page ): \WP_REST_Response {
		$per_page    = max( 1, $per_page );
		$total_pages = (int) ceil( $total / $per_page );

		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $total_pages );

		return $response;
	}
}
