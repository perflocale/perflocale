<?php
/**
 * Per-translation "Review update" screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Admin\ObjectLinks;
use PerfLocale\Automation\ChangeService;
use PerfLocale\Automation\PostPayload;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Database\Repository\PendingChangeRepository as Repo;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Helper;
use PerfLocale\Resync\DiffBudget;
use PerfLocale\Resync\SaveProbe;
use PerfLocale\Resync\Store;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The review of one held post change (`admin.php?page=perflocale-review-update&change=<id>`, no menu entry).
 * An id the viewer may not see answers the same 404 as a missing one; a viewer who is no approver sees the proposal
 * without the decision forms. The forms come before the diffs, so they stay reachable however long the diffs are;
 * source-language text shows only to a viewer who can read the source.
 *
 * @phpstan-import-type ChangeRow from Repo
 * @phpstan-import-type LiveRead from PostTarget
 */
final class ReviewUpdatePage {

	/** Id of the heading that names the group of decision forms. */
	private const ACTIONS_TITLE_ID = 'perflocale-review-actions-title';

	/** Id of the notice about the translation's state (a later edit, a first resync, an unfinished Apply). */
	private const HOLD_NOTICE_ID = 'perflocale-review-hold';

	/** Id of the warning that the viewer's HTML rules would change the proposal. */
	private const KSES_NOTICE_ID = 'perflocale-review-kses';

	/** Id of the line that says what Mark as up to date does. */
	private const KEEP_HELP_ID = 'perflocale-review-keep-help';

	/** Id of the line that says what Reject does. */
	private const REJECT_HELP_ID = 'perflocale-review-reject-help';

	/**
	 * The work budget of this screen's diffs.
	 *
	 * @var DiffBudget
	 */
	private DiffBudget $budget;

	/**
	 * Whether the viewer may decide held updates ({@see ChangeService::decision_refusal()}).
	 *
	 * @var bool
	 */
	private bool $decides = false;

