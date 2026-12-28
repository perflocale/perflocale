<?php
/**
 * Fill a missing or empty translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Automation\ChangeService;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Background\Jobs\ContentResyncJob;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Helper;
use PerfLocale\MachineTranslation\CostEstimator;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Translation\BlockTemplateSupport;
use PerfLocale\Translation\PostTranslationManager;
use PerfLocale\Translation\StubTitle;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills one pair whose translation is missing or empty, as the current user, with the bulk job's checks: machine
 * translated or created empty. An existing empty translation is filled only while not live and is read again just
 * before the write (one a person changed meanwhile is left: `stale`).
 */
final class Filler {

	/** Posts, pages and other types. */
	public const ROUTE_POST = 'post';

	/** Templates and template parts. */
	public const ROUTE_TEMPLATE = 'template';

	/** Synced patterns and navigation menus. */
	public const ROUTE_COPY = 'copy';

	/** Busy reason of a machine fill whose character count could not be read: nothing was sent. */
	public const CHARS_UNREAD = 'chars_read';

	/** Types copied by the translation manager with their content. */
	private const COPY_TYPES = [ 'wp_block', 'wp_navigation' ];

	/** Exception message that stops translate_post() before it writes over a changed translation. */
	private const CHANGED = 'perflocale_fill_translation_changed';

	/** Busy reason and translate_post()'s stop: a read failed after a paid send and before the write; the paid answers stay. */
	private const UNREAD = 'state_read';

	/** Exception message that stops translate_post() before it writes after an import. */
	private const IMPORTED = 'perflocale_fill_import_ran';

	/** The guard's message, and the locked write's answer, when the user may no longer edit the translation. */
	private const NOT_EDITABLE = 'perflocale_fill_not_editable';

	/**
	 * The route of a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function route( string $post_type ): string {
		if ( BlockTemplateSupport::is_template_type( $post_type ) ) {
			return self::ROUTE_TEMPLATE;
		}

		return in_array( $post_type, self::COPY_TYPES, true ) ? self::ROUTE_COPY : self::ROUTE_POST;
	}

	/**
	 * Whether an existing empty translation of this status is filled: not while live (that needs a reviewed update).
	 * Private is not live: a private original's copy starts private, and is filled also once the original is published.
	 *
	 * @param string $post_status The translation's status.
	 * @return bool
	 */
	public static function fills_empty( string $post_status ): bool {
		return ! in_array( $post_status, [ 'publish', 'future' ], true );
	}

	/**
	 * The transient key of a machine fill's kept outputs, per blog, source, language and route (no translation yet).
	 *
	 * @param int    $source_id   Source id.
	 * @param int    $language_id Language id.
	 * @param string $route       The type's route.
	 * @return string
	 */
	public static function units_key( int $source_id, int $language_id, string $route ): string {
		return 'perflocale_resync_units_' . md5( get_current_blog_id() . ':fill:' . $source_id . ':' . $language_id . ':' . $route );
	}

	/**
	 * Whether an existing empty translation, read now, is still empty, not live and (given) still with `$title` and `$excerpt`.
	 *
	 * @param int         $translation_id Translation id.
	 * @param string|null $title          The title the fill's selection read; null: not checked.
	 * @param string|null $excerpt        The excerpt the fill's selection read; null: not checked.
	 * @return bool
	 */
	private static function still_empty( int $translation_id, ?string $title = null, ?string $excerpt = null ): bool {
		wp_cache_delete( $translation_id, 'posts' );
		$now = get_post( $translation_id );

		return $now instanceof \WP_Post && '' === $now->post_content && self::fills_empty( $now->post_status ) && ( null === $title || $title === $now->post_title )
			&& ( null === $excerpt || $excerpt === $now->post_excerpt );
	}

	/**
	 * Why still_empty() or as_inserted(), called just before, said no: 'stale', or UNREAD for a failed read, which
	 * proves no change.
	 *
	 * @return string
	 */
	private static function refusal(): string {
		global $wpdb;

		return $wpdb instanceof \wpdb && '' !== $wpdb->last_error ? self::UNREAD : 'stale';
	}

	/**
	 * Whether the user may edit an existing translation as its row is now: asked again after the provider's answer.
	 *
	 * @param int $translation_id Translation id.
	 * @return bool
	 */
	private static function still_editable( int $translation_id ): bool {
		wp_cache_delete( $translation_id, 'posts' );

		return Helper::user_can_edit_object( $translation_id );
	}

	/**
	 * Whether a machine fill keeps an existing empty translation's excerpt (a WooCommerce short description): one that
	 * is not empty and not the source's is a person's, neither sent nor written.
	 *
	 * @param \WP_Post $translation The existing empty translation, as the selection read it.
	 * @param \WP_Post $source      The source.
	 * @return bool
	 */
	public static function keeps_excerpt( \WP_Post $translation, \WP_Post $source ): bool {
		return ! StubTitle::excerpt_copied( (string) $translation->post_excerpt, (string) $source->post_excerpt );
	}

	/**
	 * Whether a machine fill keeps an existing empty translation's title. A title that is a copy (the source's or the
	 * recorded stub title) is filled; any other is a person's and is neither sent nor written.
	 *
	 * @param \WP_Post $translation The existing empty translation, as the selection read it.
	 * @param \WP_Post $source      The source.
	 * @param string   $slug        The translation's language.
	 * @return bool
	 */
	public static function keeps_title( \WP_Post $translation, \WP_Post $source, string $slug ): bool {
		$keeps = self::typed_title( $translation, $source );

		/**
		 * Filters whether a machine fill of an existing empty translation keeps its title instead of translating it.
		 * Default: kept when not empty and not a copy of a source or stub title. Only tightens: true keeps it; false or a
		 * non-bool keeps the default.
		 *
		 * @internal
		 * @hook  perflocale/resync/fill_keeps_title
		 * @since 1.0.8
		 *
		 * @param bool   $keeps          Whether the title is kept.
		 * @param int    $translation_id The translation.
		 * @param int    $source_id      The source.
		 * @param string $language_slug  The translation's language.
		 */
		$filtered = apply_filters( 'perflocale/resync/fill_keeps_title', $keeps, (int) $translation->ID, (int) $source->ID, $slug );

		return $keeps || true === $filtered;
	}

	/**
	 * The default of keeps_title(): whether no stub or source title explains the translation's title.
	 *
	 * @param \WP_Post $translation The translation.
	 * @param \WP_Post $source      The source.
	 * @return bool
	 */
	private static function typed_title( \WP_Post $translation, \WP_Post $source ): bool {
		// A failed read keeps the title.
		return true !== StubTitle::copied( (int) $translation->ID, (string) $translation->post_title, (string) $source->post_title );
	}

