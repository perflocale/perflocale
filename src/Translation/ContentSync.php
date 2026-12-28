<?php
/**
 * Content synchronization across language versions.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the configured Sync Fields equal across the language versions of a post.
 *
 * The featured image and Sync Fields meta keys also follow writes made without a post save, except during a
 * front-end page view. The post password is not a Sync Field: it follows the default-language member (sync_password()).
 *
 * A stale mark's `notes`: field => [ its fingerprint() here, on the original ]. While both sides hold these values nobody
 * overwrites the field; a note never sends one. `notes_only`: the mark stands for nothing else and ends by itself.
 *
 * @phpstan-type StaleMark array{status: string, at: string, notes: array<string, array{0: string, 1: string}>, notes_only: bool}
 */
final class ContentSync {

	/**
	 * Sync policy for the current site.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Resolves the other members of the saved post's translation group.
	 *
	 * @var PostTranslationManager
	 */
	private readonly PostTranslationManager $manager;

	/**
	 * Cache manager: sends `perflocale/cache/flush_object` for a sibling whose row was not written (note_shown()).
	 *
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * A saved post's rows as the least trusted of the saver, its author and its last editor may store them
	 * (SourceTrust: KSES without unfiltered_html; core never filters meta). Null: a row cannot be cleaned, not copied.
	 *
	 * @param bool|null $least Whether the post is untrusted; computed on first use.
	 * @param bool      $whole Whether a row that would lose text or markup refuses the key too.
	 * @return array<int|string, mixed>|null
	 */
	private static function least_rows( int $source_id, mixed $rows, ?bool &$least, bool $whole = false ): ?array {
		if ( ! is_array( $rows ) || [] === $rows ) {
			return is_array( $rows ) ? $rows : [];
		}

		require_once __DIR__ . '/SourceTrust.php';
		$least ??= ! SourceTrust::verdict( $source_id )->with_actor();

		if ( ! $least ) {
			return $rows;
		}

		foreach ( $rows as $i => $row ) {
			$cut     = false;
			$changed = false;
			$clean   = SourceTrust::least_row( $row, 0, $cut, $changed );

			// An emptied leaf refuses the key: a sibling never gets a partly blanked tree, and no notice reaches it.
			if ( $cut || ( null === $clean && null !== $row ) || ( $whole && $changed && SourceTrust::lost( $row, $clean ) ) ) {
				return null;
			}

			$rows[ $i ] = $clean;
		}

		return $rows;
	}

	/**
	 * Cross-request sync lock TTL (seconds).
	 *
	 * Outlives a normal sync; a crashed request blocks later saves only this long.
	 */
	private const LOCK_TTL = 15;

	/**
	 * Sync fields that are columns of the posts row, mapped to the column.
	 */
	private const POST_FIELD_MAP = [
		'menu_order'     => 'menu_order',
		'post_date'      => 'post_date',
		'post_author'    => 'post_author',
		'post_parent'    => 'post_parent',
		'comment_status' => 'comment_status',
		'ping_status'    => 'ping_status',
	];

	/**
	 * Sync Fields that are the post's comment and ping status: synced only when the type offers it and the save
	 * carried it (unsynced_status_fields()).
	 */
	private const STATUS_FIELDS = [ 'comment_status', 'ping_status' ];

	/**
	 * Columns of a post its translations' pages may print (language links, lists); see note_shown().
	 */
	private const SHOWN_COLUMNS = [ 'post_name', 'post_title', 'post_status', 'post_parent', 'post_date', 'post_password', 'post_type', 'post_author' ];

	/**
	 * Most posts one per-request state array tracks; past it the oldest entry is dropped, or synced at once (deferred writes).
	 */
	private const DEFERRED_CAP = 200;

	/**
	 * Gating user of a save that may write no sibling: a refused scheduled publish (ScheduledPublish::gate()) or a
	 * saver the host refuses (write_gate()).
	 */
	public const SCHEDULE_REFUSED = -1;

	/**
	 * Most rounds of one change or delete of a post's stale mark.
	 *
	 * A round is lost only when another request changed the mark meanwhile.
	 */
	private const STALE_MARK_ROUNDS = 50;

	/**
	 * Depth of sibling writes the sync itself makes; meta writes seen above zero start nothing.
	 *
	 * @var int
	 */
	private static int $writing = 0;

	/**
	 * Depth of meta writes that start no sync (suspend_meta_write_sync()): an import gives each post the file's own value.
	 *
	 * @var int
	 */
	private static int $suspended = 0;

	/**
	 * Posts inside a save ("{blog_id}:{post_id}" => true), from `pre_post_update`, `save_post` or the edit-screen
	 * referer check until `wp_after_insert_post`; a synced meta write on one waits for the save.
	 *
	 * @var array<string, true>
	 */
	private array $open_saves = [];

	/**
	 * Syncs waiting for their post's save to finish: "{blog_id}:{post_id}" => [ sync field a meta write changed => true ];
	 * '' stands for the whole save of a translation (sync_on_save()).
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $deferred = [];

	/**
	 * Fields the last sync_fields_to_post() did not bring => why: 'cut' by the filter, 'gap' for a lack nobody made, 'held' for a removal the
	 * target holds another value against, else 'other'. Every field asked for, until its write is read back.
	 *
	 * @var array<string, string>
	 */
	private array $refused = [];

	/** @var array<string, array<int, string>> Fields it brought => the source's rows, as read. */
	private array $sent = [];

	/** Whether a dry run asks for a mark: any difference counts, also a lack nobody made in this request. */
	private bool $settling = false;

	/** Whether the copy under way gives the saved post the original's values (take_from_original()). */
	private bool $taking = false;

	/** @var array<string, array<string, string>> For the save notice: post key => field => 'busy', 'cut', 'other', 'held' or 'lack'; 'lang:{slug}' => 'locked' or 'differs'. */
	private static array $kept = [];

	/** Seconds this request may still wait for the locks of saved translations and their originals (lock_waiting()). */
	private static float $wait_left = 2.0;

	/** @var array<string, int> The user of each save whose sync waits ("{blog_id}:{post_id}" => user id); it runs as them. */
	private array $waiting_users = [];

	/**
	 * Posts being permanently deleted ("{blog_id}:{post_id}" => true), until `deleted_post`.
	 *
	 * Core removes their meta rows one by one on the way out; those removals reach no sibling.
	 *
	 * @var array<string, true>
	 */
	private array $deleting = [];

	/**
	 * Whether the shutdown fallback for deferred writes is hooked.
	 *
	 * @var bool
	 */
	private bool $shutdown_hooked = false;

	/**
	 * Posts a person edits in this request ("{blog_id}:{post_id}" => true): an edit screen's or host form's nonce check
	 * passed, or a cookie-signed REST write names the post. Only a clear made on a listed post enters the seed-cleared marker.
	 *
	 * @var array<string, true>
	 */
	private static array $person_edits = [];

	/**
	 * Posts whose content the person's own request sends ("{blog_id}:{post_id}" => true); a REST write's until it is
	 * answered, and only until the save that takes it (take_person_content()).
	 *
	 * @var array<string, true>
	 */
	private static array $person_content = [];

	/**
	 * Siblings a save skipped because the saver may not edit them, where the write would have changed a value
	 * ("{blog_id}:{post_id}" of the saved post => sibling id => true).
	 *
	 * @var array<string, array<int, true>>
	 */
	private static array $skipped = [];

	/**
	 * Siblings skipped by a save that is not complete yet, compared once it is (run_skip_check()).
	 *
	 * A REST save writes the featured image and meta after save_post, so the saved values are final only then.
	 *
	 * @var array<string, array{sync: self, fields: array<string>, default: bool, seed: array<string>, siblings: array<int, string>, mark: array<int, true>, saved: array<int, true>}>
	 */
	private static array $skip_checks = [];

	/**
	 * Translations a Bulk Edit in this request skipped although a value would have changed
	 * ("{blog_id}:{sibling_id}" => true, each once); null when no bulk action ran. Bounded by one list screen.
	 *
	 * @var array<string, true>|null
	 */
	private static ?array $bulk_skipped = null;

	/**
	 * Scheduled posts WordPress publishes in this request without a person, from `future_to_publish` to the end of
	 * that save ("{blog_id}:{post_id}" => author, ScheduledPublish::who() record, gating user, open save_post depth).
	 *
	 * @var array<string, array{author: int, by: int|false|null, user: int|null, depth: int}>
	 */
	private static array $scheduled_publishes = [];

	/**
	 * Posts whose save syncs once complete under the clearing rule (close_save(), sync_cleared()): a person's save that
	 * clears the post's stale mark, or a block editor meta-box request whose form names a cleared mark.
	 *
	 * @var array<string, true>
	 */
	private static array $clearing = [];

	/**
	 * The stale mark a person's save clears, as read at its `save_post`, until its sync has run.
	 *
	 * That sync clears it (settle_stale_mark()) and names it in the held-values row (held_mark_id()).
	 *
	 * @var array<string, StaleMark>
	 */
	private static array $cleared_marks = [];

	/**
	 * Posts whose clearing save also changed their content while the mark kept "needs update" (keeps_needs_update()).
	 *
	 * That content change settles the link once the mark is cleared (settle_stale_mark()).
	 *
	 * @var array<string, true>
	 */
	private static array $settled_content = [];

	/**
	 * Held values a block editor meta-box request names (field => value hash, as in SYNC_HELD_META), until its sync has run;
	 * false when their row is missing: that request then copies nothing.
	 *
	 * @var array<string, array<string, string>|false>
	 */
	private static array $form_held = [];

	/**
	 * Post columns of the Sync Fields as they were before a save changed the row ("{blog_id}:{post_id}" => column =>
	 * value), from `post_updated`, until the save is complete.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $rows_before = [];

	/**
	 * The password of a post before a save that changed it ("{blog_id}:{post_id}" => password), until sync_password() has used it.
	 *
	 * @var array<string, string>
	 */
	private static array $passwords_before = [];

	/**
	 * Sync Fields meta written in this request ("{blog_id}:{post_id}" => field => the rows the group last got from the post,
	 * null: unread): read before the first write, moved on once a sync has sent the field.
	 *
	 * @var array<string, array<string, array<int, string>|null>>
	 */
	private static array $writes_before = [];

	/**
	 * Posts whose copy warning was asked for and found absent ("{blog_id}:{post_id}" => true), until one is written.
	 *
	 * @var array<string, true>
	 */
	private static array $unwarned = [];

	/**
	 * Fields that held a value before this request first wrote them ("{blog_id}:{post_id}" => field => true): one that holds
	 * none now was removed here, which a skipped member's check asks after the sync has moved $writes_before on.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static array $held_before = [];

	/**
	 * The saved post's image as one sync run read it, `[ post id, stored_image() ]`; null outside a run.
	 *
	 * @var array{0: int, 1: int|null}|null
	 */
	private static ?array $source_image = null;

	/**
	 * Stale marks read in this request (as stale_mark() returns them, null for none).
	 *
	 * Dropped on every write of the mark in this process and on `clean_post_cache`; a change or delete reads the table.
	 *
	 * @var array<string, StaleMark|null>
	 */
	private static array $stale_marks = [];

	/**
	 * Status fields each save carried ("{blog_id}:{post_id}" => fields), set on `post_updated`; a new post has none.
	 *
	 * @var array<string, list<string>>
	 */
	private static array $status_carried = [];

	/**
	 * Posts whose save changed what their translations' pages may print ("{blog_id}:{post_id}" => true), until it is complete.
	 *
	 * @var array<string, true>
	 */
	private static array $shown = [];

	/**
	 * Translations a post's sync found equal and did not clean ("{blog_id}:{post_id}" => ids of each save not complete yet, the
	 * innermost last), for what changes later in that save. sync_on_save() adds an entry, close_save() takes it.
	 *
	 * @var array<string, non-empty-list<list<int>>>
	 */
	private static array $equal = [];

	/**
	 * What the last complete save of a post found equal and did not clean ("{blog_id}:{post_id}" => ids), for terms changed after it
	 * (clean_left()): WooCommerce saves a product before its categories.
	 *
	 * @var array<string, list<int>>
	 */
	private static array $left = [];

	/**
	 * Status fields a posts-endpoint REST write had in its body ("{blog_id}:{post_id}" => field => true), while it runs.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static array $rest_status = [];

	/**
	 * Status fields the edit form had ("{blog_id}:{post_id}" => fields), read before core fills in missing ones.
	 *
	 * @var array<string, list<string>>
	 */
	private static array $form_status = [];

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings Plugin settings.
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( Settings $settings, CacheManager $cache ) {
		$this->settings = $settings;
		$this->cache    = $cache;
		$this->manager  = new PostTranslationManager( $cache, $settings );
	}

	/**
	 * Forward edit_terms to TermSlugFollow, which is outside the class map and so required here.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $args     Arguments of wp_update_term().
	 * @return void
	 */
	public static function follow_term_slug( mixed $term_id, mixed $taxonomy = '', mixed $args = [] ): void {
		require_once __DIR__ . '/TermSlugFollow.php';
		TermSlugFollow::before( $term_id, $taxonomy, $args );
	}

	/**
	 * `wp_insert_post_data`: a post whose original does not name it as its rewrite loses a copied rewrite mark before it is saved.
	 *
	 * @param mixed $data    Post data, returned as given.
	 * @param mixed $postarr Raw post data with the ID.
	 * @return mixed
	 */
	public function release_saved_rewrite( mixed $data = [], mixed $postarr = [] ): mixed {
		$this->release_rewrite( is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0 );

		return $data;
	}

