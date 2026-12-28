<?php
/**
 * Content change detector - flags translations as "needs update" when source changes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Enum\TranslationStatus;
use PerfLocale\Settings;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Monitors source content changes and flags translations as "needs update".
 *
 * Compares a state hash (StateHash) of the translatable content on each save: a changed published default-language
 * object flags its translations, a translation changed in any live status clears its own flag. A legacy (unframed) row
 * that matches is rewritten without a flag.
 */
final class ContentChangeDetector {

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Posts whose Outdated flag a resync or machine translation write owns now, by blog then post id: clear_needs_update() skips them.
	 * The writer releases the id in `finally`.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $held = [];

	/**
	 * The running update of a post (post_updated), by blog then post id, until its save_post check takes it: whether it
	 * changed the title, content or excerpt, the row before it, and its Outdated link's write time ('' for
	 * no such link, null while no update that could clear it came).
	 *
	 * @var array<int, array<int, array{bool, \WP_Post, string|null}>>
	 */
	private static array $updates = [];

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings Plugin settings.
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( Settings $settings, CacheManager $cache ) {
		$this->settings = $settings;
		$this->cache    = $cache;
	}

	/**
	 * Hold a post's Outdated flag: the coming save is a resync or machine translation write, which decides the flag itself.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function hold_flag( int $post_id ): void {
		if ( $post_id > 0 ) {
			self::$held[ get_current_blog_id() ][ $post_id ] = true;
		}
	}

	/**
	 * Release a held flag.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function release_flag( int $post_id ): void {
		unset( self::$held[ get_current_blog_id() ][ $post_id ] );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Post content change detection.
		add_action( 'save_post', [ $this, 'check_content_change' ], 30, 2 );

		// Term content change detection.
		add_action( 'edited_term', [ $this, 'check_term_change' ], 30, 3 );

		// A person's edit of a translation, announced only while the public action has a listener.
		add_action( 'post_updated', [ self::class, 'translation_updated' ], 10, 3 );

		// Clean up orphaned hashes on permanent deletion.
		add_action( 'delete_post', [ $this, 'delete_post_hash' ] );
		add_action( 'delete_term', [ $this, 'delete_term_hash' ], 10, 3 );

		// While the ReSync starting-points run is in flight (Resync\StartNet::RUNNING_OPTION, autoloaded).
		if ( isset( wp_load_alloptions()['perflocale_resync_start_running'] ) ) {
			add_action( 'pre_post_update', [ \PerfLocale\Resync\StartNet::class, 'before_save' ], 10, 2 );
		}
	}

	/**
	 * `post_updated`: note the update for check_content_change() and, while ReSync is on, a changed text for
	 * HumanEdit::text_saved(); hand the save to the `perflocale/resync/translation_edited` check when it has a listener.
	 *
	 * @param mixed $post_id     Post id.
	 * @param mixed $post_after  The post after the save.
	 * @param mixed $post_before The post before it.
	 * @return void
	 */
	public static function translation_updated( mixed $post_id = 0, mixed $post_after = null, mixed $post_before = null ): void {
		unset( $post_id );

		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$moved = $post_after->post_content !== $post_before->post_content || $post_after->post_title !== $post_before->post_title || $post_after->post_excerpt !== $post_before->post_excerpt;

		// A save of the same post inside this one (another plugin's) adds to it.
		$open  = self::$updates[ get_current_blog_id() ][ (int) $post_after->ID ] ?? [ false, $post_before, null ];
		$since = $open[2] ?? ( $moved || 'draft' === $post_before->post_status ? self::outdated_since( (int) $post_after->ID ) : null );

		self::$updates[ get_current_blog_id() ][ (int) $post_after->ID ] = [ $moved || $open[0], $open[1], $since ];

		if ( $moved && \PerfLocale\Util\ResyncSwitch::on() ) {
			\PerfLocale\Resync\HumanEdit::text_saved( (int) $post_after->ID );
		}

		// A person's save in an editor, also one that changed no text.
		if ( ContentSync::is_person_editing( (int) $post_after->ID ) && \PerfLocale\Util\ResyncSwitch::on() ) {
			\PerfLocale\Resync\StuckFields::saved_by_person( (int) $post_after->ID, $moved );
		}

		// A person's save, also one that changed no text (it confirms an autosaved one).
		if ( ContentSync::is_person_editing( (int) $post_after->ID ) && \PerfLocale\Util\ResyncSwitch::on() ) {
			\PerfLocale\Resync\HeldSave::note( $post_after );
		}

		if ( has_action( 'perflocale/resync/translation_edited' ) ) {
			\PerfLocale\Resync\TranslationEdit::fire( $post_after, $post_before );
		}
	}

