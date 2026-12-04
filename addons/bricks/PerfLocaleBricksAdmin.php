<?php
/**
 * PerfLocale Bricks addon: work outside a page view (the one-time background removal of copied display conditions, its
 * Site Health report, the language of a form submission on admin-ajax).
 *
 * Loaded only when one of these runs: the upgrade, the background event, the daily jobs GC, Site Health, admin-ajax.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translations of Bricks templates made before 1.0.8.1 hold a copy of their source's conditions, so without PerfLocale
 * every language's template matches. This clears the copy where it is provably one: see run().
 */
final class PerfLocaleBricksAdmin {

	/**
	 * Run state (autoloaded): `next:<last template id>` while queued or running, `failed:<last template id>` when the
	 * scheduler refused the event, `done:<unix time>` when finished.
	 */
	public const STATE_OPTION = 'perflocale_bricks_conditions_cleanup';

	/**
	 * Background event of the run (args: blog id), one page per event, chained until done.
	 */
	public const HOOK = 'perflocale_bricks_conditions_cleanup';

	/**
	 * Lock that keeps two events of the run from reading the same page at once.
	 */
	private const LOCK = 'bricks_conditions_cleanup';

	/**
	 * What the run cleared (not autoloaded): list of [ template id, source id, title, unix time, removed conditions ],
	 * newest last. The removed conditions stay recoverable after the source changes (null when over LOG_VALUE_MAX).
	 */
	public const LOG_OPTION = 'perflocale_bricks_conditions_cleared';

	/**
	 * Templates read per admin page view.
	 */
	private const PAGE = 50;

	/**
	 * Entries the log keeps.
	 */
	private const LOG_CAP = 200;

	/**
	 * Largest removed-conditions value (serialized bytes) one log entry keeps.
	 */
	private const LOG_VALUE_MAX = 4096;

