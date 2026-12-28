<?php
/**
 * Starting points recorded when Content ReSync is turned on.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\Jobs\ContentResyncJob;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A settings save that turns ReSync on queues the record-only run of "Also record translations that are up to date"
 * for every type and language, as the person who saved: only queued (a background job), never run in the request,
 * and a failure never fails the save. Loaded only by that save.
 *
 * @since 1.0.8.1
 */
final class StartPoints {

	/** The run was queued (or joined an identical one). */
	public const QUEUED = 'queued';

	/** The run could not be queued (rights, tables, queue). */
	public const FAILED = 'failed';

	/** The owed run's button pressed again (another tab, a double submit): another press already took the marker. */
	public const ALREADY = 'already';

	/** The `perflocale/resync/record_on_enable` filter said no: the site records by hand. */
	public const SKIPPED = 'skipped';

	/**
	 * Not autoloaded: the time a run could not be queued or failed, or `{at, left, unproven}` when a run ended with pairs
	 * left (busy, failed, refused) or unproven (their source's text changed unseen); a queued run or one that took every pair deletes it.
	 */
	public const FAILED_OPTION = 'perflocale_resync_start_failed';

	/**
	 * Autoloaded: the starting points an update owes a site that had ReSync on before they were recorded. 1: not queued;
	 * WAIT . time: left to the site's own hourly request; RUN . job id: queued or running; OPEN: ended without every pair; UNPROVEN: ended with pairs it could not prove. A run that took every pair deletes it.
	 */
	public const DUE_OPTION = 'perflocale_resync_start_due';

	/** DUE_OPTION while the run is on its way: this and its job id. For a run of nobody it is also its permission ({@see self::granted()}). */
	public const RUN = 'run:';

	/** DUE_OPTION of a site that another site's request updated (the network pass), and when: {@see self::hourly()} queues its run. */
	public const WAIT = 'wait:';

	/** DUE_OPTION after a run that did not finish or left pairs. */
	private const OPEN = 'open';

	/** DUE_OPTION after a run that took every pair but some it could not prove. */
	private const UNPROVEN = 'unproven';

	/** The trigger of the run an update queues itself, never of the button's: that run asks for rights also after its user is erased. */
	public const TRIGGER = 'resync_update';

	/** The admin-post action of the owed run's button. */
	public const CATCH_UP = 'perflocale_resync_start_catch_up';

	/**
	 * The last save's answer, '' when it did not turn ReSync on or there was nothing to record.
	 *
	 * @var string
	 */
	private static string $last = '';

	/**
	 * After a settings write that stored `resync_enabled` on: queue the run when ReSync was off before and is on now.
	 *
	 * @param array<mixed> $before The row before the write.
	 * @return void
	 */
	public static function after_switch_on( array $before ): void {
		self::$last = '';

		// The filter may have kept ReSync on before, or keep it off now: only a real off-to-on queues.
		if ( ResyncSwitch::decide( $before ) ) {
			return;
		}

		ResyncSwitch::reset();

		if ( ! ResyncSwitch::on() ) {
			return;
		}

		self::start();
	}