	/**
	 * `transition_post_status`: the same for a scheduled post going live, which passes no data filter.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 * @return void
	 */
	public function release_published_rewrite( mixed $new_status = '', mixed $old_status = '', mixed $post = null ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof \WP_Post ) {
			$this->release_rewrite( (int) $post->ID );
		}
	}

	/**
	 * Hand a post marked as a Duplicate Post rewrite to ForeignStateKeys::settle_rewrite(); any other post costs one cached read.
	 *
	 * @param int $post_id Post ID, 0 for a new post.
	 * @return void
	 */
	private function release_rewrite( int $post_id ): void {
		$mark = $post_id > 0 ? get_post_meta( $post_id, '_dp_is_rewrite_republish_copy', true ) : '';

		if ( ! is_numeric( $mark ) || 1 !== (int) $mark ) {
			return;
		}

		require_once __DIR__ . '/ForeignStateKeys.php';
		ForeignStateKeys::settle_rewrite( $post_id );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Run after other save_post handlers (priority 20).
		add_action( 'save_post', [ $this, 'sync_on_save' ], 20, 2 );

		// Term edits sync to the sibling terms too.
		add_action( 'edited_term', [ $this, 'sync_on_term_edit' ], 20, 3 );

		// A term's URL slug follows a Slug rename. Here, not in Bootstrap: these hooks boot on the first write
		// (edit_terms at PHP_INT_MIN), and TermSlugFollow loads only inside wp_update_term().
		add_action( 'edit_terms', [ self::class, 'follow_term_slug' ], 10, 3 );
		// Term URL slugs a creation could not write during an import; every runner of the event is a write context.
		add_action( 'perflocale_term_slug_retry', [ \PerfLocale\BootstrapMaintenance::class, 'term_slug_retry' ], 10, 2 );

		// The featured image and Sync Fields meta also change without a post save or after it (set_post_thumbnail(),
		// WooCommerce CRUD, REST `featured_media` / `meta`): each such write syncs that one field.
		add_action( 'added_post_meta', [ $this, 'on_meta_write' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_meta_write' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'on_meta_write' ], 10, 3 );

		// A write made while its post is being saved waits for that save:
		// save_post covers what was written before it, wp_after_insert_post
		// what came after (REST writes the image and meta after save_post).
		add_action( 'pre_post_update', [ $this, 'open_save' ], 10, 1 );
		add_action( 'added_term_relationship', [ $this, 'note_terms_changed' ], 10, 1 );
		add_action( 'deleted_term_relationships', [ $this, 'note_terms_changed' ], 10, 1 );
		add_action( 'save_post', [ $this, 'open_save' ], PHP_INT_MIN, 1 );
		add_action( 'check_admin_referer', [ $this, 'open_edit_screen_save' ], 10, 2 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'open_rest_person_edit' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ $this, 'add_skipped_to_rest_response' ], 10, 3 );
		add_action( 'wp_after_insert_post', [ $this, 'close_save' ], 20, 1 );

		// A saved post's row as it was before the save.
		add_action( 'post_updated', [ $this, 'note_row_before' ], 10, 3 );

		// The status fields each save carried.
		add_action( 'post_updated', [ $this, 'note_status_carried' ], 10, 3 );

		// The block editor's meta-box form of a translation marked stale
		// names the mark, for the meta-box requests sent after its saves.
		add_action( 'block_editor_meta_box_hidden_fields', [ $this, 'render_held_field' ], 10, 1 );

		// A scheduled post that goes live without a person: noted before any other listener (Bootstrap boots this service at
		// PHP_INT_MIN), until its publish, nested saves included, is complete. wp_publish_post() fires no pre_post_update.
		add_filter( 'wp_insert_post_data', [ $this, 'capture_schedule' ], PHP_INT_MAX, 2 );
		add_action( 'transition_post_status', [ $this, 'note_schedule_change' ], 10, 3 );
		add_action( 'transition_post_status', [ $this, 'note_scheduled_publish' ], PHP_INT_MIN + 1, 3 );
		add_action( 'pre_post_update', [ $this, 'count_scheduled_save' ], PHP_INT_MIN, 1 );
		add_action( 'wp_after_insert_post', [ $this, 'forget_scheduled_publish' ], PHP_INT_MAX, 1 );

		// Before Duplicate Post reads the mark: its wp_insert_post_data callback is at 1, and wp_publish_post() fires
		// transition_post_status before its future_to_publish. After the first-write boot (PHP_INT_MIN).
		add_filter( 'wp_insert_post_data', [ $this, 'release_saved_rewrite' ], 0, 2 );
		add_action( 'transition_post_status', [ $this, 'release_published_rewrite' ], 0, 3 );

		// A changed post password reaches the translations that held the
		// previous one, once the save is complete.
		add_action( 'wp_after_insert_post', [ $this, 'sync_password' ], 30, 4 );

		// The saver's rights before the row changed, for every write gate of the post for the rest of the request (saver()).
		add_action( 'pre_post_update', [ \PerfLocale\Util\ObjectPermission::class, 'note_saver_before' ], PHP_INT_MIN, 1 );

		// Deleting a post removes its image and meta rows, which must not
		// clear them on the rest of the group.
		add_action( 'before_delete_post', [ $this, 'open_delete' ], PHP_INT_MIN, 1 );
		add_action( 'delete_attachment', [ $this, 'open_delete' ], PHP_INT_MIN, 1 );
		add_action( 'deleted_post', [ $this, 'close_delete' ], PHP_INT_MAX, 1 );

		// A tracked key emptied on a post is recorded in its seed-cleared
		// marker, read before core rewrites or removes the row.
		add_action( 'add_post_meta', [ $this, 'note_meta_add' ], 10, 3 );
		add_action( 'update_post_meta', [ $this, 'note_meta_update' ], 10, 4 );
		add_action( 'delete_post_meta', [ $this, 'note_meta_delete' ], 10, 3 );

		// A post whose caches core drops reads its stale mark again.
		add_action( 'clean_post_cache', [ $this, 'forget_cleaned_post' ], 10, 1 );
	}

	/**
	 * See SyncMeta::is_page_view().
	 *
	 * @return bool
	 */
	public static function is_page_view(): bool {
		return SyncMeta::is_page_view();
	}

	/**
	 * See SyncMeta::track_seed_clears().
	 *
	 * @param array<int, mixed> $keys Meta keys.
	 * @return void
	 */
	public static function track_seed_clears( array $keys ): void {
		SyncMeta::track_seed_clears( $keys );
	}

	/**
	 * The keys a post's seed-cleared marker lists, read from its meta cache.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, true> Cleared key => true.
	 */
	public static function seed_cleared_keys( int $post_id ): array {
		$cleared = [];

		foreach ( (array) get_post_meta( $post_id, self::SEED_CLEARED_META, false ) as $key ) {
			if ( is_string( $key ) && $key !== '' ) {
				$cleared[ $key ] = true;
			}
		}

		return $cleared;
	}

	/**
	 * Add one key to a post's seed-cleared marker, or remove it; writes only on change.
	 *
	 * Added only while a person edits the post, so an empty from code, imports or jobs is still filled by the seed and
	 * machine translation. One row per key, so concurrent writers of different keys cannot overwrite each other.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $cleared True to record the clear, false to forget it.
	 * @return void
	 */
	public static function record_seed_clear( int $post_id, string $key, bool $cleared ): void {
		if ( $post_id <= 0 || $key === '' || ( $cleared && ! self::is_person_editing( $post_id ) )
			|| isset( self::seed_cleared_keys( $post_id )[ $key ] ) === $cleared ) {
			return;
		}

		if ( $cleared ) {
			add_post_meta( $post_id, self::SEED_CLEARED_META, wp_slash( $key ) );
		} else {
			delete_post_meta( $post_id, self::SEED_CLEARED_META, wp_slash( $key ) );
		}
	}

	/**
	 * Add a key to a post's seed-cleared marker for a host screen that has proven a person emptied the field.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public static function mark_cleared( int $post_id, string $key ): void {
		if ( ! isset( self::seed_cleared_keys( $post_id )[ $key ] ) ) {
			add_post_meta( $post_id, self::SEED_CLEARED_META, wp_slash( $key ) );
		}
	}

	/**
	 * Whether a stored meta value counts as empty: no value, '' or [].
	 *
	 * @param mixed $value Meta value.
	 * @return bool
	 */
	private static function is_empty_meta_value( mixed $value ): bool {
		return null === $value || false === $value || '' === $value || [] === $value;
	}

	/**
	 * `add_post_meta`: a tracked key that gets a value leaves the seed-cleared marker.
	 *
	 * Checked only while the post's meta is cached, so a bulk insert pays no marker read per row; an entry left on a
	 * field that holds a value is harmless, as the seed and machine translation leave a value alone.
	 *
	 * @param int|mixed    $object_id  Post ID.
	 * @param string|mixed $meta_key   Meta key.
	 * @param mixed        $meta_value Value being added.
	 * @return void
	 */
	public function note_meta_add( mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		$this->note_write_before( $object_id, $meta_key );

		$post_id = $this->tracked_write( $object_id, $meta_key );

		if ( $post_id > 0 && ! self::is_empty_meta_value( $meta_value ) && false !== wp_cache_get( $post_id, 'post_meta' ) ) {
			self::record_seed_clear( $post_id, (string) $meta_key, false );
		}
	}

	/**
	 * `update_post_meta`: a tracked key saved empty after holding a value is cleared; saved with a value, it is not.
	 *
	 * @param int|mixed    $meta_id    Meta ID (unused).
	 * @param int|mixed    $object_id  Post ID.
	 * @param string|mixed $meta_key   Meta key.
	 * @param mixed        $meta_value New value.
	 * @return void
	 */
	public function note_meta_update( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		$this->note_write_before( $object_id, $meta_key );

		$post_id = $this->tracked_write( $object_id, $meta_key );

		if ( $post_id <= 0 ) {
			return;
		}

		if ( ! self::is_empty_meta_value( $meta_value ) ) {
			self::record_seed_clear( $post_id, (string) $meta_key, false );
		} elseif ( self::holds_value( (array) get_post_meta( $post_id, (string) $meta_key, false ) ) ) {
			$this->record_tracked_clear( $post_id, (string) $meta_key );
		}
	}

	/**
	 * `delete_post_meta`: a tracked key whose every row is removed while one held a value is cleared.
	 *
	 * @param int|int[]|mixed $meta_ids  Meta ID(s) being deleted.
	 * @param int|mixed       $object_id Post ID.
	 * @param string|mixed    $meta_key  Meta key.
	 * @return void
	 */
	public function note_meta_delete( mixed $meta_ids = [], mixed $object_id = 0, mixed $meta_key = '' ): void {
		$this->note_write_before( $object_id, $meta_key );

		$post_id = $this->tracked_write( $object_id, $meta_key );

		if ( $post_id <= 0 ) {
			return;
		}

		$rows = (array) get_post_meta( $post_id, (string) $meta_key, false );

		if ( count( (array) $meta_ids ) >= count( $rows ) && self::holds_value( $rows ) ) {
			$this->record_tracked_clear( $post_id, (string) $meta_key );
		}
	}

	/**
	 * The post a write of a tracked key belongs to, or 0 when the write is
	 * not a person's edit: the sync's own writes, a translation being
	 * created, a post being deleted, or a write made during a page view.
	 *
	 * @param int|mixed    $object_id Post ID.
	 * @param string|mixed $meta_key  Meta key.
	 * @return int
	 */
	private function tracked_write( mixed $object_id, mixed $meta_key ): int {
		if ( ! is_string( $meta_key ) || ! SyncMeta::is_seed_clear_tracked( $meta_key ) || ! is_numeric( $object_id ) || (int) $object_id <= 0 ) {
			return 0;
		}

		$post_id = (int) $object_id;

		if ( self::$writing > 0 || PostTranslationManager::is_creating()
			|| isset( $this->deleting[ $this->state_key( $post_id ) ] ) || SyncMeta::is_page_view() ) {
			return 0;
		}

		return $post_id;
	}

	/**
	 * Whether any of a key's rows holds a value.
	 *
	 * @param array<int, mixed> $rows Meta rows.
	 * @return bool
	 */
	private static function holds_value( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( ! self::is_empty_meta_value( $row ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Record a tracked key's clear on a post of a translatable post type.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	private function record_tracked_clear( int $post_id, string $meta_key ): void {
		if ( in_array( get_post_type( $post_id ), $this->settings->get_translatable_post_types(), true ) ) {
			self::record_seed_clear( $post_id, $meta_key, true );
		}
	}

	/**
	 * Before a meta write on a member of a group, keep the Sync Field's rows as the group has them: the proof without which
	 * nothing is removed on the others. Read from the table: a failed read may have filled the cache.
	 *
	 * @param int|mixed    $object_id Post ID.
	 * @param string|mixed $meta_key  Meta key about to be written.
	 * @return void
	 */
	private function note_write_before( mixed $object_id, mixed $meta_key ): void {
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;

		if ( ! is_string( $meta_key ) || $post_id <= 0 || SyncMeta::is_never_synced( $meta_key ) || $this->starts_no_sync( $post_id ) ) {
			return;
		}

		$key   = $this->state_key( $post_id );
		$field = '_thumbnail_id' === $meta_key ? 'featured_image' : $meta_key;

		if ( array_key_exists( $field, self::$writes_before[ $key ] ?? [] ) ) {
			return;
		}

		$names = $this->mirrored_fields( (string) get_post_type( $post_id ), $post_id );

		// A field's layout row is synced only once it hides a section: noted before that.
		if ( str_ends_with( $field, '_layout_meta' ) ) {
			require_once __DIR__ . '/MirrorRows.php';
			$names = MirrorRows::with_layout_keys( $names );
		}

		foreach ( $names as $name ) {
			// Core's delete finds the rows without regard to letter case.
			if ( 0 !== strcasecmp( $name, $field ) || array_key_exists( $name, self::$writes_before[ $key ] ?? [] ) ) {
				continue;
			}

			require_once __DIR__ . '/MirrorRows.php';
			$this->make_room( self::$writes_before, $key );

			// No group, or a failed read of it: the earlier value counts as unread, so a group found later gets a sign, not silence.
			$rows = count( $this->manager->get_translations( $post_id ) ) < 2 ? null : MirrorRows::rows( $post_id, 'featured_image' === $name ? '_thumbnail_id' : $name );

			self::$writes_before[ $key ][ $name ] = $rows;

			if ( null !== $rows && MirrorRows::hash( $rows ) !== MirrorRows::hash( [] ) ) {
				$this->make_room( self::$held_before, $key );
				self::$held_before[ $key ][ $name ] = true;
			}

			$this->hook_shutdown();
		}

		// The copy warning may name a key nothing syncs: a change of it ends that entry too. A post without a warning is asked once.
		if ( ! array_key_exists( $field, self::$writes_before[ $key ] ?? [] ) && ! isset( self::$unwarned[ $key ] ) ) {
			if ( '' === get_post_meta( $post_id, self::COPY_WARNING_META, true ) ) {
				self::cap( self::$unwarned, $key );
				self::$unwarned[ $key ] = true;
			} elseif ( self::is_copy_gap( $post_id, $meta_key ) ) {
				$this->make_room( self::$writes_before, $key );
				require_once __DIR__ . '/MirrorRows.php';
				self::$writes_before[ $key ][ $field ] = MirrorRows::rows( $post_id, $meta_key );
				$this->hook_shutdown();
			}
		}
	}

	/**
	 * The fields saves of a post type copy between members: the site's Sync Fields, with what a site's own filters add or take
	 * out. Seed-only keys are not among them.
	 *
	 * @param string $post_type Post type.
	 * @param int    $post_id   Post, for the keys only it has.
	 * @param bool   $expand    Whether to add those keys.
	 * @return array<int, string>
	 */
	private function mirrored_fields( string $post_type, int $post_id, bool $expand = true ): array {
		/** @var array<int, string> $fields */
		$fields = (array) $this->settings->get( 'sync_fields', [] );

		if ( [] !== $fields && ( has_filter( 'perflocale/sync_fields' ) || has_filter( 'perflocale/sync/mirror_meta_keys' ) ) ) {
			$addon = $this->settings->get_translatable_meta_keys( $post_type );
			/** @var array<int, string> $mirror */
			/** This filter is documented in src/Translation/ContentSync.php */
			$mirror = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', $fields, $post_type );
			/** @var array<int, string> $synced */
			/** This filter is documented in src/Translation/ContentSync.php */
			$synced = (array) apply_filters( 'perflocale/sync_fields', array_values( array_unique( array_merge( $fields, $addon ) ) ), $post_type );
			$fields = array_diff( $synced, array_diff( $addon, $mirror ) );

			// A key the per-post expansion adds is mirrored only when the mirror list names it.
			if ( $expand && has_filter( 'perflocale/sync_fields/for_post' ) && has_filter( 'perflocale/sync/mirror_meta_keys' ) ) {
				/**
				 * This filter is documented in src/Translation/ContentSync.php
				 *
				 * @param array<int, string> $sync_fields Meta keys to sync.
				 * @param int                $post_id     Source post id.
				 */
				$fields = array_merge( $fields, array_intersect( array_diff( (array) apply_filters( 'perflocale/sync_fields/for_post', $synced, $post_id ), $synced ), $mirror ) );
			}
		}

		return array_values( array_filter( $fields, 'is_string' ) );
	}

	/**
	 * The copy warning drops a key whose rows a write really changed: from then on they are a person's. Before any check or
	 * lock can end the sync; an unread before or after changes nothing.
	 *
	 * @param int $post_id Post ID, on its own blog.
	 * @return void
	 */
	private function end_copy_gaps( int $post_id ): void {
		$ended = [];

		foreach ( array_keys( self::$writes_before[ $this->state_key( $post_id ) ] ?? [] ) as $field ) {
			$meta_key = 'featured_image' === $field ? '_thumbnail_id' : (string) $field;

			if ( self::is_copy_gap( $post_id, $meta_key ) && $this->changed_here( $post_id, (string) $field ) ) {
				$ended[] = $meta_key;
			}
		}

		if ( [] !== $ended ) {
			PostTranslationWrites::forget_copy_keys( $post_id, $ended );
		}
	}

	/**
	 * Whether a noted write changed a field against what the group last got; an unread before or after proves nothing.
	 *
	 * @param int    $post_id Post ID, on its own blog.
	 * @param string $field   Sync Field.
	 * @return bool
	 */
	private function changed_here( int $post_id, string $field ): bool {
		$before = self::$writes_before[ $this->state_key( $post_id ) ][ $field ] ?? null;

		if ( null === $before ) {
			return false;
		}

		require_once __DIR__ . '/MirrorRows.php';
		$now = MirrorRows::rows( $post_id, 'featured_image' === $field ? '_thumbnail_id' : $field );

		return null !== $now && MirrorRows::hash( $before ) !== MirrorRows::hash( $now );
	}

	/**
	 * Whether this request took the value out of one of the fields: unlike a change, that never reaches a member it missed.
	 *
	 * @param array<string> $fields Sync Fields.
	 */
	private function removed_any( int $post_id, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( isset( self::$held_before[ $this->state_key( $post_id ) ][ $field ] ) && self::fingerprint( $post_id, $field ) === MirrorRows::hash( [] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this request changed a field, or wrote it and what it held or holds cannot be read: a member that keeps its value is then
	 * marked.
	 */
	private function may_have_changed( int $post_id, string $field ): bool {
		$writes = self::$writes_before[ $this->state_key( $post_id ) ] ?? [];

		if ( ! array_key_exists( $field, $writes ) || null === $writes[ $field ] ) {
			return array_key_exists( $field, $writes );
		}

		// Read once: null, a failed read, differs too.
		return self::fingerprint( $post_id, $field ) !== MirrorRows::hash( $writes[ $field ] );
	}

	/**
	 * A post's own featured image, 0 for none, null when the read failed. get_post_thumbnail_id() can answer the current
	 * language's override instead (MediaTranslationManager), which is for display and never copied.
	 *
	 * @param int $post_id Post ID.
	 * @return int|null
	 */
	public static function stored_image( int $post_id ): ?int {
		require_once __DIR__ . '/MirrorRows.php';
		$rows = MirrorRows::rows( $post_id, '_thumbnail_id' );

		return null === $rows ? null : (int) reset( $rows );
	}

	/**
	 * Whether writes of a post start no sync now: the sync's own, an import's, a page view's (unless it publishes this post's
	 * missed schedule), a translation being created, a post being deleted or written by Content ReSync.
	 */
	private function starts_no_sync( int $post_id ): bool {
		return self::$writing > 0 || self::$suspended > 0 || PostTranslationManager::is_creating() || isset( $this->deleting[ $this->state_key( $post_id ) ] )
			|| ( SyncMeta::is_page_view() && ! isset( self::$scheduled_publishes[ $this->state_key( $post_id ) ] ) ) || self::resync_writing( $post_id );
	}

	/**
	 * Whether a post is a member of a group other than its default-language one: its saves copy only what they change.
	 */
	private function is_translation( int $post_id ): bool {
		$translations = $this->manager->get_translations( $post_id );

		return count( $translations ) > 1 && ! $this->is_default_language_post( $post_id, $translations );
	}

	/**
	 * `post_updated`: keep the Sync Fields columns and a changed password of a post as they were before the save.
	 */
	public function note_row_before( mixed $post_id = 0, mixed $post_after = null, mixed $post_before = null ): void {
		if ( $post_before instanceof \WP_Post && ( ! $post_after instanceof \WP_Post || $post_after->post_password !== $post_before->post_password ) ) {
			$key = $this->state_key( $post_before->ID );
			self::cap( self::$passwords_before, $key );
			self::$passwords_before[ $key ] ??= (string) $post_before->post_password;
		}

		if ( $post_before instanceof \WP_Post && 0 === self::$writing && ! PostTranslationManager::is_creating() && ! self::resync_writing( (int) $post_before->ID ) ) {
			$this->make_room( self::$rows_before, $this->state_key( $post_before->ID ) );
			self::keep_row( $post_before );
		}
	}

	/**
	 * Keep a post's Sync Fields columns as the row before a save; the first row kept wins.
	 */
	private static function keep_row( \WP_Post $post ): void {
		$key = get_current_blog_id() . ':' . $post->ID;
		self::cap( self::$rows_before, $key );
		self::$rows_before[ $key ] ??= self::row_values( $post );
	}

	/**
	 * Keep a post's current Sync Fields columns as the row before a save about to update it, for forms whose nonce check, and so
	 * open_person_edit(), comes after core's `post_updated` (Meta Box front end).
	 */
	public static function note_pre_save_row( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( $post instanceof \WP_Post ) {
			self::keep_row( $post );
		}
	}

	/**
	 * The Sync Fields columns of a post, as strings.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, string> Column => value.
	 */
	private static function row_values( \WP_Post $post ): array {
		return [
			'menu_order'     => (string) $post->menu_order,
			'post_date'      => (string) $post->post_date,
			'post_author'    => (string) $post->post_author,
			'post_parent'    => (string) $post->post_parent,
			'comment_status' => (string) $post->comment_status,
			'ping_status'    => (string) $post->ping_status,
		];
	}

	/**
	 * Key for the per-request save state of a post on the current blog.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function state_key( int $post_id ): string {
		return get_current_blog_id() . ':' . $post_id;
	}

	/**
	 * Make room for one more entry of a per-request state array: past DEFERRED_CAP the oldest goes.
	 *
	 * @template T
	 * @param array<string, T> $list State.
	 * @param-out array<string, T> $list
	 */
	private static function cap( array &$list, string $key ): void {
		if ( ! isset( $list[ $key ] ) && count( $list ) >= self::DEFERRED_CAP ) {
			unset( $list[ array_key_first( $list ) ] );
		}
	}

	/**
	 * As cap(), for a list that waiting syncs are judged against: the oldest is judged before it goes.
	 *
	 * @template T
	 * @param array<string, T> $list State.
	 * @param-out array<string, T> $list
	 */
	private function make_room( array &$list, string $key ): void {
		if ( isset( $list[ $key ] ) || count( $list ) < self::DEFERRED_CAP ) {
			return;
		}

		$oldest = (string) array_key_first( $list );
		$this->judge( $oldest );
		unset( $list[ $oldest ] );
	}

	/**
	 * Run what waits for a post now, before anything takes away its ground: the rows it is compared with (make_room()) or
	 * the values of its group (judge_group()). A post still being saved goes on waiting for its later writes.
	 */
	private function judge( string $key ): void {
		if ( ! isset( $this->deferred[ $key ] ) && ! isset( self::$clearing[ $key ] ) ) {
			return;
		}

		$open = isset( $this->open_saves[ $key ] );
		// Columns wait only with the whole save; until then their row before it is still needed.
		$row = isset( $this->deferred[ $key ][''] ) || isset( self::$clearing[ $key ] ) ? null : self::$rows_before[ $key ] ?? null;
		$this->run_deferred( $key );

		if ( $open ) {
			$this->open_saves[ $key ] = true;

			if ( null !== $row ) {
				self::$rows_before[ $key ] = $row;
			}
		}
	}

	/**
	 * Judge what waits for the other posts of a group before one of them is written or synced. No statement while nothing waits.
	 *
	 * @param array<int, string>|null $fields Sync Fields it is about; null: all.
	 */
	private function judge_group( int $post_id, ?array $fields ): void {
		if ( self::$writing > 0 || ( [] === $this->deferred && [] === self::$clearing ) ) {
			return;
		}

		// A job writes many posts of other groups: theirs is asked for only when something waits for the field.
		if ( null !== $fields && [] === self::$clearing
			&& [] === array_filter( $this->deferred, static fn( array $waits ): bool => isset( $waits[''] ) || [] !== array_intersect( $fields, array_keys( $waits ) ) ) ) {
			return;
		}

		foreach ( $this->manager->get_translations( $post_id ) as $member ) {
			$key   = $this->state_key( $member );
			$waits = $this->deferred[ $key ] ?? [];

			if ( $member !== $post_id && ( null === $fields || isset( $waits[''] ) || isset( self::$clearing[ $key ] ) || [] !== array_intersect( $fields, array_keys( $waits ) ) ) ) {
				$this->judge( $key );
			}
		}
	}

	/**
	 * `{add|update|delete}_post_metadata`: judge_group() before core looks at the rows. Hooked once something waits.
	 *
	 * @param mixed $check Returned unchanged.
	 */
	public function judge_before_write( mixed $check = null, mixed $object_id = 0, mixed $meta_key = '' ): mixed {
		if ( is_string( $meta_key ) && is_numeric( $object_id ) && (int) $object_id > 0 && ! SyncMeta::is_never_synced( $meta_key ) ) {
			$this->judge_group( (int) $object_id, [ '_thumbnail_id' === $meta_key ? 'featured_image' : $meta_key ] );
		}

		return $check;
	}

	/**
	 * `{update|delete}_post_metadata_by_mid`: the same for a row written by its id.
	 *
	 * @param mixed $check Returned unchanged.
	 */
	public function judge_before_row_write( mixed $check = null, mixed $meta_id = 0 ): mixed {
		if ( 0 === self::$writing && ( [] !== $this->deferred || [] !== self::$clearing ) && is_numeric( $meta_id ) ) {
			$row = get_metadata_by_mid( 'post', (int) $meta_id );

			if ( is_object( $row ) ) {
				$this->judge_before_write( null, $row->post_id ?? 0, $row->meta_key ?? '' );
			}
		}

		return $check;
	}

	/**
	 * Note a save that changed what the translations' pages may print of the post; its sync cleans their caches.
	 */
	private function note_shown( int $post_id ): void {
		$key = $this->state_key( $post_id );

		// A full list cleans its oldest first; an open save's sync still needs its entry.
		if ( ! isset( self::$shown[ $key ] ) && count( self::$shown ) >= self::DEFERRED_CAP ) {
			$oldest = (string) ( array_key_first( array_diff_key( self::$shown, $this->open_saves ) ) ?? array_key_first( self::$shown ) );
			$this->clean_left( $oldest );
			unset( self::$shown[ $oldest ] );
		}

		self::$shown[ $key ] = true;

		// At the end of the request, once: a change of terms comes in several hooks.
		if ( isset( self::$left[ $key ] ) || isset( self::$equal[ $key ] ) ) {
			$this->hook_shutdown();
		}
	}

	/**
	 * Clean the translations a save left alone when the post's terms changed after it, or in a save that ended early.
	 */
	private function clean_left( string $key ): void {
		$ids = array_merge( self::$left[ $key ] ?? [], ...( self::$equal[ $key ] ?? [] ) );
		unset( self::$left[ $key ], self::$equal[ $key ] );

		if ( [] === $ids ) {
			return;
		}

		[ $blog_id, $post_id ] = array_map( 'intval', explode( ':', $key, 2 ) + [ 0, 0 ] );

		$switched = is_multisite() && $blog_id !== get_current_blog_id();

		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		try {
			$this->leave_equal( $post_id, array_unique( $ids ) );
		} finally {
			unset( self::$shown[ $key ] );

			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * `added_term_relationship`, `deleted_term_relationships`: a post's terms changed, which its URL may contain.
	 */
	public function note_terms_changed( mixed $object_id = 0 ): void {
		$this->note_shown( is_numeric( $object_id ) ? (int) $object_id : 0 );
	}

	/**
	 * Clean the caches of translations a save did not write when it changed what their pages may print, else keep them for
	 * what the save still changes.
	 *
	 * @param array<array-key, int> $ids Post IDs.
	 */
	private function leave_equal( int $post_id, array $ids ): void {
		$key = $this->state_key( $post_id );

		$shown = isset( self::$shown[ $key ] );

		if ( isset( self::$equal[ $key ] ) ) {
			self::$equal[ $key ][ array_key_last( self::$equal[ $key ] ) ] = $shown ? [] : array_values( $ids );
		}

		if ( ! $shown ) {
			return;
		}

		[ $gated, $user ] = $this->write_gate( $post_id );

		foreach ( $ids as $id ) {
			// As a copy: a saver without rights on it reaches no page of it.
			if ( $gated && ( self::SCHEDULE_REFUSED === $user || ! \PerfLocale\Helper::user_can_edit_object( $id, $user ) ) ) {
				continue;
			}

			clean_post_cache( $id );
			$this->cache->flush_object( $id, 'post' );
		}
	}

	/**
	 * Mark a post as being saved.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function open_save( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id <= 0 ) {
			return;
		}

		self::cap( $this->open_saves, $this->state_key( $post_id ) );

		$this->open_saves[ $this->state_key( $post_id ) ] = true;
	}

	/**
	 * Mark a post as being saved from its edit screen; a passed check also marks a person editing it.
	 *
	 * The classic editor writes custom fields right after this check, before wp_update_post().
	 *
	 * @param int|string|mixed $action Nonce action being checked.
	 * @param int|false|mixed  $result Nonce check result: 1 or 2 when valid.
	 * @return void
	 */
	public function open_edit_screen_save( mixed $action = '', mixed $result = false ): void {
		// Bulk actions pass this check before Bulk Edit saves its posts: start the skip count (bulk_skipped()).
		if ( 'bulk-posts' === $action && ( 1 === $result || 2 === $result ) ) {
			self::$bulk_skipped ??= [];
			return;
		}

		if ( is_string( $action ) && str_starts_with( $action, 'update-post_' ) ) {
			$this->open_save( substr( $action, 12 ) );

			if ( 1 === $result || 2 === $result ) {
				self::open_person_edit( substr( $action, 12 ) );
				self::note_person_content( substr( $action, 12 ), is_string( $_POST['content'] ?? null ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The form's own check just passed; only whether the field was sent is read.
				self::note_form_status( (int) substr( $action, 12 ) );
			}
		}
	}

	/**
	 * `rest_request_before_callbacks`: a write signed by the login cookie and REST nonce marks the post it names as edited by a person.
	 *
	 * Application passwords and other API clients mark nothing.
	 *
	 * @param mixed $response Response so far, returned unchanged.
	 * @param mixed $handler  Route handler (unused).
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function open_rest_person_edit( mixed $response = null, mixed $handler = null, mixed $request = null ): mixed {
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request
			|| in_array( $request->get_method(), [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) {
			return $response;
		}

		self::note_rest_status( $handler, $request );

		if ( true !== ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) || ! \PerfLocale\Helper::is_rest_request() ) {
			return $response;
		}

		foreach ( [ 'id', 'post', 'post_id', 'objectID' ] as $param ) {
			self::open_person_edit( $request->get_param( $param ) );
		}

		self::note_person_content( $request->get_param( 'id' ), self::rest_sends_content( $handler, $request ) );

		return $response;
	}

	/**
	 * Note the status fields a posts-endpoint REST write has in its body or query: the ones it carried.
	 *
	 * @param mixed            $handler Route handler.
	 * @param \WP_REST_Request $request Request.
	 * @return void
	 */
	private static function note_rest_status( mixed $handler, \WP_REST_Request $request ): void {
		if ( ! is_array( $handler ) || ! is_array( $handler['callback'] ?? null )
			|| ! ( $handler['callback'][0] ?? null ) instanceof \WP_REST_Posts_Controller ) {
			return;
		}

		$id = $request->get_param( 'id' );

		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return;
		}

		$body    = array_merge( (array) $request->get_query_params(), (array) $request->get_body_params(), (array) $request->get_json_params() );
		$carried = [];

		foreach ( self::STATUS_FIELDS as $field ) {
			if ( array_key_exists( $field, $body ) ) {
				$carried[ $field ] = true;
			}
		}

		self::cap( self::$rest_status, get_current_blog_id() . ':' . (int) $id );

		self::$rest_status[ get_current_blog_id() . ':' . (int) $id ] = $carried;
	}

	/**
	 * Note the status fields the edit form had, after its nonce check and before edit_post() fills 'closed' for a missing
	 * one: those it sent, both with core's Discussion box (`advanced_view`), Comment Status with WooCommerce's box.
	 *
	 * @param int $post_id Post the form saves.
	 * @return void
	 */
	private static function note_form_status( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		$fields = [];

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Called from the form's own passed nonce check; only which fields were sent is read.
		foreach ( self::STATUS_FIELDS as $field ) {
			if ( isset( $_POST[ $field ] ) || isset( $_POST['advanced_view'] )
				|| ( 'comment_status' === $field && isset( $_POST['woocommerce_meta_nonce'] ) && 'product' === get_post_type( $post_id ) ) ) {
				$fields[] = $field;
			}
		}
		// phpcs:enable

		$key = get_current_blog_id() . ':' . $post_id;
		unset( self::$form_status[ $key ] );

		self::cap( self::$form_status, $key );

		self::$form_status[ $key ] = $fields;
	}

	/**
	 * Drop the note of a REST write once its callbacks have run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return void
	 */
	private static function forget_rest_status( \WP_REST_Request $request ): void {
		$id = $request->get_param( 'id' );

		if ( is_numeric( $id ) ) {
			unset( self::$rest_status[ get_current_blog_id() . ':' . (int) $id ] );
		}
	}

	/**
	 * `post_updated`: keep the status fields this save carried (carried_status_fields()) and whether it changed a column
	 * the translations' pages may print, for its sync.
	 *
	 * @param int|mixed           $post_id     Post ID (unused).
	 * @param \WP_Post|mixed|null $post_after  Post after the update.
	 * @param \WP_Post|mixed|null $post_before Post before the update.
	 * @return void
	 */
	public function note_status_carried( mixed $post_id = 0, mixed $post_after = null, mixed $post_before = null ): void {
		unset( $post_id );

		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$key = $this->state_key( (int) $post_after->ID );
		unset( self::$status_carried[ $key ] );

		self::cap( self::$status_carried, $key );

		self::$status_carried[ $key ] = self::carried_status_fields( (int) $post_after->ID, $post_after, $post_before );

		foreach ( self::SHOWN_COLUMNS as $column ) {
			if ( (string) $post_before->$column !== (string) $post_after->$column ) {
				$this->note_shown( (int) $post_after->ID );
				break;
			}
		}
	}

	/**
	 * The status fields a save carried: a REST write's or the edit form's own, every field for Quick Edit, else the
	 * fields it changed, so a value WordPress filled in for a field the form lacked ('closed') is never carried.
	 *
	 * @param int      $post_id Post saved.
	 * @param \WP_Post $after   Post after the save.
	 * @param \WP_Post $before  Post before the save.
	 * @return list<string>
	 */
	private static function carried_status_fields( int $post_id, \WP_Post $after, \WP_Post $before ): array {
		$key = get_current_blog_id() . ':' . $post_id;

		if ( isset( self::$rest_status[ $key ] ) ) {
			return array_keys( self::$rest_status[ $key ] );
		}

		if ( isset( self::$form_status[ $key ] ) ) {
			return self::$form_status[ $key ];
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read after Quick Edit's own nonce check (check_ajax_referer), only to tell which post it saves.
		$action  = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$form_id = isset( $_POST['post_ID'] ) && is_numeric( $_POST['post_ID'] ) ? (int) $_POST['post_ID'] : 0;
		// phpcs:enable

		if ( $form_id === $post_id && 'inline-save' === $action && wp_doing_ajax() ) {
			return self::STATUS_FIELDS;
		}

		$carried = [];

		foreach ( self::STATUS_FIELDS as $field ) {
			if ( (string) $before->$field !== (string) $after->$field ) {
				$carried[] = $field;
			}
		}

		return $carried;
	}

	/**
	 * Mark a post as edited by a person in this request, once an editing form's nonce check for it passed.
	 *
	 * @param int|string|mixed $post_id Post ID.
	 * @return void
	 */
	public static function open_person_edit( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id <= 0 ) {
			return;
		}

		self::cap( self::$person_edits, get_current_blog_id() . ':' . $post_id );

		self::$person_edits[ get_current_blog_id() . ':' . $post_id ] = true;
	}

	/**
	 * Note whether the request that saves a post as a person sends its content; a later request without it takes the note back.
	 *
	 * @param mixed $post_id Post ID.
	 * @param bool  $sent    Whether it does.
	 * @return void
	 */
	private static function note_person_content( mixed $post_id, bool $sent ): void {
		$key = get_current_blog_id() . ':' . ( is_numeric( $post_id ) ? (int) $post_id : 0 );
		unset( self::$person_content[ $key ] );

		if ( ! $sent ) {
			return;
		}

		if ( count( self::$person_content ) >= self::DEFERRED_CAP ) {
			unset( self::$person_content[ array_key_first( self::$person_content ) ] );
		}

		self::$person_content[ $key ] = true;
	}

	/**
	 * Whether a REST write sends the content of its post, as its controller reads it: `content` for core's posts,
	 * `description` for WooCommerce's products.
	 *
	 * @param mixed            $handler Route handler.
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function rest_sends_content( mixed $handler, \WP_REST_Request $request ): bool {
		$controller = is_array( $handler ) && is_array( $handler['callback'] ?? null ) ? $handler['callback'][0] ?? null : null;

		if ( $controller instanceof \WP_REST_Posts_Controller ) {
			$content = $request->get_param( 'content' );

			return is_string( $content ) || ( is_array( $content ) && is_string( $content['raw'] ?? null ) );
		}

		return is_object( $controller ) && is_a( $controller, 'WC_REST_Products_V2_Controller' ) && is_string( $request->get_param( 'description' ) );
	}

	/**
	 * Whether this request sends the content of a post, as the person who saves it (is_person_editing() is asked apart).
	 * Answers yes once: a later write of the post in the request is code's.
	 *
	 * @since 1.0.8.3
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function take_person_content( int $post_id ): bool {
		$key  = get_current_blog_id() . ':' . $post_id;
		$sent = isset( self::$person_content[ $key ] );
		unset( self::$person_content[ $key ] );

		return $sent;
	}

	/**
	 * Whether a logged-in person is editing this post: marked by open_person_edit(), editable by them, not cron.
	 *
	 * WP-CLI, imports, jobs and plain code never pass an editing nonce or a cookie-signed REST write.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_person_editing( int $post_id ): bool {
		return $post_id > 0
			&& isset( self::$person_edits[ get_current_blog_id() . ':' . $post_id ] )
			&& ! wp_doing_cron()
			&& is_user_logged_in()
			&& current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Record a sibling a save of $post_id skipped although the write would have changed one of its values.
	 *
	 * @param int $post_id    Saved post.
	 * @param int $sibling_id Sibling left as it was.
	 * @return void
	 */
	private static function record_skip( int $post_id, int $sibling_id ): void {
		$key = get_current_blog_id() . ':' . $post_id;

		self::cap( self::$skipped, $key );

		self::$skipped[ $key ][ $sibling_id ] = true;

		if ( null !== self::$bulk_skipped ) {
			self::$bulk_skipped[ get_current_blog_id() . ':' . $sibling_id ] = true;
		}
	}

	/**
	 * Count a copy a save of $post_id left alone because the saver may not edit it, for a write service outside Sync
	 * Fields (WooCommerce field sync); the caller has found a value the write would change.
	 *
	 * @param int $post_id    Saved post.
	 * @param int $sibling_id Copy left as it was.
	 * @return void
	 */
	public static function note_rights_skip( int $post_id, int $sibling_id ): void {
		if ( $post_id > 0 && $sibling_id > 0 ) {
			self::record_skip( $post_id, $sibling_id );
		}
	}

	/**
	 * Note a sibling a save of $post_id skipped because the saver may not edit it.
	 *
	 * It counts only when the write would have changed one of its values, judged against the saved post's final
	 * values: while that save is open the sibling waits in its check (run_skip_check()).
	 *
	 * @param int           $post_id           Saved post.
	 * @param int           $sibling_id        Sibling left as it was.
	 * @param string        $lang_slug         The sibling's language slug.
	 * @param array<string> $fields            Fields the save syncs.
	 * @param bool          $is_default_source Whether $post_id is the group's default-language member.
	 * @param array<string> $seed_only         Seed-only meta keys among $fields.
	 * @param bool          $mark              Whether the group's original holds the saved post's values.
	 * @param bool          $mark_saved        Whether the sibling is the group's original, which the save did not reach.
	 * @return void
	 */
	private function note_skip( int $post_id, int $sibling_id, string $lang_slug, array $fields, bool $is_default_source, array $seed_only, bool $mark, bool $mark_saved = false ): void {
		$key = $this->state_key( $post_id );

		if ( isset( self::$skip_checks[ $key ] ) ) {
			$check = self::$skip_checks[ $key ];

			if ( $check['fields'] !== $fields ) {
				$check['fields'] = array_values( array_unique( array_merge( $check['fields'], $fields ) ) );
			}

			if ( $seed_only !== [] && $check['seed'] !== $seed_only ) {
				$check['seed'] = array_values( array_unique( array_merge( $check['seed'], $seed_only ) ) );
			}

			$check['siblings'][ $sibling_id ] = $lang_slug;

			if ( $mark ) {
				$check['mark'][ $sibling_id ] = true;
			}

			if ( $mark_saved ) {
				$check['saved'][ $sibling_id ] = true;
			}

			self::$skip_checks[ $key ] = $check;
			return;
		}

		if ( ! isset( $this->open_saves[ $key ] ) ) {
			if ( $this->sync_fields_to_post( $post_id, $sibling_id, $fields, $lang_slug, $is_default_source, $seed_only, true ) ) {
				self::record_skip( $post_id, $sibling_id );

				if ( $mark ) {
					self::mark_stale( $sibling_id );
				}

				if ( $mark_saved ) {
					self::mark_stale( $post_id );
				}
			}

			return;
		}

		if ( count( self::$skip_checks ) >= self::DEFERRED_CAP ) {
			self::run_skip_check( (string) array_key_first( self::$skip_checks ) );
		}

		self::$skip_checks[ $key ] = [
			'sync'     => $this,
			'fields'   => $fields,
			'default'  => $is_default_source,
			'seed'     => $seed_only,
			'siblings' => [ $sibling_id => $lang_slug ],
			'mark'     => $mark ? [ $sibling_id => true ] : [],
			'saved'    => $mark_saved ? [ $sibling_id => true ] : [],
		];
	}

	/**
	 * Count each sibling a save skipped that a write would have changed, compared on the save's blog.
	 *
	 * Marks counted siblings, or the saved post for an unreached original, stale as noted; reads the post and meta caches
	 * and, with the image synced, its table rows.
	 *
	 * @param string $key State key of the saved post.
	 * @return void
	 */
	private static function run_skip_check( string $key ): void {
		$check = self::$skip_checks[ $key ] ?? null;
		unset( self::$skip_checks[ $key ] );

		[ $blog_id, $post_id ] = array_map( 'intval', explode( ':', $key, 2 ) + [ 0, 0 ] );

		if ( null === $check || $post_id <= 0 ) {
			return;
		}

		$switched = is_multisite() && $blog_id !== get_current_blog_id();

		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		try {
			if ( ! get_post( $post_id ) instanceof \WP_Post ) {
				return;
			}

			foreach ( $check['siblings'] as $sibling_id => $lang_slug ) {
				$mark  = isset( $check['mark'][ $sibling_id ] );
				$saved = isset( $check['saved'][ $sibling_id ] );

				if ( ( $mark || $saved || ! isset( self::$skipped[ $key ][ $sibling_id ] ) )
					&& $check['sync']->sync_fields_to_post( $post_id, $sibling_id, $check['fields'], $lang_slug, $check['default'], $check['seed'], true ) ) {
					self::record_skip( $post_id, $sibling_id );

					if ( $mark ) {
						self::mark_stale( $sibling_id );
					}

					if ( $saved ) {
						self::mark_stale( $post_id );
					}
				}
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * How many siblings the saves of a post in this request skipped where a write would have changed a value.
	 *
	 * Read by the save notices; a save that has not completed is judged as it stands.
	 *
	 * @param int $post_id Saved post.
	 * @return int
	 */
	public static function skipped_siblings( int $post_id ): int {
		$key = get_current_blog_id() . ':' . $post_id;

		if ( isset( self::$skip_checks[ $key ] ) ) {
			self::run_skip_check( $key );
		}

		return count( self::$skipped[ $key ] ?? [] );
	}

	/**
	 * How many translations a Bulk Edit in this request did not reach, each once; null when no bulk action ran.
	 *
	 * @return int|null
	 */
	public static function bulk_skipped(): ?int {
		while ( null !== self::$bulk_skipped && self::$skip_checks !== [] ) {
			self::run_skip_check( (string) array_key_first( self::$skip_checks ) );
		}

		return null === self::$bulk_skipped ? null : count( self::$bulk_skipped );
	}

	/**
	 * `rest_request_after_callbacks`: a core posts-endpoint write answers with `perflocale_sync_skipped` (skipped_siblings()).
	 *
	 * The editor keeps the last answer on the post record, so every save answers, 0 included.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function add_skipped_to_rest_response( mixed $response = null, mixed $handler = null, mixed $request = null ): mixed {
		if ( self::$rest_status !== [] && $request instanceof \WP_REST_Request ) {
			self::forget_rest_status( $request );
		}

		if ( self::$person_content !== [] && $request instanceof \WP_REST_Request ) {
			self::note_person_content( $request->get_param( 'id' ), false );
		}

		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request
			|| ! in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH' ], true )
			|| ! is_array( $handler ) || ! is_array( $handler['callback'] ?? null )
			|| ! ( $handler['callback'][0] ?? null ) instanceof \WP_REST_Posts_Controller ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) || ! isset( $data['id'] ) || ! is_int( $data['id'] ) ) {
			return $response;
		}

		$post_type = get_post_type( $data['id'] );

		if ( false === $post_type || ! in_array( $post_type, $this->settings->get_translatable_post_types(), true ) ) {
			return $response;
		}

		$data['perflocale_sync_skipped'] = self::skipped_siblings( $data['id'] );
		$kept                            = self::kept_fields( $data['id'] );

		// The block editor does not show the answer of its meta-box request: what that one kept is told here, while its note stands.
		if ( null !== self::stale_mark( $data['id'] ) ) {
			$kept += array_fill_keys( $this->standing_notes( $data['id'], false ) ?? [], 'other' );
		}

		$data['perflocale_sync_kept']    = [] === $kept ? [] : \PerfLocale\Admin\MetaBox::kept_sentences( $kept );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * `wp_insert_post_data`: remember the text of a scheduled save of a translatable post (ScheduledPublish::capture()).
	 *
	 * @param mixed $data    Slashed post data.
	 * @param mixed $postarr The save's $postarr: its ID names the post (none: core inserts one).
	 * @return mixed The data, unchanged.
	 */
	public function capture_schedule( mixed $data = [], mixed $postarr = [] ): mixed {
		if ( is_array( $data ) && 'future' === ( $data['post_status'] ?? '' )
			&& in_array( $data['post_type'] ?? '', $this->settings->get_translatable_post_types(), true ) ) {
			ScheduledPublish::capture( $data, is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? max( 0, (int) $postarr['ID'] ) : 0 );
		}

		return $data;
	}

	/**
	 * `transition_post_status`: record who schedules a translatable post, or who saves it still scheduled. Leaving
	 * `future` keeps the record: it covers only that scheduled text, and a later publish needs a scheduled save first.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 * @return void
	 */
	public function note_schedule_change( mixed $new_status = '', mixed $old_status = '', mixed $post = null ): void {
		// wp_publish_post() fires no `post_updated`.
		if ( $new_status !== $old_status && $post instanceof \WP_Post ) {
			$this->note_shown( (int) $post->ID );
		}

		$future = 'future' === $new_status;
		$kept   = $future && 'future' === $old_status;

		if ( ! $future || ! $post instanceof \WP_Post || ( $kept && get_current_user_id() <= 0 )
			|| ! in_array( $post->post_type, $this->settings->get_translatable_post_types(), true ) ) {
			return;
		}

		// Kept scheduled: a saver who may edit it replaces the record (least trusted of writer and actor, L-8944).
		if ( $kept && ! \PerfLocale\Helper::user_can_edit_object( (int) $post->ID ) ) {
			return;
		}

		ScheduledPublish::note( $post, 'new' === $old_status );
	}

	/**
	 * `transition_post_status`: note a scheduled post WordPress publishes without a person (cron, or a visitor's request).
	 *
	 * Only meta written until that publish is complete then travels (sync_on_save()), gated as a save of the user who
	 * scheduled it (scheduled_publish_user()); a write with no editing user is otherwise ungated. A person who may edit the
	 * post, or whom the host refuses it, is gated as that person (saver()); WP-CLI outside cron stays ungated.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post being published.
	 * @return void
	 */
	public function note_scheduled_publish( mixed $new_status = '', mixed $old_status = '', mixed $post = null ): void {
		if ( 'publish' !== $new_status || 'future' !== $old_status || ! $post instanceof \WP_Post ) {
			return;
		}

		if ( ! ScheduledPublish::by_cron( 'future' )
			&& ( ( defined( 'WP_CLI' ) && WP_CLI )
				|| 0 !== \PerfLocale\Util\ObjectPermission::saver( $post->ID ) ) ) {
			return;
		}

		$key = $this->state_key( $post->ID );

		self::cap( self::$scheduled_publishes, $key );

		self::$scheduled_publishes[ $key ] = [
			'author' => (int) $post->post_author,
			'by'     => ScheduledPublish::who( $post ),
			'user'   => null,
			'depth'  => 0,
		];
	}

	/**
	 * The user gating a scheduled publish without a person, 0 for none, SCHEDULE_REFUSED for no sibling; null when
	 * this save is not one. Resolved once per publish.
	 *
	 * @param int $post_id Post being published.
	 * @return int|null
	 */
	private function scheduled_publish_user( int $post_id ): ?int {
		$key   = $this->state_key( $post_id );
		$entry = self::$scheduled_publishes[ $key ] ?? null;

		if ( null === $entry ) {
			return null;
		}

		if ( null !== $entry['user'] ) {
			return $entry['user'];
		}

		$author = $entry['author'];
		$by     = $entry['by'];

		if ( null === $by ) {
			// Either source grant requires sibling checks. A host refusal must never turn a core grant into 0 (ungated).
			$eligible = $author > 0 && ( user_can( $author, 'edit_post', $post_id ) || \PerfLocale\Helper::user_can_edit_object( $post_id, $author ) );
			$default  = $eligible ? $author : 0;
		} else {
			$default = false === $by ? $author : $by;
		}

		/**
		 * Filters the user whose rights gate the Sync Fields of a scheduled post WordPress publishes without a person.
		 *
		 * Meta a plugin writes during the publish and a changed password then reach only the translations this user may
		 * edit (0: every one); nothing else is copied by such a publish. The
		 * filter can only narrow: returning the value it received keeps it; any other return refuses the publish's sync
		 * (reason 'filtered'). A user who is missing or has no role on the site, and an unreadable record, sync
		 * nothing whatever it returns. Runs once per such publish that syncs; a return that is not an integer of 0 or
		 * more keeps the default.
		 *
		 * @hook  perflocale/sync/scheduled_publish_user
		 * @since 1.0.7.1
		 *
		 * @param int $user_id User whose rights gate the publish, 0 for none. Default: the user who scheduled the post,
		 *                     0 when none did. Before 1.0.8.1, the author if core or the host allows editing the post,
		 *                     otherwise 0.
		 * @param int $post_id Post being published.
		 */
		$filtered = self::user_id_or( apply_filters( 'perflocale/sync/scheduled_publish_user', $default, $post_id ), $default );

		// The filter only narrows: another user, or 0 for a recorded user, refuses; it never substitutes rights.
		if ( false === $by ) {
			$user = ScheduledPublish::gate( $post_id, $default, true );
		} elseif ( $filtered !== $default ) {
			$user = ScheduledPublish::gate( $post_id, $filtered, false, 'filtered' );
		} elseif ( $default > 0 && null !== $by ) {
			$user = ScheduledPublish::gate( $post_id, $default, false );
		} else {
			$user = $default;
		}

		$entry['user']                     = $user;
		self::$scheduled_publishes[ $key ] = $entry;

		return $user;
	}

	/**
	 * A filter's return when it is an integer of 0 or more (a user ID, or 0
	 * for none), otherwise the value the filter received.
	 *
	 * @param mixed $value    Filter return.
	 * @param int   $fallback Value the filter received.
	 * @return int
	 */
	private static function user_id_or( mixed $value, int $fallback ): int {
		return is_int( $value ) && $value >= 0 ? $value : $fallback;
	}

	/**
	 * `pre_post_update`: a save inside the publish of a scheduled post without a person.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function count_scheduled_save( mixed $post_id = 0 ): void {
		if ( self::$scheduled_publishes === [] || ! is_numeric( $post_id ) ) {
			return;
		}

		$key = $this->state_key( (int) $post_id );

		if ( isset( self::$scheduled_publishes[ $key ] ) ) {
			++self::$scheduled_publishes[ $key ]['depth'];
		}
	}

	/**
	 * A save inside such a publish is complete, or the publish itself: the entry then goes.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function forget_scheduled_publish( mixed $post_id = 0 ): void {
		if ( self::$scheduled_publishes === [] || ! is_numeric( $post_id ) ) {
			return;
		}

		$key = $this->state_key( (int) $post_id );

		if ( ( self::$scheduled_publishes[ $key ]['depth'] ?? 0 ) > 0 ) {
			--self::$scheduled_publishes[ $key ]['depth'];
		} else {
			unset( self::$scheduled_publishes[ $key ] );
		}
	}

	/**
	 * A post's save is complete: run its clearing sync or the writes that waited for it, then its skip check.
	 */
	public function close_save( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id <= 0 ) {
			return;
		}

		$key = $this->state_key( $post_id );
		unset( $this->open_saves[ $key ] );

		if ( 0 === self::$writing ) {
			$this->run_deferred( $key );
			$this->end_copy_gaps( $post_id );
			unset( self::$rows_before[ $key ], self::$writes_before[ $key ] );
		}

		// REST writes terms and meta after save_post, so after the sync.
		$outer = self::$equal[ $key ] ?? [];
		$equal = array_pop( $outer ) ?? [];

		if ( [] !== $equal && isset( self::$shown[ $key ] ) ) {
			$this->leave_equal( $post_id, $equal );
		} elseif ( [] !== $equal && [] === $outer ) {
			if ( count( self::$left ) >= self::DEFERRED_CAP ) {
				$this->clean_left( (string) array_key_first( self::$left ) );
			}

			self::$left[ $key ] = $equal;
		}

		// Only this save's entry ends. A save of the post it ran in keeps its own, or takes this one: their one deferred sync ran here.
		if ( [] === $outer ) {
			unset( self::$equal[ $key ] );
		} else {
			$last                = array_key_last( $outer );
			$outer[ $last ]      = [] === $outer[ $last ] ? $equal : $outer[ $last ];
			self::$equal[ $key ] = $outer;
		}

		unset( self::$shown[ $key ] );

		if ( isset( self::$skip_checks[ $key ] ) ) {
			self::run_skip_check( $key );
		}
	}

	/**
	 * `wp_after_insert_post`: a changed password of a group's default-language member reaches each translation holding the old one.
	 *
	 * A translation with its own password or a private one is left alone, as is a private source (core empties its
	 * password); the write gate applies. A skipped translation is neither marked stale nor counted: its password never
	 * leaves it. See docs-ai/11-code-rationale.md, "ContentSync: post password".
	 *
	 * @param int|mixed           $post_id     Post ID.
	 * @param \WP_Post|mixed|null $post        Post object after the save.
	 * @param bool|mixed          $update      Whether an existing post was updated.
	 * @param \WP_Post|mixed|null $post_before Post object before the save; null for a new post.
	 * @return void
	 */
	public function sync_password( mixed $post_id = 0, mixed $post = null, mixed $update = false, mixed $post_before = null ): void {
		unset( $post_id, $update );

		if ( ! $post instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$key = $this->state_key( $post->ID );
		$old = self::$passwords_before[ $key ] ?? (string) $post_before->post_password;
		$new = (string) $post->post_password;

		if ( $old === $new ) {
			return;
		}

		unset( self::$passwords_before[ $key ] );

		if ( 'private' === $post->post_status ) {
			return;
		}

		$source_id = (int) $post->ID;

		if ( wp_is_post_revision( $source_id ) || wp_is_post_autosave( $source_id )
			|| \PerfLocale\Translation\BlockTemplateSupport::is_template_type( $post->post_type )
			|| ! in_array( $post->post_type, $this->settings->get_translatable_post_types(), true )
		) {
			return;
		}

		$translations = $this->read_group( $source_id );

		if ( null === $translations ) {
			self::log_missed( sprintf( 'the password of post %d did not reach its translations: their group could not be read.', $source_id ) );

			return;
		}

		// While the default language is unknown a password is still given, as it only closes; a removal is not.
		$gives = '' === self::default_slug() ? '' !== $new : $this->is_default_language_post( $source_id, $translations );

		if ( count( $translations ) < 2 || ! $gives || $this->is_sync_opted_out( $source_id ) ) {
			return;
		}

		$gate = null;

		foreach ( $translations as $translated_id ) {
			$translated_id = (int) $translated_id;

			if ( $translated_id === $source_id || $this->is_sync_opted_out( $translated_id ) ) {
				continue;
			}

			$translation = self::read_post( $translated_id );

			if ( false === $translation ) {
				self::log_missed( sprintf( 'the password of translation %d was not updated: the translation could not be read.', $translated_id ) );
			}

			if ( ! $translation instanceof \WP_Post || (string) $translation->post_password !== $old || 'private' === $translation->post_status ) {
				continue;
			}

			$gate ??= $this->write_gate( $source_id );

			if ( $gate[0] && ( self::SCHEDULE_REFUSED === $gate[1] || ! \PerfLocale\Helper::user_can_edit_object( $translated_id, $gate[1] ) ) ) {
				continue;
			}

			$locked = Lock::acquire( $this->post_lock( $translated_id ), self::LOCK_TTL );

			// The stored row, not this request's older copy: the write puts every other column back as read here. Read twice
			// before giving up: a translation left without the password is not found again. Private or with its own: left alone.
			wp_cache_delete( $translated_id, 'posts' );
			$translation = self::read_post( $translated_id );

			if ( false === $translation ) {
				self::log_missed( sprintf( 'the password of translation %d was not updated: the translation could not be read.', $translated_id ) );
			}

			if ( ! $translation instanceof \WP_Post || (string) $translation->post_password !== $old || 'private' === $translation->post_status ) {
				if ( $locked ) {
					Lock::release( $this->post_lock( $translated_id ) );
				}

				continue;
			}

			$unpin = self::keep_columns( $translation, [ 'post_password' ] );

			try {
				++self::$writing;

				// Slashed input. An empty page_template keeps the stored one: a template missing from the theme stops the save.
				require_once __DIR__ . '/ForeignForm.php';
				$result = ForeignForm::without(
					static fn() => wp_update_post(
						[
							'ID'            => $translated_id,
							'post_password' => wp_slash( $new ),
							'page_template' => '',
						],
						true
					)
				);

				if ( is_wp_error( $result ) ) {
					self::log_missed( sprintf( 'the password of translation %d was not updated: %s', $translated_id, $result->get_error_message() ) );
				}
			} finally {
				$unpin();
				--self::$writing;

				if ( $locked ) {
					Lock::release( $this->post_lock( $translated_id ) );
				}
			}
		}
	}

	/**
	 * Keep every column of a post but $columns and its modified dates as stored in its next wp_update_post() call.
	 *
	 * The update would otherwise run the row through the saver's filters (KSES), reset a draft's date and publish a
	 * past-due scheduled post. The modified dates move so sitemaps, caches and REST modified_after see the change.
	 *
	 * @param \WP_Post           $post    The post as stored.
	 * @param array<int, string> $columns Columns the update writes.
	 * @return \Closure():void Removes the filter.
	 */
	private static function keep_columns( \WP_Post $post, array $columns ): \Closure {
		$stored  = get_object_vars( $post );
		$writes  = array_flip( array_merge( $columns, [ 'post_modified', 'post_modified_gmt' ] ) );
		$post_id = (int) $post->ID;
		$blog    = get_current_blog_id();
		$depth   = SaveScope::depth();
		$applied = false;
		$guards  = [];
		$filter  = static function ( mixed $data, mixed $args ) use ( $stored, $writes, $post_id, $blog, $depth, &$applied, &$guards ): mixed {
			$target = is_array( $args ) ? ( $args['ID'] ?? 0 ) : 0;

			if ( $applied || ! is_array( $data ) || ! is_numeric( $target ) || (int) $target !== $post_id || get_current_blog_id() !== $blog || SaveScope::depth() !== $depth + 1 ) {
				return $data;
			}

			$applied = true;

			foreach ( array_keys( $data ) as $column ) {
				if ( ! isset( $writes[ $column ] ) && array_key_exists( $column, $stored ) ) {
					$data[ $column ] = is_string( $stored[ $column ] ) ? wp_slash( $stored[ $column ] ) : $stored[ $column ];

					// A text column's UPDATE item keeps the row's bytes: an edit committed after the read wins.
					if ( in_array( $column, [ 'post_title', 'post_content', 'post_excerpt' ], true ) ) {
						$guard = SourceBoundWrite::keep_stored( $column, $post_id );
						$guard->arm();

						$guards[] = $guard;
					}
				}
			}

			return $data;
		};
		$hooks   = [ 'wp_insert_post_data', 'wp_insert_attachment_data' ];

		foreach ( $hooks as $hook ) {
			add_filter( $hook, $filter, PHP_INT_MAX, 2 );
		}

		return static function () use ( $hooks, $filter, &$guards ): void {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook, $filter, PHP_INT_MAX );
			}

			foreach ( $guards as $guard ) {
				$guard->disarm();
			}

			$guards = [];
		};
	}

	/**
	 * Mark a post as being permanently deleted; its waiting writes and skip check are dropped.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function open_delete( mixed $post_id = 0 ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id <= 0 ) {
			return;
		}

		$key = $this->state_key( $post_id );
		self::cap( $this->deleting, $key );

		$this->deleting[ $key ] = true;
		unset( $this->deferred[ $key ], self::$skip_checks[ $key ], self::$clearing[ $key ], self::$cleared_marks[ $key ], self::$settled_content[ $key ], self::$form_held[ $key ], self::$rows_before[ $key ], self::$writes_before[ $key ] );

		// Duplicate Post, at 10, clears the original's note when a marked post is deleted: only its real rewrite may do that.
		$this->release_rewrite( $post_id );
	}

	/**
	 * A post's permanent delete is complete.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function close_delete( mixed $post_id = 0 ): void {
		if ( is_numeric( $post_id ) ) {
			unset( $this->deleting[ $this->state_key( (int) $post_id ) ] );
		}
	}

	/**
	 * Hook what a waiting sync needs: the end of the request, and a look before other posts of its group are written.
	 *
	 * @return void
	 */
	private function hook_shutdown(): void {
		if ( ! $this->shutdown_hooked ) {
			add_action( 'shutdown', [ $this, 'flush_deferred' ] );

			// Core's filters before a write: at its actions the row to update is chosen already, and a removal would take it away.
			add_filter( 'add_post_metadata', [ $this, 'judge_before_write' ], 10, 3 );
			add_filter( 'update_post_metadata', [ $this, 'judge_before_write' ], 10, 3 );
			add_filter( 'delete_post_metadata', [ $this, 'judge_before_write' ], 10, 3 );
			add_filter( 'update_post_metadata_by_mid', [ $this, 'judge_before_row_write' ], 10, 2 );
			add_filter( 'delete_post_metadata_by_mid', [ $this, 'judge_before_row_write' ], 10, 2 );

			$this->shutdown_hooked = true;
		}
	}

	/**
	 * Run the deferred and clearing syncs whose save never completed (an insert with `$fire_after_hooks = false`).
	 *
	 * @return void
	 */
	public function flush_deferred(): void {
		while ( self::$clearing !== [] ) {
			$this->run_deferred( (string) array_key_first( self::$clearing ) );
		}

		while ( $this->deferred !== [] ) {
			$this->run_deferred( (string) array_key_first( $this->deferred ) );
		}

		// Writes that no completed save or sync of the post followed.
		foreach ( array_keys( self::$writes_before ) as $key ) {
			$this->run_deferred( $key );
		}

		foreach ( array_keys( self::$shown ) as $key ) {
			$this->clean_left( $key );
		}
	}

	/**
	 * Run one deferred entry now, on the blog it was recorded on and with the rights of the user who saved.
	 */
	private function run_deferred( string $key ): void {
		$clearing = isset( self::$clearing[ $key ] );
		$fields   = $this->deferred[ $key ] ?? [];
		$current  = get_current_user_id();
		$user     = $this->waiting_users[ $key ] ?? $current;
		unset( $this->deferred[ $key ], $this->open_saves[ $key ], $this->waiting_users[ $key ], self::$clearing[ $key ] );

		[ $blog_id, $post_id ] = array_map( 'intval', explode( ':', $key, 2 ) + [ 0, 0 ] );

		if ( ( ! $clearing && $fields === [] && ! isset( self::$writes_before[ $key ] ) ) || $post_id <= 0 ) {
			return;
		}

		$switched = is_multisite() && $blog_id !== get_current_blog_id();

		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		if ( $user !== $current ) {
			wp_set_current_user( $user );
		}

		try {
			$post = self::read_post( $post_id );

			if ( $post instanceof \WP_Post && ( $clearing || [] !== $fields ) ) {
				$this->run_sync( $post_id, $post, $clearing || isset( $fields[''] ) ? null : array_map( 'strval', array_keys( $fields ) ), $clearing );
			}

			$this->end_copy_gaps( $post_id );
		} finally {
			unset( self::$rows_before[ $key ], self::$writes_before[ $key ] );

			if ( $clearing ) {
				unset( self::$cleared_marks[ $key ], self::$settled_content[ $key ], self::$form_held[ $key ] );
			}

			if ( $user !== $current ) {
				wp_set_current_user( $current );
			}

			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The Sync Field a meta key stands for on a post (`featured_image` for `_thumbnail_id`), else null.
	 *
	 * @param string $meta_key Meta key written.
	 * @param int    $post_id  Post ID.
	 * @return string|null
	 */
	private function configured_field_for_meta_key( string $meta_key, int $post_id ): ?string {
		if ( [] === (array) $this->settings->get( 'sync_fields', [] ) || ! SyncMeta::may_sync_meta_key( $meta_key, $this->mirrored_fields( (string) get_post_type( $post_id ), $post_id ) ) ) {
			return null;
		}

		if ( $meta_key === '_thumbnail_id' ) {
			return 'featured_image';
		}

		return $meta_key === 'featured_image' || isset( self::POST_FIELD_MAP[ $meta_key ] ) ? null : $meta_key;
	}

	/**
	 * Meta writes until resume_meta_write_sync() reach no sibling and mark nothing stale; calls nest (DataImporter).
	 *
	 * @return void
	 */
	public static function suspend_meta_write_sync(): void {
		++self::$suspended;
	}

	/**
	 * End one suspend_meta_write_sync().
	 *
	 * @return void
	 */
	public static function resume_meta_write_sync(): void {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Sync one field after a post-meta write that no post save covers: only the featured image and Sync Fields meta keys, mirrored as
	 * a save would write them; seed-only keys wait for the next save. starts_no_sync() names the writes that start nothing.
	 *
	 * @param int|int[]|mixed $meta_ids Meta ID(s) written (unused).
	 */
	public function on_meta_write( mixed $meta_ids = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		// Core passes no post for a delete across all posts: every read
		// mark is dropped.
		if ( self::SYNC_STALE_META === $meta_key ) {
			self::forget_stale_mark( is_numeric( $object_id ) ? (int) $object_id : 0 );
		} elseif ( self::COPY_WARNING_META === $meta_key && is_numeric( $object_id ) ) {
			unset( self::$unwarned[ $this->state_key( (int) $object_id ) ] );
		}

		if ( self::$writing > 0 || self::$suspended > 0 || ! is_string( $meta_key ) || ! is_numeric( $object_id ) || (int) $object_id <= 0 ) {
			return;
		}

		$post_id = (int) $object_id;

		// First: a page view asks no site callback for its fields.
		if ( $this->starts_no_sync( $post_id ) ) {
			return;
		}

		if ( \PerfLocale\Helper::SEO_EXCLUDE_META === $meta_key ) {
			$this->note_shown( $post_id );
		}

		$key   = $this->state_key( $post_id );
		$field = $this->configured_field_for_meta_key( $meta_key, $post_id );

		if ( null === $field ) {
			return;
		}

		// Outside a save a removal waits for the request's end: code that replaces rows deletes them first. So does a write of
		// Pods inside its own save: the rows come one by one and its table last.
		if ( isset( $this->open_saves[ $key ] ) || isset( $this->deferred[ $key ][ $field ] ) || 'deleted_post_meta' === current_action()
			|| ( function_exists( 'pods_no_conflict_check' ) && pods_no_conflict_check( 'post' ) ) ) {
			$this->defer( $key, $field );

			return;
		}

		$post = self::read_post( $post_id );

		if ( $post instanceof \WP_Post ) {
			$this->run_sync( $post_id, $post, [ $field ] );
		}

		unset( self::$writes_before[ $key ][ $field ] );
	}

	/**
	 * Keep a sync until its post's save is complete: of one field a meta write changed, or with '' of the whole save.
	 */
	private function defer( string $key, string $field ): void {
		$this->make_room( $this->deferred, $key );

		$this->deferred[ $key ][ $field ] = true;
		$this->waiting_users[ $key ]    ??= get_current_user_id();
		$this->hook_shutdown();
	}

	/**
	 * Build the lock name for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function post_lock( int $post_id ): string {
		return 'contentsync_post_' . $post_id;
	}

	/**
	 * Build the lock name for a term.
	 *
	 * @param int $term_id Term ID.
	 * @return string
	 */
	private function term_lock( int $term_id ): string {
		return 'contentsync_term_' . $term_id;
	}

	/**
	 * Take a post's lock for a translation's changes; a person's save waits for a short one (may_wait()). The original's save
	 * never waits, so two saves cannot block each other.
	 *
	 * @param array<int, string> $fields Sync Fields the save of $post_id changed.
	 * @param bool               $waited Set to true when another request had held the lock.
	 * @return array<int, string>|null The fields that still hold what this save wrote; null without the lock.
	 */
	private function lock_waiting( int $locked_id, int $post_id, array $fields, bool &$waited = false ): ?array {
		$name = $this->post_lock( $locked_id );

		if ( Lock::acquire( $name, self::LOCK_TTL ) ) {
			return $fields;
		}

		$wrote  = array_map( static fn( string $field ): ?string => self::fingerprint( $post_id, $field ), array_combine( $fields, $fields ) );
		$waited = $this->may_wait( $post_id, $name ) && Lock::acquire_within( $name, self::LOCK_TTL, self::$wait_left );

		if ( ! $waited ) {
			return null;
		}

		clean_post_cache( $post_id );
		clean_post_cache( $locked_id );

		return array_values( array_filter( $fields, static fn( string $field ): bool => null !== $wrote[ $field ] && self::fingerprint( $post_id, $field ) === $wrote[ $field ] ) );
	}

	/**
	 * Whether a save may wait for a held lock: a person's own save, no autosave, job, import or checkout, and only for another
	 * request's lock up to two seconds old: an older one belongs to a long job or a crashed request.
	 */
	private function may_wait( int $post_id, string $name ): bool {
		[ $gated, $gate_user ] = $this->write_gate( $post_id );

		if ( ! $gated || self::SCHEDULE_REFUSED === $gate_user || self::$writing > 0 || self::$suspended > 0 || null !== Lock::row( $name )
			|| ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return false;
		}

		$left = Lock::remaining( $name );

		return null !== $left && ( 0 === $left || $left >= self::LOCK_TTL - 2 ) && ! \PerfLocale\Admin\ImportLock::running();
	}

	/**
	 * See SyncMeta::SYNC_OPTOUT_META.
	 */
	public const SYNC_OPTOUT_META = SyncMeta::SYNC_OPTOUT_META;

	/**
	 * See SyncMeta::SEED_CLEARED_META.
	 */
	public const SEED_CLEARED_META = SyncMeta::SEED_CLEARED_META;

	/**
	 * See SyncMeta::SYNC_STALE_META.
	 */
	public const SYNC_STALE_META = SyncMeta::SYNC_STALE_META;

	/**
	 * The copy warning of a post "+ Create" made: entries with the step and the keys, or the rows by key, it left out.
	 */
	private const COPY_WARNING_META = '_perflocale_meta_copy_errors';

	/**
	 * See SyncMeta::SYNC_HELD_META.
	 */
	public const SYNC_HELD_META = SyncMeta::SYNC_HELD_META;

	/**
	 * Name of the block editor meta-box form field that carries the stale
	 * mark the form was rendered under (render_held_field()).
	 */
	private const HELD_FIELD = 'perflocale_sync_held';

	/**
	 * Hash algorithm of the held-values row's values (held_value()), stored
	 * with each value as its label.
	 */
	private const HELD_HASH = 'sha256';

	/**
	 * Whether a post is opted out of cross-language content sync.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_sync_opted_out( int $post_id ): bool {
		return get_post_meta( $post_id, self::SYNC_OPTOUT_META, true ) === 'yes';
	}

	/**
	 * The link status a post's stale mark (SYNC_STALE_META) restores, or null
	 * when the post is not marked (stale_mark()).
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private static function stale_restore( int $post_id ): ?string {
		$mark = self::stale_mark( $post_id );

		return null === $mark ? null : $mark['status'];
	}

	/**
	 * A post's stale mark, or null when unmarked; read once per request from the post's meta cache, then from $stale_marks.
	 *
	 * @return StaleMark|null
	 */
	private static function stale_mark( int $post_id ): ?array {
		$key = get_current_blog_id() . ':' . $post_id;

		if ( array_key_exists( $key, self::$stale_marks ) ) {
			return self::$stale_marks[ $key ];
		}

		self::cap( self::$stale_marks, $key );

		self::$stale_marks[ $key ] = self::read_stale_mark( $post_id );

		return self::$stale_marks[ $key ];
	}

	/**
	 * Drop a post's read stale mark on the current blog, or every read mark for post 0.
	 *
	 * @param int $post_id Post ID, 0 for every post.
	 * @return void
	 */
	private static function forget_stale_mark( int $post_id ): void {
		if ( $post_id > 0 ) {
			unset( self::$stale_marks[ get_current_blog_id() . ':' . $post_id ] );
		} else {
			self::$stale_marks = [];
		}
	}

	/**
	 * `clean_post_cache`: a post whose caches core drops reads its stale mark again.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public function forget_cleaned_post( mixed $post_id = 0 ): void {
		if ( self::$stale_marks !== [] && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			self::forget_stale_mark( (int) $post_id );
		}
	}

	/**
	 * A post's stale mark as its meta cache holds it.
	 *
	 * A loaded cache is read directly: the key is private, so no `get_post_metadata` filter needs to run for it.
	 *
	 * @param int $post_id Post ID.
	 * @return StaleMark|null
	 */
	private static function read_stale_mark( int $post_id ): ?array {
		$meta = wp_cache_get( $post_id, 'post_meta' );

		if ( is_array( $meta ) ) {
			$rows = $meta[ self::SYNC_STALE_META ] ?? [];
			$rows = is_array( $rows ) ? array_map( static fn( $row ) => is_string( $row ) ? maybe_unserialize( $row ) : $row, $rows ) : [];
		} else {
			$rows = get_post_meta( $post_id, self::SYNC_STALE_META, false );
		}

		if ( ! is_array( $rows ) || $rows === [] ) {
			return null;
		}

		return self::parse_stale_mark( reset( $rows ) );
	}

	/**
	 * Whether the stale mark's row is stored, past the meta cache: core caches a failed meta read as "no meta".
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null Null when the read failed.
	 */
	private static function stale_mark_stored( int $post_id ): ?bool {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The mark's row itself, past the meta cache.
		$rows = $wpdb->query( (string) $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s LIMIT 1', $wpdb->postmeta, $post_id, self::SYNC_STALE_META ) );

		return is_int( $rows ) ? $rows > 0 : null;
	}

	/**
	 * A stale mark's stored value in the form stale_mark() returns. Up to 1.0.8.2 `pending` holds names without `values`.
	 *
	 * @return StaleMark
	 */
	private static function parse_stale_mark( mixed $mark ): array {
		$status = is_array( $mark ) ? ( $mark['status'] ?? '' ) : $mark;
		$at     = is_array( $mark ) ? ( $mark['at'] ?? '' ) : '';
		$names  = is_array( $mark ) && is_array( $mark['pending'] ?? null ) ? $mark['pending'] : [];
		$values = is_array( $mark ) && is_array( $mark['values'] ?? null ) ? $mark['values'] : [];
		$notes  = [];

		foreach ( $names as $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$pair           = $values[ $name ] ?? null;
				$notes[ $name ] = is_array( $pair ) && is_string( $pair[0] ?? null ) && is_string( $pair[1] ?? null ) ? [ $pair[0], $pair[1] ] : [ '', '' ];
			}
		}

		return [
			'status'     => is_string( $status ) ? $status : '',
			'at'         => is_string( $at ) ? $at : '',
			'notes'      => $notes,
			'notes_only' => is_array( $mark ) && true === ( $mark['notes_only'] ?? null ),
		];
	}

	/**
	 * A post's rows of one of the plugin's own keys past the meta cache, meta_id => stored value, oldest first; the key is
	 * compared exactly, which the database need not do.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return array<int, string> None also when the read failed.
	 * @phpstan-impure
	 */
	private static function own_rows( int $post_id, string $key ): array {
		require_once __DIR__ . '/MirrorRows.php';

		return MirrorRows::rows( $post_id, $key ) ?? [];
	}

	/**
	 * Add a post's stale mark unless it has one (own_rows()).
	 *
	 * Of two requests adding at once the lowest row stays: the other sees it after its own write and takes that back.
	 *
	 * @param int                                                  $post_id Post ID.
	 * @param array{status: string, at: string, notes_only?: true} $mark    Mark.
	 * @return void
	 */
	private static function add_stale_mark( int $post_id, array $mark ): void {
		if ( [] !== self::own_rows( $post_id, self::SYNC_STALE_META ) ) {
			return;
		}

		$mid   = add_post_meta( $post_id, self::SYNC_STALE_META, $mark );
		$first = array_key_first( self::own_rows( $post_id, self::SYNC_STALE_META ) );

		if ( is_int( $mid ) && null !== $first && $first < $mid ) {
			delete_metadata_by_mid( 'post', $mid );
		}
	}

	/**
	 * Put a post's held-values row in place of the ones it has (own_rows()); null only removes them.
	 *
	 * @param int                                                     $post_id Post ID.
	 * @param array{mark: string, values: array<string, string>}|null $row     Row.
	 * @return void
	 */
	private static function replace_held_row( int $post_id, ?array $row ): void {
		$old = self::own_rows( $post_id, self::SYNC_HELD_META );

		if ( null !== $row && ! add_post_meta( $post_id, self::SYNC_HELD_META, $row ) ) {
			return;
		}

		foreach ( array_keys( $old ) as $mid ) {
			delete_metadata_by_mid( 'post', $mid );
		}
	}

	/**
	 * Set the link status and write time a post's stale mark stores, keeping its notes; never adds a mark.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $status  Link status the mark restores.
	 * @param string $at      Link write time the mark was set at, '' when not known.
	 * @return void
	 */
	private static function write_stale_mark( int $post_id, string $status, string $at ): void {
		self::change_stale_mark(
			$post_id,
			static function ( array $mark ) use ( $status, $at ): ?array {
				if ( $status === $mark['status'] && $at === $mark['at'] ) {
					return null;
				}

				$mark['status'] = $status;
				$mark['at']     = $at;

				return $mark;
			}
		);
	}

	/**
	 * Change a post's stale mark with a compare-and-set on its row; one that another request changed in between is read and
	 * transformed again. Nothing is inserted, so a cleared mark stays cleared.
	 * See docs-ai/11-code-rationale.md, "ContentSync: stale mark compare-and-set".
	 *
	 * @phpstan-param callable(StaleMark): (StaleMark|null) $transform Given the mark as read; null when nothing is to change.
	 * @return bool True once the row holds the changed mark or nothing had to change; false otherwise.
	 */
	private static function change_stale_mark( int $post_id, callable $transform ): bool {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$done   = false;
		$missed = null;

		for ( $round = 0; $round < self::STALE_MARK_ROUNDS; $round++ ) {
			$rows = self::own_rows( $post_id, self::SYNC_STALE_META );

			if ( [] === $rows ) {
				break;
			}

			$meta_id = array_key_first( $rows );
			$read    = $rows[ $meta_id ];

			// The last write missed a row that did not change since: the
			// compare-and-set cannot match it.
			if ( [ $meta_id, $read ] === $missed ) {
				break;
			}

			$after = $transform( self::parse_stale_mark( maybe_unserialize( $read ) ) );

			if ( null === $after ) {
				$done = true;
				break;
			}

			$mark = [
				'status' => $after['status'],
				'at'     => $after['at'],
			];

			if ( [] !== $after['notes'] ) {
				$mark['pending'] = array_map( 'strval', array_keys( $after['notes'] ) );
				$values          = array_filter( $after['notes'], static fn( array $pair ): bool => [ '', '' ] !== $pair );

				if ( [] !== $values ) {
					$mark['values'] = $values;
				}
			}

			if ( $after['notes_only'] ) {
				$mark['notes_only'] = true;
			}

			$value = maybe_serialize( $mark );

			if ( $value === $read ) {
				$done = true;
				break;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set write of the mark; the post's meta cache is dropped below.
			$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->postmeta, $value, $meta_id, $read ) ?? '' );

			if ( 1 === $affected ) {
				$done = true;
				wp_cache_set_posts_last_changed();
				break;
			}

			if ( 0 !== $affected ) {
				break;
			}

			$missed = [ $meta_id, $read ];
		}

		wp_cache_delete( $post_id, 'post_meta' );
		self::forget_stale_mark( $post_id );

		return $done;
	}

	/**
	 * A post's own translation link (its language id, stored status and
	 * write time), from the group's cached links; null when it has none.
	 *
	 * @param int $post_id Post ID.
	 * @return array{language_id: int, status: string, updated_at: string}|null
	 */
	private static function own_link( int $post_id ): ?array {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'group_repo' ) ) {
			return null;
		}

		foreach ( $plugin->group_repo()->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
			$object_id = is_object( $link ) ? ( $link->object_id ?? null ) : null;

			if ( is_numeric( $object_id ) && (int) $object_id === $post_id ) {
				$language_id = $link->language_id ?? null;
				$status      = $link->status ?? null;
				$updated_at  = $link->updated_at ?? null;

				return [
					'language_id' => is_numeric( $language_id ) ? (int) $language_id : 0,
					'status'      => is_string( $status ) ? $status : '',
					'updated_at'  => is_string( $updated_at ) ? $updated_at : '',
				];
			}
		}

		return null;
	}

	/**
	 * `perflocale/resync/source_changed` (reason `sync_fields`) for a translation this request just marked Outdated.
	 *
	 * @param int $post_id The translation marked.
	 * @return void
	 */
	private static function announce_stale( int $post_id ): void {
		if ( has_action( 'perflocale/resync/source_changed' ) ) {
			\PerfLocale\Resync\SourceChange::fire_for_translation( $post_id, 'sync_fields' );
		}
	}

	/**
	 * Mark a translation stale and set its link to "needs update"; the mark stores the status read and the new write time.
	 *
	 * The link write is a compare-and-set on the cached status: a content flag that landed first stays and the mark stores it; a link
	 * that keeps changing gets "needs update" and the mark restores nothing.
	 *
	 * @param bool $ends Whether the mark ends by itself (`notes_only`); one that also stands for more does not.
	 */
	private static function mark_stale( int $post_id, bool $ends = false ): void {
		$mark = self::stale_mark( $post_id );

		if ( null !== $mark ) {
			if ( ! $ends && $mark['notes_only'] ) {
				self::change_stale_mark( $post_id, static fn( array $live ): array => [ 'notes_only' => false ] + $live );
			}

			return;
		}

		$link = self::own_link( $post_id );

		if ( null === $link ) {
			return;
		}

		// The held-values row of a mark cleared earlier serves no form once
		// the post is marked again: its next clearing save writes its own.
		if ( [] !== get_post_meta( $post_id, self::SYNC_HELD_META, false ) ) {
			self::replace_held_row( $post_id, null );
		}

		$needs   = \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value;
		$status  = $link['status'];
		$lang_id = $link['language_id'];
		$repo    = \PerfLocale\Plugin::get_instance()->group_repo();
		$only    = $ends ? [ 'notes_only' => true ] : [];

		if ( $needs === $status ) {
			self::add_stale_mark(
				$post_id,
				[
					'status' => $needs,
					'at'     => $link['updated_at'],
				] + $only
			);
			self::forget_stale_mark( $post_id );
			return;
		}

		$at = current_time( 'mysql' );

		self::add_stale_mark(
			$post_id,
			[
				'status' => $status,
				'at'     => $at,
			] + $only
		);
		self::forget_stale_mark( $post_id );

		if ( $repo->update_link_status( $post_id, $lang_id, $needs, '', \PerfLocale\Enum\ObjectType::Post, $status ) ) {
			// The write stamps the link with the current time. When the
			// second turned over meanwhile, the stamp is read from the row.
			if ( current_time( 'mysql' ) !== $at ) {
				$live = $repo->get_link_state( $post_id, $lang_id, \PerfLocale\Enum\ObjectType::Post );
				self::write_stale_mark( $post_id, $status, null !== $live && $needs === $live['status'] ? $live['updated_at'] : '' );
			}

			self::announce_stale( $post_id );

			return;
		}

		$live = $repo->get_link_state( $post_id, $lang_id, \PerfLocale\Enum\ObjectType::Post );

		if ( null === $live ) {
			self::delete_stale_mark( $post_id, true );
			return;
		}

		if ( $needs === $live['status'] ) {
			self::write_stale_mark( $post_id, $needs, $live['updated_at'] );
			return;
		}

		if ( $repo->update_link_status( $post_id, $lang_id, $needs, '', \PerfLocale\Enum\ObjectType::Post, $live['status'] ) ) {
			$written = $repo->get_link_state( $post_id, $lang_id, \PerfLocale\Enum\ObjectType::Post );
			self::write_stale_mark( $post_id, $live['status'], null !== $written && $needs === $written['status'] ? $written['updated_at'] : '' );
			self::announce_stale( $post_id );
			return;
		}

		self::write_stale_mark( $post_id, $needs, '' );
		$repo->update_link_status( $post_id, $lang_id, $needs, '', \PerfLocale\Enum\ObjectType::Post );
	}

	/**
	 * Clear a post's stale mark and restore its link's stored status, when this call deleted the row and the link still holds the
	 * mark's write time (a content change of the original since then keeps "needs update").
	 *
	 * @param StaleMark $mark      The post's stale mark.
	 * @param bool      $notes_too Whether a mark with notes goes too; otherwise it stays, for its notes only.
	 * @return bool Whether the post is no longer marked.
	 */
	private static function clear_stale( int $post_id, array $mark, bool $notes_too = false ): bool {
		$deleted = self::delete_stale_mark( $post_id, $notes_too );

		if ( null !== self::stale_mark( $post_id ) ) {
			self::change_stale_mark( $post_id, static fn( array $live ): array => [ 'notes_only' => [] !== $live['notes'] ] + $live );

			return false;
		}

		$needs   = \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value;
		$restore = $mark['status'];

		if ( ! $deleted || $needs === $restore || '' === $mark['at'] || null === \PerfLocale\Enum\TranslationStatus::tryFrom( $restore ) ) {
			return true;
		}

		$link = self::own_link( $post_id );

		if ( null !== $link ) {
			\PerfLocale\Plugin::get_instance()->group_repo()->update_link_status( $post_id, $link['language_id'], $restore, '', \PerfLocale\Enum\ObjectType::Post, $needs, $mark['at'] );
		}

		return true;
	}

	/**
	 * Delete a post's stale mark rows with a compare-and-set on each row. A row changed in between is read again: one that got a
	 * note stays ($notes_too: goes too), and so does one still changing when the rounds run out. True when a row was deleted.
	 * See docs-ai/11-code-rationale.md, "ContentSync: stale mark compare-and-set".
	 */
	private static function delete_stale_mark( int $post_id, bool $notes_too = false ): bool {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$deleted = false;
		$missed  = [];

		for ( $round = 0; $round < self::STALE_MARK_ROUNDS; $round++ ) {
			$unchanged = $missed;
			$missed    = [];

			foreach ( self::own_rows( $post_id, self::SYNC_STALE_META ) as $meta_id => $read ) {
				if ( ! $notes_too && [] !== self::parse_stale_mark( maybe_unserialize( $read ) )['notes'] ) {
					continue;
				}

				if ( ( $unchanged[ $meta_id ] ?? null ) === $read ) {
					// The last delete missed this row and it did not change
					// since: the compare-and-set cannot match it.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row by meta_id, holding the value read; the post's meta cache is dropped below.
					$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d', $wpdb->postmeta, $meta_id ) ?? '' );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set delete of the mark; the post's meta cache is dropped below.
					$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->postmeta, $meta_id, $read ) ?? '' );
				}

				if ( 1 === $affected ) {
					$deleted = true;
				} elseif ( 0 === $affected ) {
					$missed[ $meta_id ] = $read;
				}
			}

			if ( [] === $missed ) {
				break;
			}
		}

		wp_cache_delete( $post_id, 'post_meta' );
		self::forget_stale_mark( $post_id );

		if ( $deleted ) {
			wp_cache_set_posts_last_changed();
		}

		return $deleted;
	}

	/**
	 * Clear the stale mark a person's save clears (clear_stale()). A content change by the same save then settles the link as on any
	 * changed translation: "needs update" becomes published (ContentChangeDetector).
	 */
	private static function settle_stale_mark( int $post_id, bool $notes_too = true ): void {
		$key  = get_current_blog_id() . ':' . $post_id;
		$mark = self::$cleared_marks[ $key ] ?? null;

		if ( null === $mark || ! self::clear_stale( $post_id, $mark, $notes_too ) || ! isset( self::$settled_content[ $key ] ) ) {
			return;
		}

		unset( self::$settled_content[ $key ] );

		$link = self::own_link( $post_id );

		if ( null !== $link ) {
			\PerfLocale\Plugin::get_instance()->group_repo()->update_link_status( $post_id, $link['language_id'], self::settled_status( $post_id ), '', \PerfLocale\Enum\ObjectType::Post, \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value );
		}
	}

	/**
	 * A Sync Field's stored value on a post as a hash (MirrorRows::hash()), null when the read failed.
	 */
	private static function fingerprint( int $post_id, string $field ): ?string {
		require_once __DIR__ . '/MirrorRows.php';

		if ( isset( self::POST_FIELD_MAP[ $field ] ) ) {
			$post = get_post( $post_id );
			$rows = $post instanceof \WP_Post ? [ self::row_values( $post )[ self::POST_FIELD_MAP[ $field ] ] ] : null;
		} else {
			$rows = MirrorRows::rows( $post_id, 'featured_image' === $field ? '_thumbnail_id' : $field );
		}

		return null === $rows ? null : MirrorRows::hash( $rows );
	}

	/**
	 * Whether a target holds the source's rows already. One empty row still clears the target's.
	 *
	 * @param array<mixed> $target Rows of the target.
	 * @param array<mixed> $source Rows of the source.
	 */
	private static function same_rows( array $target, array $source ): bool {
		return array_map( 'maybe_serialize', $target ) === array_map( 'maybe_serialize', $source ) && ( [] === $target || [ '' ] !== $source );
	}

	/**
	 * Whether a repeating field that holds a seed-only key has other rows on the target, or leaves out rows the target does not:
	 * a marked original's first copy would not fit there. A container that is seed-only itself is not asked.
	 *
	 * @param array<string, bool> $seeds   Seed-only keys, as keys.
	 * @param array<int, string>  $written Keys this sync wrote to the target: what such a field leaves out follows it.
	 */
	private static function structure_differs( int $source_id, int $target_id, string $key, array $seeds, array $written ): bool {
		require_once __DIR__ . '/MirrorRows.php';
		preg_match_all( '/_(?=\d+_)/', $key, $ends, PREG_OFFSET_CAPTURE );

		foreach ( $ends[0] as [ , $end ] ) {
			$field = substr( $key, 0, $end );
			$left  = static fn( int $id ): array => array_filter( \PerfLocale\Admin\Typed::arr( \PerfLocale\Admin\Typed::arr( get_post_meta( $id, MirrorRows::layout_key( $field ), true ) )['disabled'] ?? null ), 'is_scalar' );

			if ( ! isset( $seeds[ $field ] ) && ( ! self::same_rows( (array) get_post_meta( $target_id, $field, false ), (array) get_post_meta( $source_id, $field, false ) )
				|| ( ! in_array( $field, $written, true ) && [] !== array_diff( $left( $source_id ), $left( $target_id ) ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fields a post's mark notes and nobody may overwrite now: neither side changed since, or one cannot be read. All,
	 * while the original is unknown or takes no part. A note without hashes (1.0.8.2) gets today's.
	 *
	 * @param bool $settle Whether to drop the other notes from the mark (under the post's lock).
	 * @return array<int, string>|null Null when the mark cannot be read.
	 */
	private function standing_notes( int $post_id, bool $settle ): ?array {
		require_once __DIR__ . '/MirrorRows.php';
		$rows = MirrorRows::rows( $post_id, self::SYNC_STALE_META );

		if ( null === $rows ) {
			return null;
		}

		$mark  = [] === $rows ? null : self::parse_stale_mark( maybe_unserialize( reset( $rows ) ) );
		$read  = $mark['notes'] ?? [];
		$notes = $read;
		$first = [] === $read ? 0 : $this->default_member( $this->manager->get_translations( $post_id ) );
		$key   = $this->state_key( $post_id );

		// Another request may have written a noted column since this one read the post.
		if ( $settle && [] !== $read ) {
			array_map( 'clean_post_cache', array_filter( [ $post_id, $first ] ) );
		}

		self::cap( self::$stale_marks, $key );
		self::$stale_marks[ $key ] = $mark;

		if ( [] === $read ) {
			return [];
		}

		// A field that is synced no more is nobody's to overwrite: its note ends.
		$notes = array_intersect_key( $notes, array_flip( $this->mirrored_fields( (string) get_post_type( $post_id ), $post_id ) ) );

		foreach ( $first === $post_id || $this->usable_original( $post_id ) > 0 ? array_intersect_key( $read, $notes ) : [] as $field => $note ) {
			$now = [ self::fingerprint( $post_id, (string) $field ), self::fingerprint( $first, (string) $field ) ];

			// A failed read says nothing, two of them are not equal values: the note stands.
			if ( in_array( null, $now, true ) ) {
				continue;
			}

			if ( $now[0] === $now[1] || ! in_array( $note, [ $now, [ '', '' ] ], true ) ) {
				unset( $notes[ $field ] );
			} else {
				$notes[ $field ] = $now;
			}
		}

		if ( $settle && $notes !== $read ) {
			// A note another request wrote meanwhile stays.
			self::change_stale_mark( $post_id, static fn( array $live ): array => [ 'notes' => array_filter( $live['notes'], static fn( array $note, string $field ): bool => ( $read[ $field ] ?? null ) !== $note, ARRAY_FILTER_USE_BOTH ) + $notes ] + $live );
		}

		return array_map( 'strval', array_keys( $notes ) );
	}

	/**
	 * Mark a translation Outdated and note fields whose change did not reach the original: both values stay.
	 *
	 * @param array<string, string> $fields Sync Field => why, as in $kept.
	 */
	private function note_fields( int $post_id, array $fields, bool $again = true ): void {
		$original = [] === $fields ? 0 : $this->usable_original( $post_id );
		$notes    = [];

		// Page Parent and Publish Date never leave a translation.
		foreach ( $original > 0 ? array_diff_key( $fields, [ 'post_parent' => 1, 'post_date' => 1 ] ) : [] as $field => $why ) {
			$field = (string) $field;
			$note  = [ self::fingerprint( $post_id, $field ) ?? '', self::fingerprint( $original, $field ) ?? '' ];

			if ( $note[0] !== $note[1] || '' === $note[0] ) {
				$notes[ $field ] = in_array( '', $note, true ) ? [ '', '' ] : $note;

				self::$kept[ $this->state_key( $post_id ) ][ $field ] = $why;
			}
		}

		if ( [] === $notes ) {
			return;
		}

		self::mark_stale( $post_id, true );

		if ( ! self::change_stale_mark( $post_id, static fn( array $mark ): array => [ 'notes' => array_replace( $mark['notes'], $notes ) ] + $mark ) && $again && null === self::stale_mark( $post_id ) ) {
			// Another request cleared the mark meanwhile, and may have replaced a value.
			clean_post_cache( $post_id );
			$this->note_fields( $post_id, $fields, false );
		}
	}

	/**
	 * Whether a translation's rows still hold one from before a change while its mark says something of the field was
	 * refused: a row beside it is no change of that one, so an empty post gets neither.
	 *
	 * @param list<array<int, string>> $befores Its earlier rows, as for MirrorRows::put().
	 * @param array<array-key, mixed>  $values  Its rows now.
	 */
	private function beside_refused( int $post_id, string $field, array $befores, array $values ): bool {
		$mark = self::$cleared_marks[ $this->state_key( $post_id ) ] ?? self::stale_mark( $post_id );

		return null !== $mark && ( ! $mark['notes_only'] || isset( $mark['notes'][ $field ] ) )
			&& [] !== array_filter( array_intersect( array_merge( ...$befores ), MirrorRows::stored( $values ) ), static fn( string $row ): bool => ! MirrorRows::is_blank( $row ) );
	}

	/**
	 * What saves of a post in this request did not copy, for the save notice ($kept).
	 *
	 * @return array<string, string>
	 */
	public static function kept_fields( int $post_id ): array {
		return self::$kept[ get_current_blog_id() . ':' . $post_id ] ?? [];
	}

	/**
	 * Bring a translation's sign in line with the original's values: a mark that stands for nothing else (`notes_only`) ends
	 * once they are here, an unmarked post is marked while they are not. Status fields travel only when carried: left out.
	 */
	private function settle_mark( int $post_id, string $slug ): void {
		$fields   = array_diff( $this->mirrored_fields( (string) get_post_type( $post_id ), $post_id ), self::STATUS_FIELDS );
		$original = [] === $fields ? 0 : $this->usable_original( $post_id );

		if ( $original <= 0 || [] !== $this->standing_notes( $post_id, false ) ) {
			return;
		}

		$mark = self::stale_mark( $post_id );

		if ( null !== $mark && ! $mark['notes_only'] ) {
			return;
		}

		if ( $this->differs( $original, $post_id, $fields, $slug, true ) ) {
			self::mark_stale( $post_id, true );
		} elseif ( null !== $mark ) {
			// Only now the notes that no longer stand go: until then a save of the post takes their fields.
			$this->standing_notes( $post_id, true );
			self::clear_stale( $post_id, $mark );
		}
	}

	/**
	 * The group's original when a post can copy to it: another post that takes part in the sync. Else 0.
	 */
	private function usable_original( int $post_id ): int {
		$original = $this->default_member( $this->manager->get_translations( $post_id ) );

		return $original !== $post_id && $original > 0 && ! $this->is_sync_opted_out( $original ) ? $original : 0;
	}

	/**
	 * Whether a person's save of a post clears its stale mark; its sync then runs once the save is complete (sync_cleared()).
	 *
	 * The person saves from an editing screen, may edit the group's original and the pre-save row is known. That sync clears the
	 * mark only once nothing can stop it (settle_stale_mark()), so a sync that cannot run leaves both.
	 */
	private function person_save_clears_stale( int $post_id ): bool {
		if ( self::$person_edits === [] || self::$writing > 0
			|| ! isset( self::$person_edits[ get_current_blog_id() . ':' . $post_id ] )
			|| ! self::is_person_editing( $post_id ) ) {
			return false;
		}

		$key = $this->state_key( $post_id );

		// Without the row as it was before the save, a post column the person
		// changed would count as unchanged and take the group's value
		// (changes()): such a save keeps the mark.
		if ( ! isset( self::$rows_before[ $key ] ) ) {
			return false;
		}

		$mark = self::stale_mark( $post_id );

		if ( null === $mark || '' === self::default_slug() || ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) || ! $this->may_edit_original( $post_id ) ) {
			return false;
		}

		self::cap( self::$cleared_marks, $key );

		self::$cleared_marks[ $key ] = $mark;

		return true;
	}

	/**
	 * The name of a stale mark, as the held-values row and the block editor
	 * meta-box form carry it.
	 *
	 * @param StaleMark $mark Stale mark.
	 * @return string
	 */
	private static function held_mark_id( array $mark ): string {
		return $mark['status'] . '|' . $mark['at'];
	}

	/**
	 * `block_editor_meta_box_hidden_fields`: the meta-box form of a translation marked stale names the mark.
	 *
	 * Core posts that form after each save, with the values from before the save that clears the mark.
	 *
	 * @param \WP_Post|mixed $post Post being edited.
	 * @return void
	 */
	public function render_held_field( mixed $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$mark = self::stale_mark( (int) $post->ID );

		if ( null !== $mark && ! $mark['notes_only'] ) {
			echo '<input type="hidden" name="' . esc_attr( self::HELD_FIELD ) . '" value="' . esc_attr( self::held_mark_id( $mark ) ) . '" />';
		}
	}

	/**
	 * Whether a person's save is a block editor meta-box request rendered under a mark an earlier save cleared. A field sent back with
	 * its held value then counts as unchanged. Without the row nobody can tell an old value from a change: false in $form_held.
	 */
	private function held_form_save( int $post_id ): bool {
		$key = $this->state_key( $post_id );

		if ( self::$person_edits === [] || self::$writing > 0 || ! isset( self::$person_edits[ $key ], $_POST[ self::HELD_FIELD ], $_POST['_wpnonce'] ) ) {
			return false;
		}

		$nonce = is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'update-post_' . $post_id ) ) {
			return false;
		}

		if ( wp_doing_cron() || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$form = is_string( $_POST[ self::HELD_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::HELD_FIELD ] ) ) : '';
		$row  = null;
		$mark = self::stale_mark( $post_id );

		// Two requests can leave two rows: the form's own mark names its row.
		foreach ( (array) get_post_meta( $post_id, self::SYNC_HELD_META, false ) as $held ) {
			if ( is_array( $held ) && ( $held['mark'] ?? null ) === $form ) {
				$row = $held;
			}
		}

		if ( '' === $form ) {
			return false;
		}

		if ( is_array( $row['values'] ?? null ) ) {
			/** @var array<string, string> $values */
			$values = array_filter( $row['values'], 'is_string' );
		} elseif ( null !== $mark && ! $mark['notes_only'] && self::held_mark_id( $mark ) === $form ) {
			// The mark still stands: no save took a value since the form was shown.
			return false;
		} elseif ( ! $this->is_translation( $post_id ) ) {
			// An original takes no value: its form is its own, and it sends all of it.
			return false;
		} else {
			$values = false;
		}

		self::cap( self::$form_held, $key );

		self::$form_held[ $key ] = $values;

		return true;
	}

	/**
	 * A Sync Field's value on a post as the held-values row stores it: a labelled hash of the column or serialized rows.
	 *
	 * Only equality is asked of it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Sync Field.
	 * @return string
	 */
	private static function held_value( int $post_id, string $field ): string {
		if ( isset( self::POST_FIELD_MAP[ $field ] ) ) {
			$post  = get_post( $post_id );
			$value = $post instanceof \WP_Post ? self::row_values( $post )[ self::POST_FIELD_MAP[ $field ] ] : '';
		} elseif ( 'featured_image' === $field ) {
			require_once __DIR__ . '/MirrorRows.php';
			$rows  = MirrorRows::rows( $post_id, '_thumbnail_id' );
			$value = maybe_serialize( null === $rows ? [ 'unread' ] : array_values( $rows ) );
		} else {
			$rows  = get_post_meta( $post_id, $field, false );
			$value = maybe_serialize( array_map( 'maybe_serialize', is_array( $rows ) ? $rows : [] ) );
		}

		return self::HELD_HASH . ':' . hash( self::HELD_HASH, $value );
	}

	/**
	 * Whether the current user may edit the original of a post's group: its
	 * default-language member or, in a group without one, every member
	 * other than the post.
	 *
	 * @param int $post_id Post being saved.
	 * @return bool
	 */
	private function may_edit_original( int $post_id ): bool {
		$translations = $this->manager->get_translations( $post_id );
		$original     = $this->default_member( $translations );

		if ( $original > 0 ) {
			return \PerfLocale\Helper::user_can_edit_object( $original );
		}

		foreach ( $translations as $member ) {
			if ( $member !== $post_id && ! \PerfLocale\Helper::user_can_edit_object( $member ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The link status of a translation no longer Outdated: Published only for a published post.
	 *
	 * @param int $post_id Translation.
	 * @return string
	 */
	private static function settled_status( int $post_id ): string {
		return ( 'publish' === get_post_status( $post_id ) ? \PerfLocale\Enum\TranslationStatus::Published : \PerfLocale\Enum\TranslationStatus::Empty )->value;
	}

	/**
	 * Whether a translation keeps "needs update" because it is marked stale; asked by ContentChangeDetector.
	 *
	 * The content change still settles every flag up to the link's last write: the mark's stored "needs update" becomes
	 * settled_status() and it takes the link's write time, so only a later content change of the original keeps the flag.
	 *
	 * @param int $post_id Translation whose content changed.
	 * @return bool True also when the mark could not be read.
	 */
	public static function keeps_needs_update( int $post_id ): bool {
		$mark = self::stale_mark( $post_id );

		if ( null === $mark ) {
			$marked = self::stale_mark_stored( $post_id );

			if ( true !== $marked ) {
				return null === $marked;
			}

			wp_cache_delete( $post_id, 'post_meta' );
			self::forget_stale_mark( $post_id );
			$mark = self::stale_mark( $post_id );

			if ( null === $mark ) {
				return true;
			}
		}

		$status = \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value === $mark['status'] ? self::settled_status( $post_id ) : $mark['status'];
		$link   = self::own_link( $post_id );
		$live   = null === $link ? null : \PerfLocale\Plugin::get_instance()->group_repo()->get_link_state( $post_id, $link['language_id'], \PerfLocale\Enum\ObjectType::Post );
		$at     = null === $live ? $mark['at'] : $live['updated_at'];

		if ( [ $status, $at ] !== [ $mark['status'], $mark['at'] ] ) {
			self::write_stale_mark( $post_id, $status, $at );
		}

		$key = get_current_blog_id() . ':' . $post_id;

		if ( isset( self::$cleared_marks[ $key ] ) ) {
			self::$settled_content[ $key ] = true;
		}

		return true;
	}

	/**
	 * The group's default-language member, 0 when it has none or no default language is set.
	 *
	 * @param array<string, int> $translations language_slug => post_id map for the group.
	 */
	private function default_member( array $translations ): int {
		$slug = self::default_slug();

		return '' === $slug ? 0 : (int) ( $translations[ $slug ] ?? 0 );
	}

	/**
	 * Whether a post is the DEFAULT-language member of its translation group.
	 *
	 * Only that member moves `post_parent`, the publish date and seed-only keys: a parentless translation would move
	 * the source to the root and change its live URL with no redirect (docs-ai/04-do-not-fix.md 2.16).
	 *
	 * @param int                $post_id      Post being saved.
	 * @param array<string, int> $translations language_slug => post_id map for the group.
	 * @return bool True when the post is the group's default-language member; false when the default language is unknown (a failed read makes no post the original).
	 */
	private function is_default_language_post( int $post_id, array $translations ): bool {
		// A group without its default-language member (source deleted) has no hierarchy to copy: nothing moves.
		return $this->default_member( $translations ) === $post_id;
	}

	/**
	 * Whether the copy warning of a post names a key: "+ Create" left some of it out and no write has changed it since
	 * (end_copy_gaps()), so what the post holds or lacks is no one's edit. A copy that failed as a whole names every key.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return bool
	 */
	private static function is_copy_gap( int $post_id, string $key ): bool {
		foreach ( (array) get_post_meta( $post_id, self::COPY_WARNING_META, true ) as $entry ) {
			if ( is_array( $entry ) && ( in_array( $key, (array) ( $entry['keys'] ?? [] ), true ) || ( is_array( $entry['rows'] ?? null ) && isset( $entry['rows'][ $key ] ) )
				|| ( 'post_meta' === ( $entry['step'] ?? '' ) && ! isset( $entry['rows'] ) && ! in_array( $key, (array) ( $entry['changed'] ?? [] ), true ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The default language's slug; '' while it is unknown (a failed read).
	 *
	 * @return string
	 */
	private static function default_slug(): string {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = $plugin->has( 'lang_repo' ) ? $plugin->lang_repo()->get_default() : null;

		return $default && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';
	}

	/**
	 * Whether a translated parent may take a child of $post_type: present, same type, not trashed or an auto-draft (a
	 * trashed parent keeps its link and its `__trashed` slug, which the child's URL would inherit).
	 *
	 * @param int    $parent_id Translated parent.
	 * @param string $post_type The child's post type.
	 * @return bool
	 */
	public static function usable_parent( int $parent_id, string $post_type ): bool {
		$parent = $parent_id > 0 ? self::read_post( $parent_id ) : null;

		return $parent instanceof \WP_Post && $parent->post_type === $post_type && ! in_array( $parent->post_status, [ 'trash', 'auto-draft' ], true );
	}

	/**
	 * Whether a post's date floats: a date_floating status (draft, pending) and no GMT date, so core restamps each save.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function date_floats( \WP_Post $post ): bool {
		return '0000-00-00 00:00:00' === $post->post_date_gmt
			&& in_array( $post->post_status, get_post_stati( [ 'date_floating' => true ] ), true );
	}

	/**
	 * Whether Content ReSync is writing this post now.
	 * A request that has not loaded ChangeService runs no ReSync write, so the check loads no class.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function resync_writing( int $post_id ): bool {
		return class_exists( \PerfLocale\Automation\ChangeService::class, false ) && \PerfLocale\Automation\ChangeService::is_writing_post( $post_id );
	}

	/**
	 * `save_post`: copy the saved post's Sync Fields to its group. $post is null when core could not read the row after its UPDATE or
	 * the row is gone; some plugins pass one argument.
	 */
	public function sync_on_save( int $post_id, ?\WP_Post $post = null ): void {
		$key = $this->state_key( $post_id );
		if ( ! isset( self::$equal[ $key ] ) && count( self::$equal ) >= self::DEFERRED_CAP ) {
			$this->clean_left( (string) array_key_first( self::$equal ) );
		}

		self::$equal[ $key ][] = [];
		unset( self::$left[ $key ] );

		if ( ! $post instanceof \WP_Post ) {
			$post = func_num_args() > 1 ? self::read_post( $post_id ) : null;

			if ( false === $post ) {
				if ( isset( self::$passwords_before[ $this->state_key( $post_id ) ] ) ) {
					self::log_missed( sprintf( 'the password of post %d did not reach its translations: the post could not be read.', $post_id ) );
				}

				// The fields are tried again at the end of the request.
				$this->defer( $this->state_key( $post_id ), '' );
			}

			if ( ! $post instanceof \WP_Post ) {
				return;
			}

			// `wp_after_insert_post` does not come now, or with a row from before the save. After this it finds nothing to do.
			$this->sync_password( $post_id, $post, true, $post );
		}

		// A Content ReSync write's Sync Fields never reach the group: nothing is synced, queued, counted or marked.
		if ( self::resync_writing( $post_id ) ) {
			return;
		}

		// WordPress publishes a scheduled post: only meta written meanwhile travels, not what others changed since it was scheduled.
		if ( isset( self::$scheduled_publishes[ $key ] ) ) {
			return;
		}

		// This save syncs every field as it stands now, so meta writes that
		// were waiting for it are covered.
		unset( $this->deferred[ $key ] );

		// A clearing save, or a meta-box request showing held values, syncs once the save is complete: REST writes
		// the featured image and meta after save_post.
		$clears = $this->person_save_clears_stale( $post_id );

		// A mark that stands for its notes only says nothing about the other fields: the form may still be from before the full one.
		if ( ( ( ! $clears || self::$cleared_marks[ $key ]['notes_only'] ) && $this->held_form_save( $post_id ) ) || $clears ) {
			if ( ! isset( self::$clearing[ $key ] ) && count( self::$clearing ) >= self::DEFERRED_CAP ) {
				$this->run_deferred( (string) array_key_first( self::$clearing ) );
			}

			self::$clearing[ $key ]      = true;
			$this->waiting_users[ $key ] = get_current_user_id();
			$this->hook_shutdown();

			return;
		}

		// A translation copies only what its save changed, known once the save is complete.
		if ( 0 === self::$writing && [] !== (array) $this->settings->get( 'sync_fields', [] ) && $this->may_sync( $post_id, $post, null ) && $this->is_translation( $post_id ) ) {
			$this->defer( $key, '' );

			return;
		}

		$this->run_sync( $post_id, $post, null );

		// Its columns went out: from here on another post's change of one is the newer.
		if ( 0 === self::$writing ) {
			unset( self::$rows_before[ $key ] );
		}
	}

	/**
	 * Sync a post's fields to the other members of its translation group.
	 *
	 * @param array<int, string>|null $only     Null for a save (every synced field), else the sync fields a meta write changed
	 *                                          (sync_written_fields()).
	 * @param bool                    $clearing Whether a save clears a stale mark (self::$clearing, sync_cleared()); $only is null.
	 */
	private function run_sync( int $post_id, \WP_Post $post, ?array $only, bool $clearing = false ): void {
		$this->end_copy_gaps( $post_id );

		// A clearing sync clears the mark once it is done or has nothing to do. While another request holds the lock the
		// mark stays and the changed fields are noted in it.
		$settle = $clearing && isset( self::$cleared_marks[ $this->state_key( $post_id ) ] );

		// Registered on every blog so a request that switches blogs syncs there; empty Sync Fields sync nothing.
		if ( empty( (array) $this->settings->get( 'sync_fields', [] ) ) || ! $this->may_sync( $post_id, $post, $only ) ) {
			if ( $settle ) {
				self::settle_stale_mark( $post_id );
			}

			return;
		}

		// The sync's own saves stop at the lock, before any read of the group.
		$translation = 0 === self::$writing && $this->is_translation( $post_id );
		// An original marked stale (the default language changed) holds older values: its save sends only what it changed, too.
		$partly  = $translation || ( null === $only && 0 === self::$writing && ( $settle || null !== self::stale_restore( $post_id ) ) );
		$changes = $partly ? $this->changes( $post_id, $post, $only, ! $translation ) : [];

		// A marked original may still have a seed-only key to give.
		if ( $translation && ! $clearing && [] === $changes ) {
			if ( null === $only ) {
				$this->leave_equal( $post_id, array_diff( $this->manager->get_translations( $post_id ), [ $post_id ] ) );
			}

			return;
		}

		$this->judge_group( $post_id, $partly && ! $clearing ? $changes : $only );

		// The original's own save compares first and takes its lock at the first translation that differs (sync_siblings()):
		// $late says whether it did, null in any other sync. Those take it here, so two writes of a post never copy at once.
		$late   = null === $only && ! $translation && ! $clearing && 0 === self::$writing ? false : null;
		$locked = $translation ? $this->lock_waiting( $post_id, $post_id, $changes ) : ( false === $late || Lock::acquire( $this->post_lock( $post_id ), self::LOCK_TTL ) ? $changes : null );
		$missed = function () use ( $post_id, $post, $only, $partly, $translation, &$changes ): void {
			$this->sync_siblings( $post_id, $this->manager->get_translations( $post_id ), $partly ? $changes : $this->changes( $post_id, $post, $only ), ! $translation, [], false );
		};

		if ( null === $locked ) {
			if ( 0 === self::$writing ) {
				$missed();
			}

			return;
		}

		$changes = $locked;

		// A listener of a copy saved another translation: what it changed is not known here.
		if ( self::$writing > 0 && $this->is_translation( $post_id ) ) {
			Lock::release( $this->post_lock( $post_id ) );
			return;
		}

		// One patterns answer for this sync and the field maps it builds (each field addon asks for them too).
		$window = PostTranslationWrites::open_patterns_window();

		try {
			/** @var array<int, string> $user_fields */
			$user_fields = (array) $this->settings->get( 'sync_fields', [] );

			// Addon translatable keys (builder layouts among them) join the site's Sync Fields.
			$addon_keys  = $this->settings->get_translatable_meta_keys( $post->post_type );
			$sync_fields = array_values( array_unique( array_merge( $user_fields, $addon_keys ) ) );

			/**
			 * Filter built-in fields and custom meta keys synced across translations.
			 *
			 * @hook perflocale/sync_fields
			 */
			$sync_fields = (array) apply_filters( 'perflocale/sync_fields', $sync_fields, $post->post_type );

			if ( $only !== null ) {
				$this->sync_written_fields( $post_id, $post, $translation ? $changes : $only );
				return;
			}

			$before_for_post = $sync_fields;

			/**
			 * Expand per-post meta keys the post-type list cannot enumerate, such as ACF repeater rows past row 0.
			 *
			 * Receives the source post id so an addon can read its real row structure.
			 *
			 * @hook perflocale/sync_fields/for_post
			 * @param array<int, string> $sync_fields Meta keys to sync.
			 * @param int                $post_id     Source post id.
			 */
			$sync_fields = (array) apply_filters( 'perflocale/sync_fields/for_post', $sync_fields, (int) $post_id );
			$sync_fields = array_diff( $sync_fields, self::unsynced_status_fields( $post_id, $post->post_type, $clearing ) );

			$translations = $this->manager->get_translations( $post_id );

			if ( empty( $sync_fields ) || count( $translations ) < 2 ) {
				if ( $settle ) {
					self::settle_stale_mark( $post_id );
				}

				return;
			}

			/**
			 * Meta keys that keep FULL MIRROR semantics: a save overwrites the siblings' rows and a delete clears them.
			 *
			 * ⚠️ Never list a key that holds translatable text: the mirror is bidirectional, so a translator's save
			 * overwrites the source. Other addon translatable keys are seed-only.
			 * See docs-ai/11-code-rationale.md, "ContentSync: mirror and seed-only keys".
			 *
			 * @hook  perflocale/sync/mirror_meta_keys
			 * @since 1.0.0
			 *
			 * @param array<int, string> $mirror_keys Keys with full mirror semantics.
			 * @param string             $post_type   Post type being synced.
			 */
			$mirror_keys = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', $user_fields, $post->post_type );

			// Seed-only: addon translatable keys plus per-post expansions, minus mirror keys.
			// Keys added through `perflocale/sync_fields` stay mirror.
			$seed_only = array_values(
				array_diff(
					array_unique( array_merge( $addon_keys, array_diff( $sync_fields, $before_for_post ) ) ),
					$mirror_keys
				)
			);

			// Seed-only keys named like credentials never travel; they leave the whole synced set, since dropped from
			// $seed_only alone they would fall through to the mirror. Mirror keys are the site's choice and not gated.
			if ( $seed_only !== [] ) {
				$patterns = PostTranslationManager::sensitive_meta_patterns();
				$denied   = [];

				foreach ( $seed_only as $seed_key ) {
					if ( PostTranslationManager::is_sensitive_meta_key( (string) $seed_key, $patterns ) ) {
						$denied[ $seed_key ] = true;
					}
				}

				if ( $denied !== [] ) {
					$allowed = static function ( mixed $key ) use ( $denied ): bool {
						return ! ( ( is_string( $key ) || is_int( $key ) ) && isset( $denied[ $key ] ) );
					};

					$seed_only   = array_values( array_filter( $seed_only, $allowed ) );
					$sync_fields = array_values( array_filter( $sync_fields, $allowed ) );
				}
			}

			// Once per save: post_parent, the publish date and seed-only keys honour it; other fields are bidirectional.
			$is_default_source = $this->is_default_language_post( $post_id, $translations );

			if ( $clearing ) {
				$this->sync_cleared( $post_id, $translations, $sync_fields, $changes, $seed_only );
			} else {
				$sync_fields = $partly ? array_values( array_intersect( $sync_fields, $translation ? $changes : [ ...$changes, ...$seed_only ] ) ) : $sync_fields;

				if ( ! $this->sync_siblings( $post_id, $translations, $sync_fields, $is_default_source, $seed_only, true, $late ) ) {
					$missed();
				}
			}
		} finally {
			self::$source_image = null;

			if ( $window ) {
				PostTranslationWrites::close_patterns_window();
			}

			if ( false !== $late ) {
				Lock::release( $this->post_lock( $post_id ) );
			}
		}
	}

	/**
	 * The status fields a save leaves out of the synced fields: each needs type support ('comments', 'trackbacks')
	 * and must be carried by this save, since a value WordPress filled in for a missing field is not the person's.
	 * Applied after both `perflocale/sync_fields` filters, so filter-added fields follow the same rule.
	 *
	 * @param int    $post_id   Post saved.
	 * @param string $post_type Post type of the saved post.
	 * @param bool   $clearing  Whether the save clears the post's stale mark.
	 * @return list<string> Among comment_status and ping_status.
	 */
	private static function unsynced_status_fields( int $post_id, string $post_type, bool $clearing = false ): array {
		$carried = self::$status_carried[ get_current_blog_id() . ':' . $post_id ] ?? [];
		$fields  = [];

		foreach ( self::STATUS_FIELDS as $field ) {
			if ( ! post_type_supports( $post_type, 'comment_status' === $field ? 'comments' : 'trackbacks' )
				|| ( ! $clearing && ! in_array( $field, $carried, true ) ) ) {
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Whether a save or a meta write of a post on a blog with Sync Fields syncs to its group at all, answered before any lock is taken.
	 *
	 * @param array<int, string>|null $only As in run_sync().
	 */
	private function may_sync( int $post_id, \WP_Post $post, ?array $only ): bool {
		// Skip revisions and autosaves before acquiring any lock - avoids
		// churning the options table on every autosave tick.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return false;
		}

		// Templates are not content, and this runs on every Site Editor save: stop before any lock.
		if ( \PerfLocale\Translation\BlockTemplateSupport::is_template_type( $post->post_type ) ) {
			return false;
		}

		// Check if post type is translatable.
		$translatable = $this->settings->get_translatable_post_types();

		if ( ! in_array( $post->post_type, $translatable, true ) ) {
			return false;
		}

		// A meta write on a post with no translations has nothing to reach;
		// answer that from the cached group before taking any lock.
		if ( $only !== null && count( $this->manager->get_translations( $post_id ) ) < 2 ) {
			return false;
		}

		// Symmetric opt-out: the mirror is bidirectional, so an opted-out translation must not push to its group either.
		if ( $this->is_sync_opted_out( $post_id ) ) {
			return false;
		}

		// A save of a post with no translations reaches nothing; read after the opt-out so an opted-out post reads
		// nothing. The sync's own saves skip it: the post's lock is already held, so they stop there.
		if ( $only === null && self::$writing === 0 && count( $this->manager->get_translations( $post_id ) ) < 2 ) {
			return false;
		}

		return true;
	}

	/**
	 * The Sync Fields a save or meta write of a translation changed, against the values before it: a later save never
	 * spreads a value held back earlier. A written field that could not be read is noted: neither sent nor replaced.
	 *
	 * @param array<int, string>|null $only    As in run_sync().
	 * @param bool                    $layouts Whether to add the layout rows of the fields; run_sync() leaves out those not synced.
	 * @return array<int, string>
	 */
	private function changes( int $post_id, \WP_Post $post, ?array $only, bool $layouts = false ): array {
		$key     = $this->state_key( $post_id );
		$columns = self::$rows_before[ $key ] ?? [];
		$now     = [] === $columns ? [] : self::row_values( $post );
		$writes  = self::$writes_before[ $key ] ?? [];
		$changed = [];
		$unread  = [];

		require_once __DIR__ . '/MirrorRows.php';

		$fields = $only ?? array_diff( $this->mirrored_fields( $post->post_type, $post_id ), self::unsynced_status_fields( $post_id, $post->post_type ) );

		foreach ( $layouts ? MirrorRows::with_layout_keys( $fields ) : $fields as $field ) {
			$column = self::POST_FIELD_MAP[ $field ] ?? null;
			$before = null === $column ? ( isset( $writes[ $field ] ) ? MirrorRows::hash( $writes[ $field ] ) : null ) : $columns[ $column ] ?? null;
			$after  = null === $column ? ( array_key_exists( $field, $writes ) ? self::fingerprint( $post_id, $field ) : null ) : $now[ $column ] ?? null;

			if ( null !== $before && null !== $after ) {
				if ( $before !== $after ) {
					$changed[] = $field;
				}
			} elseif ( array_key_exists( $field, $writes ) ) {
				$unread[] = $field;
			}
		}

		$this->note_fields( $post_id, array_fill_keys( $unread, 'other' ) );

		return $changed;
	}

	/**
	 * Sync the fields a meta write changed: only those that mirror for this
	 * post type are written, and nothing is seeded (seed-only keys wait for
	 * the next save). Runs under the saved post's lock.
	 *
	 * @param int                $post_id     Post ID.
	 * @param \WP_Post           $post        Post object.
	 * @param array<int, string> $only        Sync fields the write changed.
	 * @return void
	 */
	private function sync_written_fields( int $post_id, \WP_Post $post, array $only ): void {
		$written = array_values( array_intersect( $only, $this->mirrored_fields( $post->post_type, $post_id ) ) );

		if ( $written === [] ) {
			return;
		}

		$translations = $this->manager->get_translations( $post_id );

		if ( count( $translations ) < 2 ) {
			return;
		}

		$this->sync_siblings( $post_id, $translations, $written, $this->is_default_language_post( $post_id, $translations ), [] );
	}

	/**
	 * The sync of a clearing save or held-values meta-box request, once the save is complete, under the post's lock: the fields it
	 * changed go to the group, the post takes the original's values for the rest. Replaced values go to SYNC_HELD_META.
	 *
	 * @param array<string, int> $translations language_slug => post_id map for the group.
	 * @param array<string>      $fields       Sync Fields of the save.
	 * @param array<int, string> $changed      Those the save changed (changes()).
	 * @param array<int, string> $seed_only    Seed-only meta keys among $fields.
	 */
	private function sync_cleared( int $post_id, array $translations, array $fields, array $changed, array $seed_only ): void {
		$key  = $this->state_key( $post_id );
		$held = self::$form_held[ $key ] ?? null;

		if ( false === $held ) {
			$this->note_fields( $post_id, array_fill_keys( $changed, 'other' ) );
			return;
		}

		// An original marked by a change of the default language: what a person changes on it goes to the group, a seed-only key to a
		// member without one; the rest waits.
		if ( ! $this->is_translation( $post_id ) ) {
			$this->sync_siblings( $post_id, $translations, array_values( array_intersect( $fields, [ ...$changed, ...$seed_only ] ) ), true, $seed_only );

			// Without its mark the next save sends every value it holds, a refused one too: it ends once no other post differs.
			if ( ! $this->differs_from_any( $post_id, $translations ) ) {
				self::settle_stale_mark( $post_id );
			}

			return;
		}

		// A form from before the mark was cleared: only a field sent back with its held value takes the original's again. A mark
		// that stands for its notes only: just the fields whose note no longer stands. The mark goes first: a note that another
		// save adds meanwhile is seen, and protects its field.
		$mark     = self::$cleared_marks[ $key ] ?? null;
		$original = $this->usable_original( $post_id );
		$slug     = (string) array_search( $post_id, $translations, true );

		// An original marked itself holds no group values: nothing is taken, so the post's own mark stays.
		$gives = $original > 0 && null === self::stale_restore( $original );

		if ( null !== $mark && ! $mark['notes_only'] && $gives ) {
			self::settle_stale_mark( $post_id, false );
		}

		$notes   = $this->standing_notes( $post_id, true );
		$take    = null !== $mark && $mark['notes_only'] ? array_map( 'strval', array_keys( $mark['notes'] ) ) : $fields;
		$before  = [];
		$missing = [];

		if ( null !== $held ) {
			$take    = array_filter( $fields, static fn( string $field ): bool => isset( $held[ $field ] ) && $held[ $field ] === self::held_value( $post_id, $field ) );
			$changed = array_values( array_diff( $changed, $take ) );
		}

		$take = array_values( array_diff( array_intersect( $fields, $take ), $changed, $notes ?? $fields ) );

		if ( [] !== $take && $gives ) {
			foreach ( null === $held ? $take : [] as $field ) {
				$before[ $field ] = self::held_value( $post_id, $field );
			}

			$this->take_from_original( $post_id, $original, $take, $slug, array_values( array_intersect( $seed_only, $take ) ) );
			$missing = $this->refused;
		}

		if ( null === $held && null !== $mark && ! $mark['notes_only'] ) {
			$this->write_held( $post_id, self::held_mark_id( $mark ), $before );
		}

		if ( $changed !== [] ) {
			$this->sync_siblings( $post_id, $translations, $changed, false, [] );
		}

		if ( null !== self::stale_mark( $post_id ) ) {
			$this->settle_mark( $post_id, $slug );
		}

		// Without an original the mark is the only word of a member a change missed: it ends once none differs.
		if ( null !== $mark && 0 === $original && ! $this->differs_from_any( $post_id, $translations ) ) {
			self::settle_stale_mark( $post_id );
		}

		// The original's value could not come: the post keeps its own, and the sign stays.
		if ( [] !== $missing ) {
			self::$kept[ $key ] = ( self::$kept[ $key ] ?? [] ) + array_fill_keys( array_keys( $missing ), 'lack' );
			self::mark_stale( $post_id, true );
		}
	}

	/**
	 * Keep the Sync Fields values a clearing save replaced in the post's held-values row, also when it replaced none: a form that names
	 * the mark needs the row (held_form_save()).
	 *
	 * @param string                $mark   Name of the mark the save cleared.
	 * @param array<string, string> $before Field => value before the copy (held_value()).
	 */
	private function write_held( int $post_id, string $mark, array $before ): void {
		$values = [];

		foreach ( $before as $field => $value ) {
			if ( $value !== self::held_value( $post_id, (string) $field ) ) {
				$values[ $field ] = $value;
			}
		}

		try {
			++self::$writing;

			self::replace_held_row(
				$post_id,
				[
					'mark'   => $mark,
					'values' => $values,
				]
			);
		} finally {
			--self::$writing;
		}
	}

	/**
	 * Whether a copy would change a post, or be kept off it; also when what it holds cannot be read.
	 *
	 * @param array<string> $fields Sync Fields.
	 */
	private function differs( int $source_id, int $target_id, array $fields, string $slug, bool $original ): bool {
		try {
			$this->settling = true;

			return $this->sync_fields_to_post( $source_id, $target_id, $fields, $slug, $original, [], true );
		} finally {
			$this->settling = false;
		}
	}

	/**
	 * Whether a member that takes part in the sync holds another value than a post; also when that cannot be read.
	 * The layout row of a synced field is not asked, unless the site syncs that row itself: the field speaks for both.
	 *
	 * @param array<string, int> $translations language_slug => post_id map for the group.
	 */
	private function differs_from_any( int $post_id, array $translations ): bool {
		global $wpdb;
		require_once __DIR__ . '/MirrorRows.php';

		/** @var \wpdb $wpdb */
		$type   = (string) get_post_type( $post_id );
		$fields = $this->mirrored_fields( $type, $post_id );
		$rows   = array_diff( array_map( [ MirrorRows::class, 'layout_key' ], $fields ), $this->mirrored_fields( $type, $post_id, false ) );
		$fields = array_values( array_diff( $fields, self::STATUS_FIELDS, $rows ) );
		$ids    = array_values( $translations );

		// A failed read fills the cache with "no meta": the answer needs one that went well.
		wp_cache_delete_multiple( $ids, 'post_meta' );
		update_meta_cache( 'post', $ids );

		if ( '' !== $wpdb->last_error ) {
			wp_cache_delete_multiple( $ids, 'post_meta' );

			return true;
		}

		foreach ( $translations as $slug => $member ) {
			if ( $member !== $post_id && ! $this->is_sync_opted_out( $member ) && $this->differs( $post_id, $member, $fields, (string) $slug, false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Copy fields of the original to a translation, under the translation's lock.
	 *
	 * @param array<int, string> $fields    Sync Fields.
	 * @param array<int, string> $seed_only Seed-only meta keys among $fields.
	 */
	private function take_from_original( int $post_id, int $original, array $fields, string $slug, array $seed_only = [] ): void {
		try {
			++self::$writing;
			$this->taking = true;
			$this->sync_fields_to_post( $original, $post_id, $fields, $slug, true, $seed_only );
			clean_post_cache( $post_id );
		} finally {
			$this->taking = false;
			--self::$writing;
		}
	}

	/**
	 * Whether a save writes only to the group members a user may edit, and that user (null: the current user).
	 *
	 * Gated: a non-cron save by a logged-in user who may edit the post before or after the row changed, a background job's
	 * save on any runner (its user), and a scheduled publish whose gating user is set; a saver whom only the host refuses,
	 * or whose post cannot be read, writes none (ObjectPermission::saver()).
	 * Any other save is the site's own write (WP-CLI, cron work without a job's user, a checkout updating a product).
	 *
	 * @param int $post_id Saved post.
	 * @return array{0: bool, 1: int|null} Whether the save is gated, and the user whose rights gate it.
	 */
	private function write_gate( int $post_id ): array {
		// A person who may edit the post is gated as that person, also when a publish earlier in the request never ended.
		$saver     = \PerfLocale\Util\ObjectPermission::saver( $post_id );
		$gate_user = 0 === $saver ? $this->scheduled_publish_user( $post_id ) : null;

		if ( null !== $gate_user ) {
			return [ 0 !== $gate_user, $gate_user ];
		}

		return [ 0 !== $saver, $saver < 0 ? self::SCHEDULE_REFUSED : null ];
	}

	/**
	 * A post, read a second time after a failed read: core answers null for that as for a post that does not exist.
	 *
	 * @internal The save hooks that get null for a post core could not read.
	 * @param int $post_id Post.
	 * @return \WP_Post|false|null False when neither read went well, null when there is no such post.
	 */
	public static function read_post( int $post_id ): \WP_Post|false|null {
		global $wpdb;

		/** @var \wpdb $wpdb */
		$post = get_post( $post_id );

		if ( null === $post && '' !== $wpdb->last_error ) {
			$post = get_post( $post_id );
		}

		return null === $post && '' !== $wpdb->last_error ? false : $post;
	}

	/**
	 * A post's group, read a second time after a failed read: the manager answers [] for that as for a post without a group.
	 *
	 * @param int $post_id Post.
	 * @return array<string, int>|null Language slug => post ID; null when neither read went well.
	 */
	private function read_group( int $post_id ): ?array {
		global $wpdb;

		/** @var \wpdb $wpdb */
		for ( $i = 0; $i < 2; $i++ ) {
			$queries = $wpdb->num_queries;
			$group   = $this->manager->get_translations( $post_id );

			// Without a statement of its own the error is an older one.
			if ( [] !== $group || $wpdb->num_queries === $queries || '' === $wpdb->last_error ) {
				return $group;
			}
		}

		return null;
	}

	/**
	 * Log what the translations of a post miss: nothing else tells it.
	 *
	 * @param string $text What and why.
	 * @return void
	 */
	private static function log_missed( string $text ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Always: a translation may stay open while its original is protected.
		error_log( 'PerfLocale ContentSync: ' . $text );
	}

	/**
	 * Drop a post's cached row, meta and read mark, so the next read asks the table; no hook, no query.
	 */
	private static function drop_cached( int $post_id ): void {
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
		self::forget_stale_mark( $post_id );
	}

	/**
	 * Write the synced fields to every other member of the group.
	 *
	 * @param array<string, int> $translations      language_slug => post_id map for the group.
	 * @param array<int, string> $fields            Fields to sync; of the status fields only those the save carried and the type offers.
	 * @param bool               $is_default_source Whether $post_id is the group's default-language member.
	 * @param array<string>      $seed_only         Seed-only meta keys among $fields.
	 * @param bool               $locked            False when the save did not get its own lock: nothing is copied, only noted.
	 * @param bool|null          $late              False: the source lock is not taken yet; each translation is compared first,
	 *                                              and the lock taken, and this set to true, when one differs. Null: it is not asked here.
	 * @return bool False when that lock is held elsewhere or the source cannot be read under it: nothing is written or noted yet.
	 */
	private function sync_siblings( int $post_id, array $translations, array $fields, bool $is_default_source, array $seed_only, bool $locked = true, ?bool &$late = null ): bool {
		global $wpdb;
		/** @var \wpdb $wpdb */

		$compares = false === $late;
		$same     = [];
		$unread   = false;

		if ( $compares ) {
			// Every translation's row and meta for the compare, in two statements.
			$others  = array_values( array_diff( $translations, [ $post_id ] ) );
			$queries = $wpdb->num_queries;
			_prime_post_caches( $others, false, true );

			// Core caches a failed read as "no meta", which can look equal: each is then asked under the lock.
			$unread = $wpdb->num_queries !== $queries && '' !== $wpdb->last_error;

			if ( $unread ) {
				array_map( [ self::class, 'drop_cached' ], $others );
			}
		}

		// ⚠️ A gated saver writes only the siblings they may edit. A skipped sibling a write would change is counted and,
		// when the original holds the saved values, marked stale; a skipped original marks the saved post instead.
		// See docs-ai/11-code-rationale.md, "ContentSync: write gate and stale marks".
		[ $gated, $gate_user ] = $this->write_gate( $post_id );

		// The original goes first: a translation's notes are judged against the value it holds after this save. Without one
		// the saved post's values are the group's.
		$original = $is_default_source ? $post_id : $this->usable_original( $post_id );
		$reached  = $is_default_source || 0 === $original;
		$own_slug = (string) array_search( $post_id, $translations, true );
		$skipped  = [];
		$behind   = [];
		$noted    = [];
		$busy     = [];
		$kept     = [];
		$sent     = [];

		uasort( $translations, static fn( int $a, int $b ): int => ( $b === $original ) <=> ( $a === $original ) );

		self::$source_image = in_array( 'featured_image', $fields, true ) ? [ $post_id, self::stored_image( $post_id ) ] : null;

		foreach ( $translations as $lang_slug => $translated_id ) {
			if ( $translated_id === $post_id || $this->is_sync_opted_out( $translated_id ) ) {
				// Read for the compare: only the memory is freed.
				if ( $compares && $translated_id !== $post_id ) {
					self::drop_cached( $translated_id );
				}

				continue;
			}

			if ( $gated && ( self::SCHEDULE_REFUSED === $gate_user || ! \PerfLocale\Helper::user_can_edit_object( $translated_id, $gate_user ) ) ) {
				$skipped[ $translated_id ] = (string) $lang_slug;
				continue;
			}

			if ( $compares ) {
				if ( ! $unread && ! $this->sync_fields_to_post( $post_id, $translated_id, $fields, (string) $lang_slug, $is_default_source, $seed_only, true, true ) ) {
					$same[] = $translated_id;

					// Its sign may end.
					if ( null !== self::stale_mark( $translated_id ) ) {
						$behind[ $lang_slug ] = $translated_id;
					}

					continue;
				}

				if ( true !== $late ) {
					$late = Lock::acquire( $this->post_lock( $post_id ), self::LOCK_TTL );

					if ( ! $late ) {
						self::$source_image = null;

						return false;
					}

					// The values to copy are read again under the lock; a source deleted meanwhile gives none.
					self::drop_cached( $post_id );

					$source = get_post( $post_id );

					if ( $source instanceof \WP_Post ) {
						update_meta_cache( 'post', [ $post_id ] );
					}

					// Not read is not deleted, nor still in the sync: as a missed lock. Core caches a failed meta read as "no meta".
					if ( '' !== $wpdb->last_error ) {
						self::drop_cached( $post_id );
						self::$source_image = null;
						Lock::release( $this->post_lock( $post_id ) );
						$late = false;

						return false;
					}

					// Deleted or taken out of the sync since the compare: it gives nothing.
					if ( ! $source instanceof \WP_Post || $this->is_sync_opted_out( $post_id ) ) {
						self::$source_image = null;

						return true;
					}

					self::$source_image = null === self::$source_image ? null : [ $post_id, self::stored_image( $post_id ) ];
				}
			}

			// Only the original is waited for.
			$waited = false;
			$mine   = $locked && $translated_id === $original ? $this->lock_waiting( $translated_id, $post_id, $fields, $waited ) : $fields;

			if ( ! $locked || null === $mine || ( $translated_id !== $original && ! Lock::acquire( $this->post_lock( $translated_id ), self::LOCK_TTL ) ) ) {
				$behind[ $lang_slug ] = $translated_id;
				$busy[ $lang_slug ]   = true;
				$noted                = $translated_id === $original ? array_fill_keys( $fields, 'busy' ) : $noted;

				$kept[ $translated_id ] = $fields;
				continue;
			}

			try {
				++self::$writing;

				if ( $compares || ( $is_default_source && [] !== $seed_only ) ) {
					// The compare and the checks above are older than the lock: all are repeated on fresh rows. A first copy needs a sure "none".
					self::drop_cached( $translated_id );
					update_meta_cache( 'post', [ $translated_id ] );

					// Core caches a failed read as "no meta": asked at once, since a later query clears the error.
					if ( '' !== $wpdb->last_error ) {
						self::drop_cached( $translated_id );
						$behind[ $lang_slug ]   = $translated_id;
						$busy[ $lang_slug ]     = true;
						$kept[ $translated_id ] = $fields;
						continue;
					}

					if ( $this->is_sync_opted_out( $translated_id ) ) {
						continue;
					}

					if ( $gated && ! \PerfLocale\Helper::user_can_edit_object( $translated_id, $gate_user ) ) {
						$skipped[ $translated_id ] = (string) $lang_slug;
						continue;
					}
				}

				$this->sync_fields_to_post( $post_id, $translated_id, $mine, $lang_slug, $is_default_source, $seed_only );
				$left  = $this->refused;
				$sent += $this->sent;

				// Before the clean: a failed read after it would leave "no meta" in a persistent cache.
				$marked = $original > 0 && null !== self::stale_mark( $translated_id );

				// Free per-post object caches accumulated during the inner
				// sync so bulk runs (WP-CLI, cron) don't accumulate memory.
				clean_post_cache( $translated_id );

				if ( $translated_id === $original ) {
					// The save that held the original had to skip this post: it takes the other values now.
					if ( $waited ) {
						$this->take_from_original( $post_id, $original, array_values( array_diff( $this->mirrored_fields( (string) get_post_type( $post_id ), $post_id ), self::STATUS_FIELDS, $fields ) ), $own_slug );
						$behind[ $own_slug ] = $post_id;
					}

					$reached = true;
					$noted   = $left;
					$fields  = $mine;
				} elseif ( [] !== array_diff( $left, [ 'gap' ] ) || $marked ) {
					// A gap in the original's own copy is no change left behind: no new sign, an old one stays.
					$behind[ $lang_slug ] = $translated_id;
					$kept[ $translated_id ] = array_keys( array_intersect( $left, [ 'held', 'other' ] ) );
				}
			} finally {
				--self::$writing;
				Lock::release( $this->post_lock( $translated_id ) );
			}
		}

		self::$source_image = null;
		$key                = $this->state_key( $post_id );

		// From here on the group holds what was sent: a later write of this save is a change of that. Only after all members.
		if ( isset( self::$writes_before[ $key ] ) ) {
			self::$writes_before[ $key ] = array_intersect_key( $sent, self::$writes_before[ $key ] ) + self::$writes_before[ $key ];
		}

		// A removal the original holds another value against: the field stays empty here, without a note, until the original gives it again.
		$held = array_keys( $noted, 'held', true );
		$this->note_fields( $post_id, array_diff_key( $noted, array_fill_keys( $held, true ) ) );

		foreach ( $held as $field ) {
			self::mark_stale( $post_id, true );
			self::$kept[ $key ][ (string) $field ] = 'held';
		}

		if ( 0 === $original && [] !== $behind && '' !== self::default_slug() ) {
			// No original to compare with: the sign goes on the saved post, and the notice names who kept another value.
			self::mark_stale( $post_id, true );
			self::$kept[ $key ] = ( self::$kept[ $key ] ?? [] ) + array_fill_keys( array_map( static fn( $slug ): string => 'lang:' . $slug, array_keys( $behind ) ), 'differs' );
		} elseif ( $reached && $original > 0 ) {
			// The saved post's own sign may end too.
			foreach ( array_diff( $behind, [ $original ] ) + ( null !== self::stale_mark( $post_id ) && ! $is_default_source ? [ $own_slug => $post_id ] : [] ) as $lang_slug => $translated_id ) {
				$this->settle_mark( $translated_id, (string) $lang_slug );

				// A field the original refused has its own word.
				if ( null !== self::stale_mark( $translated_id ) && [] !== array_diff( $kept[ $translated_id ] ?? [], array_keys( $noted ) ) ) {
					// Only the original's next save sends its values again.
					self::$kept[ $key ][ 'lang:' . $lang_slug ] = ! isset( $busy[ $lang_slug ] ) || ! $is_default_source || $this->removed_any( $post_id, $fields ) ? 'differs' : 'locked';
				}
			}
		}

		// The change missed the original: another translation that kept a value of its own says so, one that holds the original's does not.
		foreach ( $reached ? [] : array_diff_key( $kept, [ $original => true ] ) as $translated_id => $left ) {
			foreach ( $left as $field ) {
				if ( ! in_array( self::fingerprint( $translated_id, (string) $field ), [ self::fingerprint( $original, (string) $field ), self::fingerprint( $post_id, (string) $field ) ], true ) ) {
					self::mark_stale( $translated_id, true );
					break;
				}
			}
		}

		foreach ( $skipped as $sibling_id => $lang_slug ) {
			$this->note_skip( $post_id, $sibling_id, $lang_slug, $fields, $is_default_source, $seed_only, $reached, ! $reached && $sibling_id === $original );
		}

		// Any other sync cleaned every translation it reached.
		if ( $compares ) {
			// Only the memory is freed, for bulk runs.
			array_map( [ self::class, 'drop_cached' ], $same );
			$this->leave_equal( $post_id, $same );
		}

		return true;
	}

	/**
	 * Synchronize configured term fields when a taxonomy term is edited.
	 *
	 * Only the parent, mapped to each language's own parent, and only from the default-language term; name, slug and
	 * description are translator-owned.
	 *
	 * @param int    $term_id Edited term ID.
	 * @param int    $tt_id Term-taxonomy ID (unused).
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function sync_on_term_edit( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( empty( (array) $this->settings->get( 'sync_fields', [] ) ) ) {
			return;
		}

		$translatable = $this->settings->get_translatable_taxonomies();

		if ( ! in_array( $taxonomy, $translatable, true ) ) {
			return;
		}

		// Sites with deliberately different category trees per language (a
		// smaller flattened catalog in one market) can switch hierarchy sync
		// off entirely; the per-sibling filter below vetoes selectively.
		if ( ! (bool) $this->settings->get( 'sync_term_hierarchy', true ) ) {
			return;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'cache' ) ) {
			return;
		}

		if ( ! Lock::acquire( $this->term_lock( $term_id ), self::LOCK_TTL ) ) {
			return;
		}

		try {
			$source_term = get_term( $term_id, $taxonomy );

			if ( ! $source_term instanceof \WP_Term ) {
				return;
			}

			$repo  = new \PerfLocale\Database\Repository\TranslationGroupRepository( $plugin->get( 'cache' ) );
			$links = $repo->get_translations( $term_id, \PerfLocale\Enum\ObjectType::Term );

			if ( count( $links ) < 2 ) {
				return;
			}

			// Hierarchy travels one way (docs-ai/04-do-not-fix.md 2.16): a new term translation sits at parent 0, and the
			// bulk term pass renames it in the same request, which would write that 0 back onto the source term.
			$default_lang = $plugin->has( 'lang_repo' ) ? $plugin->lang_repo()->get_default() : null;
			$default_id   = ( $default_lang && isset( $default_lang->id ) && is_numeric( $default_lang->id ) ) ? (int) $default_lang->id : 0;

			// The group's member in the default language - $term_id itself when
			// the edit came from the source language, and null when the group
			// has no default-language member left to copy hierarchy from.
			if ( $default_id > 0
				&& $repo->get_translation_in_language( $term_id, \PerfLocale\Enum\ObjectType::Term, $default_id ) !== $term_id ) {
				return;
			}

			foreach ( $links as $link ) {
				$sibling_id = (int) $link->object_id;

				// A person's edit writes only the siblings they may edit, as core's term screen (edit_term).
				if ( $sibling_id === $term_id || ! \PerfLocale\Util\ObjectPermission::term_sync_write( $sibling_id ) ) {
					continue;
				}

				$sibling = get_term( $sibling_id, $taxonomy );

				if ( ! $sibling instanceof \WP_Term ) {
					continue;
				}

				if ( ! Lock::acquire( $this->term_lock( $sibling_id ), self::LOCK_TTL ) ) {
					continue;
				}

				try {
					// Point the sibling at the parent's translation in its OWN language; an untranslated parent stays.
					$source_parent_id  = (int) $source_term->parent;
					$translated_parent = 0;
					$update_parent     = true;

					if ( $source_parent_id > 0 ) {
						$sibling_lang_id = (int) $link->language_id;
						$parent_siblings = $repo->get_translations( $source_parent_id, \PerfLocale\Enum\ObjectType::Term );

						foreach ( $parent_siblings as $ps ) {
							if ( (int) $ps->language_id === $sibling_lang_id ) {
								$translated_parent = (int) $ps->object_id;
								break;
							}
						}

						// No parent translation in the sibling's language: keep its parent, never a cross-language one.
						if ( $translated_parent === 0 ) {
							$update_parent = false;
						}
					}

					/**
					 * Whether to sync this term's parent onto a specific translation sibling.
					 *
					 * Return false to keep the sibling's own hierarchy (per-language category trees).
					 *
					 * @hook perflocale/sync/term_parent
					 * @param bool     $sync              Default true (mirror the hierarchy).
					 * @param \WP_Term $source_term       The edited term.
					 * @param int      $sibling_id        Sibling term ID about to be updated.
					 * @param string   $taxonomy          Taxonomy slug.
					 * @param int      $translated_parent Parent mapped into the sibling's language (0 = top level).
					 */
					if ( $update_parent && ! (bool) apply_filters( 'perflocale/sync/term_parent', true, $source_term, $sibling_id, $taxonomy, $translated_parent ) ) {
						$update_parent = false;
					}

					// Change-only: an unchanged parent needs no wp_update_term
					// (which would churn term caches on every routine edit).
					if ( $update_parent && (int) $sibling->parent === $translated_parent ) {
						$update_parent = false;
					}

					// Again after the last read, under the lock (map_meta_cap may read the term).
					if ( $update_parent && \PerfLocale\Util\ObjectPermission::term_sync_write( $sibling_id ) ) {
						// wp_update_term() writes back every field it reads: the stored term, not this request's copy.
						wp_cache_delete( $sibling_id, 'terms' );
						$parent_result = wp_update_term(
							$sibling_id,
							$taxonomy,
							[
								'parent' => $translated_parent,
							]
						);

						if ( is_wp_error( $parent_result ) ) {
							if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
								// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic; one line per failed sibling parent sync.
								error_log( sprintf( 'PerfLocale ContentSync: wp_update_term parent sync failed for term %d: %s', $sibling_id, $parent_result->get_error_message() ) );
							}
						} else {
							clean_term_cache( $sibling_id, $taxonomy );
						}
					}
				} finally {
					Lock::release( $this->term_lock( $sibling_id ) );
				}
			}
		} finally {
			Lock::release( $this->term_lock( $term_id ) );
		}
	}

	/**
	 * Sync specific fields from source to target post.
	 *
	 * @param int           $source_id Source post ID.
	 * @param int           $target_id Target post ID.
	 * @param array<string> $fields Fields to sync.
	 * @param string        $target_lang_slug Target post's language slug, to map post_parent into that language.
	 * @param bool          $source_is_default_lang Whether the saved post is its group's default-language member,
	 *            the only one that moves hierarchy and publish date or seeds.
	 * @param array<string> $seed_only Seed-only meta keys: copied only to a sibling with no rows and no recorded
	 *            clear (SEED_CLEARED_META); never overwritten or deleted.
	 * @param bool          $dry_run Decide against the sibling's stored values without writing; true at the
	 *            first field a write would change.
	 * @param bool          $rows With $dry_run, for a save that compares before its lock: true for whatever the write would do or
	 *            keep back, false when it would leave the sibling and its sign alone; from the loaded meta, no table read.
	 * @return bool With $dry_run, whether the write would change a value of the sibling; false otherwise.
	 */
	private function sync_fields_to_post( int $source_id, int $target_id, array $fields, string $target_lang_slug, bool $source_is_default_lang, array $seed_only = [], bool $dry_run = false, bool $rows = false ): bool {
		require_once __DIR__ . '/MirrorRows.php';
		$mode       = $this->taking ? MirrorRows::TAKE : ( $source_is_default_lang ? MirrorRows::ALIGN : MirrorRows::CHANGE );
		$this->sent = [];

		// The plugin's own meta keys, and other plugins' per-post state, are never mirrored or seeded, whatever listed them;
		// every sibling write passes here.
		require_once __DIR__ . '/ForeignStateKeys.php';
		$internal  = static function ( mixed $field ) use ( $source_id ): bool {
			return ! ( is_string( $field ) && ( SyncMeta::is_never_synced( $field ) || ForeignStateKeys::has( $field, $source_id ) ) );
		};
		$fields    = array_values( array_filter( $fields, $internal ) );
		$seed_only = array_values( array_filter( $seed_only, $internal ) );

		$this->refused = array_fill_keys( array_diff( $fields, $seed_only, [ 'post_parent', 'post_date' ] ), 'other' );

		// A noted field stays as it is; a mark that cannot be read may protect any. Asked for the first field that differs.
		$notes  = false;
		$stands = function ( string $field ) use ( &$notes, $target_id, $dry_run, $rows ): bool {
			$notes = false === $notes ? $this->standing_notes( $target_id, ! $dry_run ) : $notes;

			if ( null !== $notes && in_array( $field, $notes, true ) ) {
				unset( $this->refused[ $field ] );
			}

			// A note without hashes (1.0.8.2) gets today's under the lock.
			if ( $rows && null !== $notes && [ '', '' ] === ( self::stale_mark( $target_id )['notes'][ $field ] ?? null ) ) {
				return false;
			}

			return null === $notes || in_array( $field, $notes, true );
		};

		// Switched to another blog, only post fields and known meta keys are mirrored or seeded (definitions unknown there).
		if ( \PerfLocale\Translation\Fields\FieldMap::definitions_unavailable() ) {
			$known     = static fn ( mixed $field ): bool => is_string( $field ) && \PerfLocale\Translation\Fields\FieldMap::travels_switched( $field );
			$fields    = array_values( array_filter( $fields, static fn ( mixed $field ): bool => 'featured_image' === $field || isset( self::POST_FIELD_MAP[ (string) $field ] ) || $known( $field ) ) );
			$seed_only = array_values( array_filter( $seed_only, $known ) );
		}

		// Post fields that can be batched into a single wp_update_post() call.
		$post_field_map = self::POST_FIELD_MAP;

		// Collect post-level updates, fetch source post only once if needed.
		$identical_fields_dropped = false;
		$update                   = [ 'ID' => $target_id ];
		$needs_source             = false;
		$has_meta                 = false;
		$has_thumb                = false;

		foreach ( $fields as $field ) {
			if ( $field === 'featured_image' ) {
				$has_thumb = true;
			} elseif ( isset( $post_field_map[ $field ] ) ) {
				$needs_source = true;
			} else {
				$has_meta = true;
			}
		}

		$source = $needs_source ? get_post( $source_id ) : null;
		$vetoed = $needs_source && ! $source ? array_keys( self::POST_FIELD_MAP ) : [];
		$unread = false;
		$missed = [];

		// Batch all post-field syncs into one wp_update_post() call.
		if ( $source ) {
			foreach ( $fields as $field ) {
				if ( ! isset( $post_field_map[ $field ] ) ) {
					continue;
				}

				$prop = $post_field_map[ $field ];

				// post_parent points at the parent's translation in the sibling's OWN language; an untranslated parent
				// stays. Same rule and direction as sync_on_term_edit().
				if ( $field === 'post_parent' ) {
					// Only the default-language member moves the group (docs-ai/04-do-not-fix.md 2.16); skip just
					// this field so the other synced fields still travel.
					if ( ! $source_is_default_lang ) {
						continue;
					}

					$source_parent = (int) $source->post_parent;

					if ( $source_parent === 0 ) {
						$update[ $prop ] = 0;
						continue;
					}

					$parent_translations = $this->manager->get_translations( $source_parent );
					$translated_parent   = $parent_translations[ $target_lang_slug ] ?? 0;

					// No usable translated parent: skip post_parent for this sibling, keep other fields.
					if ( ! self::usable_parent( $translated_parent, $source->post_type ) ) {
						continue;
					}

					$update[ $prop ] = $translated_parent;
					continue;
				}

				// The publish date is the default-language member's: a translation's date (stamped when published or
				// created) would move the original's date and, with date permalinks, its URL. A floating date moves nothing.
				if ( $field === 'post_date' ) {
					if ( ! $source_is_default_lang || self::date_floats( $source ) ) {
						continue;
					}

					// With post_date_gmt and edit_date: wp_update_post() ignores an existing post's date without edit_date.
					$update['post_date']     = $source->post_date;
					$update['post_date_gmt'] = $source->post_date_gmt;
					$update['edit_date']     = true;
					continue;
				}

				$update[ $prop ] = $source->$prop;
			}

			// Drop every field the sibling already holds: wp_update_post() rewrites the row and fires the save hooks
			// even when nothing differs. This decides only whether to write.
			if ( count( $update ) > 1 ) {
				// The write puts every other column back as read here: read the stored row, not this request's older copy.
				if ( ! $dry_run ) {
					wp_cache_delete( $target_id, 'posts' );
				}

				$current = $dry_run ? get_post( $target_id ) : self::read_post( $target_id );

				// Unreadable: no write, as its other columns could not be kept; what it misses is noted, a missing post misses nothing.
				if ( ! $dry_run && ! $current instanceof \WP_Post ) {
					if ( false === $current ) {
						$missed = array_fill_keys( array_keys( array_intersect( self::POST_FIELD_MAP, array_keys( $update ) ) ), 'other' );
						self::log_missed( sprintf( 'the %s of translation %d was not updated: the translation could not be read.', implode( ', ', array_keys( $missed ) ), $target_id ) );
					}

					$update = [ 'ID' => $target_id ];
				}

				if ( $current instanceof \WP_Post ) {
					// The target is being saved, too: a column that save changed is the newer one and goes out with it.
					$saved = $dry_run || $this->taking ? [] : self::$rows_before[ $this->state_key( $target_id ) ] ?? [];

					$update = array_diff_key( $update, array_diff_assoc( $saved, self::row_values( $current ) ) );

					// Numeric columns compare as integers (post_author is a numeric
					// string on WP_Post), the rest as strings.
					$sibling_now = [
						'menu_order'     => (int) $current->menu_order,
						'post_author'    => (int) $current->post_author,
						'post_parent'    => (int) $current->post_parent,
						'comment_status' => (string) $current->comment_status,
						'ping_status'    => (string) $current->ping_status,
					];

					// wp_insert_post() replaces an empty value of these with its own default (closed, the type's
					// default, the current user), so an empty value is never "already held".
					$normalised_when_empty = [
						'post_author'    => true,
						'comment_status' => true,
						'ping_status'    => true,
					];

					foreach ( $sibling_now as $key => $sibling_value ) {
						if ( ! array_key_exists( $key, $update )
							|| ( isset( $normalised_when_empty[ $key ] ) && empty( $update[ $key ] ) ) ) {
							continue;
						}

						$incoming = is_int( $sibling_value ) ? (int) $update[ $key ] : (string) $update[ $key ];

						if ( $incoming === $sibling_value ) {
							unset( $update[ $key ] );
							$identical_fields_dropped = true;
						}
					}

					// The date trio is one package: without edit_date wp_update_post() restamps a floating sibling's
					// post_date (wp-includes/post.php). It is dropped only when nothing else is written.
					$other_fields = array_diff_key(
						$update,
						[
							'ID'            => true,
							'post_date'     => true,
							'post_date_gmt' => true,
							'edit_date'     => true,
						]
					);

					if ( $other_fields === []
						&& isset( $update['post_date'] )
						&& (string) $update['post_date'] === (string) $current->post_date
						&& (string) ( $update['post_date_gmt'] ?? '' ) === (string) $current->post_date_gmt ) {
						unset( $update['post_date'], $update['post_date_gmt'], $update['edit_date'] );
						$identical_fields_dropped = true;
					}
				}
			}

			foreach ( array_intersect( self::POST_FIELD_MAP, array_keys( $update ) ) as $field => $prop ) {
				if ( $stands( (string) $field ) ) {
					unset( $update[ $prop ] );
					$vetoed = null === $notes ? [ ...$vetoed, $field ] : $vetoed;
				}
			}

			if ( ! isset( $update['post_date'] ) ) {
				unset( $update['post_date_gmt'], $update['edit_date'] );
			}

			// Write only differing fields; an empty page_template keeps the stored one. A post_parent write carries
			// post_name too: core makes the slug unique among the new parent's children.
			if ( count( $update ) > 1 ) {
				if ( $dry_run ) {
					return true;
				}

				$sibling = get_post( $target_id );
				$writes  = array_keys( $update );

				if ( isset( $update['post_parent'] ) ) {
					$writes[] = 'post_name';
				}

				$unpin = $sibling instanceof \WP_Post ? self::keep_columns( $sibling, $writes ) : null;

				$update['page_template'] = '';

				/** @var array{ID: int, menu_order?: int, post_date?: string, post_date_gmt?: string, edit_date?: bool, post_author?: int, post_parent?: int, comment_status?: string, ping_status?: string, page_template: string} $update */
				try {
					require_once __DIR__ . '/ForeignForm.php';
					$result = ForeignForm::without( static fn() => wp_update_post( $update, true ) );
				} finally {
					if ( null !== $unpin ) {
						$unpin();
					}
				}

				// A vetoed update (WooCommerce stock or order-status guards) must not block the thumbnail and meta syncs.
				if ( is_wp_error( $result ) ) {
					$vetoed = [ ...$vetoed, ...array_keys( array_intersect( self::POST_FIELD_MAP, array_keys( $update ) ) ) ];

					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic; one line per vetoed sibling update.
						error_log( sprintf( 'PerfLocale ContentSync: wp_update_post failed for sibling %d: %s', $target_id, $result->get_error_message() ) );
					}
				}
			} elseif ( $identical_fields_dropped && ! $dry_run ) {
				// No write means no save_post purge for a sibling a sync reached under its lock: flush its caches so the
				// `perflocale/cache/flush_object` signal (CDN purges) still arrives.
				$this->cache->flush_object( $target_id, 'post' );
			}
		}

		$this->refused = array_diff_key( $this->refused, array_diff_key( self::POST_FIELD_MAP, array_flip( $vetoed ) ) ) + $missed;

		// Featured image (handled separately - uses set_post_thumbnail API).
		// A sibling whose language has its own copy of the image (media
		// duplicated per language by a migrated plugin) gets that copy.
		if ( $has_thumb ) {
			$thumbnail_id = null !== self::$source_image && self::$source_image[0] === $source_id ? self::$source_image[1] : self::stored_image( $source_id );

			// A failed read copies and clears nothing; no image clears a sibling's only when this request removed that very one.
			$image_id = $thumbnail_id ? $this->manager->attachment_in_language( $thumbnail_id, $target_lang_slug ) : 0;
			$writes   = self::$writes_before[ $this->state_key( $source_id ) ] ?? [];
			$before   = MirrorRows::TAKE === $mode ? null : $writes['featured_image'] ?? null;
			$had      = null === $before ? 0 : (int) reset( $before );
			// Written while what it was could not be read: a possible change.
			$gives    = $thumbnail_id || $had > 0 || $this->settling || ( null === $before && array_key_exists( 'featured_image', $writes ) ) || isset( self::$held_before[ $this->state_key( $source_id ) ]['featured_image'] );
			$asks     = $gives || MirrorRows::TAKE === $mode;
			// Without a key core returns the loaded rows as stored, unfiltered.
			$holds  = $asks ? ( $rows ? \PerfLocale\Util\Scalar::int( \PerfLocale\Admin\Typed::arr( \PerfLocale\Admin\Typed::arr( get_post_meta( $target_id ) )['_thumbnail_id'] ?? null )[0] ?? 0 ) : self::stored_image( $target_id ) ) : null;
			$unread = null === $thumbnail_id || ( $asks && null === $holds );

			if ( ( null !== $thumbnail_id && $image_id === $holds ) || ( 0 === $thumbnail_id && ! $gives && MirrorRows::TAKE !== $mode ) ) {
				unset( $this->refused['featured_image'] );
			} elseif ( null !== $thumbnail_id && null !== $holds && ! $stands( 'featured_image' ) ) {
				$had   = $had > 0 && $had !== $holds ? $this->manager->attachment_in_language( $had, $target_lang_slug ) : $had;
				$image = static fn( int $id ): array => $id > 0 ? [ (string) $id ] : [];

				if ( $dry_run ) {
					if ( $gives ) {
						return true;
					}
				} else {
					if ( MirrorRows::SEND === MirrorRows::decide( $image( $image_id ), $image( $holds ), null === $before ? null : $image( $had ), $mode, false ) ) {
						$image_id > 0 ? set_post_thumbnail( $target_id, $image_id ) : delete_post_thumbnail( $target_id );
					}

					if ( self::stored_image( $target_id ) === $image_id ) {
						$this->sent['featured_image'] = $image( $thumbnail_id );
						unset( $this->refused['featured_image'] );
					} elseif ( 0 === $thumbnail_id ) {
						$this->refused['featured_image'] = MirrorRows::CHANGE === $mode ? 'held' : ( $this->may_have_changed( $source_id, 'featured_image' ) ? 'other' : 'gap' );
					}
				}
			}
		}

		// Meta field syncs.
		$mirrored_meta_keys = [];
		$seeded_meta_keys   = [];

		if ( $has_meta ) {
			$relations = defined( 'PODS_VERSION' ) ? PodsRelations::for_sync( $source_id, $target_id ) : [];

			// A set, so the per-field membership test below stays constant-time
			// on posts with thousands of expanded repeater keys.
			$seed_set           = array_fill_keys( $seed_only, true );
			$cleared            = null;
			$sensitive_patterns = null;
			$least              = null;

			foreach ( $fields as $field ) {
				if ( $field === 'featured_image' || isset( $post_field_map[ $field ] ) ) {
					continue;
				}

				// Pods relations go one way, from the original, through Pods itself; one that may not be written stays as it is.
				if ( isset( $relations[ $field ] ) ) {
					$gives = $source_is_default_lang && ! isset( $seed_set[ $field ] );

					if ( $gives && PodsRelations::mirror( $source_id, $target_id, (string) $field, $relations[ $field ], $dry_run ) ) {
						if ( $dry_run ) {
							return true;
						}

						$mirrored_meta_keys[] = $field;
						$gives                = false;
					}

					// One way only: no note names it. The original's items that did not arrive leave the translation Outdated.
					if ( ! $gives || ! PodsRelations::mirror( $source_id, $target_id, (string) $field, $relations[ $field ], true ) ) {
						unset( $this->refused[ $field ] );
					}

					continue;
				}

				// SEED-ONLY keys: the translator owns the value. Copy only to a sibling with NO rows for the key; never delete.
				if ( isset( $seed_set[ $field ] ) ) {
					// Only from the default-language member: a value first typed on a translation is in its language.
					if ( ! $source_is_default_lang ) {
						continue;
					}

					if ( get_post_meta( $target_id, $field, false ) !== [] ) {
						continue;
					}

					$seed_values = get_post_meta( $source_id, $field, false );

					if ( $seed_values === [] || ( count( $seed_values ) === 1 && $seed_values[0] === '' ) ) {
						continue;
					}

					// No rows because the sibling's owner emptied the field, not
					// because it was never set: it stays empty. The read above
					// primed the sibling's meta cache, so this costs no query.
					$cleared ??= self::seed_cleared_keys( $target_id );

					if ( isset( $cleared[ $field ] ) || ( null !== self::stale_mark( $source_id ) && self::structure_differs( $source_id, $target_id, (string) $field, $seed_set, $mirrored_meta_keys ) ) ) {
						continue;
					}

					$seed_values = self::least_rows( $source_id, $seed_values, $least );

					if ( null === $seed_values ) {
						continue;
					}

					// A skip counts also for a row the write would leave out.
					if ( $dry_run && ! $rows ) {
						return true;
					}

					// An object of a class not loaded here: core's meta write throws on it, so the key is left out.
					if ( PostTranslationWrites::has_unreadable_row( $seed_values ) ) {
						continue;
					}

					if ( $dry_run ) {
						return true;
					}

					// A record of PerfLocale's earlier write of the field (from the primed cache) is renewed for this copy below.
					$recorded = [] !== (array) get_post_meta( $target_id, '_perflocale_meta_written', false );

					foreach ( $seed_values as $meta_value ) {
						/**
						 * Filters one seeded row before it is copied to a sibling that has no rows for the key.
						 *
						 * The Meta Box add-on takes a group's password sub-fields out here.
						 *
						 * @hook  perflocale/sync/seed_meta_value
						 * @since 1.0.7
						 *
						 * @param mixed  $meta_value Row as read from the source, unslashed.
						 * @param string $field      Meta key.
						 * @param int    $target_id  Sibling that receives the row.
						 * @param int    $source_id  Default-language member the row comes from.
						 */
						$meta_value = apply_filters( 'perflocale/sync/seed_meta_value', $meta_value, $field, $target_id, $source_id );

						// Core unslashes the key as it does the value.
						if ( false !== add_post_meta( $target_id, addslashes( (string) $field ), \PerfLocale\Helper::deep_slash( $meta_value ) ) ) {
							$seeded_meta_keys[ $field ] = $field;
						}
					}

					// Else the old record no longer matches and the seeded copy would read as a person's value.
					if ( $recorded ) {
						require_once __DIR__ . '/../MachineTranslation/MetaWritten.php';
						\PerfLocale\MachineTranslation\MetaWritten::note_copies( $target_id, $source_id, [ (string) $field ] );
					}

					continue;
				}

				// MIRROR keys: every source row over the target's, as far as MirrorRows::decide() allows it: a lack deletes only
				// what this request removed here (docs-ai/04-do-not-fix.md 2.15).
				$values        = (array) get_post_meta( $source_id, $field, false );
				$target_values = (array) get_post_meta( $target_id, $field, false );

				// Skip identical rows, before any filter: a title fix rewrites no builder JSON. Compare SERIALIZED forms: builder
				// meta can hold objects (Beaver nodes), which a strict array compare never matches.
				if ( self::same_rows( $target_values, $values ) ) {
					unset( $this->refused[ $field ] );
					continue;
				}

				if ( $stands( (string) $field ) ) {
					continue;
				}

				$values = self::least_rows( $source_id, $values, $least, true );

				// Not copied rather than cut, also to a sibling without a value.
				if ( null === $values ) {
					if ( $dry_run ) {
						return true;
					}

					$this->refused[ $field ] = 'cut';
					continue;
				}

				if ( self::same_rows( $target_values, $values ) ) {
					unset( $this->refused[ $field ] );
					continue;
				}

				// "Nothing" has several stored forms ([], '[]', '' or no row); a write takes them for equal, too.
				if ( $dry_run && MirrorRows::hash( MirrorRows::stored( $values ) ) === MirrorRows::hash( MirrorRows::stored( $target_values ) ) ) {
					continue;
				}

				$source_lacks = $values === [] || ( count( $values ) === 1 && $values[0] === '' );

				// A credential-named key is never deleted because the saved post lacks it: a new translation never
				// receives one, so its first save would delete the original's credential.
				if ( $source_lacks ) {
					$sensitive_patterns ??= PostTranslationManager::sensitive_meta_patterns();

					if ( PostTranslationManager::is_sensitive_meta_key( (string) $field, $sensitive_patterns ) ) {
						unset( $this->refused[ $field ] );
						continue;
					}
				}

				// For a skipped member a lack counts only when this request removed the value; a mark lasts while they differ. Rows that hold none (one empty row) lose nothing.
				if ( $dry_run && ! $rows ) {
					if ( ! $source_lacks || ( ( $this->settling || isset( self::$held_before[ $this->state_key( $source_id ) ][ $field ] ) ) && self::holds_value( array_values( $target_values ) ) ) ) {
						return true;
					}

					continue;
				}

				// An object of a class not loaded, or more than 64 levels: core cannot write such a row back.
				if ( PostTranslationWrites::has_unreadable_row( $values ) ) {
					$this->refused[ $field ] = $source_is_default_lang ? 'gap' : 'other';
					continue;
				}

				// "+ Create" left some of it out of the original: no value to align to.
				if ( MirrorRows::CHANGE !== $mode && self::is_copy_gap( $source_id, (string) $field ) ) {
					$this->refused[ $field ] = 'gap';
					continue;
				}

				// A lack does or says something only when this request wrote the field.
				if ( $rows ) {
					if ( ! $source_lacks || array_key_exists( $field, self::$writes_before[ $this->state_key( $source_id ) ] ?? [] ) || isset( self::$held_before[ $this->state_key( $source_id ) ][ $field ] ) ) {
						return true;
					}

					continue;
				}

				// The original's lack takes nothing from the post that is given its values.
				$before  = MirrorRows::TAKE === $mode ? null : self::$writes_before[ $this->state_key( $source_id ) ][ $field ] ?? null;
				$befores = null === $before ? [] : [ $before ];

				// A source whose markup is cleaned on the way: the others hold its earlier value cleaned.
				if ( null !== $before ) {
					$sent    = self::least_rows( $source_id, array_map( 'maybe_unserialize', $before ), $least );
					$befores = null === $sent || true !== $least ? $befores : [ $before, MirrorRows::stored( $sent ) ];
				}

				$read   = null;
				$beside = MirrorRows::CHANGE === $mode && MirrorRows::hash( MirrorRows::stored( $target_values ) ) === MirrorRows::hash( [] ) && $this->beside_refused( $source_id, (string) $field, $befores, $values );
				$answer = MirrorRows::put( $source_id, $target_id, (string) $field, $values, $befores, $mode, $beside, $read );

				if ( MirrorRows::KEEP === $answer ) {
					$this->refused[ $field ] = MirrorRows::ALIGN === $mode && ! $this->may_have_changed( $source_id, (string) $field ) ? 'gap' : ( $source_lacks && MirrorRows::CHANGE === $mode && null !== $read ? 'held' : 'other' );
					continue;
				}

				unset( $this->refused[ $field ] );

				if ( MirrorRows::SEND === $answer ) {
					$this->sent[ (string) $field ] = $read ?? [];
					$mirrored_meta_keys[]          = $field;
				}
			}
		}

		// A raw mirror leaves the sibling's generated builder CSS built from the old layout: signal it so an addon drops it.
		if ( $mirrored_meta_keys !== [] ) {
			/**
			 * Fires after full-mirror meta keys have been written to a sibling translation.
			 *
			 * Builder addons drop the sibling's generated CSS/asset caches here (Elementor's `_elementor_css`).
			 *
			 * @hook  perflocale/sync/after_mirror
			 * @since 1.0.0
			 *
			 * @param int                $source_id   Source post ID.
			 * @param int                $target_id   Sibling (target) post ID.
			 * @param array<int, string> $mirror_keys Mirror meta keys just written to the sibling.
			 */
			do_action( 'perflocale/sync/after_mirror', $source_id, $target_id, $mirrored_meta_keys );
		}

		// A late seed (a translation that had no rows of a key) leaves its generated builder CSS built without them.
		if ( $seeded_meta_keys !== [] ) {
			/**
			 * Fires after seed-only meta keys have been written to a sibling translation that had no rows for them.
			 *
			 * Builder addons drop the sibling's generated CSS/asset caches here, as on `perflocale/sync/after_mirror`.
			 *
			 * @hook  perflocale/sync/after_seed
			 * @since 1.0.8.3
			 *
			 * @param int                $source_id Default-language member the rows come from.
			 * @param int                $target_id Sibling that received them.
			 * @param array<int, string> $seed_keys Seed-only meta keys written to the sibling.
			 */
			do_action( 'perflocale/sync/after_seed', $source_id, $target_id, array_values( $seeded_meta_keys ) );
		}

		return $dry_run && ( $this->settling || $rows ) && ( null === $notes || $unread );
	}
}
