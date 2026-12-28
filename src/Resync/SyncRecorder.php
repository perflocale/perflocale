<?php
/**
 * Content ReSync: the segment memory's capture points, bootstrap, validity,
 * re-base, write-ahead intents and housekeeping.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Automation\ChangeService;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Database\CasOwner;
use PerfLocale\Database\CasResult;
use PerfLocale\Database\CasSeen;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Translation\ContentChangeDetector;
use PerfLocale\Translation\ContentSync;
use PerfLocale\Translation\SyncMeta;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records per translation the source state it was last synced to (its base) and its own state after that sync,
 * and keeps a write-ahead intent while a resync write is in flight so a crash never leaves a half-written change.
 * Nothing here runs on a save request.
 *
 * @phpstan-import-type BaseRow from ResyncRepository
 * @phpstan-import-type StateRow from ResyncRepository
 * @phpstan-import-type LiveRead from PostTarget
 * @phpstan-type Document array{title: string, content: string, excerpt: string, keys: list<string>, values: array<string, string|null>}
 * @phpstan-type Live array{post_hash: string, fields_digest: string, fields?: array<string, string|null>, status?: string, missed_schedule?: bool}
 * @phpstan-type BaseDraft array{source_id: int, source_hash: string, fields_hash: string, origin: string, revision_id: int, title: string, content: string, excerpt: string, fields: string}
 * @phpstan-type Capture array{blog: int, translation_id: int, source_id: int, language_id: int, base_id: int, row: BaseDraft, created: bool, written?: Written|null, values: array<string, mixed>}
 * @phpstan-type Written array{post_title: string, post_content: string, post_excerpt: string, post_modified_gmt: string}
 */
final class SyncRecorder {

	/** How a state row was recorded. */
	public const HOW_APPLIED   = 'applied';
	public const HOW_CAPTURED  = 'captured';
	public const HOW_FILLED    = 'filled';
	public const HOW_CONFIRMED = 'confirmed';
	public const HOW_UNCHANGED = 'unchanged';
	public const HOW_BOOTSTRAP = 'bootstrap';

	/** confirm() / start_from_now(): the state or history read failed, nothing recorded (callers answer busy). */
	public const READ_FAILED = -1;

	/** A draft's post_date_gmt until it is first saved. */
	private const NO_DATE = '0000-00-00 00:00:00';

	/** A state value (never a column): seal the map with the writer seal ({@see OwnershipProof::seal()}). */
	public const WRITER = 'writer';

	/** fields_owned's provenance key (WordPress stores no empty meta key): each hash is of a value PerfLocale wrote. */
	public const OWNED_MARK = '';

	/** In place of the hash of an older map that the field's value no longer had: a person's value, equal to no sha256. */
	private const OWNED_PERSON = 'person';

	/** OWNED_MARK's value; a map without it is an older version's, which also recorded values it only read. */
	public const OWNED_VERSION = '2';

	/** Base quality. */
	public const QUALITY_EXACT    = 'exact';
	public const QUALITY_CONFIRM  = 'confirm';
	public const QUALITY_REVISION = 'revision';

	/** A person's "Start from now": the source as it was then; changes made before it are not in the translation. */
	public const QUALITY_START = 'start';

	/** Base origin. */
	public const ORIGIN_LIVE     = 'live';
	public const ORIGIN_REVISION = 'revision';

	/** capture_base(): the source's meta could not be read, so no base was found or written. */
	public const SOURCE_UNREAD = -2;

	/** An intent older than this is reconciled by housekeeping. */
	public const INTENT_STALE_SECONDS = 600;

	/** Days after which run options of jobs that no longer run are swept. */
	private const RUN_OPTION_DAYS = 7;

	/** Unfinished base-retention pass over pending post payloads: last id and bases read (per blog, not autoloaded). */
	public const PENDING_PASS_OPTION = 'perflocale_resync_pending_pass';

	/** Resume point of stale-intent repairs, as `{intent time}|{state row id}` (per blog, not autoloaded). */
	public const STALE_AFTER_OPTION = 'perflocale_resync_stale_after';

	/** Seconds of a housekeeping run the stale-intent repairs may use, so the later steps always get the rest. */
	private const REPAIR_SECONDS = 1.0;

	/** Seconds of clock difference between web nodes the base retention cutoff allows for. */
	private const SKEW_ALLOWANCE = 3600;

	/** Housekeeping cursors at the start of a cycle: see housekeep(). */
	public const IDLE_CURSORS = [
		'stage'     => '',
		'states'    => 0,
		'sources'   => 0,
		'retention' => null,
	];

	/**
	 * The intent kinds the reconciler knows.
	 *
	 * @var string[]
	 */
	private const INTENT_KINDS = [ 'apply', 'approve', 'undo' ];

	/**
	 * Machine-translation start time, keyed by blog then source id.
	 *
	 * @var array<int, array<int, int>>
	 */
	private static array $started = [];

	/**
	 * Translations an engine fill recorded in this request (blog, translation id); the area-1 capture skips them.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $filled = [];

	/**
	 * Custom-field keys a started machine translation resolved, keyed by blog then source id; reused by its capture.
	 *
	 * @var array<int, array<int, array{int, list<string>}>>
	 */
	private static array $mt_keys = [];

	/**
	 * The sha256 of each custom-field value a started machine translation wrote, keyed by blog then source id.
	 *
	 * @var array<int, array<int, array{int, array<string, string>}>>
	 */
	private static array $mt_values = [];

	/** Most area-1 captures an open batch holds before it writes them. */
	private const BATCH_MAX = 25;

	/** Longest wait, in seconds, of the oldest capture in an open batch. */
	private const BATCH_SECONDS = 5.0;

	/**
	 * Open capture batches (batches nest).
	 *
	 * @var int
	 */
	private static int $batch_depth = 0;

	/**
	 * Captures an open batch holds, all of one blog, in capture order.
	 *
	 * @var list<Capture>
	 */
	private static array $batch = [];

	/**
	 * When the oldest capture in the batch was taken (microtime).
	 *
	 * @var float
	 */
	private static float $batch_since = 0.0;

	/**
	 * Whether the batch-writing shutdown function is registered.
	 *
	 * @var bool
	 */
	private static bool $batch_shutdown = false;

	// ------------------------------------------------------------------
	// Pure rules.
	// ------------------------------------------------------------------

	/**
	 * The newest revision at or before `$t_ref`; the higher id wins an equal time.
	 *
	 * @param array<int, array{id: int, date_gmt: string}> $revisions Non-autosave revisions, any order.
	 * @param string                                       $t_ref     UTC datetime.
	 * @return array{id: int, date_gmt: string}|null
	 */
	public static function choose_revision( array $revisions, string $t_ref ): ?array {
		$best = null;

		foreach ( $revisions as $revision ) {
			if ( $revision['date_gmt'] > $t_ref ) {
				continue;
			}

			if ( null === $best
				|| $revision['date_gmt'] > $best['date_gmt']
				|| ( $revision['date_gmt'] === $best['date_gmt'] && $revision['id'] > $best['id'] )
			) {
				$best = $revision;
			}
		}

		return $best;
	}

	/**
	 * Whether a state row counts: current source and language, an existing base of the same source, and content.
	 * Base integrity is checked separately (base_intact()).
	 *
	 * @param array<string, mixed>      $state       State row.
	 * @param array<string, mixed>|null $base        The row `state.base_id` names, null when missing.
	 * @param int                       $source_id   The current default-language member of the group.
	 * @param int                       $language_id The translation's language.
	 * @param bool                      $has_content Whether the translation's content is not empty.
	 * @return bool
	 */
	public static function state_valid( array $state, ?array $base, int $source_id, int $language_id, bool $has_content ): bool {
		$base_id = Scalar::int( $state['base_id'] ?? 0 );

		return $has_content
			&& $base_id > 0
			&& null !== $base
			&& Scalar::int( $base['id'] ?? 0 ) === $base_id
			&& Scalar::int( $state['source_id'] ?? 0 ) === $source_id
			&& Scalar::int( $state['language_id'] ?? 0 ) === $language_id
			&& Scalar::int( $base['source_id'] ?? 0 ) === $source_id;
	}

	/**
	 * A base row's title, content and excerpt: its columns, or the revision its pointer names.
	 *
	 * @param array<string, mixed>                                        $base            Base row.
	 * @param array{title: string, content: string, excerpt: string}|null $revision_fields The revision's fields, when the row points at one.
	 * @return array{title: string, content: string, excerpt: string}|null Null when the pointer's revision is missing.
	 */
	public static function base_fields( array $base, ?array $revision_fields ): ?array {
		$revision_id = Scalar::int( $base['revision_id'] ?? 0 );
		$title       = Scalar::str( $base['title'] ?? '' );
		$content     = Scalar::str( $base['content'] ?? '' );
		$excerpt     = Scalar::str( $base['excerpt'] ?? '' );

		if ( $revision_id > 0 && '' === $title && '' === $content && '' === $excerpt ) {
			return $revision_fields;
		}

		return [
			'title'   => $title,
			'content' => $content,
			'excerpt' => $excerpt,
		];
	}

	/**
	 * Whether a base row still holds the state its hash names.
	 *
	 * @param array<string, mixed>                                        $base            Base row.
	 * @param array{title: string, content: string, excerpt: string}|null $revision_fields The revision's fields, when the row points at one.
	 * @return bool
	 */
	public static function base_intact( array $base, ?array $revision_fields ): bool {
		$fields = self::base_fields( $base, $revision_fields );

		return null !== $fields
			&& Store::content_hash( $fields['title'], $fields['content'], $fields['excerpt'] ) === Scalar::str( $base['source_hash'] ?? '' );
	}

	/**
	 * Which candidate a re-base keeps: the one the translation aligns with one to one; on a tie the newer one
	 * for a published translation (its save marked it in sync), else the state's base.
	 *
	 * @param bool $state_aligns    The state's base aligns one to one.
	 * @param bool $revision_aligns The revision candidate aligns one to one.
	 * @param bool $published       The translation is published.
	 * @param bool $revision_newer  The revision candidate is the newer source state.
	 * @return string 'state' or 'revision'.
	 */
	public static function rebase_choice( bool $state_aligns, bool $revision_aligns, bool $published, bool $revision_newer ): string {
		if ( $state_aligns !== $revision_aligns ) {
			return $state_aligns ? 'state' : 'revision';
		}

		return $published && $revision_newer ? 'revision' : 'state';
	}

	/**
	 * Keys whose live value is neither the prior nor the written one: another writer changed them, so a put-back
	 * never touches them. A key the write does not name is expected at its prior value.
	 *
	 * @param array<int, string>         $keys          The pair's keys.
	 * @param array<string, mixed>       $previous_meta `previous.meta`: per key whether a row existed and its value.
	 * @param array<string, string|null> $expected      `expected.fields`: per written key the hash of the value written, null for a delete.
	 * @param array<string, string|null> $live          The live values.
	 * @return list<string>
	 */
	public static function foreign_fields( array $keys, array $previous_meta, array $expected, array $live ): array {
		$out = [];

		foreach ( $keys as $key ) {
			$key          = (string) $key;
			$value        = $live[ $key ] ?? null;
			$spec         = $previous_meta[ $key ] ?? null;
			$prior_exists = is_array( $spec ) && ! empty( $spec['exists'] );
			$prior_value  = $prior_exists ? Scalar::str( $spec['value'] ?? '' ) : null;

			if ( null === $value ? ! $prior_exists : ( $prior_exists && $value === $prior_value ) ) {
				continue;
			}

			if ( array_key_exists( $key, $expected ) ) {
				$hash = $expected[ $key ];

				if ( null === $hash ? null === $value : ( is_string( $value ) && hash( 'sha256', $value ) === $hash ) ) {
					continue;
				}
			}

			$out[] = $key;
		}

		return $out;
	}

	/**
	 * Written keys whose live value is the written one and differs from the prior one: a trace the write landed.
	 *
	 * @param array<string, mixed>       $previous_meta `previous.meta`: per key whether a row existed and its value.
	 * @param array<string, string|null> $expected      `expected.fields`: per written key the hash of the value written, null for a delete.
	 * @param array<string, string|null> $live          The live values.
	 * @return list<string>
	 */
	public static function fields_as_written( array $previous_meta, array $expected, array $live ): array {
		$out = [];

		foreach ( $expected as $key => $hash ) {
			$key          = (string) $key;
			$value        = $live[ $key ] ?? null;
			$spec         = $previous_meta[ $key ] ?? null;
			$prior_exists = is_array( $spec ) && ! empty( $spec['exists'] );
			$prior_value  = $prior_exists ? Scalar::str( $spec['value'] ?? '' ) : null;

			if ( $value === $prior_value ) {
				continue;
			}

			if ( null === $hash ? null === $value : ( is_string( $value ) && hash( 'sha256', $value ) === $hash ) ) {
				$out[] = $key;
			}
		}

		return $out;
	}

