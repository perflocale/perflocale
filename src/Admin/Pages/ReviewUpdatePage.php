<?php
/**
 * Per-translation "Review update" screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Admin\ObjectLinks;
use PerfLocale\Admin\Review\BlockRows;
use PerfLocale\Admin\Review\ContentView;
use PerfLocale\Admin\Review\FieldLabels;
use PerfLocale\Admin\Review\WordDiff;
use PerfLocale\Admin\ReviewBlocks;
use PerfLocale\Automation\ChangeService;
use PerfLocale\Automation\PostPayload;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Database\Repository\PendingChangeRepository as Repo;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Resync\BlockCompare;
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
 * without the decision forms. The Decision box comes before the content in the page, so it stays reachable however
 * long the diffs are; source-language text shows only to a viewer who can read the source. Only the chosen view
 * (`view` = visual, code or preview) is computed.
 *
 * @phpstan-import-type ChangeRow from Repo
 * @phpstan-import-type LiveRead from PostTarget
 */
final class ReviewUpdatePage {

	/** Id of the Content section, which the current view tab controls. */
	private const CONTENT_ID = 'perflocale-review-content';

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

	/** Script handle of the "Hide unchanged blocks" switch. */
	public const SCRIPT = 'perflocale-review-screen';

	/** The views; the first is the default. */
	public const VIEWS = [ 'visual', 'code', 'preview' ];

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

	/**
	 * The chosen view.
	 *
	 * @var string
	 */
	private string $view = 'visual';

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

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Read-only routing of a GET screen (every action posts with its own nonce): a non-negative integer through Scalar::int() and keys through sanitize_key() and a whitelist, neither output nor stored.
		$id         = Scalar::int( $_GET['change'] ?? 0 );
		$outcome    = sanitize_key( Scalar::str( wp_unslash( $_GET['outcome'] ?? '' ) ) );
		$this->view = self::view_of( sanitize_key( Scalar::str( wp_unslash( $_GET['view'] ?? '' ) ) ) );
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
		$can_read_src   = ChangeService::may_read_original( $source );

		echo '<div class="wrap perflocale-review">';
		$this->head( $row, $translation, $source, $can_read_src );
		$this->notice( $outcome, $translation_id );

		if ( Repo::STATUS_PENDING === $row['status'] ) {
			$this->pending( $row, $summary, $keys, $read, $source, $can_read_src, self::unfinished_apply( $row, $read ) );
		} elseif ( Repo::STATUS_APPLIED === $row['status'] ) {
			$this->applied( $row, $keys, $read );
		} else {
			self::layout_open();
			self::aside_open();
			self::translation_box( $row, $translation, $source, $can_read_src );
			self::aside_close();
			echo '<div class="perflocale-review__main">';
			self::ended_box( $row );
			echo '</div>';
			self::layout_close();
		}

