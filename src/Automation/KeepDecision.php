<?php
/**
 * The Keep decision on a held post update.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Automation;

use PerfLocale\Database\CasOwner;
use PerfLocale\Database\CasResult;
use PerfLocale\Database\CasSeen;
use PerfLocale\Database\CasTable;
use PerfLocale\Database\Repository\PendingChangeRepository as Repo;
use PerfLocale\Database\RowCas;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Enum\TranslationStatus;
use PerfLocale\Resync\OwnershipProof;
use PerfLocale\Resync\Store;
use PerfLocale\Resync\SyncRecorder;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep: the translation as it is now becomes the pair's in-sync record (state confirmed on the current source, Outdated
 * flag settled, the held row closed as an applied row with reason `kept`, so HumanEdit reads it as the last automatic
 * write). Nothing is written to the translation. Loaded only by a Keep.
 *
 * @phpstan-import-type ChangeRow from Repo
 * @phpstan-import-type LiveRead from PostTarget
 */
final class KeepDecision {

	/** The reason of a kept row. */
	public const REASON = 'kept';

	/** Most held updates one bulk call decides. */
	public const BATCH = 100;

	/** The state columns a Keep's intent records (`before`, `after`) and its put-back restores and guards. */
	private const IMAGE = [ 'source_id', 'language_id', 'base_id', 'prev_base_id', 'source_hash', 'fields_hash', 'translation_hash', 'translation_fields_hash', 'how', 'base_quality', 'complete', 'fields_owned', 'fields_unknown', 'block_map', 'synced_at' ];

	/** Rows a bulk read walks per update it returns, at most (holds the user may not review cost reads, not results). */
	private const SCAN = 10;