	/**
	 * Keys whose translation value differs from the source at a confirmation (translated or stale: unknowable).
	 * A key proven empty on the translation holds neither, so its base is known.
	 *
	 * @param array<string, string|null> $source      Source values.
	 * @param array<string, string|null> $translation Translation values.
	 * @param array<int, string>         $empty       Keys a checked read found without a value on the translation.
	 * @return list<string>
	 */
	public static function unknown_fields( array $source, array $translation, array $empty = [] ): array {
		$out   = [];
		$empty = array_fill_keys( $empty, true );

		foreach ( $source as $key => $value ) {
			if ( ! isset( $empty[ $key ] ) && ( $translation[ $key ] ?? null ) !== $value ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * The keys with no row or one empty row on a post, read after a checked meta load; false when the load failed.
	 *
	 * @param int                $post_id Post id.
	 * @param array<int, string> $keys    Meta keys.
	 * @return list<string>|false
	 */
	public static function valueless_keys( int $post_id, array $keys ): array|false {
		$out = PostTarget::rowless_keys( $post_id, $keys );

		if ( false === $out ) {
			return false;
		}

		foreach ( PostTarget::field_values( $post_id, $keys ) as $key => $value ) {
			if ( '' === $value ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * Whether a stored intent has the shape the reconciler reads.
	 *
	 * @param array<mixed> $intent Intent.
	 * @return bool
	 */
	public static function intent_valid( array $intent ): bool {
		$kind = Scalar::str( $intent['kind'] ?? '' );

		if ( ! in_array( $kind, self::INTENT_KINDS, true ) || '' === Scalar::str( $intent['id'] ?? '' ) ) {
			return false;
		}

		foreach ( [ 'prior', 'expected' ] as $key ) {
			$read = $intent[ $key ] ?? null;

			if ( ! is_array( $read ) || ! is_string( $read['post_hash'] ?? null ) || ! is_string( $read['fields_digest'] ?? null ) ) {
				return false;
			}
		}

		if ( 'apply' !== $kind && Scalar::int( $intent['row_id'] ?? 0 ) <= 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * What the reconciler does with an intent: the live hashes say whether the write happened, half or not at all.
	 * A half-done write is put back only when nobody acted since (a person's status or field value stands, and a
	 * resync write never changes a status). Full decision table: docs-ai (SyncRecorder::reconcile_plan).
	 *
	 * @param array<mixed>              $intent   Intent.
	 * @param array<string, mixed>|null $live     The live read, null when the translation is gone.
	 * @phpstan-param Live|null $live
	 * @param bool                      $recorded Whether the change is recorded already.
	 * @return string finish | record | nothing | put_back | finish_restore | record_expected | record_live | restore | trashed | gone
	 */
	public static function reconcile_plan( array $intent, ?array $live, bool $recorded ): string {
		if ( array_key_exists( 'restoring', $intent ) ) {
			if ( null === $live ) {
				return 'gone';
			}

			return 'trash' === Scalar::str( $live['status'] ?? '' ) ? 'trashed' : 'restore';
		}

		if ( $recorded ) {
			return 'finish';
		}

		if ( null === $live ) {
			return 'gone';
		}

		$expected      = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];
		$prior         = is_array( $intent['prior'] ?? null ) ? $intent['prior'] : [];
		$marks_post    = array_key_exists( 'post_written', $intent );
		$post_written  = $marks_post && is_string( $intent['post_written'] ) ? $intent['post_written'] : null;
		$post_writing  = $marks_post && null === $post_written && is_string( $intent['post_writing'] ?? null ) ? $intent['post_writing'] : null;
		$post_expected = $live['post_hash'] === ( $post_written ?? $expected['post_hash'] ?? null ) || ( null !== $post_writing && $live['post_hash'] === $post_writing );

		// Legacy-formula post hashes prove nothing about the live post: record nothing, offer the update again.
		foreach ( [ $post_written, $post_writing, $expected['post_hash'] ?? null, $prior['post_hash'] ?? null ] as $named ) {
			if ( is_string( $named ) && StateHash::is_legacy( $named ) ) {
				return 'nothing';
			}
		}

		if ( $post_expected && $live['fields_digest'] === ( $expected['fields_digest'] ?? null ) ) {
			return 'record';
		}

		if ( $live['post_hash'] === ( $prior['post_hash'] ?? null ) && $live['fields_digest'] === ( $prior['fields_digest'] ?? null ) ) {
			return 'nothing';
		}

		$previous = is_array( $intent['previous'] ?? null ) ? $intent['previous'] : [];

		if ( ! $post_expected && $marks_post ) {
			return null === $post_written ? 'nothing' : 'record_expected';
		}

		if ( ! $post_expected ) {
			// The post is written before any meta, so a post at prior with no field as written proves nothing landed.
			// An undo's `previous.meta` is the version it restores, so it is never proven here.
			if ( 'undo' !== Scalar::str( $intent['kind'] ?? '' ) && $live['post_hash'] === ( $prior['post_hash'] ?? null )
				&& is_array( $live['fields'] ?? null ) && is_array( $expected['fields'] ?? null ) && is_array( $previous['meta'] ?? null )
				&& [] === self::fields_as_written( self::string_keyed( $previous['meta'] ), self::hash_map( $expected['fields'] ), $live['fields'] )
			) {
				return 'nothing';
			}

			return 'record_expected';
		}

		$status = isset( $live['status'] ) ? Scalar::str( $live['status'] ) : null;

		if ( 'trash' === $status ) {
			return 'trashed';
		}

		if ( ! empty( $live['missed_schedule'] ) || ( null !== $status && is_string( $previous['post_status'] ?? null ) && $status !== $previous['post_status'] ) ) {
			return 'record_live';
		}

		// Fields still at their pre-write value (stopped after the post) are no person's change; this matters for
		// an undo, whose `previous` is the version it restores, not the one it replaces.
		if ( $live['fields_digest'] !== ( $prior['fields_digest'] ?? null )
			&& is_array( $live['fields'] ?? null ) && is_array( $expected['fields'] ?? null ) && is_array( $previous['meta'] ?? null )
			&& [] !== self::foreign_fields( Scalar::strings( $intent['keys'] ?? [] ), self::string_keyed( $previous['meta'] ), self::hash_map( $expected['fields'] ), $live['fields'] )
			&& [] === self::undo_unwritten( $intent, $live['fields'] )
		) {
			return 'record_expected';
		}

		return 'undo' === Scalar::str( $intent['kind'] ?? '' ) ? 'finish_restore' : 'put_back';
	}

	/**
	 * Keys the write changes that are still at their pre-write value: the write never reached them.
	 *
	 * @param array<string, string|null> $prior    Per key the hash of the value before the write, null for no row.
	 * @param array<string, string|null> $expected `expected.fields`.
	 * @param array<string, string|null> $live     The live values.
	 * @return list<string>
	 */
	public static function unwritten_fields( array $prior, array $expected, array $live ): array {
		$out = [];

		foreach ( $expected as $key => $hash ) {
			if ( ! array_key_exists( $key, $prior ) || $hash === $prior[ $key ] ) {
				continue;
			}

			$value = $live[ $key ] ?? null;

			if ( ( null === $value ? null : hash( 'sha256', $value ) ) === $prior[ $key ] ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * Keys an undo never reached (still at `prior.fields`); none for other kinds or intents without them.
	 *
	 * @param array<mixed>               $intent Intent.
	 * @param array<string, string|null> $live   The live values.
	 * @return list<string>
	 */
	private static function undo_unwritten( array $intent, array $live ): array {
		$prior    = is_array( $intent['prior'] ?? null ) ? $intent['prior'] : [];
		$expected = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];

		if ( 'undo' !== Scalar::str( $intent['kind'] ?? '' ) || ! is_array( $prior['fields'] ?? null ) ) {
			return [];
		}

		return self::unwritten_fields( self::hash_map( $prior['fields'] ), self::hash_map( $expected['fields'] ?? [] ), $live );
	}

	/**
	 * Keys finishing an undo keeps: those a person changed since, when some key never got its restore.
	 *
	 * @param array<mixed>         $intent Intent.
	 * @param array<string, mixed> $live   The live read.
	 * @phpstan-param Live $live
	 * @return list<string>
	 */
	private static function undo_keep( array $intent, array $live ): array {
		$fields    = $live['fields'] ?? [];
		$unwritten = self::undo_unwritten( $intent, $fields );
		$previous  = is_array( $intent['previous'] ?? null ) ? $intent['previous'] : [];
		$expected  = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];

		if ( [] === $unwritten ) {
			return [];
		}

		return array_values( array_diff( self::foreign_fields( Scalar::strings( $intent['keys'] ?? [] ), self::string_keyed( $previous['meta'] ?? [] ), self::hash_map( $expected['fields'] ?? [] ), $fields ), $unwritten ) );
	}

	/**
	 * `previous.meta` as per-key hashes: the value's hash, null for no row.
	 *
	 * @param mixed $meta `previous.meta`.
	 * @return array<string, string|null>
	 */
	private static function meta_hashes( mixed $meta ): array {
		$out = [];

		foreach ( self::string_keyed( $meta ) as $key => $spec ) {
			$out[ $key ] = is_array( $spec ) && ! empty( $spec['exists'] ) ? hash( 'sha256', Scalar::str( $spec['value'] ?? '' ) ) : null;
		}

		return $out;
	}

	/**
	 * What finishing a put-back writes: the version to restore, its text only while the post holds bytes of this
	 * write or its prior (a text a person saved since stands), and the fields to keep as they are.
	 *
	 * @param array<mixed>         $intent Intent.
	 * @param array<string, mixed> $live   The live read.
	 * @phpstan-param Live $live
	 * @return array{to: array<mixed>, post: bool, keep: list<string>}
	 */
	public static function restore_plan( array $intent, array $live ): array {
		$previous = is_array( $intent['previous'] ?? null ) ? $intent['previous'] : [];
		$to       = is_array( $intent['restoring'] ?? null ) ? $intent['restoring'] : $previous;
		$expected = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];
		$prior    = is_array( $intent['prior'] ?? null ) ? $intent['prior'] : [];
		$own      = array_filter(
			[ $intent['post_written'] ?? null, $intent['post_writing'] ?? null, $expected['post_hash'] ?? null, $prior['post_hash'] ?? null ],
			'is_string'
		);
		$keep     = is_array( $live['fields'] ?? null ) && is_array( $expected['fields'] ?? null )
			? self::foreign_fields( Scalar::strings( $intent['keys'] ?? [] ), self::string_keyed( $to['meta'] ?? [] ), self::hash_map( $expected['fields'] ), $live['fields'] )
			: [];

		return [
			'to'   => $to,
			'post' => in_array( $live['post_hash'], $own, true ),
			'keep' => $keep,
		];
	}

	/**
	 * A decoded field map by key: a digits-only key decodes as an int and is kept by its string spelling.
	 *
	 * @param mixed $value Value.
	 * @return array<string, mixed>
	 */
	private static function string_keyed( mixed $value ): array {
		$out = [];

		foreach ( is_array( $value ) ? $value : [] as $key => $item ) {
			$out[ (string) $key ] = $item;
		}

		return $out;
	}

	/**
	 * A decoded `expected.fields`: per key a hash or null (other entries dropped).
	 *
	 * @param mixed $value Value.
	 * @return array<string, string|null>
	 */
	private static function hash_map( mixed $value ): array {
		$out = [];

		foreach ( is_array( $value ) ? $value : [] as $key => $item ) {
			if ( null === $item || is_string( $item ) ) {
				$out[ (string) $key ] = $item;
			}
		}

		return $out;
	}

	// ------------------------------------------------------------------
	// Reading a translation's state.
	// ------------------------------------------------------------------

	/**
	 * A base row's integrity-checked document (text and field snapshot); null when the base is unusable.
	 *
	 * @param array<string, int|string> $base Base row.
	 * @phpstan-param BaseRow $base
	 * @return array<string, mixed>|null
	 * @phpstan-return Document|null
	 */
	public static function base_document( array $base ): ?array {
		$revision_fields = null;

		if ( $base['revision_id'] > 0 && '' === $base['title'] && '' === $base['content'] && '' === $base['excerpt'] ) {
			$revision = get_post( $base['revision_id'] );

			if ( $revision instanceof \WP_Post && 'revision' === $revision->post_type ) {
				$revision_fields = [
					'title'   => $revision->post_title,
					'content' => $revision->post_content,
					'excerpt' => $revision->post_excerpt,
				];
			}
		}

		if ( ! self::base_intact( $base, $revision_fields ) ) {
			return null;
		}

		$fields = self::base_fields( $base, $revision_fields );

		if ( null === $fields ) {
			return null;
		}

		$snapshot = Store::decode_fields( $base['fields'] );

		return [
			'title'   => $fields['title'],
			'content' => $fields['content'],
			'excerpt' => $fields['excerpt'],
			'keys'    => $snapshot['keys'],
			'values'  => $snapshot['values'],
		];
	}

	/**
	 * A translation's valid state with its base document, or null (no row, invalid row, failed integrity).
	 * With a bound, a base over it is not read: null with $too_large set. A failed read: null with $read_failed set.
	 *
	 * @param int                            $translation_id Translation post id.
	 * @param int                            $source_id      The current default-language member of the group.
	 * @param int                            $language_id    The translation's language.
	 * @param \WP_Post                       $translation    The translation.
	 * @param array<string, int|string>|null $row            Receives the state row as stored, valid or not; null when there is none.
	 * @param int                            $bound          Most text bytes the base's document may hold; PHP_INT_MAX: no bound.
	 * @param bool                           $too_large      Receives whether the base was not read for its size.
	 * @param bool                           $read_failed    Receives whether the state row, the base's size or the base row could not be read.
	 * @param-out StateRow|null $row
	 * @param-out bool $too_large
	 * @param-out bool $read_failed
	 * @return array{state: array<string, int|string>, base: array<string, int|string>, document: array<string, mixed>}|null
	 * @phpstan-return array{state: StateRow, base: BaseRow, document: Document}|null
	 */
	public static function valid_state( int $translation_id, int $source_id, int $language_id, \WP_Post $translation, ?array &$row = null, int $bound = PHP_INT_MAX, bool &$too_large = false, bool &$read_failed = false ): ?array {
		global $wpdb;

		$row         = null;
		$too_large   = false;
		$read_failed = false;
		// Null is no row or a failed read; the read ran last, so last_error tells which.
		$failed = static fn (): bool => $wpdb instanceof \wpdb && '' !== $wpdb->last_error;

		if ( ! Store::available() ) {
			return null;
		}

		$repo  = new ResyncRepository();
		$state = $repo->state( $translation_id );
		$row   = $state;

		if ( null === $state ) {
			$read_failed = $translation_id > 0 && $failed();

			return null;
		}

		// A state synced before ReSync was last off may miss changes made meanwhile: the run reads the source again.
		$after = \PerfLocale\Util\ResyncOff::trusted_after();

		if ( $after > 0 && $state['synced_at'] <= gmdate( 'Y-m-d H:i:s', $after ) ) {
			return null;
		}

		if ( PHP_INT_MAX !== $bound && $state['base_id'] > 0 ) {
			$bytes = $repo->base_bytes( $state['base_id'] );

			if ( false === $bytes ) {
				$read_failed = true;

				return null;
			}

			if ( PostReads::too_large( [ $state['base_id'] => $bytes ], $state['base_id'], $bound ) ) {
				$too_large = true;

				return null;
			}
		}

		$base = $state['base_id'] > 0 ? $repo->base( $state['base_id'] ) : null;

		if ( null === $base && $state['base_id'] > 0 && $failed() ) {
			$read_failed = true;

			return null;
		}

		if ( ! self::state_valid( $state, $base, $source_id, $language_id, '' !== $translation->post_content ) || null === $base ) {
			return null;
		}

		$document = self::base_document( $base );

		if ( null === $document ) {
			return null;
		}

		return [
			'state'    => $state,
			'base'     => $base,
			'document' => $document,
		];
	}

	// ------------------------------------------------------------------
	// Fields.
	// ------------------------------------------------------------------

	/**
	 * The custom-field keys in scope for a pair, from the machine-translation registry.
	 *
	 * @param \WP_Post $source         Source.
	 * @param int      $translation_id Translation id (0 when unknown).
	 * @return list<string>
	 */
	public static function field_keys( \WP_Post $source, int $translation_id = 0 ): array {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->settings();
		$service  = new \PerfLocale\MachineTranslation\TranslationService( $settings, $plugin->cache() );

		$keys = ( new \PerfLocale\MachineTranslation\MetaTranslator( $settings, $service ) )->get_mt_meta_keys( $source->post_type, $source->ID, $translation_id );

		return array_map( 'strval', $keys );
	}

	// ------------------------------------------------------------------
	// Capture points.
	// ------------------------------------------------------------------

	/**
	 * The base row of a live source state, found by its unique key or inserted with its text: a revision may be deleted at any time.
	 *
	 * @param \WP_Post                   $source Source, as it is now.
	 * @param array<string, string|null> $values Field values of the source for the keys in scope.
	 * @return int Base id, 0 on failure, SOURCE_UNREAD when the source's meta could not be read (nothing written).
	 */
	public static function capture_base( \WP_Post $source, array $values ): int {
		$repo = new ResyncRepository();
		$base = self::find_or_prepare_base( $repo, $source, $values );

		if ( $base['id'] < 0 ) {
			return self::SOURCE_UNREAD === $base['id'] ? self::SOURCE_UNREAD : 0;
		}

		return $base['id'] > 0 ? $base['id'] : self::insert_base_row( $repo, $base['row'] );
	}

	/**
	 * The reads of capture_base(): the found base id, or 0 and the row to insert. A state the open batch
	 * holds is answered from the batch with no read.
	 *
	 * @param ResyncRepository           $repo   Repository.
	 * @param \WP_Post                   $source Source, as it is now.
	 * @param array<string, string|null> $values Field values of the source for the keys in scope.
	 * @param array<string, int>         $queued The batch's bases by base_key(): the id found, 0 for a row the batch inserts.
	 * @return array{id: int, row: BaseDraft, queued: bool} Id -1 when the claim of a found base failed, SOURCE_UNREAD when the source's meta could not be read.
	 */
	private static function find_or_prepare_base( ResyncRepository $repo, \WP_Post $source, array $values, array $queued = [] ): array {
		$seen        = FieldDrift::seen( $source->ID, array_keys( $values ) );
		$source_hash = Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt );
		$fields_json = Store::fields_json( $values, is_array( $seen ) ? $seen : null );
		$fields_hash = Store::fields_digest( $values );
		$row         = [
			'source_id'   => $source->ID,
			'source_hash' => $source_hash,
			'fields_hash' => $fields_hash,
			'origin'      => self::ORIGIN_LIVE,
			'revision_id' => 0,
			'title'       => $source->post_title,
			'content'     => $source->post_content,
			'excerpt'     => $source->post_excerpt,
			'fields'      => $fields_json,
		];
		$key         = self::base_key( $row );

		// Rule A: the values came from the same meta cache, so neither a reused nor a new base is recorded from it.
		if ( null === $seen ) {
			return [
				'id'     => self::SOURCE_UNREAD,
				'row'    => $row,
				'queued' => false,
			];
		}

		if ( isset( $queued[ $key ] ) ) {
			return [
				'id'     => $queued[ $key ],
				'row'    => $row,
				'queued' => true,
			];
		}

		$empty = false;
		$id    = $repo->find_base( $source->ID, $source_hash, $fields_hash, false, $empty );
		$claim = $id > 0 ? $repo->claim_base( $id ) : false;

		// A base that only names a revision (1.0.8.2) gets the text it stands for: the source has the same hash.
		if ( true === $claim && $empty && ! $repo->fill_base( $id, $source ) ) {
			$claim = null;
		}

		// A reused base is claimed, so the retention prune cannot delete it under the state or payload that names it.
		// A failed claim names nothing: the insert would answer the unclaimed row by its unique key.
		if ( false !== $claim ) {
			return [
				'id'     => true === $claim ? $id : -1,
				'row'    => $row,
				'queued' => false,
			];
		}

		return [
			'id'     => 0,
			'row'    => $row,
			'queued' => false,
		];
	}

	/**
	 * Fill a source's bases that only name a revision, from the source or the revision, whichever has the base's hash.
	 *
	 * @param \WP_Post          $source The source.
	 * @param int               $bound  Most text bytes a revision may hold to be read.
	 * @param array<mixed>|null $bases  Its rows of ResyncRepository::empty_bases(); null reads them.
	 * @return int|null Bases whose write failed; null when a read failed.
	 */
	public static function fill_bases( \WP_Post $source, int $bound = PHP_INT_MAX, ?array $bases = null ): ?int {
		global $wpdb;

		$repo   = new ResyncRepository();
		$bases ??= $repo->empty_bases( [ $source->ID ] );
		$failed = 0;
		$is     = static fn ( ?\WP_Post $p, string $hash ): bool => null !== $p && Store::content_hash( $p->post_title, $p->post_content, $p->post_excerpt ) === $hash;

		foreach ( $bases ?? [] as $base ) {
			$base = (array) $base;
			$hash = Scalar::str( $base['source_hash'] ?? '' );
			$post = $source;

			if ( ! $is( $post, $hash ) ) {
				$revision = Scalar::int( $base['revision_id'] ?? 0 );
				$bytes    = self::post_bytes( $revision );
				$post     = null === $bytes || PostReads::too_large( [ $revision => $bytes ], $revision, $bound ) ? null : get_post( $revision );
				wp_cache_delete( $revision, 'posts' );

				// Of whichever read ran last: the size, else the revision.
				if ( null === $post && $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
					return null;
				}
			}

			if ( null !== $post && $is( $post, $hash ) && ! $repo->fill_base( Scalar::int( $base['id'] ?? 0 ), $post ) ) {
				++$failed;
			}
		}

		return null === $bases ? null : $failed;
	}

	/**
	 * The unique key of a base row: source, content hash, field digest.
	 *
	 * @param array<string, mixed> $row Base row.
	 * @return string
	 */
	private static function base_key( array $row ): string {
		return Scalar::int( $row['source_id'] ?? 0 ) . '|' . Scalar::str( $row['source_hash'] ?? '' ) . '|' . Scalar::str( $row['fields_hash'] ?? '' );
	}

	/**
	 * Insert a prepared base row; a concurrent insert of the same state wins and its id is answered.
	 * insert_base() never fails on the unique key, so a batch transaction never holds a failed statement.
	 *
	 * @param ResyncRepository     $repo Repository.
	 * @param array<string, mixed> $row  The prepared row.
	 * @return int Base id, 0 on failure.
	 */
	private static function insert_base_row( ResyncRepository $repo, array $row ): int {
		return $repo->insert_base( $row );
	}

	/**
	 * Record a translation's state row, replacing any, and touch its old and new bases.
	 * An intent on the row stays unless this write is its finish: only the finish or the reconciler clears it.
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param int                  $base_id        The base.
	 * @param array<string, mixed> $values         Other state columns (how, base_quality, hashes, complete, fields_owned, fields_unknown, block_map, prev_base_id).
	 * @param bool                 $finish         Whether this write finishes the row's intent (cleared with it).
	 * @param array<int>|null      $touch          Bases to touch when the caller knows them; null: the new and the row's current ones.
	 * @return int State row id, 0 on failure.
	 */
	private static function record_state( int $translation_id, int $source_id, int $language_id, int $base_id, array $values, bool $finish = false, ?array $touch = null ): int {
		$repo = new ResyncRepository();
		$row  = self::state_values( $translation_id, $source_id, $language_id, $base_id, $values, $finish, $touch, $repo );

		return null === $row ? 0 : $repo->upsert_state( $translation_id, $row );
	}

	/**
	 * record_state() through RowCas: the same column values, written over the observed row (or inserted when none).
	 *
	 * @param CasOwner             $owner          The target lock, renewed right before the statement.
	 * @param CasSeen|null         $seen           The row as observed; null only when observed absent (a failed observe is busy).
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param int                  $base_id        The base.
	 * @param array<string, mixed> $values         Other state columns, as record_state().
	 * @param bool                 $finish         Whether this write clears the row's intent.
	 * @param array<int>|null      $touch          Bases to touch, as record_state().
	 * @return CasResult `refused` when the bases could not be touched (nothing written).
	 */
	public static function record_state_cas( CasOwner $owner, ?CasSeen $seen, int $translation_id, int $source_id, int $language_id, int $base_id, array $values, bool $finish = false, ?array $touch = null ): CasResult {
		$repo = new ResyncRepository();
		$row  = self::state_values( $translation_id, $source_id, $language_id, $base_id, $values, $finish, $touch, $repo );

		return null === $row ? new CasResult( CasResult::REFUSED, 'bases' ) : $repo->cas_state( $owner, $translation_id, $seen, $row );
	}

	/**
	 * confirm_planned() through RowCas (Keep, "Start from now"): the plan written exactly as computed.
	 *
	 * @param CasOwner             $owner          The target lock.
	 * @param CasSeen|null         $seen           The row as observed; null when observed absent.
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param array<string, mixed> $plan           confirm_plan()'s answer.
	 * @return CasResult
	 */
	public static function confirm_planned_cas( CasOwner $owner, ?CasSeen $seen, int $translation_id, int $source_id, int $language_id, array $plan ): CasResult {
		$base_id = Scalar::int( $plan['base_id'] ?? 0 );
		unset( $plan['base_id'] );

		return $base_id > 0 ? self::record_state_cas( $owner, $seen, $translation_id, $source_id, $language_id, $base_id, $plan ) : new CasResult( CasResult::REFUSED, 'no base' );
	}

	/**
	 * The column values record_state() writes (bases touched first); null when the touch failed.
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param int                  $base_id        The base.
	 * @param array<string, mixed> $values         Other state columns.
	 * @param bool                 $finish         Whether the write clears the intent.
	 * @param array<int>|null      $touch          Bases to touch; null: the new and the row's current ones.
	 * @param ResyncRepository     $repo           Repository.
	 * @return array<string, mixed>|null
	 */
	private static function state_values( int $translation_id, int $source_id, int $language_id, int $base_id, array $values, bool $finish, ?array $touch, ResyncRepository $repo ): ?array {
		$row = array_merge(
			[
				'prev_base_id'            => 0,
				'translation_hash'        => '',
				'translation_fields_hash' => '',
				'complete'                => 0,
				'fields_owned'            => '',
				'fields_unknown'          => '',
				'block_map'               => '',
			],
			$values,
			[
				'source_id'   => $source_id,
				'language_id' => $language_id,
				'base_id'     => $base_id,
				'synced_at'   => is_string( $values['synced_at'] ?? null ) && '' !== $values['synced_at'] ? $values['synced_at'] : ResyncRepository::now(),
			]
		);

		$writer = true === ( $values[ self::WRITER ] ?? false );
		unset( $row[ self::WRITER ] );

		if ( $finish ) {
			$row['intent']    = '';
			$row['intent_at'] = null;
		}

		// Every writer passes here: a map given as an array is sealed for this row's hash; a string is written verbatim.
		if ( is_array( $row['block_map'] ) ) {
			$row['block_map'] = OwnershipProof::seal( $row['block_map'], Scalar::str( $row['translation_hash'] ), $writer );
		}

		// ASCII-only JSON (\uXXXX): a utf8mb3 table refuses 4-byte characters and wpdb would drop the whole write.
		foreach ( [ 'fields_owned', 'fields_unknown', 'block_map' ] as $json ) {
			if ( is_array( $row[ $json ] ) ) {
				$row[ $json ] = [] === $row[ $json ] ? '' : Scalar::str( wp_json_encode( $row[ $json ], JSON_UNESCAPED_SLASHES ) );
			}
		}

		// Before the upsert, so the touch still reads the row's current bases; a failed touch writes no state.
		$touched = null === $touch
			? $repo->touch_bases( [ $base_id, Scalar::int( $row['prev_base_id'] ) ], $translation_id )
			: $repo->touch_bases( $touch );

		return $touched < 0 ? null : $row;
	}

	/**
	 * Confirmation: a pair with no state row whose link is not `needs_update` is in sync, so record the current
	 * source as its base (quality `confirm`). No post write, so earlier person marks stay.
	 *
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps ({@see PersonBlocks::carry()}).
	 * @phpstan-param list<list<string>> $marks
	 * @param array<mixed>|null              $donor       Keep's held map ({@see OwnershipProof::keep_donor()}); null for none.
	 * @return int State row id, 0 when nothing was recorded, READ_FAILED when a read failed.
	 */
	public static function confirm( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks = [], ?array $donor = null ): int {
		return self::record_current( $translation, $source, $language_id, $marks, self::HOW_CONFIRMED, self::QUALITY_CONFIRM, $donor );
	}

	/**
	 * What confirm() would write, computed now (its base captured), as the bytes record_state() stores: a Keep's
	 * intent holds it as its after-image.
	 *
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @param array<mixed>|null              $donor       See confirm().
	 * @param array<string, mixed>|null      $prior       The row observed: what it proves of the fields is kept ({@see self::carried_owned()}).
	 * @param array<string, string|null>     $older       Source values recorded instead of today's, for keys nobody compared.
	 * @return array<string, mixed>|int|null Every state column but the intent; null when nothing would be recorded, READ_FAILED when a read failed.
	 */
	public static function confirm_plan( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks = [], ?array $donor = null, ?array $prior = null, array $older = [] ): array|int|null {
		$plan = self::current_values( $translation, $source, $language_id, $marks, self::HOW_CONFIRMED, self::QUALITY_CONFIRM, $donor, $prior, $older );

		if ( ! is_array( $plan ) ) {
			return $plan;
		}

		// state_values()'s defaults, seal and JSON here, so it writes these strings verbatim.
		$row = array_merge(
			[
				'prev_base_id'            => 0,
				'translation_hash'        => '',
				'translation_fields_hash' => '',
				'complete'                => 0,
				'fields_owned'            => '',
				'fields_unknown'          => '',
				'block_map'               => '',
			],
			$plan,
			[
				'source_id'   => $source->ID,
				'language_id' => $language_id,
			]
		);

		if ( is_array( $row['block_map'] ) ) {
			$row['block_map'] = OwnershipProof::seal( $row['block_map'], Scalar::str( $row['translation_hash'] ) );
		}

		foreach ( [ 'fields_owned', 'fields_unknown', 'block_map' ] as $json ) {
			if ( is_array( $row[ $json ] ) ) {
				$row[ $json ] = [] === $row[ $json ] ? '' : Scalar::str( wp_json_encode( $row[ $json ], JSON_UNESCAPED_SLASHES ) );
			}
		}

		return $row;
	}

	/**
	 * Write a confirm_plan() exactly as computed (its synced_at too), so the row can be compared with it later.
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language id.
	 * @param array<string, mixed> $plan           confirm_plan()'s answer.
	 * @return int State row id, 0 when nothing was recorded.
	 */
	public static function confirm_planned( int $translation_id, int $source_id, int $language_id, array $plan ): int {
		$base_id = Scalar::int( $plan['base_id'] ?? 0 );
		unset( $plan['base_id'] );

		return $base_id > 0 ? self::record_state( $translation_id, $source_id, $language_id, $base_id, $plan ) : 0;
	}

	/**
	 * "Start from now" on a pair with no base: the current source as its base, incomplete, so the Outdated flag stays
	 * until a person saves the translation. No post write.
	 *
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @return int State row id, 0 when nothing was recorded, READ_FAILED when a read failed.
	 */
	public static function start_from_now( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks = [] ): int {
		return self::record_current( $translation, $source, $language_id, $marks, self::HOW_BOOTSTRAP, self::QUALITY_START );
	}

	/**
	 * start_from_now() through RowCas over the observed row (PairRunner's guarded write): the same bytes.
	 *
	 * @param CasOwner                       $owner       The target lock, renewed right before the statement.
	 * @param CasSeen|null                   $seen        The row as observed; null when observed absent.
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @return CasResult `refused` when nothing was recorded (by `read` when a read failed).
	 */
	public static function start_from_now_cas( CasOwner $owner, ?CasSeen $seen, \WP_Post $translation, \WP_Post $source, int $language_id, array $marks = [] ): CasResult {
		return self::planned_cas( $owner, $seen, $translation->ID, $source->ID, $language_id, self::current_values( $translation, $source, $language_id, $marks, self::HOW_BOOTSTRAP, self::QUALITY_START, null, null === $seen ? null : ResyncRepository::seen_state( $seen ) ) );
	}

	/**
	 * confirm() of a record-only run through RowCas over the observed row: the same bytes (no donor).
	 *
	 * @param CasOwner                       $owner       The target lock.
	 * @param CasSeen|null                   $seen        The row as observed; null when observed absent.
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @param string                         $quality     QUALITY_CONFIRM; QUALITY_REVISION for a source the detector never hashed.
	 * @param int                            $prev_base   The base whose field values nobody compared with today's; 0 for none.
	 * @return CasResult See start_from_now_cas().
	 */
	public static function confirm_cas( CasOwner $owner, ?CasSeen $seen, \WP_Post $translation, \WP_Post $source, int $language_id, array $marks = [], string $quality = self::QUALITY_CONFIRM, int $prev_base = 0 ): CasResult {
		$plan = self::current_values( $translation, $source, $language_id, $marks, self::HOW_CONFIRMED, $quality, null, null === $seen ? null : ResyncRepository::seen_state( $seen ) );

		return self::planned_cas( $owner, $seen, $translation->ID, $source->ID, $language_id, is_array( $plan ) ? [ 'prev_base_id' => $prev_base ] + $plan : $plan );
	}

	/**
	 * bootstrap() of a record-only or "Start from now" run through RowCas over the observed row: the same bytes.
	 *
	 * @param CasOwner                                                                               $owner       The target lock.
	 * @param CasSeen|null                                                                           $seen        The row as observed; null when observed absent.
	 * @param \WP_Post                                                                               $translation Translation.
	 * @param \WP_Post                                                                               $source      Source.
	 * @param int                                                                                    $language_id Language.
	 * @param array{revision_id: int, hash: string, title: string, content: string, excerpt: string} $revision    As bootstrap().
	 * @param array<int, array<int, string>>                                                         $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @return CasResult See start_from_now_cas().
	 */
	public static function bootstrap_cas( CasOwner $owner, ?CasSeen $seen, \WP_Post $translation, \WP_Post $source, int $language_id, array $revision, array $marks = [] ): CasResult {
		return self::planned_cas( $owner, $seen, $translation->ID, $source->ID, $language_id, self::bootstrap_plan( $translation, $source, $language_id, $revision, $marks, null === $seen ? null : ResyncRepository::seen_state( $seen ) ) );
	}

	/**
	 * Write a plan through RowCas; over an observed row its intent is guarded too (written back unchanged).
	 *
	 * @param CasOwner                      $owner          The target lock.
	 * @param CasSeen|null                  $seen           The row as observed; null when observed absent.
	 * @param int                           $translation_id Translation id.
	 * @param int                           $source_id      Source id.
	 * @param int                           $language_id    Language id.
	 * @param array<string, mixed>|int|null $plan           A plan with its base_id, null for nothing, READ_FAILED.
	 * @return CasResult
	 */
	private static function planned_cas( CasOwner $owner, ?CasSeen $seen, int $translation_id, int $source_id, int $language_id, array|int|null $plan ): CasResult {
		if ( ! is_array( $plan ) ) {
			return new CasResult( CasResult::REFUSED, null === $plan ? 'nothing' : 'read' );
		}

		if ( null !== $seen ) {
			$plan['intent']    = $seen->value( 'intent' );
			$plan['intent_at'] = $seen->value( 'intent_at' );
		}

		return self::confirm_planned_cas( $owner, $seen, $translation_id, $source_id, $language_id, $plan );
	}

	/**
	 * Record the current source as a pair's base, the translation as it is.
	 *
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @param string                         $how         The state's `how`.
	 * @param string                         $quality     The state's base quality.
	 * @param array<mixed>|null              $donor       See confirm().
	 * @return int State row id, 0 when nothing was recorded, READ_FAILED when the state or history read failed.
	 */
	private static function record_current( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks, string $how, string $quality, ?array $donor = null ): int {
		$plan = self::current_values( $translation, $source, $language_id, $marks, $how, $quality, $donor );

		if ( is_int( $plan ) ) {
			return $plan;
		}

		return null === $plan ? 0 : self::confirm_planned( $translation->ID, $source->ID, $language_id, $plan );
	}

	/**
	 * The state columns of the current source as a pair's base and the translation as it is (base captured now).
	 *
	 * @param \WP_Post                       $translation Translation (must have content).
	 * @param \WP_Post                       $source      Source, as it is now.
	 * @param int                            $language_id The translation's language.
	 * @param array<int, array<int, string>> $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @param string                         $how         The state's `how`.
	 * @param string                         $quality     The state's base quality.
	 * @param array<mixed>|null              $donor       See confirm().
	 * @param array<string, mixed>|null      $prior       The row observed: what it proves of the fields is kept ({@see self::carried_owned()}).
	 * @param array<string, string|null>     $older       See confirm_plan().
	 * @return array<string, mixed>|int|null Null when nothing can be recorded, READ_FAILED when the state or history read failed.
	 */
	private static function current_values( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks, string $how, string $quality, ?array $donor = null, ?array $prior = null, array $older = [] ): array|int|null {
		if ( ! Store::available() || '' === $translation->post_content ) {
			return null;
		}

		$marks = self::proven_map( $translation, $source, $language_id, $marks, $donor );

		if ( null === $marks ) {
			return self::READ_FAILED;
		}

		$keys          = self::field_keys( $source, $translation->ID );
		$source_values = array_intersect_key( $older, array_flip( $keys ) ) + PostTarget::field_values( $source->ID, $keys );
		$empty         = self::valueless_keys( $translation->ID, $keys ) ?: [];
		$target_values = PostTarget::field_values( $translation->ID, $keys );
		$base_id       = self::capture_base( $source, $source_values );

		if ( $base_id <= 0 ) {
			return null;
		}

		$owned = self::carried_owned( $prior, $language_id, $translation->ID );

		if ( null === $owned ) {
			return self::READ_FAILED;
		}

		return [
			'base_id'                 => $base_id,
			'how'                     => $how,
			'base_quality'            => $quality,
			'source_hash'             => Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ),
			'fields_hash'             => Store::fields_digest( $source_values ),
			'translation_hash'        => Store::content_hash( $translation->post_title, $translation->post_content, $translation->post_excerpt ),
			'translation_fields_hash' => Store::digest_for_keys( $keys, $target_values ),
			'fields_owned'            => $owned,
			'fields_unknown'          => array_values( array_diff( self::unknown_fields( $source_values, $target_values, $empty ), array_map( 'strval', array_keys( $owned ) ) ) ),
			'block_map'               => $marks,
			'synced_at'               => ResyncRepository::now(),
		];
	}

	/**
	 * What a Keep records of the source's fields its update did not compare: the pair's recorded values, and '' for a field
	 * the record does not hold that is new or changed since, so that the next run holds it for a decision (null would only keep
	 * the pair Outdated). Null when a read failed.
	 *
	 * @param array<string, mixed>|null $state          The state row.
	 * @param array<int, string>        $keys           The keys the update compared.
	 * @param array<int, string>        $shown          The open fields the update named.
	 * @param \WP_Post                  $source         The source.
	 * @param int                       $translation_id The translation.
	 * @return array<string, string|null>|null
	 */
	public static function recorded_values( ?array $state, array $keys, array $shown, \WP_Post $source, int $translation_id ): ?array {
		global $wpdb;

		$left = array_diff( FieldDrift::source_keys( $source, $translation_id ), $keys, $shown );

		if ( [] === $left ) {
			return [];
		}

		$id   = '' === Scalar::str( $state['fields_hash'] ?? '' ) ? 0 : Scalar::int( $state['base_id'] ?? 0 );
		$base = ( new ResyncRepository() )->base( $id );

		if ( null === $base && $id > 0 && $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			return null;
		}

		$json  = Scalar::str( $base['fields'] ?? '' );
		$known = Store::base_keys( $json );
		$out   = [] === $keys ? array_intersect_key( Store::decode_fields( $json )['values'], array_flip( $left ) ) : [];

		foreach ( array_diff( $left, $known['keys'] ) as $key ) {
			$added = FieldDrift::keys_added( $known['keys'], [ $key ], $source->ID, $known['seen'] );

			if ( null === $added ) {
				return null;
			}

			if ( $added ) {
				$out[ $key ] = '';
			}
		}

		return $out;
	}

	/**
	 * The owned field hashes a new recording keeps from the row before it, with their mark. As they are: a hash its value
	 * no longer matches is a person's edit and must stay one (FieldMerge). Of an older version's map a match proves
	 * nothing (it also recorded values it only read) and is left out; a mismatch does, and stays one for good.
	 *
	 * @param array<string, mixed>|null $row            The row before; null for none.
	 * @param int                       $language_id    The pair's language.
	 * @param int                       $translation_id Its translation.
	 * @return array<string, string>|null Null when the field values an older map needs could not be read.
	 */
	public static function carried_owned( ?array $row, int $language_id, int $translation_id ): ?array {
		$map = self::recorded_owned( $row, $language_id );

		if ( [] === $map || isset( $map[ self::OWNED_MARK ] ) ) {
			return $map;
		}

		if ( ! PostTarget::meta_primed( [ $translation_id ] ) ) {
			return null;
		}

		$live = Store::owned_hashes( PostTarget::field_values( $translation_id, array_map( 'strval', array_keys( $map ) ) ) );

		return self::owned_map( [], array_fill_keys( array_keys( array_diff_assoc( array_intersect_key( $map, $live ), $live ) ), self::OWNED_PERSON ) );
	}

	/**
	 * The owned field hashes a state row of this language holds; [] for none, and for a mark this version cannot read.
	 *
	 * @param array<string, mixed>|null $row         The row; null for none.
	 * @param int                       $language_id The pair's language.
	 * @return array<string, string>
	 */
	private static function recorded_owned( ?array $row, int $language_id ): array {
		/** @var array<string, mixed> $map */
		$map = null === $row || Scalar::int( $row['language_id'] ?? 0 ) !== $language_id ? [] : PendingChangeRepository::decode( Scalar::str( $row['fields_owned'] ?? '' ) );

		return self::OWNED_VERSION === ( $map[ self::OWNED_MARK ] ?? self::OWNED_VERSION ) ? array_filter( $map, 'is_string' ) : [];
	}

	/**
	 * The fields of a translation a person changed since PerfLocale wrote them: those whose recorded hash the live value
	 * no longer has.
	 *
	 * @param int $translation_id Translation post.
	 * @return array<string, true>|null Null when the state or the fields could not be read.
	 */
	public static function person_fields( int $translation_id ): ?array {
		$read = ( new ResyncRepository() )->state_read( $translation_id );

		if ( null === $read ) {
			return [];
		}

		if ( false === $read || ! PostTarget::meta_primed( [ $translation_id ] ) ) {
			return null;
		}

		$owned = array_diff_key( self::recorded_owned( $read[0], Scalar::int( $read[0]['language_id'] ) ), [ self::OWNED_MARK => true ] );
		$live  = Store::owned_hashes( PostTarget::field_values( $translation_id, array_map( 'strval', array_keys( $owned ) ) ) );

		return array_fill_keys( array_keys( array_diff_assoc( array_intersect_key( $owned, $live ), $live ) ), true );
	}

	/**
	 * A marked map of owned field hashes: the carried ones, then the values PerfLocale wrote now; [] for none.
	 *
	 * @param array<string, string> $carried {@see self::carried_owned()}.
	 * @param array<string, string> $wrote   sha256 per key.
	 * @return array<string, string>
	 */
	public static function owned_map( array $carried, array $wrote ): array {
		$map = [ self::OWNED_MARK => self::OWNED_VERSION ];

		// Not array_merge(): a numeric meta key would be renumbered.
		foreach ( [ $carried, $wrote ] as $hashes ) {
			foreach ( $hashes as $key => $hash ) {
				$map[ $key ] = $hash;
			}
		}

		return 1 === count( $map ) ? [] : $map;
	}

	/**
	 * The owned field hashes after a ReSync write: the written values, and of the other fields what the old state proves.
	 * An older version's map stays unmarked and whole: what its values no longer match stays a person's.
	 *
	 * @param array<string, mixed>|null  $state       The state row before the write; null for none.
	 * @param int                        $language_id The pair's language.
	 * @param array<string, string|null> $wrote       sha256 per written key; null for a key written without a text value.
	 * @return array<string, string>
	 */
	public static function owned_after_write( ?array $state, int $language_id, array $wrote ): array {
		$before = self::recorded_owned( $state, $language_id );
		$owned  = self::owned_map( array_diff_key( $before, $wrote ), array_filter( $wrote, 'is_string' ) );

		if ( [] !== $before && ! isset( $before[ self::OWNED_MARK ] ) ) {
			unset( $owned[ self::OWNED_MARK ] );
		}

		return $owned;
	}

	/**
	 * The map a recording of the live translation writes: proven machine parts keep entries, person parts get marks
	 * ({@see OwnershipProof::record_map()}). Null when the state or history read failed (nothing is recorded).
	 *
	 * @param \WP_Post     $translation The translation as read under the lock.
	 * @param \WP_Post     $source      The source.
	 * @param int          $language_id The pair's language.
	 * @param array<mixed> $marks       Marks read before the lock: they only add.
	 * @param array<mixed>|null $donor  A map proven for this source ({@see OwnershipProof::recorded_origins()}); null for none.
	 * @return list<list<string>>|null
	 */
	private static function proven_map( \WP_Post $translation, \WP_Post $source, int $language_id, array $marks, ?array $donor = null ): ?array {
		global $wpdb;

		$prior = ( new ResyncRepository() )->state( $translation->ID );

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			return null;
		}

		$live  = OwnershipProof::live( $translation, $source );
		$proof = OwnershipProof::prove( $prior, $language_id, $live, OwnershipProof::history( $translation->ID ) );

		$origins = OwnershipProof::recorded_origins( $proof, $prior, Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ), $translation->post_content, $donor );

		return Proof::FAILED === $proof->status ? null : OwnershipProof::record_map( $proof, $live, $language_id, [], $marks, $origins );
	}

	/**
	 * Engine fill: base = the source at fill time, the written keys owned; area-1 capture then skips it this request. The
	 * writer seal only for a row nobody saved since; a title or excerpt is the fill's only in a copy it created.
	 *
	 * @param \WP_Post                   $translation Translation, read back after the fill.
	 * @param \WP_Post                   $source      Source at fill time.
	 * @param int                        $language_id Language.
	 * @param array<string, string|null> $written     Field values the fill wrote.
	 * @param bool                       $complete    Whether every part was translated.
	 * @param array<mixed>               $block_map   The block map of the composition.
	 * @param bool                       $created     Whether the fill created the copy and nobody saved it before the write.
	 * @param array<string, string>|null $saved       The row the fill's save wrote ({@see self::watch_write()}); null: no writer seal.
	 * @phpstan-param Written|null $saved
	 * @return int State row id, 0 when nothing was recorded.
	 */
	public static function after_fill( \WP_Post $translation, \WP_Post $source, int $language_id, array $written, bool $complete, array $block_map, bool $created = false, ?array $saved = null ): int {
		if ( ! Store::available() ) {
			return 0;
		}

		self::$filled[ get_current_blog_id() ][ $translation->ID ] = true;

		$keys          = self::field_keys( $source, $translation->ID );
		$source_values = PostTarget::field_values( $source->ID, $keys );
		$target_values = PostTarget::field_values( $translation->ID, $keys );
		$base_id       = self::capture_base( $source, $source_values );

		if ( $base_id <= 0 ) {
			return 0;
		}

		$hash = Store::content_hash( $translation->post_title, $translation->post_content, $translation->post_excerpt );
		$map  = OwnershipProof::restamp( $block_map, $translation->post_title, $translation->post_content, $translation->post_excerpt );

		// The composition's map names blocks only.
		if ( null !== $saved ) {
			foreach ( [ PersonBlocks::PART_TITLE => $translation->post_title, PersonBlocks::PART_EXCERPT => $translation->post_excerpt ] as $kind => $text ) {
				if ( '' !== $text ) {
					$map[] = [ $created ? $kind : PersonBlocks::MARK, PersonBlocks::part_own( $kind, $text ) ];
				}
			}
		}

		return self::record_state(
			$translation->ID,
			$source->ID,
			$language_id,
			$base_id,
			[
				'how'                     => self::HOW_FILLED,
				'base_quality'            => self::QUALITY_EXACT,
				'source_hash'             => Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ),
				'fields_hash'             => Store::fields_digest( $source_values ),
				'translation_hash'        => $hash,
				'translation_fields_hash' => Store::digest_for_keys( $keys, $target_values ),
				'complete'                => $complete ? 1 : 0,
				'fields_owned'            => Store::owned_hashes( $written ),
				'block_map'               => $map,
				self::WRITER              => null !== $saved && Store::content_hash( $saved['post_title'], $saved['post_content'], $saved['post_excerpt'] ) === $hash && self::still_written( $translation->ID, $saved ),
			]
		);
	}

	/**
	 * Record a resync write's state (its intent stays unless $finish). The caller has read the translation back.
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language.
	 * @param int                  $base_id        The base the write establishes.
	 * @param array<string, mixed> $values         source_hash, fields_hash, translation_hash, translation_fields_hash, complete, fields_owned (hashes), fields_unknown, block_map, how (applied | unchanged), base_quality, prev_base_id.
	 * @param bool                 $finish         Whether this write finishes the row's intent.
	 * @return int State row id, 0 when nothing was recorded.
	 */
	public static function after_write( int $translation_id, int $source_id, int $language_id, int $base_id, array $values, bool $finish = true ): int {
		if ( ! Store::available() || $base_id <= 0 ) {
			return 0;
		}

		$values = array_merge(
			[
				'how'          => self::HOW_APPLIED,
				'base_quality' => self::QUALITY_EXACT,
			],
			$values
		);

		return self::record_state( $translation_id, $source_id, $language_id, $base_id, $values, $finish );
	}

	/**
	 * The no-op form of after_write(): through RowCas over the observed row, its intent written back unchanged so it is
	 * guarded too.
	 *
	 * @param CasOwner             $owner          The target lock.
	 * @param CasSeen|null         $seen           The row as observed; null when observed absent.
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language.
	 * @param int                  $base_id        The base the no-op establishes.
	 * @param array<string, mixed> $values         As after_write().
	 * @return CasResult
	 */
	public static function after_write_cas( CasOwner $owner, ?CasSeen $seen, int $translation_id, int $source_id, int $language_id, int $base_id, array $values ): CasResult {
		if ( ! Store::available() || $base_id <= 0 ) {
			return new CasResult( CasResult::REFUSED, 'store' );
		}

		$values = array_merge(
			[
				'how'          => self::HOW_APPLIED,
				'base_quality' => self::QUALITY_EXACT,
			],
			$values
		);

		if ( null !== $seen ) {
			$values['intent']    = Scalar::str( $seen->value( 'intent' ) );
			$values['intent_at'] = $seen->value( 'intent_at' );
		}

		return self::record_state_cas( $owner, $seen, $translation_id, $source_id, $language_id, $base_id, $values );
	}

	/**
	 * Bootstrap: the source revision current at the translation's last text save; null when none is usable.
	 * With a bound, a revision over it is not read: null with $too_large set.
	 *
	 * @param \WP_Post $translation Translation.
	 * @param \WP_Post $source      Source, as it is now.
	 * @param int      $bound       Most text bytes the revision may hold; PHP_INT_MAX: no bound.
	 * @param bool     $too_large   Receives whether the revision was not read for its size.
	 * @param bool     $read_failed Receives whether a revision read failed: no base, and not a missing one.
	 * @param-out bool $too_large
	 * @param-out bool $read_failed
	 * @return array{revision_id: int, date_gmt: string, hash: string, equals_live: bool, title: string, content: string, excerpt: string}|null
	 */
	public static function bootstrap_base( \WP_Post $translation, \WP_Post $source, int $bound = PHP_INT_MAX, bool &$too_large = false, bool &$read_failed = false ): ?array {
		global $wpdb;

		$too_large   = false;
		$read_failed = false;
		$t_ref       = self::last_text_save( $translation );

		// Checked after each read: the next query clears last_error.
		if ( $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			$read_failed = true;

			return null;
		}

		$revision = self::source_revision_at( $source->ID, $t_ref );

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			$read_failed = true;

			return null;
		}

		if ( null === $revision ) {
			return null;
		}

		if ( PHP_INT_MAX !== $bound ) {
			$bytes = self::post_bytes( $revision['id'] );

			if ( null === $bytes ) {
				$read_failed = true;

				return null;
			}

			if ( PostReads::too_large( [ $revision['id'] => $bytes ], $revision['id'], $bound ) ) {
				$too_large = true;

				return null;
			}
		}

		$post = get_post( $revision['id'] );

		if ( ! $post instanceof \WP_Post ) {
			$read_failed = $wpdb instanceof \wpdb && '' !== $wpdb->last_error;

			return null;
		}

		$hash = Store::content_hash( $post->post_title, $post->post_content, $post->post_excerpt );

		return [
			'revision_id' => $revision['id'],
			'date_gmt'    => $revision['date_gmt'],
			'hash'        => $hash,
			'equals_live' => Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ) === $hash,
			'title'       => $post->post_title,
			'content'     => $post->post_content,
			'excerpt'     => $post->post_excerpt,
		];
	}

