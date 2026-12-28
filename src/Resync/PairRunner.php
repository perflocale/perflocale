<?php
/**
 * The resync of one (source, language) pair.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Automation\ChangeService;
use PerfLocale\Automation\Policy;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Database\CasOwner;
use PerfLocale\Database\CasResult;
use PerfLocale\Database\CasSeen;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Enum\TranslationStatus;
use PerfLocale\Helper;
use PerfLocale\MachineTranslation\BuilderLayout;
use PerfLocale\MachineTranslation\ContextSettings;
use PerfLocale\MachineTranslation\KeywordList;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Settings;
use PerfLocale\Translation\ContentSync;
use PerfLocale\Translation\Fields\FieldMap;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the resync steps for one pair as the current user; nothing is written outside the change service and the
 * recorder. A dry run takes the same steps without writing or sending. A pair the job's clock stops answers
 * `deferred` and keeps its machine outputs, so no provider request is paid twice.
 *
 * @phpstan-import-type StateRow from ResyncRepository
 * @phpstan-import-type LiveRead from PostTarget
 */
final class PairRunner {

	/** The state kinds a recording writes: their listed fields held the translation's own text beside the base. */
	private const HOW_RECORDED = [ SyncRecorder::HOW_CONFIRMED, SyncRecorder::HOW_BOOTSTRAP ];

	/** The state kinds whose `complete` column says whether the sync left work for a person. */
	private const HOW_WITH_COMPLETENESS = [ SyncRecorder::HOW_APPLIED, SyncRecorder::HOW_FILLED, SyncRecorder::HOW_UNCHANGED, SyncRecorder::HOW_BOOTSTRAP ];

	/** Joins a keyword-list field key and a keyword's position in a request index. */
	private const LIST_PIECE = "\x1F";

	/** Busy reason: the pair's group or builder ownership could not be read. */
	public const READ_UNREAD = 'pair_read';

	/** The hold reason the next run proposes again (step 5 skips held_same). */
	public const RETRY_HOLD = 'post_locked';

	/**
	 * Resync one pair; its kept machine outputs are settled once the outcome no longer needs them.
	 *
	 * @param int        $source_id   The source post (the default-language member of its group).
	 * @param int        $language_id The translation's language.
	 * @param RunOptions $o           The run's options.
	 * @return Outcome
	 */
	public static function run( int $source_id, int $language_id, RunOptions $o ): Outcome {
		$charge = $o->budget();

		// Every send of the pair, the hooks' included, is charged to the run's total where the month is (advisor M2).
		if ( null !== $charge && ! \PerfLocale\MachineTranslation\AbstractProvider::charge_open( $charge ) ) {
			return \PerfLocale\MachineTranslation\AbstractProvider::with_send_charge( $charge, static fn (): Outcome => self::run( $source_id, $language_id, $o ) );
		}

		$kept    = [
			'key'    => '',
			'chunks' => 0,
		];
		$sent    = [
			'chars'    => 0,
			'requests' => 0,
		];
		$emptied = [];
		$outcome = self::pair( $source_id, $language_id, $o, $kept, $sent, $emptied )->with_spend( $sent['chars'], $sent['requests'] )->with_emptied( $emptied );

		UnitTranslator::settle( $kept, $outcome->status, $outcome->reason );

		return $outcome;
	}

	/**
	 * Step 4 on a page's batched read: the outcome when the pair stops there without a write (`unchanged` or
	 * `outdated`), else null and the caller runs run(), which reads everything again. Rights and scope are asked live.
	 *
	 * @param int                            $source_id   The source post (the group's default-language member, by the page's read).
	 * @param int                            $language_id The translation's language.
	 * @param RunOptions                     $o           The run's options.
	 * @param \WP_Post                       $source      The source, as the page read it.
	 * @param \WP_Post|null                  $translation The translation the page's links name, as the page read it.
	 * @param array<string, int|string>|null $state       The translation's state hash columns, null when it has no state row.
	 * @phpstan-param StateRow|null $state
	 * @param callable                       $base_keys   `function( int $base_id ): ?array`, the base's key list and `seen` map (null when it could not be read).
	 * @phpstan-param callable(int): (array{keys: list<string>, seen: array<string, string>|null}|null) $base_keys
	 * @return Outcome|null
	 */
	public static function recorded_on_page( int $source_id, int $language_id, RunOptions $o, \WP_Post $source, ?\WP_Post $translation, ?array $state, callable $base_keys ): ?Outcome {
		if ( null === $state || ! $translation instanceof \WP_Post || '' !== $state['intent_at'] || ! Store::available() || ! ChangeService::available() ) {
			return null;
		}

		$translation_id = (int) $translation->ID;
		$langs          = \PerfLocale\Plugin::get_instance()->lang_repo();
		$language       = $langs->find( $language_id );
		$default        = $langs->get_default();
		$default_slug   = Scalar::str( Scalar::prop( $default, 'slug' ) );
		$target_slug    = Scalar::str( Scalar::prop( $language, 'slug' ) );

		if ( null === $language || null === $default || '' === $default_slug || '' === $target_slug || $default_slug === $target_slug ) {
			return null;
		}

		if ( $source->ID !== $source_id || in_array( $source->post_status, [ 'trash', 'auto-draft' ], true ) || 'trash' === $translation->post_status || '' === $translation->post_content ) {
			return null;
		}

		// Recorded source state first, so a changed pair asks rights and scope only once, in run().
		$source_hash = Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt );

		if ( $state['translation_id'] !== $translation_id || $state['source_id'] !== $source_id || $state['language_id'] !== $language_id || $state['base_id'] <= 0 || $state['source_hash'] !== $source_hash ) {
			return null;
		}

		if ( ! $o->unattended && ( ! Helper::user_can_edit_object( $translation_id ) || ! \PerfLocale\Util\ObjectPermission::read_text( $source ) ) ) {
			return null;
		}

		if ( 'publish' !== $source->post_status && ! $o->per_post ) {
			return null;
		}

		$args = [
			'trigger'      => $o->trigger,
			'language_ids' => [ $language_id ],
			'user_id'      => get_current_user_id(),
		];

		if ( ! Scope::includes( $source, $args ) ) {
			return null;
		}

		$fields_scoped = $o->fields && Scope::fields_included( $args );
		$base          = $fields_scoped ? $base_keys( $state['base_id'] ) : [
			'keys' => [],
			'seen' => null,
		];

		if ( null === $base || ( $fields_scoped && Store::digest_for_keys( $base['keys'], PostTarget::field_values( $source_id, $base['keys'] ) ) !== $state['fields_hash'] ) ) {
			return null;
		}

		// A field that became eligible with a value changed since the base was recorded is new work, and an unread source no answer: run() decides.
		if ( $fields_scoped && false !== FieldDrift::pair_added( $base['keys'], $base['seen'], $source, $translation_id ) ) {
			return null;
		}

		// A per-post run that may clear a stale flag takes run()'s path.
		if ( $o->per_post && ! $o->dry_run && 1 === $state['complete'] && SyncRecorder::settles( $state['base_quality'] ) ) {
			return null;
		}

		$outdated = 0 === $state['complete'] && in_array( $state['how'], self::HOW_WITH_COMPLETENESS, true );

		if ( $outdated ) {
			$link = \PerfLocale\Plugin::get_instance()->group_repo()->get_link_state( $translation_id, $language_id );

			// No answer is busy: an unread flag must not pass as "already up to date".
			if ( null === $link ) {
				return new Outcome( 'busy', 'link_read', $translation_id );
			}

			$outdated = TranslationStatus::NeedsUpdate->value === $link['status'];
		}

		// Work for run(): a pair that may settle.
		if ( $outdated && $fields_scoped && ! $o->dry_run && ! $o->record_only && StuckFields::possible( $state ) ) {
			return null;
		}