	/**
	 * Keep under the target lock ({@see ChangeService::decide()} holds it).
	 *
	 * @param Repo                      $repo Repository.
	 * @param array<string, int|string> $row  Fresh row.
	 * @phpstan-param ChangeRow $row
	 * @param int                       $ttl  The TTL the target lock was taken with.
	 * @param bool                      $reviewed A one-by-one Keep after review.
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function locked( Repo $repo, array $row, int $ttl, bool $reviewed = false ): array {
		$id             = $row['id'];
		$translation_id = $row['object_id'];
		$source_id      = $row['source_id'];
		$language_id    = $row['language_id'];

		// decide() read the row under the lock: one this user kept is this Keep (a second press, a rerun).
		if ( self::kept_by( $row ) ) {
			$code = self::finish_own( $row, $translation_id, $ttl );

			return ChangeService::outcome( $code ?? self::flag_outcome( $translation_id, $language_id ) );
		}

		if ( Repo::STATUS_PENDING !== $row['status'] ) {
			return ChangeService::outcome( 'not_pending' );
		}

		if ( 'post' !== $row['object_type'] ) {
			return ChangeService::outcome( 'unsupported' );
		}

		// An Apply of this row that died after its write is recorded first: Keep never closes a written row.
		if ( in_array( SyncRecorder::reconcile_locked( $translation_id, $ttl ), [ 'failed', 'busy' ], true ) ) {
			return ChangeService::outcome( 'busy' );
		}

		$fresh = $repo->find( $id );

		if ( null === $fresh || Repo::STATUS_PENDING !== $fresh['status'] ) {
			return ChangeService::outcome( 'not_pending' );
		}

		$refused = ChangeService::decision_refusal( $fresh, 'keep' );

		if ( '' !== $refused ) {
			return ChangeService::outcome( $refused );
		}

		// A guarded row leaves out source changes: kept one by one after review; an unreadable guard refuses.
		if ( ! $reviewed && 0 !== OwnershipProof::guard( $fresh['payload'], $fresh['summary'] ) ) {
			return ChangeService::outcome( 'unplaced' );
		}

		$summary    = Repo::decode( $fresh['summary'] );
		$keys       = Scalar::strings( $summary['fields'] ?? [] );
		$was_source = Scalar::str( $summary['source_hash'] ?? '' );
		$was_fields = Scalar::str( $summary['fields_hash'] ?? '' );

		// No recorded source state proves nothing: Keep needs both to tell the source is unchanged.
		if ( '' === $was_source || '' === $was_fields ) {
			return ChangeService::outcome( 'unsupported' );
		}

		$source = PostTarget::read_checked( $source_id, $keys );
		$read   = PostTarget::read_checked( $translation_id, $keys );
		$link   = \PerfLocale\Plugin::get_instance()->group_repo()->find_translation_link_uncached( $translation_id, ObjectType::Post, $language_id );

		if ( false === $source || false === $read || false === $link ) {
			return ChangeService::outcome( 'busy' );
		}

		$gone  = self::pair_gone( $source, $read, $link, $translation_id, $source_id, $language_id );
		$owner = CasOwner::target( ChangeService::lock_name( 'post', $translation_id, $language_id ), $ttl );

		if ( null === $gone ) {
			return ChangeService::outcome( 'busy' );
		}

		if ( $gone || null === $source || null === $read ) {
			return ChangeService::outcome( self::close( $repo, $owner, $id, 'target_gone' ) ?? 'target_gone' );
		}

		if ( ! self::source_is( $source, $keys, $was_source, $was_fields ) ) {
			return ChangeService::outcome( self::close( $repo, $owner, $id, 'source_changed' ) ?? 'keep_changed' );
		}

		$translation = $read['post'];

		if ( '' === $translation->post_content ) {
			return ChangeService::outcome( 'keep_empty' );
		}

		// The person marks the state keeps, from the row every later write is guarded by; a failed read refuses.
		$seen = ( new ResyncRepository() )->observe_state( $translation_id );

		if ( false === $seen || ( null !== $seen && '' !== $seen->value( 'intent' ) ) ) {
			return ChangeService::outcome( 'busy' );
		}

		$state = null === $seen ? null : $seen->row;
		$marks = self::marks( $state, $fresh['payload'] );
		$lock  = ChangeService::lock_name( 'post', $translation_id, $language_id );
		$plan  = SyncRecorder::confirm_plan( $translation, $source['post'], $language_id, $marks, OwnershipProof::keep_donor( $fresh['payload'] ) );

		if ( SyncRecorder::READ_FAILED === $plan ) {
			return ChangeService::outcome( 'busy' );
		}

		if ( ! is_array( $plan ) ) {
			return ChangeService::outcome( 'keep_failed' );
		}

		$src    = $source['post'];
		$intent = [
			'kind'   => 'keep',
			'id'     => wp_generate_uuid4(),
			'row_id' => $id,
			'before' => null === $state ? 'none' : self::image( $state ),
			'after'  => $plan,
			'flag'   => [
				'new'        => 'publish' === $read['status'] ? TranslationStatus::Published->value : TranslationStatus::Empty->value,
				'source_id'  => $source_id,
				'was_source' => $was_source,
				'legacy'     => StateHash::legacy_post( $src->post_title, $src->post_content, $src->post_excerpt ),
			],
		];

		// Every write below renews the lock and is guarded by the row as this Keep last saw it; the intent first.
		$begun = self::begin( $owner, $seen, $translation_id, $source_id, $language_id, $intent );

		// Nothing written yet: nothing to put back.
		if ( null === $begun || ! $begun->done() || null === $begun->seen ) {
			return ChangeService::outcome( null !== $begun && self::refused( $begun ) ? 'keep_failed' : 'busy' );
		}

		$seen = $begun->seen;

		$confirmed = SyncRecorder::confirm_planned_cas( $owner, $seen, $translation_id, $source_id, $language_id, $plan );

		if ( ! $confirmed->done() || null === $confirmed->seen ) {
			return self::refuse( $lock, $ttl, $translation_id, $intent, $seen, self::refused( $confirmed ) ? 'keep_failed' : 'busy' );
		}

		$seen = $confirmed->seen;

		// Checked again after the last read: a source saved during confirm() puts the state back.
		$again = PostTarget::read_checked( $source_id, $keys );

		if ( false === $again ) {
			return self::refuse( $lock, $ttl, $translation_id, $intent, $seen, 'busy' );
		}

		if ( null === $again || ! self::source_is( $again, $keys, $was_source, $was_fields ) ) {
			if ( ! self::put_back( $lock, $ttl, $translation_id, $intent, $seen ) ) {
				return ChangeService::outcome( 'busy' );
			}

			return ChangeService::outcome( self::close( $repo, $owner, $id, 'source_changed' ) ?? 'keep_changed' );
		}

		$now = $repo->observe_change( $id );

		if ( false === $now || null === $now || Repo::STATUS_PENDING !== $now->value( 'status' ) ) {
			return self::refuse( $lock, $ttl, $translation_id, $intent, $seen, $now instanceof CasSeen ? 'not_pending' : 'busy' );
		}

		// Previous is the translation as it is: an Undo where Keep is unknown (a downgrade) writes back the same text.
		$moved = $repo->cas_transition(
			$owner,
			$now,
			Repo::STATUS_PENDING,
			Repo::STATUS_APPLIED,
			[
				'payload'         => '',
				'previous'        => PostTarget::previous_with_meta( $translation, $keys ),
				'result_hash'     => $read['hash'],
				'result_status'   => $read['status'],
				'result_modified' => $read['modified'],
				'reason'          => self::REASON,
				'decided_by'      => get_current_user_id(),
				'summary'         => [
					'kept'               => 1,
					'fields'             => $keys,
					'source_hash'        => $was_source,
					'fields_hash'        => $was_fields,
					'result_fields_hash' => $read['digest'],
					'keep_intent'        => $intent['id'],
				],
			]
		);

		// Not known to have landed: the intent stays, reconcile_intent() decides from the row.
		if ( CasResult::UNKNOWN === $moved->status ) {
			return ChangeService::outcome( 'busy' );
		}

		// A read-back row carrying this Keep's id is its landed move (another writer may have changed it since): never put back.
		if ( ! $moved->done() && ! self::moved_by( $moved->seen, $intent['id'] ) ) {
			return self::refuse( $lock, $ttl, $translation_id, $intent, $seen, CasResult::CHANGED === $moved->status ? 'conflict' : ( self::refused( $moved ) ? 'keep_failed' : 'busy' ) );
		}

		ChangeService::mark_badge_dirty();

		// After the CAS, so a stop here is finished by reconcile_intent() (the flag write is conditional, so it may repeat).
		if ( ! self::settle_flag( $owner, $translation_id, $language_id, $intent['flag'] ) || ! ( new ResyncRepository() )->cas_clear( $owner, $seen )->done() ) {
			return ChangeService::outcome( 'busy' );
		}

		return ChangeService::outcome( self::flag_outcome( $translation_id, $language_id ) );
	}

	/**
	 * Keep the held `human_edit` updates in scope, as the current user; other holds stay for review one by one.
	 *
	 * @since 1.0.8.1
	 *
	 * @param array<int, int> $source_ids   Sources ([] = every source).
	 * @phpstan-param list<int> $source_ids
	 * @param array<int, int> $language_ids Languages ([] = every language).
	 * @phpstan-param list<int> $language_ids
	 * @param int             $limit        Most decisions in this call.
	 * @param string          $next         The `next` of the previous call with the same scope, unchanged ('' = start).
	 * @return array{kept: int, outdated: int, refused: array<string, int>, other: bool, next: string}|'invalid_cursor'|null
	 *         Null when a read failed; KeepCursor::INVALID when `$next` does not open. `other`: other holds wait in scope;
	 *         `next`: an opaque token to continue with, '' when nothing is left.
	 */
	public static function held( array $source_ids, array $language_ids, int $limit = self::BATCH, string $next = '' ): array|string|null {
		$limit = max( 1, $limit );
		$scope = KeepCursor::scope( $source_ids, $language_ids );
		$after = '' === $next ? 0 : KeepCursor::open( $next, $scope );

		if ( null === $after ) {
			return KeepCursor::INVALID;
		}

		// Ticked sources the user may not edit are dropped before any read, so nothing about their holds shows.
		if ( [] !== $source_ids ) {
			$source_ids = array_values( array_filter( $source_ids, static fn ( int $source ): bool => \PerfLocale\Helper::user_can_edit_object( $source ) ) );

			if ( [] === $source_ids ) {
				return [
					'kept'     => 0,
					'outdated' => 0,
					'refused'  => [],
					'other'    => false,
					'next'     => '',
				];
			}
		}

		$rows  = self::visible_holds( $source_ids, $language_ids, $limit, $after, 'human_edit' );
		$other = self::visible_holds( $source_ids, $language_ids, 1, 0, '!human_edit' );

		if ( null === $rows || null === $other ) {
			return null;
		}

		// Sealed before any decision: a token that cannot be made stops the call before it keeps anything.
		$token = $rows['next'] > 0 ? KeepCursor::seal( $rows['next'], $scope ) : '';

		if ( null === $token ) {
			return null;
		}

		$out     = self::keep_ids( $rows['ids'] );
		$guarded = $out['refused']['unplaced'] ?? 0;
		unset( $out['refused']['unplaced'] );

		// Guarded holds wait for review one by one, as other holds do.
		return $out + [
			'other' => [] !== $other['ids'] || $guarded > 0,
			'next'  => $token,
		];
	}