	/**
	 * The base row of a revision state (fields not read), found or inserted.
	 *
	 * @param int                                                                                    $source_id Source id.
	 * @param array{revision_id: int, hash: string, title: string, content: string, excerpt: string} $revision  A bootstrap_base() result.
	 * @return int Base id, 0 on failure.
	 */
	public static function revision_base( int $source_id, array $revision ): int {
		$repo  = new ResyncRepository();
		$id    = $repo->find_base( $source_id, $revision['hash'], '' );
		$claim = $id > 0 ? $repo->claim_base( $id ) : false;

		// A failed claim answers 0: the insert would answer the unclaimed row by its unique key.
		if ( false !== $claim ) {
			return true === $claim ? $id : 0;
		}

		$id = $repo->insert_base(
			[
				'source_id'   => $source_id,
				'source_hash' => $revision['hash'],
				'fields_hash' => '',
				'origin'      => self::ORIGIN_REVISION,
				'revision_id' => $revision['revision_id'],
				'title'       => $revision['title'],
				'content'     => $revision['content'],
				'excerpt'     => $revision['excerpt'],
				'fields'      => '',
			]
		);

		return $id > 0 ? $id : $repo->find_base( $source_id, $revision['hash'], '' );
	}

	/**
	 * Bootstrap equal to the live source: capture the base only; nothing is written, the flag and person marks stay.
	 *
	 * @param \WP_Post                                                                               $translation Translation.
	 * @param \WP_Post                                                                               $source      Source.
	 * @param int                                                                                    $language_id Language.
	 * @param array{revision_id: int, hash: string, title: string, content: string, excerpt: string} $revision    A bootstrap_base() result whose hash equals the live source.
	 * @param array<int, array<int, string>>                                                         $marks       The person marks the state keeps ({@see PersonBlocks::carry()}).
	 * @phpstan-param list<list<string>> $marks
	 * @return int State row id, 0 when nothing was recorded, READ_FAILED when the state or history read failed.
	 */
	public static function bootstrap( \WP_Post $translation, \WP_Post $source, int $language_id, array $revision, array $marks = [] ): int {
		$plan = self::bootstrap_plan( $translation, $source, $language_id, $revision, $marks );

		if ( ! is_array( $plan ) ) {
			return $plan ?? 0;
		}

		$base_id = Scalar::int( $plan['base_id'] );
		unset( $plan['base_id'] );

		return self::record_state( $translation->ID, $source->ID, $language_id, $base_id, $plan );
	}

