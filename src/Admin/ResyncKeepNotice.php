<?php
/**
 * The Translations page notice after a bulk Keep.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts of a bulk "Mark as up to date" in the redirect, and the notice that reads them back.
 *
 * @since 1.0.8.1
 */
final class ResyncKeepNotice {

	/**
	 * The redirect's query args for a KeepDecision::held() result.
	 *
	 * @param array{kept: int, outdated: int, refused: array<string, int>, unproven: list<int>, unplaced: int, skipped: int, other: bool, next: string, ids: array<string, list<int>>}|string|null $result Result; null or a code: nothing was kept.
	 * @return array<string, int|string> `keep_next`: held()'s token, which the next confirmed press sends back.
	 */
	public static function args( array|string|null $result ): array {
		if ( ! is_array( $result ) ) {
			return [ 'keep_failed' => 1 ];
		}

		$changed  = $result['refused']['keep_changed'] ?? 0;
		$approver = $result['refused']['needs_approver'] ?? 0;
		$locked   = $result['refused']['post_locked'] ?? 0;
		$gone     = $result['refused']['target_gone'] ?? 0;
		$empty    = $result['refused']['keep_empty'] ?? 0;

		return [
			'kept'          => $result['kept'],
			'kept_flagged'  => $result['outdated'],
			'keep_changed'  => $changed,
			'keep_approver' => $approver,
			'keep_locked'   => $locked,
			'keep_gone'     => $gone,
			'keep_empty'    => $empty,
			'keep_refused'  => array_sum( $result['refused'] ) - $changed - $approver - $locked - $gone - $empty,
			'keep_review'   => count( $result['unproven'] ),
			'keep_unplaced' => $result['unplaced'],
			'keep_skipped'  => $result['skipped'],
			'keep_other'    => $result['other'] ? 1 : 0,
			'keep_more'     => '' !== $result['next'] ? 1 : 0,
		] + ( '' !== $result['next'] ? [ 'keep_next' => $result['next'] ] : [] );
	}