	/**
	 * Up to `$limit` holds the current user may review (ChangeService::reviewable()), reading at most SCAN x limit rows.
	 *
	 * @param list<int> $source_ids   Sources ([] = every source).
	 * @param list<int> $language_ids Languages ([] = every language).
	 * @param int       $limit        Most ids.
	 * @param int       $after        Only ids above this one.
	 * @param string    $reason       PendingChangeReads::post_holds()'s reason filter.
	 * @return array{ids: list<int>, next: int}|null `next`: the id to continue after (0: none left); null when a read failed.
	 */
	private static function visible_holds( array $source_ids, array $language_ids, int $limit, int $after, string $reason ): ?array {
		$ids  = [];
		$read = 0;

		do {
			$rows = \PerfLocale\Database\Repository\PendingChangeReads::post_holds( $source_ids, $language_ids, $limit + 1, $after, $reason );

			if ( null === $rows ) {
				return null;
			}

			foreach ( $rows as $held ) {
				if ( count( $ids ) === $limit || self::SCAN * $limit === $read ) {
					return [
						'ids'  => $ids,
						'next' => $after,
					];
				}

				++$read;
				$after = $held['id'];

				if ( ChangeService::reviewable( $held ) ) {
					$ids[] = $held['id'];
				}
			}
		} while ( count( $rows ) > $limit );

		return [
			'ids'  => $ids,
			'next' => 0,
		];
	}