	/**
	 * What bootstrap() writes, its base captured now.
	 *
	 * @param \WP_Post                                                                               $translation Translation.
	 * @param \WP_Post                                                                               $source      Source.
	 * @param int                                                                                    $language_id Language.
	 * @param array{revision_id: int, hash: string, title: string, content: string, excerpt: string} $revision    As bootstrap().
	 * @param array<int, array<int, string>>                                                         $marks       The person marks the state keeps.
	 * @phpstan-param list<list<string>> $marks
	 * @param array<string, mixed>|null                                                              $prior       The row observed ({@see self::carried_owned()}).
	 * @return array<string, mixed>|int|null Null when nothing can be recorded, READ_FAILED when the state or history read failed.
	 */
	private static function bootstrap_plan( \WP_Post $translation, \WP_Post $source, int $language_id, array $revision, array $marks, ?array $prior = null ): array|int|null {
		if ( ! Store::available() || '' === $translation->post_content ) {
			return null;
		}

		$marks = self::proven_map( $translation, $source, $language_id, $marks );

		if ( null === $marks ) {
			return self::READ_FAILED;
		}

		$owned = self::carried_owned( $prior, $language_id, $translation->ID );

		if ( null === $owned ) {
			return self::READ_FAILED;
		}

		$base_id = self::revision_base( $source->ID, $revision );

		if ( $base_id <= 0 ) {
			return null;
		}

		return [
			'base_id'          => $base_id,
			'how'              => self::HOW_BOOTSTRAP,
			'base_quality'     => self::QUALITY_REVISION,
			'source_hash'      => $revision['hash'],
			'fields_hash'      => '',
			'translation_hash' => Store::content_hash( $translation->post_title, $translation->post_content, $translation->post_excerpt ),
			'fields_owned'     => $owned,
			'block_map'        => $marks,
		];
	}

	/**
	 * Re-base a translation changed since its last sync: the state's base and the revision at its last text save
	 * compete (rebase_choice()). A revision winner is heuristic; a dry run stores no base row (base id 0). A revision
	 * over the bound, or whose compare would not fit the memory, does not compete.
	 *
	 * @param array<string, int|string> $state       The valid state row.
	 * @param array<string, mixed>      $document    Its base document.
	 * @param \WP_Post                  $translation Translation.
	 * @param \WP_Post                  $source      Source.
	 * @param bool                      $dry         Whether nothing may be written.
	 * @param int                       $bound       Most text bytes the revision may hold; PHP_INT_MAX: no bound.
	 * @param bool                      $read_failed Receives whether the revision read failed (the caller answers busy).
	 * @param-out bool $read_failed
	 * @phpstan-param StateRow $state
	 * @phpstan-param Document $document
	 * @return array{winner: string, base_id: int, quality: string, heuristic: bool, document: array<string, mixed>}
	 * @phpstan-return array{winner: string, base_id: int, quality: string, heuristic: bool, document: Document}
	 */
	public static function rebase( array $state, array $document, \WP_Post $translation, \WP_Post $source, bool $dry = false, int $bound = PHP_INT_MAX, bool &$read_failed = false ): array {
		$keep = [
			'winner'    => 'state',
			'base_id'   => $state['base_id'],
			'quality'   => $state['base_quality'],
			'heuristic' => false,
			'document'  => $document,
		];

		$too_large = false;
		$revision  = self::bootstrap_base( $translation, $source, $bound, $too_large, $read_failed );

		if ( null === $revision || $revision['hash'] === $state['source_hash'] ) {
			return $keep;
		}

		if ( ! Engine::scan_fits( $document['content'], $translation->post_content, $revision['content'] ) ) {
			return $keep;
		}

		// Anchors only from a map sealed for this pair (no proof here: no history walk per rebase).
		$anchors         = OwnershipProof::anchors( $state, $state['language_id'] );
		$state_aligns    = self::aligns( $document['content'], $translation->post_content, $anchors, $source->post_type );
		$revision_aligns = self::aligns( $revision['content'], $translation->post_content, [], $source->post_type );
		$published       = ! in_array( $translation->post_status, [ 'draft', 'pending', 'auto-draft' ], true );
		$newer           = $revision['date_gmt'] > $state['synced_at'];

		if ( 'state' === self::rebase_choice( $state_aligns, $revision_aligns, $published, $newer ) ) {
			return $keep;
		}

		$base_id = $dry ? 0 : self::revision_base( $source->ID, $revision );

		if ( $base_id <= 0 && ! $dry ) {
			return $keep;
		}

		return [
			'winner'    => 'revision',
			'base_id'   => $base_id,
			'quality'   => self::QUALITY_REVISION,
			'heuristic' => true,
			'document'  => [
				'title'   => $revision['title'],
				'content' => $revision['content'],
				'excerpt' => $revision['excerpt'],
				'keys'    => [],
				'values'  => [],
			],
		];
	}

