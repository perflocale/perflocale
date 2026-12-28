<?php
/**
 * A post too long for one interactive request, handed to a background job.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown by translate_post() for an interactive caller ({@see TranslationService::hand_off_above()}) before any provider
 * call when content needs more pieces than it sends at once, or when the provider asked to wait or a call would not fit
 * the request; nothing was written. A literal require, as only interactive callers meet it.
 *
 * @since 1.0.8
 */
final class PiecesHandOff extends \RuntimeException {

	/**
	 * The pair has a translation.
	 *
	 * @var bool
	 */
	public readonly bool $exists;

	/**
	 * Why queue() got no job while another one may be sending the post ('' when it did not get that far): the caller
	 * answers it and never translates the post itself.
	 *
	 * @since 1.0.8.3
	 * @var string
	 */
	private string $refusal = '';

	/**
	 * Constructor.
	 *
	 * @param int               $post_id      Source post.
	 * @param string            $target_lang  Target language slug.
	 * @param bool              $include_meta Translate the registered meta fields too.
	 * @param int               $translation  The pair's translation post (0: none).
	 * @param int               $pieces       Pieces the content needs.
	 * @param string            $reason       'parts', 'wait' (a rate-limit wait) or 'slow' (a call would not fit the request).
	 * @param int               $wait         Seconds until the next request ('wait').
	 * @param int               $latency      The request's slowest call in seconds, negative when cut; the job starts from it.
	 * @param int|null          $asked        Seconds the provider asked for ({@see DeadlineReachedException::asked()}).
	 * @param PieceAnswers|null $answers      Answers the request was paid for; the queued job starts from them.
	 * @param bool              $include_edited The request may replace edits made after the last machine write; its job too.
	 */
	public function __construct( public readonly int $post_id, public readonly string $target_lang, public readonly bool $include_meta, public readonly int $translation, public readonly int $pieces, public readonly string $reason = 'parts', public readonly int $wait = 0, public readonly int $latency = 0, public readonly ?int $asked = null, public readonly ?PieceAnswers $answers = null, public readonly bool $include_edited = false ) {
		$this->exists = $translation > 0;
		parent::__construct( esc_html( $this->notice() ) );
	}

	/**
	 * The sentence a user sees once the post is queued.
	 *
	 * @return string
	 */
	public function notice(): string {
		return match ( $this->reason ) {
			'wait'  => $this->wait_notice(),
			'slow'  => __( 'The provider answers too slowly for this request, so this post is machine-translated in a background job. The translation appears when the job is done.', 'perflocale' ),
			default => self::queued_message( $this->pieces ),
		};
	}

	/**
	 * Whether the dispatch was refused for now (a busy admission lock, a database error, a job not proven absent).
	 *
	 * @since 1.0.8.3
	 * @return bool
	 */
	public function refused(): bool {
		return '' !== $this->refusal;
	}

	/**
	 * Why the post was not translated when it could not be queued: a refused dispatch, or a stop (not its length) that sent
	 * it here.
	 *
	 * @return string '' for 'parts' (the caller translates it in the request).
	 */
	public function unqueued(): string {
		return '' !== $this->refusal ? $this->refusal : match ( $this->reason ) {
			'wait'  => DeadlineReachedException::wait_text( $this->wait, $this->asked ),
			'slow'  => __( 'The provider did not answer within the time this request has, so nothing was saved. Translate the post with the bulk action (a background job) or with WP-CLI.', 'perflocale' ),
			default => '',
		};
	}