	/**
	 * Check if post content has changed and flag translations.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object; null when the row is gone or save_post fired with one argument.
	 * @return void
	 */
	public function check_content_change( int $post_id, ?\WP_Post $post = null ): void {
		[ $moved, $before, $since ] = self::$updates[ get_current_blog_id() ][ $post_id ] ?? [ false, null, null ];
		unset( self::$updates[ get_current_blog_id() ][ $post_id ] );

		// Core passes null when it could not read the post after its UPDATE or it was deleted; some plugins pass one argument.
		$post ??= ContentSync::read_post( $post_id ) ?: null;

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$publish = 'publish' === $post->post_status;

		// Outside publish only a translation's save in a live status counts.
		if ( ! $publish && in_array( $post->post_status, [ 'trash', 'auto-draft', 'inherit' ], true ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->settings->get_translatable_post_types(), true ) ) {
			return;
		}

		// A source, or a language that could not be read.
		if ( ! $publish && false !== $this->is_default_language_object( $post_id, 'post' ) ) {
			return;
		}

		$new_hash = $this->compute_post_hash( $post );
		$old_hash = $this->get_stored_hash( $post_id, 'post' );

		// The editor's autosave of the author's own draft writes the row: the stored hash stays (or becomes) the text before
		// it, so the person's Save or Publish still differs from it.
		if ( ! $publish && defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			if ( null === $old_hash && $moved && null !== $before ) {
				$this->store_hash( $post_id, 'post', $this->compute_post_hash( $before ) );
			}

			return;
		}

		// Published before the plugin came and first changed now: the text before this update is the reference, stored first so
		// a failure below leaves the change for the next save.
		if ( null === $old_hash && $publish && $moved && null !== $before && 'publish' === $before->post_status ) {
			$old_hash = $this->compute_post_hash( $before );
			$this->store_hash( $post_id, 'post', $old_hash );
		}

		// No answer: the old hash stays, so the next save still sees the change.
		if ( false === $old_hash || $old_hash === $new_hash ) {
			return;
		}

		// A first hash proves nothing; a translation's update that changed its text does.
		if ( $old_hash === null ) {
			$this->store_hash( $post_id, 'post', $new_hash );

			if ( $moved && ( ! $publish || false === $this->is_default_language_object( $post_id, 'post' ) ) ) {
				$this->clear_needs_update( $post_id, ObjectType::Post, $post->post_status, $since ?? '' );
			}

			return;
		}

		// A legacy row that names this content: unchanged, and this save stores the new hash.
		if ( StateHash::is_legacy( $old_hash ) && $old_hash === StateHash::legacy_post( $post->post_title, $post->post_content, $post->post_excerpt ) ) {
			$this->store_hash( $post_id, 'post', $new_hash );

			return;
		}

		$is_source = $publish ? $this->is_default_language_object( $post_id, 'post' ) : false;

		// Unread: neither a source nor a translation; the old hash stays for the next save.
		if ( null === $is_source ) {
			return;
		}

		// Only a SOURCE (default language) change flags the group.
		if ( ! $is_source ) {
			$autosaved = ! $moved && null !== $before && $this->autosaved_since_source( $post_id, $before );
			$confirmed = $autosaved && ContentSync::is_person_editing( $post_id );

			// Code's save of the draft confirms nothing: the stored hash stays for the person's save, as after the autosave.
			if ( $autosaved && ! $confirmed && 'draft' === $post->post_status ) {
				return;
			}

			$this->store_hash( $post_id, 'post', $new_hash );

			// A translation this update changed, or whose autosaved change it confirms, was brought up to date; a hash
			// older than the flag proves nothing.
			if ( $moved || $confirmed ) {
				$this->clear_needs_update( $post_id, ObjectType::Post, $post->post_status, $since ?? '' );
			}

			return;
		}

		$this->flag_and_store( $post_id, ObjectType::Post, $new_hash );
	}