	/**
	 * Keep each change as the current user, a batch at a time.
	 *
	 * @since 1.0.8.1
	 *
	 * @param array<int, int> $ids Change ids.
	 * @phpstan-param list<int> $ids
	 * @return array{kept: int, outdated: int, refused: array<string, int>} Refusals counted by outcome code.
	 */
	public static function keep_ids( array $ids ): array {
		$out = [
			'kept'     => 0,
			'outdated' => 0,
			'refused'  => [],
		];

		foreach ( array_chunk( $ids, self::BATCH ) as $page ) {
			foreach ( $page as $id ) {
				$code = ChangeService::decide( $id, 'keep' )['code'];

				if ( 'kept' === $code || 'kept_outdated' === $code ) {
					++$out['kept'];
					$out['outdated'] += 'kept_outdated' === $code ? 1 : 0;
				} else {
					$out['refused'][ $code ] = ( $out['refused'][ $code ] ?? 0 ) + 1;
				}
			}

			ChangeService::end_batch();
		}

		return $out;
	}

	/**
	 * Whether the pair is gone (null when a read failed): the translation, its link, language and source group.
	 *
	 * @param array<string, mixed>|null      $source         The source's read.
	 * @param array<string, mixed>|null      $read           The translation's read.
	 * @param array<string, int|string>|null $link           The translation's link in its language.
	 * @param int                            $translation_id Translation id.
	 * @param int                            $source_id      Source id.
	 * @param int                            $language_id    Language id.
	 * @return bool|null
	 */
	private static function pair_gone( ?array $source, ?array $read, ?array $link, int $translation_id, int $source_id, int $language_id ): ?bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( null === $source || null === $read || 'trash' === ( $read['status'] ?? '' ) || null === $link
			|| Scalar::int( $link['object_id'] ?? 0 ) !== $translation_id
		) {
			return true;
		}

		// find() answers null for a failed read too: a missing language is proven by a verified read before close().
		if ( null === $plugin->lang_repo()->find( $language_id ) ) {
			$rows = self::language_rows( $language_id );

			if ( null === $rows ) {
				return null;
			}

			if ( [] === $rows ) {
				return true;
			}
		}

		// A relink or a new default language makes the update another group's.
		$default_id = Scalar::int( Scalar::prop( $plugin->lang_repo()->get_default(), 'id' ) );
		$source_now = $default_id > 0 ? $plugin->group_repo()->find_translation_link_uncached( $translation_id, ObjectType::Post, $default_id ) : false;