	/**
	 * The update's own step, after it set DUE_OPTION: queue the run as nobody's. An update has no person, and whoever opened
	 * wp-admin lends it no rights: the run reads both texts, records state rows and repairs a half-finished ReSync write ({@see self::granted()}).
	 *
	 * @return void
	 */
	public static function after_update(): void {
		$user = get_current_user_id();
		wp_set_current_user( 0 );

		try {
			self::start_owed();
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * The hourly watchdog of a site whose run is not queued yet: the network pass left it, as only the site's own request
	 * knows its post types and filters, or a queue failed.
	 *
	 * @return void
	 */
	public static function hourly(): void {
		if ( is_multisite() && ms_is_switched() ) {
			return;
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::DUE_OPTION, 'options' );
		$due = Scalar::str( get_option( self::DUE_OPTION, '' ) );

		if ( '1' !== $due && ! str_starts_with( $due, self::WAIT ) ) {
			return;
		}

		// A recording is on its way (ReSync was turned on since): its end settles the mark, or a later hour does.
		if ( '' !== Scalar::str( get_option( StartNet::RUNNING_OPTION, '' ) ) && ! self::run_lost() ) {
			return;
		}

		// As the update sets it: a worker that starts at once waits for the run's name ({@see self::granted()}).
		update_option( self::DUE_OPTION, 1, true );
		self::after_update();
	}

	/**
	 * The button: queue the run the update owes as this manager, with a manager's rights.
	 *
	 * @return void
	 */
	public static function catch_up(): void {
		self::$last = '';

		if ( current_user_can( 'perflocale_manage_translations' ) ) {
			self::start_owed();
		}
	}

	/**
	 * Queue the owed run. The marker names it; it goes when ReSync is off (a later switch-on queues its own), the site records
	 * by hand, or nothing is in scope; a failed queue keeps it.
	 *
	 * @return void
	 */
	private static function start_owed(): void {
		self::$last = '';

		if ( ResyncSwitch::on() ) {
			self::start( true );
		}

		if ( ! in_array( self::$last, [ self::FAILED, self::QUEUED ], true ) ) {
			delete_option( self::DUE_OPTION );
		}
	}

	/**
	 * Whether this job is the run an update queued as nobody's, still on its way: its only permission. Any end replaces the
	 * marker; a person's Retry makes the job theirs (nobody's again once they are erased), and one without a user is refused.
	 *
	 * @param string $job_id The running job.
	 * @return bool
	 * @throws \RuntimeException When the marker or the job cannot be read, or the marker is not written yet: the worker tries again.
	 */
	public static function granted( string $job_id ): bool {
		global $wpdb;

		if ( '' === $job_id || ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The stored row: the queueing request may be a moment ahead.
		$due = $wpdb->get_var( (string) $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::DUE_OPTION ) );

		if ( '1' === $due || ( null === $due && '' !== $wpdb->last_error ) ) {
			throw new \RuntimeException( 'The marker of the starting points run could not be read yet.' );
		}

		if ( self::RUN . $job_id !== $due ) {
			return false;
		}

		// A person's run whose account is gone also works as user 0: it is not nobody's.
		$job = \PerfLocale\Background\JobState::get( $job_id );

		if ( null === $job ) {
			throw new \RuntimeException( 'The job of the starting points run could not be read.' );
		}

		return 0 === ( $job['created_by'] ?? null );
	}

	/**
	 * The button's answer after its checks: catch_up() while the run is still owed, read past the options cache (another
	 * tab may have taken it), else ALREADY with nothing queued.
	 *
	 * @internal
	 * @return string
	 */
	public static function press(): string {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::DUE_OPTION, 'options' );

		$due = Scalar::str( get_option( self::DUE_OPTION, '' ) );

		if ( '' === $due || ( str_starts_with( $due, self::RUN ) && ! self::run_lost( substr( $due, strlen( self::RUN ) ) ) ) ) {
			self::$last = '';

			return self::ALREADY;
		}

		self::catch_up();

		return '' === self::$last ? 'none' : self::$last;
	}

	/**
	 * The notice for a manager: the update's run could not start, did not finish (both with the button), or could not prove
	 * some pairs (once; Site Health keeps it). Nothing while it is on its way.
	 *
	 * @return void
	 */
	public static function due_notice(): void {
		// While ReSync is off nothing is owed: turning it on queues its own run.
		if ( ! current_user_can( 'perflocale_manage_translations' ) || ! ResyncSwitch::on() ) {
			return;
		}

		$due = Scalar::str( get_option( self::DUE_OPTION, '' ) );

		if ( self::UNPROVEN === $due ) {
			$kept = get_option( self::FAILED_OPTION, false );
			$open = is_array( $kept ) ? Scalar::int( $kept['unproven'] ?? 0 ) : 0;
			delete_option( self::DUE_OPTION );

			if ( $open > 0 ) {
				echo '<div class="notice notice-warning is-dismissible"><p><strong>PerfLocale</strong>: ' . esc_html( self::unproven_text( $open ) ) . '</p></div>';
			}

			return;
		}

		if ( '' === $due || ( str_starts_with( $due, self::RUN ) && ! self::run_lost( substr( $due, strlen( self::RUN ) ) ) ) ) {
			return;
		}

		// Left to the hourly request: a day without one is a run that could not start.
		$wait = str_starts_with( $due, self::WAIT );

		if ( $wait && Scalar::int( substr( $due, strlen( self::WAIT ) ) ) > time() - DAY_IN_SECONDS ) {
			return;
		}

		$text = $wait || '1' === $due
			? __( 'After the update, recording a starting point for each up-to-date translation in the background could not start. Until it runs, later changes to their originals cannot be resynced.', 'perflocale' )
			: __( 'After the update, recording a starting point for each up-to-date translation did not finish. Until it does, later changes to the originals of the rest cannot be resynced.', 'perflocale' );

		echo '<div class="notice notice-warning"><p><strong>PerfLocale</strong>: ' . esc_html( $text ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::CATCH_UP ) . '" />';
		\PerfLocale\Admin\PostGate::field( 'resync_start_catch_up' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Record starting points', 'perflocale' ) . '</button></p></form></div>';
	}

	/**
	 * The answer of the owed run's button, after its redirect (an approved switch-on text).
	 *
	 * @return void
	 */
	public static function result_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A display flag only; nothing is acted upon.
		$answer = isset( $_GET['perflocale-resync-start'] ) && is_string( $_GET['perflocale-resync-start'] ) ? sanitize_key( wp_unslash( $_GET['perflocale-resync-start'] ) ) : '';
		$text   = in_array( $answer, [ self::QUEUED, self::FAILED, self::SKIPPED, self::ALREADY ], true ) ? self::text( $answer ) : '';

		if ( '' !== $text ) {
			echo '<div class="notice ' . ( in_array( $answer, [ self::QUEUED, self::ALREADY ], true ) ? 'notice-info' : 'notice-warning' ) . ' is-dismissible"><p><strong>PerfLocale</strong>: ' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Queue the run unless the site records by hand; a failure is kept for Site Health.
	 *
	 * @param bool $owed Whether it is the run an update owes.
	 * @return void
	 */
	private static function start( bool $owed = false ): void {
		/**
		 * Filters whether turning Content ReSync on, or an update of a site that had it on before starting points were
		 * recorded, records in a background job the translations that are up to date as starting points. False leaves it
		 * to "Also record translations that are up to date" (Translations > Update translations), for a large site that
		 * runs it at a quiet time.
		 *
		 * @hook perflocale/resync/record_on_enable
		 * @since 1.0.8.1
		 *
		 * @param bool $record Whether to queue the run. Default true; only false turns it off.
		 */
		if ( false === apply_filters( 'perflocale/resync/record_on_enable', true ) ) {
			self::$last = self::SKIPPED;

			return;
		}

		try {
			self::$last = self::queue( $owed );
		} catch ( \Throwable $e ) {
			self::$last = self::FAILED;
		}

		// Kept until a run is queued or finishes, so Site Health names a loss the notice of this request may not reach.
		if ( self::FAILED === self::$last ) {
			update_option( self::FAILED_OPTION, time(), false );
		} elseif ( self::QUEUED === self::$last && false !== get_option( self::FAILED_OPTION, false ) ) {
			delete_option( self::FAILED_OPTION );
		}
	}

	/**
	 * The last save's answer ({@see QUEUED}, {@see FAILED}, {@see SKIPPED} or '').
	 *
	 * @return string
	 */
	public static function last(): string {
		return self::$last;
	}

	/**
	 * The line a screen shows for an answer; '' for none.
	 *
	 * @param string $answer {@see last()}.
	 * @return string
	 */
	public static function text( string $answer ): string {
		if ( self::QUEUED === $answer ) {
			return __( 'Content ReSync is on. Translations that are up to date are now recorded in the background, so later changes to their sources can be resynced. Translations marked Outdated are left for you to update.', 'perflocale' );
		}

		if ( self::FAILED === $answer ) {
			return __( 'Content ReSync is on, but recording the translations that are up to date did not start. Run Translations > Update translations with "Also record translations that are up to date".', 'perflocale' );
		}

		if ( self::ALREADY === $answer ) {
			return __( 'The starting points were already queued for recording. Nothing more to do.', 'perflocale' );
		}

		if ( self::SKIPPED === $answer ) {
			return __( 'Content ReSync is on. This site records the translations that are up to date by hand: run Translations > Update translations with "Also record translations that are up to date".', 'perflocale' );
		}

		return '';
	}

	/**
	 * After a record-only run (not a dry run) that is the starting-points run or covers its scope: the loss goes only on
	 * proof that no pair is left (no stop, no error, nothing left); else it stays. The own run's end clears the net's marker.
	 * Unproven pairs are named, not left: a rerun cannot record them. A narrow run by hand changes nothing.
	 *
	 * @param array<string, mixed> $result The run's result.
	 * @param bool                 $failed Whether the run failed.
	 * @param string               $job_id The run's job id ('' inline).
	 * @param array<string, mixed> $args   The run's normalised arguments.
	 * @return void
	 */
	public static function after_run( array $result, bool $failed, string $job_id = '', array $args = [] ): void {
		$own = '' !== $job_id && get_option( StartNet::RUNNING_OPTION, '' ) === $job_id;

		if ( ! $own && ! self::covers( $args ) ) {
			return;
		}

		$owed = '' !== $job_id && self::RUN . $job_id === get_option( self::DUE_OPTION, '' );

		// ReSync turned off during the run: no loss to report; a later switch-on queues its own run.
		if ( $failed && ! ResyncSwitch::on() ) {
			if ( $owed ) {
				delete_option( self::DUE_OPTION );
			}

			return;
		}

		$left = Scalar::int( $result['not_processed'] ?? 0 ) + Scalar::int( $result['skipped_permission'] ?? 0 );
		$open = Scalar::int( $result['unproven'] ?? 0 );
		$next = Scalar::str( $result['continued'] ?? '' );
		$done = ! $failed && '' === Scalar::str( $result['stopped'] ?? '' ) && '' === Scalar::str( $result['first_error'] ?? '' ) && '' === $next;

		// The net follows its own run: handed on to the job that continues it, else gone at its end (a failed() run keeps
		// it, as Retry queues the same job again); any loss stays in FAILED_OPTION.
		if ( $own && ! $failed ) {
			if ( '' !== $next ) {
				update_option( StartNet::RUNNING_OPTION, $next, true );
			} else {
				delete_option( StartNet::RUNNING_OPTION );
			}
		}

		if ( $done && 0 === $left && 0 === $open ) {
			// Also a run by hand over the whole scope: nothing is owed any more.
			if ( false !== get_option( self::DUE_OPTION, false ) ) {
				delete_option( self::DUE_OPTION );
			}

			if ( false !== get_option( self::FAILED_OPTION, false ) ) {
				delete_option( self::FAILED_OPTION );
			}

			if ( '' !== Scalar::str( get_option( StartNet::RUNNING_OPTION, '' ) ) ) {
				delete_option( StartNet::RUNNING_OPTION );
			}

			return;
		}

		if ( $owed ) {
			update_option( self::DUE_OPTION, $done && 0 === $left ? self::UNPROVEN : self::OPEN, true );
		}

		// left -1: the run did not finish (failed, stopped, or handed on), so the count is unknown.
		update_option(
			self::FAILED_OPTION,
			[
				'at'       => time(),
				'left'     => $done ? $left : -1,
				'unproven' => $open,
			],
			false
		);
	}

	/**
	 * Whether the net's marker names a run that ended without clearing it (canceled, failed for good, killed and failed
	 * by the watchdog, its row gone), or the job named here did. A failed read claims nothing.
	 *
	 * @param string $job Job id; '' for the net's marker.
	 * @return bool
	 */
	public static function run_lost( string $job = '' ): bool {
		global $wpdb;

		$job = '' !== $job ? $job : Scalar::str( get_option( StartNet::RUNNING_OPTION, '' ) );

		if ( '' === $job ) {
			return false;
		}

		$state = \PerfLocale\Background\JobState::get( $job );

		if ( null === $state ) {
			return $wpdb instanceof \wpdb && '' === $wpdb->last_error;
		}

		return ! in_array( $state['status'] ?? '', StartNet::ACTIVE, true );
	}

	/**
	 * Whether a record-only run's arguments cover every active target language and every type in scope.
	 *
	 * @param array<string, mixed> $args Normalised arguments.
	 * @return bool
	 */
	private static function covers( array $args ): bool {
		$scope = self::scope();
		$query = is_array( $args['query'] ?? null ) ? $args['query'] : [];

		$langs = array_map( static fn ( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, (array) ( $args['language_ids'] ?? [] ) );
		$types = array_map( static fn ( mixed $t ): string => is_string( $t ) ? $t : '', (array) ( $query['post_types'] ?? [] ) );

		return null !== $scope && [] === array_diff( $scope[0], $langs ) && [] === array_diff( $scope[1], $types );
	}

	/**
	 * The starting points' scope: active target language ids and the types in scope; null when either is empty.
	 *
	 * @return array{0: list<int>, 1: list<string>}|null
	 */
	private static function scope(): ?array {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = Scalar::int( Scalar::prop( $plugin->lang_repo()->get_default(), 'id' ) );
		$langs   = [];

		foreach ( $plugin->lang_repo()->get_active() as $language ) {
			$id = Scalar::int( Scalar::prop( $language, 'id' ) );

			if ( $id > 0 && $id !== $default ) {
				$langs[] = $id;
			}
		}

		$types = \PerfLocale\Admin\ResyncLinks::scope_types();

		return [] === $langs || [] === $types ? null : [ $langs, $types ];
	}

	/**
	 * Up-to-date translations a run could not record, why, and the way out.
	 *
	 * @param int $count How many.
	 * @return string
	 */
	public static function unproven_text( int $count ): string {
		return sprintf(
			/* translators: %d: number of translations. "Resync from source" and "Track changes from now" are button names. */
			_n( '%d up-to-date translation has no starting point, because its original changed outside WordPress, for example when the site was moved. To set one, check that the translation is up to date, choose Resync from source, then Track changes from now.', '%d up-to-date translations have no starting point, because their originals changed outside WordPress, for example when the site was moved. To set one, check that the translation is up to date, choose Resync from source, then Track changes from now.', $count, 'perflocale' ),
			$count
		);
	}

	/**
	 * The Site Health result while ReSync is on and FAILED_OPTION is set or run_lost() holds (SiteHealth registers it only then).
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health(): array {
		$value = get_option( self::FAILED_OPTION, false );
		$left  = is_array( $value ) ? Scalar::int( $value['left'] ?? 0 ) : ( false === $value ? -1 : 0 );
		$open  = is_array( $value ) ? Scalar::int( $value['unproven'] ?? 0 ) : 0;
		$at    = Scalar::int( is_array( $value ) ? ( $value['at'] ?? 0 ) : $value );
		$when  = $at > 0 ? (string) wp_date( Scalar::str( get_option( 'date_format' ) ) . ' ' . Scalar::str( get_option( 'time_format' ) ), $at ) : __( 'unknown time', 'perflocale' );

		return [
			'label'       => __( 'Content ReSync could not record the translations that are up to date', 'perflocale' ),
			'status'      => 'recommended',
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => ( $open > 0 ? '<p>' . esc_html( self::unproven_text( $open ) ) . '</p>' : '' ) . ( $open > 0 && 0 === $left ? '' : '<p>' . esc_html(
				-1 === $left ? __( 'Content ReSync did not finish recording the translations that are up to date. Until it does, later changes to their sources cannot be resynced.', 'perflocale' ) : ( $left > 0 ? sprintf(
					/* translators: 1: number of translations, 2: date and time the recording ended. */
					_n( '%1$d up-to-date translation was not recorded when Content ReSync recorded its starting points (%2$s). Until it is, later changes to its source cannot be resynced.', '%1$d up-to-date translations were not recorded when Content ReSync recorded its starting points (%2$s). Until they are, later changes to their sources cannot be resynced.', $left, 'perflocale' ),
					$left,
					$when
				) : sprintf(
					/* translators: %s: date and time Content ReSync was turned on. */
					__( 'Content ReSync was turned on (%s), but the background job that records up-to-date translations did not start. Until it runs, later changes to their sources cannot be resynced.', 'perflocale' ),
					$when
				) )
			) . '</p>' ),
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-translations&perflocale_update=open' ) ) . '">' . esc_html__( 'Run Update translations with "Also record translations that are up to date"', 'perflocale' ) . '</a></p>',
			'test'        => 'perflocale_resync_start_points',
		];
	}

	/**
	 * Queue the record-only run over every type and active language in scope: always a background job (enqueue, never
	 * the inline run dispatch() may choose).
	 *
	 * @param bool $owed Whether it is the run an update owes: nobody's when no one is signed in.
	 * @return string
	 */
	private static function queue( bool $owed ): string {
		$nobody = $owed && 0 === get_current_user_id();

		// Each slice of a person's run checks this right: a saver without it gets a failed queue, not a failed run.
		if ( ! $nobody && ! current_user_can( 'perflocale_manage_translations' ) ) {
			return self::FAILED;
		}

		// No default language: a failed read, which answers no languages at all, never "nothing in scope".
		if ( null === \PerfLocale\Plugin::get_instance()->lang_repo()->get_default() ) {
			return self::FAILED;
		}

		$scope = self::scope();

		if ( null === $scope ) {
			return '';
		}

		[ $langs, $types ] = $scope;

		if ( ! Store::available() ) {
			return self::FAILED;
		}

		$args = ContentResyncJob::normalize_args(
			[
				'mode'         => ContentResyncJob::MODE_QUERY,
				'language_ids' => $langs,
				'query'        => [
					'post_types'     => $types,
					'outdated'       => false,
					'missing'        => false,
					'record_in_sync' => true,
				],
				'fill'         => '',
				'machine'      => false,
				'trigger'      => $nobody ? self::TRIGGER : 'resync_bulk',
			]
		);

		$r = Dispatcher::enqueue( new ContentResyncJob(), $args, unattended: $nobody );

		if ( ! in_array( $r['mode'], [ 'async', 'sync' ], true ) || isset( $r['error'] ) ) {
			return self::FAILED;
		}

		// While it runs, a source save records its own pairs first (StartNet); a joined twin is that run.
		if ( '' !== $r['job_id'] ) {
			update_option( StartNet::RUNNING_OPTION, $r['job_id'], true );

			if ( $owed ) {
				update_option( self::DUE_OPTION, self::RUN . $r['job_id'], true );
			}
		}

		return self::QUEUED;
	}
}