	/**
	 * Whether the draft's text, changed without a save of its own (the editor's autosave), is newer than its source's last
	 * save: a person's save then confirms it. A failed read answers no.
	 *
	 * @param int      $post_id The translation, whose text is no longer the stored hash's.
	 * @param \WP_Post $before  Its row before this save; its modified time is the autosave's.
	 * @return bool
	 */
	private function autosaved_since_source( int $post_id, \WP_Post $before ): bool {
		global $wpdb;
		/** @var \wpdb $wpdb */

		if ( 'draft' !== $before->post_status ) {
			return false;
		}

		$links = Schema::table( 'translation_links' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The source's row itself: another request may have saved it.
		$source = $wpdb->get_var(
			(string) $wpdb->prepare(
				"SELECT p.post_modified_gmt FROM %i t INNER JOIN %i s ON s.group_id = t.group_id AND s.type = 'post' AND s.language_id = %d
				INNER JOIN %i p ON p.ID = s.object_id WHERE t.type = 'post' AND t.object_id = %d LIMIT 1",
				$links,
				$links,
				$this->get_default_language_id(),
				$wpdb->posts,
				$post_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_string( $source ) && $source > '0001' && $before->post_modified_gmt > $source;
	}

	/**
	 * Check if term content has changed and flag translations.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function check_term_change( int $term_id, int $tt_id, string $taxonomy ): void {
		$translatable = $this->settings->get_translatable_taxonomies();

		if ( ! in_array( $taxonomy, $translatable, true ) ) {
			return;
		}

		$term = get_term( $term_id, $taxonomy );

		if ( ! $term instanceof \WP_Term ) {
			return;
		}

		$new_hash = $this->compute_term_hash( $term );
		$old_hash = $this->get_stored_hash( $term_id, 'term' );

		if ( false === $old_hash ) {
			return;
		}

		if ( $old_hash === null || $old_hash === $new_hash ) {
			if ( $old_hash === null ) {
				$this->store_hash( $term_id, 'term', $new_hash );
			}

			return;
		}

		// A legacy row that names this term: unchanged, and this save stores the new hash.
		if ( StateHash::is_legacy( $old_hash ) && $old_hash === StateHash::legacy_term( $term->name, $term->description ) ) {
			$this->store_hash( $term_id, 'term', $new_hash );

			return;
		}

		$is_source = $this->is_default_language_object( $term_id, 'term' );

		// As for posts.
		if ( null === $is_source ) {
			return;
		}

		if ( ! $is_source ) {
			$this->store_hash( $term_id, 'term', $new_hash );

			// As for posts: an edited translation is up to date again.
			$this->clear_needs_update( $term_id, ObjectType::Term );

			return;
		}

		$this->flag_and_store( $term_id, ObjectType::Term, $new_hash );
	}

	/**
	 * Delete content hash when a post is permanently deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function delete_post_hash( int $post_id ): void {
		$this->delete_hash( $post_id, 'post' );
	}

	/**
	 * Delete content hash when a term is permanently deleted.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function delete_term_hash( int $term_id, int $tt_id, string $taxonomy ): void {
		$this->delete_hash( $term_id, 'term' );
	}

	/**
	 * Compute a hash of a post's translatable content.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string State hash.
	 */
	private function compute_post_hash( \WP_Post $post ): string {
		return self::post_hash( $post );
	}

	/**
	 * The state hash of a post's translatable content (StateHash::post()), as stored by this detector.
	 * ReSync's Store::content_hash() must compute the same value.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string State hash.
	 */
	public static function post_hash( \WP_Post $post ): string {
		return StateHash::post( $post->post_title, $post->post_content, $post->post_excerpt );
	}

	/**
	 * Compute a hash of a term's translatable content (StateHash::term()).
	 *
	 * @param \WP_Term $term Term object.
	 * @return string State hash.
	 */
	private function compute_term_hash( \WP_Term $term ): string {
		return StateHash::term( $term->name, $term->description );
	}

	/**
	 * Check if an object belongs to the default language, the only "source" whose change flags its group.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type 'post' or 'term'.
	 * @return bool|null True if the object is in the default language or has no language assignment; null when the read failed.
	 */
	private function is_default_language_object( int $object_id, string $object_type ): ?bool {
		$default_id = $this->get_default_language_id();

		if ( null === $default_id ) {
			return null;
		}

		if ( $default_id === 0 ) {
			return true; // No default language configured - treat all as source.
		}

		$object_lang_id = $this->get_object_language_id( $object_id, $object_type );

		if ( null === $object_lang_id ) {
			return null;
		}

		// Unassigned objects (no translation link) are treated as default language.
		if ( $object_lang_id === 0 ) {
			return true;
		}

		return $object_lang_id === $default_id;
	}

	/**
	 * Get the language ID for an object from translation_links.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type 'post' or 'term'.
	 * @return int|null Language ID, 0 if not found, null when the read failed.
	 */
	private function get_object_language_id( int $object_id, string $object_type ): ?int {
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;
		/** @var \wpdb $wpdb */

		$links_table  = Schema::table( 'translation_links' );
		$groups_table = Schema::table( 'translation_groups' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$lang_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT tl.language_id FROM %i tl
				INNER JOIN %i tg ON tl.group_id = tg.id AND tg.type = %s
				WHERE tl.object_id = %d
				LIMIT 1',
				$links_table,
				$groups_table,
				$object_type,
				$object_id
			)
		);

		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( null === $lang_id ) {
			return '' === $wpdb->last_error ? 0 : null;
		}

		return (int) $lang_id;
	}

	/**
	 * The current site's default language ID, from the repository's own cache (this object outlives a blog switch).
	 *
	 * @return int|null Language ID, 0 if none is set, null if the read failed.
	 */
	private function get_default_language_id(): ?int {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		try {
			$default = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' )->get_default();
		} catch ( \Throwable $e ) {
			return null;
		}

		// The bootstrap answers null for a failed read too; only last_error tells it from "no default".
		if ( null === $default && '' !== $wpdb->last_error ) {
			return null;
		}

		return $default ? (int) $default->id : 0;
	}

	/**
	 * Get the stored content hash.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type.
	 * @return string|null|false Null: no row. False: the read failed (never a first save: the caller writes nothing).
	 */
	private function get_stored_hash( int $object_id, string $object_type ): string|null|false {
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;
		/** @var \wpdb $wpdb */

		$table = Schema::table( 'content_hashes' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$hash = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT content_hash FROM %i WHERE object_id = %d AND object_type = %s',
				$table,
				$object_id,
				$object_type
			)
		);
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( null === $hash ) {
			return '' === $wpdb->last_error ? null : false;
		}

		return (string) $hash;
	}

	/**
	 * Store a content hash.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type.
	 * @param string $hash Content hash.
	 * @return bool False when the write failed.
	 */
	private function store_hash( int $object_id, string $object_type, string $hash ): bool {
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;
		/** @var \wpdb $wpdb */

		$table = Schema::table( 'content_hashes' );

		$touch = Schema::touch_write_time( [ [ 'content_hash', 'VALUES(content_hash)', 'text' ] ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = $wpdb->query(
			(string) $wpdb->prepare(
				'INSERT INTO %i (object_id, object_type, content_hash) VALUES (%d, %s, %s)
				ON DUPLICATE KEY UPDATE content_hash = VALUES(content_hash)'
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema::touch_write_time(): column names and VALUES() only, '' on MySQL.
				. $touch,
				$table,
				$object_id,
				$object_type,
				$hash
			)
		);
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

		return false !== $stored;
	}

	/**
	 * Delete a stored content hash.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $object_type Object type.
	 * @return void
	 */
	private function delete_hash( int $object_id, string $object_type ): void {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;

		$table = Schema::table( 'content_hashes' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			[
				'object_id'   => $object_id,
				'object_type' => $object_type,
			],
			[ '%d', '%s' ]
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Clear a "Needs update" flag on a translation that was just edited.
	 *
	 * ⚠️ Only a row still reading `needs_update` changes: the status read is the update's precondition, so a re-flag or
	 * another subsystem's status written in between wins.
	 * See docs-ai/11-code-rationale.md, "ContentChangeDetector: clearing needs update".
	 *
	 * @param int         $object_id   Post or term ID, per $type.
	 * @param ObjectType  $type        Which id-space $object_id belongs to.
	 * @param string      $post_status The post's status: `published` lands only for `publish`, else `empty` (shown from the post).
	 * @param string|null $since       outdated_since() at the translation's write: a flag set since stays; '' clears nothing.
	 * @return void
	 */
	private function clear_needs_update( int $object_id, ObjectType $type, string $post_status = 'publish', ?string $since = null ): void {
		if ( ObjectType::Post === $type && isset( self::$held[ get_current_blog_id() ][ $object_id ] ) ) {
			return;
		}

		if ( '' === $since ) {
			return;
		}

		$object_type = $type === ObjectType::Term ? 'term' : 'post';
		$language_id = $this->get_object_language_id( $object_id, $object_type );

		if ( null === $language_id || 0 === $language_id ) {
			return;
		}

		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;

		$links_table = Schema::table( 'translation_links' );

		// Fast path only: correctness rests on the precondition passed to update_link_status() below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM %i WHERE object_id = %d AND language_id = %d AND type = %s LIMIT 1",
				$links_table,
				$object_id,
				$language_id,
				$type->value
			)
		);
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( $current !== TranslationStatus::NeedsUpdate->value ) {
			return;
		}

		// A post marked stale keeps "needs update" until a person's save clears the mark; its content change
		// still settles every content flag up to the link's last write.
		if ( $type === ObjectType::Post && ContentSync::keeps_needs_update( $object_id ) ) {
			return;
		}

		// Through the repository so the object cache and link map are invalidated and
		// `perflocale/translation/status_changed` fires. Built from the injected cache: the container's get() is
		// untyped, which PHPStan reports as `method.notFound`.
		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );

		// The PRECONDITION: a status written in between wins, and the false return is then correct.
		$repo->update_link_status(
			$object_id,
			$language_id,
			'publish' === $post_status ? TranslationStatus::Published->value : TranslationStatus::Empty->value,
			'',
			$type,
			TranslationStatus::NeedsUpdate->value,
			$since
		);
	}

	/**
	 * The write time of a post's Outdated link; each new flag moves it.
	 *
	 * @param int $post_id Post id.
	 * @return string '' when it has no Outdated link or the read failed.
	 */
	private static function outdated_since( int $post_id ): string {
		global $wpdb;
		/** @var \wpdb $wpdb */

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row itself: another request may have written it.
		$since = $wpdb->get_var( (string) $wpdb->prepare( "SELECT updated_at FROM %i WHERE object_id = %d AND type = 'post' AND status = 'needs_update' LIMIT 1", Schema::table( 'translation_links' ), $post_id ) );

		return is_string( $since ) ? $since : '';
	}

	/**
	 * Flag every translation of a changed source as "needs_update" and store its new hash as one write, then announce it.
	 * Both or neither: the starting points need "new hash => flag", a flag clear (Apply, Keep, run settle) "flag => new
	 * hash". A failure writes neither, so the old hash stays and the next save flags again.
	 *
	 * @param int        $object_id Object ID.
	 * @param ObjectType $type      Object type.
	 * @param string     $hash      The new content hash.
	 * @return void
	 */
	private function flag_and_store( int $object_id, ObjectType $type, string $hash ): void {
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;
		/** @var \wpdb $wpdb */

		// The group read past find_for_object()'s per-request cache, which keeps a failed read as "no group".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$group_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT tl.group_id FROM %i tl INNER JOIN %i tg ON tg.id = tl.group_id AND tg.type = %s WHERE tl.object_id = %d LIMIT 1',
				Schema::table( 'translation_links' ),
				Schema::table( 'translation_groups' ),
				$type->value,
				$object_id
			)
		);

		// Only "no group" lets the hash be stored alone; a failed read keeps the old hash for the next save.
		if ( null === $group_id ) {
			if ( '' === $wpdb->last_error ) {
				$this->store_hash( $object_id, $type->value, $hash );
			}

			return;
		}

		$group_id = (int) $group_id;

		// Inside a plugin transaction the two writes join it (a second START TRANSACTION would commit it).
		$guard = self::in_plugin_transaction() ? null : new \PerfLocale\Database\ConnectionGuard( 'content_change' );
		$own   = null !== $guard && $guard->start();

		$written = false !== $this->flag_links( $group_id, $object_id ) && $this->store_hash( $object_id, $type->value, $hash );

		if ( $own ) {
			$kept      = $guard->kept();
			$committed = false;

			if ( $written && $kept ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
				$committed = false !== $wpdb->query( 'COMMIT' );
				$kept      = $guard->kept();
				$committed = $committed && $kept;
			}

			$guard->finish( $committed );

			if ( ! $committed ) {
				// A lost connection may have resent a write alone: a flag again keeps "new hash => flag".
				if ( ! $kept ) {
					$this->flag_links( $group_id, $object_id );
				}

				return;
			}
		} elseif ( null !== $guard ) {
			// START TRANSACTION refused: flag, hash, flag again, so a clear between the first two cannot hide the change.
			$written = $written && false !== $this->flag_links( $group_id, $object_id );
		}

		if ( ! $written ) {
			return;
		}

		\PerfLocale\Plugin::get_instance()->get( 'group_repo' )->invalidate_group_cache( $group_id );

		/** @hook perflocale/content/changed Fires when source content changes and translations are flagged. */
		do_action( 'perflocale/content/changed', $object_id, $type->value, $group_id );

		if ( ObjectType::Post === $type && has_action( 'perflocale/resync/source_changed' ) ) {
			\PerfLocale\Resync\SourceChange::fire( $object_id, 'content' );
		}
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Mark every link of a group but the source's Outdated.
	 *
	 * @phpstan-impure
	 * @param int $group_id  The group.
	 * @param int $object_id The source.
	 * @return int|bool False when the write failed.
	 */
	private function flag_links( int $group_id, int $object_id ): int|bool {
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;
		/** @var \wpdb $wpdb */

		// The write time always moves, even within one second: clearing a stale mark restores its status only while that
		// time is unchanged. DATE_ADD(), not `+ INTERVAL`: the SQLite Database Integration translates only DATE_ADD().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i SET status = 'needs_update',
				updated_at = GREATEST( NOW(), COALESCE( DATE_ADD( updated_at, INTERVAL 1 SECOND ), NOW() ) )
				WHERE group_id = %d AND object_id != %d",
				Schema::table( 'translation_links' ),
				$group_id,
				$object_id
			)
		);
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Whether a plugin transaction is open in this request; classes not loaded hold none.
	 *
	 * @return bool
	 */
	private static function in_plugin_transaction(): bool {
		return ( class_exists( \PerfLocale\Database\Repository\ResyncRepository::class, false ) && \PerfLocale\Database\Repository\ResyncRepository::in_writes() )
			|| ( class_exists( \PerfLocale\Database\Repository\TranslationGroupWrites::class, false ) && \PerfLocale\Database\Repository\TranslationGroupWrites::in_transaction() )
			|| ( class_exists( \PerfLocale\Database\ConnectionGuard::class, false ) && \PerfLocale\Database\ConnectionGuard::in_transaction() );
	}
}