	/**
	 * Whether a base content aligns one to one with a translation content. False when either is unsupported or
	 * unreadable: an alignment of documents without units is no evidence.
	 *
	 * @param string       $base        Base content.
	 * @param string       $translation Translation content.
	 * @param array<mixed> $block_map   The block map of the last write.
	 * @param string       $post_type   Post type.
	 * @return bool
	 */
	public static function aligns( string $base, string $translation, array $block_map, string $post_type ): bool {
		$base_tree = BlockScanner::scan( $base );
		$tran_tree = BlockScanner::scan( $translation );

		if ( ! $base_tree->supported || ! $tran_tree->supported ) {
			return false;
		}

		$options = [ 'post_type' => $post_type ];
		$seg_b   = Segmenter::segment( $base_tree, $options );
		$seg_t   = Segmenter::segment( $tran_tree, $options );

		if ( $seg_b->error !== '' || $seg_t->error !== '' ) {
			return false;
		}

		return Aligner::align( $seg_b, $seg_t, $block_map )->one_to_one();
	}

	// ------------------------------------------------------------------
	// Area-1 capture.
	// ------------------------------------------------------------------

	/**
	 * `perflocale/machine_translation/before`: record the start.
	 *
	 * @param int $source_id Source post id.
	 * @return void
	 */
	public static function before_mt( int $source_id ): void {
		if ( $source_id > 0 ) {
			self::$started[ get_current_blog_id() ][ $source_id ] = time();
		}
	}

	/**
	 * `perflocale/machine_translation/failed`: forget the start, so a later `after` needs a new `before`.
	 *
	 * @param int $source_id Source post id.
	 * @return void
	 */
	public static function failed_mt( int $source_id ): void {
		$blog = get_current_blog_id();
		unset( self::$started[ $blog ][ $source_id ], self::$mt_keys[ $blog ][ $source_id ], self::$mt_values[ $blog ][ $source_id ] );
	}

	/**
	 * Keep the keys a started machine translation's meta step resolved, for the same call's capture.
	 *
	 * @param int           $source_id      Source post id.
	 * @param int           $translation_id Translation post id.
	 * @param array<string> $keys           The keys, as get_mt_meta_keys() returned them.
	 * @return void
	 */
	public static function note_mt_keys( int $source_id, int $translation_id, array $keys ): void {
		$blog = get_current_blog_id();

		if ( isset( self::$started[ $blog ][ $source_id ] ) && $translation_id > 0 ) {
			self::$mt_keys[ $blog ][ $source_id ] = [ $translation_id, array_values( array_map( 'strval', $keys ) ) ];
		}
	}

	/**
	 * Keep the hashes of the values a started machine translation's meta step wrote, for the same call's capture.
	 *
	 * @param int                   $source_id      Source post id.
	 * @param int                   $translation_id Translation post id.
	 * @param array<string, string> $values         Meta key => the value handed to the write (unslashed).
	 * @return void
	 */
	public static function note_mt_values( int $source_id, int $translation_id, array $values ): void {
		$blog = get_current_blog_id();

		if ( isset( self::$started[ $blog ][ $source_id ] ) && $translation_id > 0 ) {
			self::$mt_values[ $blog ][ $source_id ] = [ $translation_id, Store::owned_hashes( $values ) ];
		}
	}

	/**
	 * Watch the next save of a post: $bytes receives the unslashed text and the modified time core's UPDATE carries (the
	 * first pre_post_update's data), never a read-back. Returns the remover.
	 *
	 * @param int                        $post_id Post id.
	 * @param array<string, string>|null $bytes   Set to the row's text and post_modified_gmt; null when not seen.
	 * @phpstan-param-out Written|null $bytes
	 * @return \Closure(): void
	 */
	public static function watch_write( int $post_id, ?array &$bytes ): \Closure {
		$bytes = null;
		$seen  = false;
		$watch = static function ( $id, $data = null ) use ( $post_id, &$bytes, &$seen ): void {
			if ( $seen || ! is_numeric( $id ) || (int) $id !== $post_id ) {
				return;
			}

			$seen = true;

			if ( is_array( $data ) && is_string( $data['post_title'] ?? null ) && is_string( $data['post_content'] ?? null ) && is_string( $data['post_excerpt'] ?? null ) && is_string( $data['post_modified_gmt'] ?? null ) ) {
				$bytes = [
					'post_title'        => $data['post_title'],
					'post_content'      => $data['post_content'],
					'post_excerpt'      => $data['post_excerpt'],
					'post_modified_gmt' => $data['post_modified_gmt'],
				];
			}
		};

		add_action( 'pre_post_update', $watch, PHP_INT_MAX, 2 );

		return static function () use ( $watch ): void {
			remove_action( 'pre_post_update', $watch, PHP_INT_MAX );
		};
	}

	/**
	 * Whether the stored row still is the one a call's save wrote: same text, and no save since (its modified time). Read
	 * past every cache; a failed read is no.
	 *
	 * @param int                   $translation_id Translation id.
	 * @param array<string, string> $written        {@see self::watch_write()}.
	 * @phpstan-param Written $written
	 * @return bool
	 */
	private static function still_written( int $translation_id, array $written ): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have saved it.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_content, post_excerpt, post_modified_gmt FROM %i WHERE ID = %d', $wpdb->posts, $translation_id ), ARRAY_A );