	/**
	 * The queued notice of a rate-limit wait, worded as {@see DeadlineReachedException::wait_text()}.
	 *
	 * @return string
	 */
	private function wait_notice(): string {
		$wait  = max( 1, $this->wait );
		$asked = $this->asked;

		if ( DeadlineReachedException::asked_kept( $wait, $asked ) ) {
			$wait = $asked ?? $wait;

			/* translators: %d: seconds */
			return sprintf( _n( 'The provider asked to wait %d second, so this post is machine-translated in a background job. The translation appears when the job is done.', 'The provider asked to wait %d seconds, so this post is machine-translated in a background job. The translation appears when the job is done.', $wait, 'perflocale' ), $wait );
		}

		if ( $asked > 0 ) {
			/* translators: 1: seconds PerfLocale waits, 2: seconds the provider asked for */
			return sprintf( _n( 'Rate limit: waiting %1$d second before the next request (the provider asked for %2$d), so this post is machine-translated in a background job. The translation appears when the job is done.', 'Rate limit: waiting %1$d seconds before the next request (the provider asked for %2$d), so this post is machine-translated in a background job. The translation appears when the job is done.', $wait, 'perflocale' ), $wait, $asked );
		}

		/* translators: %d: seconds */
		return sprintf( _n( 'Rate limit: waiting %d second before the next request, so this post is machine-translated in a background job. The translation appears when the job is done.', 'Rate limit: waiting %d seconds before the next request, so this post is machine-translated in a background job. The translation appears when the job is done.', $wait, 'perflocale' ), $wait );
	}

	/**
	 * The sentence a user sees for a queued post.
	 *
	 * @param int $pieces Pieces.
	 * @return string
	 */
	public static function queued_message( int $pieces ): string {
		return sprintf(
			/* translators: %d: number of parts the post is sent in */
			_n( 'This post is sent in %d part, so it is machine-translated in a background job. The translation appears when the job is done.', 'This post is sent in %d parts, so it is machine-translated in a background job. The translation appears when the job is done.', $pieces, 'perflocale' ),
			$pieces
		);
	}

	/**
	 * Queue the pair as a bulk translation job, or join the user's own one in flight for it; '' when it cannot be (the
	 * user may not run it or edit the translation: the caller translates it in the request instead; or refused()). An
	 * existing translation is overwritten by that job only while it stays as it is now (overwrite_args()).
	 * A new job starts from this request's answers and provider wait (seed()); with no job they are kept for the next request.
	 *
	 * @param string $trigger BulkTranslateJob trigger: 'rest', or 'auto_create' for + Create (its password policy).
	 * @return string Job id, or ''.
	 */
	public function queue( string $trigger ): string {
		$seeded = false;
		$job    = $this->dispatch( $trigger, $seeded );

		if ( null !== $this->answers && $this->answers->count() > 0 ) {
			if ( '' === $job ) {
				$this->keep();
			} elseif ( $seeded ) {
				self::forget( $this->post_id, $this->target_lang );
			}
		}

		return $job;
	}

	/**
	 * The key of a pair's answers kept with no job, in ReSync's kept-set storage (its expiry, index, uninstall and export rules).
	 *
	 * @param int    $post_id Source post.
	 * @param string $lang    Target language slug.
	 * @return string
	 */
	private static function kept_key( int $post_id, string $lang ): string {
		return 'perflocale_resync_units_' . md5( \PerfLocale\Util\StateHash::plain( 'handoff', (string) get_current_blog_id(), (string) $post_id, $lang ) );
	}

	/**
	 * The key of a pair's answers a ReSync fill kept: Filler::units_key() of the post route, in 1.0.8.2 too. Built here so a
	 * save with nothing kept loads no ReSync class.
	 *
	 * @param int $post_id     Source post.
	 * @param int $language_id Language.
	 * @return string
	 */
	private static function fill_key( int $post_id, int $language_id ): string {
		return 'perflocale_resync_units_' . md5( get_current_blog_id() . ':fill:' . $post_id . ':' . $language_id . ':post' );
	}

