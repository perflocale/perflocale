<?php
/**
 * Pairs an earlier update left Outdated only because of fields a recording had listed.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Automation\PostTarget;
use PerfLocale\Automation\Policy;
use PerfLocale\Database\CasOwner;
use PerfLocale\Database\CasSeen;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settles such a pair on proof from its history: no engine, no provider, no post write. Asked by a ReSync run only for a
 * row an update left incomplete, on a site with an SEO add-on; no proof changes nothing. Without proof, a person's save
 * of the translation in an editor makes the row a recording.
 *
 * @since 1.0.8.3
 *
 * @phpstan-import-type StateRow from ResyncRepository
 * @phpstan-import-type LiveRead from PostTarget
 */
final class StuckFields {

	/** The SEO add-ons. */
	private const SEO_ADDONS = [ 'aioseo', 'rankmath', 'seopress', 'slimseo', 'theseoframework', 'yoast' ];

	/**
	 * Whether a state row may be such a pair's: an update's, incomplete, over an earlier base.
	 *
	 * @param array<string, int|string> $state The state, narrow or whole.
	 * @phpstan-param StateRow $state
	 * @return bool
	 */
	public static function possible( array $state ): bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		return 0 === $state['complete'] && SyncRecorder::HOW_APPLIED === $state['how'] && $state['prev_base_id'] > 0
			&& $plugin->has( \PerfLocale\Plugin::SERVICE_ADDONS )
			&& [] !== array_filter( self::SEO_ADDONS, [ $plugin->addon_registry(), 'is_booted' ] );
	}

	/**
	 * The update that wrote the row, when its narrow columns say it ran on a recording's base and left nothing but unproven
	 * fields: one small read before any whole row.
	 *
	 * @param array<string, int|string> $state The state, narrow or whole.
	 * @phpstan-param StateRow $state
	 * @return int The change row's id; 0 when there is no proof, or no answer.
	 */
	public static function update_of( array $state ): int {
		$change  = ( new PendingChangeRepository() )->newest_applied_narrow( 'post', $state['translation_id'], $state['language_id'] );
		$summary = null === $change ? [] : PendingChangeRepository::decode( $change['summary'] );

		if ( null === $change || $change['result_hash'] !== $state['translation_hash'] || SyncRecorder::QUALITY_CONFIRM !== ( $summary['base_quality'] ?? '' )
			|| Scalar::int( $summary['base_id'] ?? 0 ) !== $state['base_id'] || true === ( $summary['open_before'] ?? false )
			|| Scalar::int( $summary['left_source'] ?? 0 ) + Scalar::int( $summary['fuzzy'] ?? 0 ) + Scalar::int( $summary['unplaced'] ?? 0 ) > 0
			|| [] !== array_diff( Policy::counted_flags( Scalar::strings( $summary['flags'] ?? [] ) ), [ 'stored_differs' ] ) ) {
			return 0;
		}

		return $change['id'];
	}

	/**
	 * Whether that update left only fields its recording listed, the source having the same value for each before and after
	 * it, and the translation is as it left it, each field with a text. A failed read is no proof.
	 *
	 * @param array<string, int|string> $row  The whole state row; its base is the source as it is (the caller compared them).
	 * @phpstan-param StateRow $row
	 * @param array<string, mixed>      $read The translation's read over the base's keys.
	 * @phpstan-param LiveRead $read
	 * @param int                       $update {@see self::update_of()}.
	 * @return bool
	 */
	public static function proven( array $row, array $read, int $update ): bool {
		if ( $read['hash'] !== $row['translation_hash'] || $read['digest'] !== $row['translation_fields_hash'] ) {
			return false;
		}

		$change = ( new PendingChangeRepository() )->find( $update );

		if ( null === $change ) {
			return false;
		}

		$summary = PendingChangeRepository::decode( $change['summary'] );
		$before  = PendingChangeRepository::decode( $change['previous'] )['state'] ?? null;
		$fields  = Scalar::strings( $summary['fields_unknown'] ?? [] );
		$listed  = Scalar::strings( PendingChangeRepository::decode( $row['fields_unknown'] ) );

		// The row's list is empty once settle() began: the update's own names the fields.
		if ( [] === $fields || ( [] !== $listed && $listed !== $fields ) ) {
			return false;
		}

		// Straight from the recording: an update in between may have passed over a changed field.
		if ( ! is_array( $before ) || SyncRecorder::HOW_CONFIRMED !== ( $before['how'] ?? '' ) || Scalar::int( $before['prev_base_id'] ?? 0 ) > 0 || Scalar::int( $before['base_id'] ?? 0 ) !== $row['prev_base_id']
			|| Scalar::int( $before['source_id'] ?? 0 ) !== $row['source_id'] || Scalar::int( $before['language_id'] ?? 0 ) !== $row['language_id']
			|| [] !== array_diff( $fields, Scalar::strings( PendingChangeRepository::decode( $before['fields_unknown'] ?? '' ) ) ) ) {
			return false;
		}

		$repo = new ResyncRepository();
		$old  = $repo->base( $row['prev_base_id'] );
		$new  = $repo->base( $row['base_id'] );

		if ( null === $old || null === $new ) {
			return false;
		}

		$old  = Store::decode_fields( $old['fields'] )['values'];
		$new  = Store::decode_fields( $new['fields'] )['values'];
		$none = [];

		foreach ( $fields as $key ) {
			if ( '' === ( $read['fields'][ $key ] ?? '' ) || ! array_key_exists( $key, $old ) || ! array_key_exists( $key, $new ) || $old[ $key ] !== $new[ $key ] ) {
				return false;
			}

			if ( null === $new[ $key ] ) {
				$none[] = $key;
			}
		}

		// Null may be several rows: only a proven missing one is no value.
		return [] === $none || PostTarget::rowless_keys( $row['source_id'], $none ) === $none;
	}

	/**
	 * A person saved the translation in an editor: the row an update left incomplete is a recording from here on, over the
	 * same base, so a source field that changes later is held; as in a recording, a field the translation has no value for
	 * is not listed. Not an autosave, nor a save ReSync, machine translation or a copy update makes; not over work the
	 * update left when the save changed no text.
	 *
	 * @param int  $id    The post.
	 * @param bool $moved Whether the save changed its title, content or excerpt.
	 * @return void
	 */
	public static function saved_by_person( int $id, bool $moved ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ( class_exists( \PerfLocale\Automation\ChangeService::class, false ) && \PerfLocale\Automation\ChangeService::is_writing_post( $id ) )
			|| ( class_exists( \PerfLocale\Translation\SaveScope::class, false ) && \PerfLocale\Translation\SaveScope::claimed( $id ) )
			|| ! Store::available() ) {
			return;
		}

		$repo  = new ResyncRepository();
		$state = $repo->state( $id );

		if ( null === $state || 0 !== $state['complete'] || SyncRecorder::HOW_APPLIED !== $state['how'] || '' === $state['fields_unknown'] || '' !== $state['intent'] ) {
			return;
		}

		if ( ! $moved ) {
			global $wpdb;

			$newest = ( new PendingChangeRepository() )->newest_applied_narrow( 'post', $id, $state['language_id'] );

			// No row and a failed read look alike.
			if ( null === $newest ? ! $wpdb instanceof \wpdb || '' !== $wpdb->last_error : PairRunner::left_work( $newest ) ) {
				return;
			}
		}

		$listed = Scalar::strings( PendingChangeRepository::decode( $state['fields_unknown'] ) );
		$empty  = SyncRecorder::valueless_keys( $id, $listed );

		if ( false !== $empty ) {
			$repo->confirm_listed( $id, $state['base_id'], $state['fields_unknown'], array_values( array_diff( $listed, $empty ) ) );
		}
	}

	/**
	 * Under the target lock, over the row proven() judged: empty its list, clear the Outdated mark while the source still is
	 * the base, then complete the row. Stopped after any step, the next run finds the rest.
	 *
	 * @param array<string, int|string> $row    The row.
	 * @phpstan-param StateRow $row
	 * @param array<int, object>        $cas    The renewed target lock and the observed row.
	 * @phpstan-param array{0: CasOwner, 1: CasSeen|null} $cas
	 * @param string                    $status The translation's post status.
	 * @return bool Whether the mark was cleared.
	 */
	public static function settle( array $row, array $cas, string $status ): bool {
		$repo = new ResyncRepository();
		$base = $repo->base( $row['base_id'] );
		$done = null === $base || null === $cas[1] ? null : $repo->cas_state( $cas[0], $row['translation_id'], $cas[1], [ 'fields_unknown' => '' ] );

		if ( null === $base || null === $done || ! $done->done() || ! SyncRecorder::settle_flag( $row['translation_id'], $row['language_id'], $row['source_id'], $base, true, $row['base_quality'], $status ) ) {
			return false;
		}

		$repo->cas_state( $cas[0], $row['translation_id'], $done->seen, [ 'complete' => 1 ] );

		return true;
	}
}