	/**
	 * The redirect's `keep_next` token as KeepCursor writes it, else ''.
	 *
	 * @param mixed $raw Request value.
	 * @return string
	 */
	public static function token( mixed $raw ): string {
		$raw = is_string( $raw ) ? $raw : '';

		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,512}$/', $raw ) ? $raw : '';
	}

	/**
	 * Print the notice from the redirect's args.
	 *
	 * @return void
	 */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display of counts from our own redirect; nothing is acted upon.
		$get = static fn ( string $key ): int => max( 0, Scalar::int( $_GET[ $key ] ?? 0 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Non-negative integers through Scalar::int(), escaped on output.
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 1 === $get( 'keep_failed' ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The waiting updates could not be read, so nothing was kept. Try again in a few minutes.', 'perflocale' ) . '</p></div>';

			return;
		}

		$kept     = $get( 'kept' );
		$flagged  = $get( 'kept_flagged' );
		$changed  = $get( 'keep_changed' );
		$refused  = $get( 'keep_refused' );
		$approver = $get( 'keep_approver' );
		$locked   = $get( 'keep_locked' );
		$gone     = $get( 'keep_gone' );
		$empty    = $get( 'keep_empty' );
		$no_hold  = $get( 'keep_no_hold' );
		$review   = $get( 'keep_review' );
		$unplaced = $get( 'keep_unplaced' );
		$skipped  = $get( 'keep_skipped' );
		$left     = $flagged + $changed + $approver + $locked + $gone + $empty + $refused + $review + $unplaced + $skipped + $no_hold;
		$lines    = [];

		if ( 0 === $kept + $left + $get( 'keep_other' ) + $get( 'keep_more' ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'No update is waiting for the selected translations, so nothing was marked as up to date.', 'perflocale' ) . '</p></div>';

			return;
		}

		// Nothing marked and nothing kept: only the lines that say why.
		if ( $kept + $review > 0 ) {
			/* translators: 1: number of translations marked as up to date, 2: number of held updates kept for review. */
			$lines[] = sprintf( _n( '%1$d translation marked as up to date. %2$d kept for review: open each one to decide.', '%1$d translations marked as up to date. %2$d kept for review: open each one to decide.', $kept, 'perflocale' ), $kept, $review );
		}

		if ( $flagged > 0 ) {
			/* translators: %d: number of kept translations still marked Outdated. */
			$lines[] = sprintf( _n( '%d of them is still marked Outdated for another reason, such as synced fields that could not be copied. Open it and save it to clear the mark.', '%d of them are still marked Outdated for another reason, such as synced fields that could not be copied. Open them and save them to clear the mark.', $flagged, 'perflocale' ), $flagged );
		}

		if ( $changed > 0 ) {
			/* translators: %d: number of updates whose source changed. */
			$lines[] = sprintf( _n( '%d was not kept because its source changed after the update was computed. Run Update translations again, then decide on the new update.', '%d were not kept because their source changed after the update was computed. Run Update translations again, then decide on the new updates.', $changed, 'perflocale' ), $changed );
		}

		if ( $approver > 0 ) {
			/* translators: %d: number of updates only an approver may keep. */
			$lines[] = sprintf( _n( '%d was not kept. Only an editor or administrator can decide on it. You can still edit the translation.', '%d were not kept. Only an editor or administrator can decide on them. You can still edit the translations.', $approver, 'perflocale' ), $approver );
		}

		if ( $locked > 0 ) {
			/* translators: %d: number of updates not kept because another person has the translation open. */
			$lines[] = sprintf( _n( '%d was not kept because another person is editing the translation right now. Run the action again later.', '%d were not kept because other people are editing the translations right now. Run the action again later.', $locked, 'perflocale' ), $locked );
		}

		if ( $gone > 0 ) {
			/* translators: %d: number of held updates closed because their translation is gone or belongs to another original. */
			$lines[] = sprintf( _n( '%d waiting update was removed: its translation is in the Trash, was deleted or no longer belongs to this original.', '%d waiting updates were removed: their translations are in the Trash, were deleted or no longer belong to these originals.', $gone, 'perflocale' ), $gone );
		}

		if ( $empty > 0 ) {
			/* translators: %d: number of held updates whose translation has no text. */
			$lines[] = sprintf( _n( '%d was not kept because its translation is empty. Translate it, or apply the update from its "Update waiting" link.', '%d were not kept because their translations are empty. Translate them, or apply the updates from their "Update waiting" links.', $empty, 'perflocale' ), $empty );
		}

		if ( $unplaced > 0 ) {
			/* translators: %d: number of held updates that leave out a source change. */
			$lines[] = sprintf( _n( '%d needs a review: some changes in the original could not be merged with a person\'s text. Open it from its "Update waiting" link to decide.', '%d need a review one by one: some changes in the original could not be merged with a person\'s text. Open them from their "Update waiting" links to decide.', $unplaced, 'perflocale' ), $unplaced );
		}

		if ( $review + $unplaced > 0 ) {
			$lines[] = __( 'An update is kept for review when it cannot be shown that a person saved the translation after its original changed, or when custom fields of the original may have changed too. Open the translation, check it and click Save, then run this again. If Save is not available because nothing changed, or the update is still kept, open its "Update waiting" link and click Mark as up to date there.', 'perflocale' );
			$lines[] = __( 'For an update that was already waiting before PerfLocale 1.0.8.3: run Update translations once with the same settings, then check and save the translation, then run this again.', 'perflocale' );
		}

		if ( $skipped > 0 ) {
			/* translators: %d: number of selected posts or held updates the user may not edit. */
			$lines[] = sprintf( _n( '%d was skipped because you cannot edit it.', '%d were skipped because you cannot edit them.', $skipped, 'perflocale' ), $skipped );
		}

		if ( $no_hold > 0 ) {
			/* translators: %d: number of selected translations marked Outdated without a waiting update. */
			$lines[] = sprintf( _n( '%d is marked Outdated, but no update is waiting for it. The mark goes away when you change its text and save it.', '%d are marked Outdated, but no update is waiting for them. The mark goes away when you change their text and save them.', $no_hold, 'perflocale' ), $no_hold );
		}

		if ( $refused > 0 ) {
			/* translators: %d: number of updates not kept for another reason. */
			$lines[] = sprintf( _n( '%d was not kept: it is being changed right now or you cannot edit it. Open it from its "Update waiting" link to see why.', '%d were not kept: they are being changed right now or you cannot edit them. Open them from their "Update waiting" links to see why.', $refused, 'perflocale' ), $refused );
		}

		if ( 1 === $get( 'keep_other' ) ) {
			$lines[] = __( 'Other waiting updates in this selection need a review one by one: only updates held because the translation was changed outside ReSync are kept in bulk.', 'perflocale' );
		}

		if ( 1 === $get( 'keep_more' ) ) {
			$lines[] = __( 'More updates are waiting in this selection. Run the action again to keep the next ones.', 'perflocale' );
		}

		$class = $left > 0 ? 'notice-warning' : 'notice-success';

		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( implode( ' ', $lines ) ) . '</p></div>';
	}
}