	/** Start with a full diff budget. */
	public function __construct() {
		$this->budget = new DiffBudget();
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'perflocale_translate' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Read-only routing of a GET screen (every action posts with its own nonce): a non-negative integer through Scalar::int() and a key through sanitize_key(), neither output nor stored.
		$id      = Scalar::int( $_GET['change'] ?? 0 );
		$outcome = sanitize_key( Scalar::str( wp_unslash( $_GET['outcome'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput

		$row = $id > 0 && ChangeService::available() ? ( new Repo() )->find( $id ) : null;

		// A change the viewer may not see gets the answer of a missing one, so the answer never tells them apart.
		if ( null === $row || 'post' !== $row['object_type'] || ! ChangeService::may_act_on( $row, 'approve' ) ) {
			wp_die( esc_html__( 'The change no longer exists.', 'perflocale' ), '', [ 'response' => 404 ] );
		}

		$this->decides = ChangeService::may_decide( $row, 'approve' );

		$translation_id = $row['object_id'];
		$source_id      = $row['source_id'];
		$translation    = get_post( $translation_id );
		$source         = get_post( $source_id );
		$summary        = Repo::decode( $row['summary'] );
		$keys           = Scalar::strings( $summary['fields'] ?? [] );
		$read           = $translation instanceof \WP_Post ? PostTarget::read( $translation_id, $keys ) : null;
		$can_read_src   = $source instanceof \WP_Post && \PerfLocale\Util\ObjectPermission::read_text( $source );

		echo '<div class="wrap perflocale-review">';
		echo '<h1>' . esc_html__( 'Review update', 'perflocale' ) . '</h1>';

		$this->notice( $outcome, $translation_id );
		$this->header( $row, $translation, $source, $can_read_src );

		if ( Repo::STATUS_PENDING === $row['status'] ) {
			$this->pending( $row, $summary, $keys, $read, $source, $can_read_src, self::unfinished_apply( $row, $read ) );
		} elseif ( Repo::STATUS_APPLIED === $row['status'] ) {
			$this->applied( $row, $keys, $read );
		} else {
			echo '<p>' . esc_html( ChangeService::row_status_label( $row ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The outcome notice after a redirect; `post_locked` names the holder of a fresh lock that is not the viewer's.
	 *
	 * @param string $outcome        Outcome code ('' = none).
	 * @param int    $translation_id The translation.
	 * @return void
	 */
	private function notice( string $outcome, int $translation_id ): void {
		if ( '' === $outcome ) {
			return;
		}

		$result  = ChangeService::outcome( $outcome );
		$class   = 'kept_outdated' === $outcome ? 'notice-warning' : ( $result['ok'] ? 'notice-success' : 'notice-error' );
		$message = $result['message'];

		if ( 'post_locked' === $outcome ) {
			$holder = PostTarget::lock_user( $translation_id );
			$user   = $holder > 0 && get_current_user_id() !== $holder ? get_userdata( $holder ) : false;

			if ( $user instanceof \WP_User ) {
				/* translators: %s: the display name of the user editing the translation. */
				$message = sprintf( __( 'Nothing was written: %s is currently editing this translation.', 'perflocale' ), $user->display_name );
			}
		}

		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The translation, its source and language.
	 *
	 * @param array<string, int|string> $row          Change row.
	 * @phpstan-param ChangeRow $row
	 * @param \WP_Post|null             $translation  Translation.
	 * @param \WP_Post|null             $source       Source.
	 * @param bool                      $can_read_src Whether the viewer may read the source.
	 * @return void
	 */
	private function header( array $row, ?\WP_Post $translation, ?\WP_Post $source, bool $can_read_src ): void {
		echo '<table class="form-table perflocale-review__facts" role="presentation"><tbody>';

		$title = $translation instanceof \WP_Post ? get_the_title( $translation ) : __( '(deleted)', 'perflocale' );
		$edit  = $translation instanceof \WP_Post ? ObjectLinks::edit_url( $translation->ID ) : '';
		echo '<tr><th scope="row">' . esc_html__( 'Translation', 'perflocale' ) . '</th><td>';

		if ( '' !== $edit ) {
			echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}

		echo ' <span class="description">' . esc_html( \PerfLocale\Admin\ResyncNotices::language_label( $row['language_id'] ) ) . '</span></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Source', 'perflocale' ) . '</th><td>';

		if ( $source instanceof \WP_Post && $can_read_src ) {
			$src_edit = ObjectLinks::edit_url( $source->ID );
			echo '' !== $src_edit ? '<a href="' . esc_url( $src_edit ) . '">' . esc_html( get_the_title( $source ) ) . '</a>' : esc_html( get_the_title( $source ) );
		} elseif ( $source instanceof \WP_Post ) {
			echo esc_html__( 'A source you cannot read.', 'perflocale' );
		} else {
			echo esc_html__( '(deleted)', 'perflocale' );
		}

		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'perflocale' ) . '</th><td>' . esc_html( ChangeService::row_status_label( $row ) );

		// Why a waiting update is held, on its own line; a decided row shows its status only.
		if ( Repo::STATUS_PENDING === $row['status'] && '' !== Scalar::str( $row['reason'] ) && 'policy' !== $row['reason'] && 'approved' !== $row['reason'] ) {
			$texts = self::flag_texts( [ Scalar::str( $row['reason'] ) ] );
			/* translators: %s: why the update waits for review. */
			echo '<br><span class="description">' . esc_html( sprintf( __( 'Held because: %s', 'perflocale' ), (string) reset( $texts ) ) ) . '</span>';
		}

		echo '</td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * A pending change: summary, flags, warnings, the forms, parts, diffs.
	 *
	 * @param array<string, int|string> $row          Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<mixed>              $summary      Summary.
	 * @param array<int, string>        $keys         Field keys.
	 * @param array<string, mixed>|null $read         The live read.
	 * @phpstan-param LiveRead|null $read
	 * @param \WP_Post|null             $source       The source.
	 * @param bool                      $can_read_src Whether the viewer may read the source.
	 * @param bool                      $unfinished   Whether an Apply of this row died after its write (the next decision reconciles it).
	 * @return void
	 */
	private function pending( array $row, array $summary, array $keys, ?array $read, ?\WP_Post $source, bool $can_read_src, bool $unfinished ): void {
		$id      = $row['id'];
		$payload = Repo::decode( $row['payload'] );
		$allowed = $source instanceof \WP_Post && null !== $read ? PostPayload::approvable_keys( $source, $row['object_id'], $keys ) : false;
		$clean   = false === $allowed ? null : PostPayload::validate( $payload, $allowed );

		$unplaced = \PerfLocale\Resync\OwnershipProof::guard( $row['payload'], $row['summary'] );

		if ( false === $unplaced ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This update can\'t be applied because its saved data is incomplete. Mark the translation as up to date, or reject the update.', 'perflocale' ) . '</p></div>';
		} elseif ( $unplaced > 0 ) {
			/* translators: %d: number of source changes. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%d source change could not be placed next to a person\'s text. Translate it in the editor, then Mark as up to date.', '%d source changes could not be placed next to a person\'s text. Translate them in the editor, then Mark as up to date.', $unplaced, 'perflocale' ), $unplaced ) ) . '</p></div>';
			self::withheld_line( $summary );
		}

		$parts = self::summary_parts( $summary );

		if ( [] !== $parts ) {
			echo '<p class="perflocale-review__summary">' . esc_html( implode( ', ', $parts ) . '.' ) . '</p>';
		}

		$flags = Scalar::strings( $summary['flags'] ?? [] );
		// The Status row already says why the update is held.
		$shown = array_values( array_diff( $flags, [ Scalar::str( $row['reason'] ) ] ) );

		if ( [] !== $shown ) {
			echo '<ul class="perflocale-review__flags">';

			foreach ( array_unique( self::flag_texts( $shown ) ) as $text ) {
				echo '<li>' . esc_html( $text ) . '</li>';
			}

			echo '</ul>';
		}

		// A guarded row holds no content to apply (ChangeBuilder): Mark as up to date or Reject only.
		if ( 0 !== $unplaced && null !== $read && $source instanceof \WP_Post ) {
			$this->reject_form( $id, true );
			$this->keep_form( $id );
			$this->help_lines();
			$this->approver_line();

			return;
		}

		if ( null === $read || ! $source instanceof \WP_Post || null === $clean ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( null === $clean && null !== $read && $source instanceof \WP_Post ? ChangeService::outcome( 'invalid_payload' )['message'] : ChangeService::outcome( 'target_gone' )['message'] ) . '</p></div>';
			$this->reject_form( $id );
			$this->approver_line();

			return;
		}

		// A proposal holding source-language text is shown and applied only to a viewer who can read the source
		// (approve refuses it the same way).
		if ( ! $can_read_src && PostPayload::holds_source_text( $clean['parts'], $summary, $clean['parts_complete'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This update keeps text from a source you cannot read. Only a user who can read the source can review and apply it.', 'perflocale' ) . '</p></div>';
			$this->reject_form( $id, true );
			$this->keep_form( $id );
			$this->help_lines();
			$this->approver_line();

			return;
		}

		$edited   = $read['hash'] !== $row['base_hash'] || $read['digest'] !== Scalar::str( $clean['base_fields_hash'] );
		$describe = [];

		if ( $unfinished ) {
			// The translation holds what that Apply wrote; the next decision reconciles it and records the row applied.
			$edited     = false;
			$describe[] = self::HOLD_NOTICE_ID;
			echo '<div class="notice notice-info inline"><p id="' . esc_attr( self::HOLD_NOTICE_ID ) . '">' . esc_html__( 'An earlier Apply of this update did not finish. Apply or Reject completes its record first; this screen then shows the result with Undo.', 'perflocale' ) . '</p></div>';
		} else {
			$notice = self::hold_notice( Scalar::str( $row['reason'] ), $edited );

			if ( '' !== $notice ) {
				$describe[] = self::HOLD_NOTICE_ID;
				echo '<div class="notice ' . ( $edited ? 'notice-warning' : 'notice-info' ) . ' inline"><p id="' . esc_attr( self::HOLD_NOTICE_ID ) . '">' . esc_html( $notice ) . '</p></div>';
			}
		}

		// The viewer's own HTML rules: the save filters over stored title, excerpt and field values
		// (SaveProbe::stored()).
		$kses_ok = false;
		$fields  = SaveProbe::fields_of( $clean, $read['post']->post_title, $read['post']->post_excerpt );
		$stored  = SaveProbe::stored( $fields, $clean['meta'], $row['object_id'], $row['source_id'] );
		$differs = $stored['held_fields'];
		$altered = $stored['held_meta'];

		if ( [] !== $differs || [] !== $altered ) {
			$kses_ok = true;
			$removed = [];

			foreach ( $differs as $field ) {
				$removed = array_merge( $removed, SaveProbe::removed_tags( $fields[ $field ], $stored['fields'][ $field ] ?? '' ) );
			}

			foreach ( $altered as $key ) {
				$removed = array_merge( $removed, SaveProbe::removed_tags( Scalar::str( $clean['meta'][ $key ] ?? '' ), Scalar::str( $stored['meta'][ $key ] ?? '' ) ) );
			}

			$differs = array_merge( $differs, $altered );

			$removed = array_values( array_unique( $removed ) );
			sort( $removed );

			$describe[] = self::KSES_NOTICE_ID;
			echo '<div class="notice notice-warning inline"><p id="' . esc_attr( self::KSES_NOTICE_ID ) . '">';
			echo esc_html__( 'Your account cannot store this update exactly as proposed: the rules for what your account can save would change it.', 'perflocale' );
			echo ' ' . esc_html( sprintf( /* translators: %s: field names */ __( 'Fields affected: %s.', 'perflocale' ), implode( ', ', $differs ) ) );

			if ( [] !== $removed ) {
				echo ' ' . esc_html( sprintf( /* translators: %s: HTML tag names */ __( 'Tags that would be removed: %s.', 'perflocale' ), implode( ', ', $removed ) ) );
			}

			echo ' ' . esc_html__( 'Apply stores it as those rules change it.', 'perflocale' );
			echo '</p></div>';
		}

		// The decision comes before the parts and diffs: on the page before any diff is computed.
		$described = implode( ' ', $describe );

		if ( ! $this->decides ) {
			$this->approver_line();
		} else {
			$this->decision_forms( $id, $kses_ok, $edited, $described );
		}

		$plugin      = \PerfLocale\Plugin::get_instance();
		$source_lang = $can_read_src ? ( new \PerfLocale\Translation\PostTranslationManager( $plugin->cache(), $plugin->settings() ) )->detect_post_language( $row['source_id'] ) : null;
		$this->parts_table(
			$clean['parts'],
			$can_read_src,
			$plugin->lang_repo()->find( $row['language_id'] ),
			$source_lang
		);

		$post     = $read['post'];
		$proposed = Scalar::str( $clean['post_content'] );
		self::editor_links( $post, $source, $can_read_src );
		$this->diff( __( 'Title', 'perflocale' ), $post->post_title, is_string( $clean['post_title'] ) ? $clean['post_title'] : $post->post_title );
		// The original's text only for a viewer who may read the source, as in the Parts table.
		$source_name = is_object( $source_lang ) ? \PerfLocale\Admin\LanguageLabel::get( $source_lang ) : ( $can_read_src ? __( 'source', 'perflocale' ) : '' );
		( new \PerfLocale\Admin\ReviewBlocks( \Closure::fromCallable( [ $this, 'texts' ] ) ) )->with_parts( $clean['parts'], $source_name )->render( $post->post_content, $proposed, __( 'Now', 'perflocale' ), __( 'Proposed', 'perflocale' ), \PerfLocale\Admin\ReviewBlocks::previewable( $proposed, $stored['fields']['post_content'] ?? null, $flags ) );
		$this->diff( __( 'Excerpt', 'perflocale' ), $post->post_excerpt, is_string( $clean['post_excerpt'] ) ? $clean['post_excerpt'] : $post->post_excerpt );

		foreach ( $clean['meta'] as $key => $value ) {
			$current = $read['fields'][ $key ] ?? null;
			/* translators: %s: custom field key */
			$this->diff( sprintf( __( 'Field %s', 'perflocale' ), $key ), null === $current ? '' : $current, null === $value ? '' : $value, null === $value );
		}
	}

	/**
	 * The Apply, Reject and Mark as up to date forms.
	 *
	 * @param int    $id        Change id.
	 * @param bool   $kses_ok   Whether Apply carries the acknowledgement of the viewer's save filters.
	 * @param bool   $edited    Whether the translation changed since the proposal (Apply disabled).
	 * @param string $described Ids of the notices that describe Apply.
	 * @return void
	 */
	private function decision_forms( int $id, bool $kses_ok, bool $edited, string $described ): void {
		self::actions_open( __( 'Decide on this update', 'perflocale' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form">';
		echo '<input type="hidden" name="action" value="perflocale_review_apply">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';

		if ( $kses_ok ) {
			echo '<input type="hidden" name="kses_ok" value="1">';
		}

		wp_nonce_field( 'perflocale_review_apply_' . $id );
		echo '<button type="submit" class="button button-primary"' . ( $edited ? ' disabled' : '' ) . ( '' === $described ? '' : ' aria-describedby="' . esc_attr( $described ) . '"' ) . '>' . esc_html__( 'Apply', 'perflocale' ) . '</button> ';
		echo '<button type="submit" class="button" name="edit" value="1"' . ( $edited ? ' disabled' : '' ) . ( '' === $described ? '' : ' aria-describedby="' . esc_attr( $described ) . '"' ) . '>' . esc_html__( 'Apply and edit', 'perflocale' ) . '</button>';
		echo '</form>';
		$this->reject_form( $id, true );
		$this->keep_form( $id );
		$this->help_lines();
		echo '</div>';
	}

	/**
	 * The line shown instead of the decision forms to a viewer who is no approver.
	 *
	 * @return void
	 */
	private function approver_line(): void {
		if ( ! $this->decides ) {
			echo '<p class="perflocale-review__approver">' . esc_html__( 'An editor or administrator approves this update. You can still edit the translation.', 'perflocale' ) . '</p>';
		}
	}

	/**
	 * The line naming the title, excerpt and field changes a guarded row leaves out; a summary without the list (a
	 * partial read) gets the general line, never none.
	 *
	 * @param array<mixed> $summary The row's summary.
	 * @return void
	 */
	private static function withheld_line( array $summary ): void {
		$withheld = $summary['withheld'] ?? null;

		if ( ! is_array( $withheld ) ) {
			echo '<p class="perflocale-review__withheld">' . esc_html__( 'This update also leaves out any title, excerpt and field changes from the source.', 'perflocale' ) . '</p>';

			return;
		}

		$names = array_map(
			static fn ( string $name ): string => match ( $name ) {
				'title'   => __( 'Title', 'perflocale' ),
				'excerpt' => __( 'Excerpt', 'perflocale' ),
				default   => $name,
			},
			Scalar::strings( $withheld )
		);

		if ( [] !== $names ) {
			/* translators: %s: comma-separated list such as "Title, Excerpt, subtitle". */
			echo '<p class="perflocale-review__withheld">' . esc_html( sprintf( __( 'This update also leaves out the source\'s changes to: %s. Translate them in the editor, then Mark as up to date.', 'perflocale' ), implode( ', ', $names ) ) ) . '</p>';
		}
	}

	/**
	 * Open the group of decision forms, named by a screen-reader heading.
	 *
	 * @param string $label The group's name.
	 * @return void
	 */
	private static function actions_open( string $label ): void {
		echo '<h2 id="' . esc_attr( self::ACTIONS_TITLE_ID ) . '" class="screen-reader-text">' . esc_html( $label ) . '</h2>';
		echo '<div class="perflocale-review__actions" role="group" aria-labelledby="' . esc_attr( self::ACTIONS_TITLE_ID ) . '">';
	}

	/**
	 * The Reject form.
	 *
	 * @param int  $id   Change id.
	 * @param bool $help Whether the Reject help line is shown next to it.
	 * @return void
	 */
	private function reject_form( int $id, bool $help = false ): void {
		if ( ! $this->decides ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form">';
		echo '<input type="hidden" name="action" value="perflocale_review_reject">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'perflocale_review_reject_' . $id );
		echo '<button type="submit" class="button"' . ( $help ? ' aria-describedby="' . esc_attr( self::REJECT_HELP_ID ) . '"' : '' ) . '>' . esc_html__( 'Reject', 'perflocale' ) . '</button>';
		echo '</form>';
	}

	/**
	 * The Mark as up to date form (action `perflocale_review_keep`).
	 *
	 * @param int $id Change id.
	 * @return void
	 */
	private function keep_form( int $id ): void {
		if ( ! $this->decides ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form">';
		echo '<input type="hidden" name="action" value="perflocale_review_keep">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'perflocale_review_keep_' . $id );
		echo '<button type="submit" class="button" aria-describedby="' . esc_attr( self::KEEP_HELP_ID ) . '">' . esc_html__( 'Mark as up to date', 'perflocale' ) . '</button>';
		echo '</form>';
	}

	/**
	 * What Reject and Mark as up to date do, below the buttons.
	 *
	 * @return void
	 */
	private function help_lines(): void {
		if ( ! $this->decides ) {
			return;
		}

		echo '<p class="description perflocale-review__help" id="' . esc_attr( self::REJECT_HELP_ID ) . '"><strong>' . esc_html__( 'Reject:', 'perflocale' ) . '</strong> ' . esc_html__( 'Writes nothing. The translation stays marked Needs update.', 'perflocale' ) . '</p>';
		echo '<p class="description perflocale-review__help" id="' . esc_attr( self::KEEP_HELP_ID ) . '"><strong>' . esc_html__( 'Mark as up to date:', 'perflocale' ) . '</strong> ' . esc_html__( 'Writes nothing. The translation stays as it is and is no longer marked Needs update.', 'perflocale' ) . '</p>';
	}

	/**
	 * An applied change: Undo while nothing changed since (or why not), then before and now.
	 *
	 * @param array<string, int|string> $row  Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<int, string>        $keys Field keys.
	 * @param array<string, mixed>|null $read The live read.
	 * @phpstan-param LiveRead|null $read
	 * @return void
	 */
	private function applied( array $row, array $keys, ?array $read ): void {
		$id       = $row['id'];
		$previous = Repo::decode( $row['previous'] );
		$blocked  = ChangeService::undo_blocked( $row );
		$why      = '' !== $blocked ? $blocked : ( ChangeService::may_decide( $row, 'undo' ) ? PostTarget::unchanged_since( $row ) : 'forbidden' );

		// Undo, or why it is not offered, comes before "Before and now".
		if ( '' !== $why ) {
			echo '<p class="description">' . esc_html( ChangeService::outcome( $why )['message'] ) . '</p>';
		} else {
			self::actions_open( __( 'Undo this update', 'perflocale' ) );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form">';
			echo '<input type="hidden" name="action" value="perflocale_review_undo">';
			echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
			wp_nonce_field( 'perflocale_review_undo_' . $id );
			echo '<button type="submit" class="button">' . esc_html__( 'Undo', 'perflocale' ) . '</button>';
			echo '</form>';
			echo '</div>';
		}

		if ( null === $read || '' !== $blocked || ! PostTarget::previous_valid( $previous ) ) {
			return;
		}

		$post   = $read['post'];
		$source = get_post( $row['source_id'] );
		echo '<h2>' . esc_html__( 'Before and now', 'perflocale' ) . '</h2>';
		self::editor_links( $post, $source, $source instanceof \WP_Post && \PerfLocale\Util\ObjectPermission::read_text( $source ) );
		$this->diff( __( 'Title', 'perflocale' ), Scalar::str( $previous['post_title'] ), $post->post_title, false, __( 'Before', 'perflocale' ), __( 'Now', 'perflocale' ) );
		( new \PerfLocale\Admin\ReviewBlocks( \Closure::fromCallable( [ $this, 'texts' ] ) ) )->render( Scalar::str( $previous['post_content'] ), $post->post_content );
		$this->diff( __( 'Excerpt', 'perflocale' ), Scalar::str( $previous['post_excerpt'] ), $post->post_excerpt, false, __( 'Before', 'perflocale' ), __( 'Now', 'perflocale' ) );

		$meta = is_array( $previous['meta'] ?? null ) ? $previous['meta'] : [];

		foreach ( $keys as $key ) {
			$spec   = $meta[ $key ] ?? null;
			$before = is_array( $spec ) && ! empty( $spec['exists'] ) ? Scalar::str( $spec['value'] ?? '' ) : '';
			$now    = $read['fields'][ $key ] ?? null;
			/* translators: %s: custom field key */
			$this->diff( sprintf( __( 'Field %s', 'perflocale' ), $key ), $before, null === $now ? '' : $now, false, __( 'Before', 'perflocale' ), __( 'Now', 'perflocale' ) );
		}
	}

	/**
	 * "Open in the editor" links for the translation and, for a viewer who may read it, the source; each only for a
	 * user who may edit that post.
	 *
	 * @param \WP_Post      $post         The translation.
	 * @param \WP_Post|null $source       The source.
	 * @param bool          $can_read_src Whether the viewer may read the source.
	 * @return void
	 */
	private static function editor_links( \WP_Post $post, ?\WP_Post $source, bool $can_read_src ): void {
		\PerfLocale\Admin\ReviewBlocks::links(
			[
				__( 'Open the translation in the editor', 'perflocale' ) => ObjectLinks::edit_url( $post->ID ),
				__( 'Open the source in the editor', 'perflocale' )      => $source instanceof \WP_Post && $can_read_src ? ObjectLinks::edit_url( $source->ID ) : '',
			]
		);
	}

	/**
	 * The parts table from the payload; a part that replaces a person's text is labelled.
	 *
	 * @param array<int, mixed> $parts        Parts.
	 * @param bool              $can_read_src Whether the source text may be shown.
	 * @param object|null       $target_lang  The translation's language (lang/dir of its cells).
	 * @param object|null       $source_lang  The source post's language.
	 * @return void
	 */
	private function parts_table( array $parts, bool $can_read_src, ?object $target_lang = null, ?object $source_lang = null ): void {
		if ( [] === $parts ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Parts', 'perflocale' ) . '</h2>';
		echo '<table class="widefat striped perflocale-review__parts"><thead><tr>';
		echo '<th>' . esc_html__( 'Part', 'perflocale' ) . '</th><th>' . esc_html__( 'Status', 'perflocale' ) . '</th>';

		if ( $can_read_src ) {
			echo '<th>' . esc_html__( 'New source text', 'perflocale' ) . '</th>';
		}

		echo '<th>' . esc_html__( 'Current translation', 'perflocale' ) . '</th><th>' . esc_html__( 'Proposed', 'perflocale' ) . '</th>';
		echo '</tr></thead><tbody>';

		$target = \PerfLocale\Admin\StringReview::lang_attrs( $target_lang );
		$source = \PerfLocale\Admin\StringReview::lang_attrs( $source_lang );
		// The opening tags go through wp_kses at the echo; the cell text stays esc_html only.
		$tags = array_fill_keys( [ 'td', 'span' ], array_fill_keys( [ 'lang', 'dir' ], true ) );

		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}

			echo '<tr>';
			echo '<td>' . esc_html( self::part_label( $part ) ) . '</td>';
			echo '<td>' . esc_html( self::part_status( $part ) ) . ( true === ( $part['machine'] ?? null ) ? '<br><span class="description">' . esc_html__( 'Machine translated', 'perflocale' ) . '</span>' : '' ) . '</td>';

			if ( $can_read_src ) {
				echo wp_kses( '<td' . $source . '>', $tags ) . esc_html( Scalar::str( $part['source'] ?? '' ) ) . '</td>';
			}

			$note = self::part_note( $part );

			// The note is admin text, so the language goes on the translation's span, not the cell.
			echo '<td>' . wp_kses( '<span' . $target . '>', $tags ) . esc_html( Scalar::str( $part['current'] ?? '' ) ) . '</span>' . ( '' === $note ? '' : '<p class="description">' . esc_html( $note ) . '</p>' ) . '</td>';
			echo wp_kses( '<td' . $target . '>', $tags ) . esc_html( Scalar::str( $part['proposed'] ?? '' ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A part's name for people: the block's title ("Paragraph"), Title, Excerpt, or the custom field.
	 *
	 * @param array<mixed> $part A stored part.
	 * @return string
	 */
	public static function part_label( array $part ): string {
		$role  = Scalar::str( $part['role'] ?? '' );
		$block = \PerfLocale\Admin\ReviewBlocks::label( Scalar::str( $part['block'] ?? '' ) );

		if ( 'title' === $role ) {
			return __( 'Title', 'perflocale' );
		}

		if ( 'excerpt' === $role ) {
			return __( 'Excerpt', 'perflocale' );
		}

		if ( str_starts_with( $role, 'meta:' ) ) {
			/* translators: %s: custom field key */
			return sprintf( __( 'Field %s', 'perflocale' ), substr( $role, 5 ) );
		}

		if ( str_starts_with( $role, 'text:' ) ) {
			$attribute = substr( $role, 5 );
			/* translators: 1: block name ("Image"), 2: which text of it ("alt text"). */
			return sprintf( __( '%1$s, %2$s', 'perflocale' ), $block, 'alt' === $attribute ? __( 'alt text', 'perflocale' ) : $attribute );
		}

		return $block;
	}

	/**
	 * A part's status for people.
	 *
	 * @param array<mixed> $part A stored part.
	 * @return string
	 */
	public static function part_status( array $part ): string {
		return match ( Scalar::str( $part['status'] ?? '' ) ) {
			'new'     => __( 'New', 'perflocale' ),
			'fuzzy'   => __( 'Near match', 'perflocale' ),
			'removed' => __( 'Removed', 'perflocale' ),
			default   => __( 'Changed', 'perflocale' ),
		};
	}

	/**
	 * The label of a part whose current text a person wrote or changed (not ReSync's last output), whatever the
	 * setting for such blocks; '' otherwise. Text outside blocks has no marks yet, so its label says "may".
	 *
	 * @param array<mixed> $part A stored part.
	 * @return string
	 */
	public static function part_note( array $part ): string {
		if ( true !== ( $part['person'] ?? null ) ) {
			return '';
		}

		$role = Scalar::str( $part['role'] ?? '' );

		if ( '' === ( $part['block'] ?? null ) && ! in_array( $role, [ 'title', 'excerpt' ], true ) && ! str_starts_with( $role, 'meta:' ) ) {
			return __( 'Text outside blocks that may have been changed outside ReSync; this update replaces it.', 'perflocale' );
		}

		return __( 'Written or changed outside ReSync; this update replaces it.', 'perflocale' );
	}

	/**
	 * One diff (wp_text_diff()), only when the texts differ; over the screen's diff budget, both texts in full.
	 *
	 * @param string $title   Heading.
	 * @param string $left    Left text.
	 * @param string $right   Right text.
	 * @param bool   $removed Whether the right side is a removal.
	 * @param string $left_t  Left column title.
	 * @param string $right_t Right column title.
	 * @return void
	 */
	private function diff( string $title, string $left, string $right, bool $removed = false, string $left_t = '', string $right_t = '' ): void {
		if ( $left === $right && ! $removed ) {
			return;
		}

		echo '<h2>' . esc_html( $title ) . ( $removed ? ' <span class="description">' . esc_html__( '(removed)', 'perflocale' ) . '</span>' : '' ) . '</h2>';

		$this->texts( $left, $right, '' === $left_t ? __( 'Now', 'perflocale' ) : $left_t, '' === $right_t ? __( 'Proposed', 'perflocale' ) : $right_t );
	}

	/**
	 * A text diff (wp_text_diff()) under the screen's diff budget; over it, both texts in full.
	 *
	 * @param string $left    Left text.
	 * @param string $right   Right text.
	 * @param string $left_t  Left column title.
	 * @param string $right_t Right column title.
	 * @return void
	 */
	private function texts( string $left, string $right, string $left_t, string $right_t ): void {
		if ( ! $this->budget->take( $left, $right ) ) {
			self::plain( $left, $right, $left_t, $right_t );

			return;
		}

		$diff = wp_text_diff(
			$left,
			$right,
			[
				'title_left'      => $left_t,
				'title_right'     => $right_t,
				'show_split_view' => true,
			]
		);

		if ( '' === $diff ) {
			echo '<p class="description">' . esc_html__( 'No visible difference.', 'perflocale' ) . '</p>';

			return;
		}

		echo wp_kses_post( $diff );
	}

	/**
	 * Both texts in full, escaped, in two columns (a difference too large to compare on this screen).
	 *
	 * @param string $left    Left text.
	 * @param string $right   Right text.
	 * @param string $left_t  Left column title.
	 * @param string $right_t Right column title.
	 * @return void
	 */
	private static function plain( string $left, string $right, string $left_t, string $right_t ): void {
		echo '<p class="description">' . esc_html__( 'This difference is too large to compare line by line here, so both versions are shown in full.', 'perflocale' ) . '</p>';
		echo '<table class="widefat perflocale-review__plain"><thead><tr>';
		echo '<th scope="col">' . esc_html( $left_t ) . '</th><th scope="col">' . esc_html( $right_t ) . '</th>';
		echo '</tr></thead><tbody><tr>';
		echo '<td><pre>' . esc_html( $left ) . '</pre></td><td><pre>' . esc_html( $right ) . '</pre></td>';
		echo '</tr></tbody></table>';
	}

	/**
	 * Whether an Apply of a pending row died after its write: the state row holds an approve intent naming the
	 * row and the live read is one the reconciler records.
	 *
	 * @param array<string, int|string> $row  Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<string, mixed>|null $read The translation's live read; null takes the intent alone.
	 * @phpstan-param LiveRead|null $read
	 * @return bool
	 */
	public static function unfinished_apply( array $row, ?array $read = null ): bool {
		if ( ! Store::available() ) {
			return false;
		}

		$state = ( new ResyncRepository() )->state( $row['object_id'] );

		if ( null === $state || '' === $state['intent'] ) {
			return false;
		}

		$intent = Repo::decode( $state['intent'] );

		if ( 'approve' !== Scalar::str( $intent['kind'] ?? '' ) || Scalar::int( $intent['row_id'] ?? 0 ) !== $row['id'] ) {
			return false;
		}

		if ( null === $read ) {
			return true;
		}

		// The post's schedule never turns a plan into 'nothing'.
		$live = [
			'post_hash'     => $read['hash'],
			'fields_digest' => $read['digest'],
			'fields'        => $read['fields'],
			'status'        => $read['status'],
		];

		return 'nothing' !== \PerfLocale\Resync\SyncRecorder::reconcile_plan( $intent, $live, false );
	}

	/**
	 * What the screen says about a pending hold: the later-edit warning, or for an untouched `human_edit` hold what Apply
	 * and later updates do (the Status row gives the cause); '' otherwise.
	 *
	 * @param string $reason The row's reason.
	 * @param bool   $edited Whether the live hash or field digest moved since the proposal.
	 * @return string
	 */
	public static function hold_notice( string $reason, bool $edited ): string {
		if ( $edited ) {
			return __( 'The translation was changed after this update was computed. Apply will refuse it; reject it and run the resync again to get a proposal built on the current text.', 'perflocale' );
		}

		// The Status row says why it is held; this says what follows.
		if ( 'human_edit' === $reason ) {
			return __( 'Apply writes this update and records it. Later updates follow the setting "When a translation was edited outside ReSync" under Settings > Translation > Content ReSync.', 'perflocale' );
		}

		return '';
	}

	/**
	 * The summary line's parts, one per non-zero count, in a fixed order.
	 *
	 * @param array<mixed> $summary The change's summary.
	 * @return list<string>
	 */
	public static function summary_parts( array $summary ): array {
		$texts = [
			/* translators: %d: number of parts */
			'reused'             => static fn ( int $n ): string => sprintf( _n( '%d part reused', '%d parts reused', $n, 'perflocale' ), $n ),
			/* translators: %d: number of parts */
			'machine_translated' => static fn ( int $n ): string => sprintf( _n( '%d machine translated', '%d machine translated', $n, 'perflocale' ), $n ),
			/* translators: %d: number of parts */
			'left_source'        => static fn ( int $n ): string => sprintf( _n( '%d left in the source language', '%d left in the source language', $n, 'perflocale' ), $n ),
			/* translators: %d: number of parts */
			'removed'            => static fn ( int $n ): string => sprintf( _n( '%d removed', '%d removed', $n, 'perflocale' ), $n ),
			/* translators: %d: number of parts */
			'fuzzy'              => static fn ( int $n ): string => sprintf( _n( '%d near match', '%d near matches', $n, 'perflocale' ), $n ),
			/* translators: %d: number of parts */
			'same_as_source'     => static fn ( int $n ): string => sprintf( _n( '%d same as the source', '%d same as the source', $n, 'perflocale' ), $n ),
			/* translators: %d: number of custom fields */
			'fields_changed'     => static fn ( int $n ): string => sprintf( _n( '%d field changed', '%d fields changed', $n, 'perflocale' ), $n ),
			/* translators: %d: number of custom fields */
			'unknown_base'       => static fn ( int $n ): string => sprintf( _n( '%d field with an unknown earlier value', '%d fields with an unknown earlier value', $n, 'perflocale' ), $n ),
		];
		$out   = [];

		foreach ( $texts as $key => $text ) {
			$n = Scalar::int( $summary[ $key ] ?? 0 );

			if ( $n > 0 ) {
				$out[] = $text( $n );
			}
		}

		return $out;
	}

	/**
	 * One explanation per distinct flag; an unknown flag gets a general one, never its code.
	 *
	 * @param array<int, string> $flags Flags.
	 * @return array<string, string> Keyed by flag.
	 */
	public static function flag_texts( array $flags ): array {
		$texts = [
			'kses'             => __( 'The rules for what the acting user can save would change the proposal.', 'perflocale' ),
			'structure'        => __( 'The translation\'s structure differs from the source\'s in a way that could not be merged.', 'perflocale' ),
			'anchor'           => __( 'A block that exists only in the translation could not be placed next to its neighbour. It was put at the end of its container, or left out where the update has no place for it.', 'perflocale' ),
			'exceptions'       => __( 'A per-language exception (a block or removal only in the translation) was kept next to a changed source.', 'perflocale' ),
			'ambiguous'        => __( 'Content ReSync is not sure that each block of the translation was matched to the right block of the original, for example because the original has a paragraph the translation does not have. Check that each change is in the right place.', 'perflocale' ),
			'heuristic_base'   => __( 'The earlier source version was guessed from a revision.', 'perflocale' ),
			'protected_source' => __( 'The source is private or password protected.', 'perflocale' ),
			'mt_quality'       => __( 'A machine translation failed its quality check and the part kept the source text.', 'perflocale' ),
			'stored_differs'   => __( 'The stored bytes differed from the written ones.', 'perflocale' ),
			'human_edit'       => __( 'This translation or one of its fields was changed outside ReSync, or no automatic write is recorded for it.', 'perflocale' ),
			'person_block'     => __( 'The update changes or removes a block or text outside blocks that was written or changed outside ReSync in this translation. The Content ReSync settings hold such updates for review.', 'perflocale' ),
			'revisions_unread' => __( 'This translation has too many revisions to read them all, so the text of the last automatic update is not known. Every block counts as changed outside ReSync. Check each change before you apply it.', 'perflocale' ),
			'post_locked'      => __( 'Another user was editing the translation.', 'perflocale' ),
			'missed_schedule'  => __( 'The translation is scheduled to publish within two minutes or its date has passed.', 'perflocale' ),
			'not_safe'         => __( 'The update holds machine translations, near matches or parts left in the source language.', 'perflocale' ),
			'unknown_base'     => __( 'A field\'s earlier source value is unknown, so that field was kept as it is.', 'perflocale' ),
			'unsafe_markup'    => __( 'The update adds code (a script, an event attribute or a script link) that neither the source nor the translation holds, so it is never written. Reject it and run ReSync again.', 'perflocale' ),
		];
		$out   = [];

		foreach ( $flags as $flag ) {
			$flag = Scalar::str( $flag );

			if ( '' !== $flag ) {
				$out[ $flag ] = $texts[ $flag ] ?? __( 'Something in this update needs a check before you apply it.', 'perflocale' );
			}
		}

		return $out;
	}
}
