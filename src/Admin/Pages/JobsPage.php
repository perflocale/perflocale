<?php
/**
 * Jobs admin page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Background\BackgroundEvents;
use PerfLocale\Migration\MigrationRunner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders PerfLocale > Jobs: active and recent jobs with status, progress and actions, polled from the Jobs REST
 * routes every 5 s while a row runs. Every change goes through those routes, so browser and CLI users share one
 * permission model.
 */
final class JobsPage {

	/**
	 * Enqueue the page's stylesheet and refresh script, on the `perflocale_page_perflocale-jobs` screen only.
	 *
	 * @param string $hook
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( $hook !== 'perflocale_page_perflocale-jobs' ) {
			return;
		}

		wp_enqueue_style(
			'perflocale-jobs',
			PERFLOCALE_URL . 'assets/css/jobs.css',
			[],
			PERFLOCALE_VERSION
		);

		// wp-hooks: the poller fires perflocale.jobs.statusChanged.
		wp_enqueue_script(
			'perflocale-jobs',
			PERFLOCALE_URL . 'assets/js/jobs.js',
			[ 'wp-hooks' ],
			PERFLOCALE_VERSION,
			true
		);

		wp_localize_script(
			'perflocale-jobs',
			'perflocaleJobs',
			[
				'pollUrl'     => rest_url( 'perflocale/v1/jobs' ),
				'locale'      => determine_locale(),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'ago'         => __( 'ago', 'perflocale' ),
				'isMultisite' => is_multisite(),
				// SCRIPT_DEBUG: a hook callback that throws is reported once per hook in the console.
				'debug'       => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
				'i18n'        => [
					'pollPaused'    => __( 'Live updates paused after repeated errors - reload the page to resume.', 'perflocale' ),
					'id'            => __( 'ID', 'perflocale' ),
					'type'          => __( 'Type', 'perflocale' ),
					'engine'        => __( 'Engine', 'perflocale' ),
					'created_by'    => __( 'Created by', 'perflocale' ),
					'blog_id'       => __( 'Blog ID', 'perflocale' ),
					'attempts'      => __( 'Attempts', 'perflocale' ),
					'error'         => __( 'Error', 'perflocale' ),
					'args'          => __( 'Args', 'perflocale' ),
					'result'        => __( 'Result', 'perflocale' ),
					'log'           => __( 'Log', 'perflocale' ),
					/* translators: %1$s: failure detail (HTTP status code or error message) */
					'requestFailed' => __( 'Failed: %1$s', 'perflocale' ),
					/* translators: 1: items done, 2: items in total */
					'items'         => __( '%1$s of %2$s items', 'perflocale' ),
					'progress'      => __( 'Job progress', 'perflocale' ),
					'notStarted'    => __( 'Not started yet', 'perflocale' ),
					'stageProgress' => self::stage_progress_format(),
					/* translators: 1: overall progress in percent, 2: the current stage and its progress, e.g. "Posts: 120 of 500" */
					'stageValue'    => __( '%1$s%% (%2$s)', 'perflocale' ),
					'stages'        => MigrationRunner::stage_labels(),
				],
				'labels'      => [
					'queued'   => __( 'Queued', 'perflocale' ),
					'running'  => __( 'Running', 'perflocale' ),
					'complete' => __( 'Complete', 'perflocale' ),
					'failed'   => __( 'Failed', 'perflocale' ),
					'canceled' => __( 'Canceled', 'perflocale' ),
				],
			]
		);
	}

	/**
	 * Render the page (the markup is View\JobsView's).
	 *
	 * @return void
	 */
	public function render(): void {
		( new \PerfLocale\Admin\View\JobsView( $this ) )->render();
	}

	/**
	 * Whether a task row shows: its feature is on, or an event for it is still scheduled or running (a leftover shows).
	 *
	 * @param bool                                 $feature_on Feature state; core tasks pass true.
	 * @param array{next: int|null, untimed: bool} $detail     BackgroundEvents::next_run_detail().
	 * @return bool
	 */
	private static function row_shown( bool $feature_on, array $detail ): bool {
		return $feature_on || null !== $detail['next'] || $detail['untimed'];
	}

	/**
	 * Whether automatic exchange-rate sync is on: WooCommerce loaded, its add-on active and the setting enabled.
	 *
	 * @return bool
	 */
	private static function fx_sync_on(): bool {
		if ( ! class_exists( 'WooCommerce' ) || ! \PerfLocale\Helper::get_instance()->is_addon_active( 'woocommerce' ) ) {
			return false;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		return $plugin->has( 'settings' ) && (bool) $plugin->settings()->get( 'wc_exchange_rate_auto', false );
	}

	/**
	 * The recurring work outside the Jobs queue (rate sync, lock cleanup, jobs GC), with last and next run and whether
	 * one is overdue.
	 *
	 * @return array{rows: array<int, array{label: string, description: string, hook: string, next_run: int|null, in_progress: bool, overdue: bool, last_run: array{ran_at: int, duration_ms: int}|null}>, overdue: bool}
	 */
	public static function task_rows(): array {
		// Each task has its interval: a next run over 1.5 x that in the past is overdue (WP-Cron drift on quiet sites).
		// The per-blog tasks pass their [blog_id] args, which Action Scheduler matches exactly.
		$blog_arg = function_exists( 'get_current_blog_id' ) ? [ (int) get_current_blog_id() ] : [ 0 ];

		$tasks = [
			[
				'hook'             => \PerfLocale\WooCommerce\ExchangeRateSync::CRON_HOOK,
				'args'             => [],
				'label'            => __( 'Exchange-rate sync', 'perflocale' ),
				'description'      => __( 'WooCommerce multi-currency rate refresh.', 'perflocale' ),
				'interval_seconds' => DAY_IN_SECONDS,
				'feature_on'       => self::fx_sync_on(),
			],
			[
				'hook'             => \PerfLocale\Concurrency\Lock::CLEANUP_HOOK,
				'args'             => [],
				'label'            => __( 'Concurrency-lock cleanup', 'perflocale' ),
				'description'      => __( 'Reaps expired lock rows from wp_options.', 'perflocale' ),
				'interval_seconds' => DAY_IN_SECONDS,
			],
			[
				'hook'             => 'perflocale_jobs_gc',
				'args'             => $blog_arg,
				'label'            => __( 'Background-jobs GC', 'perflocale' ),
				'description'      => __( 'Removes per-job options for jobs older than 24h.', 'perflocale' ),
				'interval_seconds' => DAY_IN_SECONDS,
			],
			[
				'hook'             => 'perflocale_jobs_watchdog',
				'args'             => $blog_arg,
				'label'            => __( 'Background-jobs watchdog', 'perflocale' ),
				'description'      => __( 'Hourly stuck-job sweep - force-fails workers whose status hasn\'t moved for hours.', 'perflocale' ),
				'interval_seconds' => HOUR_IN_SECONDS,
			],
		];

		$rows         = [];
		$overdue_seen = false;

		foreach ( $tasks as $task ) {
			// A running recurring Action Scheduler task has no next timestamp; `untimed` from the same probe marks it running.
			// These hooks are only ever scheduled through enqueue_recurring(), never async, so `untimed` means running here.
			$detail = BackgroundEvents::next_run_detail( $task['hook'], $task['args'] );

			if ( ! self::row_shown( $task['feature_on'] ?? true, $detail ) ) {
				continue;
			}

			$next    = $detail['next'];
			$overdue = false;

			// Overdue: the scheduled time passed by more than half the interval (WP-Cron skipped a tick).
			if ( $next !== null
				&& $next < time()
				&& ( time() - $next ) > (int) ( $task['interval_seconds'] / 2 ) ) {
				$overdue      = true;
				$overdue_seen = true;
			}

			$rows[] = [
				'label'       => $task['label'],
				'description' => $task['description'],
				'hook'        => $task['hook'],
				'next_run'    => $next,
				'in_progress' => null === $next && $detail['untimed'],
				'overdue'     => $overdue,
				'last_run'    => BackgroundEvents::last_run( $task['hook'] ),
			];
		}

		return [
			'rows'    => $rows,
			'overdue' => $overdue_seen,
		];
	}

	/**
	 * The message of a queued-job code a redirect carries; '' for any other code.
	 *
	 * @param string $code The perflocale_notice code.
	 * @return string
	 */
	public static function queued_message( string $code ): string {
		switch ( $code ) {
			case 'export_queued':
				return __( 'Data export queued. The download link will appear under PerfLocale → Jobs when ready.', 'perflocale' );
			case 'import_queued':
				return __( 'Data import queued. Track progress under PerfLocale → Jobs.', 'perflocale' );
			case 'polylang_queued':
				return __( 'Polylang migration queued. Track progress under PerfLocale → Jobs.', 'perflocale' );
			case 'translatepress_queued':
				return __( 'TranslatePress migration queued. Track progress under PerfLocale → Jobs.', 'perflocale' );
			case 'bulk_mt_queued':
				return __( 'Machine translation queued. Track progress below.', 'perflocale' );
			default:
				return '';
		}
	}

	/**
	 * The text of a running job's stage, e.g. "Posts: 120 of 500".
	 *
	 * @param string $stage     Stage key ('' when the job reports none).
	 * @param int    $processed Items of the stage done.
	 * @param int    $total     Items in the stage; 0 while not known.
	 * @return string '' without a stage.
	 */
	public static function stage_text( string $stage, int $processed, int $total ): string {
		if ( $stage === '' ) {
			return '';
		}

		$label = MigrationRunner::stage_label( $stage );

		if ( $total <= 0 ) {
			return $label;
		}

		return sprintf(
			self::stage_progress_format(),
			$label,
			number_format_i18n( max( 0, $processed ) ),
			number_format_i18n( $total )
		);
	}

	/**
	 * The format of a stage's progress: stage label, items done, items in total.
	 *
	 * @return string
	 */
	private static function stage_progress_format(): string {
		/* translators: 1: stage of a background job, e.g. "Posts", 2: items of the stage done, 3: items in the stage */
		return __( '%1$s: %2$s of %3$s', 'perflocale' );
	}

	/**
	 * The page of each paged list in the request, where it is not the first: the way back to them.
	 *
	 * @return array<string, int>
	 */
	public static function pages(): array {
		return array_filter(
			[
				'paged'         => (int) \PerfLocale\Util\Scalar::query_int( 'paged' ),
				'stopped_paged' => (int) \PerfLocale\Util\Scalar::query_int( 'stopped_paged' ),
			],
			static fn( int $page ): bool => $page > 1
		);
	}

	/**
	 * Render a row's action buttons by status.
	 *
	 * @param string               $job_id Job UUID.
	 * @param string               $status Job status.
	 * @param string               $type   Job type slug (e.g. 'data_export').
	 * @param array<string, mixed> $row    Summary row (created_by).
	 * @return void
	 */
	public function render_actions( string $job_id, string $status, string $type, array $row ): void {
		// Escaped at the echo below, inline for the static analysers.
		$rest_url_base = rest_url( 'perflocale/v1/jobs/' . $job_id );
		$nonce         = wp_create_nonce( 'wp_rest' );

		// Cancel carries the intent nonce bound to this job (Api\RestIntent); Retry and Delete open their confirm page.
		require_once __DIR__ . '/../../Api/RestIntent.php';

		?>
		<button type="button" class="button button-small" data-perflocale-jobs-action="details" data-job="<?php echo esc_attr( $job_id ); ?>" data-base="<?php echo esc_url( $rest_url_base ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-expanded="false"><?php esc_html_e( 'Details', 'perflocale' ); ?></button>
		<?php

		if ( in_array( $status, [ 'queued', 'running' ], true ) ) {
			?>
			<button type="button" class="button button-small" data-perflocale-jobs-action="cancel" data-job="<?php echo esc_attr( $job_id ); ?>" data-base="<?php echo esc_url( $rest_url_base ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-intent="<?php echo esc_attr( \PerfLocale\Api\RestIntent::nonce( 'jobs_cancel', $job_id ) ); ?>"><?php esc_html_e( 'Cancel', 'perflocale' ); ?></button>
			<?php
		}

		if ( in_array( $status, [ 'failed', 'canceled' ], true ) ) {
			?>
			<a class="button button-small" data-perflocale-jobs-link="retry" href="<?php echo esc_url( ConfirmPage::url( 'job_retry', [ 'job' => $job_id ], self::pages() ) ); ?>"><?php esc_html_e( 'Retry', 'perflocale' ); ?></a>
			<?php
		}

		// A finished data_export's one-use download: its confirm page posts to AdminController::process_export_download().
		if ( $status === 'complete' && $type === 'data_export' && empty( $row['no_file'] ) && \PerfLocale\Background\JobAccess::may_download( $row ) ) {
			$download_url = ConfirmPage::url( 'export_download', [ 'job' => $job_id ], self::pages() );
			?>
			<a class="button button-small button-primary" href="<?php echo esc_url( $download_url ); ?>"><?php esc_html_e( 'Download', 'perflocale' ); ?></a>
			<?php
		}

		if ( in_array( $status, [ 'complete', 'failed', 'canceled' ], true ) && \PerfLocale\Background\JobAccess::may_delete( $row ) ) {
			?>
			<a class="button button-small button-link-delete" data-perflocale-jobs-link="delete" href="<?php echo esc_url( ConfirmPage::url( 'job_delete', [ 'job' => $job_id ], self::pages() ) ); ?>"><?php esc_html_e( 'Delete', 'perflocale' ); ?></a>
			<?php
		}
		?>
		<?php
		// The buttons' click handler is in assets/js/jobs.js (enqueue_assets()).
	}
}