	/**
	 * `perflocale/updated`: an update from before 1.0.8.1 queues the run once. A refused queue throws, so the upgrade
	 * notice shows it and UpgradeRunner retries; Site Health shows it too.
	 *
	 * @param mixed $old_version Previous plugin version.
	 * @return void
	 * @throws \RuntimeException With UpgradeRunner::OWN_ERROR when the scheduler refused the event.
	 */
	public function upgraded( $old_version ): void {
		if ( ! is_string( $old_version ) || version_compare( $old_version, '1.0.8.1', '>=' ) || $this->queue() ) {
			return;
		}

		throw new \RuntimeException( __( 'The background removal of copied Bricks display conditions could not be queued.', 'perflocale' ), \PerfLocale\Database\UpgradeRunner::OWN_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An int constant; the notice escapes the message.
	}

	/**
	 * The upgrade from before 1.0.8.1 (UpgradeRunner task `bricks_owed`, whatever loaded on that request): on a site with
	 * Bricks templates, store `next:0` unless a state is stored, so the daily jobs GC queues the run once the add-on loads.
	 * True only on proof: no template, or a well-formed state stored. A failed or cancelled read, a write that did not land
	 * or a malformed stored state (kept as it is) is false, so the task retries. A rerun writes nothing (INSERT IGNORE).
	 *
	 * @return bool
	 */
	public static function owe(): bool {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$type = defined( 'BRICKS_DB_TEMPLATE_SLUG' ) && is_string( BRICKS_DB_TEMPLATE_SLUG ) ? BRICKS_DB_TEMPLATE_SLUG : 'bricks_template';
		// This statement's own rows: a failed or cancelled read is null, never "no template".
		$rows = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s LIMIT 1', $wpdb->posts, $type ) );

		if ( null === $rows ) {
			return false;
		}

		if ( [] === $rows ) {
			return true;
		}

		$read = \PerfLocale\Database\OptionRead::of( self::STATE_OPTION );

		// Past the option cache: a cached "absent" never leads to an overwrite.
		if ( ! $read->failed && null === $read->bytes ) {
			$sql = $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::STATE_OPTION, 'next:0', function_exists( 'wp_determine_option_autoload_value' ) ? 'on' : 'yes' );

			// A refused prepare writes nothing; the read below then finds no state and the task retries.
			if ( is_string( $sql ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Insert-only, prepared above: a stored state is never replaced; caches cleared below.
				$wpdb->query( $sql );
			}
			wp_cache_delete( self::STATE_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			\PerfLocale\Database\NotOptions::unlist( [ self::STATE_OPTION ] );
			$read = \PerfLocale\Database\OptionRead::of( self::STATE_OPTION );
		}

		return ! $read->failed && is_string( $read->bytes ) && 1 === preg_match( '/^(?:(?:next|failed):\d+|done:\d+)$/', $read->bytes );
	}

	/**
	 * Queue the run's next event for this blog unless it is done or one is pending; a refusal is recorded (`failed:`).
	 *
	 * @return bool Whether the run is done or an event is pending.
	 */
	public function queue(): bool {
		$state = get_option( self::STATE_OPTION, '' );
		$state = is_string( $state ) ? $state : '';

		if ( str_starts_with( $state, 'done:' ) ) {
			return true;
		}

		$args = [ get_current_blog_id() ];

		if ( \PerfLocale\Background\BackgroundEvents::is_scheduled( self::HOOK, $args ) || \PerfLocale\Background\BackgroundEvents::enqueue( self::HOOK, $args ) ) {
			if ( str_starts_with( $state, 'failed:' ) || '' === $state ) {
				update_option( self::STATE_OPTION, 'next:' . self::cursor( $state ), true );
			}

			return true;
		}

		update_option( self::STATE_OPTION, 'failed:' . self::cursor( $state ), true );

		return false;
	}

	/**
	 * The daily jobs GC: a run that is not done and has no pending event (deactivated meanwhile, a refused queue) is
	 * queued again.
	 *
	 * @return void
	 */
	public function requeue(): void {
		$state = get_option( self::STATE_OPTION, '' );

		if ( is_string( $state ) && ( str_starts_with( $state, 'next:' ) || str_starts_with( $state, 'failed:' ) ) ) {
			$this->queue();
		}
	}

	/**
	 * The background event: one page under the lock, then the next event while pages are left.
	 *
	 * @param mixed $blog_id Blog id (the event arg).
	 * @return void
	 */
	public function on_event( $blog_id = 0 ): void {
		\PerfLocale\Background\JobState::run_recurring_for_blog(
			is_numeric( $blog_id ) ? (int) $blog_id : 0,
			function (): void {
				$outcome = 'busy';

				if ( \PerfLocale\Concurrency\Lock::acquire( self::LOCK, 120 ) ) {
					try {
						$outcome = $this->run_page();
					} finally {
						\PerfLocale\Concurrency\Lock::release( self::LOCK );
					}
				}

				// More: at once. A failed read or another runner: a minute later. No is_scheduled() probe: it counts this running action.
				if ( 'done' !== $outcome && ! \PerfLocale\Background\BackgroundEvents::enqueue( self::HOOK, [ get_current_blog_id() ], 'more' === $outcome ? 0 : MINUTE_IN_SECONDS ) ) {
					$state = get_option( self::STATE_OPTION, '' );
					update_option( self::STATE_OPTION, 'failed:' . self::cursor( is_string( $state ) ? $state : '' ), true );
				}
			}
		);
	}

	/**
	 * The last template id a state names (0: none).
	 *
	 * @param string $state Stored state.
	 * @return int
	 */
	private static function cursor( string $state ): int {
		$parts = explode( ':', $state, 2 );

		return in_array( $parts[0], [ 'next', 'failed' ], true ) && is_numeric( $parts[1] ?? null ) ? (int) $parts[1] : 0;
	}

	/**
	 * One page of the run: for each translated template after the last one read, clear its conditions only with positive
	 * proof: it is a non-default-language member of a PerfLocale post group whose published default-language member is
	 * a Bricks template, each has exactly one settings row, and the two conditions arrays are byte-identical. Anything
	 * else stays. Compare-and-set writes, so a run that repeats or races an edit changes nothing twice.
	 *
	 * @return string 'done', 'more' or 'retry' (a failed read, or no default language yet).
	 */
	public function run_page(): string {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return 'retry';
		}

		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router  = $plugin->get( 'router' );
		$default = $router->get_default_language();
		$lang_id = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		// No default language: nothing is provably a source. A failed read never counts as done.
		if ( $lang_id <= 0 ) {
			return 'retry';
		}

		$state = get_option( self::STATE_OPTION, '' );
		$after = self::cursor( is_string( $state ) ? $state : '' );
		$type  = PerfLocaleBricks::key( 'BRICKS_DB_TEMPLATE_SLUG', 'bricks_template' );
		$links = \PerfLocale\Database\Schema::table( 'translation_links' );
		$group = \PerfLocale\Database\Schema::table( 'translation_groups' );

		// Members not in the default language, each with its group's published default-language Bricks template.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time admin run; fresh reads are the point.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.ID AS id, sp.ID AS source FROM %i AS p'
				. ' INNER JOIN %i AS l ON l.object_id = p.ID INNER JOIN %i AS g ON g.id = l.group_id AND g.type = %s'
				. ' INNER JOIN %i AS sl ON sl.group_id = l.group_id AND sl.language_id = %d'
				. ' INNER JOIN %i AS sp ON sp.ID = sl.object_id AND sp.post_type = %s AND sp.post_status = %s'
				. ' WHERE p.post_type = %s AND l.language_id <> %d AND p.ID > %d ORDER BY p.ID LIMIT %d',
				$wpdb->posts,
				$links,
				$group,
				'post',
				$links,
				$lang_id,
				$wpdb->posts,
				$type,
				'publish',
				$type,
				$lang_id,
				$after,
				self::PAGE
			)
		);

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return 'retry';
		}

		$cleared = [];

		foreach ( $rows as $row ) {
			$id     = is_numeric( $row->id ?? null ) ? (int) $row->id : 0;
			$source = is_numeric( $row->source ?? null ) ? (int) $row->source : 0;

			if ( $id <= 0 ) {
				continue;
			}

			$after = $id;

			$removed = $source > 0 && $source !== $id ? $this->clear_if_copy( $id, $source ) : null;

			if ( null !== $removed ) {
				$cleared[] = self::log_entry( $id, $source, get_the_title( $id ), $removed );
			}
		}

		if ( [] !== $cleared ) {
			$log = get_option( self::LOG_OPTION, [] );
			$log = array_slice( array_merge( is_array( $log ) ? $log : [], $cleared ), -self::LOG_CAP );
			update_option( self::LOG_OPTION, $log, false );

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug log of a one-time data change.
				error_log( 'PerfLocale: cleared copied Bricks display conditions on templates ' . implode( ', ', array_column( $cleared, 0 ) ) );
			}
		}

		$done = count( $rows ) < self::PAGE;
		update_option( self::STATE_OPTION, $done ? 'done:' . time() : 'next:' . $after, true );

		return $done ? 'done' : 'more';
	}

	/**
	 * Clear a member's conditions when they are a byte-identical copy of its source's, by compare-and-set.
	 *
	 * @param int $id     Translated template.
	 * @param int $source Its default-language source.
	 * @return array<mixed>|null The conditions this call removed, or null when it removed none.
	 */
	private function clear_if_copy( int $id, int $source ): ?array {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$key = '_bricks_template_settings';

		// Read the rows themselves (no meta cache, no filter): a second row or a failed read is no proof.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh rows are the proof.
		$own = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $id, $key ) );
		// Kept per read: the next query resets last_error.
		$own_error = self::db_error( $wpdb );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh rows are the proof.
		$src = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $source, $key ) );

		if ( '' !== $own_error || '' !== self::db_error( $wpdb ) || 1 !== count( $own ) || 1 !== count( $src ) || ! is_string( $own[0] ) || ! is_string( $src[0] ) ) {
			return null;
		}

		$settings = self::decode( $own[0] );
		$original = self::decode( $src[0] );

		if ( ! is_array( $settings ) || ! is_array( $original ) || ! isset( $settings['templateConditions'], $original['templateConditions'] ) ) {
			return null;
		}

		$copy = $settings['templateConditions'];

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Byte comparison of two stored arrays.
		if ( ! is_array( $copy ) || [] === $copy || serialize( $copy ) !== serialize( $original['templateConditions'] ) ) {
			return null;
		}

		$before = $settings;
		unset( $settings['templateConditions'] );

		// Only over the row read above (core compares the serialized value): an edit since then keeps it.
		$updated = update_post_meta( $id, $key, wp_slash( $settings ), $before );

		return true === $updated ? $copy : null;
	}

	/**
	 * A cleared-log entry: the removed conditions kept unless over LOG_VALUE_MAX, so one entry stays bounded.
	 *
	 * @param int          $id      Translated template.
	 * @param int          $source  Its source.
	 * @param string       $title   Template title.
	 * @param array<mixed> $removed The removed conditions.
	 * @return array{int, int, string, int, array<mixed>|null}
	 */
	private static function log_entry( int $id, int $source, string $title, array $removed ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Size of the value the option stores.
		return [ $id, $source, $title, time(), strlen( serialize( $removed ) ) <= self::LOG_VALUE_MAX ? $removed : null ];
	}

	/**
	 * The last query's error ('' when it succeeded).
	 *
	 * @phpstan-impure
	 * @param \wpdb $wpdb Database.
	 * @return string
	 */
	private static function db_error( \wpdb $wpdb ): string {
		return $wpdb->last_error;
	}

	/**
	 * A stored settings row as plain arrays and scalars: never builds an object, and refuses one or a nesting past the cap.
	 *
	 * @param string $row Serialized meta value.
	 * @return array<mixed>|null Null when it is anything else.
	 */
	private static function decode( string $row ): ?array {
		if ( ! is_serialized( $row ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- No class is allowed; a damaged row is refused.
		$value = @unserialize( trim( $row ), [ 'allowed_classes' => false ] );

		return is_array( $value ) && self::plain( $value, 0 ) ? $value : null;
	}

	/**
	 * Whether a decoded value holds only arrays and scalars, at most 32 levels deep.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $depth Current level.
	 * @return bool
	 */
	private static function plain( $value, int $depth ): bool {
		if ( is_object( $value ) || $depth > 32 ) {
			return false;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! self::plain( $item, $depth + 1 ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Site Health info: the state of the run and the templates it cleared.
	 *
	 * @param mixed $info Debug information sections.
	 * @return mixed
	 */
	public static function debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		$state  = get_option( self::STATE_OPTION, '' );
		$log    = get_option( self::LOG_OPTION, [] );
		$fields = [
			'state' => [
				'label' => __( 'Copied display conditions', 'perflocale' ),
				'value' => self::state_text( is_string( $state ) ? $state : '' ),
			],
		];

		foreach ( is_array( $log ) ? $log : [] as $i => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry[0], $entry[1] ) ) {
				continue;
			}

			$fields[ 'cleared_' . $i ] = [
				/* translators: %d: template post ID. */
				'label' => sprintf( __( 'Template %d', 'perflocale' ), is_numeric( $entry[0] ) ? (int) $entry[0] : 0 ),
				/* translators: 1: template title, 2: source template post ID. */
				'value' => sprintf( __( '%1$s: conditions now come from its source (template %2$d)', 'perflocale' ), is_string( $entry[2] ?? null ) ? $entry[2] : '', is_numeric( $entry[1] ) ? (int) $entry[1] : 0 )
					/* translators: %s: the removed display conditions as JSON. */
					. ( is_array( $entry[4] ?? null ) ? '; ' . sprintf( __( 'removed copy: %s', 'perflocale' ), (string) wp_json_encode( $entry[4] ) ) : '' ),
			];
		}

		$info['perflocale-bricks'] = [
			'label'       => __( 'PerfLocale - Bricks templates', 'perflocale' ),
			'description' => __( 'Translated Bricks templates that held a copy of their source\'s display conditions. The copy was removed: PerfLocale shows each translation where its source shows, and without PerfLocale only the source shows.', 'perflocale' ),
			'fields'      => $fields,
		];

		return $info;
	}

	/**
	 * Site Health status: a run whose background event the scheduler refused.
	 *
	 * @param mixed $tests Site Health tests.
	 * @return mixed
	 */
	public static function site_status_tests( $tests ) {
		if ( is_array( $tests ) && isset( $tests['direct'] ) && is_array( $tests['direct'] ) ) {
			$tests['direct']['perflocale_bricks_conditions'] = [
				'label' => __( 'PerfLocale - Bricks template conditions', 'perflocale' ),
				'test'  => [ self::class, 'status_test' ],
			];
		}

		return $tests;
	}

	/**
	 * The Site Health result for the run.
	 *
	 * @return array<string, mixed>
	 */
	public static function status_test(): array {
		$state  = get_option( self::STATE_OPTION, '' );
		$failed = is_string( $state ) && str_starts_with( $state, 'failed:' );

		return [
			'label'       => $failed ? __( 'PerfLocale could not queue the clean-up of copied Bricks display conditions', 'perflocale' ) : __( 'PerfLocale\'s clean-up of copied Bricks display conditions is queued or done', 'perflocale' ),
			'status'      => $failed ? 'recommended' : 'good',
			'badge'       => [
				'label' => 'PerfLocale',
				'color' => $failed ? 'orange' : 'blue',
			],
			'description' => '<p>' . esc_html( $failed ? __( 'The background scheduler refused the task that removes copied display conditions from translated Bricks templates. Until it runs, a translated template still holds its source\'s conditions, so without PerfLocale both languages\' templates would show. It is queued again by the daily maintenance task.', 'perflocale' ) : self::state_text( is_string( $state ) ? $state : '' ) ) . '</p>',
			'test'        => 'perflocale_bricks_conditions',
		];
	}

	/**
	 * The run's state in words.
	 *
	 * @param string $state Stored state.
	 * @return string
	 */
	private static function state_text( string $state ): string {
		if ( str_starts_with( $state, 'done:' ) ) {
			return __( 'Checked', 'perflocale' );
		}

		if ( str_starts_with( $state, 'failed:' ) ) {
			return __( 'Not queued: the background scheduler refused it (queued again daily)', 'perflocale' );
		}

		return '' === $state ? __( 'Not needed on this site yet', 'perflocale' ) : __( 'Running in the background', 'perflocale' );
	}

	/**
	 * A Bricks form submission (admin-ajax): the language of the page it was posted from, so a form inside a template
	 * is found in that language's template and Bricks answers in that locale.
	 *
	 * @return bool Whether the language is not the default one.
	 */
	public function form_submission(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Picks a language only; Bricks checks its nonce next.
		$post_id = isset( $_POST['postId'] ) && is_numeric( $_POST['postId'] ) ? (int) $_POST['postId'] : 0;
		$plugin  = \PerfLocale\Plugin::get_instance();

		if ( $post_id <= 0 || ! $plugin->has( 'router' ) || ! $plugin->has( 'cache' ) || ! $plugin->has( 'settings' ) ) {
			return false;
		}

		/**
		 * The cache service.
		 *
		 * @var \PerfLocale\Cache\CacheManager $cache
		 */
		$cache = $plugin->get( 'cache' );
		/**
		 * The settings service.
		 *
		 * @var \PerfLocale\Settings $settings
		 */
		$settings = $plugin->get( 'settings' );
		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router   = $plugin->get( 'router' );
		$language = ( new \PerfLocale\Translation\PostTranslationManager( $cache, $settings ) )->detect_post_language( $post_id );

		if ( null === $language ) {
			return false;
		}

		\PerfLocaleBricks::templates()->bricks_rest();
		$router->override_current_language( $language );

		if ( $router->is_default_language() ) {
			return false;
		}

		// Bricks switches the locale itself only for WPML and Polylang (its `lang` field).
		$locale = isset( $language->locale ) && is_string( $language->locale ) ? $language->locale : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read only to leave Bricks' own switch alone.
		if ( '' !== $locale && empty( $_POST['lang'] ) ) {
			switch_to_locale( $locale );
		}

		return true;
	}
}