	/**
	 * Fill one pair.
	 *
	 * @param \WP_Post   $source      The source (the default-language member of its group).
	 * @param int        $language_id The language.
	 * @param string     $mode        `machine` or `empty`.
	 * @param RunOptions $o           The run's options.
	 * @return Outcome `filled` (reason `title_kept` or `excerpt_kept` when a person's title or excerpt was kept), `created`, `linked` (a copy existed: a resync pair), `fill` (dry run), `stale`, or why not.
	 */
	public static function fill( \WP_Post $source, int $language_id, string $mode, RunOptions $o ): Outcome {
		$charge = $o->budget();

		// Every send of the pair, the hooks' included, is charged to the run's total where the month is (advisor M2).
		if ( null !== $charge && ! \PerfLocale\MachineTranslation\AbstractProvider::charge_open( $charge ) ) {
			return \PerfLocale\MachineTranslation\AbstractProvider::with_send_charge( $charge, static fn (): Outcome => self::fill( $source, $language_id, $mode, $o ) );
		}

		if ( ! Store::available() ) {
			return new Outcome( 'unavailable' );
		}

		// No fill while an import runs; one that starts later refuses every write below.
		$import_generation = ChangeService::import_fence();

		if ( null === $import_generation ) {
			return new Outcome( 'busy', 'import' );
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$langs    = $plugin->lang_repo();
		$language = $langs->find( $language_id );
		$default  = $langs->get_default();
		$slug     = Scalar::str( Scalar::prop( $language, 'slug' ) );
		$def_slug = Scalar::str( Scalar::prop( $default, 'slug' ) );

		if ( '' === $slug || '' === $def_slug || $slug === $def_slug ) {
			return new Outcome( 'no_source', 'language' );
		}

		if ( in_array( $source->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			return new Outcome( 'no_source', 'source' );
		}

		$manager      = new PostTranslationManager( $plugin->cache(), $plugin->settings() );
		$translations = GroupLinks::read_of( $source->ID );

		if ( null === $translations ) {
			return new Outcome( 'busy', PairRunner::READ_UNREAD );
		}

		if ( ( $translations[ $def_slug ] ?? 0 ) !== $source->ID ) {
			return new Outcome( 'no_source', 'not_default' );
		}

		if ( 'publish' !== $source->post_status && ! $o->per_post ) {
			return new Outcome( 'no_source', 'unpublished' );
		}

		$scope_args = [
			'trigger'      => $o->trigger,
			'language_ids' => [ $language_id ],
			'user_id'      => get_current_user_id(),
		];

		if ( ! Scope::includes( $source, $scope_args ) ) {
			return new Outcome( 'out_of_scope' );
		}

		$translation_id = Scalar::int( $translations[ $slug ] ?? 0 );
		$translation    = $translation_id > 0 ? get_post( $translation_id ) : null;

		if ( $translation_id > 0 && ( ! $translation instanceof \WP_Post || $translation->ID !== $translation_id ) ) {
			return new Outcome( 'busy', PostTarget::ROW_UNREADABLE, $translation_id );
		}

		if ( $translation instanceof \WP_Post && 'trash' === $translation->post_status ) {
			return new Outcome( 'target_gone', '', $translation_id );
		}

		$exists = $translation instanceof \WP_Post;

		$route = self::route( $source->post_type );
		$redo  = null;

		if ( $exists && '' !== $translation->post_content ) {
			// This fill saved the text and stopped before its custom fields: it goes on with the answers it was paid for.
			$redo = ContentResyncJob::FILL_EMPTY === $mode || self::ROUTE_POST !== $route ? [] : self::unfinished( $source, $slug, $language_id, $translation_id );

			if ( null === $redo ) {
				return new Outcome( 'busy', PairRunner::READ_UNREAD, $translation_id );
			}

			if ( [] === $redo ) {
				return new Outcome( 'linked', '', $translation_id );
			}

			// Another job saved it since and has not finished: its own.
			if ( '' === $redo['mark'] ) {
				return new Outcome( 'busy', 'other_job', $translation_id );
			}
		}

		if ( $exists && null === $redo && ! self::fills_empty( $translation->post_status ) ) {
			return new Outcome( 'empty', 'published', $translation_id );
		}

		// The bulk job's checks.
		if ( ! Helper::user_can_copy_translation_source( $source->ID ) ) {
			return new Outcome( 'skipped_permission', '', $translation_id );
		}

		if ( $exists ) {
			if ( ! Helper::user_can_edit_object( $translation_id ) ) {
				return new Outcome( 'skipped_permission', '', $translation_id );
			}
		} else {
			$copy_from = $manager->get_copy_source_id( $source->ID, $slug );

			if ( $copy_from > 0 && ! Helper::user_can_copy_translation_source( $copy_from ) ) {
				return new Outcome( 'skipped_permission' );
			}

			if ( ! Helper::user_can_create_like( $copy_from > 0 ? $copy_from : $source->ID ) ) {
				return new Outcome( 'skipped_permission' );
			}
		}

		if ( ContentResyncJob::FILL_EMPTY === $mode ) {
			return self::fill_empty( $source, $slug, $route, $translation_id, $o, $manager, $import_generation );
		}

		$mt_why = self::mt_unavailable( $plugin->settings() );

		// A password-protected source the site does not send counts as MT unavailable for it.
		if ( '' === $mt_why && ! TranslationService::may_send_post( $source, 'resync_fill' ) ) {
			$mt_why = 'password_protected';
		}

		if ( '' !== $mt_why ) {
			return new Outcome( $exists ? 'empty' : 'missing', 'mt_unavailable', $translation_id, 0, '', [], [], 0, 0, $mt_why );
		}

		/** @var array{mark: string, title: bool, excerpt: bool}|null $redo */
		// Decided before anything is sent: a person's title is neither sent nor written.
		$keep_title   = null !== $redo ? $redo['title'] : $translation instanceof \WP_Post && self::ROUTE_POST === $route && self::keeps_title( $translation, $source, $slug );
		$fields       = Scope::fields_included( $scope_args );
		$owner        = TranslationService::read_content_owner( $source->ID, $translation_id );
		$keep_excerpt = null !== $redo ? $redo['excerpt'] : $translation instanceof \WP_Post && self::ROUTE_POST === $route && self::keeps_excerpt( $translation, $source );

		// An unread builder owner is never "not owned" or 0: nothing is sent, the pair is left for the next run.
		if ( null === $owner ) {
			return new Outcome( 'busy', self::CHARS_UNREAD, $translation_id );
		}

		$owned    = '' !== $owner;
		$estimate = ( new CostEstimator( $plugin->settings() ) )->fill_chars( $source->ID, $fields, $owned, $keep_title, $keep_excerpt );

		if ( null === $estimate ) {
			return new Outcome( 'busy', self::CHARS_UNREAD, $translation_id );
		}

		$chars = $estimate['total'];

		// A unit route's estimate is machine_copy()'s own count, which its run is held to.
		if ( $o->dry_run && self::ROUTE_POST === $route ) {
			$chars -= null === $redo ? 0 : min( $chars, self::paid_chars( $source, $slug, $language_id, new TranslationService( $plugin->settings(), $plugin->cache() ) ) );

			return new Outcome( 'fill', '', $translation_id, 0, '', [ 'created' => $exists ? 0 : 1, 'post_fill' => 1 ], [], $chars );
		}

		$service = new TranslationService( $plugin->settings(), $plugin->cache() );

		// A unit route prices only what its checkpoint does not hold (machine_copy()).
		if ( self::ROUTE_POST === $route ) {
			// Every open run total before the monthly limit: a post fill that cannot finish is not started (null: unread).
			// translate_post() counts a kept title or excerpt against the monthly limit too, so check its count before any request.
			$fits  = $chars <= 0 ? true : \PerfLocale\MachineTranslation\AbstractProvider::charges_admit( $chars );
			$limit = null;

			if ( true === $fits ) {
				$limit = self::over_monthly( $service, $keep_title || $keep_excerpt ? max( $chars, TranslationService::cap_chars( $source, $owned ) ) : $chars, $translation_id, $chars );
			}

			// Too much as a whole: a fill that waited sends only the texts it has no kept answer for, so only those must fit.
			if ( false === $fits || 'limit' === $limit?->status ) {
				$paid = min( $chars, self::paid_chars( $source, $slug, $language_id, $service ) );

				if ( $paid > 0 ) {
					$chars -= $paid;
					$fits   = \PerfLocale\MachineTranslation\AbstractProvider::charges_admit( $chars );
					$limit  = true !== $fits || 0 === $chars ? null : self::over_monthly( $service, $chars, $translation_id, $chars );
				}
			}

			if ( true !== $fits ) {
				return self::not_admitted( $fits, $o, $translation_id, $chars );
			}

			if ( null !== $limit ) {
				return $limit;
			}

			return self::machine_post( $source, $slug, $language_id, $translation_id, $fields, $chars, $estimate['post'], $o, $service, $import_generation, $translation instanceof \WP_Post ? $translation : null, $keep_title, $keep_excerpt, $redo['mark'] ?? '' );
		}

		$kept    = [
			'key'    => '',
			'chunks' => 0,
		];
		$sent    = [
			'chars'    => 0,
			'requests' => 0,
		];
		$outcome = self::machine_copy( $source, $slug, $language_id, $route, $translation_id, $o, $service, $manager, $kept, $import_generation, $sent )->with_spend( $sent['chars'], $sent['requests'] );

		UnitTranslator::settle( $kept, $outcome->status, $outcome->reason );

		return $outcome;
	}

	/**
	 * The outcome of a fill an open run total does not admit: unread, or past it.
	 *
	 * @param bool|null  $fits           charges_admit(): false or null.
	 * @param RunOptions $o              Options.
	 * @param int        $translation_id The translation, 0 when missing.
	 * @param int        $chars          Characters still to send.
	 * @return Outcome
	 */
	private static function not_admitted( ?bool $fits, RunOptions $o, int $translation_id, int $chars ): Outcome {
		return null === $fits
			? new Outcome( ContentResyncJob::UNREAD, RunBudget::REASON, $translation_id )
			: new Outcome( 'needs_estimate', PairRunner::budget_reason( $o ), $translation_id, 0, '', [], [], $chars );
	}

	/**
	 * An empty fill: a missing post becomes an empty draft, a missing template, part, pattern or menu its copy.
	 *
	 * @param \WP_Post               $source         Source.
	 * @param string                 $slug           Target language slug.
	 * @param string                 $route          The type's route.
	 * @param int                    $translation_id The existing empty translation, 0 when missing.
	 * @param RunOptions             $o              Options.
	 * @param PostTranslationManager $manager        Translation manager.
	 * @param int                    $import_generation The fill's import_fence().
	 * @return Outcome
	 */
	private static function fill_empty( \WP_Post $source, string $slug, string $route, int $translation_id, RunOptions $o, PostTranslationManager $manager, int $import_generation ): Outcome {
		if ( $translation_id > 0 ) {
			return new Outcome( 'empty', '', $translation_id );
		}

		if ( $o->dry_run ) {
			return new Outcome( 'fill', '', 0, 0, '', [ 'created' => 1 ] );
		}

		if ( ChangeService::import_moved( $import_generation ) ) {
			return new Outcome( 'busy', 'import' );
		}

		$created = false;

		if ( self::ROUTE_TEMPLATE === $route ) {
			$id = \PerfLocale\Translation\BlockTemplateWrites::ensure_translation( $source, $slug, $created );
		} else {
			$id = $manager->create_translation( $source->ID, $slug, self::ROUTE_COPY === $route, \PerfLocale\Enum\SourceType::Manual, $created );
		}

		$id = is_int( $id ) ? $id : 0;

		if ( $id <= 0 ) {
			return new Outcome( 'missing', self::ROUTE_TEMPLATE === $route ? 'not_created' : 'failed' );
		}

		return $created ? new Outcome( 'created', '', $id ) : new Outcome( 'linked', '', $id );
	}

	/**
	 * The `perflocale/mt/pre_translate` callback that does not send a kept title (slot 0) or excerpt (slot 2).
	 *
	 * @param array $slots Kept slots.
	 * @phpstan-param list<int> $slots
	 * @return \Closure
	 */
	private static function unsent_filter( array $slots ): \Closure {
		return static function ( $texts ) use ( $slots ) {
			foreach ( $slots as $slot ) {
				if ( is_array( $texts ) && array_key_exists( $slot, $texts ) ) {
					$texts[ $slot ] = '';
				}
			}

			return $texts;
		};
	}

	/**
	 * A machine fill of a post-like type through whole-post translation, as the bulk job runs it. The job's clock
	 * is asked once before translate_post(), which sends several requests, so the pair can overrun its slice.
	 *
	 * @param \WP_Post           $source         Source.
	 * @param string             $slug           Target language slug.
	 * @param int                $language_id    Language.
	 * @param int                $translation_id The existing empty translation, 0 when missing.
	 * @param bool               $fields         Whether custom fields are in scope.
	 * @param int                $chars          Characters it sends.
	 * @param int                $post_chars     Post allowance excluding meta.
	 * @param RunOptions         $o              Options.
	 * @param TranslationService $service        The service.
	 * @param int                $import_generation The fill's import_fence().
	 * @param \WP_Post|null      $existing       The existing translation as the selection read it, null when missing.
	 * @param bool               $keep_title     Whether the fill keeps its title.
	 * @param bool               $keep_excerpt   Whether the fill keeps its excerpt.
	 * @param string             $redo           The pending mark of the translation this fill saved and did not finish; '' for none.
	 * @return Outcome
	 */
	private static function machine_post( \WP_Post $source, string $slug, int $language_id, int $translation_id, bool $fields, int $chars, int $post_chars, RunOptions $o, TranslationService $service, int $import_generation, ?\WP_Post $existing = null, bool $keep_title = false, bool $keep_excerpt = false, string $redo = '' ): Outcome {
		if ( null !== $o->before_request && ! ( $o->before_request )( 0 ) ) {
			return new Outcome( 'deferred', '', $translation_id );
		}

		self::ensure_skip_filter();

		$plugin  = \PerfLocale\Plugin::get_instance();
		$context = [
			'source_id'   => $source->ID,
			'target_slug' => $slug,
			'target_id'   => $language_id,
			'provider'    => Scalar::str( $plugin->settings()->get( 'mt_provider', '' ) ),
			'processed'   => 0,
			'total'       => 1,
		];

		/** This filter is documented in src/Background/Jobs/BulkTranslateJob.php */
		$pre = apply_filters( 'perflocale/mt/bulk/before_translate', null, $source->ID, $slug, $context );

		if ( null !== $pre ) {
			/** This action is documented in src/Background/Jobs/BulkTranslateJob.php */
			do_action(
				'perflocale/mt/bulk/after_translate',
				$source->ID,
				$slug,
				is_array( $pre ) ? $pre : [],
				array_merge(
					$context,
					[
						'short_circuited' => true,
						'error'           => '',
					]
				)
			);

			$id = is_array( $pre ) ? Scalar::int( $pre['post_id'] ?? 0 ) : 0;

			return $id > 0 ? new Outcome( 'filled', 'short_circuited', $id ) : new Outcome( 'skipped_decided', 'short_circuited', $translation_id );
		}

		$result  = [];
		$error   = '';
		$status  = 'failed';
		$reason  = 'provider';
		$unsent  = null;
		$wait    = null;
		$title   = $existing?->post_title;
		$excerpt = $existing?->post_excerpt;
		$refusal = null;

		// A job (a wait defers the pair) and a run with an approved total (a new approval goes on) keep each paid answer;
		// any run uses, then settles, answers kept earlier.
		$store   = [
			'key'    => '',
			'chunks' => 0,
		];
		$unkept  = false;
		$budget  = $o->budget();
		$answers = self::post_answers( $source, $slug, $language_id, $service, $store, $unkept, null !== $budget?->ceiling, [ $keep_title, $keep_excerpt ] );

		// Kept answers that could not be read are unknown: nothing is sent until they read or expire.
		if ( false === $answers ) {
			return new Outcome( ContentResyncJob::UNREAD, UnitTranslator::KEPT_UNREAD, $translation_id );
		}

		// After the provider, before translate_post() creates or writes anything.
		$guard = static function ( $translated ) use ( $translation_id, $title, $excerpt, $import_generation, $redo ) {
			if ( ChangeService::import_moved( $import_generation ) ) {
				throw new \RuntimeException( self::IMPORTED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed marker, caught below.
			}

			// A redo's row is proved by translate_post() against its mark.
			if ( $translation_id > 0 && '' === $redo && ! self::still_empty( $translation_id, $title, $excerpt ) ) {
				throw new \RuntimeException( 'stale' === self::refusal() ? self::CHANGED : self::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed marker, caught below.
			}

			if ( $translation_id > 0 && ! self::still_editable( $translation_id ) ) {
				throw new \RuntimeException( self::NOT_EDITABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed marker, caught below.
			}

			return $translated;
		};

		add_filter( 'perflocale/mt/post_translate', $guard, PHP_INT_MAX );

		// A kept title or excerpt is neither sent (an empty slot is skipped) nor written; the guard re-reads it before the write.
		$kept = array_keys(
			array_filter(
				[
					'title'   => $keep_title,
					'excerpt' => $keep_excerpt,
				]
			)
		);

		if ( [] !== $kept ) {
			$unsent = self::unsent_filter( array_map( static fn( string $slot ): int => 'title' === $slot ? 0 : 2, $kept ) );

			add_filter( 'perflocale/mt/pre_translate', $unsent, PHP_INT_MAX );
		}

		// Check the exact row translate_post() will send, including any change in builder ownership.
		$calls  = \PerfLocale\MachineTranslation\MtAdmission::calls();
		$mark   = null === $budget ? 0 : $budget->charged()[0];
		$send   = fn() => \PerfLocale\MachineTranslation\SendGate::within( \PerfLocale\MachineTranslation\SendOrigin::post( $source->ID, 'resync_fill' ), fn() => $service->translate_post( $source->ID, $slug, '', true, $fields, keep_slots: $kept, fill_chars: $post_chars, redo: '' !== $redo, marked: $redo ) );

		$service->keep_answers( $answers, redone: \PerfLocale\MachineTranslation\CallDeadline::resumable() );

		try {
			// The run's total, open as a send charge, alone holds every send of the pair (an add-on's after the post
			// included): one limit, one refusal; send_left() reports it.
			$result = null === $budget ? $send() : \PerfLocale\MachineTranslation\AbstractProvider::with_send_charge( $budget, $send );
			$status = Scalar::int( $result['post_id'] ?? 0 ) > 0 ? 'filled' : 'failed';
		} catch ( \PerfLocale\Concurrency\BreakerOpenException $e ) {
			$error  = $e->getMessage();
			$reason = 'provider_unavailable';
			$wait   = Outcome::provider_wait( $e, $translation_id );
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
			$wait  = Outcome::provider_wait( $e, $translation_id );

			if ( RunBudget::refused( $e ) ) {
				$refusal = $e;
			} elseif ( TranslationService::FILL_CHANGED === $error ) {
				$status = 'needs_estimate';
			} elseif ( $e instanceof \PerfLocale\MachineTranslation\NotSentException && \PerfLocale\MachineTranslation\NotSentException::UNREAD === $e->getCode() ) {
				$status = 'busy';
				$reason = \PerfLocale\MachineTranslation\MtAdmission::calls() > $calls ? self::UNREAD : self::CHARS_UNREAD;
			} elseif ( $e instanceof \PerfLocale\MachineTranslation\NotSavedException && TranslationService::KEPT_EDITED === $e->getCode() ) {
				// Kept for a person's edit before any send: not a provider failure.
				$reason = 'edited';
			} elseif ( $e instanceof \PerfLocale\MachineTranslation\NotSavedException && in_array( $e->getCode(), [ TranslationService::KEPT_ON_REDO, TranslationService::TAKEN_ON_REDO, TranslationService::SAVED_MEANWHILE ], true ) ) {
				$status = 'stale';
				$reason = 'changed';
			} elseif ( self::UNREAD === $error ) {
				$status = 'busy';
				$reason = $error;
			} elseif ( self::CHANGED === $error ) {
				$status = 'stale';
				$reason = 'changed';
			} elseif ( self::NOT_EDITABLE === $error ) {
				$status = 'skipped_permission';
				$reason = '';
			} elseif ( self::IMPORTED === $error || ChangeService::import_moved( $import_generation ) ) {
				// An import that landed after the guard (it restored the link: "already exists") is that import's refusal.
				$status = 'busy';
				$reason = 'import';
			} elseif ( $e instanceof \PerfLocale\Translation\KsesFailed ) {
				// The original's own reason: the run then says to translate it by hand.
				$reason = $e->reason();
			}
		} finally {
			remove_filter( 'perflocale/mt/post_translate', $guard, PHP_INT_MAX );

			if ( null !== $unsent ) {
				remove_filter( 'perflocale/mt/pre_translate', $unsent, PHP_INT_MAX );
			}
		}

		// Refused before its send: no after hook (translate_post() sends every part before it writes, so nothing was
		// written); the parts answered before it were billed.
		if ( null !== $refusal ) {
			ChangeService::log( sprintf( 'the fill of source %d into %s stopped: %s', $source->ID, $slug, $error ) );
			$paid = \PerfLocale\MachineTranslation\MtAdmission::calls() > $calls;

			// An unread total is retried: answers that could not be kept would be paid again, so the pair fails (as a wait below).
			if ( $unkept && \PerfLocale\MachineTranslation\NotSentException::RUN_UNREAD === $refusal->getCode() ) {
				return new Outcome( 'failed', 'not_kept', $translation_id, 0, '', [], [], $paid ? $chars : 0, $paid ? 1 : 0 );
			}

			return PairRunner::refused( $refusal, $o, $translation_id, $chars, $paid ? $chars : 0, $paid ? 1 : 0 );
		}

		// Only a filled or changed pair drops them (UnitTranslator::KEEP_OUTCOMES); a wait keeps 'failed' until here.
		UnitTranslator::settle( $store, $status, $reason );

		/** This action is documented in src/Background/Jobs/BulkTranslateJob.php */
		do_action(
			'perflocale/mt/bulk/after_translate',
			$source->ID,
			$slug,
			$result,
			array_merge(
				$context,
				[
					'short_circuited' => false,
					'error'           => $error,
				]
			)
		);

		// The fill's allowance, or more when the cap measured more, is spent once any call reached the provider; a refusal before that spends nothing.
		$paid     = \PerfLocale\MachineTranslation\MtAdmission::calls() > $calls;
		$used     = null === $budget ? 0 : $budget->charged()[0] - $mark;
		$spent    = $paid ? max( $chars, $used ) : 0;
		$requests = $paid ? 1 : 0;

		if ( 'needs_estimate' === $status ) {
			return new Outcome( $status, '', $translation_id, 0, '', [], [], $spent, $requests );
		}

		// A provider or pacing wait in a job: before the save nothing is written; after it (a custom field) the next run
		// redoes the pair (unfinished()). Unkept answers would be paid again every run, so such a fill fails instead.
		if ( null !== $wait ) {
			if ( $unkept ) {
				ChangeService::log( sprintf( 'the fill of source %d into %s stopped and its outputs could not be kept', $source->ID, $slug ) );

				return new Outcome( 'failed', 'not_kept', $translation_id, 0, '', [], [], $spent, $requests );
			}

			return $wait->with_spend( $spent, $requests );
		}

		if ( in_array( $status, [ 'stale', 'busy', 'skipped_permission' ], true ) ) {
			return new Outcome( $status, $reason, $translation_id, 0, '', [], [], $spent, $requests );
		}

		if ( 'filled' !== $status ) {
			ChangeService::log( sprintf( 'the fill of source %d into %s failed: %s', $source->ID, $slug, $error ) );

			return new Outcome( 'failed', $reason, $translation_id, 0, '', [], [], $spent, $requests );
		}

		$id = Scalar::int( $result['post_id'] ?? 0 );

		return new Outcome( 'filled', ! empty( $result['created'] ) ? 'created' : ( $keep_title ? 'title_kept' : ( $keep_excerpt ? 'excerpt_kept' : '' ) ), $id, 0, '', [ 'created' => ! empty( $result['created'] ) ? 1 : 0 ], [], $spent, $requests );
	}

	/**
	 * The post route's paid answers, read from and kept in the ReSync keep store (UnitTranslator) as one packed entry
	 * rewritten whole per answer, as a job row's pack is (send() names no request list up front to chunk by).
	 *
	 * @param \WP_Post           $source      Source.
	 * @param string             $slug        Target language slug.
	 * @param int                $language_id Language.
	 * @param TranslationService $service     The service.
	 * @param array              $kept        Set to what is kept under the key ({@see UnitTranslator::settle()}).
	 * @phpstan-param array{key: string, chunks: int} $kept
	 * @param bool               $unkept      Set when the last answer could not be kept.
	 * @param bool               $approved    Whether the run has an approved total.
	 * @param array              $keeps       Whether the fill keeps a person's title, and excerpt.
	 * @phpstan-param array{0: bool, 1: bool} $keeps
	 * @return \PerfLocale\MachineTranslation\PieceAnswers|false|null Null when nothing is kept and the run is neither a resumable job nor approved; false when what is kept could not be read.
	 */
	private static function post_answers( \WP_Post $source, string $slug, int $language_id, TranslationService $service, array &$kept, bool &$unkept, bool $approved, array $keeps ): \PerfLocale\MachineTranslation\PieceAnswers|false|null {
		require_once dirname( __DIR__ ) . '/MachineTranslation/PieceAnswers.php';

		[ $key, $version, $request ] = self::post_set( $source, $slug, self::units_key( $source->ID, $language_id, self::ROUTE_POST ), $service );

		$reuse = UnitTranslator::kept( $key, $version, $request );

		if ( $reuse['unread'] ) {
			return false;
		}

		$kept = $reuse['kept'];
		$at   = $reuse['expires'] > 0 ? $reuse['expires'] : time() + UnitTranslator::KEEP_SECONDS;

		if ( '' === $kept['key'] && ! $approved && ! \PerfLocale\MachineTranslation\CallDeadline::resumable() ) {
			return null;
		}

		$target     = $reuse['texts']['target'] ?? '';
		$held       = new \PerfLocale\MachineTranslation\PieceAnswers(
			\PerfLocale\MachineTranslation\PieceAnswers::unpack( $reuse['texts']['answers'] ?? '' ),
			\PerfLocale\Plugin::get_instance()->settings(),
			static function ( \PerfLocale\MachineTranslation\PieceAnswers $answers ) use ( $key, $version, $request, $at, &$kept, &$unkept, $service, $keeps, &$target ): void {
				// The translation this fill saved, or is about to save, and the mark it wrote there.
				$target = $service->sealed() > 0 ? $service->sealed() . '|' . (int) $keeps[0] . '|' . (int) $keeps[1] . '|' . $service->mark() : $target;
				// A fresh checkpoint rewrites chunk 0 with every answer so far.
				$write  = UnitTranslator::checkpoint(
					$key,
					$version,
					$request,
					[
						'kept'    => $kept,
						'next'    => 0,
						'expires' => $at,
					],
					$kept
				);
				$unkept = ! $write(
					[
						'answers' => $answers->pack(),
						'paid'    => (string) $answers->paid,
						'target'  => $target,
					],
					[]
				);
			}
		);
		$held->paid = max( 0, (int) ( $reuse['texts']['paid'] ?? 0 ) );

		return $held;
	}

	/**
	 * A post's kept set under a key: the key, its version and its three entries (the packed answers, the characters sent for
	 * them, the translation saved from them).
	 *
	 * @internal Filler and PiecesHandOff.
	 * @param \WP_Post           $source  Source.
	 * @param string             $slug    Target language slug.
	 * @param string             $key     The set's key.
	 * @param TranslationService $service The service.
	 * @return array{0: string, 1: string, 2: list<array{index: string, text: string, format: string}>}
	 */
	public static function post_set( \WP_Post $source, string $slug, string $key, TranslationService $service ): array {
		$plugin = \PerfLocale\Plugin::get_instance();

		return [
			$key,
			UnitTranslator::version( $service, $plugin->settings(), Scalar::str( Scalar::prop( $plugin->lang_repo()->get_default(), 'slug' ) ), $slug, [ Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ) ] ),
			[
				[
					'index'  => 'answers',
					'text'   => $key,
					'format' => 'text',
				],
				[
					'index'  => 'paid',
					'text'   => $key . ':paid',
					'format' => 'text',
				],
				[
					'index'  => 'target',
					'text'   => $key . ':target',
					'format' => 'text',
				],
			],
		];
	}

	/**
	 * What a fill needs to go on with a translation it saved and did not finish: its kept set names this translation and the
	 * mark the fill wrote, which still seals the row. Never a person's or a finished one; `mark` is '' while another job's
	 * mark seals it. A set that names no mark matches nothing.
	 *
	 * @param \WP_Post $source         Source.
	 * @param string   $slug           Target language slug.
	 * @param int      $language_id    Language.
	 * @param int      $translation_id The pair's translation.
	 * @param bool     $checked        Whether a kept set that could not be read answers null, not "none".
	 * @return array{mark: string, title: bool, excerpt: bool}|array{}|null [] for none; null when a read failed.
	 */
	public static function unfinished( \WP_Post $source, string $slug, int $language_id, int $translation_id, bool $checked = false ): ?array {
		// Asked for every pair of a machine-fill run without a state row: nothing kept costs this one read.
		if ( $translation_id <= 0 || ( ! $checked && false === get_transient( self::units_key( $source->ID, $language_id, self::ROUTE_POST ) ) ) ) {
			return [];
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		try {
			$set = self::post_set( $source, $slug, self::units_key( $source->ID, $language_id, self::ROUTE_POST ), new TranslationService( $plugin->settings(), $plugin->cache() ) );
		} catch ( \RuntimeException ) {
			// No provider: nothing could go on.
			return [];
		}

		$kept = UnitTranslator::kept( ...$set, read_only: true );

		if ( $kept['unread'] ) {
			return null;
		}

		$target = explode( '|', $kept['texts']['target'] ?? '' );

		if ( 4 !== count( $target ) || (int) $target[0] !== $translation_id ) {
			return [];
		}

		$mark = TranslationService::redo_mark( $translation_id );

		return null === $mark ? null : ( '' === $mark ? [] : [
			'mark'    => $mark === $target[3] ? $mark : '',
			'title'   => '1' === $target[1],
			'excerpt' => '1' === $target[2],
		] );
	}

	/**
	 * Whether a translation's pending mark is an unfinished fill's, whose kept answers a later ReSync run goes on with. A fill
	 * keeps them under the group's default-language post, whichever post of the group is asked for.
	 *
	 * @since 1.0.8.3
	 * @internal BulkTranslateJob.
	 * @param int $source_id      Any post of the group.
	 * @param int $language_id    Language.
	 * @param int $translation_id The pair's translation.
	 * @return bool|null Null when a read failed.
	 */
	public static function owns_mark( int $source_id, int $language_id, int $translation_id ): ?bool {
		$links     = GroupLinks::read_of( $source_id );
		$source_id = $links[ Scalar::str( Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->get_default(), 'slug' ) ) ] ?? 0;

		if ( null === $links || $source_id <= 0 ) {
			return null === $links ? null : false;
		}

		$first = UnitTranslator::chunk( self::units_key( $source_id, $language_id, self::ROUTE_POST ) );

		if ( null === $first || false === $first ) {
			return $first;
		}

		$source = get_post( $source_id );
		$slug   = Scalar::str( Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->find( $language_id ), 'slug' ) );

		// No post: nothing is sent for it. No language: a failed read, as the pair has one.
		if ( ! $source instanceof \WP_Post || '' === $slug ) {
			return $source instanceof \WP_Post ? null : false;
		}

		$fill = self::unfinished( $source, $slug, $language_id, $translation_id, true );

		return null === $fill ? null : '' !== ( $fill['mark'] ?? '' );
	}

	/**
	 * The answers a fill paid for and left before it created its translation, for another job that translates the pair.
	 *
	 * @since 1.0.8.3
	 * @internal PiecesHandOff and CostEstimator.
	 * @param \WP_Post           $source      Source as sent.
	 * @param string             $slug        Target language slug.
	 * @param int                $language_id Its language.
	 * @param TranslationService $service     The service.
	 * @return array{answers: array<string, list<string>>, paid: int, damaged: bool}|null No answers for none of this text and these settings, or `damaged` ones; null when the read failed.
	 */
	public static function left_answers( \WP_Post $source, string $slug, int $language_id, TranslationService $service ): ?array {
		require_once dirname( __DIR__ ) . '/MachineTranslation/PieceAnswers.php';

		try {
			$kept = UnitTranslator::kept( ...self::post_set( $source, $slug, self::units_key( $source->ID, $language_id, self::ROUTE_POST ), $service ), read_only: true );
		} catch ( \RuntimeException ) {
			// No default provider: answers of one could not be used.
			$kept = [];
		}

		$data = $kept['texts']['answers'] ?? '';
		$left = \PerfLocale\MachineTranslation\PieceAnswers::unpack( $data );

		return ! empty( $kept['unread'] ) ? null : [
			'answers' => $left,
			'paid'    => [] === $left ? 0 : max( 0, (int) ( $kept['texts']['paid'] ?? 0 ) ),
			// A fill that had no text to send keeps an empty list: that is none, not damage.
			'damaged' => [] === $left && '' !== \PerfLocale\MachineTranslation\PieceAnswers::unreadable( $data, 0 ),
		];
	}

	/**
	 * Characters already sent for the post route's kept answers. A price only: each send is still charged to every open limit.
	 *
	 * @param \WP_Post           $source      Source.
	 * @param string             $slug        Target language slug.
	 * @param int                $language_id Language.
	 * @param TranslationService $service     The service.
	 * @return int 0 when nothing current is kept.
	 */
	private static function paid_chars( \WP_Post $source, string $slug, int $language_id, TranslationService $service ): int {
		return max( 0, (int) ( UnitTranslator::kept( ...self::post_set( $source, $slug, self::units_key( $source->ID, $language_id, self::ROUTE_POST ), $service ), read_only: true )['texts']['paid'] ?? 0 ) );
	}

	/**
	 * The outcome when $limit_chars would pass the monthly limit (busy when the counter is unread), else null.
	 *
	 * @param TranslationService $service        Service.
	 * @param int                $limit_chars    Characters checked.
	 * @param int                $translation_id Translation.
	 * @param int                $chars          Characters reported.
	 * @return Outcome|null
	 */
	private static function over_monthly( TranslationService $service, int $limit_chars, int $translation_id, int $chars ): ?Outcome {
		if ( ! $service->would_exceed_limit( $limit_chars, '', $unread ) ) {
			return null;
		}

		return $unread ? new Outcome( 'busy', self::CHARS_UNREAD, $translation_id ) : new Outcome( 'limit', '', $translation_id, 0, '', [], [], $chars );
	}

	/**
	 * A machine fill of a template, part, pattern or menu: the engine translates every unit of a copy in place and
	 * the fill is recorded as the pair's state. Outputs are kept per request, so a stopped fill pays no unit twice.
	 * A dry run ends at the count the run is held to: nothing sent or written.
	 *
	 * @param \WP_Post               $source         Source.
	 * @param string                 $slug           Target language slug.
	 * @param int                    $language_id    Language.
	 * @param string                 $route          The type's route.
	 * @param int                    $translation_id The existing empty translation, 0 when missing.
	 * @param RunOptions             $o              Options.
	 * @param TranslationService     $service        The service.
	 * @param PostTranslationManager $manager        Translation manager.
	 * @param array                  $kept           Set to the fill's kept outputs, when any.
	 * @phpstan-param array{key: string, chunks: int} $kept
	 * @param int                    $import_generation The import generation read when the fill began.
	 * @param array                  $sent           Set to the spend of the provider calls made (UnitTranslator::$sent).
	 * @phpstan-param array{chars: int, requests: int} $sent
	 * @return Outcome
	 */
	private static function machine_copy( \WP_Post $source, string $slug, int $language_id, string $route, int $translation_id, RunOptions $o, TranslationService $service, PostTranslationManager $manager, array &$kept, int $import_generation, array &$sent ): Outcome {
		// Before anything is sent: a template with an orphan translation the save would take back is a resync pair.
		$created   = false;
		$was_empty = $translation_id > 0;

		if ( $translation_id <= 0 && self::ROUTE_TEMPLATE === $route ) {
			$found = \PerfLocale\Translation\BlockTemplateWrites::ensure_translation( $source, $slug, $created, false, ! $o->dry_run );

			if ( 0 === $found ) {
				return new Outcome( 'missing', 'not_created' );
			}

			// An orphan not linked yet has no pair to price: an estimate counts the whole copy.
			if ( $found > 0 && ! $o->dry_run ) {
				return new Outcome( 'linked', '', $found );
			}
		}

		// One read for the trust verdict and the bytes prepared; a source changed or unread since the run read it waits.
		require_once __DIR__ . '/../Translation/SourceTrust.php';
		$read    = \PerfLocale\Translation\SourceTrust::read( $source->ID );
		$verdict = $read->verdict();

		if ( ! $read->holds( $source->post_content ) ) {
			// To an estimate an unknown size, never 0.
			return $o->dry_run ? new Outcome( 'busy', PostTarget::ROW_UNREADABLE, $translation_id ) : new Outcome( 'stale', 'changed', $translation_id );
		}

		$segment  = [
			'post_type'                      => $source->post_type,
			Segmenter::OPTION_PATTERN_MARKED => PatternMarks::resolver( $language_id ),
		];
		$prepared = Engine::prepare(
			[ 'content' => '' ],
			[ 'content' => '' ],
			[ 'content' => $source->post_content ],
			[
				'post_type' => $source->post_type,
				'segment'   => $segment,
			]
		);

		if ( $prepared instanceof Proposal ) {
			return new Outcome( 'unsupported', $prepared->reason, $translation_id );
		}

		require_once __DIR__ . '/../Translation/KsesFailed.php';

		// Least trust: an untrusted source's units are sent as such a user may store them; a raw run stops once it is not.
		$trusted = $verdict->with_actor();

		try {
			// The columns the create copies, read as it reads them, and the content as this user's save stores it: a source kses
			// cannot clean whole is refused before the send.
			if ( $translation_id <= 0 ) {
				$read->title();
				$read->excerpt();
			}

			\PerfLocale\Translation\KsesFailed::unless_stored( [ 'post_content' => \PerfLocale\Translation\ProtectedUnits::filtered_part( $read->content(), $source->post_content, $verdict, null, $translation_id, $source->ID ) ], $translation_id );

			$requests = UnitTranslator::unit_requests( $prepared, $trusted );
		} catch ( \PerfLocale\Translation\KsesFailed $e ) {
			return self::kses_failed( $e, $source->ID, $slug, $translation_id, 0, 0 );
		}

		$texts       = [];
		$mt_chars    = 0;
		$mt_requests = 0;
		$pending     = 0;
		$rejected    = false;

		if ( [] !== $requests ) {
			$plugin      = \PerfLocale\Plugin::get_instance();
			$source_lang = Scalar::str( Scalar::prop( $plugin->lang_repo()->get_default(), 'slug' ) );
			$store_key   = self::units_key( $source->ID, $language_id, $route );
			// No source state: each answer is matched by its own request, so an edited original buys only what changed.
			$version     = UnitTranslator::version( $service, $plugin->settings(), $source_lang, $slug, [] );
			$released    = UnitTranslator::version( $service, $plugin->settings(), $source_lang, $slug, [ Store::content_hash( $source->post_title, $source->post_content, $source->post_excerpt ) ] );
			$reuse       = UnitTranslator::kept( $store_key, $version, $requests, $o->dry_run, $released );

			// A kept set read only in part is unknown: nothing is sent until it reads whole or expires.
			if ( $reuse['unread'] ) {
				return new Outcome( ContentResyncJob::UNREAD, UnitTranslator::KEPT_UNREAD, $translation_id );
			}

			try {
				$pending = UnitTranslator::send_chars( $service->get_provider(), $reuse['pending'], $source_lang, $slug );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				return self::kses_failed( $e, $source->ID, $slug, $translation_id, 0, 0 );
			}
		}

		if ( $o->dry_run ) {
			return new Outcome( 'fill', '', $translation_id, 0, '', [ 'created' => $was_empty ? 0 : 1, 'post_fill' => 0 ], [], $pending );
		}

		if ( [] !== $requests ) {
			$fits    = 0 === $pending ? true : \PerfLocale\MachineTranslation\AbstractProvider::charges_admit( $pending );

			if ( true !== $fits ) {
				return self::not_admitted( $fits, $o, $translation_id, $pending );
			}

			$limit = 0 === $pending ? null : self::over_monthly( $service, $pending, $translation_id, $pending );

			if ( null !== $limit ) {
				return $limit;
			}

			$outputs     = $reuse['texts'];
			$refused     = $reuse['rejected'];
			$kept        = $reuse['kept'];

			if ( [] !== $reuse['pending'] ) {
				// Every request asks the password policy again: a source protected meanwhile sends no more.
				$ungate = \PerfLocale\MachineTranslation\SendGate::open( \PerfLocale\MachineTranslation\SendOrigin::post( $source->ID, 'resync_fill' ) );

				$translator = new UnitTranslator();

				try {
					$result = $translator->translate( $service, $reuse['pending'], $source_lang, $slug, $o->before_request, UnitTranslator::checkpoint( $store_key, $version, $requests, $reuse, $kept ), $o->budget() );
				} catch ( \PerfLocale\Concurrency\BreakerOpenException $e ) {
					return $translator->not_kept( $e, $translation_id ) ?? Outcome::provider_wait( $e, $translation_id ) ?? new Outcome( 'failed', 'provider_unavailable', $translation_id );
				} catch ( \Throwable $e ) {
					// As the stop below: unkept outputs would be sent again by every retry.
					$lost = $translator->not_kept( $e, $translation_id );

					if ( null !== $lost ) {
						ChangeService::log( sprintf( 'the fill of source %d into %s stopped and its outputs could not be kept: %s', $source->ID, $slug, $e->getMessage() ) );

						return $lost;
					}

					// The run's total refused a request: nothing more sent, nothing written; the answered requests were billed.
					if ( RunBudget::refused( $e ) ) {
						ChangeService::log( sprintf( 'the fill of source %d into %s stopped: %s', $source->ID, $slug, $e->getMessage() ) );

						return PairRunner::refused( $e, $o, $translation_id, $pending, $translator->sent['chars'], $translator->sent['requests'] );
					}

					// A provider or pacing wait in a job: nothing created, the kept outputs wait for the retry.
					$wait = Outcome::provider_wait( $e, $translation_id );

					if ( null !== $wait ) {
						return $wait;
					}

					ChangeService::log( sprintf( 'the fill of source %d into %s failed: %s', $source->ID, $slug, $e->getMessage() ) );

					return new Outcome( 'failed', 'provider', $translation_id );
				} finally {
					$ungate();
					$sent = $translator->sent;
				}

				$outputs     = $outputs + $result['texts'];
				$refused     = array_merge( $refused, $result['rejected'] );
				$mt_chars    = $result['chars'];
				$mt_requests = $result['requests'];

				// Nothing is created before every part has its text. Unkept outputs would be sent again every
				// slice, so such a fill fails instead of deferring.
				if ( $result['stopped'] ) {
					if ( $result['unkept'] ) {
						ChangeService::log( sprintf( 'the fill of source %d into %s stopped and its outputs could not be kept', $source->ID, $slug ) );

						return new Outcome( 'failed', 'not_kept', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
					}

					if ( 'unread' === $result['budget'] ) {
						return new Outcome( ContentResyncJob::UNREAD, RunBudget::REASON, $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
					}

					if ( 'over' === $result['budget'] ) {
						return new Outcome( 'needs_estimate', PairRunner::budget_reason( $o ), $translation_id, 0, '', [], [], $pending, $mt_requests );
					}

					return new Outcome( 'deferred', '', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
				}
			}

			$rejected = [] !== $refused;

			foreach ( $outputs as $index => $text ) {
				$texts[ (int) $index ] = $text;
			}
		}

		$proposal = Engine::complete( $prepared, $texts, [] );

		if ( Proposal::STATUS_PROPOSAL !== $proposal->status ) {
			return new Outcome( $proposal->status, $proposal->reason, $translation_id );
		}

		// Whoever saves (kses off included): the structure copied from an untrusted source gets its writers' rules.
		try {
			$content = $verdict->bytes( $proposal->content );
			\PerfLocale\Translation\KsesFailed::unless_stored( [ 'post_content' => \PerfLocale\Translation\ProtectedUnits::filtered_part( $content, $source->post_content, $verdict, null, $translation_id, $source->ID ) ], $translation_id );
		} catch ( \PerfLocale\Translation\KsesFailed $e ) {
			return self::kses_failed( $e, $source->ID, $slug, $translation_id, $mt_chars, $mt_requests );
		}

		if ( $translation_id <= 0 ) {
			// Before the copy is created: a refused write below would leave it behind.
			if ( ChangeService::import_moved( $import_generation ) ) {
				return new Outcome( 'busy', 'import', 0, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( ! \PerfLocale\Translation\SourceTrust::read( $source->ID )->holds( $source->post_content ) ) {
				return new Outcome( 'stale', 'source', 0, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( self::ROUTE_TEMPLATE === $route ) {
				$translation_id = \PerfLocale\Translation\BlockTemplateWrites::ensure_translation( $source, $slug, $created );
			} else {
				$id             = $manager->create_translation( $source->ID, $slug, true, \PerfLocale\Enum\SourceType::MachineTranslation, $created );
				$translation_id = is_int( $id ) ? $id : 0;
			}

			if ( $translation_id <= 0 ) {
				// Paid outputs stay for the retry ('missing' would remove them): a create refused after the send.
				$status = $mt_requests > 0 || '' !== $kept['key'] ? 'failed' : 'missing';

				return new Outcome( $status, 'not_created', 0, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( ! $created ) {
				return new Outcome( 'linked', '', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
			}
		}

		$saved = null;

		$written = Lock::with(
			ChangeService::lock_name( 'post', $translation_id, $language_id ),
			ChangeService::target_lock_ttl(),
			static function () use ( $translation_id, $content, $was_empty, $import_generation, $source, $created, &$saved ): string {
				if ( ChangeService::import_moved( $import_generation ) ) {
					return 'import';
				}

				// Saved since the send: the save rule keeps marked blocks by the stored original, the checks went by this one.
				if ( ! \PerfLocale\Translation\SourceTrust::read( $source->ID )->holds( $source->post_content ) ) {
					return 'source';
				}

				// Script markup neither the source nor the copy holds is never written (a composer fault).
				if ( [] !== WriteTripwire::added( [ $content ], [ $source->post_content, Scalar::str( get_post_field( 'post_content', $translation_id, 'raw' ) ) ] ) ) {
					return 'unsafe_markup';
				}

				// Digest before the check's read: the write lands only on that row (compare-and-set).
				$digest = PostTarget::row_digest( $translation_id );

				if ( $was_empty && ! self::still_empty( $translation_id ) ) {
					return self::refusal();
				}

				if ( $was_empty && ! self::still_editable( $translation_id ) ) {
					return self::NOT_EDITABLE;
				}

				if ( null === $digest ) {
					return PostTarget::ROW_UNREADABLE;
				}

				// A save between the creation and this lock is a person's: never overwritten nor recorded as the fill's.
				if ( $created && ! self::as_inserted( $translation_id ) ) {
					return self::refusal();
				}

				$moved   = false;
				$unwatch = SyncRecorder::watch_write( $translation_id, $saved );

				try {
					$result = ChangeService::writing(
						static function () use ( $translation_id, $digest, $content, &$moved ) {
							return PostTarget::guarded_save(
								$translation_id,
								$digest,
								static function () use ( $translation_id, $content ) {
									$sent = [
										'ID'            => $translation_id,
										'post_content'  => $content,
										// An empty page_template leaves the stored template alone: one the theme no
										// longer has would stop the save before its hooks.
										'page_template' => '',
									];

									// The title and excerpt (a template's description) are not written: core's merge would run
									// the saver's kses on them again.
									require_once __DIR__ . '/../Translation/UnwrittenPin.php';
									$unkeep = \PerfLocale\Translation\UnwrittenPin::keep( $translation_id, $sent );

									try {
										return wp_update_post( wp_slash( $sent ), true );
									} finally {
										$unkeep();
									}
								},
								$moved
							);
						},
						$translation_id
					);
				} finally {
					$unwatch();
				}

				if ( $moved ) {
					// A save landed after the check's read: nothing was written.
					return 'stale';
				}

				return ! is_wp_error( $result ) && Scalar::int( $result ) > 0 ? 'written' : 'failed';
			}
		);

		if ( 'written' !== $written ) {
			if ( null === $written || 'import' === $written || self::UNREAD === $written ) {
				return new Outcome( 'busy', $written ?? 'lock', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( 'stale' === $written || 'source' === $written ) {
				return new Outcome( 'stale', 'source' === $written ? 'source' : 'changed', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( self::NOT_EDITABLE === $written ) {
				return new Outcome( 'skipped_permission', '', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
			}

			if ( 'unsafe_markup' === $written ) {
				ChangeService::log( sprintf( 'the fill of source %d into translation %d was refused: it adds script markup the source does not hold', $source->ID, $translation_id ) );

				return new Outcome( 'failed', 'unsafe_markup', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
			}

			return new Outcome( 'failed', PostTarget::ROW_UNREADABLE === $written ? PostTarget::ROW_UNREADABLE : 'write_failed', $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
		}

		wp_cache_delete( $translation_id, 'posts' );
		$stored = get_post( $translation_id );

		if ( $stored instanceof \WP_Post ) {
			/** @var bool $created */
			SyncRecorder::after_fill( $stored, $source, $language_id, [], $proposal->complete && ! $rejected, $proposal->block_map, $created, $saved );
		}

		$counts            = array_filter( $proposal->counts, 'is_int' );
		$counts['created'] = $created ? 1 : 0;

		return new Outcome( 'filled', $created ? 'created' : '', $translation_id, 0, '', $counts, $rejected ? [ \PerfLocale\Automation\Policy::FLAG_QUALITY ] : [], $mt_chars, $mt_requests );
	}

	/**
	 * Whether a new copy still has the text its insert left (create_translation() records it), a template's as our own
	 * reference rewrite in the created action left it. A failed read is no.
	 *
	 * @param int $translation_id The copy.
	 * @return bool
	 */
	private static function as_inserted( int $translation_id ): bool {
		global $wpdb;

		require_once __DIR__ . '/../MachineTranslation/WrittenRecord.php';

		$record = \PerfLocale\MachineTranslation\WrittenRecord::read( $translation_id );

		if ( null === $record || ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$record['post_content'] = \PerfLocale\Translation\TemplateBlockRefs::rewritten_hash( $translation_id, $record['post_content'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have saved it.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_title, post_content, post_excerpt FROM %i WHERE ID = %d', $wpdb->posts, $translation_id ), ARRAY_A );

		return '' === $wpdb->last_error && is_array( $row ) && $record === array_map( static fn( mixed $text ): string => md5( Scalar::str( $text ) ), $row );
	}

	/**
	 * The characters a machine fill sends, as the cost estimator counts a missing pair.
	 *
	 * @param \WP_Post $source        Source.
	 * @param bool     $fields        Whether custom fields are in scope.
	 * @param bool     $copy_not_sent Its content is a page builder's copy (TranslationService::content_owner()).
	 * @return int|null Null when the count could not be read or the source has no row (it changed under the run).
	 */
	public static function chars( \WP_Post $source, bool $fields, bool $copy_not_sent = false ): ?int {
		$by_post = ( new CostEstimator( \PerfLocale\Plugin::get_instance()->settings() ) )->chars_by_post( [ $source->ID ], $fields, $copy_not_sent ? [ $source->ID ] : [] );

		return $by_post[ $source->ID ] ?? null;
	}

	/**
	 * Why machine translation cannot run for the acting user; '' when it can.
	 *
	 * @param \PerfLocale\Settings $settings Settings.
	 * @return string
	 */
	private static function mt_unavailable( \PerfLocale\Settings $settings ): string {
		if ( ! $settings->mt_enabled() ) {
			return 'mt_disabled';
		}

		if ( ! current_user_can( 'perflocale_use_mt' ) ) {
			return 'no_capability';
		}

		try {
			( new TranslationService( $settings, \PerfLocale\Plugin::get_instance()->cache() ) )->get_provider();
		} catch ( \RuntimeException $e ) {
			return 'no_provider';
		}

		return '';
	}

	/**
	 * A fill refused because kses could not clean its source's bytes: nothing written, kept outputs stay.
	 *
	 * @param \PerfLocale\Translation\KsesFailed $e The failure.
	 * @param int    $source_id      Source post.
	 * @param string $slug           Target language.
	 * @param int    $translation_id Translation, or 0.
	 * @param int    $mt_chars       Characters sent.
	 * @param int    $mt_requests    Requests made.
	 * @return Outcome
	 */
	private static function kses_failed( \PerfLocale\Translation\KsesFailed $e, int $source_id, string $slug, int $translation_id, int $mt_chars, int $mt_requests ): Outcome {
		ChangeService::log( sprintf( 'the fill of source %d into %s was refused: kses could not clean its bytes', $source_id, $slug ) );

		return new Outcome( 'failed', $e->reason(), $translation_id, 0, '', [], [], $mt_chars, $mt_requests );
	}

	/**
	 * Register the "Do not translate" masking before translate_post(): load registers it only in write contexts,
	 * and a worker under ALTERNATE_WP_CRON is not one.
	 *
	 * @return void
	 */
	private static function ensure_skip_filter(): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'block_skip_filter' ) ) {
			return;
		}

		$filter = $plugin->get( 'block_skip_filter' );

		if ( $filter instanceof \PerfLocale\Translation\BlockSkipFilter && false === has_filter( 'perflocale/mt/pre_translate', [ $filter, 'mask_before' ] ) ) {
			$filter->register_hooks();
		}
	}
}
