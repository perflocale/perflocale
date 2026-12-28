<?php
/**
 * The Jobs screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Admin\Pages\JobsPage;
use PerfLocale\Admin\Pages\KeptDraftsPanel;
use PerfLocale\Admin\PluginNav;
use PerfLocale\Background\JobAccess;
use PerfLocale\Background\JobHistory;
use PerfLocale\Background\JobRunnerFactory;
use PerfLocale\Background\JobState;
use PerfLocale\Helper;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stopped jobs with their stored cause, running jobs with progress, recently finished jobs (both paged) and the
 * maintenance tasks; the buttons are JobsPage's (jobs.js and the jobs REST routes).
 */
final class JobsView {

	/**
	 * Constructor.
	 *
	 * @param JobsPage $page Its action buttons, task rows and messages.
	 */
	public function __construct( private readonly JobsPage $page ) {}

	/**
	 * The running, then the queued jobs of a summary list, each in its order there.
	 *
	 * @param array<array-key, array<string, mixed>> $jobs Summary rows by job id.
	 * @return array<string, array<string, mixed>>
	 */
	public static function running( array $jobs ): array {
		$out = [];

		foreach ( [ 'running', 'queued' ] as $status ) {
			foreach ( $jobs as $id => $job ) {
				if ( $status === Ui::str_of( $job, 'status' ) ) {
					$out[ (string) $id ] = $job;
				}
			}
		}

		return $out;
	}

	/**
	 * The running, then the queued jobs, JobState::active_index_max() in all, and whether more wait.
	 *
	 * @return array{jobs: array<string, array<string, mixed>>, more: bool}|null Null when a read fails.
	 */
	private static function active(): ?array {
		$max = JobState::active_index_max();
		// Read apart: queued jobs move more often, so a list of the newest would lose a long run. Queued ones first: one
		// that starts between the reads is then in the second.
		$queued = JobHistory::newest( [ 'queued' ], $max + 1 );
		$jobs   = null === $queued ? null : JobHistory::newest( [ 'running' ], $max + 1 );

		return null === $jobs || null === $queued ? null : [
			'jobs' => array_slice( self::running( $jobs + $queued ), 0, $max, true ),
			'more' => count( $jobs + $queued ) > $max,
		];
	}

	/**
	 * A page number from the request, as WP_List_Table::get_pagenum() (absint; JobHistory::page() clamps the top).
	 *
	 * @param string $arg Query arg.
	 * @return int
	 */
	private static function paged( string $arg ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A page number for a read-only list.
		return isset( $_GET[ $arg ] ) && is_scalar( $_GET[ $arg ] ) ? absint( wp_unslash( $_GET[ $arg ] ) ) : 1;
	}

	/**
	 * Rows per page from the "Jobs per page" Screen Option, clamped on read as the other list screens.
	 *
	 * @return int
	 */
	private static function per_page(): int {
		return Helper::normalize_per_page( Scalar::int( get_user_meta( get_current_user_id(), 'perflocale_jobs_per_page', true ) ), JobHistory::PER_PAGE, 'perflocale_jobs_per_page' );
	}

