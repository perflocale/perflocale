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
	 * @param array{kept: int, outdated: int, refused: array<string, int>, other: bool, next: string}|string|null $result Result; null or a code: nothing was kept.
	 * @return array<string, int>
	 */
	public static function args( array|string|null $result ): array {
		if ( ! is_array( $result ) ) {
			return [ 'keep_failed' => 1 ];
		}

		$changed  = $result['refused']['keep_changed'] ?? 0;
		$approver = $result['refused']['needs_approver'] ?? 0;

		return [
			'kept'          => $result['kept'],
			'kept_flagged'  => $result['outdated'],
			'keep_changed'  => $changed,
			'keep_approver' => $approver,
			'keep_refused'  => array_sum( $result['refused'] ) - $changed - $approver,
			'keep_other'    => $result['other'] ? 1 : 0,
			'keep_more'     => '' !== $result['next'] ? 1 : 0,
		];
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
		$lines    = [];

		/* translators: %d: number of translations kept. */
		$lines[] = sprintf( _n( '%d translation kept as it is and marked as up to date.', '%d translations kept as they are and marked as up to date.', $kept, 'perflocale' ), $kept );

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

		$class = $flagged > 0 || $changed > 0 || $approver > 0 || $refused > 0 ? 'notice-warning' : 'notice-success';

		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( implode( ' ', $lines ) ) . '</p></div>';
	}
}