		echo '</div>';
	}

	/**
	 * The card of an update that ended without being applied: its status and, after a Reject, what that left behind.
	 *
	 * @param array<string, mixed> $row Change row.
	 * @return void
	 */
	private static function ended_box( array $row ): void {
		self::box_open( self::ACTIONS_TITLE_ID, __( 'Decision', 'perflocale' ) );
		echo '<p class="perflocale-review-box__sentence">' . esc_html( ChangeService::row_status_label( $row ) ) . '</p>';

		if ( Repo::STATUS_REJECTED === ( $row['status'] ?? '' ) ) {
			echo '<p class="description">' . esc_html( self::reject_text() ) . '</p>';
		}

		self::box_close();
	}

	/**
	 * What Reject does, before and after it.
	 *
	 * @return string
	 */
	private static function reject_text(): string {
		return __( 'Reject writes nothing to the translation, which stays marked Needs update. This post\'s Resync link can propose the same update again; Update translations does not.', 'perflocale' );
	}

	/**
	 * A view name from the request; anything else is the default.
	 *
	 * @param string $view Sanitized key.
	 * @return string
	 */
	public static function view_of( string $view ): string {
		return in_array( $view, self::VIEWS, true ) ? $view : self::VIEWS[0];
	}

	/**
	 * The breadcrumb, the title with the language and the line naming the translation and its source.
	 *
	 * @param array<string, int|string> $row          Change row.
	 * @phpstan-param ChangeRow $row
	 * @param \WP_Post|null             $translation  Translation.
	 * @param \WP_Post|null             $source       Source.
	 * @param bool                      $can_read_src Whether the viewer may read the source.
	 * @return void
	 */
	private function head( array $row, ?\WP_Post $translation, ?\WP_Post $source, bool $can_read_src ): void {
		echo '<nav class="perflocale-review__crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'perflocale' ) . '"><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-translations' ) ) . '">' . esc_html__( 'Translations', 'perflocale' ) . '</a><span class="perflocale-review__crumb-sep" aria-hidden="true"></span><span aria-current="page">' . esc_html__( 'Review update', 'perflocale' ) . '</span></nav>';
		/* translators: %s: the translation's language, such as "German". */
		echo '<h1>' . esc_html( sprintf( __( 'Review update: %s', 'perflocale' ), \PerfLocale\Admin\ResyncNotices::language_label( $row['language_id'] ) ) ) . '</h1>';

		$title = $translation instanceof \WP_Post ? get_the_title( $translation ) : __( '(deleted)', 'perflocale' );
		$edit  = $translation instanceof \WP_Post ? ObjectLinks::edit_url( $translation->ID ) : '';
		/* translators: %s: the translation's title. */
		$named = sprintf( __( '"%s"', 'perflocale' ), $title );
		$named = '' === $edit ? esc_html( $named ) : '<a href="' . esc_url( $edit ) . '">' . esc_html( $named ) . '</a>';

		echo '<p class="perflocale-review__lede">';

		if ( $source instanceof \WP_Post && $can_read_src ) {
			$src_edit = ObjectLinks::edit_url( $source->ID );
			$src      = '' !== $src_edit ? '<a href="' . esc_url( $src_edit ) . '">' . esc_html( get_the_title( $source ) ) . '</a>' : esc_html( get_the_title( $source ) );
			/* translators: 1: the translation's title (a link), 2: the source's title (a link). */
			echo wp_kses( sprintf( __( '%1$s, translation of %2$s.', 'perflocale' ), $named, $src ), [ 'a' => [ 'href' => true ] ] ) . ' ' . esc_html( self::changed_line( $source ) );
		} elseif ( $source instanceof \WP_Post ) {
			/* translators: %s: the translation's title (a link). */
			echo wp_kses( sprintf( __( '%s, translation of a source you cannot read.', 'perflocale' ), $named ), [ 'a' => [ 'href' => true ] ] );
		} else {
			/* translators: %s: the translation's title (a link). */
			echo wp_kses( sprintf( __( '%s, translation of a deleted source.', 'perflocale' ), $named ), [ 'a' => [ 'href' => true ] ] );
		}

		echo '</p>';
	}

	/**
	 * When the source last changed and by whom ('' when the time is unknown).
	 *
	 * @param \WP_Post $source The source (the viewer may read it).
	 * @return string
	 */
	private static function changed_line( \WP_Post $source ): string {
		$when = strtotime( $source->post_modified_gmt . ' UTC' );

		if ( false === $when || $when <= 0 ) {
			return '';
		}

		$ago  = human_time_diff( $when, time() );
		// Core names the last editor only to who may edit the post.
		$user = current_user_can( 'edit_post', $source->ID ) ? get_userdata( Scalar::int( get_post_meta( $source->ID, '_edit_last', true ) ) ) : false;

		/* translators: 1: a time span such as "2 hours", 2: a user's display name. */
		return $user instanceof \WP_User ? sprintf( __( 'The source was last changed %1$s ago by %2$s.', 'perflocale' ), $ago, $user->display_name ) : sprintf( /* translators: %s: a time span such as "2 hours". */ __( 'The source was last changed %s ago.', 'perflocale' ), $ago );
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

		echo '<div class="notice ' . esc_attr( $class ) . '" role="' . ( 'notice-error' === $class ? 'alert' : 'status' ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Why a pending update waits: its hold reason and its other flags, in one notice.
	 *
	 * @param array<string, int|string> $row   Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<int, string>        $flags The change's flags.
	 * @return void
	 */
	private static function why_notice( array $row, array $flags ): void {
		$reason = Scalar::str( $row['reason'] );
		$codes  = '' !== $reason && 'policy' !== $reason && 'approved' !== $reason ? [ $reason ] : [];
		$texts  = array_values( array_unique( self::flag_texts( array_merge( $codes, array_values( array_diff( $flags, [ $reason ] ) ) ) ) ) );

		if ( [] === $texts ) {
			return;
		}

		echo '<div class="notice notice-info inline perflocale-review__why"><p><strong>' . esc_html__( 'Why this update waits for you', 'perflocale' ) . '</strong></p><ul class="perflocale-review__flags">';

		foreach ( $texts as $text ) {
			echo '<li>' . esc_html( $text ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * A pending change: notices, the Decision and Translation boxes, then the content and fields in the chosen view.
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
		$flags   = Scalar::strings( $summary['flags'] ?? [] );
		$post    = null === $read ? get_post( $row['object_id'] ) : $read['post'];
		$post    = $post instanceof \WP_Post ? $post : null;

		$unplaced = \PerfLocale\Resync\OwnershipProof::guard( $row['payload'], $row['summary'] );

		if ( false === $unplaced ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This update can\'t be applied because its saved data is incomplete. Mark the translation as up to date, or reject the update.', 'perflocale' ) . '</p></div>';
		} elseif ( $unplaced > 0 ) {
			/* translators: %d: number of source changes. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%d source change could not be placed next to a person\'s text. Translate it in the editor, then Mark as up to date.', '%d source changes could not be placed next to a person\'s text. Translate them in the editor, then Mark as up to date.', $unplaced, 'perflocale' ), $unplaced ) ) . '</p></div>';
			self::withheld_line( $summary );
		}

		self::open_fields_line( $summary, $payload );
		self::why_notice( $row, $flags );

		// A guarded row holds no content to apply (ChangeBuilder): Mark as up to date or Reject only.
		if ( 0 !== $unplaced && null !== $read && $source instanceof \WP_Post ) {
			$this->closed_box( $row, $summary, $post, $source, $can_read_src, true );

			return;
		}

		if ( null === $read || ! $source instanceof \WP_Post || null === $clean ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( null === $clean && null !== $read && $source instanceof \WP_Post ? ChangeService::outcome( 'invalid_payload' )['message'] : ChangeService::outcome( 'target_gone' )['message'] ) . '</p></div>';
			$this->closed_box( $row, $summary, $post, $source, $can_read_src, false );

			return;
		}

		// The proposed text is as private as the original, translated or not (approve refuses the same way).
		if ( ! $can_read_src ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This update keeps text from a source you cannot read. Only a user who can read the source can review and apply it.', 'perflocale' ) . '</p></div>';
			$this->closed_box( $row, $summary, $post, $source, $can_read_src, true );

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

		// The viewer's own HTML rules: the save filters over the written text and field values (SaveProbe::stored()).
		$kses_ok = false;
		$fields  = SaveProbe::written( $clean );

		try {
			$stored = SaveProbe::stored( $fields, $clean['meta'], $row['object_id'], $row['source_id'] );
		} catch ( \PerfLocale\Translation\KsesFailed $e ) {
			// Nothing to compare: the failure is named and Apply stays off (Approve refuses it too).
			$stored     = [
				'fields'      => [],
				'meta'        => [],
				'held_fields' => [],
				'held_meta'   => [],
			];
			$edited     = true;
			$describe[] = self::KSES_NOTICE_ID;
			echo '<div class="notice notice-error inline"><p id="' . esc_attr( self::KSES_NOTICE_ID ) . '">' . esc_html( $e->getMessage() ) . '</p></div>';
		}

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

		$live     = $read['post'];
		$proposed = Scalar::str( $clean['post_content'] );
		$title    = is_string( $clean['post_title'] ) ? $clean['post_title'] : $live->post_title;
		$excerpt  = is_string( $clean['post_excerpt'] ) ? $clean['post_excerpt'] : $live->post_excerpt;
		$compare  = $live->post_content === $proposed ? null : BlockCompare::compare( $live->post_content, $proposed );
		$rows     = null !== $compare && BlockCompare::MODE_BLOCKS === $compare['mode'] ? new BlockRows( $compare['rows'], $clean['block_map'], $clean['parts'] ) : null;
		$person   = null !== $rows ? $rows->counts['person'] : ( null !== $compare ? BlockRows::marked( $clean['block_map'] ) : 0 );

		if ( $person > 0 ) {
			/* translators: %d: number of blocks. */
			echo '<div class="notice notice-info inline perflocale-review__person"><p>' . esc_html( sprintf( _n( '%d block in this translation was written by a person. This update leaves it as it is.', '%d blocks in this translation were written by a person. This update leaves them as they are.', $person, 'perflocale' ), $person ) ) . '</p></div>';
		}

		$field_changes = (int) ( $title !== $live->post_title ) + (int) ( $excerpt !== $live->post_excerpt );

		foreach ( $clean['meta'] as $key => $value ) {
			$field_changes += (int) ( null === $value || Scalar::str( $read['fields'][ $key ] ?? '' ) !== $value );
		}

		// The Decision box comes before the content and before any diff is computed (only the bounded compare runs first).
		self::layout_open();
		self::aside_open();
		// The summary's "left in the source language" links to the first such part (ContentView::LEFT_ANCHOR).
		$left_text = self::has_left_part( $clean['parts'] ) ? ( self::summary_parts( [ 'left_source' => $summary['left_source'] ?? 0 ] )[0] ?? '' ) : '';
		$this->decision_box(
			$id,
			self::sentence( $compare, $rows, $field_changes ),
			self::summary_parts( $summary ),
			$this->decides ? [ $kses_ok, $edited, implode( ' ', $describe ) ] : null,
			$left_text
		);

		$plugin      = \PerfLocale\Plugin::get_instance();
		$target_lang = $plugin->lang_repo()->find( $row['language_id'] );
		self::translation_box( $row, $live, $source, $can_read_src );
		self::aside_close();

		$source_lang = ( new \PerfLocale\Translation\PostTranslationManager( $plugin->cache(), $plugin->settings() ) )->detect_post_language( $row['source_id'] );
		$source_name      = is_object( $source_lang ) ? \PerfLocale\Admin\LanguageLabel::get( $source_lang ) : __( 'source', 'perflocale' );
		$previewable      = ReviewBlocks::previewable( $proposed, $stored['fields']['post_content'] ?? null, $flags, $live->post_content );
		$runs             = ! $previewable && ReviewBlocks::code_runs( $proposed, $stored['fields']['post_content'] ?? null, $live->post_content );
		[ $views, $hint ] = self::views_for( null === $compare ? null : Scalar::str( $compare['mode'] ), $previewable, true, $runs );
		$view             = in_array( $this->view, $views, true ) ? $this->view : $views[0];
		$left_t           = __( 'Now in the translation', 'perflocale' );
		$right_t          = __( 'After this update', 'perflocale' );
		$content          = new ContentView( new WordDiff( $this->budget ), $left_t, $right_t, \PerfLocale\Admin\StringReview::lang_attrs( $target_lang ), \PerfLocale\Admin\StringReview::lang_attrs( $source_lang ), $source_name );

		echo '<div class="perflocale-review__main">';
		$this->toolbar( $id, $view, $views, $hint, $rows, self::folded( $view, $rows, $compare ) );
		self::section_open( 'content', __( 'Content', 'perflocale' ) );

		if ( null === $compare ) {
			echo '<p class="description">' . esc_html__( 'This update does not change the content.', 'perflocale' ) . '</p>';
		} elseif ( 'visual' !== $view ) {
			// Preview is the editor preview alone: Code is its own view, never a tab inside Preview.
			( new ReviewBlocks( \Closure::fromCallable( [ $this, 'texts' ] ), new WordDiff( $this->budget ) ) )->with_parts( $clean['parts'], $source_name )->body( $live->post_content, $proposed, $left_t, $right_t, 'preview' === $view ? 'alone' : 'code', true );
		} else {
			$this->visual( $compare, $rows, $live->post_content, $proposed, $content, $left_t, $right_t );
		}

		self::section_close();

		$meta = [];

		foreach ( $clean['meta'] as $key => $value ) {
			$meta[ (string) $key ] = [ Scalar::str( $read['fields'][ $key ] ?? '' ), null === $value ? '' : $value, null === $value ];
		}

		$this->fields( $content, $live, [ $live->post_title, $title ], [ $live->post_excerpt, $excerpt ], $meta );

		if ( 'visual' === $view && null !== $rows ) {
			$this->parts_table( $rows->other, $can_read_src, $target_lang, $source_lang, __( 'Other changed text', 'perflocale' ), ! $content->left_marked );
		} elseif ( 'visual' !== $view || null === $rows ) {
			$this->parts_table( $clean['parts'], $can_read_src, $target_lang, $source_lang, '', ! $content->left_marked );
		}

		echo '</div>';
		self::layout_close();
	}

	/**
	 * The Decision box of a row that offers only Mark as up to date and Reject (or Reject alone), and the Translation box.
	 *
	 * @param array<string, int|string> $row          Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<mixed>              $summary      Summary.
	 * @param \WP_Post|null             $post         The translation.
	 * @param \WP_Post|null             $source       The source.
	 * @param bool                      $can_read_src Whether the viewer may read the source.
	 * @param bool                      $keep         Whether Mark as up to date is offered.
	 * @return void
	 */
	private function closed_box( array $row, array $summary, ?\WP_Post $post, ?\WP_Post $source, bool $can_read_src, bool $keep ): void {
		self::layout_open();
		self::aside_open();
		self::box_open( self::ACTIONS_TITLE_ID, __( 'Decision', 'perflocale' ) );
		$parts = self::summary_parts( $summary );

		if ( [] !== $parts ) {
			echo '<p class="description perflocale-review__summary">' . esc_html( implode( ', ', $parts ) . '.' ) . '</p>';
		}

		if ( $this->decides ) {
			self::actions_open();

			if ( $keep ) {
				$this->keep_form( $row['id'], true );
			}

			$this->reject_form( $row['id'] );

			if ( $keep ) {
				$this->help_lines();
			}

			echo '</div>';
		}

		$this->approver_line();
		self::box_close();
		self::translation_box( $row, $post, $source, $can_read_src );
		self::aside_close();

		if ( $keep && $can_read_src && $source instanceof \WP_Post ) {
			$this->source_changes( $row, $summary, $source );
		}

		self::layout_close();
	}

	/**
	 * The main column of an update without content to apply: what changed on the original since the last sync, for who may
	 * edit the original (as core shows revisions).
	 *
	 * @param array<string, int|string> $row     Change row.
	 * @phpstan-param ChangeRow $row
	 * @param array<mixed>              $summary Summary.
	 * @param \WP_Post                  $source  The source, readable by the viewer.
	 * @return void
	 */
	private function source_changes( array $row, array $summary, \WP_Post $source ): void {
		global $wpdb;

		if ( ! current_user_can( 'edit_post', $source->ID ) ) {
			self::no_source_changes( __( 'Only people who can edit the original see its earlier version.', 'perflocale' ) );

			return;
		}

		// The pair's recorded base: a held update leaves it as it was. The update's own `base_id` is the original it was made from.
		$repo     = new ResyncRepository();
		$state    = $repo->state( $row['object_id'] );
		$before   = null !== $state && $source->ID === $state['source_id'] && $row['language_id'] === $state['language_id'] ? $state['base_id'] : 0;
		$base     = $before !== Scalar::int( $summary['base_id'] ?? 0 ) ? $repo->base( $before ) : null;
		$document = null !== $base && $source->ID === $base['source_id'] ? \PerfLocale\Resync\SyncRecorder::base_document( $base ) : null;

		if ( null === $document ) {
			// Each read clears last_error, and the first failed one ends the chain above.
			$failed = $wpdb instanceof \wpdb && '' !== $wpdb->last_error;
			self::no_source_changes( $failed ? __( 'The earlier version of the original could not be read. Reload the page.', 'perflocale' ) : __( 'The earlier version of the original is not stored, so its changes cannot be shown.', 'perflocale' ) );

			return;
		}

		echo '<div class="perflocale-review__main">';

		$plugin  = \PerfLocale\Plugin::get_instance();
		$attrs   = \PerfLocale\Admin\StringReview::lang_attrs( ( new \PerfLocale\Translation\PostTranslationManager( $plugin->cache(), $plugin->settings() ) )->detect_post_language( $source->ID ) );
		$left_t  = __( 'Original before', 'perflocale' );
		$right_t = __( 'Original now', 'perflocale' );
		$compare = $document['content'] === $source->post_content ? null : BlockCompare::compare( $document['content'], $source->post_content );
		$rows    = null !== $compare && BlockCompare::MODE_BLOCKS === $compare['mode'] ? new BlockRows( $compare['rows'], [], [] ) : null;
		$content = new ContentView( new WordDiff( $this->budget ), $left_t, $right_t, $attrs, $attrs );

		self::section_open( 'content', __( 'Content', 'perflocale' ) );

		if ( null === $compare ) {
			echo '<p class="description">' . esc_html__( 'No visible difference.', 'perflocale' ) . '</p>';
		} else {
			$this->visual( $compare, $rows, $document['content'], $source->post_content, $content, $left_t, $right_t );
		}

		self::section_close();
		$this->fields( $content, $source, [ $document['title'], $source->post_title ], [ $document['excerpt'], $source->post_excerpt ], [] );
		echo '</div>';
	}

	/**
	 * The main column of source_changes() when there is nothing to compare: why.
	 *
	 * @param string $why Text, unescaped.
	 * @return void
	 */
	private static function no_source_changes( string $why ): void {
		echo '<div class="perflocale-review__main">';
		self::section_open( 'content', __( 'Content', 'perflocale' ) );
		echo '<p class="description">' . esc_html( $why ) . '</p>';
		self::section_close();
		echo '</div>';
	}

	/**
	 * The Decision box: what Apply writes, the forms, and how Undo works.
	 *
	 * @param int                            $id        Change id.
	 * @param string                         $sentence  What Apply writes.
	 * @param array<int, string>             $parts     The summary's counts.
	 * @phpstan-param list<string> $parts
	 * @param array{bool, bool, string}|null $forms     Apply's kses_ok, edited and described ids; null for a viewer who does not decide.
	 * @param string                         $left_text The summary part linked to the first part left in the source language ('' = none).
	 * @return void
	 */
	private function decision_box( int $id, string $sentence, array $parts, ?array $forms, string $left_text = '' ): void {
		self::box_open( self::ACTIONS_TITLE_ID, __( 'Decision', 'perflocale' ) );
		echo '<p class="perflocale-review-box__sentence">' . esc_html( $sentence ) . '</p>';

		if ( [] !== $parts ) {
			$html = array_map( static fn( string $part ): string => '' !== $left_text && $part === $left_text ? '<a href="#' . esc_attr( ContentView::LEFT_ANCHOR ) . '">' . esc_html( $part ) . '</a>' : esc_html( $part ), $parts );
			echo '<p class="description perflocale-review__summary">' . implode( esc_html( ', ' ), $html ) . '.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped above.
		}

		if ( null === $forms ) {
			$this->approver_line();
			self::box_close();

			return;
		}

		$this->decision_forms( $id, $forms[0], $forms[1], $forms[2] );
		echo '<p class="perflocale-review-box__foot">' . esc_html__( 'After you apply it, you can undo it on this page as long as nobody changes the translation in the meantime.', 'perflocale' ) . '</p>';
		self::box_close();
	}

	/**
	 * What Apply writes, in one sentence.
	 *
	 * @param array<string, mixed>|null $compare       The block comparison (null: the content does not change).
	 * @param BlockRows|null            $rows          The rows (null: compared line by line or no change).
	 * @param int                       $field_changes Title, excerpt and fields that change.
	 * @return string
	 */
	public static function sentence( ?array $compare, ?BlockRows $rows, int $field_changes ): string {
		if ( null !== $compare && null === $rows ) {
			return __( 'Applying writes the changes shown here.', 'perflocale' );
		}

		$counts  = null === $rows ? [] : $rows->counts;
		$changes = ( $counts['changed'] ?? 0 ) + ( $counts['added'] ?? 0 ) + $field_changes;
		$removed = $counts['removed'] ?? 0;
		$person  = $counts['person'] ?? 0;

		if ( 0 === $changes && 0 === $removed ) {
			return __( 'Applying writes no visible change.', 'perflocale' );
		}

		/* translators: %d: number of changes. */
		$out = 0 === $changes ? '' : sprintf( _n( 'Applying writes %d change.', 'Applying writes %d changes.', $changes, 'perflocale' ), $changes );

		if ( $removed > 0 ) {
			/* translators: %d: number of blocks. */
			$out .= ' ' . sprintf( _n( 'It removes %d block.', 'It removes %d blocks.', $removed, 'perflocale' ), $removed );
		}

		if ( $person > 0 ) {
			/* translators: %d: number of blocks. */
			$out .= ' ' . sprintf( _n( '%d block written by a person stays.', '%d blocks written by a person stay.', $person, 'perflocale' ), $person );
		}

		return trim( $out );
	}

	/**
	 * The Apply, Mark as up to date and Reject forms.
	 *
	 * @param int    $id        Change id.
	 * @param bool   $kses_ok   Whether Apply carries the acknowledgement of the viewer's save filters.
	 * @param bool   $edited    Whether the translation changed since the proposal (Apply disabled).
	 * @param string $described Ids of the notices that describe Apply.
	 * @return void
	 */
	private function decision_forms( int $id, bool $kses_ok, bool $edited, string $described ): void {
		self::actions_open();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form is-apply">';
		echo '<input type="hidden" name="action" value="perflocale_review_apply">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';

		if ( $kses_ok ) {
			echo '<input type="hidden" name="kses_ok" value="1">';
		}

		\PerfLocale\Admin\PostGate::field( 'review_apply', $id );
		echo '<button type="submit" class="button button-primary button-large"' . ( $edited ? ' disabled' : '' ) . ( '' === $described ? '' : ' aria-describedby="' . esc_attr( $described ) . '"' ) . '>' . esc_html__( 'Apply update', 'perflocale' ) . '</button> ';
		echo '<button type="submit" class="button button-large" name="edit" value="1"' . ( $edited ? ' disabled' : '' ) . ( '' === $described ? '' : ' aria-describedby="' . esc_attr( $described ) . '"' ) . '>' . esc_html__( 'Apply and edit', 'perflocale' ) . '</button>';
		echo '</form>';
		$this->keep_form( $id );
		$this->reject_form( $id );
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
	 * The line naming the changed fields the update holds no text for: those its fields and withheld_line() do not show.
	 *
	 * @param array<mixed> $summary The row's summary.
	 * @param array<mixed> $payload The row's payload.
	 * @return void
	 */
	private static function open_fields_line( array $summary, array $payload ): void {
		$shown = array_map( 'strval', array_keys( is_array( $payload['meta'] ?? null ) ? $payload['meta'] : [] ) );
		$names = array_diff( Scalar::strings( $summary['fields_open'] ?? [] ), $shown, Scalar::strings( $summary['withheld'] ?? [] ) );

		if ( [] !== $names ) {
			/* translators: %s: list of custom field names. */
			echo '<p class="perflocale-review__withheld">' . esc_html( sprintf( __( 'This update has no text for these fields, which are new or changed on the original, or could not be compared: %s. Check them in the editor, then Mark as up to date.', 'perflocale' ), wp_sprintf( '%l', array_values( $names ) ) ) ) . '</p>';
		}
	}

	/**
	 * Open the group of decision forms, named by the box heading.
	 *
	 * @return void
	 */
	private static function actions_open(): void {
		echo '<div class="perflocale-review__actions" role="group" aria-labelledby="' . esc_attr( self::ACTIONS_TITLE_ID ) . '">';
	}

	/**
	 * Reject behind a confirm: a disclosure that says what Reject does, then the Reject form and Cancel (a page link).
	 *
	 * @param int $id Change id.
	 * @return void
	 */
	private function reject_form( int $id ): void {
		if ( ! $this->decides ) {
			return;
		}

		// A native disclosure confirms (no script); the POST with its id-bound nonce and the capability check stays the gate.
		echo '<details class="perflocale-review__reject">';
		echo '<summary class="button-link button-link-delete">' . esc_html__( 'Reject this update', 'perflocale' ) . '</summary>';
		echo '<div class="perflocale-review__reject-body">';
		echo '<p id="' . esc_attr( self::REJECT_HELP_ID ) . '">' . esc_html( self::reject_text() ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form is-reject">';
		echo '<input type="hidden" name="action" value="perflocale_review_reject">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
		\PerfLocale\Admin\PostGate::field( 'review_reject', $id );
		echo '<button type="submit" class="button perflocale-review__reject-submit" aria-describedby="' . esc_attr( self::REJECT_HELP_ID ) . '">' . esc_html__( 'Reject', 'perflocale' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( \PerfLocale\Admin\ReviewUpdate::url( $id ) ) . '">' . esc_html__( 'Cancel', 'perflocale' ) . '</a>';
		echo '</form></div></details>';
	}

	/**
	 * The Mark as up to date form (action `perflocale_review_keep`).
	 *
	 * @param int  $id      Change id.
	 * @param bool $primary Whether it is the box's main action (no Apply offered).
	 * @return void
	 */
	private function keep_form( int $id, bool $primary = false ): void {
		if ( ! $this->decides ) {
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form is-keep">';
		echo '<input type="hidden" name="action" value="perflocale_review_keep">';
		echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
		\PerfLocale\Admin\PostGate::field( 'review_keep', $id );
		echo '<button type="submit" class="' . ( $primary ? 'button button-primary button-large' : 'button button-large' ) . '" aria-describedby="' . esc_attr( self::KEEP_HELP_ID ) . '">' . esc_html__( 'Mark as up to date', 'perflocale' ) . '</button>';
		echo '</form>';
	}

	/**
	 * What Mark as up to date and Reject do, below the buttons.
	 *
	 * @return void
	 */
	private function help_lines(): void {
		if ( ! $this->decides ) {
			return;
		}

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
		$source   = get_post( $row['source_id'] );
		$source   = $source instanceof \WP_Post ? $source : null;
		$can_read = ChangeService::may_read_original( $source );
		$post     = null === $read ? null : $read['post'];

		self::layout_open();
		self::aside_open();
		self::box_open( self::ACTIONS_TITLE_ID, __( 'Decision', 'perflocale' ) );
		echo '<p class="perflocale-review-box__sentence">' . esc_html( ChangeService::row_status_label( $row ) ) . '</p>';

		// Undo, or why it is not offered, comes before "Before and now".
		if ( '' !== $why ) {
			echo '<p class="description">' . esc_html( ChangeService::outcome( $why )['message'] ) . '</p>';
		} else {
			self::actions_open();
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perflocale-review__form is-undo">';
			echo '<input type="hidden" name="action" value="perflocale_review_undo">';
			echo '<input type="hidden" name="change" value="' . esc_attr( (string) $id ) . '">';
			\PerfLocale\Admin\PostGate::field( 'review_undo', $id );
			echo '<button type="submit" class="button button-large">' . esc_html__( 'Undo this update', 'perflocale' ) . '</button>';
			echo '</form>';
			echo '</div>';
		}

		self::box_close();
		self::translation_box( $row, $post, $source, $can_read );
		self::aside_close();
		echo '<div class="perflocale-review__main">';

		if ( null === $read || '' !== $blocked || ! PostTarget::previous_valid( $previous ) ) {
			echo '</div>';
			self::layout_close();

			return;
		}

		$post    = $read['post'];
		$before  = Scalar::str( $previous['post_content'] );
		$left_t  = __( 'Before this update', 'perflocale' );
		$right_t = __( 'Now', 'perflocale' );
		$compare = $before === $post->post_content ? null : BlockCompare::compare( $before, $post->post_content );
		$rows    = null !== $compare && BlockCompare::MODE_BLOCKS === $compare['mode'] ? new BlockRows( $compare['rows'], [], [] ) : null;
		$views   = self::views_for( null === $compare ? null : Scalar::str( $compare['mode'] ), false, false )[0];
		$view    = in_array( $this->view, $views, true ) ? $this->view : $views[0];
		$content = new ContentView( new WordDiff( $this->budget ), $left_t, $right_t, \PerfLocale\Admin\StringReview::lang_attrs( \PerfLocale\Plugin::get_instance()->lang_repo()->find( $row['language_id'] ) ) );

		echo '<h2 class="screen-reader-text">' . esc_html__( 'Before and now', 'perflocale' ) . '</h2>';
		$this->toolbar( $id, $view, $views, '', $rows, self::folded( $view, $rows, $compare ) );
		self::section_open( 'content', __( 'Content', 'perflocale' ) );

		if ( null === $compare ) {
			echo '<p class="description">' . esc_html__( 'This update did not change the content.', 'perflocale' ) . '</p>';
		} elseif ( 'code' === $view ) {
			( new ReviewBlocks( \Closure::fromCallable( [ $this, 'texts' ] ) ) )->body( $before, $post->post_content, $left_t, $right_t, 'code' );
		} else {
			$this->visual( $compare, $rows, $before, $post->post_content, $content, $left_t, $right_t );
		}

		self::section_close();

		$meta  = [];
		$specs = is_array( $previous['meta'] ?? null ) ? $previous['meta'] : [];

		foreach ( $keys as $key ) {
			$spec         = $specs[ $key ] ?? null;
			$now          = $read['fields'][ $key ] ?? null;
			$meta[ $key ] = [ is_array( $spec ) && ! empty( $spec['exists'] ) ? Scalar::str( $spec['value'] ?? '' ) : '', null === $now ? '' : $now, false ];
		}

		$this->fields( $content, $post, [ Scalar::str( $previous['post_title'] ), $post->post_title ], [ Scalar::str( $previous['post_excerpt'] ), $post->post_excerpt ], $meta );
		echo '</div>';
		self::layout_close();
	}

	/**
	 * The Visual view's content: the block rows, or the line diff when blocks cannot be compared.
	 *
	 * @param array<string, mixed> $compare The comparison.
	 * @param BlockRows|null       $rows    Its rows (null: not compared by block).
	 * @param string               $before  Earlier content.
	 * @param string               $now     Later content.
	 * @param ContentView          $content The view.
	 * @param string               $left_t  Earlier side's title.
	 * @param string               $right_t Later side's title.
	 * @return void
	 */
	private function visual( array $compare, ?BlockRows $rows, string $before, string $now, ContentView $content, string $left_t, string $right_t ): void {
		if ( null === $rows && BlockCompare::MODE_CLASSIC === $compare['mode'] ) {
			$content->classic( $before, $now );

			return;
		}

		if ( null === $rows ) {
			echo '<p class="description">' . esc_html( ReviewBlocks::mode_note( Scalar::str( $compare['mode'] ) ) ) . '</p>';
			$this->texts( $before, $now, $left_t, $right_t );

			return;
		}

		if ( [] === $rows->items ) {
			echo '<p class="description">' . esc_html__( 'No visible difference.', 'perflocale' ) . '</p>';

			return;
		}

		$content->blocks( $rows->items );
	}

	/**
	 * The Title, excerpt and fields section.
	 *
	 * @param ContentView                                $content The view.
	 * @param \WP_Post                                   $post    The translation.
	 * @param array{string, string}                      $title   Earlier and later title.
	 * @param array{string, string}                      $excerpt Earlier and later excerpt.
	 * @param array<string, array{string, string, bool}> $meta   Key => earlier, later, removed.
	 * @return void
	 */
	private function fields( ContentView $content, \WP_Post $post, array $title, array $excerpt, array $meta ): void {
		$labels = [];
		// PHP makes the array key of a field named "2024" an integer.
		$keys = array_map( 'strval', array_keys( $meta ) );

		foreach ( $keys as $key ) {
			$labels[ $key ] = FieldLabels::label( $key, $post );
		}

		$seo     = [] !== $meta && [] === array_filter( $keys, static fn( string $key ): bool => ! FieldLabels::is_seo( $key ) );
		$heading = [] === $meta ? __( 'Title and excerpt', 'perflocale' ) : ( $seo ? __( 'Title, excerpt and SEO', 'perflocale' ) : __( 'Title, excerpt and fields', 'perflocale' ) );

		self::section_open( 'fields', $heading );
		echo '<div class="perflocale-review-fields">';
		$content->field( __( 'Title', 'perflocale' ), $title[0], $title[1] );
		$content->field( __( 'Excerpt', 'perflocale' ), $excerpt[0], $excerpt[1] );

		foreach ( FieldLabels::order( $keys, $labels ) as $key ) {
			$content->field( $labels[ $key ], $meta[ $key ][0], $meta[ $key ][1], $meta[ $key ][2], $labels[ $key ] === $key ? '' : $key );
		}

		echo '</div>';
		self::section_close();
	}

	/**
	 * The views a content comparison offers and the one-line hint for a view left out. Each view must differ: Visual
	 * compares the text (classic content: part by part), Code the HTML, Preview renders it in the editor; content that
	 * cannot be split shows only its code.
	 *
	 * @param string|null $mode        BlockCompare mode; null when the content does not change.
	 * @param bool        $previewable Whether the proposal may render in the preview ({@see ReviewBlocks::previewable()}).
	 * @param bool        $pending     Whether the row is pending (an applied row offers no preview).
	 * @param bool        $runs        Whether code that would run is the reason ({@see ReviewBlocks::code_runs()}).
	 * @return array{0: non-empty-list<string>, 1: string}
	 */
	public static function views_for( ?string $mode, bool $previewable, bool $pending, bool $runs = false ): array {
		if ( null === $mode ) {
			return [ [ 'visual' ], '' ];
		}

		if ( BlockCompare::MODE_BLOCKS !== $mode && BlockCompare::MODE_CLASSIC !== $mode ) {
			// The Content box's note says why; the toolbar does not repeat it.
			return [ [ 'code' ], '' ];
		}

		if ( ! $pending ) {
			return [ [ 'visual', 'code' ], '' ];
		}

		if ( $previewable ) {
			return [ self::VIEWS, '' ];
		}

		return [
			[ 'visual', 'code' ],
			$runs
				? __( 'No preview: this update or the current translation holds code that would run in it.', 'perflocale' )
				: __( 'No preview: this update holds markup your account would not save exactly as proposed.', 'perflocale' ),
		];
	}

	/**
	 * How many unchanged blocks the shown view folds.
	 *
	 * @param string                    $view    The shown view.
	 * @param BlockRows|null            $rows    The rows (null: no block comparison).
	 * @param array<string, mixed>|null $compare BlockCompare::compare() of the two texts.
	 * @return int
	 */
	private static function folded( string $view, ?BlockRows $rows, ?array $compare ): int {
		return 'code' === $view && null !== $rows && is_array( $compare['rows'] ?? null ) ? ReviewBlocks::unchanged( $compare['rows'] ) : ( $rows->counts['same'] ?? 0 );
	}

	/**
	 * The view links (when more than one), the hint for a view left out, the "Hide unchanged blocks" switch and the counts.
	 *
	 * @param int                $id          Change id.
	 * @param string             $view        The shown view.
	 * @param array<int, string> $views       The views this content offers ({@see self::views_for()}).
	 * @phpstan-param list<string> $views
	 * @param string             $hint        Why a view is left out ('' for none).
	 * @param BlockRows|null     $rows        The rows (null: no block comparison).
	 * @param int                $same        Unchanged blocks the shown view folds.
	 * @return void
	 */
	private function toolbar( int $id, string $view, array $views, string $hint, ?BlockRows $rows, int $same ): void {
		$labels = array_intersect_key(
			[
				'visual'  => __( 'Visual', 'perflocale' ),
				'code'    => __( 'Code', 'perflocale' ),
				'preview' => __( 'Preview', 'perflocale' ),
			],
			array_flip( $views )
		);

		echo '<div class="perflocale-review-toolbar">';

		// One view needs no switch.
		if ( count( $labels ) > 1 ) {
			// Links, as each view is its own page load.
			echo '<nav class="perflocale-review-views" aria-label="' . esc_attr__( 'How to show the changes', 'perflocale' ) . '">';

			// What each view shows, under its label.
			$hints = [
				'visual'  => __( 'what changes', 'perflocale' ),
				'code'    => __( 'the HTML', 'perflocale' ),
				'preview' => __( 'as visitors see it', 'perflocale' ),
			];

			foreach ( $labels as $name => $label ) {
				$url = add_query_arg( 'view', $name, \PerfLocale\Admin\ReviewUpdate::url( $id ) );
				echo '<a class="perflocale-review-views__link" href="' . esc_url( $url ) . '"' . ( $name === $view ? ' aria-current="page"' : '' ) . '>'
					. '<span class="perflocale-review-views__label">' . esc_html( $label ) . '</span> '
					. '<span class="perflocale-review-views__hint">' . esc_html( $hints[ $name ] ) . '</span></a>';
			}

			echo '</nav>';
		}

		if ( '' !== $hint ) {
			echo '<p class="description perflocale-review-toolbar__hint">' . esc_html( $hint ) . '</p>';
		}

		if ( $same > 0 && 'preview' !== $view ) {
			/* translators: %d: number of blocks. */
			$shown = sprintf( _n( '%d unchanged block is shown.', '%d unchanged blocks are shown.', $same, 'perflocale' ), $same );
			/* translators: %d: number of blocks. */
			$hidden = sprintf( _n( '%d unchanged block is hidden.', '%d unchanged blocks are hidden.', $same, 'perflocale' ), $same );
			echo '<label class="perflocale-review-toolbar__hide" data-perflocale-review-hide data-perflocale-review-shown="' . esc_attr( $shown ) . '" data-perflocale-review-hidden="' . esc_attr( $hidden ) . '" hidden><input type="checkbox" checked autocomplete="off"> ' . esc_html__( 'Hide unchanged blocks', 'perflocale' ) . '</label>';
			echo '<span class="screen-reader-text" role="status" aria-live="polite" data-perflocale-review-live></span>';
			\PerfLocale\Admin\Assets::enqueue_script( self::SCRIPT, 'review-screen.js' );
		}

		// The Content box says how the content is compared; the toolbar does not repeat it.
		$counts = null === $rows ? '' : self::counts_line( $rows->counts );

		if ( '' !== $counts ) {
			echo '<p class="perflocale-review-toolbar__counts">' . esc_html( $counts ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The counts line, one part per non-zero count.
	 *
	 * @param array{changed: int, added: int, removed: int, person: int, same: int} $counts Counts.
	 * @return string
	 */
	public static function counts_line( array $counts ): string {
		$texts = [
			/* translators: %d: number of blocks. */
			'changed' => static fn( int $n ): string => sprintf( _n( '%d changed', '%d changed', $n, 'perflocale' ), $n ),
			/* translators: %d: number of blocks. */
			'added'   => static fn( int $n ): string => sprintf( _n( '%d added', '%d added', $n, 'perflocale' ), $n ),
			/* translators: %d: number of blocks. */
			'removed' => static fn( int $n ): string => sprintf( _n( '%d removed', '%d removed', $n, 'perflocale' ), $n ),
			/* translators: %d: number of blocks. */
			'person'  => static fn( int $n ): string => sprintf( _n( '%d kept as a person wrote it', '%d kept as a person wrote them', $n, 'perflocale' ), $n ),
			/* translators: %d: number of blocks. */
			'same'    => static fn( int $n ): string => sprintf( _n( '%d unchanged', '%d unchanged', $n, 'perflocale' ), $n ),
		];
		$out   = [];

		foreach ( $texts as $key => $text ) {
			if ( $counts[ $key ] > 0 ) {
				$out[] = $text( $counts[ $key ] );
			}
		}

		return [] === $out ? '' : implode( ', ', $out ) . '.';
	}

	/**
	 * The Translation box: language, post status and the update's status as rows, the editor links in the foot.
	 *
	 * @param array<string, int|string> $row          Change row.
	 * @phpstan-param ChangeRow $row
	 * @param \WP_Post|null             $post         The translation.
	 * @param \WP_Post|null             $source       The source.
	 * @param bool                      $can_read_src Whether the viewer may read the source.
	 * @return void
	 */
	private static function translation_box( array $row, ?\WP_Post $post, ?\WP_Post $source, bool $can_read_src ): void {
		self::box_open( 'perflocale-review-translation-title', __( 'Translation', 'perflocale' ) );
		$status   = $post instanceof \WP_Post ? get_post_status_object( $post->post_status ) : null;
		$language = \PerfLocale\Plugin::get_instance()->lang_repo()->find( $row['language_id'] );
		$code     = null === $language ? '' : \PerfLocale\Admin\LanguageLabel::get( $language, 'chip' );

		echo '<dl class="perflocale-review-box__facts">';
		echo '<dt>' . esc_html__( 'Language', 'perflocale' ) . '</dt><dd>' . esc_html( \PerfLocale\Admin\ResyncNotices::language_label( $row['language_id'] ) ) . ( '' === $code ? '' : ' <code>' . esc_html( $code ) . '</code>' ) . '</dd>';

		if ( $post instanceof \WP_Post && $status instanceof \stdClass && is_string( $status->label ?? null ) && '' !== $status->label ) {
			$tone = match ( $post->post_status ) {
				'publish'                       => 'published',
				'future', 'draft', 'auto-draft' => 'draft',
				'pending'                       => 'pending',
				default                         => 'empty',
			};
			echo '<dt>' . esc_html__( 'Status', 'perflocale' ) . '</dt><dd>' . self::pill( $tone, $status->label ) . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
		}

		$tone = match ( $row['status'] ) {
			Repo::STATUS_PENDING => 'pending',
			Repo::STATUS_APPLIED => 'published',
			Repo::STATUS_REFUSED => 'needs-update',
			default              => 'empty',
		};
		echo '<dt>' . esc_html_x( 'Update', 'noun: row label before the status of an update', 'perflocale' ) . '</dt><dd>' . self::pill( $tone, ChangeService::row_status_label( $row ) ) . '</dd></dl>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().

		$links = array_filter(
			[
				'edit'          => [ __( 'Edit the translation', 'perflocale' ), $post instanceof \WP_Post ? ObjectLinks::edit_url( $post->ID ) : '' ],
				'media-default' => [ __( 'Edit the source', 'perflocale' ), $source instanceof \WP_Post && $can_read_src ? ObjectLinks::edit_url( $source->ID ) : '' ],
			],
			static fn( array $link ): bool => '' !== $link[1]
		);

		if ( [] !== $links ) {
			echo '<ul class="perflocale-review-box__foot perflocale-review-box__links">';

			foreach ( $links as $icon => [ $label, $url ] ) {
				echo '<li><a href="' . esc_url( $url ) . '"><span class="dashicons dashicons-' . esc_attr( $icon ) . '" aria-hidden="true"></span>' . esc_html( $label ) . '</a></li>';
			}

			echo '</ul>';
		}

		self::box_close();
	}

	/**
	 * A pill in one of the shared status tones (admin-core.css).
	 *
	 * @param string $tone  Tone.
	 * @param string $label Text.
	 * @return string HTML.
	 */
	private static function pill( string $tone, string $label ): string {
		return '<span class="perflocale-review-badge perflocale-status-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Open the two-column layout (the aside comes first in the page: decide first, then the details).
	 *
	 * @return void
	 */
	private static function layout_open(): void {
		echo '<div class="perflocale-review__layout">';
	}

	/**
	 * Close the layout.
	 *
	 * @return void
	 */
	private static function layout_close(): void {
		echo '</div>';
	}

	/**
	 * Open the aside holding the Decision and Translation boxes.
	 *
	 * @return void
	 */
	private static function aside_open(): void {
		echo '<div class="perflocale-review__aside"><div class="perflocale-review__sticky">';
	}

	/**
	 * Close the aside.
	 *
	 * @return void
	 */
	private static function aside_close(): void {
		echo '</div></div>';
	}

	/**
	 * Open a box with its heading.
	 *
	 * @param string $id    Heading id.
	 * @param string $title Heading.
	 * @return void
	 */
	private static function box_open( string $id, string $title ): void {
		echo '<section class="postbox perflocale-review-box" aria-labelledby="' . esc_attr( $id ) . '"><div class="postbox-header"><h2 class="hndle" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2></div><div class="inside">';
	}

	/**
	 * Close a box.
	 *
	 * @return void
	 */
	private static function box_close(): void {
		echo '</div></section>';
	}

	/**
	 * Open a section of the main column with its heading.
	 *
	 * @param string $name  Section name (its ids).
	 * @param string $title Heading.
	 * @return void
	 */
	private static function section_open( string $name, string $title ): void {
		$id = 'perflocale-review-' . $name . '-title';
		echo '<section class="postbox perflocale-review-section is-' . esc_attr( $name ) . '" aria-labelledby="' . esc_attr( $id ) . '"' . ( 'content' === $name ? ' id="' . esc_attr( self::CONTENT_ID ) . '" data-perflocale-review-content' : '' ) . '><div class="postbox-header"><h2 class="hndle" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2></div><div class="inside">';
	}

	/**
	 * Close a section.
	 *
	 * @return void
	 */
	private static function section_close(): void {
		echo '</div></section>';
	}

	/**
	 * Whether a part was left in the source language (its proposed text is the source's), as the summary counts it.
	 *
	 * @param array<mixed> $part A part.
	 * @return bool
	 */
	public static function is_left_part( array $part ): bool {
		$source = Scalar::str( $part['source'] ?? '' );

		return '' !== $source && 'removed' !== Scalar::str( $part['status'] ?? '' ) && $source === Scalar::str( $part['proposed'] ?? '' );
	}

	/**
	 * Whether any part was left in the source language.
	 *
	 * @param array<mixed> $parts Parts.
	 * @return bool
	 */
	private static function has_left_part( array $parts ): bool {
		foreach ( $parts as $part ) {
			if ( is_array( $part ) && self::is_left_part( $part ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The parts table from the payload; a part that replaces a person's text is labelled.
	 *
	 * @param array<int, mixed> $parts        Parts.
	 * @param bool              $can_read_src Whether the source text may be shown.
	 * @param object|null       $target_lang  The translation's language (lang/dir of its cells).
	 * @param object|null       $source_lang  The source post's language.
	 * @param string            $title        The table's heading ('' = "Parts").
	 * @param bool              $mark_left    Whether the first part left in the source language gets the summary's anchor.
	 * @return void
	 */
	private function parts_table( array $parts, bool $can_read_src, ?object $target_lang = null, ?object $source_lang = null, string $title = '', bool $mark_left = false ): void {
		if ( [] === $parts ) {
			return;
		}

		echo '<h2 class="perflocale-review__parts-title">' . esc_html( '' === $title ? __( 'Parts', 'perflocale' ) : $title ) . '</h2>';
		echo '<div class="perflocale-review__parts-wrap"><table class="widefat striped perflocale-stack perflocale-review__parts"><thead><tr>';
		echo '<th>' . esc_html__( 'Part', 'perflocale' ) . '</th><th>' . esc_html__( 'Status', 'perflocale' ) . '</th>';

		if ( $can_read_src ) {
			echo '<th>' . esc_html__( 'New source text', 'perflocale' ) . '</th>';
		}

		echo '<th>' . esc_html__( 'Current translation', 'perflocale' ) . '</th><th>' . esc_html__( 'Proposed', 'perflocale' ) . '</th>';
		echo '</tr></thead><tbody>';

		$target = \PerfLocale\Admin\StringReview::lang_attrs( $target_lang );
		$source = \PerfLocale\Admin\StringReview::lang_attrs( $source_lang );
		// The opening tags go through wp_kses at the echo; the cell text stays esc_html only.
		$tags = array_fill_keys( [ 'div', 'span' ], array_fill_keys( [ 'lang', 'dir' ], true ) );

		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}

			$anchor    = $mark_left && $can_read_src && self::is_left_part( $part );
			$mark_left = $mark_left && ! $anchor;
			echo '<tr' . ( $anchor ? ' id="' . esc_attr( ContentView::LEFT_ANCHOR ) . '" tabindex="-1"' : '' ) . '>';
			echo '<td>' . esc_html( self::part_label( $part ) ) . '</td>';
			echo '<td data-colname="' . esc_attr( __( 'Status', 'perflocale' ) ) . '"><div>' . esc_html( self::part_status( $part ) ) . ( true === ( $part['machine'] ?? null ) ? '<br><span class="description">' . esc_html__( 'Machine translated', 'perflocale' ) . '</span>' : '' ) . '</div></td>';

			if ( $can_read_src ) {
				echo '<td data-colname="' . esc_attr( __( 'New source text', 'perflocale' ) ) . '">' . wp_kses( '<div' . $source . '>', $tags ) . esc_html( Scalar::str( $part['source'] ?? '' ) ) . '</div></td>';
			}

			$note = self::part_note( $part );

			// The language goes on the text, not the cell: the note and the phone label are admin text.
			echo '<td data-colname="' . esc_attr( __( 'Current translation', 'perflocale' ) ) . '">' . wp_kses( '<span' . $target . '>', $tags ) . esc_html( Scalar::str( $part['current'] ?? '' ) ) . '</span>' . ( '' === $note ? '' : '<p class="description">' . esc_html( $note ) . '</p>' ) . '</td>';
			echo '<td data-colname="' . esc_attr( __( 'Proposed', 'perflocale' ) ) . '">' . wp_kses( '<div' . $target . '>', $tags ) . esc_html( Scalar::str( $part['proposed'] ?? '' ) ) . '</div></td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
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
	 * Both texts, escaped and whole, in two scrolling columns (a difference too large to compare on this screen).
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
			'kses_failed'      => __( 'Not saved: the text could not be cleaned of disallowed markup (a server limit was reached).', 'perflocale' ),
			'kses_cut'         => \PerfLocale\Translation\KsesFailed::cut_text(),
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

		foreach ( [ 'title', 'content', 'excerpt' ] as $part ) {
			if ( in_array( 'left_out_' . $part, $flags, true ) ) {
				$item = \PerfLocale\Translation\CopyFailureWatch::items( [ [ 'step' => 'cleaned_content', 'keys' => [ 'post_' . $part ] ] ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One entry.
				/* translators: %s: comma-separated list such as "Title, Excerpt, subtitle". */
				$texts[ 'left_out_' . $part ] = sprintf( __( 'This update also leaves out the source\'s changes to: %s. Translate them in the editor, then Mark as up to date.', 'perflocale' ), $item );
			}
		}

		foreach ( $flags as $flag ) {
			$flag = Scalar::str( $flag );

			if ( '' !== $flag ) {
				$out[ $flag ] = $texts[ $flag ] ?? __( 'Something in this update needs a check before you apply it.', 'perflocale' );
			}
		}

		return $out;
	}
}