	/**
	 * A kept set's chunk as stored now, past this process's own copy: false for none, null when it could not be read. One
	 * query where a transient that is not there costs two.
	 *
	 * @since 1.0.8.3
	 * @internal UnitTranslator.
	 * @param string $name The chunk's transient.
	 * @return mixed
	 */
	public static function stored( string $name ): mixed {
		global $wpdb;

		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $name, 'transient', true );
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return get_transient( $name );
		}

		$rows = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, '_transient_' . $name ) );

		if ( null === $rows ) {
			return null;
		}

		return [] === $rows ? false : maybe_unserialize( \PerfLocale\Util\Scalar::str( $rows[0]['option_value'] ?? '' ) );
	}

	/**
	 * Keep this request's answers for the next one; a store that refuses them changes nothing.
	 *
	 * @return void
	 */
	private function keep(): void {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->get( 'settings' );
		$cache    = $plugin->get( 'cache' );
		$post     = SendGate::post_row( $this->post_id );

		if ( null === $this->answers || ! $post instanceof \WP_Post || ! $settings instanceof \PerfLocale\Settings || ! $cache instanceof \PerfLocale\Cache\CacheManager ) {
			return;
		}

		try {
			[ $key, $version, $request ] = \PerfLocale\Resync\Filler::post_set( $post, $this->target_lang, self::kept_key( $this->post_id, $this->target_lang ), new TranslationService( $settings, $cache ) );
		} catch ( \RuntimeException ) {
			// No provider any more: no answer of it could be used.
			return;
		}

		$reuse = \PerfLocale\Resync\UnitTranslator::kept( $key, $version, $request );
		$kept  = $reuse['kept'];

		// Another request's answers of the same pair stay.
		$this->answers->merge( new PieceAnswers( PieceAnswers::unpack( $reuse['texts']['answers'] ?? '' ), $settings, static function (): void {} ) );

		$write = \PerfLocale\Resync\UnitTranslator::checkpoint(
			$key,
			$version,
			$request,
			[
				'kept'    => $kept,
				'next'    => 0,
				'expires' => $reuse['expires'],
			],
			$kept
		);
		$write( [ 'answers' => $this->answers->pack() ], [] );
	}

	/**
	 * The answers an earlier request paid for and could not hand to a job, or a stopped ReSync fill left before it saved the
	 * text; null for none of this source and these settings.
	 *
	 * @since 1.0.8.3
	 * @param \WP_Post           $post     Source post as sent.
	 * @param string             $lang     Target language slug.
	 * @param TranslationService $service  The service.
	 * @param object             $settings Plugin settings (get()).
	 * @param bool               $fill     The caller is a ReSync fill (it reads its own answers itself).
	 * @return PieceAnswers|null
	 * @throws NotSentException When a fill's answers could not be read, or one runs now (NotSentException::UNREAD).
	 */
	public static function carried( \WP_Post $post, string $lang, TranslationService $service, object $settings, bool $fill = false ): ?PieceAnswers {
		require_once __DIR__ . '/PieceAnswers.php';

		$key    = self::kept_key( $post->ID, $lang );
		$row    = self::stored( $key );
		$own    = null === $row || false === $row ? [ 'unread' => null === $row ] : \PerfLocale\Resync\UnitTranslator::kept( ...\PerfLocale\Resync\Filler::post_set( $post, $lang, $key, $service ) );
		$stored = PieceAnswers::unpack( $own['texts']['answers'] ?? '' );

		// Paid answers may be there: sent now, they would be bought again.
		if ( $own['unread'] ) {
			NotSentException::refuse_unread();
		}

		if ( ! $fill ) {
			$id = self::language_id( $lang );
			// Nearly every pair has no set: one read. A translation with text does not use it, so it never waits for it.
			$first  = self::stored( self::fill_key( $post->ID, $id ) );
			$linked = false === $first ? -1 : TranslationService::linked_now( $post->ID, $id );
			$unread = false;
			$target = $linked > 0 ? SendGate::post_row( $linked, $unread ) : null;
			$empty  = 0 === $linked || ( null !== $target && '' === trim( $target->post_content ) );
			$left   = $empty && null !== $first ? \PerfLocale\Resync\Filler::left_answers( $post, $lang, $id, $service ) : null;

			if ( null === $linked || $unread || ( $empty && null === $left ) ) {
				NotSentException::refuse_unread();
			}

			$runs = [] !== ( $left['answers'] ?? [] ) && \PerfLocale\Background\JobLock::type_held_now( \PerfLocale\Background\Jobs\ContentResyncJob::TYPE );

			if ( $runs || ( $left['damaged'] ?? false ) ) {
				NotSentException::refuse_kept( $runs );
			}

			$stored += $left['answers'] ?? [];
		}

		return [] === $stored ? null : new PieceAnswers( $stored, $settings, static function (): void {} );
	}

	/**
	 * Drop a pair's kept answers: saved, handed to a job, or part of a result that was refused. With $saved a ReSync fill's too:
	 * the translation is there, or the answers cannot be used.
	 *
	 * @since 1.0.8.3
	 * @param int    $post_id Source post.
	 * @param string $lang    Target language slug.
	 * @param bool   $saved   Also a ReSync fill's.
	 * @return void
	 */
	public static function forget( int $post_id, string $lang, bool $saved = false ): void {
		foreach ( [ self::kept_key( $post_id, $lang ), ...( $saved ? [ self::fill_key( $post_id, self::language_id( $lang ) ) ] : [] ) ] as $key ) {
			if ( false !== get_transient( $key ) ) {
				\PerfLocale\Resync\UnitTranslator::settle(
					[
						'key'    => $key,
						'chunks' => 1,
					],
					'filled'
				);
			}
		}
	}

	/**
	 * A language's id by its slug; 0 for none.
	 *
	 * @param string $lang Slug.
	 * @return int
	 */
	private static function language_id( string $lang ): int {
		return \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->find_by_slug( $lang ), 'id' ) );
	}

	/**
	 * queue()'s job: joined, or new.
	 *
	 * @param string $trigger The trigger.
	 * @param bool   $seeded  Set when a new job holds this request's answers.
	 * @return string Job id, or ''.
	 */
	private function dispatch( string $trigger, bool &$seeded ): string {
		$repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$lang = $repo instanceof \PerfLocale\Database\Repository\LanguageRepository ? $repo->find_by_slug( $this->target_lang ) : null;

		if ( null === $lang || ! is_numeric( $lang->id ?? null ) ) {
			return '';
		}

		$args = [
			'source_ids'      => [ $this->post_id ],
			'target_lang_ids' => [ (int) $lang->id ],
			'include_meta'    => $this->include_meta,
			'trigger'         => $trigger,
			'handoff'         => true,
		];

		if ( 0 !== $this->latency ) {
			$args['latency'] = max( -3600, min( 3600, $this->latency ) );
		}

		// The job's capability for these args first: without it the caller answers in the request, never joins a job.
		if ( ! current_user_can( ( new \PerfLocale\Background\Jobs\BulkTranslateJob() )->required_capability_for( $args ) ) ) {
			return '';
		}

		if ( $this->exists ) {
			$overwrite = self::overwrite_args( $this->post_id, (int) $lang->id, $this->translation );

			if ( null === $overwrite ) {
				return '';
			}

			// Only while the translation stays as this request checked it (BulkTranslateJob::may_overwrite()).
			$args['overwrite'] = $overwrite + ( $this->include_edited ? [ 'include_edited' => true ] : [] );
		}

		$twin = self::in_flight( $args );

		if ( '' !== $twin ) {
			return $twin;
		}

		$seed   = $this->seed();
		$queued = \PerfLocale\Background\Dispatcher::enqueue( new \PerfLocale\Background\Jobs\BulkTranslateJob(), $args, $seed );

		// Refused for now: the job that held the lock may be this pair's; else once more, unless a row may exist.
		if ( ! empty( $queued['retry'] ) || ! empty( $queued['busy'] ) || ! empty( $queued['unconfirmed'] ) ) {
			$twin = self::in_flight( $args );

			if ( '' !== $twin ) {
				return $twin;
			}

			if ( ! empty( $queued['retry'] ) ) {
				$queued = \PerfLocale\Background\Dispatcher::enqueue( new \PerfLocale\Background\Jobs\BulkTranslateJob(), $args, $seed );
			}

			if ( ! empty( $queued['retry'] ) || ! empty( $queued['busy'] ) || ! empty( $queued['unconfirmed'] ) ) {
				$this->refusal = $queued['error'];
			}
		}

		$seeded = isset( $seed['pieces'] ) && empty( $queued['duplicate'] );

		return is_string( $queued['job_id'] ?? null ) ? $queued['job_id'] : '';
	}

	/**
	 * A new job's first checkpoint: the answers paid for in this request and the provider's wait (not_before), for its
	 * result column, never its args; [] for none. Dispatcher writes it with the row, so no worker claims it unseeded.
	 *
	 * @return array<string, mixed>
	 */
	private function seed(): array {
		$answers = $this->answers;
		$wait    = 'wait' === $this->reason ? max( 1, $this->wait ) : 0;
		$n       = null === $answers ? 0 : $answers->count();

		if ( 0 === $wait && 0 === $n ) {
			return [];
		}

		// BulkTranslateJob's checkpoint before its first pair.
		$point = [
			'created'            => 0,
			'skipped'            => 0,
			'skipped_permission' => 0,
			'failed'             => 0,
			'first_error'        => '',
			'kept'               => 0,
			'first_warning'      => '',
			'cursor'             => 0,
			'processed'          => 0,
		];

		if ( $wait > 0 ) {
			$point[ \PerfLocale\Background\JobState::RESUME_KEY ] = [
				'open'       => false,
				'not_before' => time() + $wait,
			];
		}

		$data = null === $answers || 0 === $n ? '' : $answers->pack();
		$with = $point + [
			'pieces'                                      => [
				'post' => $this->post_id,
				'lang' => $this->target_lang,
				'data' => $data,
				'n'    => $n,
			],
			\PerfLocale\Background\JobResume::PARTIAL_KEY => $n,
		];
		$json = wp_json_encode( $with );

		// As BulkTranslateJob::with_pieces(): room for the resume state, else the wait alone.
		if ( '' === $data || ! is_string( $json ) || strlen( $json ) + 2048 > \PerfLocale\Background\JobState::MAX_RESULT_BYTES ) {
			return 0 === $wait ? [] : $point;
		}

		return $with;
	}

	/**
	 * Whether any user's queued or running job translates exactly this pair into a new translation (no overwrite), its
	 * worker alive: a Create then pays nothing. A yes or no only, so no job, owner or content is disclosed.
	 *
	 * @param int $post_id Source post.
	 * @param int $lang_id Target language id.
	 * @return bool|null Null when the jobs could not be read (the caller must not go on as if there were none).
	 */
	public static function pair_in_flight( int $post_id, int $lang_id ): ?bool {
		global $wpdb;

		// The prefix in_flight() matches: one source, one language.
		$pair   = [
			'source_ids'      => [ $post_id ],
			'target_lang_ids' => [ $lang_id ],
		];
		$prefix = substr( (string) wp_json_encode( $pair ), 0, -1 ) . ',';

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- In-flight rows of one type (type_status key); never cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT uuid, args FROM %i WHERE type = 'bulk_translate' AND status IN ('queued', 'running') AND blog_id = %d AND args LIKE %s ORDER BY id ASC LIMIT 20",
				\PerfLocale\Database\Schema::table( 'jobs' ),
				get_current_blog_id(),
				$wpdb->esc_like( $prefix ) . '%'
			),
			ARRAY_A
		);

		// get_results() answers an empty list for a failed query too: its error tells them apart.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		foreach ( $rows as $row ) {
			$stored = is_string( $row['args'] ?? null ) ? json_decode( $row['args'], true ) : null;

			if ( ! is_array( $stored ) || ! is_string( $row['uuid'] ?? null ) || isset( $stored['overwrite'] ) ) {
				continue;
			}

			// A copied database: another site's job answers nothing here. Unread counts as this site's (no second payment).
			if ( false === \PerfLocale\Background\JobSite::is_here( $stored ) ) {
				continue;
			}

			// As in_flight(): a job whose worker died is failed (or requeued), not counted.
			if ( ! \PerfLocale\Background\JobState::fail_if_worker_gone( $row['uuid'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The job args that let it overwrite one translation: the pair, the translation and its state now (modified time and
	 * a hash of its texts); null when the current user may not edit it or use machine translation.
	 *
	 * @param int $post_id     Source post.
	 * @param int $lang_id     Target language id.
	 * @param int $translation Translation post.
	 * @return array{post: int, lang: int, translation: int, modified: string, sum: string}|null
	 */
	public static function overwrite_args( int $post_id, int $lang_id, int $translation ): ?array {
		if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $translation ) || ! current_user_can( 'perflocale_use_mt' ) ) {
			return null;
		}

		$state = self::state( $translation );

		if ( null === $state ) {
			return null;
		}

		return [
			'post'        => $post_id,
			'lang'        => $lang_id,
			'translation' => $translation,
		] + $state;
	}

	/**
	 * A translation's state as overwrite_args() records it, read fresh; null when it is gone.
	 *
	 * @param int $translation Translation post.
	 * @return array{modified: string, sum: string}|null
	 */
	public static function state( int $translation ): ?array {
		clean_post_cache( $translation );
		$post = get_post( $translation );

		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		return [
			'modified' => (string) $post->post_modified_gmt,
			'sum'      => hash( 'sha256', (string) wp_json_encode( [ $post->post_title, $post->post_content, $post->post_excerpt ] ) ),
		];
	}

	/**
	 * The current user's in-flight bulk translation job of this one pair, with the same overwrite (or none) as $args and
	 * with meta when $args asks for it, whose worker is not gone: its id, or ''. Two paths (+ Create, either REST route)
	 * queue different args for the same pair.
	 *
	 * @param array<string, mixed> $args The job args queue() builds.
	 * @return string
	 */
	private static function in_flight( array $args ): string {
		global $wpdb;

		$prefix = substr( (string) wp_json_encode( array_slice( $args, 0, 2 ) ), 0, -1 ) . ',';

		if ( ! $wpdb instanceof \wpdb ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- In-flight rows of one type (type_status key); never cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT uuid, args FROM %i WHERE type = 'bulk_translate' AND status IN ('queued', 'running') AND blog_id = %d AND created_by = %d AND args LIKE %s ORDER BY id ASC LIMIT 20",
				\PerfLocale\Database\Schema::table( 'jobs' ),
				get_current_blog_id(),
				get_current_user_id(),
				$wpdb->esc_like( $prefix ) . '%'
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$stored = is_string( $row['args'] ?? null ) ? json_decode( $row['args'], true ) : null;

			if ( ! is_array( $stored ) || ! is_string( $row['uuid'] ?? null ) || ( $stored['overwrite'] ?? null ) !== ( $args['overwrite'] ?? null ) || ( ! empty( $args['include_meta'] ) && empty( $stored['include_meta'] ) ) ) {
				continue;
			}

			// As pair_in_flight().
			if ( false === \PerfLocale\Background\JobSite::is_here( $stored ) ) {
				continue;
			}

			// As Dispatcher::enqueue() does: a twin whose worker died is failed, not joined.
			if ( ! \PerfLocale\Background\JobState::fail_if_worker_gone( $row['uuid'] ) ) {
				return $row['uuid'];
			}
		}

		return '';
	}
}
