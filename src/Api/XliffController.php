<?php
/**
 * XLIFF import/export REST API controller.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Api;

use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\Jobs\XliffImportJob;
use PerfLocale\Xliff\XliffExporter;
use PerfLocale\Xliff\XliffImporter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for XLIFF export and import.
 */
final class XliffController extends RestController {

	/**
	 * Posts loaded per statement by export_permissions_check().
	 *
	 * @var int
	 */
	private const PERMISSION_CHUNK = 100;

	/**
	 * Most distinct posts one export reads.
	 *
	 * @var int
	 */
	private const MAX_EXPORT_POSTS = 50000;

	/**
	 * Export requests whose post check passed, with the user and post IDs it passed for.
	 *
	 * @var \WeakMap<\WP_REST_Request, array{0: int, 1: string}>|null
	 */
	private static ?\WeakMap $export_allowed = null;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/xliff/export',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'export' ],
				'permission_callback' => [ $this, 'export_permissions_check' ],
				// Sanitizers mirror export(); nothing is required here because the handler answers missing params.
				'args'                => [
					// No type: export() wraps a scalar post_ids, which type=array would reject.
					'post_ids'    => [
						'description' => __( 'IDs of the source posts to export.', 'perflocale' ),
					],
					'source_lang' => [
						'type'              => 'string',
						'description'       => __( 'Source language slug (defaults to en).', 'perflocale' ),
						'sanitize_callback' => 'sanitize_key',
					],
					'target_lang' => [
						'type'              => 'string',
						'description'       => __( 'Target language slug.', 'perflocale' ),
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/xliff/import',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'import' ],
				'permission_callback' => [ $this, 'import_export_permissions_check' ],
				// No sanitize_callback on `xliff`: a string sanitizer would corrupt the raw XML the parser reads.
				'args'                => [
					'xliff' => [
						'type'        => 'string',
						'description' => __( 'Raw XLIFF 2.0 document to import.', 'perflocale' ),
					],
				],
			]
		);
	}

	/**
	 * Permission gate for `/xliff/export`: the import/export cap, then `edit_post` and `read_post` on every requested post.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function export_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		$base = $this->import_export_permissions_check( $request );
		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$post_ids = self::requested_post_ids( $request );
		$too_many = self::too_many_posts( $post_ids );

		if ( null !== $too_many ) {
			return $too_many;
		}

		$checked = [ get_current_user_id(), implode( ',', $post_ids ) ];

		// Core runs this check again for the Allow header after the handler released the posts: answer from the first run.
		self::$export_allowed ??= new \WeakMap();

		if ( ( self::$export_allowed[ $request ] ?? null ) === $checked ) {
			return true;
		}

		// Empty post_ids is left to the handler's 400. Each chunk is primed in one query, as edit_post loads the post.
		foreach ( array_chunk( $post_ids, self::PERMISSION_CHUNK ) as $chunk ) {
			$ids = array_values( array_filter( $chunk ) );

			if ( $ids !== [] && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}

			foreach ( $chunk as $pid ) {
				if ( $pid > 0 && ! self::may_export( $pid ) ) {
					return new \WP_Error(
						'rest_forbidden',
						__( 'You do not have permission to export one or more of the specified posts.', 'perflocale' ),
						[ 'status' => 403 ]
					);
				}
			}
		}

		self::$export_allowed[ $request ] = $checked;

		return true;
	}

	/**
	 * Export translations as XLIFF.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_ids    = self::requested_post_ids( $request );
		$source_lang = sanitize_key( $request->get_param( 'source_lang' ) ?? 'en' );
		$target_lang = sanitize_key( $request->get_param( 'target_lang' ) ?? '' );

		if ( empty( $post_ids ) || $target_lang === '' ) {
			return $this->error( 'invalid_params', __( 'post_ids and target_lang are required.', 'perflocale' ) );
		}

		$too_many = self::too_many_posts( $post_ids );

		if ( null !== $too_many ) {
			return $too_many;
		}

		// Verify the user can edit and read each post before exporting its content.
		foreach ( $post_ids as $pid ) {
			if ( ! self::may_export( $pid ) ) {
				return $this->error( 'rest_forbidden', __( 'You do not have permission to export one or more of the specified posts.', 'perflocale' ), 403 );
			}
		}

		$exporter = new XliffExporter();

		try {
			$xliff = $exporter->export( $post_ids, $source_lang, $target_lang );
		} catch ( \Throwable $e ) {
			// A PHP build without ext-xmlwriter throws here; nothing above catches, so answer 500 instead of a fatal.
			return $this->error( 'export_failed', $e->getMessage(), 500 );
		}

		$data = [
			'xliff'    => $xliff,
			'filename' => sprintf( 'perflocale_%s_%s_%s.xliff', $source_lang, $target_lang, gmdate( 'Ymd' ) ),
		];

		// Content left out for a page builder: one sentence per builder, the posts listed.
		$by_builder = [];

		foreach ( $exporter->builder_skipped() as $pid => $builder ) {
			$by_builder[ $builder ][] = $pid;
		}

		foreach ( $by_builder as $builder => $pids ) {
			$data['warnings'][]        = XliffExporter::builder_note( $builder );
			$data['builder_skipped'][] = [
				'builder'  => $builder,
				'post_ids' => $pids,
			];
		}

		return $this->success( $data );
	}

	/**
	 * Whether the current user may export a post's text: edit and read it, as core's REST reader checks read_post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function may_export( int $post_id ): bool {
		return \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) && \PerfLocale\Util\ObjectPermission::read_narrowed( $post_id );
	}

	/**
	 * The requested post ids, each once, in first-seen order.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<int, int>
	 */
	private static function requested_post_ids( \WP_REST_Request $request ): array {
		return array_values( array_unique( array_map( 'absint', (array) $request->get_param( 'post_ids' ) ) ) );
	}

	/**
	 * The refusal for an export over MAX_EXPORT_POSTS distinct posts, else null.
	 *
	 * @param array<int, int> $post_ids Distinct post ids.
	 * @return \WP_Error|null
	 */
	private static function too_many_posts( array $post_ids ): ?\WP_Error {
		if ( count( $post_ids ) <= self::MAX_EXPORT_POSTS ) {
			return null;
		}

		return new \WP_Error(
			'xliff_too_many_posts',
			sprintf(
				/* translators: 1: number of posts requested, 2: most posts per export */
				__( 'XLIFF export refused: %1$s posts requested, at most %2$s per file. Export them in several requests.', 'perflocale' ),
				number_format_i18n( count( $post_ids ) ),
				number_format_i18n( self::MAX_EXPORT_POSTS )
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Check an XLIFF document, then queue its import as a background job (202 with the job's id and links); a refused
	 * document writes nothing (400, or 413 over a size limit).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$xliff_content = $request->get_param( 'xliff' );

		if ( empty( $xliff_content ) || ! is_string( $xliff_content ) ) {
			return $this->error( 'missing_xliff', __( 'XLIFF content is required.', 'perflocale' ) );
		}

		try {
			[ , $target ] = ( new XliffImporter() )->load( $xliff_content );
			$file         = XliffImportJob::stage( $xliff_content );
		} catch ( \PerfLocale\Xliff\XliffFormatException $e ) {
			// A document that can never parse is the client's error (400, or 413 over a size or unit limit), not a 500.
			return $this->error( 'invalid_xliff', $e->getMessage(), 413 === $e->getCode() ? 413 : 400 );
		} catch ( \Throwable $e ) {
			// A full staging quota (429) or a busy staging lock (503) is retried later; anything else is the server's.
			$status = in_array( $e->getCode(), [ 429, 503 ], true ) ? (int) $e->getCode() : 500;

			if ( 429 !== $status ) {
				return $this->error( 'import_failed', $e->getMessage(), $status );
			}

			// A staged file is freed when its import ends: at the earliest when a running one's slice does.
			$data = [
				'status'      => 429,
				'retry_after' => XliffImportJob::SLICE_SECONDS,
			];

			return self::paced( new \WP_Error( 'import_failed', $e->getMessage(), $data ) );
		}

		$queued = Dispatcher::enqueue(
			new XliffImportJob(),
			[
				'file'   => $file,
				'target' => $target,
			]
		);
		$job_id = is_string( $queued['job_id'] ?? null ) ? $queued['job_id'] : '';

		if ( 'async' !== $queued['mode'] || '' === $job_id ) {
			// A job row that may exist keeps its file (the staged file's own cleanup removes it a day later if none).
			if ( empty( $queued['unconfirmed'] ) ) {
				XliffImportJob::discard( $file );
			}

			return $this->error( 'import_failed', is_string( $queued['error'] ?? null ) ? $queued['error'] : '', 'denied' === $queued['mode'] ? 403 : 500 );
		}

		return $this->success(
			[
				'job_id'   => $job_id,
				'status'   => 'queued',
				'job_url'  => rest_url( 'perflocale/v1/jobs/' . $job_id ),
				'jobs_url' => admin_url( 'admin.php?page=perflocale-jobs' ),
			],
			202
		);
	}
}