		if ( false === $source_now ) {
			return null;
		}

		return null === $source_now || $source_now['object_id'] !== $source_id;
	}

	/**
	 * The language row's id read past every cache; null when not read.
	 *
	 * @param int $language_id Language id.
	 * @return list<array<string, mixed>>|null
	 */
	private static function language_rows( int $language_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		return \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', \PerfLocale\Database\Schema::table( 'languages' ), $language_id ) );
	}

	/**
	 * Whether the source still holds the text and field values the update was computed from.
	 *
	 * @param array<string, mixed> $source     The source's read.
	 * @phpstan-param LiveRead $source
	 * @param array<int, string>   $keys       The update's keys.
	 * @phpstan-param list<string> $keys
	 * @param string               $was_source Its source hash.
	 * @param string               $was_fields Its source field digest.
	 * @return bool
	 */
	private static function source_is( array $source, array $keys, string $was_source, string $was_fields ): bool {
		$post = $source['post'];

		return Store::content_hash( $post->post_title, $post->post_content, $post->post_excerpt ) === $was_source
			&& Store::digest_for_keys( $keys, $source['fields'] ) === $was_fields;
	}

	/**
	 * Store a Keep's intent on the state row it observed without one (a new row: synced_at = intent_at, its proof).
	 *
	 * @param CasOwner             $owner          The target lock.
	 * @param CasSeen|null         $seen           The row as observed; null when absent.
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param array<string, mixed> $intent         The intent.
	 * @return CasResult|null The write's answer; null when the intent cannot be encoded.
	 */
	private static function begin( CasOwner $owner, ?CasSeen $seen, int $translation_id, int $source_id, int $language_id, array $intent ): ?CasResult {
		$json = SyncRecorder::encode_intent( $intent );
		$at   = ResyncRepository::now();

		if ( ! is_string( $json ) ) {
			return null;
		}

		$values = [
			'intent'    => $json,
			'intent_at' => $at,
		];

		if ( null === $seen ) {
			$values += [
				'source_id'   => $source_id,
				'language_id' => $language_id,
				'synced_at'   => $at,
			];
		}

		return ( new ResyncRepository() )->cas_state( $owner, $translation_id, $seen, $values );
	}

	/**
	 * Whether a guarded write was refused for good (the database or the call): a failure, never a retry.
	 *
	 * @param CasResult $res The write's answer.
	 * @return bool
	 */
	private static function refused( CasResult $res ): bool {
		return in_array( $res->status, [ CasResult::REFUSED, CasResult::FAILED ], true );
	}

	/**
	 * Whether a review row read back is the one this Keep moved: applied by Keep with this intent's id (its own UUID).
	 *
	 * @param CasSeen|null $row The row as read.
	 * @param string       $id  The intent id.
	 * @return bool
	 */
	private static function moved_by( ?CasSeen $row, string $id ): bool {
		return null !== $row && ResyncRepository::id_ok( $id ) && Repo::STATUS_APPLIED === $row->value( 'status' ) && self::REASON === $row->value( 'reason' )
			&& $id === Scalar::str( Repo::decode( Scalar::str( $row->value( 'summary' ) ) )['keep_intent'] ?? '' );
	}

	/**
	 * A second press finishes this Keep's own left intent (a failed last clear), never another operation's.
	 *
	 * @param array<string, int|string> $row            The kept row.
	 * @phpstan-param ChangeRow $row
	 * @param int                       $translation_id Translation id.
	 * @param int                       $ttl            The TTL the target lock was taken with.
	 * @return string|null `busy`; null: answer the kept outcome.
	 */
	private static function finish_own( array $row, int $translation_id, int $ttl ): ?string {
		// A read inside a transaction may be its snapshot (as reconcile_pass()).
		if ( ResyncRepository::in_writes() ) {
			return 'busy';
		}

		// Unreadable evidence never answers success (rule 23): its bytes stay for recovery.
		$summary = Repo::decode_strict( $row['summary'] );
		$mine    = Scalar::str( $summary['keep_intent'] ?? '' );

		if ( null === $summary || ( '' !== $mine && ! ResyncRepository::id_ok( $mine ) ) ) {
			return 'busy';
		}

		if ( '' === $mine ) {
			return null;
		}

		$read = ( new ResyncRepository() )->state_read( $translation_id );

		if ( false === $read ) {
			return 'busy';
		}

		if ( null === $read || '' === $read[0]['intent'] ) {
			return null;
		}

		if ( null === ResyncRepository::usable( $read[0]['intent'] ) ) {
			return 'busy';
		}

		$intent = Repo::decode( $read[0]['intent'] );

		if ( 'keep' !== Scalar::str( $intent['kind'] ?? '' ) || $mine !== Scalar::str( $intent['id'] ?? '' ) ) {
			return null;
		}

		// This Keep's id naming another review row is no proof of this decision.
		if ( Scalar::int( $intent['row_id'] ?? 0 ) !== $row['id'] ) {
			return 'busy';
		}

		return in_array( self::reconcile_intent( $translation_id, $read[0]['language_id'], $intent, $ttl ), [ 'failed', 'busy' ], true ) ? 'busy' : null;
	}

	/**
	 * A refused Keep: its state put back, then `$code` (`busy` when not put back).
	 *
	 * @param string               $lock           Lock name.
	 * @param int                  $ttl            The TTL the target lock was taken with.
	 * @param int                  $translation_id Translation id.
	 * @param array<string, mixed> $intent         The Keep's intent.
	 * @param CasSeen              $seen           The row as this Keep's last write left it.
	 * @param string               $code           The outcome when put back.
	 * @return array{ok: bool, code: string, message: string}
	 */
	private static function refuse( string $lock, int $ttl, int $translation_id, array $intent, CasSeen $seen, string $code ): array {
		return ChangeService::outcome( self::put_back( $lock, $ttl, $translation_id, $intent, $seen ) ? $code : 'busy' );
	}

	/**
	 * Put a Keep's state back over the row as its last write left it (lock renewed, or regained when free); otherwise
	 * the intent stays for the next owner's reconcile_intent().
	 *
	 * @param string               $lock           Lock name.
	 * @param int                  $ttl            The TTL the target lock was taken with.
	 * @param int                  $translation_id Translation id.
	 * @param array<string, mixed> $intent         The Keep's intent.
	 * @param CasSeen              $seen           The row as this Keep's last write left it.
	 * @return bool Whether it was put back.
	 */
	private static function put_back( string $lock, int $ttl, int $translation_id, array $intent, CasSeen $seen ): bool {
		$status = self::write_back( CasOwner::target( $lock, $ttl, true ), $translation_id, $intent, $seen );

		if ( CasResult::DONE !== $status ) {
			ChangeService::log( sprintf( 'the state of translation %d was not put back after a refused Keep (%s); its intent stands for the next owner.', $translation_id, $status ) );
		}

		return CasResult::DONE === $status;
	}

	/**
	 * The put-back: one statement, guarded by every column it restores at the bytes this Keep left (`before` none: the
	 * row is deleted, every column guarded).
	 *
	 * @param CasOwner     $owner          The target lock (put-back: may regain).
	 * @param int          $translation_id Translation id.
	 * @param array<mixed> $intent         The Keep's intent.
	 * @param CasSeen      $seen           The row as this Keep left it.
	 * @return string A CasResult status.
	 */
	private static function write_back( CasOwner $owner, int $translation_id, array $intent, CasSeen $seen ): string {
		$repo = new ResyncRepository();

		if ( ! is_array( $intent['before'] ?? null ) ) {
			return $repo->cas_delete( $owner, $seen )->status;
		}

		$before = array_intersect_key( self::columns( $intent['before'] ), array_flip( self::IMAGE ) );

		return $repo->cas_state(
			$owner,
			$translation_id,
			$seen,
			$before + [
				'intent'    => '',
				'intent_at' => null,
			]
		)->status;
	}

	/**
	 * The column entries of a decoded intent part (string keys only).
	 *
	 * @param array<mixed> $part `before` or `after`.
	 * @return array<string, mixed>
	 */
	private static function columns( array $part ): array {
		$out = [];

		foreach ( $part as $column => $value ) {
			if ( is_string( $column ) ) {
				$out[ $column ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The image columns of a state row.
	 *
	 * @param array<mixed> $row State row.
	 * @return array<string, mixed>
	 */
	private static function image( array $row ): array {
		return array_intersect_key( self::columns( $row ), array_flip( self::IMAGE ) );
	}

	/**
	 * Whether the observed row holds `$image` on every image column: the server's fingerprints against the bytes of
	 * an ASCII value (any other value proves nothing).
	 *
	 * @param CasSeen      $seen  The row as observed.
	 * @param array<mixed> $image Value per image column.
	 * @return bool
	 */
	private static function holds( CasSeen $seen, array $image ): bool {
		$spec = CasTable::state()->columns;

		foreach ( self::IMAGE as $column ) {
			$value = $image[ $column ] ?? null;
			$text  = is_int( $value ) ? (string) $value : ( is_string( $value ) ? $value : null );

			if ( null === $text || 1 !== preg_match( '/^[\x20-\x7E]*$/D', $text ) ) {
				return false;
			}

			if ( CasTable::INT === $spec[ $column ][0] ) {
				$fp = \PerfLocale\Helper::is_ascii_digits( $text ) ? [ 'int', (int) $text ] : null;
			} else {
				$fp = strlen( $text ) > RowCas::HEX_MAX ? [ 'md5', strlen( $text ), md5( $text ) ] : [ 'hex', strtoupper( bin2hex( $text ) ) ];
			}

			if ( null === $fp || $fp !== ( $seen->fp[ $column ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Close the held row (superseded with `$reason`) while it is still pending.
	 *
	 * @param Repo     $repo   Repository.
	 * @param CasOwner $owner  The target lock.
	 * @param int      $id     Change id.
	 * @param string   $reason Why.
	 * @return string|null Null when closed; else the outcome code.
	 */
	private static function close( Repo $repo, CasOwner $owner, int $id, string $reason ): ?string {
		$seen = $repo->observe_change( $id );

		if ( ! $seen instanceof CasSeen ) {
			return null === $seen ? 'not_pending' : 'busy';
		}

		$closed = $repo->cas_close( $owner, $seen, $reason );

		if ( ! $closed->done() ) {
			return CasResult::CHANGED === $closed->status ? 'not_pending' : ( self::refused( $closed ) ? 'keep_failed' : 'busy' );
		}

		ChangeService::mark_badge_dirty();

		return null;
	}

	/**
	 * Settle a Keep's open intent (SyncRecorder::reconcile_locked(), under the target lock): a row this Keep moved is
	 * finished (flag, intent cleared); else the row is put back while it still holds this Keep's write.
	 *
	 * @param int          $translation_id Translation id.
	 * @param int          $language_id    Language id.
	 * @param array<mixed> $intent         The stored intent (kind keep).
	 * @param int          $ttl            The caller's lock TTL; 0: the default target TTL.
	 * @return string finished | put_back | moved (another writer's state stands) | invalid | busy | failed
	 */
	public static function reconcile_intent( int $translation_id, int $language_id, array $intent, int $ttl ): string {
		$id    = Scalar::str( $intent['id'] ?? '' );
		$lock  = ChangeService::lock_name( 'post', $translation_id, $language_id );
		$ttl   = $ttl > 0 ? $ttl : ChangeService::target_lock_ttl();
		$owner = CasOwner::target( $lock, $ttl );
		$seen  = ( new ResyncRepository() )->observe_state( $translation_id );

		if ( false === $seen ) {
			return 'failed';
		}

		// This Keep's intent is no longer on the row: nothing of it is left to finish or put back.
		if ( null === $seen || '' === $id || $id !== Scalar::str( Repo::decode( Scalar::str( $seen->value( 'intent' ) ) )['id'] ?? '' ) ) {
			return 'put_back';
		}

		$after  = is_array( $intent['after'] ?? null ) ? self::columns( $intent['after'] ) : [];
		$before = $intent['before'] ?? null;

		if ( Scalar::int( $intent['row_id'] ?? 0 ) <= 0 || [] !== array_diff( self::IMAGE, array_keys( $after ) ) || ! is_array( $intent['flag'] ?? null ) || ( 'none' !== $before && ! is_array( $before ) ) ) {
			return ( new ResyncRepository() )->cas_clear( $owner, $seen )->done() ? 'invalid' : 'busy';
		}

		// A verified read (rule 23): a failed one may hide this Keep's landed move, so it never leads to a put-back.
		$row = ( new Repo() )->observe_change( Scalar::int( $intent['row_id'] ), [ 'status', 'reason', 'summary' ] );

		if ( false === $row ) {
			return 'failed';
		}

		if ( self::moved_by( $row, $id ) ) {
			if ( ! self::settle_flag( $owner, $translation_id, $language_id, $intent['flag'] ) ) {
				return 'busy';
			}

			return ( new ResyncRepository() )->cas_clear( $owner, $seen )->done() ? 'finished' : 'busy';
		}

		// Confirm's write, the row begin() made, or the prior state with this intent: put back. Anything else moved.
		$begun = array_merge(
			array_fill_keys( self::IMAGE, '' ),
			array_fill_keys( [ 'base_id', 'prev_base_id', 'complete' ], 0 ),
			[
				'source_id'   => $after['source_id'],
				'language_id' => $after['language_id'],
				'synced_at'   => $seen->value( 'intent_at' ),
			]
		);

		// Another writer moved the row (Q-WP1-1 (ii)): its state stands; this intent is cleared by its observed bytes, with
		// the put-back's owner (it replaces the put-back).
		if ( ! self::holds( $seen, $after ) && ! ( is_array( $before ) ? self::holds( $seen, self::image( $before ) ) : self::holds( $seen, $begun ) ) ) {
			if ( ! ( new ResyncRepository() )->cas_clear( CasOwner::target( $lock, $ttl, true ), $seen )->done() ) {
				return 'busy';
			}

			ChangeService::log( sprintf( 'the state of translation %d changed while a Keep intent stood; the newer state stands and the intent was cleared.', $translation_id ) );

			return 'moved';
		}

		return match ( self::write_back( CasOwner::target( $lock, $ttl, true ), $translation_id, $intent, $seen ) ) {
			CasResult::DONE                         => 'put_back',
			CasResult::NOT_OWNER, CasResult::CHANGED => 'busy',
			default                                  => 'failed',
		};
	}

	/**
	 * The marks Keep adds before the lock ({@see OwnershipProof::keep_marks()}); the proof of the kept text under the
	 * lock decides, these only add.
	 *
	 * @param array<string, mixed>|null $state   The state row; null for none.
	 * @param string                    $payload The held row's payload.
	 * @return list<list<string>>
	 */
	public static function marks( ?array $state, string $payload ): array {
		return OwnershipProof::keep_marks( $state, $payload );
	}

	/**
	 * Clear the Outdated flag a Keep settles, only while the source is still the kept one (conditional, may repeat);
	 * the lock renewed right before the write.
	 *
	 * @param CasOwner     $owner          The target lock.
	 * @param int          $translation_id Translation id.
	 * @param int          $language_id    Language id.
	 * @param array<mixed> $flag           The intent's `flag`.
	 * @return bool False when this request no longer owns the lock (nothing written).
	 */
	private static function settle_flag( CasOwner $owner, int $translation_id, int $language_id, array $flag ): bool {
		if ( SyncRecorder::stale_mark_keeps_flag( $translation_id, $language_id ) ) {
			return true;
		}

		if ( ! $owner->renew() ) {
			return false;
		}

		( new \PerfLocale\Database\Repository\TranslationGroupWrites( \PerfLocale\Plugin::get_instance()->cache() ) )->clear_needs_update_if_source(
			$translation_id,
			$language_id,
			Scalar::str( $flag['new'] ?? '' ),
			Scalar::int( $flag['source_id'] ?? 0 ),
			Scalar::str( $flag['was_source'] ?? '' ),
			Scalar::str( $flag['legacy'] ?? '' )
		);

		return true;
	}

	/**
	 * Whether a row as read is already this user's Keep.
	 *
	 * @param array<string, int|string> $row Change row.
	 * @return bool
	 */
	private static function kept_by( array $row ): bool {
		return Repo::STATUS_APPLIED === $row['status'] && self::REASON === $row['reason'] && get_current_user_id() === $row['decided_by'];
	}

	/**
	 * `kept`, or `kept_outdated` while the link is still (or unreadably) Outdated.
	 *
	 * @param int $translation_id Translation id.
	 * @param int $language_id    Language id.
	 * @return string
	 */
	private static function flag_outcome( int $translation_id, int $language_id ): string {
		$link = \PerfLocale\Plugin::get_instance()->group_repo()->get_link_state( $translation_id, $language_id );

		return null !== $link && TranslationStatus::NeedsUpdate->value !== $link['status'] ? 'kept' : 'kept_outdated';
	}
}
