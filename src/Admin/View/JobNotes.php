<?php
/**
 * The notes under a background job: what it kept, left out, refused or changed.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Background\JobState;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Drawn from the job's stored result, the same for a running, finished, canceled or failed job.
 */
final class JobNotes {

	/**
	 * Job types whose result counts rows kept in the source language (`kept`, `first_warning`, `redo_notes`).
	 */
	private const KEPT_RESULT_TYPES = [ 'bulk_translate', 'site_translate' ];

	/**
	 * Migration job types whose result lists source items left out (`skipped`, `left_out`), by source.
	 */
	private const ATTENTION_RESULT_TYPES = [
		'polylang_migration'       => 'polylang',
		'translatepress_migration' => 'translatepress',
	];

	/**
	 * Import job types whose result can name root posts a language prefix takes (`slug_clashes`).
	 */
	private const CLASH_RESULT_TYPES = [ 'data_import', 'wpml_migration', 'polylang_migration', 'translatepress_migration' ];

	/**
	 * Job types whose finished row reports what they changed, by count.
	 */
	private const COUNT_RESULT_TYPES = [ 'template_refs_backfill', 'template_refs_fanout', 'sqlite_group_repair' ];

	/**
	 * Job types whose result carries the first failed item's error (`first_error`), shown on a finished or canceled row.
	 */
	private const FIRST_ERROR_RESULT_TYPES = [ 'bulk_translate', 'site_translate', 'bulk_string_translate', 'string_scan', 'auto_translate', 'xliff_import' ];

	/**
	 * Characters of the first error a row shows; the job's details hold all of it.
	 */
	private const FIRST_ERROR_SHOWN = 140;

	/**
	 * Whether a row needs its job's result: the kept count, the first error, the refused posts, or a finished Content ReSync run's note.
	 *
	 * @param mixed $status Job status.
	 * @param mixed $type   Job type slug.
	 * @return bool
	 */
	public static function shows_result( $status, $type ): bool {
		return self::shows_kept( $status, $type ) || self::shows_first_error( $status, $type ) || self::shows_refused( $status, $type ) || ( 'complete' === $status && ( 'content_resync' === $type || in_array( $type, self::CLASH_RESULT_TYPES, true ) ) );
	}

	/**
	 * The notes of a job, or '' when it has none.
	 *
	 * @param string                   $status Job status.
	 * @param string                   $type   Job type slug.
	 * @param array<int|string, mixed> $result The job's decoded result when shows_result() holds for the row, else [].
	 * @return string Escaped markup.
	 */
	public static function html( string $status, string $type, array $result ): string {
		ob_start();
		self::render( $status, $type, $result );

		return trim( (string) ob_get_clean() );
	}