		return '' === $wpdb->last_error && $row === $written;
	}

	/**
	 * `perflocale/machine_translation/after`: capture the translated source as the base, when the call started
	 * through `before` and the source still has the bytes it read. Owned fields only for a translation the call
	 * created (a filled stub may hold a person's values), and only the values the call wrote or the source's own.
	 *
	 * @param int           $source_id   Source post id.
	 * @param array<mixed>  $result      The call's result (`post_id` = the translation, `created` whether the call inserted it).
	 * @param string        $target_lang Target language slug.
	 * @param \WP_Post|null $source      The source as the call read it.
	 * @param array<string, string>|null $written The row the call's save wrote ({@see self::watch_write()}); null: no writer seal.
	 * @phpstan-param Written|null $written
	 * @return int State row id; 0 when nothing was captured, it waits in an open batch, or its commit failed.
	 */
	public static function after_mt( int $source_id, array $result, string $target_lang, ?\WP_Post $source, ?array $written = null ): int {
		$capture = self::mt_capture( $source_id, $result, $target_lang, $source, $written );

		if ( null === $capture ) {
			return 0;
		}

		if ( self::$batch_depth > 0 ) {
			self::queue_capture( $capture );

			return 0;
		}

		return self::write_captures( [ $capture ] )[0] ?? 0;
	}

	/**
	 * The map a capture records: slots the call wrote are the machine's, the kept ones are judged by the proof of the
	 * state. Null when the state or history read failed (nothing recorded).
	 *
	 * @param \WP_Post           $translation The translation.
	 * @param \WP_Post           $source      The source.
	 * @param int                $language_id The translation's language.
	 * @param array<int, string> $kept        The slots (title, content, excerpt) the call did not write.
	 * @return list<list<string>>|null
	 */
	private static function capture_map( \WP_Post $translation, \WP_Post $source, int $language_id, array $kept ): ?array {
		global $wpdb;

		$live    = OwnershipProof::live( $translation, $source );
		$written = array_values( array_diff( [ 'title', 'content', 'excerpt' ], $kept ) );

		$parallel = in_array( 'content', $written, true ) ? OwnershipProof::parallel_origins( $source->post_content, $translation->post_content ) : [];

		if ( [] === $kept ) {
			return OwnershipProof::record_map( null, $live, $language_id, $written, [], $parallel );
		}

		$state = ( new ResyncRepository() )->state( $translation->ID );

		if ( $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			return null;
		}

		$proof   = OwnershipProof::prove( $state, $language_id, $live, OwnershipProof::history( $translation->ID ) );
		$origins = in_array( 'content', $written, true ) ? $parallel : OwnershipProof::recorded_origins( $proof, $state, Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ), $translation->post_content );

		return Proof::FAILED === $proof->status ? null : OwnershipProof::record_map( $proof, $live, $language_id, $written, [], $origins );
	}

	/**
	 * The reads of after_mt(): the capture to write, or null.
	 *
	 * @param int           $source_id   Source post id.
	 * @param array<mixed>  $result      The call's result.
	 * @param string        $target_lang Target language slug.
	 * @param \WP_Post|null $source      The source as the call read it.
	 * @param array<string, string>|null $written See after_mt().
	 * @phpstan-param Written|null $written
	 * @return array<string, mixed>|null
	 * @phpstan-return Capture|null
	 */
	private static function mt_capture( int $source_id, array $result, string $target_lang, ?\WP_Post $source, ?array $written ): ?array {
		$blog  = get_current_blog_id();
		$start = self::$started[ $blog ][ $source_id ] ?? 0;
		$noted = self::$mt_keys[ $blog ][ $source_id ] ?? null;
		$wrote = self::$mt_values[ $blog ][ $source_id ] ?? null;
		unset( self::$started[ $blog ][ $source_id ], self::$mt_keys[ $blog ][ $source_id ], self::$mt_values[ $blog ][ $source_id ] );

		if ( 0 === $start || ! Store::available() ) {
			return null;
		}

		$translation_id = Scalar::int( $result['post_id'] ?? 0 );

		if ( $translation_id <= 0 || isset( self::$filled[ $blog ][ $translation_id ] ) ) {
			return null;
		}

		$translation = get_post( $translation_id );

		if ( ! $translation instanceof \WP_Post || '' === $translation->post_content ) {
			return null;
		}

		wp_cache_delete( $source_id, 'posts' );
		$live = get_post( $source_id );

		if ( ! $live instanceof \WP_Post ) {
			return null;
		}

		$snapshot = $source instanceof \WP_Post && $source->ID === $source_id ? $source : $live;

		if ( Store::content_hash( $live->post_title, $live->post_content, $live->post_excerpt ) !== Store::content_hash( $snapshot->post_title, $snapshot->post_content, $snapshot->post_excerpt ) ) {
			return null;
		}

		$language = \PerfLocale\Plugin::get_instance()->lang_repo()->find_by_slug( $target_lang );

		$language_id = null === $language ? 0 : Scalar::int( Scalar::prop( $language, 'id' ) );

		if ( $language_id <= 0 ) {
			return null;
		}

		$keys          = null !== $noted && $noted[0] === $translation_id ? $noted[1] : self::field_keys( $snapshot, $translation_id );
		$source_values = PostTarget::field_values( $source_id, $keys );
		$target_values = PostTarget::field_values( $translation_id, $keys );
		$created       = ! empty( $result['created'] );
		$queued        = [];
		$wrote         = null !== $wrote && $wrote[0] === $translation_id ? $wrote[1] : [];

		// Owned: the values this call wrote, as written (a person may have saved over one since: then the hash proves it), in a
		// created translation also the source's own where the call wrote none. An existing one keeps what its state proved.
		$state   = $created ? null : ( new ResyncRepository() )->state_read( $translation_id );
		$carried = false === $state ? null : self::carried_owned( $state[0] ?? null, $language_id, $translation_id );

		if ( null === $carried ) {
			return null;
		}

		$copied = array_filter(
			$created ? Store::owned_hashes( $target_values ) : [],
			static fn( string|int $key ): bool => ( $source_values[ $key ] ?? null ) === $target_values[ $key ],
			ARRAY_FILTER_USE_KEY
		);
		$owned  = self::owned_map( $carried, $wrote + $copied );

		// `kept` lists the slots the call did not write; a kept content records a confirmation.
		$slots = array_values( array_intersect( [ 'title', 'content', 'excerpt' ], Scalar::strings( (array) ( $result['kept'] ?? [] ) ) ) );
		$kept  = in_array( 'content', $slots, true );
		$marks = self::capture_map( $translation, $snapshot, $language_id, $slots );

		if ( null === $marks ) {
			return null;
		}

		foreach ( self::$batch as $held ) {
			if ( $held['blog'] === $blog ) {
				$queued[ self::base_key( $held['row'] ) ] = $held['base_id'];
			}
		}

		$base = self::find_or_prepare_base( new ResyncRepository(), $snapshot, $source_values, $queued );

		return [
			'blog'           => $blog,
			'translation_id' => $translation_id,
			'source_id'      => $source_id,
			'language_id'    => $language_id,
			'base_id'        => $base['id'],
			'row'            => $base['row'],
			'created'        => $created,
			// A slot the call kept may hold a person's text: no writer seal.
			'written'        => [] === $slots ? $written : null,
			'values'         => [
				'how'                     => $kept ? self::HOW_CONFIRMED : self::HOW_CAPTURED,
				'base_quality'            => self::QUALITY_EXACT,
				'source_hash'             => $base['row']['source_hash'],
				'fields_hash'             => Store::fields_digest( $source_values ),
				'translation_hash'        => Store::content_hash( $translation->post_title, $translation->post_content, $translation->post_excerpt ),
				'translation_fields_hash' => Store::digest_for_keys( $keys, $target_values ),
				'fields_owned'            => $owned,
				'block_map'               => $marks,
			],
		];
	}

	/**
	 * Write area-1 captures of the current blog in one transaction (opened after the reads, so a base a concurrent
	 * capture inserted is seen). Stops at the first failed statement and rolls back: on SQLite a failed statement
	 * ends the transaction and later writes would commit alone. A lost connection fails the batch (end_writes()).
	 *
	 * @param list<array<string, mixed>> $captures Captures, in order.
	 * @phpstan-param list<Capture> $captures
	 * @return list<int> Per capture its state row id or 0; all 0 when a statement or the commit failed.
	 */
	private static function write_captures( array $captures ): array {
		global $wpdb;

		$ids = array_fill( 0, count( $captures ), 0 );

		// Queued while on, written only while still on: read past every cache; unreadable writes nothing.
		if ( true !== \PerfLocale\Util\ResyncSwitch::fresh() ) {
			return $ids;
		}

		// The writer seal only for the row the call wrote, checked now: a capture may have waited in a batch.
		foreach ( $captures as $i => $capture ) {
			$written = $capture['written'] ?? null;

			if ( null !== $written && self::still_written( $capture['translation_id'], $written ) ) {
				$captures[ $i ]['values'][ self::WRITER ] = Store::content_hash( $written['post_title'], $written['post_content'], $written['post_excerpt'] ) === $capture['values']['translation_hash'];
			}
		}

		$repo   = new ResyncRepository();
		$begun  = $repo->begin_writes();
		$own    = ResyncRepository::WRITES_STARTED === $begun;
		$failed = static fn (): bool => $wpdb instanceof \wpdb && '' !== $wpdb->last_error;
		$abort  = static function () use ( $repo, $own, $captures ): array {
			if ( $own ) {
				$repo->abort_writes();
			}

			return array_fill( 0, count( $captures ), 0 );
		};

		// A failed START TRANSACTION is no transaction to join: write nothing.
		if ( ResyncRepository::WRITES_FAILED === $begun ) {
			return $ids;
		}

		// One lock order for concurrent batches (crossing orders deadlocked): new bases by key, base touches by id
		// in one statement, states by translation id.
		$new = [];

		foreach ( $captures as $capture ) {
			if ( 0 === $capture['base_id'] ) {
				$new[ self::base_key( $capture['row'] ) ] = $capture['row'];
			}
		}

		uasort( $new, static fn ( array $a, array $b ): int => [ $a['source_id'], $a['source_hash'], $a['fields_hash'] ] <=> [ $b['source_id'], $b['source_hash'], $b['fields_hash'] ] );

		$inserted = [];

		foreach ( $new as $key => $row ) {
			$inserted[ $key ] = self::insert_base_row( $repo, $row );

			if ( 0 === $inserted[ $key ] && $failed() ) {
				return $abort();
			}
		}

		$bases = [];
		$touch = [];
		$reads = [];

		foreach ( $captures as $i => $capture ) {
			// A base whose claim failed is not recorded.
			if ( $capture['base_id'] < 0 ) {
				$bases[ $i ] = 0;
				continue;
			}

			$bases[ $i ] = $capture['base_id'] > 0 ? $capture['base_id'] : $inserted[ self::base_key( $capture['row'] ) ];

			// A capture of a new translation touches only a base it reuses; any other its row's old and new bases.
			if ( ! $capture['created'] ) {
				$touch[] = $bases[ $i ];
				$touch[] = Scalar::int( $capture['values']['prev_base_id'] ?? 0 );
				$reads[] = $capture['translation_id'];
			} elseif ( $capture['base_id'] > 0 ) {
				$touch[] = $capture['base_id'];
			}
		}

		$current = $repo->state_bases( $reads );

		if ( null === $current || $repo->touch_bases( array_merge( $touch, $current ) ) < 0 ) {
			return $abort();
		}

		$order = array_keys( $captures );
		usort( $order, static fn ( int $a, int $b ): int => [ $captures[ $a ]['translation_id'], $a ] <=> [ $captures[ $b ]['translation_id'], $b ] );

		foreach ( $order as $i ) {
			$capture = $captures[ $i ];

			if ( $bases[ $i ] <= 0 ) {
				continue;
			}

			$ids[ $i ] = self::record_state( $capture['translation_id'], $capture['source_id'], $capture['language_id'], $bases[ $i ], $capture['values'], false, [] );

			if ( 0 === $ids[ $i ] && $failed() ) {
				return $abort();
			}
		}

		if ( $own && ! $repo->end_writes() ) {
			return array_fill( 0, count( $captures ), 0 );
		}

		return array_values( $ids );
	}

	/**
	 * Open a (nestable) capture batch: captures wait and commit together, once per batch instead of once per post.
	 * Pairs a dying process never wrote are confirmed or bootstrapped later, like any pair never captured.
	 *
	 * @return void
	 */
	public static function begin_capture_batch(): void {
		++self::$batch_depth;

		if ( ! self::$batch_shutdown ) {
			self::$batch_shutdown = true;
			register_shutdown_function( [ self::class, 'end_all_capture_batches' ] );
		}
	}

	/**
	 * Close a capture batch; the outermost one writes what the batch holds.
	 *
	 * @return void
	 */
	public static function end_capture_batch(): void {
		if ( self::$batch_depth <= 0 ) {
			return;
		}

		--self::$batch_depth;

		if ( 0 === self::$batch_depth ) {
			self::flush_captures();
		}
	}

	/**
	 * Shutdown function: close every open capture batch and write what it holds.
	 *
	 * @return void
	 */
	public static function end_all_capture_batches(): void {
		self::$batch_depth = 0;
		self::flush_captures();
	}

	/**
	 * Add a capture to the open batch; flush first for another blog, after when full or too old.
	 *
	 * @param array<string, mixed> $capture Capture.
	 * @phpstan-param Capture $capture
	 * @return void
	 */
	private static function queue_capture( array $capture ): void {
		if ( [] !== self::$batch && self::$batch[0]['blog'] !== $capture['blog'] ) {
			self::flush_captures();
		}

		if ( [] === self::$batch ) {
			self::$batch_since = microtime( true );
		}

		self::$batch[] = $capture;

		if ( count( self::$batch ) >= self::BATCH_MAX || microtime( true ) - self::$batch_since >= self::BATCH_SECONDS ) {
			self::flush_captures();
		}
	}

	/**
	 * Write the captures the batch holds, on their blog.
	 *
	 * @return int The state rows recorded.
	 */
	public static function flush_captures(): int {
		$captures          = self::$batch;
		self::$batch       = [];
		self::$batch_since = 0.0;

		if ( [] === $captures ) {
			return 0;
		}

		$blog   = $captures[0]['blog'];
		$switch = is_multisite() && get_current_blog_id() !== $blog;

		if ( $switch ) {
			switch_to_blog( $blog );
		}

		try {
			return count( array_filter( self::write_captures( $captures ) ) );
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	// ------------------------------------------------------------------
	// Write-ahead intents and the reconciler.
	// ------------------------------------------------------------------

	/**
	 * Store the intent of a write about to happen (a new row has base 0 and is no state).
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $source_id      Source id.
	 * @param int                  $language_id    Language.
	 * @param array<string, mixed> $intent         Intent (keys: docs-ai SyncRecorder::begin_intent); its `id` is replaced. No user id: a reconciled change is decided by 0.
	 * @return string The intent id, '' on failure or while the row holds another intent.
	 */
	public static function begin_intent( int $translation_id, int $source_id, int $language_id, array $intent ): string {
		if ( ! Store::available() ) {
			return '';
		}

		// A fresh id per call, so the row read back holds this call's intent only when this call wrote it.
		$intent['id'] = wp_generate_uuid4();

		if ( ! self::intent_valid( $intent ) ) {
			return '';
		}

		$json = self::encode_intent( $intent );

		if ( null === $json ) {
			return '';
		}

		$id = ( new ResyncRepository() )->upsert_state(
			$translation_id,
			[
				'source_id'   => $source_id,
				'language_id' => $language_id,
				'intent'      => $json,
				'intent_at'   => ResyncRepository::now(),
			],
			true
		);

		return $id > 0 ? $intent['id'] : '';
	}

	/**
	 * The stored form of an intent. `post_written` and `post_writing` lead, unset, so the writer can set each hash
	 * by its position (ResyncRepository::INTENT_OPEN_WRITING); `id` is the last key (the marks' top-level id test).
	 * ASCII-only JSON, so a utf8mb3 table stores it.
	 *
	 * @param array<string, mixed> $intent Intent.
	 * @return string|null Null when it cannot be encoded.
	 */
	public static function encode_intent( array $intent ): ?string {
		if ( array_key_exists( 'post_written', $intent ) ) {
			$intent = [
				'post_written' => null,
				'post_writing' => null,
			] + $intent;
		}

		if ( array_key_exists( 'id', $intent ) ) {
			$id = $intent['id'];
			unset( $intent['id'] );
			$intent['id'] = $id;
		}

		return ResyncRepository::intent_json( $intent );
	}

	/**
	 * Store the stored post's hash in the writer's open intent, after the post write and before any meta write.
	 *
	 * @param int    $translation_id Translation id.
	 * @param string $intent_id      The writer's intent id.
	 * @param string $post_hash      Hash of the stored post.
	 * @return bool Whether the intent now holds it.
	 */
	public static function mark_post_written( int $translation_id, string $intent_id, string $post_hash ): bool {
		return ( new ResyncRepository() )->mark_post_written( $translation_id, $intent_id, $post_hash );
	}

	/**
	 * Store the hash of the post core's UPDATE carries in the writer's open intent, right before that UPDATE.
	 *
	 * @param int    $translation_id Translation id.
	 * @param string $intent_id      The writer's intent id.
	 * @param string $post_hash      Hash of the post being written.
	 * @return bool Whether the intent now holds it.
	 */
	public static function mark_post_writing( int $translation_id, string $intent_id, string $post_hash ): bool {
		return ( new ResyncRepository() )->mark_post_writing( $translation_id, $intent_id, $post_hash );
	}

	/**
	 * Mark an open intent as being put back, before anything is written, so a half-done put-back is finished by
	 * the reconciler, never recorded. An intent without `post_written` is not marked.
	 *
	 * @param int               $translation_id Translation id.
	 * @param string            $intent_id      The intent id.
	 * @param array<mixed>|null $to             The version to write back; null for the intent's own `previous`.
	 * @param string            $own_slug       The slug the write's own save left ('' none): its slug is put back over it.
	 * @return bool Whether the intent is now marked.
	 */
	public static function mark_restoring( int $translation_id, string $intent_id, ?array $to = null, string $own_slug = '' ): bool {
		$json = null === $to ? 'true' : wp_json_encode( $to, JSON_UNESCAPED_SLASHES );

		return is_string( $json ) && ( new ResyncRepository() )->mark_restoring( $translation_id, $intent_id, $json, $own_slug );
	}

	/**
	 * Clear a translation's intent (recorded, or never happened), only the one with `$intent_id`.
	 *
	 * @param int    $translation_id Translation id.
	 * @param string $intent_id      The intent to clear.
	 * @return void
	 */
	public static function clear_intent( int $translation_id, string $intent_id ): void {
		( new ResyncRepository() )->clear_intent( $translation_id, $intent_id );
	}

	/**
	 * Put a translation back from a stored `previous` while holding its Outdated flag (the write moves the post's
	 * hash and the detector's clear must not run). A missed-schedule text is not written: core would publish it.
	 * Post and fields are compare-and-set writes; a row changed since answers PostTarget::ROW_MOVED.
	 *
	 * @param int                             $translation_id Translation id.
	 * @param array<mixed>                    $previous       The stored previous version.
	 * @param array<int, string>              $keep           Keys not written back.
	 * @param callable|null                   $after_post     See PostTarget::write().
	 * @param callable|null                   $at_update      See PostTarget::write(): lock renewal right before the post UPDATE.
	 * @param string|null                     $row_digest     Row digest read before the caller's plan read ('' unreadable); null: read now.
	 * @param array<string, string|null>|null $expected       Per field the value read under the lock, null for no row; null: read at the write.
	 * @return string '' on success, else the reason.
	 */
	public static function put_back( int $translation_id, array $previous, array $keep = [], ?callable $after_post = null, ?callable $at_update = null, ?string $row_digest = null, ?array $expected = null ): string {
		if ( [] !== $keep && is_array( $previous['meta'] ?? null ) ) {
			foreach ( $keep as $key ) {
				unset( $previous['meta'][ $key ] );
			}
		}

		unset( $previous['expected'] );

		if ( null !== $expected ) {
			$previous['expected'] = $expected;
		}

		$post = get_post( $translation_id );
		$text = is_string( $previous['post_title'] ?? null ) || is_string( $previous['post_content'] ?? null ) || is_string( $previous['post_excerpt'] ?? null );

		if ( $text && $post instanceof \WP_Post && PostTarget::missed_schedule( $post ) ) {
			return __( 'The translation is scheduled and its date has passed or is less than two minutes away; it is not written until it is published.', 'perflocale' );
		}

		$previous['row_digest'] = $row_digest ?? PostTarget::row_digest( $translation_id ) ?? '';

		ContentChangeDetector::hold_flag( $translation_id );

		try {
			$result = ChangeService::writing( static fn (): string => PostTarget::write( $translation_id, $previous, true, $after_post, null, $at_update ), $translation_id );
		} finally {
			ContentChangeDetector::release_flag( $translation_id );
		}

		return is_string( $result ) ? $result : '';
	}

	/**
	 * Reconcile stale intents (crashed writes), oldest first, each under its target lock. With `$rotate` the batch
	 * resumes after the last one tried: an intent whose repair keeps failing would otherwise starve all others.
	 *
	 * @param callable $in_time Whether another reconcile may run.
	 * @param int      $batch   Intents read.
	 * @param bool     $rotate  Continue after the last intent an earlier run tried.
	 * @return bool False when the time ran out or a read failed (the resume point stays).
	 */
	public static function reconcile_stale( callable $in_time, int $batch, bool $rotate = false ): bool {
		$repo  = new ResyncRepository();
		$ttl   = 0;
		$after = $rotate ? Scalar::str( get_option( self::STALE_AFTER_OPTION, '' ) ) : '';
		$at    = '';
		$id    = 0;

		if ( '' !== $after && 2 === count( explode( '|', $after ) ) ) {
			[ $at, $raw ] = explode( '|', $after );
			$id           = Scalar::int( $raw );
		}

		$rows = $repo->stale_intents( self::stale_cutoff(), $batch, $at, $id );

		if ( [] === $rows && '' !== $at ) {
			// Past the last stale intent: start over.
			$rows = $repo->stale_intents( self::stale_cutoff(), $batch );
		}

		if ( null === $rows ) {
			return false;
		}

		$last = null;

		foreach ( $rows as $row ) {
			if ( ! $in_time() ) {
				if ( $rotate && null !== $last ) {
					update_option( self::STALE_AFTER_OPTION, $last[1] . '|' . $last[2], false );
				}

				return false;
			}

			if ( 0 === $ttl ) {
				$ttl = ChangeService::target_lock_ttl();
			}

			self::reconcile( $row[0], $ttl );
			$last = $row;
		}

		if ( $rotate && null !== $last && count( $rows ) >= $batch ) {
			update_option( self::STALE_AFTER_OPTION, $last[1] . '|' . $last[2], false );
		} elseif ( $rotate && '' !== $after ) {
			delete_option( self::STALE_AFTER_OPTION );
		}

		return true;
	}

	/**
	 * Counts of open intents: fresh (a write in progress) and stale (a crashed write not repaired yet).
	 *
	 * @return array{fresh: int, stale: int}|null Null when the read failed.
	 */
	public static function open_intents(): ?array {
		return ( new ResyncRepository() )->open_intents( self::stale_cutoff() );
	}

	/**
	 * The time before which an intent is stale (GMT).
	 *
	 * @return string
	 */
	private static function stale_cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', time() - self::INTENT_STALE_SECONDS );
	}

	/**
	 * Reconcile an unfinished intent under the target lock.
	 *
	 * @param int $translation_id Translation id.
	 * @param int $ttl            The lock TTL, 0 to read it.
	 * @return string The outcome (none when the row holds no intent, busy when the lock is held or was lost).
	 */
	public static function reconcile( int $translation_id, int $ttl = 0 ): string {
		if ( ! Store::available() ) {
			return 'none';
		}

		$read = ( new ResyncRepository() )->state_read( $translation_id );

		if ( false === $read ) {
			return 'failed';
		}

		if ( null === $read || '' === $read[0]['intent'] ) {
			return 'none';
		}

		$state  = $read[0];
		$ttl    = $ttl > 0 ? $ttl : ChangeService::target_lock_ttl();
		$result = Lock::with(
			ChangeService::lock_name( 'post', $translation_id, $state['language_id'] ),
			$ttl,
			static fn (): string => self::reconcile_locked( $translation_id, $ttl )
		);

		return is_string( $result ) ? $result : 'busy';
	}

	/**
	 * Reconcile an unfinished intent under the caller's target lock. A failed put-back keeps the intent, so a
	 * half-written translation never loses its crash record; a lock taken over mid-put-back stops it (`busy`).
	 *
	 * @param int $translation_id Translation id.
	 * @param int $ttl            The TTL the caller took the target lock with; 0: no renewal.
	 * @return string finished | recorded | cleared | put_back | trashed | failed | busy | gone | none | invalid
	 */
	public static function reconcile_locked( int $translation_id, int $ttl = 0 ): string {
		return self::reconcile_pass( $translation_id, $ttl, true );
	}

	/**
	 * The reconciler's target lock for a RowCas write (renewed right before it; 0: the target TTL).
	 *
	 * @param int $translation_id Translation id.
	 * @param int $language_id    Language id.
	 * @param int $ttl            The TTL the caller took the lock with.
	 * @return CasOwner
	 */
	private static function reconcile_owner( int $translation_id, int $language_id, int $ttl ): CasOwner {
		return CasOwner::target( ChangeService::lock_name( 'post', $translation_id, $language_id ), $ttl > 0 ? $ttl : ChangeService::target_lock_ttl() );
	}

	/**
	 * One reconcile. A put-back refused because the row changed is planned once more (`$replan`); a second refusal
	 * leaves the intent for the next reconcile.
	 *
	 * @param int  $translation_id Translation id.
	 * @param int  $ttl            The TTL the caller took the target lock with; 0: no renewal.
	 * @param bool $replan         Whether a refused put-back is planned once more.
	 * @return string See reconcile_locked().
	 */
	private static function reconcile_pass( int $translation_id, int $ttl, bool $replan ): string {
		// A read inside a transaction may be its snapshot, not the latest row: never decided from.
		if ( ResyncRepository::in_writes() ) {
			ChangeService::log( sprintf( 'translation %d was not repaired inside a transaction; its intent stands.', $translation_id ) );

			return 'failed';
		}

		$repo = new ResyncRepository();
		$read = $repo->state_read( $translation_id );

		if ( false === $read ) {
			return 'failed';
		}

		if ( null === $read || '' === $read[0]['intent'] ) {
			return 'none';
		}

		$state     = $read[0];
		$intent    = PendingChangeRepository::decode( $state['intent'] );
		$usable    = null !== ResyncRepository::usable( $state['intent'] );
		$intent_id = Scalar::str( $intent['id'] ?? '' );

		// A Keep's intent concerns the state row only (KeepDecision loads on this path alone); cleared by its id.
		if ( $usable && ResyncRepository::id_ok( $intent_id ) && 'keep' === Scalar::str( $intent['kind'] ?? '' ) ) {
			return \PerfLocale\Automation\KeepDecision::reconcile_intent( $translation_id, $state['language_id'], $intent, $ttl );
		}

		// Not its writer's (a wrong shape, a duplicate key, a charset conversion, an id no mark names): cleared only while
		// the row holds the bytes read here.
		if ( ! self::intent_valid( $intent ) || ! $usable || ! ResyncRepository::id_ok( $intent_id ) ) {
			if ( ! $usable ) {
				ResyncRepository::unusable();
			}

			return match ( $repo->clear_read( $translation_id, $read[1], self::reconcile_owner( $translation_id, $state['language_id'], $ttl ) ) ) {
				'cleared'              => 'invalid',
				'changed', 'not_owner' => 'busy',
				default                => 'failed',
			};
		}

		$kind = Scalar::str( $intent['kind'] );

		// An intent stored by an earlier build (id first) matches no mark: its id is moved last, proven, or busy.
		if ( ! str_ends_with( $state['intent'], ResyncRepository::ID_HEAD . $intent_id . ResyncRepository::ID_END ) && null === $repo->id_last( $translation_id, $state['intent'], $intent_id, self::reconcile_owner( $translation_id, $state['language_id'], $ttl ) ) ) {
			return 'busy';
		}
		$keys      = Scalar::strings( $intent['keys'] ?? [] );
		$row       = PostTarget::row_read( $translation_id );
		$digest    = null === $row ? '' : $row['digest'];
		$read      = PostTarget::read_checked( $translation_id, $keys );
		$recorded  = self::intent_recorded( $intent, $translation_id, $state['language_id'] );

		// A failed read is neither "gone" nor "not recorded": the intent stands and nothing is written.
		if ( false === $read || null === $recorded ) {
			ChangeService::log( sprintf( 'translation %d or its change row could not be read for its repair; its intent stands.', $translation_id ) );

			return 'failed';
		}

		$plan     = self::reconcile_plan( $intent, null === $read ? null : self::live_of( $read ), $recorded );
		$previous = is_array( $intent['previous'] ?? null ) ? $intent['previous'] : [];
		$lost     = false;
		$renew    = $ttl > 0 ? ChangeService::renewal( $translation_id, $state['language_id'], $ttl, $lost ) : null;

		switch ( $plan ) {
			case 'finish':
				return self::finish_intent( $intent, $translation_id, $state ) ? 'finished' : 'failed';

			case 'record':
			case 'record_expected':
			case 'record_live':
				if ( 'record_live' === $plan && null !== $read && is_array( $intent['state'] ?? null ) && [] !== $intent['state'] ) {
					// Recorded as it stands, incomplete, so the Outdated flag stays for a translator.
					$intent['state'] = array_merge(
						$intent['state'],
						[
							'translation_hash'        => $read['hash'],
							'translation_fields_hash' => $read['digest'],
							'complete'                => 0,
						]
					);
				}

				// A written key still at its value before the write never got its update: recorded, not complete.
				if ( 'record_expected' === $plan && null !== $read && is_array( $intent['state'] ?? null ) && [] !== $intent['state'] && is_array( $intent['expected'] ?? null )
					&& [] !== self::unwritten_fields( self::meta_hashes( $previous['meta'] ?? [] ), self::hash_map( $intent['expected']['fields'] ?? [] ), $read['fields'] )
				) {
					$intent['state']['complete'] = 0;
				}

				if ( ! self::record_intent( $intent, $translation_id, $state['language_id'], self::result_of( $plan, $intent, $read ) ) && 'undo' !== $kind ) {
					$declined = self::declined( $kind, $plan, $translation_id, $intent_id, $previous, $renew, $lost, $digest, null === $read ? null : $read['fields'] );

					return PostTarget::ROW_MOVED === $declined ? self::row_moved( $translation_id, $ttl, $replan ) : $declined;
				}

				return self::finish_intent( $intent, $translation_id, $state ) ? 'recorded' : 'failed';

			case 'put_back':
				if ( [] !== $previous ) {
					self::mark_restoring( $translation_id, $intent_id );
					$error = self::put_back( $translation_id, self::reconciler_previous( $previous ), [], $renew, $renew, $digest, null === $read ? null : $read['fields'] );

					if ( $lost ) {
						return self::lost_lock( $translation_id );
					}

					if ( PostTarget::ROW_MOVED === $error ) {
						return self::row_moved( $translation_id, $ttl, $replan );
					}

					if ( '' !== $error ) {
						ChangeService::log( sprintf( 'translation %d could not be put back%s; its intent stands.', $translation_id, self::failed_reason( $error ) ) );

						return 'failed';
					}
				}

				self::clear_intent( $translation_id, $intent_id );

				return 'put_back';

			case 'restore':
				if ( null === $read ) {
					self::clear_intent( $translation_id, $intent_id );

					return 'gone';
				}

				$restore = self::restore_plan( $intent, self::live_of( $read ) );
				$version = self::reconciler_previous( $restore['to'] );

				if ( PostTarget::slug_restorable( $translation_id, $restore['to']['post_name'] ?? null, Scalar::str( $intent['own_slug'] ?? '' ), null === $row ? null : $row['post_name'] ) ) {
					$version['post_name'] = $restore['to']['post_name'];
				}

				if ( ! $restore['post'] ) {
					unset( $version['post_title'], $version['post_content'], $version['post_excerpt'] );
				}

				if ( [] !== $restore['to'] ) {
					$error = self::put_back( $translation_id, $version, $restore['keep'], $renew, $renew, $digest, $read['fields'] );

					if ( $lost ) {
						return self::lost_lock( $translation_id );
					}

					if ( PostTarget::ROW_MOVED === $error ) {
						return self::row_moved( $translation_id, $ttl, $replan );
					}

					if ( '' !== $error ) {
						ChangeService::log( sprintf( 'the put-back of translation %d could not be finished%s; its intent stands.', $translation_id, self::failed_reason( $error ) ) );

						return 'failed';
					}
				}

				self::clear_intent( $translation_id, $intent_id );

				return 'put_back';

			case 'finish_restore':
				if ( [] !== $previous ) {
					$error = self::put_back( $translation_id, self::reconciler_previous( $previous ), null === $read ? [] : self::undo_keep( $intent, self::live_of( $read ) ), $renew, $renew, $digest, null === $read ? null : $read['fields'] );

					if ( $lost ) {
						return self::lost_lock( $translation_id );
					}

					if ( PostTarget::ROW_MOVED === $error ) {
						return self::row_moved( $translation_id, $ttl, $replan );
					}

					if ( '' !== $error ) {
						ChangeService::log( sprintf( 'the undo of translation %d could not be finished%s; its intent stands.', $translation_id, self::failed_reason( $error ) ) );

						return 'failed';
					}
				}

				// The restore happened: record the row as reverted when it still can be; restore state and link either way.
				self::record_intent( $intent, $translation_id, $state['language_id'], self::result_of( 'record', $intent, PostTarget::read( $translation_id, $keys ) ) );

				return self::finish_intent( $intent, $translation_id, $state ) ? 'recorded' : 'failed';

			case 'trashed':
				self::clear_intent( $translation_id, $intent_id );

				return 'trashed';

			case 'gone':
				self::clear_intent( $translation_id, $intent_id );

				return 'gone';

			default:
				self::clear_intent( $translation_id, $intent_id );

				return 'cleared';
		}
	}

	/**
	 * A reconcile whose target lock was taken over mid-put-back: stop; the new owner finishes the intent.
	 *
	 * @param int $translation_id Translation id.
	 * @return string busy
	 */
	private static function lost_lock( int $translation_id ): string {
		ChangeService::log( sprintf( 'the repair of translation %d stopped after its post write: its target lock was taken over.', $translation_id ) );

		return 'busy';
	}

	/**
	 * The reason suffix for a failed put-back's log line.
	 *
	 * @param string $error The put-back's answer.
	 * @return string
	 */
	private static function failed_reason( string $error ): string {
		return PostTarget::ROW_UNREADABLE === $error ? ' (' . PostTarget::ROW_UNREADABLE . ')' : '';
	}

	/**
	 * A put-back the compare-and-set refused (nothing written): plan once more, then leave the intent.
	 *
	 * @param int  $translation_id Translation id.
	 * @param int  $ttl            The TTL the caller took the target lock with; 0: no renewal.
	 * @param bool $replan         Whether this reconcile may plan once more.
	 * @return string The outcome of the second plan, or failed.
	 */
	private static function row_moved( int $translation_id, int $ttl, bool $replan ): string {
		ChangeService::log( sprintf( 'the put-back of translation %d was not made: its row changed after the reconcile read it; %s.', $translation_id, $replan ? 'planned again from the row as it is now' : 'its intent stands for the next reconcile' ) );

		return $replan ? self::reconcile_pass( $translation_id, $ttl, false ) : 'failed';
	}

	/**
	 * The live read as the plan judges it.
	 *
	 * @param array<string, mixed> $read The live read.
	 * @phpstan-param LiveRead $read
	 * @return array<string, mixed>
	 * @phpstan-return Live
	 */
	private static function live_of( array $read ): array {
		return [
			'post_hash'       => $read['hash'],
			'fields_digest'   => $read['digest'],
			'fields'          => $read['fields'],
			'status'          => $read['status'],
			'missed_schedule' => PostTarget::missed_schedule( $read['post'] ),
		];
	}

	/**
	 * Result columns of a recorded intent: the live read, or for `record_expected` the expected result, so a
	 * person's save after the crash is seen and undo refuses.
	 *
	 * @param string                    $plan   The plan.
	 * @param array<mixed>              $intent Intent.
	 * @param array<string, mixed>|null $read   The live read.
	 * @phpstan-param LiveRead|null $read
	 * @return array<string, string> result_hash, result_status, result_modified, result_fields_hash.
	 */
	private static function result_of( string $plan, array $intent, ?array $read ): array {
		$expected = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];

		if ( 'record_expected' !== $plan && null !== $read ) {
			return [
				'result_hash'        => $read['hash'],
				'result_status'      => $read['status'],
				'result_modified'    => $read['modified'],
				'result_fields_hash' => $read['digest'],
			];
		}

		return [
			'result_hash'        => Scalar::str( $expected['post_hash'] ?? '' ),
			'result_status'      => null === $read ? '' : $read['status'],
			'result_modified'    => null === $read ? '' : $read['modified'],
			'result_fields_hash' => Scalar::str( $expected['fields_digest'] ?? '' ),
		];
	}

	/**
	 * A stored `previous` as the reconciler writes it back: text and fields only. A status or slug difference is a
	 * person's, except a slug the write's own save left (the restoring mark's `own_slug`, put back by the caller).
	 *
	 * @param array<mixed> $previous The stored previous version.
	 * @return array<mixed>
	 */
	private static function reconciler_previous( array $previous ): array {
		unset( $previous['post_status'], $previous['post_name'] );

		return $previous;
	}

	/**
	 * An intent that could not be recorded. An approve decided meanwhile: the decision stands, so a write that
	 * landed as expected is put back. An apply whose row could not be inserted keeps its intent.
	 *
	 * @param string                          $kind           apply or approve.
	 * @param string                          $plan           The plan that was recorded.
	 * @param int                             $translation_id Translation id.
	 * @param string                          $intent_id      The intent id.
	 * @param array<mixed>                    $previous       The stored previous version.
	 * @param \Closure|null                   $renew          The lock renewal after the post write, null for none.
	 * @param bool                            $lost           Set by `$renew` when the lock was lost.
	 * @param string                          $digest         The row digest read with the plan ('' unreadable).
	 * @param array<string, string|null>|null $fields         The fields read with the plan (the put-back's compare-and-set).
	 * @return string failed | put_back | cleared | busy | PostTarget::ROW_MOVED (refused, nothing written)
	 */
	private static function declined( string $kind, string $plan, int $translation_id, string $intent_id, array $previous, ?\Closure $renew, bool &$lost, string $digest, ?array $fields ): string {
		if ( 'apply' === $kind ) {
			ChangeService::log( sprintf( 'the applied row of translation %d could not be inserted; its intent stands.', $translation_id ) );

			return 'failed';
		}

		if ( 'record' === $plan && [] !== $previous ) {
			self::mark_restoring( $translation_id, $intent_id );
			$error = self::put_back( $translation_id, self::reconciler_previous( $previous ), [], $renew, $renew, $digest, $fields );

			if ( $lost ) {
				return self::lost_lock( $translation_id );
			}

			if ( PostTarget::ROW_MOVED === $error ) {
				return PostTarget::ROW_MOVED;
			}

			if ( '' !== $error ) {
				ChangeService::log( sprintf( 'translation %d could not be put back after its change was decided elsewhere%s; its intent stands.', $translation_id, self::failed_reason( $error ) ) );

				return 'failed';
			}

			self::clear_intent( $translation_id, $intent_id );

			return 'put_back';
		}

		self::clear_intent( $translation_id, $intent_id );

		return 'cleared';
	}

	/**
	 * Whether an intent's change is recorded already (apply: newest applied row has the intent id; approve: row
	 * applied; undo: row reverted).
	 *
	 * @param array<mixed> $intent         Intent.
	 * @param int          $translation_id Translation id.
	 * @param int          $language_id    Language.
	 * @return bool|null Null when the row could not be read.
	 */
	private static function intent_recorded( array $intent, int $translation_id, int $language_id ): ?bool {
		global $wpdb;

		$repo = new PendingChangeRepository();
		$kind = Scalar::str( $intent['kind'] ?? '' );

		// Null means no row or a failed read; the read ran last, so last_error tells which.
		$failed = static fn (): bool => $wpdb instanceof \wpdb && '' !== $wpdb->last_error;

		if ( 'apply' === $kind ) {
			$newest = $repo->newest_applied_narrow( 'post', $translation_id, $language_id );

			if ( null === $newest ) {
				return $failed() ? null : false;
			}

			$summary = PendingChangeRepository::decode( $newest['summary'] );

			return Scalar::str( $summary['intent'] ?? '' ) === Scalar::str( $intent['id'] ?? '' );
		}

		$row = $repo->find( Scalar::int( $intent['row_id'] ?? 0 ) );

		if ( null === $row ) {
			return $failed() ? null : false;
		}

		return 'approve' === $kind
			? PendingChangeRepository::STATUS_APPLIED === $row['status']
			: PendingChangeRepository::STATUS_REVERTED === $row['status'];
	}

	/**
	 * Record an intent's change, decided by 0: insert the applied row, or move its row. An applied row's summary
	 * gets, in the same statement, what the service's own finish writes (undo compares it).
	 *
	 * @param array<mixed>          $intent         Intent.
	 * @param int                   $translation_id Translation id.
	 * @param int                   $language_id    Language.
	 * @param array<string, string> $result         result_hash, result_status, result_modified, result_fields_hash.
	 * @return bool Whether the row was inserted or moved.
	 */
	private static function record_intent( array $intent, int $translation_id, int $language_id, array $result ): bool {
		$repo     = new PendingChangeRepository();
		$kind     = Scalar::str( $intent['kind'] ?? '' );
		$expected = is_array( $intent['expected'] ?? null ) ? $intent['expected'] : [];
		$applied  = [
			'intent'             => Scalar::str( $intent['id'] ?? '' ),
			'fields_written'     => Scalar::strings( $intent['written'] ?? [] ),
			'result_fields_hash' => Scalar::str( $result['result_fields_hash'] ?? ( $expected['fields_digest'] ?? '' ) ),
		];
		unset( $result['result_fields_hash'] );

		if ( 'apply' === $kind ) {
			$change = [];

			foreach ( is_array( $intent['change'] ?? null ) ? $intent['change'] : [] as $column => $value ) {
				if ( is_string( $column ) ) {
					$change[ $column ] = $value;
				}
			}

			$summary = array_merge( is_array( $change['summary'] ?? null ) ? $change['summary'] : PendingChangeRepository::decode( Scalar::str( $change['summary'] ?? '' ) ), $applied );

			return $repo->insert(
				array_merge(
					$change,
					$result,
					[
						'object_type' => 'post',
						'object_id'   => $translation_id,
						'language_id' => $language_id,
						'status'      => PendingChangeRepository::STATUS_APPLIED,
						'payload'     => '',
						'summary'     => $summary,
						'previous'    => is_array( $intent['previous'] ?? null ) ? $intent['previous'] : null,
						'decided_at'  => PendingChangeRepository::now(),
						'decided_by'  => 0,
					]
				)
			) > 0;
		}

		$row_id = Scalar::int( $intent['row_id'] ?? 0 );

		if ( 'approve' === $kind ) {
			$row     = $repo->find( $row_id );
			$summary = [];

			foreach ( null === $row ? [] : PendingChangeRepository::decode( $row['summary'] ) as $key => $value ) {
				if ( is_string( $key ) ) {
					$summary[ $key ] = $value;
				}
			}

			return $repo->transition(
				$row_id,
				PendingChangeRepository::STATUS_PENDING,
				PendingChangeRepository::STATUS_APPLIED,
				array_merge(
					$result,
					[
						'payload'    => '',
						'reason'     => 'approved',
						'previous'   => is_array( $intent['previous'] ?? null ) ? $intent['previous'] : null,
						'decided_by' => 0,
						'summary'    => array_merge( $summary, $applied ),
					]
				)
			);
		}

		return $repo->transition( $row_id, PendingChangeRepository::STATUS_APPLIED, PendingChangeRepository::STATUS_REVERTED, [ 'decided_by' => 0 ] );
	}

	/**
	 * Finish an intent: write (or for an undo restore) the state row and link, touch the bases, clear the intent.
	 * A failed state or link write keeps the intent for the next reconcile.
	 *
	 * @param array<mixed>              $intent         Intent.
	 * @param int                       $translation_id Translation id.
	 * @param array<string, int|string> $state          The state row holding the intent.
	 * @phpstan-param StateRow $state
	 * @return bool False when a write failed (the intent stands).
	 */
	private static function finish_intent( array $intent, int $translation_id, array $state ): bool {
		$repo = new ResyncRepository();
		$kind = Scalar::str( $intent['kind'] ?? '' );

		if ( 'undo' === $kind ) {
			$restore = $intent['restore_state'] ?? null;
			$link    = is_array( $intent['link'] ?? null ) ? $intent['link'] : [];

			return self::after_undo(
				$translation_id,
				$state['language_id'],
				is_array( $restore ) ? $restore : null,
				Scalar::str( $link['status'] ?? '' ),
				Scalar::str( $link['expect'] ?? '' ),
				Scalar::str( $intent['id'] ?? '' )
			);
		}

		$values = is_array( $intent['state'] ?? null ) ? $intent['state'] : [];

		if ( [] !== $values ) {
			$base_id = Scalar::int( $values['base_id'] ?? $state['base_id'] );
			unset( $values['base_id'], $values['source_id'], $values['language_id'], $values['intent'], $values['intent_at'], $values['synced_at'] );

			// Named columns only: the state write reads columns by name, so a numeric key never reached it.
			$values = array_merge( [ 'prev_base_id' => $state['base_id'] ], array_filter( $values, static fn ( int|string $column ): bool => is_string( $column ), ARRAY_FILTER_USE_KEY ) );

			// As a write: the intent ends after the flag is settled.
			if ( self::record_state( $translation_id, $state['source_id'], $state['language_id'], $base_id, $values, false ) <= 0 ) {
				ChangeService::log( sprintf( 'the state of translation %d could not be recorded; its intent stands.', $translation_id ) );

				return false;
			}

			$base = $base_id > 0 ? $repo->base( $base_id ) : null;
			$post = get_post( $translation_id );

			if ( null !== $base && $post instanceof \WP_Post ) {
				self::settle_flag( $translation_id, $state['language_id'], $state['source_id'], $base, ! empty( $values['complete'] ), Scalar::str( $intent['quality'] ?? $values['base_quality'] ?? '' ), $post->post_status );
			}

			self::clear_intent( $translation_id, Scalar::str( $intent['id'] ?? '' ) );
		} else {
			self::clear_intent( $translation_id, Scalar::str( $intent['id'] ?? '' ) );
		}

		$repo->touch_bases( array_merge( [ $state['base_id'], $state['prev_base_id'] ], array_map( [ Scalar::class, 'int' ], Scalar::strings( $intent['bases'] ?? [] ) ) ) );

		return true;
	}

	/**
	 * Whether a resync write clears the Outdated flag: complete, base not a revision guess, source fields unchanged.
	 *
	 * @param bool   $complete         The change's `complete`.
	 * @param string $base_quality     The change's base quality.
	 * @param string $source_digest    The source's live field digest.
	 * @param string $base_fields_hash The base's field digest.
	 * @return bool
	 */
	public static function clears_flag( bool $complete, string $base_quality, string $source_digest, string $base_fields_hash ): bool {
		return $complete && self::settles( $base_quality ) && $source_digest === $base_fields_hash;
	}

	/**
	 * Whether a write on a base of this quality may clear the Outdated flag: not on a revision guess or a "Start from now".
	 *
	 * @param string $base_quality The base quality.
	 * @return bool
	 */
	public static function settles( string $base_quality ): bool {
		return self::QUALITY_REVISION !== $base_quality && self::QUALITY_START !== $base_quality;
	}

	/**
	 * Settle the Outdated flag after a resync write: one UPDATE conditional on the source's content hash, run only
	 * when clears_flag() holds.
	 *
	 * @param int                       $translation_id Translation id.
	 * @param int                       $language_id    Language id.
	 * @param int                       $source_id      Source id.
	 * @param array<string, int|string> $base           The base the change was built on.
	 * @phpstan-param BaseRow $base
	 * @param bool                      $complete       The change's `complete`.
	 * @param string                    $base_quality   The change's base quality.
	 * @param string                    $status         The translation's post_status after the write.
	 * @return bool Whether the flag was cleared.
	 */
	public static function settle_flag( int $translation_id, int $language_id, int $source_id, array $base, bool $complete, string $base_quality, string $status ): bool {
		if ( ! $complete || ! self::settles( $base_quality ) ) {
			return false;
		}

		$keys = Store::decode_fields( Scalar::str( $base['fields'] ) )['keys'];

		if ( ! self::clears_flag( $complete, $base_quality, Store::fields_digest( PostTarget::field_values( $source_id, $keys ) ), Scalar::str( $base['fields_hash'] ) ) ) {
			return false;
		}

		if ( self::stale_mark_keeps_flag( $translation_id, $language_id ) ) {
			return false;
		}

		$new = 'publish' === $status ? \PerfLocale\Enum\TranslationStatus::Published->value : \PerfLocale\Enum\TranslationStatus::Empty->value;

		return ( new \PerfLocale\Database\Repository\TranslationGroupWrites( \PerfLocale\Plugin::get_instance()->cache() ) )->clear_needs_update_if_source( $translation_id, $language_id, $new, $source_id, Scalar::str( $base['source_hash'] ), self::legacy_hash( $base ) );
	}

	/**
	 * The legacy-formula hash of a base's source state; '' when the text is unreadable or not the base's state.
	 *
	 * @param array<string, mixed> $base Base row.
	 * @return string
	 */
	private static function legacy_hash( array $base ): string {
		$fields = self::base_fields( $base, null );

		if ( null === $fields ) {
			$revision = get_post( Scalar::int( $base['revision_id'] ?? 0 ) );
			$fields   = $revision instanceof \WP_Post && 'revision' === $revision->post_type
				? [
					'title'   => $revision->post_title,
					'content' => $revision->post_content,
					'excerpt' => $revision->post_excerpt,
				]
				: null;
		}

		if ( null === $fields || Store::content_hash( $fields['title'], $fields['content'], $fields['excerpt'] ) !== Scalar::str( $base['source_hash'] ?? '' ) ) {
			return '';
		}

		return StateHash::legacy_post( $fields['title'], $fields['content'], $fields['excerpt'] );
	}

	/**
	 * Whether stale-marked Sync Fields keep a translation's Outdated flag (until a person's save clears it).
	 * An unmarked translation costs one cached meta lookup.
	 *
	 * @param int $translation_id Translation id.
	 * @param int $language_id    Its language.
	 * @return bool
	 */
	public static function stale_mark_keeps_flag( int $translation_id, int $language_id ): bool {
		if ( ! metadata_exists( 'post', $translation_id, SyncMeta::SYNC_STALE_META ) ) {
			return false;
		}

		$link = \PerfLocale\Plugin::get_instance()->group_repo()->get_link_state( $translation_id, $language_id );

		return null !== $link && \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value === $link['status'] && ContentSync::keeps_needs_update( $translation_id );
	}

	/**
	 * After an undo: write the link status back (compare-and-set), restore or delete the state row, touch bases.
	 * A failed link or state write stops there and keeps the row's intent; a status changed meanwhile is no failure.
	 *
	 * @param int               $translation_id Translation id.
	 * @param int               $language_id    Language.
	 * @param array<mixed>|null $previous_state The state row the change replaced (without its intent), null when it had none.
	 * @param string            $link_status    The link status to write back ('' = leave).
	 * @param string            $expect_status  The link status the change left ('' = unconditional).
	 * @param string            $intent_id      The undo's own intent: a state row is deleted only while it holds it.
	 * @return bool False when a write failed.
	 */
	public static function after_undo( int $translation_id, int $language_id, ?array $previous_state, string $link_status, string $expect_status, string $intent_id ): bool {
		global $wpdb;

		if ( ! Store::available() ) {
			return false;
		}

		$repo    = new ResyncRepository();
		$current = $repo->state( $translation_id );
		$touch   = null === $current ? [] : [ $current['base_id'], $current['prev_base_id'] ];

		if ( '' !== $link_status ) {
			$linked = \PerfLocale\Plugin::get_instance()->group_repo()->update_link_status(
				$translation_id,
				$language_id,
				$link_status,
				'',
				ObjectType::Post,
				'' === $expect_status ? null : $expect_status
			);

			// False with no database error is a compare-and-set miss: the status another writer set stands.
			if ( ! $linked && $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
				ChangeService::log( sprintf( 'the link status of translation %d could not be written back after its undo; its intent stands.', $translation_id ) );

				return false;
			}
		}

		if ( null === $previous_state ) {
			if ( ! $repo->delete_state( $translation_id, $intent_id ) ) {
				return false;
			}
		} else {
			$values = array_intersect_key(
				$previous_state,
				array_flip( [ 'prev_base_id', 'source_hash', 'fields_hash', 'translation_hash', 'translation_fields_hash', 'how', 'base_quality', 'complete', 'fields_owned', 'fields_unknown', 'block_map' ] )
			);

			// An undo is a person's decision: the text it put back is not proven a machine write's any more.
			$values['block_map'] = OwnershipProof::plain_map( $previous_state ) ?? ( $values['block_map'] ?? '' );

			$restored = self::record_state(
				$translation_id,
				Scalar::int( $previous_state['source_id'] ?? ( $current['source_id'] ?? 0 ) ),
				Scalar::int( $previous_state['language_id'] ?? $language_id ),
				Scalar::int( $previous_state['base_id'] ?? 0 ),
				$values,
				true
			);

			if ( $restored <= 0 ) {
				return false;
			}

			$touch[] = Scalar::int( $previous_state['base_id'] ?? 0 );
			$touch[] = Scalar::int( $previous_state['prev_base_id'] ?? 0 );
		}

		$repo->touch_bases( $touch );

		return true;
	}

	// ------------------------------------------------------------------
	// Housekeeping.
	// ------------------------------------------------------------------

	/**
	 * The resync housekeeping steps, each statement checked against the caller's time: stale-intent repairs, then
	 * orphan/gone-source cleanup, base retention, run-option sweep and checkpoint index reaping.
	 * The first three read windows from cursors in `$cursors`, and a run resumes the step the last one stopped in.
	 * Bases named by pending changes are read in one resumable pass (PENDING_PASS_OPTION); until it ends none is deleted.
	 *
	 * @param callable                                                                                       $in_time        Whether another statement may run.
	 * @param int                                                                                            $batch          Rows per statement.
	 * @param int                                                                                            $retention_days Days an unreferenced base is kept, plus a day and an hour (below 1 keeps every base).
	 * @param array{stage: string, states: int, sources: int, retention: array{at: string, id: int}|null} $cursors        Where the steps resume; moved.
	 * @return bool Whether every step finished (the next run starts at the first).
	 */
	public static function housekeep( callable $in_time, int $batch, int $retention_days, array &$cursors = self::IDLE_CURSORS ): bool {
		if ( ! Store::has_tables() ) {
			return true;
		}

		$repo = new ResyncRepository();

		// Repairs are capped so ones that keep failing never keep the retention from running; a driver ReSync does not
		// run on gets the deletions only.
		if ( Store::available() ) {
			$repair_until = microtime( true ) + self::REPAIR_SECONDS;
			self::reconcile_stale( static fn (): bool => $in_time() && microtime( true ) < $repair_until, $batch, true );
		}

		// A step returns $batch while its pass goes on, less once it ended, -1 when it must stop (time, a failed read).
		$steps = [
			'states'  => static function () use ( $repo, $batch, &$cursors ): int {
				return $repo->delete_orphan_states( $batch, $cursors['states'] ) < 0 ? -1 : ( 0 === $cursors['states'] ? 0 : $batch );
			},
			'sources' => static function () use ( $repo, $batch, &$cursors ): int {
				return $repo->delete_bases_of_gone_sources( $batch, $cursors['sources'] ) < 0 ? -1 : ( 0 === $cursors['sources'] ? 0 : $batch );
			},
		];

		if ( $retention_days >= 1 ) {
			// A touched base's last_used_at may lag its use by up to TOUCH_EVERY, and the web node's clock may differ from this one's.
			$cutoff             = gmdate( 'Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS - ResyncRepository::TOUCH_EVERY - self::SKEW_ALLOWANCE );
			$pass               = null; // Not loaded yet in this run.
			$steps['retention'] = static function () use ( $repo, $cutoff, $batch, $in_time, &$pass, &$cursors ): int {
				$from = $cursors['retention'];
				$ids  = $repo->old_bases( $cutoff, $batch, $cursors['retention'] );

				if ( null === $ids ) {
					return -1;
				}

				if ( [] === $ids ) {
					self::end_pending_pass( $pass );

					return 0;
				}

				if ( null === $pass ) {
					$pass = self::pending_pass();
				}

				if ( ! $pass['done'] ) {
					$pass['done'] = $repo->bases_named_by_pending( $in_time, $pass['after'], $pass['named'] );

					if ( ! $pass['done'] ) {
						$pass['stored'] = update_option(
							self::PENDING_PASS_OPTION,
							[
								'after' => $pass['after'],
								'named' => array_keys( $pass['named'] ),
							],
							false
						) || $pass['stored'];

						// These candidates are read again once the pass ends.
						$cursors['retention'] = $from;

						return -1;
					}
				}

				$named = $pass['named'];
				$used  = array_values( array_filter( $ids, static fn ( int $id ): bool => isset( $named[ $id ] ) ) );

				// A base a pending payload names is touched, so it is no candidate until the retention passes again.
				$repo->touch_bases( $used );
				$repo->delete_bases( array_values( array_diff( $ids, $used ) ), $cutoff );

				if ( null === $cursors['retention'] ) {
					self::end_pending_pass( $pass );

					return 0;
				}

				return $batch;
			};
		}

		$after            = 0;
		$steps['options'] = static function () use ( $batch, &$after ): int {
			return self::sweep_run_options( $batch, $after );
		};
		$steps['index']   = static fn (): int => UnitTranslator::reap_index( $batch );

		$resume = isset( $steps[ $cursors['stage'] ] ) ? $cursors['stage'] : '';

		foreach ( $steps as $name => $step ) {
			if ( '' !== $resume && $resume !== $name ) {
				continue;
			}

			$resume = '';

			if ( $cursors['stage'] !== $name ) {
				$cursors = array_merge( $cursors, [ 'stage' => $name ], array_intersect_key( self::IDLE_CURSORS, [ $name => true ] ) );
			}

			// A statement that found fewer than BATCH rows finished its step.
			do {
				if ( ! $in_time() ) {
					return false;
				}

				$done = $step();
			} while ( $done >= $batch );

			if ( $done < 0 ) {
				return false;
			}
		}

		$cursors = self::IDLE_CURSORS;

		return true;
	}

	/**
	 * The pending-payload pass an earlier run stored, or a new one.
	 *
	 * @return array{after: int, named: array<int, true>, done: bool, stored: bool}
	 */
	private static function pending_pass(): array {
		$saved = get_option( self::PENDING_PASS_OPTION, null );
		$named = [];

		if ( ! is_array( $saved ) ) {
			return [
				'after'  => 0,
				'named'  => [],
				'done'   => false,
				'stored' => null !== $saved,
			];
		}

		foreach ( (array) ( $saved['named'] ?? [] ) as $id ) {
			$id = Scalar::int( $id );

			if ( $id > 0 ) {
				$named[ $id ] = true;
			}
		}

		return [
			'after'  => max( 0, Scalar::int( $saved['after'] ?? 0 ) ),
			'named'  => $named,
			'done'   => false,
			'stored' => true,
		];
	}

	/**
	 * Drop the stored pass once the retention step has finished.
	 *
	 * @param array{after: int, named: array<int, true>, done: bool, stored: bool}|null $pass The pass of this run, null when not loaded.
	 * @return void
	 */
	private static function end_pending_pass( ?array &$pass ): void {
		if ( null !== $pass && $pass['done'] && $pass['stored'] ) {
			delete_option( self::PENDING_PASS_OPTION );
			$pass['stored'] = false;
		}
	}

	/**
	 * Delete one page of run options and charge rows whose job is proven complete or gone (a run option also of a job
	 * failed or canceled more than RUN_OPTION_DAYS ago). The cursor moves past every name read.
	 *
	 * @param int $batch Maximum options.
	 * @param int $after The option_id the page starts after; set to the last one read.
	 * @return int Options read; -1 when the page could not be read.
	 */
	private static function sweep_run_options( int $batch, int &$after ): int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		$sql  = $wpdb->prepare(
			'SELECT option_id, option_name FROM %i WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT %d',
			$wpdb->options,
			$wpdb->esc_like( 'perflocale_resync_run_' ) . '%',
			$after,
			max( 1, $batch )
		);
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return -1;
		}

		$cutoff = time() - self::RUN_OPTION_DAYS * DAY_IN_SECONDS;

		foreach ( $rows as $row ) {
			$id    = Scalar::int( $row['option_id'] ?? 0 );
			$after = max( $after, $id );
			$name  = Scalar::str( $row['option_name'] ?? '' );
			// The job id ends at the first '.': `<id>.mt` is the run's charge row (RunBudget).
			$parts = explode( '.', substr( $name, strlen( 'perflocale_resync_run_' ) ), 2 );
			$job   = \PerfLocale\Resync\RunBudget::sweepable( $parts[0] );

			// One proof for both rows; an unread job keeps them.
			if ( null === $job ) {
				continue;
			}

			$status = $job['status'];

			// A charge row outlives its run record: a failed or canceled job's Retry continues on it.
			if ( isset( $parts[1] ) ) {
				$gone = '.' . $parts[1] === \PerfLocale\Resync\RunBudget::SUFFIX && in_array( $status, [ '', 'complete' ], true );
			} else {
				$gone = in_array( $status, [ '', 'complete' ], true ) || ( in_array( $status, [ 'failed', 'canceled' ], true ) && $job['updated'] <= $cutoff );
			}

			if ( $gone ) {
				self::delete_run_option( $id, $name );
			}
		}

		return count( $rows );
	}

	/**
	 * Delete one run option by id: an option stored again under the same name since the read is another row and stays.
	 *
	 * @param int    $id   option_id.
	 * @param string $name option_name.
	 * @return void
	 */
	private static function delete_run_option( int $id, string $name ): void {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}

		$sql = $wpdb->prepare( 'DELETE FROM %i WHERE option_id = %d AND option_name = %s', $wpdb->options, $id, $name );

		if ( is_string( $sql ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; the options cache entry is dropped below.
			$wpdb->query( $sql );
			wp_cache_delete( $name, 'options' );
		}
	}

	// ------------------------------------------------------------------
	// Revisions.
	// ------------------------------------------------------------------

	/**
	 * A post's last text save: its newest non-autosave revision's date, else its own (GMT).
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function last_text_save( \WP_Post $post ): string {
		$revision = self::newest_revision( $post->ID );

		return null === $revision ? $post->post_date_gmt : $revision['date_gmt'];
	}

	/**
	 * Why a translation has no base, which sets the refusal's next step: 'no_revisions', 'unsaved_draft' or ''.
	 *
	 * @param \WP_Post $translation Translation.
	 * @param \WP_Post $source      Source.
	 * @return string
	 */
	public static function no_base_reason( \WP_Post $translation, \WP_Post $source ): string {
		if ( ! wp_revisions_enabled( $source ) ) {
			return 'no_revisions';
		}

		// Saving the draft helps only when the source has a revision for that save to find.
		$unsaved = self::NO_DATE === $translation->post_date_gmt && null === self::newest_revision( $translation->ID );

		return $unsaved && null !== self::newest_revision( $source->ID ) ? 'unsaved_draft' : '';
	}

	/**
	 * A post's newest non-autosave revision.
	 *
	 * @param int $post_id Post id.
	 * @return array{id: int, date_gmt: string}|null
	 */
	public static function newest_revision( int $post_id ): ?array {
		return self::source_revision_at( $post_id, '' );
	}

	/**
	 * A post's newest non-autosave revision at or before a time ('' = any).
	 *
	 * @param int    $post_id Post id.
	 * @param string $t_ref   UTC datetime, '' for the newest.
	 * @return array{id: int, date_gmt: string}|null
	 */
	public static function source_revision_at( int $post_id, string $t_ref ): ?array {
		global $wpdb;

		if ( $post_id <= 0 || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$autosave = '%' . $wpdb->esc_like( '-autosave-v' ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The posts table is bound with %i.
		$row = '' === $t_ref
			? $wpdb->get_row(
				$wpdb->prepare(
					'SELECT ID, post_date_gmt FROM %i WHERE post_parent = %d AND post_type = %s AND post_name NOT LIKE %s ORDER BY post_date_gmt DESC, ID DESC LIMIT 1',
					$wpdb->posts,
					$post_id,
					'revision',
					$autosave
				),
				ARRAY_A
			)
			: $wpdb->get_row(
				$wpdb->prepare(
					'SELECT ID, post_date_gmt FROM %i WHERE post_parent = %d AND post_type = %s AND post_name NOT LIKE %s AND post_date_gmt <= %s ORDER BY post_date_gmt DESC, ID DESC LIMIT 1',
					$wpdb->posts,
					$post_id,
					'revision',
					$autosave,
					$t_ref
				),
				ARRAY_A
			);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $row ) || Scalar::int( $row['ID'] ?? 0 ) <= 0 ) {
			return null;
		}

		return [
			'id'       => Scalar::int( $row['ID'] ),
			'date_gmt' => Scalar::str( $row['post_date_gmt'] ?? '' ),
		];
	}

	/**
	 * Byte length of one post's text columns, without reading the text; null when missing or the read failed.
	 *
	 * @param int $post_id Post id.
	 * @return int|null
	 */
	private static function post_bytes( int $post_id ): ?int {
		global $wpdb;

		if ( $post_id <= 0 || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$bytes = PostReads::bytes_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The posts table is bound with %i; the byte expression is built from fixed column names.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT $bytes FROM %i p WHERE p.ID = %d", $wpdb->posts, $post_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return null === $value || '' !== $wpdb->last_error ? null : Scalar::int( $value );
	}

	/**
	 * Forget the per-request memos (tests, long-running processes).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$started     = [];
		self::$filled      = [];
		self::$mt_keys     = [];
		self::$mt_values   = [];
		self::$batch_depth = 0;
		self::$batch       = [];
		self::$batch_since = 0.0;
	}
}
