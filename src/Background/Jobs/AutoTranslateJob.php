<?php
/**
 * Auto-translate on publish: one background job per published post.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background\Jobs;

use PerfLocale\Admin\MtCreateNotice;
use PerfLocale\Background\AbstractJob;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\JobResume;
use PerfLocale\Background\JobState;
use PerfLocale\Background\WorkerRunner;
use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\MachineTranslation\CallDeadline;
use PerfLocale\MachineTranslation\DeadlineReachedException;
use PerfLocale\MachineTranslation\NotSavedException;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Plugin;
use PerfLocale\Settings;
use PerfLocale\Translation\BlockTemplateSupport;
use PerfLocale\Translation\PostTranslationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translates a published default-language post into each due language, one language per unit, in slices that resume
 * after a kill. Args: `post_id`; for a publish without a user `scheduled_by` and `grant` (scheduled) or `cli` (WP-CLI). Runs as the
 * publishing user; a publish without one is a system job (user 0). Its actor needs perflocale_use_mt, edit_post and read_post (may_spend()). When a
 * run ends, the next queued one starts.
 *
 * @phpstan-type Checkpoint array{languages: array<int, string>|null, next: int, translated: int, skipped: int, failed: int, first_error: string, failures: array<int, array<string, mixed>>, recipient: int, paced: int, pieces?: array{lang: string, data: string, n: int, stop?: int, post?: int, mark?: string}}
 */
final class AutoTranslateJob extends AbstractJob {

	/**
	 * Job type; also a string literal at boot, so reading it there would load this class.
	 */
	public const TYPE = 'auto_translate';

	/**
	 * Seconds of one web slice (BulkTranslateJob's value).
	 */
	private const SLICE_SECONDS = 20;

	/**
	 * Provider waits in a row (Retry-After, no answer between) after which the remaining languages fail named.
	 */
	private const PACED_STOPS = 10;

	/**
	 * Posts published in this request, queued once their save is complete: blog id => post id => [publishing user,
	 * system-job args (actor_of())].
	 *
	 * @var array<int, array<int, array{0: int, 1: array<string, mixed>}>>
	 */
	private static array $pending = [];

	/**
	 * Open saves per post, "blog id:post id" => count (note_save()).
	 *
	 * @var array<string, int>
	 */
	private static array $saves = [];

	/**
	 * User whose runs stop_for_user() is ending (0: none); they are not told.
	 *
	 * @var int
	 */
	private static int $leaving = 0;

	/**
	 * What a checkpoint write inside a provider call threw (a cancel, a pause): thrown again to the worker.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $abort = null;

	/**
	 * The language's paid answers no longer fit the checkpoint: a stop ends it (a resume would pay again).
	 *
	 * @var bool
	 */
	private bool $kept_full = false;

	/**
	 * Translates one language (tests); null for TranslationService::translate_post().
	 *
	 * @var callable|null
	 */
	private $translate;

	/**
	 * A job; $translate replaces the provider call (tests).
	 *
	 * @param callable|null $translate `function( int $post_id, string $slug, bool $include_meta, string $grant, int $target_id, TranslationService $service ): array`.
	 */
	public function __construct( ?callable $translate = null ) {
		$this->translate = $translate;
	}

	/** {@inheritDoc} */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Every user and none (a scheduled publish, WP-CLI); may_spend() checks the actor at queue time and each slice.
	 * Never perflocale_use_mt here: user 0 lacks it, so every scheduled publish would fail at the worker gate.
	 */
	public function get_required_capability(): string {
		return 'exist';
	}

	/** {@inheritDoc} */
	public function get_default_threshold(): int {
		return 0;
	}