	/**
	 * Prints the notes.
	 *
	 * @param string                   $status Job status.
	 * @param string                   $type   Job type slug.
	 * @param array<int|string, mixed> $result The job's decoded result.
	 * @return void
	 */
	private static function render( string $status, string $type, array $result ): void {
		// Finished machine-translation jobs report rows kept in the source language; only those types read the result.
		$kept          = 0;
		$first_warning = '';
		$redo_notes    = [];
		$redo_more     = 0;
		if ( self::shows_kept( $status, $type ) ) {
			$kept          = max( 0, Scalar::int( $result['kept'] ?? 0 ) );
			$first_warning = trim( Scalar::str( $result['first_warning'] ?? '' ) );

			// Every pair an earlier stopped run left gets its own line; the first warning is not repeated.
			foreach ( is_array( $result['redo_notes'] ?? null ) ? $result['redo_notes'] : [] as $note ) {
				if ( is_string( $note ) && '' !== trim( $note ) && trim( $note ) !== $first_warning ) {
					$redo_notes[] = trim( $note );
				}
			}

			$redo_more = is_numeric( $result['redo_notes_more'] ?? null ) ? max( 0, (int) $result['redo_notes_more'] ) : 0;
		}

		// A finished or canceled job whose items failed names the first error.
		$first_error = self::shows_first_error( $status, $type ) ? ( $result['first_error'] ?? '' ) : '';
		$first_error = is_string( $first_error ) ? trim( $first_error ) : '';

		// A migration that left source items out lists them.
		$attention = self::shows_attention( $status, $type )
			? \PerfLocale\Migration\MigrationRunner::skipped_lines( self::ATTENTION_RESULT_TYPES[ $type ], array_filter( $result, 'is_string', ARRAY_FILTER_USE_KEY ) )
			: [];

		// An import's root posts a language prefix now takes.
		if ( 'complete' === $status && in_array( $type, self::CLASH_RESULT_TYPES, true ) ) {
			$attention = array_merge( $attention, \PerfLocale\Migration\MigrationRunner::protection_lines( $result ), \PerfLocale\Migration\MigrationRunner::clash_lines( $result ) );
		}

		// A Polylang job under a non-default conflict policy says so: the policy it ran under, or the one it will read.
		$policy_line = '';

		if ( 'polylang_migration' === $type ) {
			$ran         = is_array( $result['conflict_policy'] ?? null ) ? $result['conflict_policy'] : null;
			$policy_line = \PerfLocale\Migration\PolylangImporter::policy_line( null !== $ran && JobState::is_terminal( (string) $status ) ? $ran : \PerfLocale\Migration\PolylangImporter::conflict_policies() );
		}

		// A finished Content ReSync run that stopped early or left pairs says why (a fixed stop in the viewer's language);
		// pairs refused for the PHP memory limit are listed.
		$resync_note   = '';
		$resync_memory = [];
		$resync_empty  = '';
		$resync_total  = 0;
		if ( $status === 'complete' && $type === 'content_resync' && \PerfLocale\Util\ResyncSwitch::on() ) {
			$resync        = $result;
			$stop_text     = \PerfLocale\Admin\ResyncNotices::stop_text( Scalar::str( $resync['stopped'] ?? '' ) );
			$resync_note   = ( '' !== Scalar::str( $resync['stopped'] ?? '' ) || Scalar::int( $resync['not_processed'] ?? 0 ) > 0 )
				? trim( '' !== $stop_text ? $stop_text : Scalar::str( $resync['first_error'] ?? '' ) )
				: '';
			$resync_memory = \PerfLocale\Admin\ResyncNotices::memory_listed( $resync );
			$resync_total  = \PerfLocale\Admin\ResyncNotices::memory_total( $resync, count( $resync_memory ) );
			$resync_empty  = empty( $resync['emptied'] ) ? '' : \PerfLocale\Resync\EmptiedFields::line( $resync['emptied'] );
		}

		$imported = 'complete' === $status && 'data_import' === $type && is_numeric( $result['imported'] ?? null ) ? max( 0, (int) $result['imported'] ) : null;
		?>
				<?php if ( null !== $imported ) : ?>
					<div class="perflocale-jobs-stage">
						<?php
						/* translators: %s: number of rows. */
						echo esc_html( sprintf( _n( '%s row imported.', '%s rows imported.', $imported, 'perflocale' ), number_format_i18n( $imported ) ) );
						?>
					</div>
				<?php endif; if ( 'complete' === $status && in_array( $type, [ 'template_refs_backfill', 'template_refs_fanout' ], true ) ) : ?>
					<div class="perflocale-jobs-stage">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: templates and template parts read, 2: of those, the ones updated, 3: menu and pattern references pointed at a translation. */
								__( 'Templates and template parts read: %1$d; updated: %2$d; menu and pattern references pointed at their translation: %3$d.', 'perflocale' ),
								is_numeric( $result['read'] ?? null ) ? max( 0, (int) $result['read'] ) : 0,
								is_numeric( $result['updated'] ?? null ) ? max( 0, (int) $result['updated'] ) : 0,
								is_numeric( $result['references'] ?? null ) ? max( 0, (int) $result['references'] ) : 0
							)
						);
						?>
					</div>
				<?php endif; if ( 'complete' === $status && 'sqlite_group_repair' === $type ) : ?>
					<div class="perflocale-jobs-stage">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: string groups created, 2: string links moved into their string's group, 3: links written for translated strings that had none, 4: unused string groups deleted, 5: links left where they were. */
								__( 'String groups created: %1$d; links moved: %2$d; links written: %3$d; empty groups deleted: %4$d; links left where they were: %5$d.', 'perflocale' ),
								is_numeric( $result['groups_created'] ?? null ) ? max( 0, (int) $result['groups_created'] ) : 0,
								is_numeric( $result['links_moved'] ?? null ) ? max( 0, (int) $result['links_moved'] ) : 0,
								is_numeric( $result['links_written'] ?? null ) ? max( 0, (int) $result['links_written'] ) : 0,
								is_numeric( $result['groups_deleted'] ?? null ) ? max( 0, (int) $result['groups_deleted'] ) : 0,
								is_numeric( $result['links_left'] ?? null ) ? max( 0, (int) $result['links_left'] ) : 0
							)
						);
						?>
					</div>
				<?php endif; ?>
				<?php self::render_refused( self::shows_refused( $status, $type ) && is_numeric( $result['refused'] ?? null ) ? (int) $result['refused'] : 0 ); self::render_result_notes( $policy_line, $attention, $first_error ); if ( $resync_note !== '' ) : ?>
					<div class="perflocale-jobs-warning"><?php echo esc_html( $resync_note ); ?></div>
				<?php endif; if ( '' !== $resync_empty ) : ?>
					<div class="perflocale-jobs-stage"><?php echo esc_html( $resync_empty ); ?></div>
				<?php endif; if ( [] !== $resync_memory ) : ?>
					<div class="perflocale-jobs-warning">
						<?php echo esc_html( \PerfLocale\Admin\ResyncNotices::memory_note( $resync_memory, $resync_total ) ); ?>
						<ul>
							<?php foreach ( array_slice( $resync_memory, 0, 10 ) as $refusal ) : ?>
								<li><?php echo wp_kses( \PerfLocale\Admin\ResyncNotices::memory_line( $refusal, true ), [ 'a' => [ 'href' => [] ] ] ); ?></li>
							<?php endforeach; ?>
						</ul>
						<?php
						// Ten lines, as the result notice: each line reads its posts' columns.
						$memory_more = count( $resync_memory ) - 10;
						if ( $memory_more > 0 ) {
							/* translators: %d: number of further warnings of the same kind that are not listed. */
							echo esc_html( sprintf( _n( '%d more is not listed.', '%d more are not listed.', $memory_more, 'perflocale' ), $memory_more ) );
						}
						?>
					</div>
				<?php endif; if ( $kept > 0 || $first_warning !== '' || [] !== $redo_notes || $redo_more > 0 ) : ?>
					<div class="perflocale-jobs-warning">
						<?php
						if ( $kept > 0 ) {
							echo esc_html(
								sprintf(
									/* translators: %d: number of created translations whose content stayed in the source language. */
									_n( '%d created translation kept the source-language content.', '%d created translations kept the source-language content.', $kept, 'perflocale' ),
									$kept
								)
							);
						}
						?>
						<?php if ( $first_warning !== '' ) : ?>
							<strong><?php esc_html_e( 'First warning:', 'perflocale' ); ?></strong>
							<?php echo esc_html( $first_warning ); ?>
						<?php endif; if ( [] !== $redo_notes ) : ?>
							<ul>
								<?php foreach ( $redo_notes as $note ) : ?>
									<li><?php echo esc_html( $note ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; if ( $redo_more > 0 ) : ?>
							<?php
							/* translators: %d: number of further warnings of the same kind that are not listed. */
							echo esc_html( sprintf( _n( '%d more is not listed.', '%d more are not listed.', $redo_more, 'perflocale' ), $redo_more ) );
							?>
						<?php endif; ?>
					</div>
				<?php endif; ?>
		<?php
	}

	/**
	 * The lines from a finished row's result under its status: a Polylang job's policy line and left-out items, and the
	 * first error. Prints nothing without any.
	 *
	 * @param string        $policy_line Language conflict policy line, or ''.
	 * @param array<string> $attention   Lines of items left out.
	 * @param string        $first_error The result's first error, or ''.
	 * @return void
	 */
	private static function render_result_notes( string $policy_line, array $attention, string $first_error ): void {
		self::render_migration_notes( $policy_line, $attention );
		self::render_first_error( $first_error );
	}

	/**
	 * A Polylang job's policy line and left-out items, and an import's slug clashes; nothing otherwise.
	 *
	 * @param string        $policy_line Language conflict policy line, or ''.
	 * @param array<string> $attention   Lines of items left out.
	 * @return void
	 */
	private static function render_migration_notes( string $policy_line, array $attention ): void {
		if ( $policy_line !== '' ) {
			echo '<div class="perflocale-jobs-warning">' . esc_html( $policy_line ) . '</div>';
		}

		if ( $attention !== [] ) {
			echo '<div class="perflocale-jobs-warning"><strong>' . esc_html__( 'Needs attention:', 'perflocale' ) . '</strong> ' . esc_html( implode( ' ', $attention ) ) . '</div>';
		}
	}

	/**
	 * Whether a row shows its result's first error: a finished or canceled job of a FIRST_ERROR_RESULT_TYPES type (a
	 * failed row shows its own error).
	 *
	 * @param mixed $status Job status.
	 * @param mixed $type   Job type slug.
	 * @return bool
	 */
	private static function shows_first_error( $status, $type ): bool {
		return in_array( $status, [ 'complete', 'canceled' ], true ) && in_array( $type, self::FIRST_ERROR_RESULT_TYPES, true );
	}

	/**
	 * Whether a row shows how many posts an XLIFF import refused: an ended one, also a failed one.
	 *
	 * @param mixed $status Job status.
	 * @param mixed $type   Job type slug.
	 * @return bool
	 */
	private static function shows_refused( $status, $type ): bool {
		return 'xliff_import' === $type && in_array( $status, [ 'complete', 'failed', 'canceled' ], true );
	}

	/**
	 * The number of posts an XLIFF import refused, under the status; nothing without any.
	 *
	 * @param int $refused Posts.
	 * @return void
	 */
	private static function render_refused( int $refused ): void {
		if ( $refused > 0 ) {
			/* translators: %s: number of posts. */
			echo '<div class="perflocale-jobs-warning">' . esc_html( sprintf( _n( '%s post was not imported because it does not match the file.', '%s posts were not imported because they do not match the file.', $refused, 'perflocale' ), number_format_i18n( $refused ) ) ) . '</div>';
		}
	}

	/**
	 * The first error under the status, shortened (title and details hold all of it); nothing when there is none.
	 *
	 * @param string $first_error The result's first error, or ''.
	 * @return void
	 */
	private static function render_first_error( string $first_error ): void {
		if ( $first_error === '' ) {
			return;
		}

		$shown = mb_strlen( $first_error ) > self::FIRST_ERROR_SHOWN
			? mb_substr( $first_error, 0, self::FIRST_ERROR_SHOWN - 3 ) . '…'
			: $first_error;

		echo '<div class="perflocale-jobs-first-error" title="' . esc_attr( $first_error ) . '"><strong>' . esc_html__( 'First error:', 'perflocale' ) . '</strong> ' . esc_html( $shown ) . '</div>';
	}

	/**
	 * Whether a row shows how many created translations kept the source language (finished, KEPT_RESULT_TYPES).
	 *
	 * @param mixed $status Job status.
	 * @param mixed $type   Job type slug.
	 * @return bool
	 */
	private static function shows_kept( $status, $type ): bool {
		return self::shows_attention( $status, $type ) || ( 'complete' === $status && ( in_array( $type, self::KEPT_RESULT_TYPES, true ) || in_array( $type, self::COUNT_RESULT_TYPES, true ) ) );
	}

	/**
	 * Whether a row lists what its migration left out: also an unfinished one, as the next run starts after those items.
	 *
	 * @param mixed $status Job status.
	 * @param mixed $type   Job type slug.
	 * @return bool
	 */
	private static function shows_attention( $status, $type ): bool {
		return in_array( $status, [ 'complete', 'failed' ], true ) && is_string( $type ) && isset( self::ATTENTION_RESULT_TYPES[ $type ] );
	}
}