	/**
	 * One page each of the stopped and the finished jobs, the ones this user may handle, and the results their notes need.
	 *
	 * @param int $per_page Rows per page.
	 * @return array{stopped: array{rows: array<string, array<string, mixed>>, total: int, pages: int, paged: int}|null, halted: array<string, array<string, mixed>>, finished: array{rows: array<string, array<string, mixed>>, total: int, pages: int, paged: int}|null, ended: array<string, array<string, mixed>>, results: array<string, array<int|string, mixed>>}
	 */
	private static function past( int $per_page ): array {
		$stopped  = JobHistory::page( [ 'failed' ], self::paged( 'stopped_paged' ), $per_page );
		$finished = JobHistory::page( [ 'complete', 'canceled' ], self::paged( 'paged' ), $per_page );
		$halted   = null === $stopped ? [] : JobAccess::visible( $stopped['rows'] );
		$ended    = null === $finished ? [] : JobAccess::visible( $finished['rows'] );
		$with     = array_filter( $ended, static fn( array $job ): bool => JobNotes::shows_result( Ui::str_of( $job, 'status' ), Ui::str_of( $job, 'type' ) ) );
		$exports  = array_filter( $ended, static fn( array $job ): bool => 'complete' === Ui::str_of( $job, 'status' ) && 'data_export' === Ui::str_of( $job, 'type' ) );
		$read     = array_map( 'strval', array_keys( $halted + $with + $exports ) );
		$results  = [] === $read ? [] : JobState::results( $read );

		// An export downloaded once is gone: its row offers no Download. A result that was not read says nothing.
		foreach ( array_intersect_key( $results, $exports ) as $id => $result ) {
			$path                    = Ui::str_of( $result, 'path' );
			$ended[ $id ]['no_file'] = '' === $path || ! file_exists( $path );
		}

		return [
			'stopped'  => $stopped,
			'halted'   => $halted,
			'finished' => $finished,
			'ended'    => $ended,
			'results'  => array_diff_key( $results, array_diff_key( $exports, $with ) ),
		];
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$active   = self::active();
		$per_page = self::per_page();
		[ 'stopped' => $stopped, 'halted' => $halted, 'finished' => $finished, 'ended' => $ended, 'results' => $results ] = self::past( $per_page );
		// One that ended since the first read is in a list below.
		$running = array_diff_key( JobAccess::visible( $active['jobs'] ?? [] ), $halted, $ended );
		$engine  = JobRunnerFactory::pick()->get_engine_name();

		// Each list's page links keep the other list's page.
		$base = Ui::page_url(
			'perflocale-jobs',
			array_filter(
				[
					'paged'         => null !== $finished && $finished['paged'] > 1 ? $finished['paged'] : 0,
					'stopped_paged' => null !== $stopped && $stopped['paged'] > 1 ? $stopped['paged'] : 0,
				]
			)
		);

		// The queued-job and scan confirmations; the transient is read once.
		$scan = get_transient( 'perflocale_scan_queued_notice_' . get_current_user_id() );

		if ( is_string( $scan ) && '' !== $scan ) {
			delete_transient( 'perflocale_scan_queued_notice_' . get_current_user_id() );
		} else {
			$scan = '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code   = isset( $_GET['perflocale_notice'] ) && is_string( $_GET['perflocale_notice'] ) ? sanitize_key( wp_unslash( $_GET['perflocale_notice'] ) ) : '';
		$queued = '' !== $code ? JobsPage::queued_message( $code ) : '';

		echo '<div class="wrap perflocale-ui perflocale-ui-jobs perflocale-jobs">';
		echo Ui::header( __( 'Jobs', 'perflocale' ), __( 'Long tasks such as imports and machine translation run in the background, so you can keep working.', 'perflocale' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		// Why a Retry, Delete or Download did nothing.
		\PerfLocale\Admin\UserNotice::render();

		foreach ( [ $scan, $queued ] as $message ) {
			if ( '' !== $message ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}
		}

		PluginNav::render();

		if ( \PerfLocale\Background\WorkerRegistry::queue_is_paused() ) {
			$settings = Ui::open_url( 'perflocale-settings', [ 'tab' => 'performance' ] );
			/* translators: %s is the URL of the Performance settings tab. */
			$text = '' !== $settings ? sprintf( __( 'The queue is paused, so jobs wait instead of running. <a href="%s">Unpause it in Settings → Performance</a>.', 'perflocale' ), esc_url( $settings ) ) : __( 'The queue is paused, so jobs wait instead of running.', 'perflocale' );
			/* translators: %s: a time span such as "5 minutes" */
			$text .= ' ' . sprintf( __( 'Jobs check again every %s.', 'perflocale' ), human_time_diff( 0, \PerfLocale\Background\WorkerRunner::pause_recheck_seconds() ) );
			echo '<div class="notice notice-warning inline perflocale-ui-notice"><p>' . wp_kses_post( $text ) . '</p></div>';
		}

		echo '<div class="perflocale-ui-cols"><div class="perflocale-ui-main">';
		$this->render_stopped( $stopped, $halted, $results, $base );
		$this->render_running( $active['jobs'] ?? null, $running, $active['more'] ?? false );
		$this->render_finished( $finished, $ended, $results, $base );
		KeptDraftsPanel::render();
		$this->render_tasks( $engine );
		echo '</div><aside class="perflocale-ui-aside" aria-label="' . esc_attr__( 'How jobs run', 'perflocale' ) . '">';
		$this->render_how( $engine );
		echo '</aside></div></div>';
	}

	/** Columns of both job tables. */
	private const COLUMNS = 6;

	/**
	 * Opens a job table as core's list tables, so common.js and list-tables.css fold it on a phone.
	 *
	 * @param string $caption Caption for screen readers.
	 * @param string $time    Heading of the time column.
	 * @param string $extra   Extra table classes.
	 * @return string
	 */
	private static function table_open( string $caption, string $time, string $extra = '' ): string {
		$html = '<div class="perflocale-ui-table-wrap"><table class="' . esc_attr( trim( 'wp-list-table widefat perflocale-ui-table perflocale-ui-jobs-table ' . $extra ) ) . '"><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr>';

		foreach ( self::columns( $time ) as $key => $label ) {
			$html .= '<th scope="col" class="column-' . esc_attr( $key ) . ( 'name' === $key ? ' column-primary' : '' ) . '">' . esc_html( $label ) . '</th>';
		}

		return $html . '</tr></thead>';
	}

	/**
	 * The column headings, by column key.
	 *
	 * @param string $time Heading of the time column.
	 * @return array<string, string>
	 */
	private static function columns( string $time ): array {
		return [
			'name'    => __( 'Name', 'perflocale' ),
			'status'  => __( 'Status', 'perflocale' ),
			'hook'    => __( 'Hook', 'perflocale' ),
			'time'    => $time,
			'runtime' => __( 'Run time', 'perflocale' ),
			'actions' => __( 'Actions', 'perflocale' ),
		];
	}

	/**
	 * One job as a table body of its own: its row, its notes across the table, then the details panel.
	 *
	 * @param string                $id    Job id.
	 * @param array<string, mixed>  $job   Summary row.
	 * @param array<string, string> $cells Escaped `status`, `time`, `runtime` and `actions` cells.
	 * @param string                $notes notes().
	 * @param string                $time  Heading of the time column.
	 * @param string                $attrs Escaped attributes of the job's row.
	 * @return string
	 */
	private static function job_body( string $id, array $job, array $cells, string $notes, string $time, string $attrs = '' ): string {
		$hook   = Ui::str_of( $job, 'hook' );
		$cells += [
			'name' => '<strong>' . esc_html( JobNames::label( Ui::str_of( $job, 'type' ) ) ) . '</strong><button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'perflocale' ) . '</span></button>',
			'hook' => '' !== $hook ? '<code class="perflocale-ui-hook">' . str_replace( '_', '_<wbr>', esc_html( $hook ) ) . '</code>' : '-', // Breaks between its words.
		];
		$html   = '<tbody><tr' . $attrs . '>';

		foreach ( self::columns( $time ) as $key => $label ) {
			$html .= '<td class="column-' . esc_attr( $key ) . ( 'name' === $key ? ' column-primary"' : '" data-colname="' . esc_attr( $label ) . '"' ) . '>' . $cells[ $key ] . '</td>';
		}

		return $html . '</tr>'
			. ( '' !== $notes ? '<tr class="perflocale-ui-jobs-notes"><td colspan="' . self::COLUMNS . '">' . $notes . '</td></tr>' : '' )
			. '<tr data-perflocale-job-detail="' . esc_attr( $id ) . '" hidden><td colspan="' . self::COLUMNS . '"><div class="perflocale-ui-job__detail perflocale-jobs-detail-cell">' . esc_html__( 'Loading details…', 'perflocale' ) . '</div></td></tr></tbody>';
	}

	/**
	 * How long a job's last run took, or has taken so far; '-' for one that never started.
	 *
	 * @param array<string, mixed> $job Summary row.
	 * @param int                  $end When it ended, or now.
	 * @return string Plain text.
	 */
	public static function run_time( array $job, int $end ): string {
		$start = Ui::int_of( $job, 'started_at' );

		return $start > 0 && $end >= $start ? human_time_diff( $start, $end ) : '-';
	}

	/**
	 * A job's buttons (JobsPage::render_actions()).
	 *
	 * @param string               $id     Job id.
	 * @param string               $status Status.
	 * @param array<string, mixed> $job    Summary row.
	 * @return string Escaped markup.
	 */
	private function actions( string $id, string $status, array $job ): string {
		ob_start();
		$this->page->render_actions( $id, $status, Ui::str_of( $job, 'type' ), $job );

		return '<div class="perflocale-ui-inline-actions">' . ob_get_clean() . '</div>';
	}

	/**
	 * The notes of a job (JobNotes) in their own block, or ''.
	 *
	 * @param array<string, mixed>     $job    Summary row.
	 * @param array<int|string, mixed> $result Its result.
	 * @return string Escaped markup.
	 */
	private static function notes( array $job, array $result ): string {
		$html = JobNotes::html( Ui::str_of( $job, 'status' ), Ui::str_of( $job, 'type' ), $result );

		return '' !== $html ? '<div class="perflocale-ui-job__notes">' . $html . '</div>' : '';
	}

	/**
	 * The hidden details panel of a stopped job, which jobs.js fills on Details.
	 *
	 * @param string $id Job id.
	 * @return string
	 */
	private static function detail_panel( string $id ): string {
		return '<div class="perflocale-ui-job__detail" data-perflocale-job-detail="' . esc_attr( $id ) . '" hidden><div class="perflocale-jobs-detail-cell">'
			. esc_html__( 'Loading details…', 'perflocale' ) . '</div></div>';
	}

	/**
	 * The "Needs attention" card: failed jobs with the cause they stored, paged; shown only when there is one,
	 * and with a line instead when they could not be read.
	 *
	 * @param array{total: int, pages: int, paged: int}|null $page    JobHistory::page() of the stopped jobs.
	 * @param array<string, array<string, mixed>>            $jobs    The page's jobs this user may handle.
	 * @param array<string, array<int|string, mixed>>        $results Their results.
	 * @param string                                         $base    Page-link base URL.
	 * @return void
	 */
	private function render_stopped( ?array $page, array $jobs, array $results, string $base ): void {
		if ( null === $page ) {
			echo Ui::card_open( Ui::needs_title(), 'perflocale-ui-jobs-needs', 'perflocale-ui-card--alert' ) . '<div class="perflocale-ui-card__body"><p>' . esc_html__( 'The stopped jobs could not be read. Reload the page to try again.', 'perflocale' ) . '</p></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			return;
		}

		if ( [] === $jobs && $page['pages'] < 2 ) {
			return;
		}

		$kept = self::kept_foot( JobHistory::failed_ttl(), true );

		if ( [] === $jobs ) {
			echo Ui::card_open( Ui::needs_title(), 'perflocale-ui-jobs-needs', 'perflocale-ui-card--alert' ) . self::others_line() . Ui::pagination( $page['total'], $page['paged'], $page['pages'], 'stopped_paged', $base ) . $kept . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			return;
		}

		echo Ui::needs_list( Ui::needs_title(), self::stopped_rows( $jobs, $results, $this->stopped_actions( ... ) ), 'perflocale-ui-jobs-needs', 'perflocale-ui-card--alert', Ui::pagination( $page['total'], $page['paged'], $page['pages'], 'stopped_paged', $base ) . $kept ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui; the buttons are JobsPage's own escaped markup.
	}

	/**
	 * The buttons of a stopped job (JobsPage::render_actions()).
	 *
	 * @param string               $id  Job id.
	 * @param array<string, mixed> $job Summary row.
	 * @return string Escaped markup.
	 */
	private function stopped_actions( string $id, array $job ): string {
		ob_start();
		$this->page->render_actions( $id, Ui::str_of( $job, 'status' ), Ui::str_of( $job, 'type' ), $job );

		return (string) ob_get_clean();
	}

	/**
	 * The "Needs attention" rows for Ui::needs_list(), one per stopped job: what stopped and why, items done, its buttons.
	 *
	 * @param array<string, array<string, mixed>>      $jobs    Stopped jobs.
	 * @param array<string, array<int|string, mixed>>  $results Their results.
	 * @param callable(string, array<string, mixed>): string $actions The job's buttons (JobsPage::render_actions() markup).
	 * @return array<int, array<string, mixed>>
	 */
	public static function stopped_rows( array $jobs, array $results, callable $actions ): array {
		$rows = [];

		foreach ( $jobs as $id => $job ) {
			$id    = (string) $id;
			$cause = trim( Ui::str_of( $job, 'error' ) );
			$first = $results[ $id ]['first_error'] ?? '';

			if ( '' === $cause && is_string( $first ) ) {
				$cause = trim( $first );
			}

			$total = Ui::int_of( $job, 'total' );
			$meta  = [];

			if ( $total > 1 ) {
				/* translators: 1: items done, 2: items in total */
				$meta[] = sprintf( __( '%1$s of %2$s items were done.', 'perflocale' ), number_format_i18n( Ui::int_of( $job, 'processed' ) ), number_format_i18n( $total ) );
			}

			$hook = Ui::str_of( $job, 'hook' );

			$rows[] = [
				'tone'  => 'stopped',
				'pill'  => __( 'Stopped', 'perflocale' ),
				'text'  => sprintf(
					/* translators: 1: job name, 2: why it stopped */
					_x( '%1$s: %2$s', 'stopped job: name, cause', 'perflocale' ),
					JobNames::label( Ui::str_of( $job, 'type' ) ),
					'' !== $cause ? $cause : __( 'The job stored no reason. Open the details for its log.', 'perflocale' )
				),
				'extra' => implode( ' · ', $meta ),
				'when'  => Ui::int_of( $job, 'updated_at' ),
				'html'  => ( '' !== $hook ? '<code class="perflocale-ui-hook">' . esc_html( $hook ) . '</code>' : '' )
					. self::notes( $job, $results[ $id ] ?? [] )
					. '<div class="perflocale-ui-inline-actions">' . $actions( $id, $job ) . '</div>'
					. self::detail_panel( $id ),
			];
		}

		return $rows;
	}

	/**
	 * The line of a card whose jobs are all somebody else's (JobAccess::visible() left none).
	 *
	 * @return string
	 */
	private static function others_line(): string {
		return '<div class="perflocale-ui-card__body"><p class="perflocale-ui-muted">' . esc_html__( 'The jobs here belong to other people.', 'perflocale' ) . '</p></div>';
	}

	/**
	 * Running and queued jobs, in the table jobs.js polls.
	 *
	 * @param array<string, array<string, mixed>>|null $active Running and queued jobs; null when they could not be read.
	 * @param array<string, array<string, mixed>>      $jobs   Those this user may handle.
	 * @param bool                                     $more   More jobs wait than were read.
	 * @return void
	 */
	private function render_running( ?array $active, array $jobs, bool $more = false ): void {
		echo Ui::card_open( __( 'Running now', 'perflocale' ), 'perflocale-ui-jobs-run' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		if ( null === $active ) {
			echo '<div class="perflocale-ui-card__body"><p>' . esc_html__( 'The running jobs could not be read. Reload the page to try again.', 'perflocale' ) . '</p></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
			return;
		}

		if ( [] === $jobs ) {
			echo ( [] === $active ? '<div class="perflocale-ui-card__body"><p class="perflocale-ui-muted">' . esc_html__( 'Nothing is running right now.', 'perflocale' ) . '</p></div>' : self::others_line() ) . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
			return;
		}

		$time = __( 'Started', 'perflocale' );
		echo self::table_open( __( 'Running jobs', 'perflocale' ), $time, 'perflocale-jobs-table' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where built.

		foreach ( $jobs as $id => $job ) {
			$status  = Ui::str_of( $job, 'status' );
			$started = 'running' === $status ? Ui::int_of( $job, 'started_at' ) : 0;
			$at      = Ui::int_of( $job, 'updated_at' );
			$cells   = [
				'status'  => self::progress_cell( $status, $job ),
				// jobs.js drops the title when it shows a newer time than data-perflocale-updated-at.
				'time'    => Ui::timed( $started > 0 ? Ui::ago( $started ) : __( 'Not started yet', 'perflocale' ), $started, ' data-perflocale-cell="started"' )
					/* translators: %s: how long ago, e.g. "5 minutes ago". */
					. '<div class="perflocale-ui-muted">' . sprintf( esc_html__( 'Updated %s', 'perflocale' ), Ui::timed( $at > 0 ? Ui::ago( $at ) : '-', $at, ' data-perflocale-cell="updated" data-perflocale-updated-at="' . esc_attr( (string) $at ) . '"' ) ) . '</div>',
				'runtime' => '<span data-perflocale-cell="runtime">' . esc_html( $started > 0 ? self::run_time( $job, time() ) : '-' ) . '</span>',
				'actions' => $this->actions( (string) $id, $status, $job ),
			];

			echo self::job_body( (string) $id, $job, $cells, self::notes( $job, [] ), $time, ' data-perflocale-job-row="' . esc_attr( (string) $id ) . '"' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where built.
		}

		echo '</table></div>' . ( $more ? '<div class="perflocale-ui-card__foot">' . esc_html__( 'More jobs are waiting than are listed here.', 'perflocale' ) . '</div>' : '' ) . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The status cell of a queued or running job: its pill, progress bar, stage and items done.
	 *
	 * @param string               $status 'queued' or 'running'.
	 * @param array<string, mixed> $job    Summary row.
	 * @return string Escaped markup.
	 */
	private static function progress_cell( string $status, array $job ): string {
		$progress  = max( 0, min( 100, Ui::int_of( $job, 'progress' ) ) );
		$processed = Ui::int_of( $job, 'processed' );
		$total     = Ui::int_of( $job, 'total' );
		$stage     = 'running' === $status ? JobsPage::stage_text( Ui::str_of( $job, 'stage' ), $processed, $total ) : '';
		/* translators: 1: overall progress in percent, 2: the current stage and its progress, e.g. "Posts: 120 of 500" */
		$value = '' !== $stage ? ' aria-valuetext="' . esc_attr( sprintf( __( '%1$s%% (%2$s)', 'perflocale' ), number_format_i18n( $progress ), $stage ) ) . '"' : '';

		// jobs.js rewrites the progress cell's first text node and the bar's value, and shows it once the job runs.
		return '<span data-perflocale-cell="status"><span class="perflocale-jobs-status ' . esc_attr( $status ) . '">' . esc_html( 'running' === $status ? __( 'Running', 'perflocale' ) : __( 'Queued', 'perflocale' ) ) . '</span></span>'
			. '<div data-perflocale-cell="progress"' . ( 'running' === $status ? '' : ' hidden' ) . '>' . esc_html( $progress . '%' )
			. '<progress class="perflocale-jobs-progress" max="100" value="' . esc_attr( (string) $progress ) . '"' . $value . ' aria-label="' . esc_attr__( 'Job progress', 'perflocale' ) . '"></progress>'
			. '<div class="perflocale-jobs-stage" data-perflocale-cell="stage">' . esc_html( $stage ) . '</div>'
			// Hidden, not left out: jobs.js fills it once the job counts items. The stage line counts the same ones.
			. '<span class="perflocale-ui-muted" data-perflocale-cell="items"' . ( $total > 1 && '' === $stage ? '' : ' hidden' ) . '>' . esc_html( self::items( $processed, $total ) ) . '</span>'
			. '</div>';
	}

	/**
	 * "4 of 10 items", '' without a total and for a job of one item.
	 *
	 * @param int $processed Items done.
	 * @param int $total     Items in total.
	 * @return string Plain text.
	 */
	private static function items( int $processed, int $total ): string {
		/* translators: 1: items done, 2: items in total */
		return $total > 1 ? sprintf( __( '%1$s of %2$s items', 'perflocale' ), number_format_i18n( $processed ), number_format_i18n( $total ) ) : '';
	}

	/**
	 * How far a canceled job came: "40% · 4 of 10 items", '' for one that did nothing.
	 *
	 * @param array<string, mixed> $job Summary row.
	 * @return string Escaped markup.
	 */
	private static function came_to( array $job ): string {
		$progress = max( 0, min( 100, Ui::int_of( $job, 'progress' ) ) );
		$parts    = array_filter( [ $progress > 0 ? $progress . '%' : '', self::items( Ui::int_of( $job, 'processed' ), Ui::int_of( $job, 'total' ) ) ] );

		return [] === $parts ? '' : '<div class="perflocale-ui-muted">' . esc_html( implode( ' · ', $parts ) ) . '</div>';
	}

	/**
	 * Recently finished and canceled jobs, paged, with how long they are kept.
	 *
	 * @param array{rows: array<string, array<string, mixed>>, total: int, pages: int, paged: int}|null $page JobHistory::page() of the complete jobs.
	 * @param array<string, array<string, mixed>>                                                       $jobs    The page's jobs this user may handle.
	 * @param array<string, array<int|string, mixed>>                                                   $results Results of the jobs whose notes need one.
	 * @param string                                                                                    $base    Page-link base URL.
	 * @return void
	 */
	private function render_finished( ?array $page, array $jobs, array $results, string $base ): void {
		echo Ui::card_open( __( 'Recently finished', 'perflocale' ), 'perflocale-ui-jobs-done' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		if ( null === $page ) {
			echo '<div class="perflocale-ui-card__body"><p>' . esc_html__( 'The finished jobs could not be read. Reload the page to try again.', 'perflocale' ) . '</p></div>';
		} elseif ( [] === $page['rows'] ) {
			echo '<div class="perflocale-ui-card__body"><p class="perflocale-ui-muted">' . esc_html__( 'No job finished recently.', 'perflocale' ) . '</p></div>';
		} elseif ( [] === $jobs ) {
			echo self::others_line(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
		}

		if ( [] !== $jobs ) {
			$time = __( 'Finished', 'perflocale' );
			echo self::table_open( __( 'Recently finished', 'perflocale' ), $time ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where built.

			foreach ( $jobs as $id => $job ) {
				$canceled = 'canceled' === Ui::str_of( $job, 'status' );
				$ended    = Ui::int_of( $job, 'completed_at' );
				$ended    = $ended > 0 ? $ended : Ui::int_of( $job, 'updated_at' );
				$cells    = [
					'status'  => Ui::pill( $canceled ? 'missing' : 'done', $canceled ? __( 'Canceled', 'perflocale' ) : __( 'Done', 'perflocale' ) ) . ( $canceled ? self::came_to( $job ) : '' ),
					'time'    => Ui::timed( $ended > 0 ? Ui::ago( $ended ) : '-', $ended ),
					'runtime' => esc_html( self::run_time( $job, $ended ) ),
					'actions' => $this->actions( (string) $id, $canceled ? 'canceled' : 'complete', $job ),
				];

				echo self::job_body( (string) $id, $job, $cells, self::notes( $job, $results[ (string) $id ] ?? [] ), $time ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where built.
			}

			echo '</table></div>';
		}

		if ( null !== $page ) {
			echo Ui::pagination( $page['total'], $page['paged'], $page['pages'], 'paged', $base ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		}

		echo self::kept_foot( JobHistory::history_ttl(), false ) . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in kept_foot; fixed markup.
	}

	/**
	 * The card foot saying how long finished or failed jobs are kept; a retention of 0 keeps them until deleted.
	 *
	 * @param int  $ttl    JobHistory::history_ttl() or failed_ttl().
	 * @param bool $failed Whether this is the failed jobs' line.
	 * @return string
	 */
	private static function kept_foot( int $ttl, bool $failed ): string {
		if ( 0 === $ttl ) {
			$text = $failed ? __( 'Failed jobs are kept until you delete them.', 'perflocale' ) : __( 'Finished jobs are kept until you delete them.', 'perflocale' );
		} else {
			/* translators: %s: a time span such as "7 days" */
			$text = sprintf( $failed ? __( 'Failed jobs are kept for %s.', 'perflocale' ) : __( 'Finished jobs are kept for %s.', 'perflocale' ), human_time_diff( 0, $ttl ) );
		}

		return '<div class="perflocale-ui-card__foot">' . esc_html( $text ) . '</div>';
	}

	/**
	 * Maintenance tasks, open: name, hook, last and next run; the title says whether one is late.
	 *
	 * @param string $engine Engine name.
	 * @return void
	 */
	private function render_tasks( string $engine ): void {
		[ 'rows' => $rows, 'overdue' => $overdue ] = JobsPage::task_rows();

		echo self::tasks_card( $rows, $overdue, $engine ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where built.
	}

	/**
	 * How long a task's last run took, for the tooltip of its time; '' when not measured.
	 *
	 * @param int $ms Milliseconds.
	 * @return string
	 */
	private static function took( int $ms ): string {
		if ( $ms <= 0 ) {
			return '';
		}

		return ' · ' . ( $ms < 1000
			/* translators: %d: number of milliseconds */
			? sprintf( __( 'took %d ms', 'perflocale' ), $ms )
			/* translators: %s: number of seconds with one decimal, e.g. "1.5" */
			: sprintf( __( 'took %s s', 'perflocale' ), number_format_i18n( $ms / 1000, 1 ) ) );
	}

	/**
	 * Why tasks do not run or run late on WP-Cron, and what helps. Action Scheduler catches up by itself.
	 *
	 * @param string $engine  Engine name.
	 * @param bool   $overdue Whether a task is late.
	 * @return string Escaped markup.
	 */
	private static function cron_warnings( string $engine, bool $overdue ): string {
		if ( 'wp_cron' !== $engine ) {
			return '';
		}

		$loaded   = function_exists( 'as_enqueue_async_action' );
		$settings = admin_url( 'admin.php?page=perflocale-settings&tab=performance' );
		$off      = defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' );

		if ( ! $off && ! $overdue ) {
			return '';
		}

		ob_start();
		?>
		<div class="perflocale-ui-card__body">
			<?php if ( $off ) : ?>
			<div class="notice notice-error inline perflocale-ui-notice"><p>
				<strong><?php esc_html_e( 'WP-Cron is disabled on this site.', 'perflocale' ); ?></strong>
				<?php
				// The text marks the constant with backticks; its translations do too.
				echo wp_kses( (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', esc_html__( 'The `DISABLE_WP_CRON` constant is set, so scheduled events will not fire unless an external trigger hits wp-cron.php (typically a server cron job that pings the URL every few minutes).', 'perflocale' ) ), [ 'code' => [] ] );
				?>
				<br>
				<?php
				if ( $loaded ) {
					/* translators: %s is the URL of the Settings → Performance tab. */
					printf( wp_kses_post( __( 'Action Scheduler is loaded - switch the engine to "Action Scheduler (auto)" in <a href="%s">Settings → Performance</a> to bypass WP-Cron entirely.', 'perflocale' ) ), esc_url( $settings ) );
				} else {
					esc_html_e( 'Without an external cron trigger, the recurring tasks below will stop running.', 'perflocale' );
				}
				?>
			</p></div>
			<?php endif; ?>
			<?php if ( $overdue ) : ?>
			<div class="notice notice-warning inline perflocale-ui-notice"><p>
				<strong><?php esc_html_e( 'WP-Cron drift detected.', 'perflocale' ); ?></strong>
				<?php esc_html_e( 'One or more scheduled tasks are overdue. WP-Cron only fires when traffic hits the site - on low-traffic stores, daily events can be delayed by hours or days.', 'perflocale' ); ?>
				<br>
				<?php
				if ( $loaded ) {
					/* translators: %s is the URL of the Settings → Performance tab. */
					printf( wp_kses_post( __( 'Action Scheduler is loaded - switch the engine in <a href="%s">Settings → Performance</a> for catch-up behaviour.', 'perflocale' ) ), esc_url( $settings ) );
				} else {
					esc_html_e( 'Consider installing Action Scheduler (or a plugin that bundles it, like WooCommerce) - it persists schedules to the database and catches up on missed runs.', 'perflocale' );
				}
				?>
			</p></div>
			<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * The maintenance tasks card; each time has its full date and time as a title.
	 *
	 * @param array<int, array{label: string, description: string, hook: string, next_run: int|null, in_progress: bool, overdue: bool, last_run: array{ran_at: int, duration_ms: int}|null}> $rows    JobsPage::task_rows() rows.
	 * @param bool                                                                                                                                                                                          $overdue Whether one is late.
	 * @param string $engine Engine name.
	 * @return string
	 */
	private static function tasks_card( array $rows, bool $overdue, string $engine ): string {
		$summary = __( 'Maintenance tasks', 'perflocale' );
		$waiting = array_filter( $rows, static fn( array $row ): bool => null === $row['next_run'] && ! $row['in_progress'] );

		// A task without a next run is not on schedule; its row says so.
		if ( $overdue || [] === $waiting ) {
			$summary .= ' · ' . ( $overdue ? __( 'one or more are late', 'perflocale' ) : __( 'all on schedule', 'perflocale' ) );
		}

		$html = Ui::card_open( $summary, 'perflocale-ui-jobs-tasks' ) . self::cron_warnings( $engine, $overdue ) . '<div class="perflocale-ui-table-wrap"><table class="widefat striped perflocale-ui-table"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Task', 'perflocale' ) . '</th><th scope="col">' . esc_html__( 'Last run', 'perflocale' ) . '</th><th scope="col">' . esc_html__( 'Next run', 'perflocale' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$ran  = null !== $row['last_run'] ? $row['last_run']['ran_at'] : 0;
			$last = $ran > 0 ? '<span title="' . esc_attr( Ui::full_time( $ran ) . self::took( $row['last_run']['duration_ms'] ) ) . '">' . esc_html( Ui::ago( $ran ) ) . '</span>' : esc_html__( 'Never', 'perflocale' );

			if ( null === $row['next_run'] ) {
				$next = esc_html( $row['in_progress'] ? __( 'Running', 'perflocale' ) : __( 'Not scheduled', 'perflocale' ) );
			} elseif ( $row['overdue'] ) {
				/* translators: %s: time span, e.g. "3 hours" */
				$next = '<span title="' . esc_attr( Ui::full_time( $row['next_run'] ) ) . '">' . Ui::pill( 'outdated', sprintf( __( '%s late', 'perflocale' ), human_time_diff( $row['next_run'] ) ) ) . '</span>';
			} else {
				/* translators: %s: time span, e.g. "3 hours" */
				$next = Ui::timed( $row['next_run'] > time() ? sprintf( __( 'in %s', 'perflocale' ), human_time_diff( $row['next_run'] ) ) : __( 'Due now', 'perflocale' ), $row['next_run'] );
			}

			$html .= '<tr><td>' . esc_html( $row['label'] ) . ' <code class="perflocale-ui-hook">' . str_replace( '_', '_<wbr>', esc_html( $row['hook'] ) ) . '</code><br><span class="perflocale-ui-muted">' . esc_html( $row['description'] ) . '</span></td>'
				. '<td>' . $last . '</td><td>' . $next . '</td></tr>';
		}

		return $html . '</tbody></table></div>' . Ui::card_close();
	}

	/**
	 * How jobs run: the engine and the Action Scheduler history link.
	 *
	 * @param string $engine Engine name.
	 * @return void
	 */
	private function render_how( string $engine ): void {
		echo Ui::card_open( __( 'How jobs run', 'perflocale' ), 'perflocale-ui-jobs-how' ) . '<div class="perflocale-ui-card__body"><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		if ( 'action_scheduler' === $engine ) {
			printf(
				/* translators: %s: URL of the Scheduled Actions screen */
				wp_kses_post( __( 'Through Action Scheduler. Full history is under <a href="%s">Tools → Scheduled Actions</a>.', 'perflocale' ) ),
				esc_url( admin_url( 'tools.php?page=action-scheduler&s=perflocale' ) )
			);
		} elseif ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			// Core then never spawns WP-Cron from a page load (_wp_cron() in wp-includes/cron.php).
			echo esc_html__( "Jobs run when your server's cron job calls WP-Cron. Starting on site visits is turned off.", 'perflocale' );
		} else {
			// A page load or a server cron hit on wp-cron.php runs it (ALTERNATE_WP_CRON too); PerfLocale starts no job itself.
			echo esc_html__( 'Jobs run through WP-Cron, which starts on a site visit or a server cron job. On a quiet site with no server cron job, jobs wait for the next visit.', 'perflocale' );
		}

		echo '</p></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}
}