	/** {@inheritDoc} */
	public function supports_continuation(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function resumes_after_kill(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function starts_next_when_done(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function runs_without_user(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Another user's queued translation of the post is the work the saving author asked for.
	 */
	public function joins_hidden_twin(): bool {
		return true;
	}

	/**
	 * `pre_post_update`: a save of the post is open until its wp_after_insert_post. Every editor saves; wp_publish_post(),
	 * with which plugins publish missed schedules inside a page request, does not.
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function note_save( $post_id ): void {
		$key                 = get_current_blog_id() . ':' . (int) $post_id;
		self::$saves[ $key ] = ( self::$saves[ $key ] ?? 0 ) + 1;
	}

	/**
	 * `wp_after_insert_post`: the innermost save of the post is complete.
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function forget_save( $post_id ): void {
		$key = get_current_blog_id() . ':' . (int) $post_id;

		if ( ( self::$saves[ $key ] ?? 0 ) > 1 ) {
			--self::$saves[ $key ];
		} else {
			unset( self::$saves[ $key ] );
		}
	}

	/**
	 * Note a newly published post (transition_post_status, via Bootstrap::auto_translate_on_publish()); it is queued
	 * once its save is complete, as save_post sets its language after this transition.
	 *
	 * @param \WP_Post $post       Post that moved to publish from another status.
	 * @param string   $old_status Its status before.
	 * @return void
	 */
	public static function on_publish( \WP_Post $post, string $old_status = '' ): void {
		// A variation is translated with its parent product, never as its own source.
		if ( \PerfLocale\BootstrapWrites::inherits_parent_language( $post->post_type ) ) {
			return;
		}

		// A translation published while PerfLocale creates it is no source.
		if ( null !== PostTranslationManager::$creating_translation_lang_slug ) {
			return;
		}

		if ( [] === self::$pending ) {
			add_action( 'wp_after_insert_post', [ self::class, 'after_insert' ], 110, 1 );
			add_action( 'shutdown', [ self::class, 'queue_pending' ], 1 );
		}

		$user  = get_current_user_id();
		$extra = [];

		// A scheduled publish (no user, or cron or no save whoever is logged in) is a system job under its grant.
		if ( 'future' === $old_status && ( 0 === $user || ! isset( self::$saves[ get_current_blog_id() . ':' . (int) $post->ID ] ) || \PerfLocale\Translation\ScheduledPublish::by_cron( $old_status ) ) ) {
			// No record (0), an unreadable one or one for other text (-1) refuses; each send checks the grant again.
			$user  = 0;
			$row   = \PerfLocale\Translation\ScheduledPublish::row( (int) $post->ID );
			$by    = is_string( $row ) && \PerfLocale\Translation\ScheduledPublish::covers( $row, $post ) ? \PerfLocale\Translation\ScheduledPublish::user( $row ) : ( null === $row ? 0 : -1 );
			$extra = [
				'scheduled_by' => $by,
				'grant'        => $by > 0 && is_string( $row ) ? $row : '',
			];
		} elseif ( 0 === $user && defined( 'WP_CLI' ) && WP_CLI && ! ( defined( 'DOING_CRON' ) && DOING_CRON ) && ! wp_doing_cron() ) { // @phpstan-ignore phpstanWP.wpConstant.fetch (wp_doing_cron() is filterable)
			// Only WP-CLI outside cron spends as the author (A4 S1); DOING_CRON as well: wp_doing_cron() is filterable.
			$extra = [ 'cli' => true ];
		}

		self::$pending[ get_current_blog_id() ][ (int) $post->ID ] = [ $user, $extra ];
	}

	/**
	 * wp_after_insert_post: queue a post noted at its publish, its language and meta saved.
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function after_insert( $post_id ): void {
		$post_id = (int) $post_id;
		$blog    = get_current_blog_id();

		if ( isset( self::$pending[ $blog ][ $post_id ] ) ) {
			[ $publisher, $extra ] = self::$pending[ $blog ][ $post_id ];
			unset( self::$pending[ $blog ][ $post_id ] );
			self::queue_saved( $post_id, $publisher, $extra );
		}
	}

	/**
	 * Shutdown: queue the noted posts whose save fired no wp_after_insert_post (a status change without a save).
	 *
	 * @return void
	 */
	public static function queue_pending(): void {
		foreach ( self::$pending as $blog => $posts ) {
			$switch = is_multisite() && $blog !== get_current_blog_id();

			if ( $switch ) {
				switch_to_blog( $blog );
			}

			try {
				foreach ( $posts as $post_id => [ $publisher, $extra ] ) {
					self::queue_saved( $post_id, $publisher, $extra );
				}
			} finally {
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}

		self::$pending = [];
	}

	/**
	 * Queue a noted post that is still published; a failure is logged, never thrown into the save.
	 *
	 * @param int                  $post_id   Post.
	 * @param int                  $publisher User current at the publish.
	 * @param array<string, mixed> $extra     System-job args (actor_of()).
	 * @return void
	 */
	private static function queue_saved( int $post_id, int $publisher, array $extra ): void {
		try {
			$post = get_post( $post_id );

			if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
				self::queue_published( $post, $publisher, $extra );
			}
		} catch ( \Throwable $e ) {
			self::log_not_queued( $post_id, $e );
		}
	}

	/**
	 * Queue a published post when it is due and its actor may spend: as the publishing user, else as a system job.
	 *
	 * @param \WP_Post             $post      Published post.
	 * @param int                  $publisher User current at the publish.
	 * @param array<string, mixed> $extra     System-job args (actor_of()).
	 * @return void
	 */
	private static function queue_published( \WP_Post $post, int $publisher, array $extra ): void {
		// Template block markup is never machine-translated: it risks the delimiters and every Site Editor save pays.
		if ( BlockTemplateSupport::is_template_type( $post->post_type ) || wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}

		$services = self::services();

		if ( null === $services ) {
			return;
		}

		[ $settings, $cache, $langs ] = $services;

		if ( ! in_array( $post->post_type, $settings->get_translatable_post_types(), true ) ) {
			return;
		}

		// A host document (a form definition) is never sent; no failed job per new form.
		if ( \PerfLocale\MachineTranslation\HostDocuments::covers( $post->post_type ) ) {
			return;
		}

		$default = $langs->get_default();

		if ( ! $default ) {
			return;
		}

		$post_lang = ( new PostTranslationManager( $cache, $settings ) )->detect_post_language( $post->ID );

		if ( $post_lang && self::slug_of( $post_lang ) !== self::slug_of( $default ) ) {
			return;
		}

		// The Dispatcher records the current user as the job's owner: it must be the publisher the check is about. A
		// scheduled publish is queued as no user (on_publish()).
		$system = array_key_exists( 'scheduled_by', $extra );
		$user   = $system ? 0 : get_current_user_id();

		if ( $user !== $publisher ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The publish goes on; nothing else reports it.
			error_log( sprintf( '[PerfLocale] Post %d was not queued for auto-translation: the current user changed after the publish.', (int) $post->ID ) );
			[ $actor, $origin ] = self::actor_of( $publisher, $post, $extra );
			self::refuse( $post, $actor, $origin, 'queue' );
			return;
		}

		[ $actor, $origin ] = self::actor_of( $user, $post, $extra );

		if ( ! self::may_spend( $actor, (int) $post->ID ) ) {
			self::refuse( $post, $actor, $origin, 'queue' );
			return;
		}

		$error = self::as_user( $user, static fn(): ?string => self::queue( (int) $post->ID, $extra ) );

		if ( null !== $error ) {
			self::not_queued( $post, $error, $user );
		}
	}

	/**
	 * Run $work as $user (0: no user), then restore the current user.
	 *
	 * @template T
	 * @param int           $user User.
	 * @param callable(): T $work Work.
	 * @return T
	 */
	private static function as_user( int $user, callable $work ): mixed {
		$current = get_current_user_id();

		if ( $current === $user ) {
			return $work();
		}

		wp_set_current_user( $user );

		try {
			return $work();
		} finally {
			wp_set_current_user( $current );
		}
	}

	/**
	 * A perflocale_auto_translate_post event an earlier version scheduled: refused, as it names no grant; its noted
	 * publisher (else the author) is told.
	 *
	 * @param int $post_id Post.
	 * @param int $attempt Handoffs tried before (ignored).
	 * @return void
	 */
	public static function from_legacy_event( int $post_id, int $attempt = 0 ): void {
		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post ) {
			self::refuse( $post, MtCreateNotice::take_publisher( $post_id, true ), 'legacy', 'legacy' );
		}
	}

	/**
	 * A post that could not be queued: one log line, as the publish must go on.
	 *
	 * @param int        $post_id Post.
	 * @param \Throwable $e       Failure.
	 * @return void
	 */
	private static function log_not_queued( int $post_id, \Throwable $e ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The publish goes on; nothing else reports it.
		error_log( sprintf( '[PerfLocale] Post %d was not queued for auto-translation: %s', $post_id, \PerfLocale\Util\PathRedactor::redact( $e->getMessage() ) ) );
	}

	/**
	 * Dispatch the post's job as the current user (0: a system job).
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $extra   System-job args (actor_of()).
	 * @return string|null Null when queued, else the dispatch's error.
	 */
	private static function queue( int $post_id, array $extra = [] ): ?string {
		$queued = Dispatcher::enqueue( new self(), array_merge( [ 'post_id' => $post_id ], $extra ), unattended: true );

		if ( ! empty( $queued['elsewhere'] ) ) {
			self::queued_elsewhere( $post_id );
			return null;
		}

		if ( is_string( $queued['job_id'] ?? null ) && '' !== $queued['job_id'] ) {
			return null;
		}

		return is_string( $queued['error'] ?? null ) ? $queued['error'] : '';
	}

	/**
	 * Show on the post that another user's identical job will translate it (naming nothing of that job).
	 *
	 * @param int $post_id Post.
	 * @return void
	 */
	private static function queued_elsewhere( int $post_id ): void {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		MtCreateNotice::remember_publish(
			self::recipient( get_current_user_id(), $post, true ),
			$post_id,
			[
				[
					'reason'   => __( 'A translation of this post is already queued.', 'perflocale' ),
					'warning'  => true,
					'language' => '',
				],
			]
		);
	}

	/**
	 * Show on the post that its job could not be queued.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $error The dispatch's error.
	 * @param int      $user  Job user it was for (0: a system job).
	 * @return void
	 */
	private static function not_queued( \WP_Post $post, string $error, int $user ): void {
		MtCreateNotice::remember_publish(
			self::recipient( $user, $post, true ),
			(int) $post->ID,
			[
				[
					'reason'   => $error,
					'own'      => false,
					'language' => '',
				],
			]
		);
	}

	/**
	 * One slice: the languages from the checkpoint on, each re-checked just before it is sent.
	 *
	 * @param array<string, mixed> $args     `post_id`; `__perflocale_slice` from the worker.
	 * @param callable             $progress Progress reporter.
	 * @return array<string, mixed> The checkpoint: languages, next, translated, skipped, failed, first_error, failures, recipient.
	 */
	public function execute( array $args, callable $progress ): array {
		$post_id = is_numeric( $args['post_id'] ?? null ) ? (int) $args['post_id'] : 0;
		$slice   = is_array( $args['__perflocale_slice'] ?? null ) ? $args['__perflocale_slice'] : null;
		$state   = self::state( is_array( $slice['resume'] ?? null ) ? $slice['resume'] : [] );
		$source  = $post_id > 0 ? get_post( $post_id ) : null;

		// The source may have been deleted since the publish.
		if ( ! $source instanceof \WP_Post ) {
			return $state;
		}

		// A variation row queued before this rule existed (retry, resume, Retry) is never sent as a source.
		if ( \PerfLocale\BootstrapWrites::inherits_parent_language( $source->post_type ) ) {
			return self::stop( $source, $state );
		}

		// A password-protected post is never sent on publish (may_send_post()).
		if ( ! TranslationService::may_send_post( $source, 'auto_publish' ) ) {
			$state['failures'] = [
				[
					'reason'   => __( 'The post is password-protected, and machine translation does not send password-protected posts when they are published.', 'perflocale' ),
					'own'      => false,
					'language' => '',
				],
			];

			return self::finish( $source, $state );
		}

		$services = self::services();

		if ( null === $services ) {
			return self::stop( $source, $state );
		}

		[ $settings, $cache, $langs ] = $services;
		$default                      = $langs->get_default();

		// Switching auto-translate off also stops queued runs, each at its next slice.
		if ( 'publish' !== $source->post_status || ! $default || ! $settings->mt_enabled() || ! (bool) $settings->get( 'mt_auto_translate_on_publish' ) ) {
			return self::stop( $source, $state );
		}

		// The job can run before an importer assigns the language: translate only from a default-language source.
		$manager   = new PostTranslationManager( $cache, $settings );
		$post_lang = $manager->detect_post_language( $post_id );

		if ( $post_lang && self::slug_of( $post_lang ) !== self::slug_of( $default ) ) {
			return self::stop( $source, $state );
		}

		$active = [];

		foreach ( $langs->get_active() as $lang ) {
			if ( self::slug_of( $lang ) !== self::slug_of( $default ) ) {
				$active[ self::slug_of( $lang ) ] = $lang;
			}
		}

		// Fixed at the first slice: an empty mt_auto_translate_languages means every active language.
		if ( null === $state['languages'] ) {
			$scope              = (array) $settings->get( 'mt_auto_translate_languages', [] );
			$state['languages'] = array_values( array_filter( array_keys( $active ), static fn( $slug ): bool => [] === $scope || in_array( $slug, $scope, true ) ) );

			// Who is told about the run, kept when another user retries it; a scheduled run tells its scheduler (as refuse()).
			$told               = 0 === get_current_user_id() && is_int( $args['scheduled_by'] ?? null ) ? max( 0, $args['scheduled_by'] ) : get_current_user_id();
			$state['recipient'] = self::recipient( $told, $source, true );
		}

		$languages = $state['languages'];
		$total     = count( $languages );

		// Every slice: a permission removed since the queue stops the run before its next send. A check that throws
		// refuses for good (never retried).
		$actor  = -1;
		$origin = 'system';
		$grant  = '';

		try {
			[ $actor, $origin ] = self::actor_of( self::job_user(), $source, $args );
			// A scheduled run spends only on the text its grant names (TranslationService::translate_post()).
			$grant   = 'scheduled' === $origin && is_string( $args['grant'] ?? null ) ? $args['grant'] : '';
			$allowed = self::slice_may_spend( $actor, $post_id ) && ( 'scheduled' !== $origin || '' !== $grant );
		} catch ( \Throwable $e ) {
			$allowed = false;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Why the run was refused.
			error_log( sprintf( '[PerfLocale] Post %d was not auto-translated: the permission check failed: %s', $post_id, \PerfLocale\Util\PathRedactor::redact( $e->getMessage() ) ) );
		}

		if ( ! $allowed ) {
			$refusal = new \RuntimeException( self::not_permitted() );

			for ( $rest = $state['next']; $rest < $total; $rest++ ) {
				$lang = $active[ $languages[ $rest ] ] ?? null;

				if ( null === $lang ) {
					++$state['skipped'];
				} else {
					self::failed( $state, $refusal, $lang );
				}
			}

			$state['next'] = $total;
			self::refused( $post_id, $actor, $origin, 'slice', $state['recipient'] );

			return self::finish( $source, $state );
		}

		$web      = null !== $slice && empty( $slice['foreground'] );
		$seconds  = 0.0;
		$deadline = null;

		if ( $web ) {
			[ $seconds, $deadline ] = CallDeadline::for_slice( self::SLICE_SECONDS, empty( $slice['cli'] ) );
		}

		$began       = microtime( true );
		$first       = $state['next'];
		$stopped     = false;
		$unit_stop   = false;
		$continue_at = 0;
		$job_stop    = '';
		$service     = null;
		$previous    = null !== $deadline ? CallDeadline::set( $deadline ) : null;
		$this->abort = null;

		// The latency rule starts from this run's own calls, not another job's in the same request.
		CallDeadline::times( [] );

		try {
			for ( $i = $first; $i < $total; $i++ ) {
				// A slice always runs its first unit.
				if ( $web && $i > $first && microtime( true ) - $began >= $seconds ) {
					$stopped = true;
					break;
				}

				$slug          = $languages[ $i ];
				$state['next'] = $i;

				if ( null !== $slice ) {
					$progress(
						$i,
						$total,
						[
							'checkpoint' => self::with_parts( $state ),
							/* translators: 1: post id, 2: target language slug. Names the item a background job was on. */
							'unit'       => sprintf( __( 'post %1$d into %2$s', 'perflocale' ), $post_id, $slug ),
						]
					);
				}

				$lang = $active[ $slug ] ?? null;
				// The link as stored now (the post checked and written below); a failed read sends nothing.
				$existing_id = null === $lang ? 0 : TranslationService::linked_now( $post_id, \PerfLocale\Util\Scalar::int( get_object_vars( $lang )['id'] ?? 0 ) );

				if ( null === $existing_id && null !== $lang ) {
					self::failed( $state, new \RuntimeException( esc_html__( 'Not translated: the link to this translation could not be read, so nothing was sent. Translate it from the post editor.', 'perflocale' ) ), $lang );
					$state['next'] = $i + 1;
					continue;
				}

				// An empty slot the post manager still links (a stale cache, a link row whose type is not 'post'): judged and
				// bound as that post, so translate_post() refuses it before any send instead of writing it unchecked.
				$existing_id = 0 === $existing_id && null !== $lang ? (int) $manager->get_translation_id( $post_id, $slug ) : (int) $existing_id;

				// A language deactivated since the first slice, or the post's own slot.
				if ( null === $lang || $existing_id === $post_id ) {
					++$state['skipped'];
					$state['next'] = $i + 1;
					continue;
				}

				// Never overwrite a human-touched translation: fill only a missing one or an empty one (auto stubs are
				// recorded as Manual, so source_type cannot tell). A pending mark proves nothing: a person may have saved since.
				$should = true;
				$redo   = false;
				$marked = '';
				$unread = false;

				if ( $existing_id > 0 ) {
					$existing = \PerfLocale\MachineTranslation\SendGate::post_row( $existing_id, $unread );

					// Unread is not missing: its text would be paid for again and replaced.
					if ( $unread ) {
						self::failed( $state, new \RuntimeException( esc_html__( 'Not translated: the link to this translation could not be read, so nothing was sent. Translate it from the post editor.', 'perflocale' ) ), $lang );
						$state['next'] = $i + 1;
						continue;
					}

					$should   = ! $existing instanceof \WP_Post || '' === (string) $existing->post_content;
					// This run's own text save, cut before its meta settled: redone with the kept answers, never skipped as done.
					$redo   = ! $should && isset( $state['pieces']['post'] ) && $slug === $state['pieces']['lang'] && $existing_id === $state['pieces']['post'];
					$should = $should || $redo;
					// Only under the mark this run wrote; another one is another job's. A checkpoint that names none matches nothing.
					$marked = $redo ? $state['pieces']['mark'] ?? 'none' : '';
				}

				/**
				 * Whether the auto-translate flow may (re)translate this language for this post.
				 *
				 * @hook perflocale/mt/should_auto_translate
				 * @param bool   $should      Computed decision (skip non-empty translations).
				 * @param int    $post_id     Source post ID.
				 * @param string $lang_slug   Target language slug.
				 * @param int    $existing_id Existing translation post ID (0 = none).
				 */
				if ( ! (bool) apply_filters( 'perflocale/mt/should_auto_translate', $should, $post_id, $slug, $existing_id ) ) {
					++$state['skipped'];
					$state['next'] = $i + 1;
					continue;
				}

				// The source can be unpublished mid-run: read the status from the table, not the cache.
				$db = $GLOBALS['wpdb'] ?? null;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One primary-key read per language.
				if ( ! $db instanceof \wpdb || 'publish' !== $db->get_var( $db->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $db->posts, $post_id ) ) ) {
					$state['next'] = $total;
					break;
				}

				// Answers this slice opens with: a stop with more is no stall.
				$had = $slug === ( $state['pieces']['lang'] ?? null ) ? $state['pieces']['n'] : 0;

				try {
					// The actor's right on the post written, host-aware as the REST route; translate_post() binds the
					// write to it. A check that throws refuses this language.
					if ( ! self::as_user( $actor, static fn(): bool => $existing_id > 0 ? \PerfLocale\Util\ObjectPermission::edit_narrowed( $existing_id ) : \PerfLocale\Helper::user_can_create_like( $post_id ) ) ) {
						throw new \RuntimeException( $existing_id > 0 ? esc_html__( 'Not translated: the person who published this post cannot edit this translation, so nothing was sent.', 'perflocale' ) : esc_html__( 'Not translated: the person who published this post cannot create content of this type, so nothing was sent.', 'perflocale' ) );
					}

					if ( null === $service ) {
						// Every send asks the publish policy again: a post protected or unpublished meanwhile sends no more.
						$service = new TranslationService( $settings, $cache );
					}

					// Unattended and billed: no meta by default; never for a scheduled run (its grant covers the text only).
					$meta     = 'scheduled' !== $origin && TranslationService::include_meta( false, 'publish', $post_id, $slug );
					$scope    = \PerfLocale\MachineTranslation\SendOrigin::post( $post_id, 'auto_publish' );
					$scope    = 'scheduled' === $origin ? $scope->granted() : $scope;
					$withheld = null;

					// A slice keeps each paid answer in the checkpoint: the next slice pays only the rest.
					$kept = null === $slice ? null : $this->answers( $state, $slug, $settings, $progress, $i, $total, $post_id, $service );

					if ( null !== $slice && null === $kept ) {
						throw new \RuntimeException( esc_html__( 'Not translated: the parts an earlier run saved for this language cannot be read, so nothing more was sent. Translate it from the post editor.', 'perflocale' ) );
					}

					$service->keep_answers( $kept );

					$done     = \PerfLocale\MachineTranslation\SendGate::within(
						$scope,
						function () use ( $service, $post_id, $slug, $meta, $grant, $scope, $existing_id, $redo, $marked, &$withheld ) {
							$done = null !== $this->translate ? ( $this->translate )( $post_id, $slug, $meta, $grant, $existing_id, $service, $redo, $marked ) : $service->translate_post( $post_id, $slug, '', false, $meta, redo: $redo, target_id: $existing_id, expect: $grant, marked: $marked );
							// What the grant kept from a listener (a nested send refused, its text left for a person).
							$withheld = $scope->granted ? \PerfLocale\MachineTranslation\SendGate::take_withheld() : null;

							return $done;
						}
					);

					if ( null !== $withheld ) {
						$state['failures'][] = self::withheld( $withheld, $lang );
					}

					++$state['translated'];
					$state['paced']    = 0;
					$state['failures'] = array_merge( $state['failures'], MtCreateNotice::publish_warnings( is_array( $done ) ? JobResume::keyed( $done ) : [], $lang ) );
				} catch ( DeadlineReachedException $e ) {
					// A checkpoint write inside the call failed (a cancel, a pause): the worker's, not the language's.
					if ( null === $slice ) {
						throw $e;
					}

					if ( null !== $this->abort ) {
						throw $this->abort;
					}

					// A stop that ends a bulk job (changing markup, answers past the checkpoint) ends only this language here.
					if ( $this->ends_language( $state, $e->job_stop(), $post_id, $slug, $lang ) ) {
						$state['next'] = $i + 1;
						continue;
					}

					// A provider's own wait (Retry-After) is not counted as a stop, but 10 in a row end the run (the site's
					// pacing never counts); other stops count with the language's kills, from 0 again after a new answer.
					$moved          = ( $state['pieces']['n'] ?? 0 ) > $had;
					$stops          = $e->paced() || $moved ? 0 : 1 + self::stops_at( $slice, $i );
					$limit          = JobResume::max_stops();
					$state['paced'] = $e->paced() ? $state['paced'] + ( $e->pacing() ? 0 : 1 ) : 0;

					if ( $state['paced'] >= self::PACED_STOPS ) {
						// Paid answers of this language: the job stops with them (every time) instead of failing the rest.
						if ( ! $this->holds( $state, $slug, $slice, true ) ) {
							self::waited_out( $state, array_slice( $languages, $i ), $active, $lang, $e->wait() );
							break;
						}

						$job_stop = self::waited( $e->wait() )->getMessage();
					} elseif ( $stops < $limit ) {
						$continue_at = $e->retry_at();
						$unit_stop   = ! $e->paced();
						$stopped     = true;
						break;
					} else {
						$slow = new \RuntimeException(
							sprintf(
								/* translators: %d: number of background runs in a row whose time limit the provider's answer did not fit in. */
								_n( 'The translation provider did not answer in time in %d run in a row, so this language was not translated.', 'The translation provider did not answer in time in %d runs in a row, so this language was not translated.', $limit, 'perflocale' ),
								$limit
							)
						);

						// Paid answers: the job stops with them once per new answer, as for a provider error.
						if ( $this->holds( $state, $slug, $slice, false ) ) {
							$job_stop = $slow->getMessage();
						} else {
							self::failed( $state, $slow, $lang );
						}
					}
				} catch ( \PerfLocale\Concurrency\BreakerOpenException $e ) {
					if ( null !== $this->abort ) {
						throw $this->abort;
					}

					// Answers past the job row: a wait would buy them again, so the language ends as at a stop above.
					if ( null !== $slice && $this->ends_language( $state, '', $post_id, $slug, $lang ) ) {
						$state['next'] = $i + 1;
						continue;
					}

					// An open breaker is waited out as a provider wait (its kept answers stay).
					$wait = null === $slice ? 0 : \PerfLocale\Resync\Outcome::breaker_wait( $e );

					if ( $wait > 0 && ++$state['paced'] < self::PACED_STOPS ) {
						$continue_at = time() + $wait;
						$stopped     = true;
						break;
					}

					// Paid answers of this language: the job stops with them (every time), as for provider waits and a refused key.
					if ( $this->holds( $state, $slug, $slice, true ) ) {
						$job_stop = $wait > 0 ? self::waited( $wait )->getMessage() : $e->getMessage();
					} elseif ( $wait > 0 ) {
						self::waited_out( $state, array_slice( $languages, $i ), $active, $lang, $wait );
						break;
					} else {
						$state['paced'] = 0;
						self::failed( $state, $e, $lang );
					}
				} catch ( \Throwable $e ) {
					// A cancel or pause swallowed before this failure wins: its language keeps its paid answers.
					if ( null !== $this->abort ) {
						throw $this->abort;
					}

					$state['paced'] = 0;

					// Withheld by the send rule (protected, unpublished or unreadable since): no later language is sent.
					if ( TranslationService::WITHHELD === $e->getCode() && $e instanceof \RuntimeException ) {
						$state['failures'][] = [
							'reason'   => $e->getMessage(),
							'own'      => false,
							'language' => '',
						];
						$state['next']       = $total;
						break;
					}

					// A failure after paid answers stops the job with them (a refused answer is final), so Retry pays only the rest.
					if ( $e instanceof \RuntimeException && ! TranslationService::refuses_answer( $e ) && $this->holds( $state, $slug, $slice, self::stops_always( $e ) ) ) {
						$job_stop = '' !== trim( $e->getMessage() ) ? $e->getMessage() : __( 'The worker stopped before finishing.', 'perflocale' );
					} elseif ( $e instanceof NotSavedException && TranslationService::TAKEN_ON_REDO === $e->getCode() && isset( $state['pieces']['mark'] ) ) {
						// Another job marked it since: its translation, left as it is.
						++$state['skipped'];
					} elseif ( $e instanceof NotSavedException && TranslationService::KEPT_EDITED === $e->getCode() ) {
						// Kept for a person's edit: reported, not failed.
						++$state['skipped'];
						$state['failures'][] = [
							'reason'   => self::cut( $e->getMessage() ),
							'warning'  => true,
							'language' => self::name_of( $lang ),
						];
					} else {
						self::failed( $state, $e, $lang );
					}
				} finally {
					// The translation this call saved goes with the kept answers: the resume redoes it.
					if ( null !== $service && $service->sealed() > 0 && $slug === ( $state['pieces']['lang'] ?? null ) ) {
						$state['pieces']['post'] = $service->sealed();
						$state['pieces']['mark'] = $service->mark();
					}

					$service?->keep_answers( null );
				}

				// The one stop with this language's paid answers: Retry starts here without the waits.
				if ( '' !== $job_stop ) {
					$state['pieces']['stop'] = $state['pieces']['n'] ?? 0;
					$state['paced']          = 0;
					break;
				}

				// The language is done: its answers go with the next checkpoint.
				unset( $state['pieces'] );
				$state['next'] = $i + 1;
			}
		} finally {
			if ( null !== $deadline ) {
				CallDeadline::set( $previous );
			}
		}

		// A cancel or pause at a kept answer that a caller swallowed.
		if ( null !== $this->abort ) {
			throw $this->abort;
		}

		// Failed with the checkpoint and the kept answers, as BulkTranslateJob: Retry continues at this language.
		if ( '' !== $job_stop ) {
			$state['run_failed']                 = true;
			$state['__perflocale_checkpoint']    = true;
			$state['__perflocale_failed_reason'] = $job_stop;

			return $state;
		}

		if ( $stopped ) {
			$state                          = self::with_parts( $state );
			$state['__perflocale_continue'] = true;

			if ( $continue_at > 0 ) {
				$state['__perflocale_continue_at'] = $continue_at;
			}

			// The worker counts the stop at this language (its position), with the kills there.
			if ( $unit_stop ) {
				$state['__perflocale_unit_stop'] = true;
				$state['processed']              = $state['next'];
			}

			return $state;
		}

		unset( $state['pieces'] );
		$state['next'] = $total;

		return self::finish( $source, $state );
	}

	/**
	 * The answers kept for language $slug: the checkpoint's when they are its own, each new one written into the job's
	 * row while it fits (a resume pays again only for answers that did not fit).
	 *
	 * @param Checkpoint      $state    Checkpoint, updated with each new answer.
	 * @param string          $slug     Target language slug.
	 * @param object          $settings Plugin settings.
	 * @param callable        $progress The worker's progress writer.
	 * @param int             $i        Language position.
	 * @param int             $total    Languages.
	 * @param int             $post_id  Source post id.
	 * @param TranslationService $service The service that sends (its sealed() translation is kept too).
	 * @param-out Checkpoint $state
	 * @return \PerfLocale\MachineTranslation\PieceAnswers|null Null when the stored answers cannot be read.
	 */
	private function answers( array &$state, string $slug, object $settings, callable $progress, int $i, int $total, int $post_id, TranslationService $service ): ?\PerfLocale\MachineTranslation\PieceAnswers {
		require_once __DIR__ . '/../../MachineTranslation/PieceAnswers.php';

		$stored = isset( $state['pieces'] ) && $state['pieces']['lang'] === $slug ? $state['pieces'] : null;

		$this->kept_full = false;

		// Unreadable answers fail the language (paying again is not the fallback).
		if ( null !== $stored && '' !== \PerfLocale\MachineTranslation\PieceAnswers::unreadable( $stored['data'], $stored['n'] ) ) {
			unset( $state['pieces'] );

			return null;
		}

		return new \PerfLocale\MachineTranslation\PieceAnswers(
			null === $stored ? [] : \PerfLocale\MachineTranslation\PieceAnswers::unpack( $stored['data'] ),
			$settings,
			function ( \PerfLocale\MachineTranslation\PieceAnswers $answers ) use ( &$state, $slug, $progress, $i, $total, $post_id, $service ): void {
				$point           = $state;
				$saved           = $service->sealed() > 0 ? $service->sealed() : ( $state['pieces']['post'] ?? 0 );
				$mark            = $service->sealed() > 0 ? $service->mark() : ( $state['pieces']['mark'] ?? '' );
				$point['pieces'] = [
					'lang' => $slug,
					'data' => $answers->pack(),
					'n'    => $answers->count(),
				];

				// A kill after the text save resumes it as a redo too.
				if ( $saved > 0 ) {
					$point['pieces']['post'] = $saved;

					if ( '' !== $mark ) {
						$point['pieces']['mark'] = $mark;
					}
				}

				$json = wp_json_encode( $point );

				// Once one does not fit, none does: the map only grows.
				if ( $this->kept_full || '' === $point['pieces']['data'] || ! is_string( $json ) || strlen( $json ) + 2048 > \PerfLocale\Background\JobState::MAX_RESULT_BYTES ) {
					$this->kept_full = true;

					return;
				}

				try {
					$progress(
						$i,
						$total,
						[
							'checkpoint' => self::with_parts( $point ),
							/* translators: 1: post id, 2: target language slug. Names the item a background job was on. */
							'unit'       => sprintf( __( 'post %1$d into %2$s', 'perflocale' ), $post_id, $slug ),
						]
					);
				} catch ( \Throwable $e ) {
					// Stops the call here; execute() throws it again.
					$this->abort = $e;

					throw new DeadlineReachedException();
				}

				$state = $point;
			}
		);
	}

	/**
	 * A checkpoint with the number of its kept answers as the language's progress (JobResume::PARTIAL_KEY), so the worker
	 * does not count a slice that got a new answer as a stall.
	 *
	 * @param array<string, mixed> $state Checkpoint.
	 * @return array<string, mixed>
	 */
	private static function with_parts( array $state ): array {
		$pieces = $state['pieces'] ?? null;

		return is_array( $pieces ) ? [ JobResume::PARTIAL_KEY => $pieces['n'] ?? 0 ] + $state : $state;
	}

	/**
	 * Whether this language's paid answers stop the job instead of failing it: in a slice, kept in the row, and either
	 * $always or a new answer since the last stop (once per new answer, so a Retry cannot loop).
	 *
	 * @param array<string, mixed>      $state  Checkpoint.
	 * @param string                    $slug   Language slug.
	 * @param array<mixed>|null         $slice  Worker slice (null: inline run, nothing kept).
	 * @param bool                      $always Stop every time.
	 * @return bool
	 */
	private function holds( array $state, string $slug, ?array $slice, bool $always ): bool {
		$pieces = $state['pieces'] ?? null;

		return null !== $slice && ! $this->kept_full && is_array( $pieces ) && $slug === $pieces['lang'] && $pieces['n'] > 0 && ( $always || $pieces['n'] > ( $pieces['stop'] ?? 0 ) );
	}

	/**
	 * A refusal that sent nothing and passes only with time or an operator: cap, open breaker, key refused, no credit (as
	 * BulkTranslateJob::provider_stop()).
	 *
	 * @param \Throwable $e Failure.
	 * @return bool
	 */
	private static function stops_always( \Throwable $e ): bool {
		return $e instanceof \PerfLocale\MachineTranslation\NotSentException || $e instanceof \PerfLocale\Concurrency\BreakerOpenException || in_array( $e->getCode(), [ 401, 402, 403 ], true );
	}

	/**
	 * Who spends for a run, and how it was found: the job user; for a system job the user who scheduled it
	 * (`scheduled_by`), else the post author only under WP-CLI (`cli`), else none. A user of 0 or less refuses
	 * (may_spend()).
	 *
	 * @param int                  $user  Job user (0: system job).
	 * @param \WP_Post             $post  The published post.
	 * @param array<string, mixed> $extra System-job args: `scheduled_by`, `grant`, `cli`.
	 * @return array{0: int, 1: string} Actor and origin: user, scheduled or system.
	 */
	private static function actor_of( int $user, \WP_Post $post, array $extra = [] ): array {
		if ( 0 !== $user ) {
			return [ $user, 'user' ];
		}

		if ( array_key_exists( 'scheduled_by', $extra ) ) {
			return [ is_int( $extra['scheduled_by'] ) ? $extra['scheduled_by'] : -1, 'scheduled' ];
		}

		// A 1.0.7.3 publisher note is a notice recipient only (recipient()), never an actor.
		return [ true === ( $extra['cli'] ?? null ) ? (int) $post->post_author : 0, 'system' ];
	}

	/**
	 * Whether the actor may spend machine translation on the post (no user, or one that cannot be read, may not).
	 *
	 * Edit and read: in core neither implies the other, and the post's text leaves the site.
	 *
	 * @param int $actor   User.
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function may_spend( int $actor, int $post_id ): bool {
		return \PerfLocale\Util\StoredUser::can( $actor, 'perflocale_use_mt' )
			&& \PerfLocale\Util\StoredUser::can( $actor, 'edit_post', $post_id )
			&& \PerfLocale\Util\StoredUser::can( $actor, 'read_post', $post_id );
	}

	/**
	 * may_spend() and the host's edit and read answers for the actor: a worker slice only, as the publish request never switches user.
	 *
	 * @param int $actor   User.
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function slice_may_spend( int $actor, int $post_id ): bool {
		return self::may_spend( $actor, $post_id ) && self::as_user( $actor, static fn(): bool => \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) && \PerfLocale\Util\ObjectPermission::read_narrowed( $post_id ) );
	}

	/**
	 * The job's stored user in a worker run (-1 when its row cannot be read); the current user in a direct run.
	 *
	 * @return int
	 */
	private static function job_user(): int {
		$job_id = WorkerRunner::current_job_id( self::TYPE );

		if ( '' === $job_id ) {
			return get_current_user_id();
		}

		$row = JobState::get( $job_id );

		return is_int( $row['created_by'] ?? null ) ? $row['created_by'] : -1;
	}

	/**
	 * End a user's queued and running runs as refused before their jobs lose their owner (user deleted, removed from
	 * the site, erased): a run without its user would spend as the post author.
	 *
	 * @param int $user_id User.
	 * @return bool False when a read failed or a run is left: the caller must not anonymize.
	 */
	public static function stop_for_user( int $user_id ): bool {
		self::$leaving = $user_id;

		try {
			foreach ( self::active_for( $user_id ) ?? [] as $job_id ) {
				if ( JobState::mark_failed( $job_id, self::not_permitted() ) ) {
					JobState::fire_failed( $job_id, self::not_permitted() );
				}
			}
		} finally {
			self::$leaving = 0;
		}

		// Read again: a failed read, a refused write or a run queued meanwhile leaves the jobs as they are.
		return [] === self::active_for( $user_id );
	}

	/**
	 * The user's queued and running runs (index created_by); null when the read failed.
	 *
	 * @param int $user_id User.
	 * @return array<int, string>|null
	 */
	private static function active_for( int $user_id ): ?array {
		$db = $GLOBALS['wpdb'] ?? null;

		if ( ! $db instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- User removal only; the jobs table is never cached.
		$ids = $db->get_col( $db->prepare( "SELECT uuid FROM %i WHERE created_by = %d AND type = %s AND status IN ('queued', 'running')", \PerfLocale\Database\Schema::table( 'jobs' ), $user_id, self::TYPE ) );

		return '' === $db->last_error ? array_values( array_map( static fn( $id ): string => \PerfLocale\Util\Scalar::str( $id ), $ids ) ) : null;
	}

	/**
	 * A refused queue: its user is told, as for a job that could not be queued.
	 *
	 * @param \WP_Post $post   Published post.
	 * @param int      $actor  Refused actor.
	 * @param string   $origin user, scheduled, legacy or system.
	 * @param string   $stage  queue or legacy.
	 * @return void
	 */
	private static function refuse( \WP_Post $post, int $actor, string $origin, string $stage ): void {
		$user = 'user' === $origin ? $actor : ( 'scheduled' === $origin ? max( 0, $actor ) : 0 );

		self::not_queued( $post, 'legacy' === $origin ? __( 'This post was not machine-translated automatically: an earlier version of PerfLocale queued it. Translate it from the post editor.', 'perflocale' ) : self::not_permitted(), $user );
		self::refused( (int) $post->ID, $actor, $origin, $stage, self::recipient( $user, $post, true ) );
	}

	/**
	 * Report a refusal: the action, and a log line when no user can be told.
	 *
	 * @param int    $post_id   Post.
	 * @param int    $actor     Refused actor (-1: the job row could not be read).
	 * @param string $origin    user, scheduled, legacy or system.
	 * @param string $stage     queue, legacy or slice.
	 * @param int    $recipient User told (0: none).
	 * @return void
	 */
	private static function refused( int $post_id, int $actor, string $origin, string $stage, int $recipient ): void {
		if ( $recipient <= 0 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No user can be told.
			error_log( sprintf( '[PerfLocale] Post %d was not auto-translated: its publisher may not use machine translation (perflocale_use_mt).', $post_id ) );
		}

		if ( has_action( 'perflocale/mt/auto_translate_refused' ) ) {
			/**
			 * Auto-translate on publish was refused: the actor lacks perflocale_use_mt, or edit_post or read_post on the post.
			 *
			 * @hook perflocale/mt/auto_translate_refused
			 * @since 1.0.8.1
			 * @param int    $post_id  Post ID.
			 * @param int    $actor_id Refused user (0: none).
			 * @param string $origin   user (the publisher), scheduled (the user who scheduled it), legacy (a 1.0.7.3 event,
			 *                         always refused; its noted publisher) or system (the post author under WP-CLI, else none).
			 * @param string $stage    queue, legacy (a 1.0.7.3 event) or slice (a queued run).
			 */
			try {
				do_action( 'perflocale/mt/auto_translate_refused', $post_id, max( 0, $actor ), $origin, $stage );
			} catch ( \Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A listener must not undo the refusal.
				error_log( sprintf( '[PerfLocale] Post %d: a perflocale/mt/auto_translate_refused listener failed: %s', $post_id, \PerfLocale\Util\PathRedactor::redact( $e->getMessage() ) ) );
			}
		}
	}

	/**
	 * The reason shown when the actor may not spend.
	 *
	 * @return string
	 */
	public static function not_permitted(): string {
		return __( 'This post was not machine-translated because the person who published it does not have the "Use machine translation" permission.', 'perflocale' );
	}

	/**
	 * Stops the worker counted at language $i before this slice: only at the slice's first language.
	 *
	 * @param array<mixed> $slice The slice args.
	 * @param int          $i     Language position.
	 * @return int
	 */
	private static function stops_at( array $slice, int $i ): int {
		$stops = is_array( $slice['stops'] ?? null ) ? $slice['stops'] : [];

		return ( $stops['at'] ?? null ) === $i && is_int( $stops['count'] ?? null ) ? $stops['count'] : 0;
	}

	/**
	 * The stop note of a language whose paid answers no longer fit the job row.
	 *
	 * @param int    $post_id Source post id.
	 * @param string $slug    Target language slug.
	 * @return string
	 */
	private static function full_note( int $post_id, string $slug ): string {
		return sprintf(
			/* translators: 1: post id, 2: target language slug */
			__( 'Post %1$d into %2$s: the job cannot keep more of this post\'s translated parts between background runs, so it was stopped. Run background jobs with WP-CLI (system cron, no time limit) or shorten the post; then translate it from the post editor.', 'perflocale' ),
			$post_id,
			$slug
		);
	}

	/**
	 * End the language at a stop a later run would pay for again: a bulk job's stop ($stop) or answers past the job row.
	 *
	 * @param Checkpoint $state   Checkpoint.
	 * @param string     $stop    The stop's own reason ('': none).
	 * @param int        $post_id Post.
	 * @param string     $slug    Language slug.
	 * @param object     $lang    Language.
	 * @param-out Checkpoint $state
	 * @return bool Whether the language ended.
	 */
	private function ends_language( array &$state, string $stop, int $post_id, string $slug, object $lang ): bool {
		if ( '' === $stop && ! $this->kept_full ) {
			return false;
		}

		self::failed( $state, new \RuntimeException( '' !== $stop ? $stop : self::full_note( $post_id, $slug ) ), $lang ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where thrown or in full_note().
		$state['paced'] = 0;
		unset( $state['pieces'] );

		return true;
	}

	/**
	 * The PACED_STOPS waits note.
	 *
	 * @param int $wait Seconds of the last wait.
	 * @return \RuntimeException
	 */
	private static function waited( int $wait ): \RuntimeException {
		return new \RuntimeException(
			sprintf(
				/* translators: 1: number of waits, 2: seconds of the last wait */
				__( 'The provider asked to wait %1$d times in a row (rate limit; last wait %2$d seconds), so the remaining languages were not translated. Translate them again later.', 'perflocale' ),
				self::PACED_STOPS,
				$wait
			)
		);
	}

	/**
	 * PACED_STOPS provider waits in a row: the remaining languages fail, named.
	 *
	 * @param Checkpoint            $state  Checkpoint.
	 * @param array<int, string>    $rest   Slugs of the language at the stop and those after it.
	 * @param array<string, object> $active Active languages by slug.
	 * @param object                $lang   The language at the stop.
	 * @param int                   $wait   Seconds of the last wait.
	 * @param-out Checkpoint $state
	 * @return void
	 */
	private static function waited_out( array &$state, array $rest, array $active, object $lang, int $wait ): void {
		$waited = self::waited( $wait );

		foreach ( $rest as $slug ) {
			self::failed( $state, $waited, $active[ $slug ] ?? $lang );
		}

		$state['paced'] = 0;
	}

	/**
	 * Count a language that failed; benign cases (the post deleted mid-run, a stub reused) are neither logged nor shown.
	 *
	 * @param Checkpoint $state Checkpoint.
	 * @param \Throwable $e     Failure.
	 * @param object     $lang  Language.
	 * @param-out Checkpoint $state
	 * @return void
	 */
	private static function failed( array &$state, \Throwable $e, object $lang ): void {
		$msg = $e->getMessage();

		if ( str_contains( $msg, 'Source post not found' ) || str_contains( $msg, 'Invalid post ID' ) || str_contains( $msg, 'Невалидно ID' ) ) {
			++$state['skipped'];
			return;
		}

		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-log diagnostic.
			error_log( 'PerfLocale auto-translate failed for ' . self::slug_of( $lang ) . ': ' . $msg );
		}

		++$state['failed'];
		$state['first_error'] = '' === $state['first_error'] ? self::cut( $msg ) : $state['first_error'];
		$state['failures'][]  = [
			'reason'   => self::cut( $msg ),
			'own'      => $e instanceof NotSavedException || $e instanceof \PerfLocale\Translation\KsesFailed,
			'language' => self::name_of( $lang ),
		];
	}

	/**
	 * A send the grant refused after a language was translated: logged on the job; returns the scheduler's warning.
	 *
	 * @param string $why  Refusal.
	 * @param object $lang Language.
	 * @return array<string, mixed>
	 */
	private static function withheld( string $why, object $lang ): array {
		$job_id = WorkerRunner::current_job_id( self::TYPE );

		if ( '' !== $job_id ) {
			JobState::append_log( $job_id, self::name_of( $lang ) . ': ' . $why, 'grant' );
		}

		return [
			'reason'   => self::cut( $why ),
			'warning'  => true,
			'language' => self::name_of( $lang ),
		];
	}

	/**
	 * End before any language: as finish() once the run has started, else without touching the post's notice.
	 *
	 * @param \WP_Post   $source The published post.
	 * @param Checkpoint $state  Checkpoint.
	 * @return Checkpoint
	 */
	private static function stop( \WP_Post $source, array $state ): array {
		return null === $state['languages'] ? $state : self::finish( $source, $state );
	}

	/**
	 * Record what the run could not save for its user, and return the final checkpoint.
	 *
	 * @param \WP_Post   $source The published post.
	 * @param Checkpoint $state  Checkpoint.
	 * @return Checkpoint
	 */
	private static function finish( \WP_Post $source, array $state ): array {
		$job_id  = WorkerRunner::current_job_id( self::TYPE );
		$current = get_current_user_id();

		// A worker run keeps the noted publisher until its completion is saved: a replay must find the same actor.
		$user = self::recipient( $current, $source, '' !== $job_id );

		if ( $current <= 0 ) {
			self::forget_publisher_when_complete( $job_id, (int) $source->ID );
		}

		MtCreateNotice::remember_publish( $state['recipient'] > 0 ? $state['recipient'] : $user, (int) $source->ID, $state['failures'] );

		return $state;
	}

	/**
	 * Delete the post's noted publisher once the worker has saved this job's completion (deleting twice is harmless).
	 *
	 * @param string $job_id  Job.
	 * @param int    $post_id Post.
	 * @return void
	 */
	private static function forget_publisher_when_complete( string $job_id, int $post_id ): void {
		$listener = static function ( $done ) use ( $job_id, $post_id, &$listener ): void {
			if ( $done !== $job_id ) {
				return;
			}

			remove_action( 'perflocale/jobs/completed', $listener );
			MtCreateNotice::take_publisher( $post_id );
		};

		add_action( 'perflocale/jobs/completed', $listener );
	}

	/**
	 * Who is told about a run: its user; for a system job the publisher 1.0.7.3 noted for its event, else the author.
	 *
	 * @param int      $user Job user (0: system job).
	 * @param \WP_Post $post The published post.
	 * @param bool     $keep Leave the note: the run may still be retried.
	 * @return int
	 */
	private static function recipient( int $user, \WP_Post $post, bool $keep ): int {
		if ( $user > 0 ) {
			return $user;
		}

		$noted = MtCreateNotice::take_publisher( (int) $post->ID, $keep );

		// A noted publisher who has left the site is no recipient.
		return \PerfLocale\Util\StoredUser::can( $noted, 'read' ) ? $noted : (int) $post->post_author;
	}

	/**
	 * A checkpoint read from a stored result; anything else starts from the first language.
	 *
	 * @param array<mixed> $resume Stored result.
	 * @return Checkpoint
	 */
	private static function state( array $resume ): array {
		$count     = static fn( $v ): int => is_int( $v ) ? max( 0, $v ) : 0;
		$languages = is_array( $resume['languages'] ?? null ) ? array_values( array_filter( $resume['languages'], 'is_string' ) ) : null;
		$failures  = [];

		foreach ( is_array( $resume['failures'] ?? null ) ? $resume['failures'] : [] as $failure ) {
			if ( is_array( $failure ) ) {
				$failures[] = JobResume::keyed( $failure );
			}
		}
		$next      = $count( $resume['next'] ?? 0 );

		if ( null === $languages || $next > count( $languages ) ) {
			$languages = null;
			$next      = 0;
		}

		$pieces = $resume['pieces'] ?? null;
		$state  = [
			'languages'   => $languages,
			'next'        => $next,
			'translated'  => $count( $resume['translated'] ?? 0 ),
			'skipped'     => $count( $resume['skipped'] ?? 0 ),
			'failed'      => $count( $resume['failed'] ?? 0 ),
			'first_error' => is_string( $resume['first_error'] ?? null ) ? $resume['first_error'] : '',
			'failures'    => $failures,
			'recipient'   => $count( $resume['recipient'] ?? 0 ),
			'paced'       => $count( $resume['paced'] ?? 0 ),
		];

		// The answers kept for the language a stop left (answers()).
		if ( null !== $languages && is_array( $pieces ) && is_string( $pieces['lang'] ?? null ) && is_string( $pieces['data'] ?? null ) && is_int( $pieces['n'] ?? null ) ) {
			$stop            = $pieces['stop'] ?? 0;
			$state['pieces'] = [
				'lang' => $pieces['lang'],
				'data' => $pieces['data'],
				'n'    => $pieces['n'],
				'stop' => is_int( $stop ) && $stop >= 0 && $stop <= $pieces['n'] ? $stop : $pieces['n'],
			];

			if ( is_int( $pieces['post'] ?? null ) && $pieces['post'] > 0 ) {
				$state['pieces']['post'] = $pieces['post'];

				if ( is_string( $pieces['mark'] ?? null ) && '' !== $pieces['mark'] ) {
					$state['pieces']['mark'] = $pieces['mark'];
				}
			}
		}

		return $state;
	}

	/**
	 * End of a run that failed for good ({@see JobState} run_end): its user is told which languages were not done.
	 *
	 * @param array<string, mixed> $row Job row.
	 * @return void
	 */
	public static function run_ended( array $row ): void {
		if ( 'failed' !== ( $row['status'] ?? null ) ) {
			return;
		}

		$args = is_array( $row['args'] ?? null ) ? $row['args'] : [];
		$post = is_numeric( $args['post_id'] ?? null ) ? get_post( (int) $args['post_id'] ) : null;

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$result = is_array( $row['result'] ?? null ) ? $row['result'] : [];
		unset( $result[ JobState::RESUME_KEY ] );

		$state  = self::state( $result );
		$reason = is_string( $row['error'] ?? null ) && '' !== $row['error'] ? $row['error'] : __( 'The worker stopped before finishing.', 'perflocale' );
		$left   = null === $state['languages'] ? [ '' ] : array_slice( $state['languages'], $state['next'] );
		$langs  = self::services()[2] ?? null;

		foreach ( $left as $slug ) {
			$lang                = '' !== $slug && null !== $langs ? $langs->find_by_slug( $slug ) : null;
			$state['failures'][] = [
				'reason'   => self::cut( $reason ),
				'own'      => false,
				'language' => null !== $lang ? self::name_of( $lang ) : $slug,
			];
		}

		$user = is_int( $row['created_by'] ?? null ) ? $row['created_by'] : 0;
		$to   = $state['recipient'] > 0 ? $state['recipient'] : self::recipient( $user, $post, true );

		// A user who is leaving gets nothing stored; the post author is told instead.
		if ( $to === self::$leaving ) {
			$to = (int) $post->post_author === $to ? 0 : (int) $post->post_author;
		}

		MtCreateNotice::remember_publish( $to, (int) $post->ID, $state['failures'] );
	}

	/**
	 * The services a run needs; null before they are registered.
	 *
	 * @return array{0: Settings, 1: CacheManager, 2: LanguageRepository}|null
	 */
	private static function services(): ?array {
		$plugin   = Plugin::get_instance();
		$settings = $plugin->has( 'settings' ) ? $plugin->get( 'settings' ) : null;
		$cache    = $plugin->has( 'cache' ) ? $plugin->get( 'cache' ) : null;
		$langs    = $plugin->has( 'lang_repo' ) ? $plugin->get( 'lang_repo' ) : null;

		if ( ! $settings instanceof Settings || ! $cache instanceof CacheManager || ! $langs instanceof LanguageRepository ) {
			return null;
		}

		return [ $settings, $cache, $langs ];
	}

	/**
	 * A language's name, else its slug.
	 *
	 * @param object $lang Language.
	 * @return string
	 */
	private static function name_of( object $lang ): string {
		$vars = get_object_vars( $lang );
		$name = $vars['name'] ?? '';

		return is_string( $name ) && '' !== $name ? $name : self::slug_of( $lang );
	}

	/**
	 * A language's slug.
	 *
	 * @param object $lang Language.
	 * @return string
	 */
	private static function slug_of( object $lang ): string {
		$slug = get_object_vars( $lang )['slug'] ?? '';

		return is_string( $slug ) ? $slug : '';
	}

	/**
	 * A reason kept in the checkpoint, at most 500 characters (MtCreateNotice keeps no more).
	 *
	 * @param string $text Reason.
	 * @return string
	 */
	private static function cut( string $text ): string {
		return mb_substr( $text, 0, 500 );
	}
}