		return new Outcome( $outdated ? 'outdated' : 'unchanged', 'recorded', $translation_id );
	}

	/**
	 * Resync one pair: the steps of run().
	 *
	 * @param int        $source_id   The source post (the default-language member of its group).
	 * @param int        $language_id The translation's language.
	 * @param RunOptions $o           The run's options.
	 * @param array      $kept        Set to the pair's kept machine outputs, when any.
	 * @phpstan-param array{key: string, chunks: int} $kept
	 * @param array      $sent        Set to the spend of the provider calls made (UnitTranslator::$sent).
	 * @phpstan-param array{chars: int, requests: int} $sent
	 * @param array      $emptied     Set to the fields the source no longer has a text for ({@see EmptiedFields::find()}).
	 * @phpstan-param array<string, string> $emptied
	 * @return Outcome
	 */
	private static function pair( int $source_id, int $language_id, RunOptions $o, array &$kept, array &$sent, array &$emptied ): Outcome {
		if ( ! Store::available() || ! ChangeService::available() ) {
			return new Outcome( 'unavailable' );
		}

		// Read before anything else: an import that runs from here on refuses this pair's write; none may run now.
		$import_generation = ChangeService::import_fence();

		if ( null === $import_generation ) {
			return new Outcome( 'busy', 'import' );
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$langs    = $plugin->lang_repo();
		$language = $langs->find( $language_id );
		$default  = $langs->get_default();

		$default_slug = Scalar::str( Scalar::prop( $default, 'slug' ) );
		$target_slug  = Scalar::str( Scalar::prop( $language, 'slug' ) );

		if ( null === $language || null === $default || '' === $default_slug || '' === $target_slug || $default_slug === $target_slug ) {
			return new Outcome( 'no_source', 'language' );
		}

		$source = get_post( $source_id );

		if ( ! $source instanceof \WP_Post || in_array( $source->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			return new Outcome( 'no_source', 'source' );
		}

		$translations = GroupLinks::read_of( $source_id );

		if ( null === $translations ) {
			return new Outcome( 'busy', self::READ_UNREAD );
		}

		if ( ( $translations[ $default_slug ] ?? 0 ) !== $source_id ) {
			return new Outcome( 'no_source', 'not_default' );
		}

		// Step 1: the translation.
		$translation_id = Scalar::int( $translations[ $target_slug ] ?? 0 );
		$translation    = $translation_id > 0 ? get_post( $translation_id ) : null;

		if ( ! $translation instanceof \WP_Post ) {
			return new Outcome( 'missing' );
		}

		if ( 'trash' === $translation->post_status ) {
			return new Outcome( 'target_gone', '', $translation_id );
		}

		if ( '' === $translation->post_content ) {
			return new Outcome( 'empty', '', $translation_id );
		}

		// Step 2, rights first: without them a user reaches neither the state nor the reconciler's put-back below.
		if ( ! $o->unattended && ( ! Helper::user_can_edit_object( $translation_id ) || ! \PerfLocale\Util\ObjectPermission::read_text( $source ) ) ) {
			return new Outcome( 'skipped_permission', '', $translation_id );
		}

		// Step 0: an unfinished intent is reconciled under the target lock first.
		$resync_repo = new ResyncRepository();
		$narrow      = $resync_repo->state_hashes( $translation_id );

		// Nothing runs over an open crash record (a failed put-back stands too); a dry run reconciles nothing.
		if ( null !== $narrow && '' !== $narrow['intent_at'] && ( $o->dry_run || in_array( SyncRecorder::reconcile( $translation_id ), [ 'busy', 'failed' ], true ) ) ) {
			return new Outcome( 'busy', 'intent', $translation_id );
		}

		// Step 2, the rest: source status, scope.
		if ( 'publish' !== $source->post_status && ! $o->per_post ) {
			return new Outcome( 'no_source', 'unpublished', $translation_id );
		}

		$args = [
			'trigger'      => $o->trigger,
			'language_ids' => [ $language_id ],
			'user_id'      => get_current_user_id(),
		];

		if ( ! Scope::includes( $source, $args ) ) {
			return new Outcome( 'out_of_scope', '', $translation_id );
		}

		$protected     = 'publish' !== $source->post_status || '' !== $source->post_password;
		$fields_scoped = $o->fields && Scope::fields_included( $args );
		$source_hash   = Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt );
		$group_repo    = $plugin->group_repo();

		// Step 4: the recorded source state, before any parsing, field map or translation read (the cheap path).
		$every       = null;
		$field_drift = false;

		if ( null !== $narrow && $narrow['source_id'] === $source_id && $narrow['language_id'] === $language_id && $narrow['base_id'] > 0 && $narrow['source_hash'] === $source_hash ) {
			$base      = $fields_scoped ? $resync_repo->base_keys( $narrow['base_id'] ) : null;
			$base_keys = $fields_scoped ? ( null === $base ? null : $base['keys'] ) : [];
			$same      = null !== $base_keys && ( ! $fields_scoped || Store::digest_for_keys( $base_keys, PostTarget::field_values( $source_id, $base_keys ) ) === $narrow['fields_hash'] );

			// A field that became eligible with a value changed since the base was recorded is new work, never "unchanged".
			if ( $same && null !== $base ) {
				$added = FieldDrift::pair_added( $base['keys'], $base['seen'], $source, $translation_id, $every );

				// An unread source meta is no answer: never "unchanged", never a cleared flag.
				if ( null === $added ) {
					return new Outcome( 'busy', 'source_read', $translation_id );
				}

				$same = ! $added;
			}

			// Only the fields moved since the recorded state: a run that cannot apply them leaves the translation Outdated.
			$field_drift = ! $same && $fields_scoped && null !== $base_keys;

			if ( $same ) {
				$settles  = $o->per_post && ! $o->dry_run && ! $o->record_only && ! $o->start_now && 1 === $narrow['complete'] && SyncRecorder::settles( $narrow['base_quality'] );
				$outdated = 0 === $narrow['complete'] && in_array( $narrow['how'], self::HOW_WITH_COMPLETENESS, true );
				$link     = $settles || $outdated ? $group_repo->get_link_state( $translation_id, $language_id ) : [ 'status' => '' ];

				// As on the page's read: no answer is busy.
				if ( null === $link ) {
					return new Outcome( 'busy', 'link_read', $translation_id );
				}

				$flagged = TranslationStatus::NeedsUpdate->value === $link['status'];

				if ( $settles && $flagged ) {
					self::clear_stale_flag( $translation_id, $language_id, $source_id, $source_hash, StateHash::legacy_post( $source->post_title, $source->post_content, $source->post_excerpt ), $fields_scoped ? (array) $base_keys : [], $narrow, $import_generation );
				}

				// A sync that left work for a person keeps the translation Outdated; the link is read only then.
				$outdated = $outdated && $flagged;

				if ( $outdated && null !== $base && ! $o->dry_run && ! $o->record_only && ! $o->start_now && StuckFields::possible( $narrow ) ) {
					$outdated = ! self::settle_fields( $narrow, $base['keys'], $import_generation );
				}

				return new Outcome( $outdated ? 'outdated' : 'unchanged', 'recorded', $translation_id );
			}
		}

		// A page builder's copy in post_content is not resynced: the layout is updated in the builder.
		$builder = BuilderLayout::read_owner( $source_id );
		$builder = '' === $builder ? BuilderLayout::read_owner( $translation_id ) : $builder;

		// Unread ownership is neither "a builder's" nor "free": retried, never reported as unsupported.
		if ( null === $builder ) {
			return new Outcome( 'busy', self::READ_UNREAD, $translation_id );
		}

		if ( '' !== $builder ) {
			return new Outcome( 'unsupported', BuilderLayout::RESYNC_REASON . $builder, $translation_id );
		}

		$keys = $fields_scoped ? self::pair_keys( $source, $translation_id ) : [];

		// Keys the registry refuses here (ACF rows in another order) stay in the base with an unknown value: incomplete.
		$refused = $fields_scoped ? array_values( array_diff( $every ?? self::pair_keys( $source, $translation_id, false ), $keys ) ) : [];
		$keys    = array_merge( $keys, $refused );

		$read = PostTarget::read( $translation_id, $keys );

		if ( null === $read || 'trash' === $read['status'] ) {
			return new Outcome( 'target_gone', '', $translation_id );
		}

		$translation   = $read['post'];
		$source_values = PostTarget::field_values( $source_id, $keys );
		$source_fields = Store::digest_for_keys( $keys, $source_values );
		$link          = $group_repo->get_link_state( $translation_id, $language_id );

		// No answer is busy: a failed read must not pass as "not Outdated" (a confirm would record over the change).
		if ( null === $link ) {
			return new Outcome( 'busy', 'link_read', $translation_id );
		}

		$link_status = $link['status'];

		// Step 5: an identical proposal already held.
		$thresholds   = ResyncSettings::pair_thresholds( $o->threshold, ResyncSettings::match_threshold( $plugin->settings() ), $source, $default_slug, $target_slug, $keys );
		$options_hash = $o->options_hash( self::hash_context( $o ), $thresholds );
		$pending_repo = new PendingChangeRepository();
		$pending      = $pending_repo->pending_narrow_for_target( 'post', $translation_id, $language_id );

		// A proposal that could not be read may be this one: computing it again would pay for it and replace it.
		if ( false === $pending ) {
			return new Outcome( 'busy', 'pending_read', $translation_id );
		}

		$same         = null !== $pending && self::same_proposal( $pending, $source_hash, $source_fields, $read, $options_hash );
		$old          = $same && self::held_before_lists( $pending, $o ) ? $pending : null;

		if ( null !== $pending && null === $old && self::RETRY_HOLD !== $pending['reason'] && ( $same || self::same_but_separators( $pending, $source, $source_fields, $read, $options_hash, $o->post_bound ) ) ) {
			return new Outcome( 'held_same', '', $translation_id, $pending['id'] );
		}

		// Step 6: the state and its base. An unusable state keeps its person marks; an oversized base is refused
		// as the engine refuses a pair that would not fit; a failed read is busy, never "no state".
		$row         = null;
		$too_large   = false;
		$read_failed = false;
		$valid       = SyncRecorder::valid_state( $translation_id, $source_id, $language_id, $translation, $row, $o->post_bound, $too_large, $read_failed );

		if ( $too_large ) {
			return new Outcome( 'unsupported', 'base: ' . Engine::ERROR_MEMORY, $translation_id );
		}

		if ( $read_failed ) {
			return new Outcome( 'busy', 'base_read', $translation_id );
		}

		$heuristic  = false;
		$prev_base  = 0;
		$other_base = true;
		$owned      = [];
		$unknown    = [];
		$recorded   = [];
		$own        = null;

		// Open work a write left stays open until a person changes the translation or approves a change.
		$newest      = false;
		$open_before = self::open_before( $row, $narrow, $read, $keys, $translation_id, $language_id, $newest );

		$state_only = $o->record_only || $o->start_now;

		// Marks read before the lock only add: each recording proves the live text again under the lock.
		$carried = OwnershipProof::carried( $row );

		if ( null === $valid ) {
			if ( TranslationStatus::NeedsUpdate->value !== $link_status ) {
				// A record-only run never replaces a state row, even an unusable one.
				if ( $o->record_only && null !== $row ) {
					return new Outcome( 'skipped', 'has_state', $translation_id );
				}

				if ( $o->dry_run ) {
					return new Outcome( 'confirmed', '', $translation_id );
				}

				return self::recorded(
					$translation_id,
					$language_id,
					$read,
					$keys,
					$import_generation,
					self::state_guard( $translation_id, $row, self::state_write( $o->start_now ? 'confirm' : 'proven', $source, $language_id, $translation_id, $carried, null, $o->record_only, self::fields_base( $row, $source_id, $language_id ) ), $language_id )
				);
			}

			// An Outdated pair gets no record from a record-only run: it would hide the change.
			if ( $o->record_only && ! $o->start_now ) {
				return new Outcome( 'outdated', 'record_only', $translation_id );
			}

			$revision = SyncRecorder::bootstrap_base( $translation, $source, $o->post_bound, $too_large, $read_failed );

			if ( $too_large ) {
				return new Outcome( 'unsupported', 'base: ' . Engine::ERROR_MEMORY, $translation_id );
			}

			if ( $read_failed ) {
				return new Outcome( 'busy', 'base_read', $translation_id );
			}

			if ( null === $revision && $o->start_now && ! $o->dry_run ) {
				return self::recorded(
					$translation_id,
					$language_id,
					$read,
					$keys,
					$import_generation,
					self::state_guard( $translation_id, $row, self::state_write( 'start', $source, $language_id, $translation_id, $carried ), $language_id )
				);
			}

			if ( null === $revision ) {
				return new Outcome( 'no_base', SyncRecorder::no_base_reason( $translation, $source ), $translation_id );
			}

			if ( $revision['equals_live'] ) {
				// A bootstrapped state is incomplete: the translation stays Outdated.
				if ( $o->dry_run ) {
					return new Outcome( 'outdated', 'bootstrap', $translation_id );
				}

				return self::recorded(
					$translation_id,
					$language_id,
					$read,
					$keys,
					$import_generation,
					self::state_guard( $translation_id, $row, self::state_write( 'bootstrap', $source, $language_id, $translation_id, $carried, $revision ), $language_id )
				);
			}

			// A revision to compare with exists: only a resync may use it.
			if ( $state_only ) {
				return new Outcome( 'has_base', 'revision', $translation_id );
			}

			$base_id = $o->dry_run ? 0 : SyncRecorder::revision_base( $source_id, $revision );

			if ( $base_id <= 0 && ! $o->dry_run ) {
				return new Outcome( 'failed', 'base', $translation_id );
			}

			$quality    = SyncRecorder::QUALITY_REVISION;
			$heuristic  = true;
			$base_known = false;
			$document   = [
				'title'   => $revision['title'],
				'content' => $revision['content'],
				'excerpt' => $revision['excerpt'],
				'keys'    => [],
				'values'  => [],
			];
		} else {
			if ( $state_only ) {
				return new Outcome( 'has_base', 'state', $translation_id );
			}

			$state      = $valid['state'];
			$document   = $valid['document'];
			$base_id    = $state['base_id'];
			$prev_base  = $state['base_id'];
			$quality    = $state['base_quality'];
			$heuristic  = SyncRecorder::QUALITY_REVISION === $quality;
			$base_known = '' !== $valid['base']['fields_hash'];
			$other_base = false;
			$owned      = self::string_map( PendingChangeRepository::decode( $state['fields_owned'] ) );
			$unknown    = Scalar::strings( PendingChangeRepository::decode( $state['fields_unknown'] ) );
			$own        = $base_known ? $document : null;
			unset( $owned[ SyncRecorder::OWNED_MARK ] );

			// A write moves the base on even where a listed field's source had changed: only a recording's list is trusted.
			$recorded = in_array( $state['how'], self::HOW_RECORDED, true ) ? $unknown : [];

			if ( $read['hash'] !== $state['translation_hash'] ) {
				$rebased = SyncRecorder::rebase( $state, $document, $translation, $source, $o->dry_run, $o->post_bound, $read_failed );

				if ( $read_failed ) {
					return new Outcome( 'busy', 'base_read', $translation_id );
				}

				if ( 'revision' === $rebased['winner'] ) {
					$document   = $rebased['document'];
					$base_id    = $rebased['base_id'];
					$quality    = $rebased['quality'];
					$heuristic  = true;
					$base_known = false;
					$other_base = true;
					$owned      = [];
					$unknown    = [];
					$recorded   = [];

					if ( TranslationStatus::NeedsUpdate->value !== $link_status && Store::content_hash( $document['title'], $document['content'], $document['excerpt'] ) === $source_hash ) {
						if ( $o->dry_run ) {
							return new Outcome( 'confirmed', 'rebase', $translation_id );
						}

						return self::recorded(
							$translation_id,
							$language_id,
							$read,
							$keys,
							$import_generation,
							self::state_guard( $translation_id, $row, self::state_write( 'rebase', $source, $language_id, $translation_id, $carried, null, false, self::fields_base( $row, $source_id, $language_id ) ), $language_id )
						);
					}
				}
			}
		}

		// Custom-field keys outside the base's list have an unknown base.
		$base_values = self::string_map( $document['values'] );
		$passed      = [];

		if ( $fields_scoped && $base_known ) {
			$later   = array_values( array_diff( $keys, Scalar::strings( $document['keys'] ) ) );
			$unknown = array_values( array_unique( array_merge( $unknown, $later ) ) );

			// One that entered the scope after a recording or an update that left nothing, its source rows unmoved since: that
			// value is the base's.
			if ( null !== $valid && [] !== $later && ( in_array( $valid['state']['how'], self::HOW_RECORDED, true )
				|| ( SyncRecorder::HOW_APPLIED === $valid['state']['how'] && 1 === $valid['state']['complete'] && '' === $valid['state']['fields_unknown'] ) ) ) {
				$unmoved      = FieldDrift::unmoved( $source_id, $later, Store::base_keys( $valid['base']['fields'] )['seen'] ?? [] );
				$base_values += $unmoved;
				$recorded     = array_merge( $recorded, array_map( 'strval', array_keys( $unmoved ) ) );
			}

			$passed = null === $valid ? $passed : self::passed_over( $valid['state'], $recorded, $base_values, $source_values );

			if ( null === $passed ) {
				return new Outcome( 'busy', 'base_read', $translation_id );
			}

			$recorded    = array_values( array_diff( $recorded, $passed ) );
		}

		$unknown = array_values( array_unique( array_merge( $unknown, $refused ) ) );
		// A recorded value with none now was removed or cannot be read: only the rows tell which.
		$at_stake = $base_known ? array_merge( $unknown, array_map( 'strval', array_keys( $base_values ) ) ) : $keys;
		$absent   = self::absent_keys( $source_id, $translation_id, $keys, $source_values, $read['fields'], $at_stake, $refused );

		// A base key off the list whose value moved no proposal can show: a no-op must not settle it in a new base.
		$left       = $fields_scoped ? FieldDrift::left_keys( Scalar::strings( $document['keys'] ), $base_values, $keys, $source_id ) : [];
		$left_moved = [] !== $left;

		// A revision that wins the text base has no field values: what the original's fields did since is told from the pair's own record.
		$own_values = $other_base && $fields_scoped && null !== $own ? self::string_map( $own['values'] ) : null;

		if ( null !== $own && null !== $own_values ) {
			$left = FieldDrift::left_keys( Scalar::strings( $own['keys'] ), $own_values, $keys, $source_id );
		}

		// A failed meta read would read no seed-cleared key and refill one a person cleared.
		if ( ! PostTarget::meta_primed( [ $translation_id ] ) ) {
			return new Outcome( 'busy', 'meta_read', $translation_id );
		}

		if ( $fields_scoped && $base_known && ! $o->dry_run ) {
			$emptied = EmptiedFields::find( $base_values, array_diff_key( $source_values, array_flip( $refused ) ), array_diff_key( $read['fields'], array_flip( $refused ) ), $absent, $translation );
		}

		// Step 7: the engine.
		$engine_options = [
			'keep_exceptions'   => $o->keep_exceptions,
			'threshold'         => $thresholds['content'],
			'role_thresholds'   => [
				Keys::ROLE_TITLE   => $thresholds['title'],
				Keys::ROLE_EXCERPT => $thresholds['excerpt'],
			],
			'fields_thresholds' => $thresholds['meta'],
			'block_map'         => [],
			'anchor_map'        => $other_base ? [] : OwnershipProof::anchors( $row, $language_id ),
			'post_type'         => $source->post_type,
			'segment'           => [
				'post_type'                      => $source->post_type,
				Segmenter::OPTION_PATTERN_MARKED => PatternMarks::resolver( $language_id ),
			],
			'fields_owned'      => $owned,
			'fields_unknown'    => $unknown,
			'fields_recorded'   => array_values( array_diff( $recorded, $refused ) ),
			'fields_absent'     => $absent,
			// A passed-over field is named as open.
			'fields_own'        => $own_values ?? ( [] === $passed ? null : array_fill_keys( $passed, null ) + $base_values ),
			'seed_cleared'      => ContentSync::seed_cleared_keys( $translation_id ),
			'base_known'        => $base_known,
		];

		// Links a translation write mapped read as the source's in the compare (setting off: no class loaded, no change).
		if ( \PerfLocale\Plugin::get_instance()->settings()->content_links_enabled() ) {
			$link_lang = \PerfLocale\Plugin::get_instance()->lang_repo()->find( $language_id );

			$engine_options['link_table'] = isset( $link_lang->slug ) && is_string( $link_lang->slug ) ? \PerfLocale\Translation\ContentLinks::table( [ (string) $document['content'], (string) $source->post_content ], $source_id, $link_lang->slug, $translation_id ) : [];
		}

		$base_doc   = [
			'content' => $document['content'],
			'title'   => $document['title'],
			'excerpt' => $document['excerpt'],
			'fields'  => $base_values,
		];
		$live_doc   = [
			'content' => $translation->post_content,
			'title'   => $translation->post_title,
			'excerpt' => $translation->post_excerpt,
			'fields'  => $read['fields'],
		];
		$source_doc = [
			'content' => $source->post_content,
			'title'   => $source->post_title,
			'excerpt' => $source->post_excerpt,
			'fields'  => $source_values,
		];

		// The answer for a proposal a person rejected or undone (query mode), or null; an unread one is busy.
		$declined = static function () use ( $o, $pending_repo, $translation_id, $language_id, $source_hash, $source_fields, $read, $options_hash ): ?Outcome {
			$decided = $o->query_mode ? $pending_repo->newest_decided_narrow( 'post', $translation_id, $language_id ) : null;

			if ( false === $decided ) {
				return new Outcome( 'busy', 'pending_read', $translation_id );
			}

			return null !== $decided && in_array( $decided['status'], [ PendingChangeRepository::STATUS_REJECTED, PendingChangeRepository::STATUS_REVERTED ], true ) && self::same_proposal( $decided, $source_hash, $source_fields, $read, $options_hash )
				? new Outcome( 'skipped_decided', '', $translation_id, $decided['id'] )
				: null;
		};

		// Least trust: an untrusted source (writers only; the actor's rules apply at the save) is read, and its base
		// compared, as such a user may store them; the translation never is.
		require_once __DIR__ . '/../Translation/SourceTrust.php';
		$now = PostTarget::read_checked( $source_id, [] );

		if ( false === $now ) {
			return new Outcome( 'busy', 'source_read', $translation_id );
		}

		// The verdict is on the row that holds these bytes: a source saved since the run read it is another one's.
		if ( null === $now || Store::content_hash( $now['post']->post_title, $now['post']->post_content, $now['post']->post_excerpt ) !== $source_hash ) {
			return new Outcome( 'stale', 'changed', $translation_id );
		}

		$verdict   = \PerfLocale\Translation\SourceTrust::verdict( $source_id, $now['post'] );
		$least_ran = false;
		$left_out  = [];

		if ( $verdict->unread() ) {
			return new Outcome( 'busy', 'source_read', $translation_id );
		}

		if ( ! $verdict->as_stored() ) {
			// kses holds copies of both documents: refuse first, naming the side whose filtering needs more.
			if ( ! Engine::filter_fits( $source_doc, $base_doc ) ) {
				return new Outcome( 'unsupported', ( Engine::filter_peak_of( $source_doc ) > Engine::filter_peak_of( $base_doc ) ? 'source' : 'base' ) . ': ' . Engine::ERROR_MEMORY, $translation_id );
			}

			$raw  = [ $source_doc, $base_doc ];
			$side = 'source';

			try {
				$source_doc = self::least_document( $verdict, $source_doc );
				$side       = 'base';
				$base_doc   = self::least_document( $verdict, $base_doc );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$refused = self::kses_failed( $e, $source_id, $translation_id, $side );

				if ( 'base' !== $side || 'kses_cut' !== $refused->reason || $o->dry_run ) {
					return $refused;
				}

				// Held below without the later steps: a row a person rejected does not come back.
				$answer = $declined();

				if ( null !== $answer ) {
					return $answer;
				}

				// Only the recorded original is cut: what changed since is unknown and no run can tell, so one row without
				// content waits for a person, whose "Mark as up to date" records the present original.
				$built = ChangeBuilder::build(
					new Proposal( Proposal::STATUS_PROPOSAL, '', $translation->post_content, $translation->post_title, $translation->post_excerpt, counts: [ 'unplaced' => 1 ] ),
					[
						'translation_id' => $translation_id,
						'source_id'      => $source_id,
						'language_id'    => $language_id,
						'post_status'    => $translation->post_status,
						'live_hash'      => $read['hash'],
						'source_hash'    => $source_hash,
						'source_fields'  => $source_fields,
						'base_fields'    => $read['digest'],
						'keys'           => $keys,
						'options_hash'   => $options_hash,
						'trigger'        => $o->trigger,
						'job_id'         => $o->job_id,
						'user_id'        => get_current_user_id(),
						'actor'          => Policy::current_actor(),
						'flags'          => [ 'kses_cut' ],
						'fields_left'    => FieldDrift::left_open( $left, $source_id ),
					]
				);

				return self::hold( array_merge( $built['change'], [ 'decision' => Policy::REVIEW ], [ 'reason' => 'policy' ], [ 'payload' => $built['payload'] ] ), $translation_id, 'policy', self::int_map( $built['summary'] ), [ 'kses_cut' ], 0, 0, $import_generation, $row );
			}

			$left_out = self::left_out( $raw, [ $source_doc, $base_doc ] );

			// Sibling order is no proof in a filtered document: a change lands only through an anchor or a level-unique
			// signature. One the filter leaves alone is read as a trusted writer's.
			$engine_options['proof_only'] = $raw !== [ $source_doc, $base_doc ];
			$least_ran                    = true;
			$raw                          = null;

			// Anchors name the raw base's paths; a node the filter removed shifts them onto other blocks.
			if ( [] !== $engine_options['anchor_map'] && ( $base_doc['content'] ?? '' ) !== $document['content'] ) {
				// Two scans of the base: refused first when they would not fit, as prepare() would refuse it.
				if ( ! Engine::scan_fits( (string) ( $base_doc['content'] ?? '' ), $document['content'] ) ) {
					return new Outcome( 'unsupported', 'base: ' . Engine::ERROR_MEMORY, $translation_id );
				}

				$paths = self::block_paths( $base_doc['content'] ?? '' );

				if ( $paths !== self::block_paths( $document['content'] ) ) {
					$engine_options['anchor_map'] = [];
				}

				$paths = null;
			}

			// The base recorded is the raw source: origins on paths the filter shifted would anchor other blocks.
			$cleaned                        = (string) ( $source_doc['content'] ?? '' );
			$engine_options['drop_origins'] = $cleaned !== $source->post_content
				&& ( ! Engine::scan_fits( $cleaned, $source->post_content ) || self::block_paths( $cleaned ) !== self::block_paths( $source->post_content ) );
		}

		$prepared = Engine::prepare( $base_doc, $live_doc, $source_doc, $engine_options );

		if ( $prepared instanceof Proposal ) {
			return new Outcome( 'unsupported', $prepared->reason, $translation_id );
		}

		// The one ownership decision, for every pair whatever HumanEdit says; a failed history read is busy.
		$proof = OwnershipProof::prove(
			$row,
			$language_id,
			[ 'seg' => $prepared->seg_t, 'hash' => $read['hash'] ] + OwnershipProof::live( $translation, $source ),
			OwnershipProof::history( $translation_id )
		);

		if ( Proof::FAILED === $proof->status ) {
			return new Outcome( 'busy', 'revision_read', $translation_id );
		}

		// Anchors only under a PROVEN proof: align again without them (the first Prepared released first, for memory).
		if ( Proof::PROVEN !== $proof->status && [] !== $engine_options['anchor_map'] ) {
			$prepared = null;
			$prepared = Engine::prepare( $base_doc, $live_doc, $source_doc, [ 'anchor_map' => [] ] + $engine_options );

			if ( $prepared instanceof Proposal ) {
				return new Outcome( 'unsupported', $prepared->reason, $translation_id );
			}
		}

		$prepared = $prepared->with_block_map( $proof->engine_map( $other_base ) );

		// Step 8: a proposal a person rejected or undone; after the proof, so a failed history read is busy first.
		$answer = $declined();

		if ( null !== $answer ) {
			return $answer;
		}

		// Step 9: machine translation of the units the composition places. The ownership inputs need no text, so the
		// request plan composes with the final ones (Engine::complete() takes no person_edited: dry and live agree).
		[ $blocks_edited, $automatic, $sticky, $part_marks ] = $proof->for_engine( $other_base );

		$texts       = [];
		$field_texts = [];
		$verbatim    = [];
		$mt_chars    = 0;
		$mt_requests = 0;
		$rejected    = false;
		$dry_units   = 0;
		$dry_pending = 0;
		$lists       = [];
		$plan        = null;

		if ( $o->machine ) {
			// A password-protected source the site does not send: nothing built, sent or written.
			if ( ! TranslationService::may_send_post( $source, 'resync' ) ) {
				return new Outcome( 'mt_unavailable', 'password_protected', $translation_id, 0, '', [], [], 0, 0, 'password_protected' );
			}

			// Least trust: a unit or field of a post an author or last editor without unfiltered_html wrote is sent as
			// such a user may store it, so no machine output keeps its markup.
			$least    = ! $verdict->with_actor();
			$requests = [];

			foreach ( $prepared->fields_needing_text() as $field ) {
				$format = self::field_format( $field['key'], $source );

				try {
					$field['text'] = $least ? \PerfLocale\Translation\SourceTrust::mt_source( $field['text'] ) : $field['text'];
					// Nothing to translate (an SEO title of variables only), or a field that stores code: the source's value, never sent.
					$as_is = \PerfLocale\MachineTranslation\MetaTranslator::FORMAT_COPY === $format || UnitTranslator::verbatim( $field['text'], KeywordList::FORMAT === $format ? 'text' : $format );
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					return self::kses_failed( $e, (int) $source->ID, $translation_id );
				}

				if ( $as_is ) {
					$verbatim[] = $field['key'];
					continue;
				}

				if ( KeywordList::FORMAT === $format ) {
					// One text request per keyword; rejoined after the call.
					$lists[ $field['key'] ] = 0;
					foreach ( KeywordList::split( $field['text'] ) as $n => $keyword ) {
						$requests[] = [
							'index'  => UnitTranslator::FIELD_PREFIX . $field['key'] . self::LIST_PIECE . $n,
							'text'   => $keyword,
							'format' => 'text',
						];
						++$lists[ $field['key'] ];
					}
					continue;
				}

				$requests[] = [
					'index'  => UnitTranslator::FIELD_PREFIX . $field['key'],
					'text'   => $field['text'],
					'format' => $format,
				];
			}

			// The request plan: one composition without texts; a unit is asked only when it places the unit's text
			// (not a kept region, a reused or removed unit). One that is no proposal sends nothing in either mode.
			// A row from before the field lists is only completed: no plan, no request.
			if ( null === $old ) {
				$planned = [];
				$record  = static function ( int $index ) use ( &$planned ): void {
					$planned[ $index ] = true;
				};
				$plan    = Engine::complete( $prepared, [], [], $blocks_edited, $automatic, $verbatim, $sticky, $part_marks, $record );

				if ( Proposal::STATUS_PROPOSAL !== $plan->status ) {
					return new Outcome( $plan->status, $plan->reason, $translation_id );
				}

				try {
					$units = array_filter( UnitTranslator::unit_requests( $prepared, ! $least ), static fn ( array $request ): bool => isset( $planned[ $request['index'] ] ) );
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					return self::kses_failed( $e, (int) $source->ID, $translation_id );
				}

				$requests = array_merge( array_values( $units ), $requests );
			}

			if ( [] !== $requests && null === $old ) {
				$service = new TranslationService( $plugin->settings(), $plugin->cache() );
				$mt_why  = self::mt_unavailable( $service );

				// Unavailable to the acting user: nothing written or recorded, so a later run that may use it translates.
				if ( '' !== $mt_why ) {
					return new Outcome( 'mt_unavailable', $mt_why, $translation_id, 0, '', [], [], 0, 0, $mt_why );
				}

				// The context and the request sizes mask the texts too: a kses failure there refuses before any send.
				try {
					[ $requests, $billed ] = self::with_context( $prepared, $requests, $service, $source, $translation_id, $default_slug, $target_slug, $o );
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					return self::kses_failed( $e, (int) $source->ID, $translation_id );
				}

				// The estimate counts what the run would send: the requests whose outputs are not kept (read only). No pair
				// state or run option: each answer is matched by its own request, so a change re-buys only what changed.
				$store_key = self::units_key( $translation_id );
				$version   = UnitTranslator::version( $service, $plugin->settings(), $default_slug, $target_slug, [] );
				$released  = UnitTranslator::version( $service, $plugin->settings(), $default_slug, $target_slug, [ $read['hash'], $source_hash, $options_hash ] );
				$reuse     = UnitTranslator::kept( $store_key, $version, $requests, $o->dry_run, $released );

				// Kept outputs read only in part are unknown: nothing sent, the estimate counts the pair unread.
				if ( $reuse['unread'] ) {
					return new Outcome( \PerfLocale\Background\Jobs\ContentResyncJob::UNREAD, UnitTranslator::KEPT_UNREAD, $translation_id );
				}

				try {
					$chars = UnitTranslator::send_chars( $service->get_provider(), $reuse['pending'], $default_slug, $target_slug, $billed );
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					return self::kses_failed( $e, (int) $source->ID, $translation_id );
				}

				if ( $o->dry_run ) {
					$dry_units   = count( $requests );
					$dry_pending = count( $reuse['pending'] );
					$mt_chars    = $chars;
				} else {
					$kept = $reuse['kept'];

					// Every open run total before the monthly limit: a pair that cannot finish is not started (null: unread).
					$budget = $o->budget();
					$fits   = 0 === $chars ? true : \PerfLocale\MachineTranslation\AbstractProvider::charges_admit( $chars );

					if ( null === $fits ) {
						return new Outcome( \PerfLocale\Background\Jobs\ContentResyncJob::UNREAD, RunBudget::REASON, $translation_id );
					}

					if ( ! $fits ) {
						return new Outcome( 'needs_estimate', self::budget_reason( $o ), $translation_id, 0, '', [], [], $chars );
					}

					// Nothing left to send (every answer kept): no monthly check, as Filler's unit fill.
					$usage_unread = false;
					if ( 0 < $chars && $service->would_exceed_limit( $chars, '', $usage_unread ) ) {
						if ( $usage_unread ) {
							return new Outcome( 'busy', Filler::CHARS_UNREAD, $translation_id );
						}

						return new Outcome( 'limit', '', $translation_id, 0, '', [], [], $chars );
					}

					$outputs = $reuse['texts'];
					$refused = $reuse['rejected'];

					if ( [] !== $reuse['pending'] ) {
						// Every request asks the password policy again: a source protected meanwhile sends no more.
						$ungate = \PerfLocale\MachineTranslation\SendGate::open( \PerfLocale\MachineTranslation\SendOrigin::post( (int) $source->ID, 'resync' ) );

						$translator = new UnitTranslator();

						try {
							$result = $translator->translate( $service, $reuse['pending'], $default_slug, $target_slug, $o->before_request, UnitTranslator::checkpoint( $store_key, $version, $requests, $reuse, $kept ), $budget );
						} catch ( \PerfLocale\Concurrency\BreakerOpenException $e ) {
							ChangeService::log( sprintf( 'machine translation of translation %d stopped: the provider is unavailable (%s)', $translation_id, $e->getMessage() ) );

							return $translator->not_kept( $e, $translation_id ) ?? Outcome::provider_wait( $e, $translation_id ) ?? new Outcome( 'failed', 'provider_unavailable', $translation_id );
						} catch ( \Throwable $e ) {
							// As the stop below: unkept outputs would be sent again by every retry.
							$lost = $translator->not_kept( $e, $translation_id );

							if ( null !== $lost ) {
								ChangeService::log( sprintf( 'machine translation of translation %d stopped and its outputs could not be kept: %s', $translation_id, $e->getMessage() ) );

								return $lost;
							}

							// The run's total refused a request: nothing more sent, nothing written; the answered requests were billed.
							if ( RunBudget::refused( $e ) ) {
								ChangeService::log( sprintf( 'machine translation of translation %d stopped: %s', $translation_id, $e->getMessage() ) );

								return self::refused( $e, $o, $translation_id, $chars, $translator->sent['chars'], $translator->sent['requests'] );
							}

							// A provider or pacing wait in a job: nothing written, the kept outputs wait for the retry.
							$wait = Outcome::provider_wait( $e, $translation_id );

							if ( null !== $wait ) {
								ChangeService::log( sprintf( 'machine translation of translation %d waits: %s', $translation_id, $e->getMessage() ) );

								return $wait;
							}

							// Protected since the check above: as that check, nothing written.
							if ( TranslationService::WITHHELD === $e->getCode() && TranslationService::password_protected_skip_message() === $e->getMessage() ) {
								return new Outcome( 'mt_unavailable', 'password_protected', $translation_id, 0, '', [], [], 0, 0, 'password_protected' );
							}

							ChangeService::log( sprintf( 'machine translation of translation %d failed: %s', $translation_id, $e->getMessage() ) );

							return new Outcome( 'failed', 'provider', $translation_id );
						} finally {
							$ungate();
							$sent = $translator->sent;
						}

						$outputs     = $outputs + $result['texts'];
						$refused     = array_merge( $refused, $result['rejected'] );
						$mt_chars    = $result['chars'];
						$mt_requests = $result['requests'];

						// The job's clock stopped the pair: nothing written, kept outputs wait for the next attempt.
						// Unkept outputs would be sent again every slice, so the pair fails instead.
						if ( $result['stopped'] ) {
							if ( $result['unkept'] ) {
								ChangeService::log( sprintf( 'machine translation of translation %d stopped and its outputs could not be kept', $translation_id ) );

								return new Outcome( 'failed', 'not_kept', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
							}

							if ( 'unread' === $result['budget'] ) {
								return new Outcome( \PerfLocale\Background\Jobs\ContentResyncJob::UNREAD, RunBudget::REASON, $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
							}

							if ( 'over' === $result['budget'] ) {
								return new Outcome( 'needs_estimate', self::budget_reason( $o ), $translation_id, 0, '', [], [], $chars, $mt_requests );
							}

							return new Outcome( 'deferred', '', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
						}
					}

					$rejected = [] !== $refused;

					foreach ( $outputs as $index => $text ) {
						if ( is_string( $index ) && str_starts_with( $index, UnitTranslator::FIELD_PREFIX ) ) {
							$field_texts[ substr( $index, strlen( UnitTranslator::FIELD_PREFIX ) ) ] = $text;
						} else {
							$texts[ (int) $index ] = $text;
						}
					}

					[ $field_texts, $failed_list ] = self::join_lists( $field_texts, $lists, $read['fields'] );
					$rejected                      = $rejected || $failed_list;
				}
			}
		}

		// The old row gets what a fresh hold would say of the fields; nothing was sent, and its proposal stays.
		if ( null !== $old ) {
			$copies = array_filter( $verbatim, static fn ( string $key ): bool => ( $read['fields'][ $key ] ?? null ) === ( $source_values[ $key ] ?? null ) );
			$open   = array_merge( array_diff( Scalar::strings( $prepared->field_plan['open'] ), $copies ), FieldDrift::left_open( $left, $source_id ) );
			ChangeService::complete_hold( $old, $translation_id, $language_id, array_values( array_unique( $open ) ), $import_generation, $row );

			return new Outcome( 'held_same', '', $translation_id, $old['id'] );
		}

		// Step 10: compose and verify (the plan is that composition when no text came back). HumanEdit feeds only
		// edited_since; a dry run reads nothing.
		$grants        = $proof->grants();
		$person_edited = ! $o->dry_run && ( false === $newest ? HumanEdit::since_last_automatic_write( $translation_id, $language_id, $read ) : HumanEdit::since( $newest, $read, $grants ) );
		$unread        = $proof->unread;
		$proposal      = null !== $plan && [] === $texts && [] === $field_texts ? $plan : Engine::complete( $prepared, $texts, $field_texts, $blocks_edited, $automatic, $verbatim, $sticky, $part_marks );

		if ( Proposal::STATUS_PROPOSAL !== $proposal->status ) {
			return new Outcome( $proposal->status, $proposal->reason, $translation_id );
		}

		$flags = array_merge( $proposal->flags, $left_out );

		if ( $unread ) {
			$flags[] = Policy::FLAG_REVISIONS_UNREAD;
		}

		if ( $rejected ) {
			$flags[] = Policy::FLAG_QUALITY;
		}

		if ( $heuristic ) {
			$flags[] = 'heuristic_base';
		}

		if ( $protected ) {
			$flags[] = 'protected_source';
		}

		// An unplaced change is no no-op: the held row is the person's way out (Keep).
		$noop = $proposal->content === $translation->post_content
			&& $proposal->title === $translation->post_title
			&& $proposal->excerpt === $translation->post_excerpt
			&& [] === $proposal->fields
			&& 0 === Scalar::int( $proposal->counts['unplaced'] ?? 0 );

		if ( $o->dry_run ) {
			return self::dry_outcome( $translation_id, $proposal, $noop, $dry_units, $dry_pending, $mt_chars, self::flag_list( $flags ), $field_drift || [] !== $left_out || TranslationStatus::NeedsUpdate->value === $link_status, $open_before );
		}

		if ( $noop ) {
			$noop_flags = self::flag_list( $flags );
			$left_moved = $left_moved || [] !== $left_out;

			// A no-op that keeps the old base plans the same requests next time: their answers stay kept.
			$kept['hold'] = ( ! $proposal->complete || $left_moved ) && $prev_base > 0;

			$done = self::recorded(
				$translation_id,
				$language_id,
				$read,
				$keys,
				$import_generation,
				/**
				 * The no-op's state write on the read under the lock, only over the state row the proposal came from.
				 *
				 * @param \WP_Post             $post  The translation as read under the lock.
				 * @param array<string, mixed> $again The read under the lock.
				 * @phpstan-param LiveRead $again
				 */
				static function ( \WP_Post $post, array $again ) use ( $source, $language_id, $translation_id, $row, $keys, $source_values, $source_hash, $proposal, $quality, $prev_base, $other_base, $noop_flags, $link_status, $open_before, $field_drift, $left_moved, $grants ): Outcome {
					return self::state_guard(
						$translation_id,
						$row,
						static fn ( \WP_Post $translation, array $cas ): Outcome => self::record_noop( $translation, $source, $language_id, $again, $keys, $source_values, $source_hash, $proposal, $quality, $prev_base, $other_base, $noop_flags, TranslationStatus::NeedsUpdate->value === $link_status, $open_before, $field_drift || $left_moved ? $link_status : null, $left_moved, $cas, $grants ),
						$language_id
					)( $post );
				}
			);

			// The item line shows what the pair sent, also when the answers changed nothing.
			return 'no_op' === $done->reason && $mt_requests > 0 ? new Outcome( $done->status, $done->reason, $done->translation_id, $done->change_id, $done->decision, $done->counts, $done->flags, $mt_chars, $mt_requests ) : $done;
		}

		// A field the acting user's HTML rules would alter is never written automatically.
		$fields = SaveProbe::written(
			[
				'post_content' => $proposal->content,
				'post_title'   => $proposal->title !== $translation->post_title ? $proposal->title : null,
				'post_excerpt' => $proposal->excerpt !== $translation->post_excerpt ? $proposal->excerpt : null,
			]
		);
		try {
			$stored = SaveProbe::stored( $fields, $proposal->fields, $translation_id, (int) $source->ID );
		} catch ( \PerfLocale\Translation\KsesFailed $e ) {
			$refused = self::kses_failed( $e, (int) $source->ID, $translation_id );

			if ( 'kses_cut' !== $refused->reason || ! $verdict->as_stored() ) {
				return $refused;
			}

			// The source is whole for its writers, so only this user's save cuts it: held as other markup they may not save,
			// the paid text with it, for a user with unfiltered_html to apply.
			$stored = [
				'fields'      => [],
				'meta'        => [],
				'held_fields' => [ 'post_content' ],
				'held_meta'   => [],
			];
		}

		if ( [] !== $stored['held_fields'] || [] !== $stored['held_meta'] ) {
			$flags[] = 'kses';
		}

		// A composer fault that adds a script construct: held with that reason (Policy), and Apply or Approve refuse it.
		if ( ChangeService::adds_script( array_merge( [ $proposal->content, $proposal->title, $proposal->excerpt ], array_values( $proposal->fields ), array_values( $stored['fields'] ), array_values( $stored['meta'] ) ), $read, $source, $keys ) ) {
			$flags[] = 'unsafe_markup';
		}

		$flags = self::flag_list( $flags );

		// Step 11: decide, then apply or hold. The new base is stored first, so a held payload names a real row.
		$new_base_id = SyncRecorder::capture_base( $source, $source_values );

		if ( SyncRecorder::SOURCE_UNREAD === $new_base_id ) {
			return new Outcome( 'busy', 'source_read', $translation_id );
		}

		if ( $new_base_id <= 0 ) {
			return new Outcome( 'failed', 'base', $translation_id );
		}

		// The base row may be an older run's: a hold carries what this run saw.
		$seen = FieldDrift::held_seen( $source, $keys );

		if ( null === $seen ) {
			return new Outcome( 'busy', 'source_read', $translation_id );
		}

		$edited = $person_edited || [] !== $proposal->edited_fields;
		$built  = ChangeBuilder::build(
			$proposal,
			[
				'translation_id' => $translation_id,
				'source_id'      => $source_id,
				'language_id'    => $language_id,
				'post_status'    => $translation->post_status,
				'live_title'     => $translation->post_title,
				'live_excerpt'   => $translation->post_excerpt,
				'live_content'   => $translation->post_content,
				'live_hash'      => $read['hash'],
				'live_digest'    => $read['digest'],
				'source_hash'    => $source_hash,
				'base_id'        => $new_base_id,
				'base_quality'   => $quality,
				'base_fields'    => $read['digest'],
				'source_fields'  => $source_fields,
				'keys'           => $keys,
				'options_hash'   => $options_hash,
				'trigger'        => $o->trigger,
				'job_id'         => $o->job_id,
				'user_id'        => get_current_user_id(),
				'actor'          => Policy::current_actor(),
				'flags'          => $flags,
				'parts'          => $prepared->parts( $texts, $field_texts, $proposal->person_units, $proposal->person_removed ),
				'mt_chars'       => $mt_chars,
				'open_before'    => $open_before,
				'least_source'   => $least_ran,
				'seen'           => $seen,
				'fields_left'    => FieldDrift::left_open( $left, $source_id ),
			]
		);

		$change  = $built['change'];
		$payload = $built['payload'];
		$facts   = Policy::facts_of( $built['summary'], $flags );

		$wins                  = ( $edited || $proposal->person_changed > 0 ) && self::source_wins( $plugin->settings(), $translation_id, $source_id, $language_id );
		$facts['edited_since'] = $edited && ! $wins;
		$facts['person_block'] = ! $wins && $proposal->person_changed > 0 && self::protects_person_blocks( $plugin->settings(), $translation_id, $source_id, $language_id );

		$decided            = Policy::decide( $change, [ 'trigger' => $o->trigger ], $facts );
		$change['decision'] = $decided['decision'];
		$change['reason']   = $decided['reason'];
		$change['payload']  = $payload;
		$counts             = self::int_map( $built['summary'] );

		if ( Policy::REVIEW === $decided['decision'] ) {
			return self::hold( $change, $translation_id, $decided['reason'], $counts, $flags, $mt_chars, $mt_requests, $import_generation, $row );
		}

		$applied = ChangeService::apply(
			$change,
			$payload,
			[
				'ignore_own_lock'   => $o->ignore_own_lock,
				'import_generation' => $import_generation,
				'source_wins'       => $wins,
				'state'             => $row,
			]
		);

		switch ( $applied['status'] ) {
			case 'applied':
				return new Outcome( 'applied', '', $translation_id, $applied['id'], $decided['decision'], $counts, $flags, $mt_chars, $mt_requests );

			case 'edited':
			case 'post_locked':
			case 'missed_schedule':
			case 'kses':
			case 'kses_failed':
			case 'unsafe_markup':
				$change['decision'] = Policy::REVIEW;
				$change['reason']   = $applied['reason'];

				return self::hold( $change, $translation_id, $applied['reason'], $counts, $flags, $mt_chars, $mt_requests, $import_generation, $row );

			case 'forbidden':
				return new Outcome( 'forbidden', '', $translation_id );

			case 'invalid':
				return new Outcome( 'failed', $applied['reason'], $translation_id, 0, $decided['decision'], $counts, $flags, $mt_chars, $mt_requests );

			default:
				return new Outcome( $applied['status'], $applied['reason'], $translation_id, 0, $decided['decision'], $counts, $flags, $mt_chars, $mt_requests );
		}
	}

	/**
	 * Whether an update that changes a block a person wrote is held for review: the setting, then the filter.
	 *
	 * @param Settings $settings       The settings.
	 * @param int      $translation_id The translation.
	 * @param int      $source_id      The source.
	 * @param int      $language_id    The translation's language.
	 * @return bool
	 */
	public static function protects_person_blocks( Settings $settings, int $translation_id, int $source_id, int $language_id ): bool {
		$protect = ResyncSettings::PERSON_BLOCKS_ALWAYS === ResyncSettings::person_blocks( $settings );

		/**
		 * Filters whether a Content ReSync update that changes a block written or changed outside ReSync is held for review.
		 * Only tightens: true holds it; false or a non-bool keeps the setting's answer.
		 *
		 * @internal
		 * @hook  perflocale/resync/protect_person_blocks
		 * @since 1.0.8
		 *
		 * @param bool $protect        Whether the update is held for review.
		 * @param int  $translation_id The translation.
		 * @param int  $source_id      The source.
		 * @param int  $language_id    The translation's language.
		 */
		$filtered = apply_filters( 'perflocale/resync/protect_person_blocks', $protect, $translation_id, $source_id, $language_id );

		return $protect || true === $filtered;
	}

	/**
	 * Whether "Never hold" lets the source replace a person's edits: the setting, a run a signed-in user started (no
	 * user, WP-Cron or WP-CLI keep the default's holds), and no `protect_person_blocks` filter asking to hold.
	 *
	 * @param Settings $settings       The settings.
	 * @param int      $translation_id The translation.
	 * @param int      $source_id      The source.
	 * @param int      $language_id    The translation's language.
	 * @return bool
	 */
	public static function source_wins( Settings $settings, int $translation_id, int $source_id, int $language_id ): bool {
		if ( ResyncSettings::PERSON_BLOCKS_NEVER !== ResyncSettings::person_blocks( $settings ) ) {
			return false;
		}

		if ( get_current_user_id() <= 0 || Policy::ACTOR_USER !== Policy::current_actor() ) {
			return false;
		}

		return ! self::protects_person_blocks( $settings, $translation_id, $source_id, $language_id );
	}

	/**
	 * Whether the translation still holds open work a write left: incomplete state, unchanged since, and the last
	 * change left work (left_work()). A failed read proves nothing, so it counts as open.
	 *
	 * @param array<string, int|string>|null       $row            The state as stored, valid or not; null when there is none.
	 * @phpstan-param StateRow|null $row
	 * @param array<string, int|string>|null       $narrow         The step 0 read of the state.
	 * @phpstan-param StateRow|null $narrow
	 * @param array<string, mixed>                 $read           The translation's read.
	 * @phpstan-param LiveRead $read
	 * @param array<int, string>                   $keys           The pair's keys.
	 * @param int                                  $translation_id Translation id.
	 * @param int                                  $language_id    Language id.
	 * @param array<string, int|string>|null|false $newest         Receives the newest applied row (null: none); false when not read.
	 * @param-out array{id: int, reason: string, result_hash: string, summary: string, undone: int}|null|false $newest
	 * @return bool
	 */
	private static function open_before( ?array $row, ?array $narrow, array $read, array $keys, int $translation_id, int $language_id, array|null|false &$newest ): bool {
		if ( null === $row ) {
			return null !== $narrow;
		}

		if ( 0 !== $row['complete'] || ! in_array( $row['how'], self::HOW_WITH_COMPLETENESS, true ) ) {
			return false;
		}

		// A legacy-formula translation hash proves no edit: the open work stays open.
		if ( StateHash::is_legacy( $row['translation_hash'] ) ) {
			return true;
		}

		if ( $read['hash'] !== $row['translation_hash'] || ( [] !== $keys && $read['digest'] !== $row['translation_fields_hash'] ) ) {
			return false;
		}

		global $wpdb;

		$newest = ( new PendingChangeRepository() )->newest_applied_or_undone( 'post', $translation_id, $language_id );

		if ( null === $newest ) {
			return $wpdb instanceof \wpdb && '' !== $wpdb->last_error;
		}

		return self::left_work( $newest );
	}

	/**
	 * A pair refused because kses could not clean its source's text: nothing sent or written.
	 *
	 * @param \PerfLocale\Translation\KsesFailed $e The failure.
	 * @param int    $source_id      Source post.
	 * @param int    $translation_id Translation.
	 * @param string $side           Least read's side ('source' or 'base'); '' for a send.
	 * @return Outcome
	 */
	private static function kses_failed( \PerfLocale\Translation\KsesFailed $e, int $source_id, int $translation_id, string $side = '' ): Outcome {
		ChangeService::log( sprintf( 'the update of source %d into translation %d was refused: kses could not clean its text%s', $source_id, $translation_id, '' === $side ? '' : ' (' . $side . ')' ) );

		return new Outcome( 'failed', $e->reason(), $translation_id );
	}

	/**
	 * An engine document (unslashed title, content, excerpt) as the verdict leaves its bytes; other keys (fields) unchanged.
	 *
	 * @param \PerfLocale\Translation\SourceVerdict $verdict The source's verdict.
	 * @param array<string, mixed>                  $doc     Document.
	 * @return array<string, mixed>
	 * @phpstan-param array{content?: string, title?: string, excerpt?: string, fields?: array<string, mixed>} $doc
	 * @phpstan-return array{content?: string, title?: string, excerpt?: string, fields?: array<string, mixed>}
	 */
	private static function least_document( \PerfLocale\Translation\SourceVerdict $verdict, array $doc ): array {
		if ( is_string( $doc['content'] ?? null ) ) {
			$doc['content'] = $verdict->bytes( $doc['content'] );
		}

		if ( is_string( $doc['excerpt'] ?? null ) ) {
			$doc['excerpt'] = $verdict->excerpt( $doc['excerpt'] );
		}

		if ( is_string( $doc['title'] ?? null ) ) {
			$doc['title'] = $verdict->title( $doc['title'] );
		}

		return $doc;
	}

	/**
	 * Whether an automatic ReSync write left work for a person (source-language part, rejected output, carried
	 * work). A person's approval resolves it: the flag stays, the next run may clear it.
	 *
	 * @param array<string, int|string> $written The change row, narrow (newest_applied_narrow()).
	 * @phpstan-param array{id: int, reason: string, result_hash: string, summary: string} $written
	 * @return bool
	 */
	public static function left_work( array $written ): bool {
		$summary = PendingChangeRepository::decode( $written['summary'] );

		if ( 1 !== Scalar::int( $summary['resync'] ?? 0 ) || 'approved' === $written['reason'] ) {
			return false;
		}

		return Scalar::int( $summary['left_source'] ?? 0 ) > 0
			|| in_array( Policy::FLAG_QUALITY, Scalar::strings( $summary['flags'] ?? [] ), true )
			|| true === ( $summary['open_before'] ?? false );
	}

	/**
	 * A dry run's outcome at the composition: `unchanged` for a no-op that sends nothing, else `proposal` with counts
	 * and characters (a no-op that still sends, such as a seeded field, is counted as the run sends it).
	 *
	 * @param int                $translation_id Translation id.
	 * @param Proposal           $proposal       The proposal composed without machine texts.
	 * @param bool               $noop           Whether it equals the translation.
	 * @param int                $units          Units and fields the plan asks (0 outside machine mode).
	 * @param int                $pending        Those without a kept output: what the run would send.
	 * @param int                $chars          Characters it would send.
	 * @param array<int, string> $flags          Flags.
	 * @param bool               $flagged        Whether the translation is Outdated now.
	 * @param bool               $open_before    Whether the state records open work the translation still holds.
	 * @phpstan-param list<string> $flags
	 * @return Outcome
	 */
	private static function dry_outcome( int $translation_id, Proposal $proposal, bool $noop, int $units, int $pending, int $chars, array $flags, bool $flagged, bool $open_before ): Outcome {
		$counts = self::int_map( $proposal->counts );

		if ( $noop && 0 === $pending ) {
			return new Outcome( $flagged && ! ( $proposal->complete && [] === Policy::counted_flags( $flags ) && ! $open_before ) ? 'outdated' : 'unchanged', 'no_op', $translation_id, 0, '', $counts, $flags );
		}

		$counts['machine_translated'] = $units;
		$counts['left_source']        = max( 0, ( $counts['left_source'] ?? 0 ) - $units );
		$counts['mt_units']           = $units;

		return new Outcome( 'proposal', '', $translation_id, 0, '', $counts, $flags, $chars );
	}

	/**
	 * The outcome of a send the run's total refused: RUN_OVER waits for a new estimate, RUN_UNREAD stops the run as a
	 * failed read.
	 *
	 * @param \PerfLocale\MachineTranslation\NotSentException $e              The refusal ({@see RunBudget::refused()}).
	 * @param RunOptions                                      $o              The run's options.
	 * @param int                                             $translation_id Translation (0 for a fill).
	 * @param int                                             $needs          Characters the pair needs (RUN_OVER).
	 * @param int                                             $sent           Characters sent before the refusal.
	 * @param int                                             $requests       Requests sent before it.
	 * @return Outcome
	 */
	public static function refused( \PerfLocale\MachineTranslation\NotSentException $e, RunOptions $o, int $translation_id, int $needs, int $sent, int $requests ): Outcome {
		return \PerfLocale\MachineTranslation\NotSentException::RUN_OVER === $e->getCode()
			? new Outcome( 'needs_estimate', self::budget_reason( $o ), $translation_id, 0, '', [], [], $needs, $requests )
			: new Outcome( \PerfLocale\Background\Jobs\ContentResyncJob::UNREAD, RunBudget::REASON, $translation_id, 0, '', [], [], $sent, $requests );
	}

	/**
	 * Why a pair the run's ceiling left out needs an estimate: `run_budget` past an approved total, '' for a run
	 * started at once (ceiling 0: the pair now needs machine translation).
	 *
	 * @param RunOptions $o Options.
	 * @return string
	 */
	public static function budget_reason( RunOptions $o ): string {
		$budget = $o->budget();

		// A ceiling of 0 is a run started at once, unless an inline run handed on nothing left of its approval.
		return null !== $budget && null !== $budget->ceiling && ( $budget->ceiling > 0 || $budget->handed ) ? RunBudget::REASON : '';
	}

	/**
	 * The transient key of a pair's kept machine outputs (per blog and translation).
	 *
	 * @param int $translation_id Translation id.
	 * @return string
	 */
	public static function units_key( int $translation_id ): string {
		return 'perflocale_resync_units_' . md5( get_current_blog_id() . ':' . $translation_id );
	}

	/**
	 * A state-only write under the target lock after a second read: a write since the run's read makes it `stale`,
	 * so no state claims the current source for text the run never saw.
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $language_id    Language id.
	 * @param array<string, mixed> $read           The run's read.
	 * @phpstan-param LiveRead $read
	 * @param array<int, string>   $keys           The pair's keys.
	 * @param int                  $import_generation The pair's import_fence(): an import since refuses the write.
	 * @param callable             $record         The write, given the translation and the second read; returns the outcome.
	 * @phpstan-param callable(\WP_Post, LiveRead): Outcome $record
	 * @return Outcome
	 */
	private static function recorded( int $translation_id, int $language_id, array $read, array $keys, int $import_generation, callable $record ): Outcome {
		$outcome = Lock::with(
			ChangeService::lock_name( 'post', $translation_id, $language_id ),
			ChangeService::target_lock_ttl(),
			static function () use ( $translation_id, $read, $keys, $import_generation, $record ): Outcome {
				if ( ChangeService::import_moved( $import_generation ) ) {
					return new Outcome( 'busy', 'import', $translation_id );
				}

				$again = PostTarget::read_checked( $translation_id, $keys );

				if ( false === $again ) {
					return new Outcome( 'busy', 'state_read', $translation_id );
				}

				if ( null === $again || 'trash' === $again['status'] ) {
					return new Outcome( 'target_gone', '', $translation_id );
				}

				if ( $again['hash'] !== $read['hash'] || $again['digest'] !== $read['digest'] ) {
					return new Outcome( 'stale', '', $translation_id );
				}

				return $record( $again['post'], $again );
			}
		);

		return $outcome instanceof Outcome ? $outcome : new Outcome( 'busy', 'state', $translation_id );
	}

	/**
	 * A state write that runs only over the state row the pair read: the row observed under the lock must equal it in
	 * every column (id and the second-resolution synced_at alone miss a same-second write), then RowCas guards each byte.
	 *
	 * @param int                            $translation_id Translation id.
	 * @param array<string, int|string>|null $row            The state row the pair read, null when none.
	 * @phpstan-param StateRow|null $row
	 * @param callable                       $record         The write, given the translation as read again, the owner and the observed row.
	 * @phpstan-param callable(\WP_Post, array{0: CasOwner, 1: CasSeen|null}): Outcome $record
	 * @param int                            $language_id    Language id (the target lock recorded() holds).
	 * @return callable
	 * @phpstan-return callable(\WP_Post): Outcome
	 */
	private static function state_guard( int $translation_id, ?array $row, callable $record, int $language_id ): callable {
		return static function ( \WP_Post $post ) use ( $translation_id, $row, $record, $language_id ): Outcome {
			$seen = ( new ResyncRepository() )->observe_state( $translation_id );

			// A failed read never grants the write; a row recorded since the pair's read is never replaced.
			if ( false === $seen ) {
				return new Outcome( 'busy', 'state_read', $translation_id );
			}

			// An open intent is a writer at work or its crash record: the reconciler settles it first.
			if ( null !== $seen && '' !== Scalar::str( $seen->value( 'intent' ) ) ) {
				return new Outcome( 'busy', 'intent', $translation_id );
			}

			if ( ( null === $seen ? null : ResyncRepository::seen_state( $seen ) ) !== $row ) {
				return new Outcome( 'stale', 'state', $translation_id );
			}

			return $record( $post, [ CasOwner::target( ChangeService::lock_name( 'post', $translation_id, $language_id ), ChangeService::target_lock_ttl() ), $seen ] );
		};
	}

	/**
	 * The state-only write of a confirm (also after a rebase), a "Start from now" or a bootstrap, through RowCas over
	 * the row state_guard() observed.
	 *
	 * @param string                         $kind           confirm | proven (a confirm after source_seen()) | rebase | start | bootstrap.
	 * @param \WP_Post                       $source         Source.
	 * @param int                            $language_id    Language id.
	 * @param int                            $translation_id Translation id.
	 * @param array<int, array<int, string>> $carried        Marks read before the lock.
	 * @phpstan-param list<list<string>> $carried
	 * @param array<string, int|string>|null $revision       The bootstrap revision (bootstrap only).
	 * @phpstan-param array{revision_id: int, hash: string, title: string, content: string, excerpt: string}|null $revision
	 * @param bool                           $record_only    A record-only run (proven only).
	 * @param int                            $fields_base    The base whose field values the pair was last compared with (rebase only).
	 * @return callable
	 * @phpstan-return callable(\WP_Post, array{0: CasOwner, 1: CasSeen|null}): Outcome
	 */
	private static function state_write( string $kind, \WP_Post $source, int $language_id, int $translation_id, array $carried, ?array $revision = null, bool $record_only = false, int $fields_base = 0 ): callable {
		/**
		 * The state write over the observed row.
		 *
		 * @param \WP_Post           $post The translation as read under the lock.
		 * @param array<int, object> $cas  Owner and observed row.
		 * @phpstan-param array{0: CasOwner, 1: CasSeen|null} $cas
		 */
		return static function ( \WP_Post $post, array $cas ) use ( $kind, $source, $language_id, $translation_id, $carried, $revision, $record_only, $fields_base ): Outcome {
			$quality = SyncRecorder::QUALITY_CONFIRM;

			if ( 'proven' === $kind ) {
				$proof = self::source_seen( $source, $translation_id, $language_id, $record_only );

				if ( $proof instanceof Outcome ) {
					return $proof;
				}

				$quality = $proof;
			}

			$done = match ( $kind ) {
				'confirm', 'proven' => new Outcome( 'confirmed', '', $translation_id ),
				'rebase'  => new Outcome( 'confirmed', 'rebase', $translation_id ),
				'start'   => new Outcome( 'started', '', $translation_id ),
				default   => new Outcome( 'outdated', 'bootstrap', $translation_id ),
			};

			/**
			 * The renewed target lock and the row state_guard() observed.
			 *
			 * @var CasOwner     $owner
			 * @var CasSeen|null $seen
			 */
			[ $owner, $seen ] = $cas;

			$res = match ( true ) {
				'confirm' === $kind, 'rebase' === $kind, 'proven' === $kind => SyncRecorder::confirm_cas( $owner, $seen, $post, $source, $language_id, $carried, $quality, $fields_base ),
				'start' === $kind                       => SyncRecorder::start_from_now_cas( $owner, $seen, $post, $source, $language_id, $carried ),
				null !== $revision                      => SyncRecorder::bootstrap_cas( $owner, $seen, $post, $source, $language_id, $revision, $carried ),
				default                                 => new CasResult( CasResult::REFUSED, 'revision' ),
			};

			return self::cas_outcome( $res, $done, $translation_id );
		};
	}

	/**
	 * The base a recording over this row names for its fields, which it does not compare: the one an earlier recording named, else the row's.
	 *
	 * @param array<string, int|string>|null $row         The state row, valid or not.
	 * @phpstan-param StateRow|null $row
	 * @param int                            $source_id   Source id.
	 * @param int                            $language_id Language id.
	 * @return int 0 for none.
	 */
	private static function fields_base( ?array $row, int $source_id, int $language_id ): int {
		if ( null === $row || $row['source_id'] !== $source_id || $row['language_id'] !== $language_id ) {
			return 0;
		}

		return SyncRecorder::HOW_CONFIRMED === $row['how'] && $row['prev_base_id'] > 0 ? $row['prev_base_id'] : $row['base_id'];
	}

	/**
	 * Of a recording's trusted fields, those one of its two bases disagrees with alone: changed before it and not since, or
	 * changed back, while the translation may follow the other value.
	 *
	 * @param array<string, int|string>  $state    The state row.
	 * @phpstan-param StateRow $state
	 * @param list<string>               $recorded The fields.
	 * @param array<string, string|null> $base     The base's values.
	 * @param array<string, string|null> $source   The source's values now.
	 * @return list<string>|null Null when the read failed.
	 */
	private static function passed_over( array $state, array $recorded, array $base, array $source ): ?array {
		global $wpdb;

		$out = [];

		if ( [] === $recorded || SyncRecorder::HOW_CONFIRMED !== $state['how'] || $state['prev_base_id'] <= 0 ) {
			return $out;
		}

		$json = ( new ResyncRepository() )->base_fields( $state['prev_base_id'] );

		if ( null === $json && $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
			return null;
		}

		$before  = Store::decode_fields( (string) $json )['values'];
		$before += FieldDrift::unmoved( $state['source_id'], array_values( array_filter( $recorded, static fn ( string $key ): bool => ! array_key_exists( $key, $before ) ) ), Store::base_keys( (string) $json )['seen'] ?? [] );

		foreach ( $recorded as $key ) {
			$now = $source[ $key ] ?? null;

			if ( ( array_key_exists( $key, $before ) && $before[ $key ] === $now ) !== ( ( $base[ $key ] ?? null ) === $now ) ) {
				$out[] = $key;
			}
		}

		return $out;
	}

	/**
	 * Whether the source as recorded is the one the change detector last saw, read under the target lock in this order:
	 * its stored hash, then the link status (the detector writes the flag before the hash). The base quality to record,
	 * or the outcome when none may be recorded.
	 *
	 * @param \WP_Post $source         The source as the pair read it.
	 * @param int      $translation_id Translation id.
	 * @param int      $language_id    Language id.
	 * @param bool     $record_only    A record-only run (an Outdated pair is answered as such).
	 * @return string|Outcome QUALITY_CONFIRM; QUALITY_REVISION when no hash was ever stored (held for review).
	 */
	private static function source_seen( \WP_Post $source, int $translation_id, int $language_id, bool $record_only ): string|Outcome {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return new Outcome( 'busy', 'hash_read', $translation_id );
		}

		$sql = $wpdb->prepare( 'SELECT content_hash FROM %i WHERE object_type = %s AND object_id = %d LIMIT 1', \PerfLocale\Database\Schema::table( 'content_hashes' ), 'post', $source->ID );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Past every cache: the detector's last write; prepared above.
		$rows = is_string( $sql ) ? $wpdb->query( $sql ) : false;

		if ( ! is_int( $rows ) ) {
			return new Outcome( 'busy', 'hash_read', $translation_id );
		}

		$stored  = 0 === $rows ? null : Scalar::str( Scalar::prop( $wpdb->last_result[0] ?? null, 'content_hash' ) );
		$quality = null === $stored ? SyncRecorder::QUALITY_REVISION : SyncRecorder::QUALITY_CONFIRM;

		// A change the detector never saw (front end, cron, SQL, unpublished, plugin off): never a starting point.
		if ( null !== $stored && $stored !== Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt )
			&& ! ( StateHash::is_legacy( $stored ) && $stored === StateHash::legacy_post( $source->post_title, $source->post_content, $source->post_excerpt ) )
		) {
			return new Outcome( 'no_base', 'unproven', $translation_id );
		}

		$link = \PerfLocale\Plugin::get_instance()->group_repo()->get_link_state( $translation_id, $language_id );

		if ( null === $link ) {
			return new Outcome( 'busy', 'link_read', $translation_id );
		}

		if ( TranslationStatus::NeedsUpdate->value === $link['status'] ) {
			return $record_only ? new Outcome( 'outdated', 'record_only', $translation_id ) : new Outcome( 'stale', 'link', $translation_id );
		}

		return $quality;
	}

	/**
	 * The outcome of a guarded state write: a lost lock or an unproven answer is busy, a row changed since is stale, a
	 * rejected statement (or a refused call) failed.
	 *
	 * @param CasResult $res            The write's answer.
	 * @param Outcome   $done           The outcome when it landed.
	 * @param int       $translation_id Translation id.
	 * @return Outcome
	 */
	private static function cas_outcome( CasResult $res, Outcome $done, int $translation_id ): Outcome {
		return match ( $res->status ) {
			CasResult::DONE                                             => $done,
			CasResult::NOT_OWNER, CasResult::UNKNOWN, CasResult::MISSED => new Outcome( 'busy', 'state', $translation_id ),
			CasResult::CHANGED                                          => new Outcome( 'stale', 'state', $translation_id ),
			default                                                     => new Outcome( 'failed', 'state', $translation_id ),
		};
	}

	/**
	 * Keys the source has no row for, where the translation holds a value or, for a key at stake, no row either; from meta
	 * loads checked for errors (null alone may be several rows or a failed read). Reads only when such a key exists.
	 *
	 * @param int                        $source_id          Source id.
	 * @param int                        $translation_id     Translation id.
	 * @param list<string>               $keys               The pair's keys.
	 * @param array<string, string|null> $source_values      The source's values.
	 * @param array<string, string|null> $translation_values The translation's values.
	 * @param list<string>               $at_stake           Keys whose base is unknown.
	 * @param list<string>               $refused            Keys the registry refuses here (always unknown).
	 * @return list<string>
	 */
	private static function absent_keys( int $source_id, int $translation_id, array $keys, array $source_values, array $translation_values, array $at_stake, array $refused ): array {
		$candidates = [];
		$held       = [];

		foreach ( $keys as $key ) {
			if ( null !== ( $source_values[ $key ] ?? null ) || in_array( $key, $refused, true ) ) {
				continue;
			}

			if ( null !== ( $translation_values[ $key ] ?? null ) ) {
				$held[] = $key;
			} elseif ( in_array( $key, $at_stake, true ) ) {
				$candidates[] = $key;
			}
		}

		if ( [] === $candidates && [] === $held ) {
			return [];
		}

		$source      = PostTarget::rowless_keys( $source_id, array_merge( $candidates, $held ) );
		$translation = false === $source || [] === $candidates ? [] : PostTarget::rowless_keys( $translation_id, $candidates );

		return false === $source || false === $translation ? [] : array_values( array_intersect( $source, array_merge( $translation, $held ) ) );
	}

	/**
	 * The pair's field keys: writable, storable by the field layer, and held as one unit (FieldDrift, as the scan).
	 *
	 * @param \WP_Post $source         Source.
	 * @param int      $translation_id Translation id.
	 * @param bool     $aligned        Ask the registry for this translation (false: the source's keys, rows it refuses included).
	 * @return list<string>
	 */
	private static function pair_keys( \WP_Post $source, int $translation_id, bool $aligned = true ): array {
		return FieldDrift::pair_keys( $source, $translation_id, $aligned ? FieldDrift::source_keys( $source, $translation_id ) : null );
	}

	/**
	 * Clear a stale Outdated flag on a per-post run when the translation still matches its recorded state.
	 *
	 * @param int                       $translation_id Translation id.
	 * @param int                       $language_id    Language id.
	 * @param int                       $source_id      Source id.
	 * @param string                    $source_hash    The source's hash.
	 * @param string                    $legacy_hash    The legacy-formula hash of the same source state.
	 * @param array<int, string>        $base_keys      The base's keys while fields are in scope, else [].
	 * @param array<string, int|string> $narrow         The state's hash columns.
	 * @phpstan-param StateRow $narrow
	 * @param int                       $import_generation The pair's import_fence(): the flag may be the file's.
	 * @return void
	 */
	private static function clear_stale_flag( int $translation_id, int $language_id, int $source_id, string $source_hash, string $legacy_hash, array $base_keys, array $narrow, int $import_generation ): void {
		$read = PostTarget::read( $translation_id, $base_keys );

		if ( null === $read || 'trash' === $read['status'] || $read['hash'] !== $narrow['translation_hash'] || ( [] !== $base_keys && $read['digest'] !== $narrow['translation_fields_hash'] ) ) {
			return;
		}

		if ( SyncRecorder::stale_mark_keeps_flag( $translation_id, $language_id ) || ChangeService::import_moved( $import_generation ) ) {
			return;
		}

		$new = 'publish' === $read['status'] ? TranslationStatus::Published->value : TranslationStatus::Empty->value;

		( new \PerfLocale\Database\Repository\TranslationGroupWrites( \PerfLocale\Plugin::get_instance()->cache() ) )->clear_needs_update_if_source( $translation_id, $language_id, $new, $source_id, $source_hash, $legacy_hash );
	}

	/**
	 * Settle an Outdated pair whose last update left only fields its recording had listed ({@see StuckFields}).
	 *
	 * @param array<string, int|string> $narrow            The state's hash columns; its base is the live source.
	 * @phpstan-param StateRow $narrow
	 * @param list<string>              $keys              That base's keys.
	 * @param int                       $import_generation The pair's import_fence().
	 * @return bool Whether the pair is no longer Outdated.
	 */
	private static function settle_fields( array $narrow, array $keys, int $import_generation ): bool {
		$translation_id = $narrow['translation_id'];
		$language_id    = $narrow['language_id'];
		$update         = StuckFields::update_of( $narrow );
		$row            = 0 === $update ? null : ( new ResyncRepository() )->state( $translation_id );
		$read           = null === $row || $row['base_id'] !== $narrow['base_id'] ? null : PostTarget::read( $translation_id, $keys );

		if ( null === $row || null === $read || ! StuckFields::proven( $row, $read, $update ) ) {
			return false;
		}

		$done = static function ( \WP_Post $post, array $cas ) use ( $row, $translation_id ): Outcome {
			$owner   = $cas[0] ?? null;
			$seen    = $cas[1] ?? null;
			$settled = $owner instanceof CasOwner && ( null === $seen || $seen instanceof CasSeen ) && StuckFields::settle( $row, [ $owner, $seen ], $post->post_status );

			return new Outcome( $settled ? 'unchanged' : 'outdated', 'recorded', $translation_id );
		};

		return 'unchanged' === self::recorded( $translation_id, $language_id, $read, $keys, $import_generation, self::state_guard( $translation_id, $row, $done, $language_id ) )->status;
	}

	/**
	 * Hold a change for review.
	 *
	 * @param array<string, mixed> $change         The change row with its payload.
	 * @param int                  $translation_id Translation id.
	 * @param string               $reason         The reason.
	 * @param array<string, int>   $counts         Counts.
	 * @param array<int, string>   $flags          Flags.
	 * @param int                  $mt_chars       Characters sent.
	 * @param int                  $mt_requests    Requests made.
	 * @phpstan-param list<string> $flags
	 * @param int                  $import_generation The pair's import_fence().
	 * @param array|null           $state          The state row the pair read (null: none).
	 * @phpstan-param StateRow|null $state
	 * @return Outcome
	 */
	private static function hold( array $change, int $translation_id, string $reason, array $counts, array $flags, int $mt_chars, int $mt_requests, int $import_generation, ?array $state ): Outcome {
		$held = ChangeService::hold(
			$change,
			[
				'import_generation' => $import_generation,
				'state'             => $state,
			]
		);

		if ( 'held' === $held['status'] ) {
			return new Outcome( 'held', $reason, $translation_id, $held['id'], Policy::REVIEW, $counts, $flags, $mt_chars, $mt_requests );
		}

		return new Outcome( $held['status'], $held['reason'] ?? $reason, $translation_id, 0, Policy::REVIEW, $counts, $flags, $mt_chars, $mt_requests );
	}

	/**
	 * Record a proven no-op: the new source becomes the base and nothing is written to the post. Through RowCas over the
	 * row state_guard() observed (it refuses an open intent).
	 *
	 * @param \WP_Post                   $translation   Translation, as read under the lock.
	 * @param \WP_Post                   $source        Source.
	 * @param int                        $language_id   Language.
	 * @param array<string, mixed>       $read          The read under the lock.
	 * @phpstan-param LiveRead $read
	 * @param array<int, string>         $keys          The pair's keys.
	 * @param array<string, string|null> $source_values The source's values.
	 * @param string                     $source_hash   The source's hash.
	 * @param Proposal                   $proposal      The proposal.
	 * @param string                     $quality       The base quality the run used.
	 * @param int                        $prev_base     The base the run used (0 for a bootstrap).
	 * @param bool                       $other_base    Whether a revision is the base, not the state's.
	 * @param array<int, string>         $flags         The flags.
	 * @param bool                       $flagged       Whether the translation was Outdated when the run read it.
	 * @param bool                       $open_before   Whether the state records open work the translation still holds.
	 * @param string|null                $drift_status  The link status the run read, when only the source's fields moved; else null.
	 * @param bool                       $left_moved    A base key off the list has another value now (FieldDrift::left_keys()).
	 * @param array<int, object>         $cas           The renewed target lock and the observed row (state_guard()).
	 * @param bool                       $writer        Whether the replaced row granted this same text ({@see Proof::grants()}).
	 * @phpstan-param list<string> $flags
	 * @phpstan-param array{0: CasOwner, 1: CasSeen|null} $cas
	 * @return Outcome `unchanged`, or `outdated` when the translation was Outdated and the flag is not settled.
	 */
	private static function record_noop( \WP_Post $translation, \WP_Post $source, int $language_id, array $read, array $keys, array $source_values, string $source_hash, Proposal $proposal, string $quality, int $prev_base, bool $other_base, array $flags, bool $flagged, bool $open_before, ?string $drift_status, bool $left_moved, array $cas, bool $writer = false ): Outcome {
		$translation_id = $translation->ID;

		// An incomplete no-op keeps the previous state and base, so other options can still send the delta.
		if ( ( ! $proposal->complete || $left_moved ) && $prev_base > 0 ) {
			// A field change nothing applied (a new ACF row, a new field) is work for a person: Outdated, as a text change is.
			if ( ! $flagged && null !== $drift_status && '' !== $drift_status ) {
				$flagged = \PerfLocale\Plugin::get_instance()->group_repo()->update_link_status( $translation_id, $language_id, TranslationStatus::NeedsUpdate->value, '', \PerfLocale\Enum\ObjectType::Post, $drift_status );
			}

			return new Outcome( $flagged ? 'outdated' : 'unchanged', 'no_op', $translation_id, 0, '', self::int_map( $proposal->counts ), $flags );
		}

		$base_id = SyncRecorder::capture_base( $source, $source_values );

		if ( SyncRecorder::SOURCE_UNREAD === $base_id ) {
			return new Outcome( 'busy', 'source_read', $translation_id );
		}

		if ( $base_id <= 0 ) {
			return new Outcome( 'failed', 'base', $translation_id );
		}

		// The observed row's, not the engine's (a revision base has none). Over a revision base an older map keeps its mismatches only.
		$seen = null === $cas[1] ? null : ResyncRepository::seen_state( $cas[1] );
		$kept = $other_base ? SyncRecorder::carried_owned( $seen, $language_id, $translation_id ) : SyncRecorder::owned_after_write( $seen, $language_id, [] );

		if ( null === $kept ) {
			return new Outcome( 'busy', 'meta_read', $translation_id );
		}

		$complete = $proposal->complete && [] === Policy::counted_flags( $flags ) && ! $open_before;

		$recorded = SyncRecorder::after_write_cas(
			$cas[0],
			$cas[1],
			$translation_id,
			$source->ID,
			$language_id,
			$base_id,
			[
				'how'                     => SyncRecorder::HOW_UNCHANGED,
				'base_quality'            => $quality,
				'prev_base_id'            => $prev_base,
				'source_hash'             => $source_hash,
				'fields_hash'             => Store::fields_digest( $source_values ),
				'translation_hash'        => $read['hash'],
				'translation_fields_hash' => Store::digest_for_keys( $keys, $read['fields'] ),
				'complete'                => $complete ? 1 : 0,
				'fields_owned'            => $kept,
				'fields_unknown'          => ChangeBuilder::unknown_keys( $proposal ),
				'block_map'               => $proposal->block_map,
				SyncRecorder::WRITER      => $writer,
			]
		);

		// No flag is settled on a state that was never recorded; a row changed since the observe is stale.
		if ( ! $recorded->done() ) {
			return self::cas_outcome( $recorded, new Outcome( 'failed', 'state', $translation_id ), $translation_id );
		}

		$settled = $complete && SyncRecorder::settles( $quality );

		if ( $settled ) {
			$base = ( new ResyncRepository() )->base( $base_id );

			if ( null !== $base ) {
				SyncRecorder::settle_flag( $translation_id, $language_id, $source->ID, $base, true, $quality, $translation->post_status );
			}
		}

		return new Outcome( $flagged && ! $settled ? 'outdated' : 'unchanged', 'no_op', $translation_id, 0, '', self::int_map( $proposal->counts ), $flags );
	}

	/**
	 * Whether a person's edit held this row before 1.0.8.3 listed the open fields: this run completes it in place, so that a
	 * bulk Keep can judge it. Not an estimate or a state-only run.
	 *
	 * @param array{reason: string, summary: string} $row The narrow row.
	 * @param RunOptions                             $o   The run's options.
	 * @return bool
	 */
	private static function held_before_lists( array $row, RunOptions $o ): bool {
		return 'human_edit' === $row['reason'] && ! $o->dry_run && ! $o->record_only && ! $o->start_now
			&& ! array_key_exists( 'fields_open', PendingChangeRepository::decode( $row['summary'] ) );
	}

	/**
	 * Whether a stored row is the proposal this run would make: same source and translation state, same options.
	 * Field digests count too, so a field-only change is proposed and a row the write path would refuse is superseded.
	 *
	 * @param array{base_hash: string, summary: string} $row           The narrow row.
	 * @param string                                    $source_hash   The source's hash now.
	 * @param string                                    $source_fields The source's field digest over the pair's keys now.
	 * @param array<string, mixed>                      $read          The translation's live read.
	 * @phpstan-param LiveRead $read
	 * @param string                                    $options_hash  The run's options hash.
	 * @return bool
	 */
	private static function same_proposal( array $row, string $source_hash, string $source_fields, array $read, string $options_hash ): bool {
		$summary = PendingChangeRepository::decode( $row['summary'] );

		return Scalar::str( $summary['source_hash'] ?? '' ) === $source_hash
			&& Scalar::str( $summary['fields_hash'] ?? '' ) === $source_fields
			&& $row['base_hash'] === $read['hash']
			&& Scalar::str( $summary['base_fields_hash'] ?? '' ) === $read['digest']
			&& Scalar::str( $summary['options_hash'] ?? '' ) === $options_hash;
	}

	/**
	 * Whether a pending row still stands for a source saved since: its base and the live source differ only in
	 * whitespace between blocks, all else as same_proposal(). The base is read only when the rest matches.
	 *
	 * @param array{base_hash: string, summary: string} $row           The pending row, narrow.
	 * @param \WP_Post                                  $source        The source.
	 * @param string                                    $source_fields The source's field digest over the pair's keys now.
	 * @param array<string, mixed>                      $read          The translation's live read.
	 * @phpstan-param LiveRead $read
	 * @param string                                    $options_hash  The run's options hash.
	 * @param int                                       $bound         Most text bytes the base's document may hold.
	 * @return bool
	 */
	private static function same_but_separators( array $row, \WP_Post $source, string $source_fields, array $read, string $options_hash, int $bound ): bool {
		$summary = PendingChangeRepository::decode( $row['summary'] );

		if ( Scalar::str( $summary['fields_hash'] ?? '' ) !== $source_fields
			|| $row['base_hash'] !== $read['hash']
			|| Scalar::str( $summary['base_fields_hash'] ?? '' ) !== $read['digest']
			|| Scalar::str( $summary['options_hash'] ?? '' ) !== $options_hash
		) {
			return false;
		}

		$base_id = Scalar::int( $summary['base_id'] ?? 0 );
		$repo    = new ResyncRepository();

		if ( PHP_INT_MAX !== $bound && $base_id > 0 ) {
			$bytes = $repo->base_bytes( $base_id );

			// An unknown size is never read.
			if ( false === $bytes || PostReads::too_large( [ $base_id => $bytes ], $base_id, $bound ) ) {
				return false;
			}
		}

		$base     = $base_id > 0 ? $repo->base( $base_id ) : null;
		$document = null === $base ? null : SyncRecorder::base_document( $base );

		if ( null === $document || $document['title'] !== $source->post_title || $document['excerpt'] !== $source->post_excerpt ) {
			return false;
		}

		return Composer::whitespace_only( BlockScanner::scan( $document['content'] ), BlockScanner::scan( $source->post_content ) );
	}

	/**
	 * The requests with their context: the configured level, else section only, else none, so the pair stays
	 * within the request cap. The level is chosen before `perflocale/mt/context` runs (once per unit).
	 *
	 * @param Prepared                         $prepared       The prepared pair.
	 * @param array<int, array<string, mixed>> $requests       The requests.
	 * @param TranslationService               $service        The service.
	 * @param \WP_Post                         $source         The source.
	 * @param int                              $translation_id The translation.
	 * @param string                           $source_lang    Source language slug.
	 * @param string                           $target_lang    Target language slug.
	 * @param RunOptions                       $o              The run's options.
	 * @phpstan-param list<array{index: int|string, text: string, format: string}> $requests
	 * @return array{0: list<array{index: int|string, text: string, format: string, context?: string}>, 1: bool} The requests and whether the provider bills their context.
	 */
	private static function with_context( Prepared $prepared, array $requests, TranslationService $service, \WP_Post $source, int $translation_id, string $source_lang, string $target_lang, RunOptions $o ): array {
		$settings = \PerfLocale\Plugin::get_instance()->settings();
		$mode     = ContextSettings::mode( $settings );

		if ( ContextBuilder::MODE_OFF === $mode ) {
			return [ $requests, false ];
		}

		$provider = $service->get_provider();

		if ( ! $service->provider_supports_context( $provider ) ) {
			return [ $requests, false ];
		}

		$provider_id = $provider->get_id();
		$size        = UnitTranslator::batch_size( $provider_id );

		/**
		 * Filters how many provider requests the context of one pair may need; over it, less context is sent.
		 *
		 * @internal Not public: the context setting is the cost control.
		 * @hook perflocale/resync/max_requests_per_pair
		 * @since 1.0.8
		 *
		 * @param int    $requests    Default 10.
		 * @param string $provider_id The provider.
		 */
		$cap   = max( 1, Scalar::int( apply_filters( 'perflocale/resync/max_requests_per_pair', 10, $provider_id ) ) );
		$limit = max( $cap, UnitTranslator::request_count( $requests, $size ) );

		$configured = self::context_settings();
		$levels     = [ $configured ];

		if ( ContextBuilder::MODE_SECTION !== $mode || $configured['previous'] ) {
			$levels[] = [
				'mode'     => ContextBuilder::MODE_SECTION,
				'previous' => false,
			] + $configured;
		}

		$chosen = null;

		foreach ( $levels as $level ) {
			if ( UnitTranslator::request_count( self::attach_contexts( $requests, ContextBuilder::build( $prepared, $requests, $level, null ) ), $size ) <= $limit ) {
				$chosen = $level;
				break;
			}
		}

		if ( null === $chosen ) {
			return [ $requests, false ];
		}

		$args = [
			'object_type'               => self::object_type( $source->post_type ),
			'object_id'                 => $translation_id,
			'source_object_id'          => $source->ID,
			'post_type'                 => $source->post_type,
			'source_language'           => $source_lang,
			'target_language'           => $target_lang,
			'trigger'                   => $o->trigger,
			'provider'                  => $provider_id,
			'provider_supports_context' => true,
			'job_id'                    => $o->job_id,
			'user_id'                   => get_current_user_id(),
		];

		$with = self::attach_contexts( $requests, ContextBuilder::build( $prepared, $requests, $chosen, $args ) );

		if ( UnitTranslator::request_count( $with, $size ) > $limit ) {
			return [ $requests, false ];
		}

		return [ $with, $service->context_billed( $provider ) ];
	}

	/**
	 * The context settings that shape a proposal's hash; [] when no context would be sent.
	 *
	 * @param RunOptions $o The run's options.
	 * @return array<string, mixed>
	 */
	private static function hash_context( RunOptions $o ): array {
		if ( ! $o->machine ) {
			return [];
		}

		$context = self::context_settings();

		if ( ContextBuilder::MODE_OFF === $context['mode'] ) {
			return [];
		}

		$plugin  = \PerfLocale\Plugin::get_instance();
		$service = new TranslationService( $plugin->settings(), $plugin->cache() );

		try {
			return $service->provider_supports_context( $service->get_provider() ) ? $context : [];
		} catch ( \RuntimeException $e ) {
			return [];
		}
	}

	/**
	 * The machine-translation context settings.
	 *
	 * @return array{mode: string, neighbours: int, previous: bool, max_chars: int}
	 */
	private static function context_settings(): array {
		$settings = \PerfLocale\Plugin::get_instance()->settings();

		return [
			'mode'       => ContextSettings::mode( $settings ),
			'neighbours' => ContextSettings::neighbours( $settings ),
			'previous'   => ContextSettings::previous( $settings ),
			'max_chars'  => ContextSettings::max_chars( $settings ),
		];
	}

	/**
	 * The requests with their contexts.
	 *
	 * @param array<int, array<string, mixed>> $requests The requests.
	 * @param array<int, string>               $contexts Context per request.
	 * @phpstan-param list<array{index: int|string, text: string, format: string}> $requests
	 * @return list<array{index: int|string, text: string, format: string, context?: string}>
	 */
	private static function attach_contexts( array $requests, array $contexts ): array {
		foreach ( $requests as $i => $request ) {
			if ( '' !== ( $contexts[ $i ] ?? '' ) ) {
				$requests[ $i ]['context'] = $contexts[ $i ];
			}
		}

		return $requests;
	}

	/**
	 * The object type the context filter names for a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function object_type( string $post_type ): string {
		return match ( $post_type ) {
			'wp_template'      => 'template',
			'wp_template_part' => 'template_part',
			'wp_block'         => 'pattern',
			'wp_navigation'    => 'navigation',
			default            => 'post',
		};
	}

	/**
	 * Why machine mode is unavailable now (`mt_disabled`, `no_capability`, `no_provider`); '' when available.
	 *
	 * @param TranslationService $service The service.
	 * @return string
	 */
	public static function mt_unavailable( TranslationService $service ): string {
		if ( ! \PerfLocale\Plugin::get_instance()->settings()->mt_enabled() ) {
			return 'mt_disabled';
		}

		if ( ! current_user_can( 'perflocale_use_mt' ) ) {
			return 'no_capability';
		}

		try {
			$service->get_provider();
		} catch ( \RuntimeException $e ) {
			return 'no_provider';
		}

		return '';
	}

	/**
	 * Rejoin keyword-list pieces into their field's text. A list with an unusable or missing piece takes the
	 * translation's own value whole (none when it has none) and flags the pair's quality.
	 *
	 * @param array<string, string> $field_texts Machine outputs per field key, pieces included.
	 * @param array<string, int>    $lists       Pieces sent per keyword-list key.
	 * @param array<string, mixed>  $current     The translation's field values as read.
	 * @return array{0: array<string, string>, 1: bool} The outputs, and whether a list failed.
	 */
	private static function join_lists( array $field_texts, array $lists, array $current ): array {
		$failed = false;

		foreach ( $lists as $key => $count ) {
			$pieces = [];

			for ( $n = 0; $n < $count; $n++ ) {
				$piece = $key . self::LIST_PIECE . $n;

				if ( isset( $field_texts[ $piece ] ) ) {
					$pieces[] = $field_texts[ $piece ];
				}

				unset( $field_texts[ $piece ] );
			}

			$joined = KeywordList::join( $pieces, $count );

			if ( null === $joined ) {
				$failed = true;

				if ( is_string( $current[ $key ] ?? null ) && '' !== $current[ $key ] ) {
					$field_texts[ $key ] = $current[ $key ];
				}
				continue;
			}

			$field_texts[ $key ] = $joined;
		}

		return [ $field_texts, $failed ];
	}

	/**
	 * The provider format of a meta key, as MetaTranslator asks it: 'text', 'copy', 'keywords' or 'html'.
	 *
	 * @param string   $key    Meta key.
	 * @param \WP_Post $source Source.
	 * @return string
	 */
	private static function field_format( string $key, \WP_Post $source ): string {
		/** This filter is documented in src/MachineTranslation/MetaTranslator.php */
		$format = apply_filters( 'perflocale/mt/meta_key_format', 'html', $key, $source->post_type, $source->ID );

		return match ( $format ) {
			'text', \PerfLocale\MachineTranslation\MetaTranslator::FORMAT_COPY, KeywordList::FORMAT => $format,
			default => 'html',
		};
	}

	/**
	 * The flags, sorted, each once.
	 *
	 * @param array<int, string> $flags Flags.
	 * @return list<string>
	 */
	private static function flag_list( array $flags ): array {
		$flags = array_values( array_unique( $flags ) );
		sort( $flags, SORT_STRING );

		return $flags;
	}

	/**
	 * A decoded value as a string => string map.
	 *
	 * @param mixed $value Value.
	 * @return array<string, string>
	 */
	private static function string_map( mixed $value ): array {
		$out = [];

		foreach ( is_array( $value ) ? $value : [] as $key => $item ) {
			if ( is_string( $item ) ) {
				$out[ (string) $key ] = $item;
			}
		}

		return $out;
	}

	/**
	 * The integer counts of a summary or a count map.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array<string, int>
	 */
	private static function int_map( array $values ): array {
		$out = [];

		foreach ( $values as $key => $value ) {
			if ( is_int( $value ) ) {
				$out[ (string) $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The parts whose change since the base the least view leaves out, as review flags: only the raw texts differ, or the
	 * tags the filter took out do.
	 *
	 * @param array<int, array<string, mixed>> $raw   Source and base document as stored.
	 * @param array<int, array<string, mixed>> $clean The same two as filtered.
	 * @return list<string> `left_out_title`, `left_out_content`, `left_out_excerpt`.
	 */
	private static function left_out( array $raw, array $clean ): array {
		$out = [];

		foreach ( [ 'title', 'content', 'excerpt' ] as $part ) {
			[ $now, $was ]           = [ Scalar::str( $raw[0][ $part ] ?? '' ), Scalar::str( $raw[1][ $part ] ?? '' ) ];
			[ $now_least, $was_least ] = [ Scalar::str( $clean[0][ $part ] ?? '' ), Scalar::str( $clean[1][ $part ] ?? '' ) ];

			if ( $now !== $was && ( $now_least === $was_least || self::removed_tags( $now, $now_least ) !== self::removed_tags( $was, $was_least ) ) ) {
				$out[] = 'left_out_' . $part;
			}
		}

		return $out;
	}

	/**
	 * The tags of a text its filtered copy lacks, each with how often, sorted.
	 *
	 * @param string $raw   Text as stored.
	 * @param string $clean Filtered copy.
	 * @return array<string, int>
	 */
	private static function removed_tags( string $raw, string $clean ): array {
		// A tag core only spells anew is none.
		if ( ! MarkupRemoval::found( $raw, $clean ) ) {
			return [];
		}

		$out = [];

		// Entities as kses writes them, so a link's `&` is no removed tag.
		foreach ( [ [ wp_kses_normalize_entities( $raw ), 1 ], [ $clean, -1 ] ] as [ $text, $step ] ) {
			// A script or style with its code is one item; a quoted `>` ends no tag.
			if ( false === preg_match_all( '#<(script|style)\b.*?</\1\s*>|<[^\s<>"\']++(?:"[^"]*+"|\'[^\']*+\'|[^<>"\'])*+>#is', $text, $tags ) ) {
				// A PCRE limit: the whole text counts, so a change is named.
				return [ $raw => 1 ];
			}

			foreach ( $tags[0] as $n => $tag ) {
				if ( '' === $tags[1][ $n ] ) {
					// By name and sorted attributes: core changes their order, the case, the quotes, a style's last `;` and `/>`.
					preg_match_all( '/([^\s=\/>"\'<]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>"\']+))?/', $tag, $parts );
					$parts = array_map( static fn ( string $key, string $value ): string => strtolower( $key ) . '=' . trim( $value, "\"' ;" ), $parts[1], $parts[2] );
					$name  = (string) array_shift( $parts );
					sort( $parts, SORT_STRING );
					$tag = ( str_starts_with( $tag, '</' ) ? '/' : '' ) . $name . ' ' . implode( ' ', $parts );
				}

				$out[ $tag ] = ( $out[ $tag ] ?? 0 ) + $step;
			}
		}

		$out = array_filter( $out, static fn ( int $count ): bool => $count > 0 );
		ksort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * A document's block paths as anchors resolve them (Aligner::index()); null when unparsed.
	 *
	 * @param string $content Block markup.
	 * @return list<string>|null
	 */
	private static function block_paths( string $content ): ?array {
		$tree = BlockScanner::scan( $content );

		if ( ! $tree->supported ) {
			return null;
		}

		$out  = [];
		$walk = static function ( BlockNode $node, string $key ) use ( &$walk, &$out ): void {
			if ( $node->is_freeform() ) {
				return;
			}

			$out[] = $key;

			foreach ( $node->children as $child ) {
				$walk( $child, $key . '.' . $child->path->index );
			}
		};

		foreach ( $tree->nodes as $node ) {
			$walk( $node, (string) $node->path->index );
		}

		return $out;
	}
}
