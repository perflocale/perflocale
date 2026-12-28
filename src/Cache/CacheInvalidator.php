<?php
/**
 * Cache invalidation handler.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listens to WordPress hooks and invalidates only the cache entries a change affects.
 */
final class CacheInvalidator {

	/**
	 * Cache manager instance.
	 *
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Post links that link_object() reported for the
	 * `perflocale/translation/linked` action it fires next, keyed by blog id
	 * and group id. on_translation_linked() removes the entry it handles.
	 *
	 * @var array<string, array{object: int, members: array<int, int>, displaced: int, left: array<int, int>}>
	 */
	private array $link_changes = [];

	/**
	 * Posts whose save_post is running and has not reached on_save_post()
	 * yet, as "<blog id>:<post id>", the innermost save last.
	 *
	 * @var array<int, string>
	 */
	private array $open_saves = [];

	/**
	 * Publicly served posts being deleted, as "<blog id>:<post id>", until deleted_post.
	 *
	 * @var array<string, true>
	 */
	private array $deleting_public = [];

	/**
	 * Posts an update took out of public view, as "<blog id>:<post id>", until their save_post ends.
	 *
	 * @var array<string, true>
	 */
	private array $losing_public = [];

	/**
	 * Posts an update moved to a type no page shows, as "<blog id>:<post id>", until on_save_post() cleared what the old type left.
	 *
	 * @var array<string, true>
	 */
	private array $turned_internal = [];

	/**
	 * Whether post_updated, save_post (last) and deleted_post are hooked: armed from cold handlers, never on a page view.
	 *
	 * @var bool
	 */
	private bool $loss_watched = false;

	/**
	 * Seconds between two whole-cache signals of a site while one request keeps taking posts out of public view.
	 */
	private const LOSS_SIGNAL_SECONDS = 5;

	/**
	 * When this request last signalled a visibility loss, by blog ID.
	 *
	 * @var array<int, int>
	 */
	private array $loss_signalled = [];

	/**
	 * Blogs with a visibility loss since that signal: owed another one.
	 *
	 * @var array<int, true>
	 */
	private array $loss_owed = [];

	/**
	 * Whether the end of the request sends what is owed.
	 *
	 * @var bool
	 */
	private bool $loss_end_hooked = false;

	/**
	 * Whether attachment_updated is hooked (on the first attachment save of the request).
	 *
	 * @var bool
	 */
	private static bool $attachments_watched = false;

	/**
	 * Posts whose slug, parent or status changed, as "<blog id>:<post id>", until on_save_post() told page caches.
	 *
	 * @var array<string, true>
	 */
	private static array $moved = [];

	/**
	 * Constructor.
	 *
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( CacheManager $cache ) {
		$this->cache = $cache;
	}

	/**
	 * Register hooks for cache invalidation: InvalidatorHooks' static forwarders to the `cache_invalidator` service.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		( new InvalidatorHooks() )->register_hooks();
	}

	/**
	 * Invalidate caches when a post is saved.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function on_save_post( int $post_id, ?\WP_Post $post = null ): void {
		$this->close_save( $post_id );

		$key   = get_current_blog_id() . ':' . $post_id;
		$moved = isset( self::$moved[ $key ] );
		$shown = isset( $this->turned_internal[ $key ] );
		unset( self::$moved[ $key ], $this->turned_internal[ $key ] );

		// Core passes null when it could not read the post after its UPDATE or it was deleted; some plugins pass one argument.
		$post ??= \PerfLocale\Translation\ContentSync::read_post( $post_id ) ?: null;

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// A checkout's order placeholder, a refund, a log: no page lists it, unless this save gave it that type.
		if ( ! $shown && \PerfLocale\Translation\SaveHookGuards::is_internal( $post ) ) {
			return;
		}

		// Skip revisions and autosaves.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->cache->flush_object( $post_id, 'post' );

		// Block templates are never a queried object, so they have no singular hreflang entry: skip the sweep.
		// Must stay after flush_object(): the Site Editor's Translations panel reads `translations_post_*`.
		// Narrow on purpose (is_template_type(), not ! is_post_type_viewable()): no other type changes.
		if ( \PerfLocale\Translation\BlockTemplateSupport::is_template_type( (string) get_post_type( $post_id ) ) ) {
			return;
		}

		// Hreflang is bidirectional: the siblings' cached alternates link back to this post.
		$this->clear_hreflang_for_post_and_siblings( $post_id );

		if ( $moved ) {
			$this->flush_siblings( $post_id );
		}
	}

	/**
	 * Tell page caches about the translations of a post whose URL or status changed: their pages link to it.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function flush_siblings( int $post_id ): void {
		foreach ( array_diff( $this->translation_group_post_ids( $post_id ), [ $post_id ] ) as $id ) {
			$this->cache->flush_object( $id, 'post' );
		}
	}

	/**
	 * Clear the hreflang group after an option its addresses are built from changed (InvalidatorHooks lists them; core
	 * fires update_option_{$option} only on a changed value), or a hierarchical post's slug or parent changed.
	 *
	 * One group bump, no descendant walk, as for a term rename. Any post's changed slug or parent is noted for flush_siblings().
	 *
	 * @param mixed ...$args The hook's arguments; post_updated: post ID, post after, post before.
	 * @return void
	 */
	public static function on_url_input_changed( mixed ...$args ): void {
		if ( 'post_updated' === current_filter() ) {
			$after  = $args[1] ?? null;
			$before = $args[2] ?? null;

			if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post
				|| ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) ) {
				return;
			}

			self::$moved[ get_current_blog_id() . ':' . $after->ID ] = true;

			if ( ! is_post_type_hierarchical( $after->post_type ) ) {
				return;
			}

			// A migration import ends with a flush that clears hreflang.
			if ( class_exists( \PerfLocale\Migration\MigrationRunner::class, false ) && \PerfLocale\Migration\MigrationRunner::importing() ) {
				return;
			}
		}

		\PerfLocale\Plugin::get_instance()->cache()->invalidate_group( 'perflocale_hreflang' );
	}

	/**
	 * Clear the hreflang of a post about to be deleted and of its translation
	 * siblings, while its translation link still names them.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function clear_hreflang_before_unlink( int $post_id ): void {
		self::forget_fallback_counts();

		$this->clear_hreflang_for_post_and_siblings( $post_id );
	}

	/**
	 * Record what a post link changed, for on_translation_linked().
	 *
	 * @internal Called by TranslationGroupRepository::link_object() through the plugin container, before it fires `perflocale/translation/linked`.
	 *
	 * @param int             $group_id        Group the post was linked to.
	 * @param int             $object_id       Linked post.
	 * @param array<int, int> $member_ids      The group's members after the link.
	 * @param int             $displaced_id    Post that held the language in the group, 0 for none.
	 * @param array<int, int> $left_member_ids Members of the groups the post left that still exist.
	 * @return void
	 */
	public function note_link_change( int $group_id, int $object_id, array $member_ids, int $displaced_id, array $left_member_ids ): void {
		// Membership changes the stored untranslated-content count.
		self::forget_fallback_counts();

		$this->link_changes[ get_current_blog_id() . ':' . $group_id ] = [
			'object'    => $object_id,
			'members'   => $member_ids,
			'displaced' => $displaced_id,
			'left'      => $left_member_ids,
		];
	}

	/**
	 * Clear the cached hreflang of the pages a post link changed.
	 *
	 * Acts on the links link_object() recorded with note_link_change(); for
	 * any other `perflocale/translation/linked` (a string translation, for
	 * one) it returns at once.
	 *
	 * @param mixed $group_id Group the object was linked to.
	 * @return void
	 */
	public function on_translation_linked( mixed $group_id = 0 ): void {
		$key = get_current_blog_id() . ':' . ( is_numeric( $group_id ) ? (int) $group_id : 0 );

		if ( ! isset( $this->link_changes[ $key ] ) ) {
			return;
		}

		$change = $this->link_changes[ $key ];
		unset( $this->link_changes[ $key ] );

		$this->clear_hreflang_after_member_change( $change['object'], $change['members'], $change['displaced'], $change['left'] );
	}

	/**
	 * Note the post a save_post run is for, when the run carries the post object.
	 *
	 * Only such a run is cleared by on_save_post(); a run fired with the post ID alone is not noted.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post object.
	 * @return void
	 */
	public function open_save( mixed $post_id = 0, mixed $post = null ): void {
		global $wp_current_filter;

		// The outermost save_post run starts with no save open; an entry left
		// over (a save that threw, or ran with on_save_post() detached) is
		// dropped.
		if ( 1 === count( array_keys( (array) $wp_current_filter, 'save_post', true ) ) ) {
			$this->open_saves = [];
		}

		if ( $post instanceof \WP_Post && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->open_saves[] = get_current_blog_id() . ':' . (int) $post_id;
		}
	}

	/**
	 * Remove the innermost open save of a post, as on_save_post() takes it.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function close_save( int $post_id ): void {
		$key = get_current_blog_id() . ':' . $post_id;

		for ( $i = count( $this->open_saves ) - 1; $i >= 0; --$i ) {
			if ( $this->open_saves[ $i ] === $key ) {
				array_splice( $this->open_saves, $i, 1 );

				return;
			}
		}
	}

	/**
	 * Whether save_post reaches on_save_post(): its hook holds InvalidatorHooks' forwarder, not this object.
	 *
	 * @return bool
	 */
	private static function save_handler_attached(): bool {
		return false !== has_action( 'save_post', [ InvalidatorHooks::class, 'on_save_post' ] );
	}

	/**
	 * Whether the save_post run in progress is this post's and on_save_post()
	 * will still clear the hreflang of the post and its group in it.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function save_will_clear( int $post_id ): bool {
		return [] !== $this->open_saves
			&& get_current_blog_id() . ':' . $post_id === $this->open_saves[ count( $this->open_saves ) - 1 ]
			&& doing_action( 'save_post' )
			&& self::save_handler_attached()
			&& ! wp_is_post_revision( $post_id )
			&& ! wp_is_post_autosave( $post_id );
	}

	/**
	 * Clear the cached hreflang of the pages whose alternates changed when a post joined a group or changed its language in one.
	 *
	 * Pages list their group's published members; inside the post's own save a change that moved no other post
	 * is left to on_save_post(). See docs-ai/11-code-rationale.md, "CacheInvalidator: hreflang after a group change".
	 *
	 * @internal Called by on_translation_linked() and, through the plugin container, by PostTranslationManager::set_post_language().
	 *
	 * @param int             $object_id       The post.
	 * @param array<int, int> $member_ids      Its group's members.
	 * @param int             $displaced_id    Post that left the group to make room for it, 0 for none.
	 * @param array<int, int> $left_member_ids Members of the groups it left that still exist.
	 * @return void
	 */
	public function clear_hreflang_after_member_change( int $object_id, array $member_ids, int $displaced_id = 0, array $left_member_ids = [] ): void {
		// A migration import ends with a flush that clears hreflang. class_exists() does not autoload: a process
		// that has not loaded the runner runs no import.
		if ( class_exists( \PerfLocale\Migration\MigrationRunner::class, false ) && \PerfLocale\Migration\MigrationRunner::importing() ) {
			return;
		}

		if ( \PerfLocale\Translation\BlockTemplateSupport::is_template_type( (string) get_post_type( $object_id ) ) ) {
			return;
		}

		$published = 'publish' === get_post_status( $object_id );
		$post_ids  = [];

		if ( $published || $displaced_id > 0 ) {
			$post_ids = array_merge( [ $object_id, $displaced_id ], $member_ids );
		}

		if ( $published ) {
			$post_ids = array_merge( $post_ids, $left_member_ids );
		}

		$post_ids = array_values( array_unique( array_filter( $post_ids, static fn( int $id ): bool => $id > 0 ) ) );

		if ( [] === $post_ids ) {
			return;
		}

		// A group with the static front page, the posts page or the Shop page retires the whole hreflang group: they
		// render under language-keyed buckets no post id addresses.
		$home = $this->has_home_object( $post_ids );

		// The post's own save clears the post and the group it is in when it
		// reaches on_save_post(): the same entries, when no other post left a
		// group and no home object is involved.
		if ( 0 === $displaced_id && [] === $left_member_ids && ! $home && $this->save_will_clear( $object_id ) ) {
			return;
		}

		$this->clear_singular_hreflang( $object_id, \PerfLocale\Enum\ObjectType::Post, 's', $post_ids );

		if ( $home ) {
			$this->cache->invalidate_group( 'perflocale_hreflang' );
		}
	}

	/**
	 * Clear hreflang transients for a post and all its translation siblings (each translation lists all others).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function clear_hreflang_for_post_and_siblings( int $post_id ): void {
		// A post's hreflang lives under the singular bucket; of the archive buckets only the shop's names pages. Keys
		// go through CacheManager, so the generation-prefixed L2 key and the derived L3 name both match.
		$this->clear_singular_hreflang( $post_id, \PerfLocale\Enum\ObjectType::Post, 's' );

		// The static front page, the posts page, the Shop page and their translations render under language-keyed
		// buckets no object id addresses, so their edit flushes the whole hreflang group.
		if ( $this->is_home_object( $post_id ) ) {
			$this->cache->invalidate_group( 'perflocale_hreflang' );
		}
	}

	/**
	 * Whether a post is the static front page, the posts page, WooCommerce's Shop page or a translation of the last two.
	 *
	 * Their edits change language-keyed hreflang: the posts page lists the languages it has a published sibling in, the
	 * shop names its published pages.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_home_object( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id ) {
			return true;
		}

		$listings = self::listing_pages();

		if ( [] === $listings || in_array( $post_id, $listings, true ) ) {
			return [] !== $listings;
		}

		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );

		foreach ( $repo->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
			if ( in_array( (int) $link->object_id, $listings, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The posts page and WooCommerce's Shop page (or its copy in the request's language: the same translation group).
	 *
	 * @return list<int>
	 */
	private static function listing_pages(): array {
		return array_values( array_filter( [ \PerfLocale\Util\Scalar::int( get_option( 'page_for_posts' ) ), \PerfLocale\Util\Scalar::int( get_option( 'woocommerce_shop_page_id' ) ) ], static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Whether these posts include the static front page, the posts page or the Shop page,
	 * the objects is_home_object() looks for.
	 *
	 * @param array<int, int> $post_ids Post IDs.
	 * @return bool
	 */
	private function has_home_object( array $post_ids ): bool {
		$front_page = get_option( 'page_on_front' );

		if ( 'page' === get_option( 'show_on_front' ) && is_numeric( $front_page ) && in_array( (int) $front_page, $post_ids, true ) ) {
			return true;
		}

		return [] !== array_intersect( self::listing_pages(), $post_ids );
	}

	/**
	 * Clear hreflang for a term and all its translation siblings by flushing the whole hreflang group.
	 *
	 * Paged archive buckets are not enumerable, and a `%category%` rename changes the permalink of every post
	 * beneath it.
	 *
	 * @param int    $term_id  Term ID (passed to the extension hook).
	 * @param string $taxonomy Taxonomy slug (unused; kept for the hook signature).
	 * @return void
	 */
	private function clear_hreflang_for_term_and_siblings( int $term_id, string $taxonomy = '' ): void {
		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );

		if ( ! $repo->has_any_groups() ) {
			return;
		}

		$this->cache->invalidate_group( 'perflocale_hreflang' );

		/** This hook is documented in clear_singular_hreflang(). */
		do_action( 'perflocale/cache/flush_archive_hreflang', $term_id );
	}

	/**
	 * Clear the singular hreflang of an object and its translation siblings in every active language.
	 *
	 * Uses CacheManager::delete_existing(), so every layer is cleared with the exact keys CacheManager wrote.
	 *
	 * @param int                         $object_id   Object id.
	 * @param \PerfLocale\Enum\ObjectType $object_type Post / Term / etc.
	 * @param string                      $key_letter  Singular bucket letter ('s' for posts).
	 * @param array<int, int>|null        $object_ids  The objects to clear, when the caller holds them; null for the object and its translation siblings.
	 * @return void
	 */
	private function clear_singular_hreflang(
		int $object_id,
		\PerfLocale\Enum\ObjectType $object_type,
		string $key_letter,
		?array $object_ids = null
	): void {
		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );

		// No groups: no siblings and no hreflang rows can exist.
		if ( ! $repo->has_any_groups() ) {
			return;
		}

		// Collect the siblings before any caller-side unlink (on_delete_post() calls this first), unless the
		// caller passes the objects.
		$links      = null === $object_ids ? $repo->get_translations( $object_id, $object_type ) : [];
		$object_ids = $object_ids ?? [ $object_id ];

		foreach ( $links as $link ) {
			$sibling_id = (int) $link->object_id;

			if ( $sibling_id > 0 && $sibling_id !== $object_id ) {
				$object_ids[] = $sibling_id;
			}
		}

		$languages = ( new \PerfLocale\Database\Repository\LanguageRepository( $this->cache ) )->get_active();

		// HreflangTags caches two entries per page: the HTML block under $key and the Link-header tag array under
		// 'tags_' . $key. Both go, or one path keeps the old alternates.
		$keys = [];

		foreach ( $object_ids as $oid ) {
			foreach ( $languages as $lang ) {
				$key    = 'perflocale_hreflang_' . $key_letter . '_' . $oid . '_' . (int) $lang->id;
				$keys[] = $key;
				$keys[] = 'tags_' . $key;
			}
		}

		$this->cache->delete_existing( $keys, 'perflocale_hreflang' );

		/**
		 * Extension hook: fires after PerfLocale's own hreflang invalidation
		 * so object-cache-backed installs can issue their own wipe.
		 *
		 * @hook perflocale/cache/flush_archive_hreflang
		 * @param int $object_id Object whose save, edit, delete or translation-group change triggered the flush.
		 */
		do_action( 'perflocale/cache/flush_archive_hreflang', $object_id );
	}

	/**
	 * Invalidate caches and remove translation link when a post is deleted.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_delete_post( int $post_id ): void {
			// Revisions hold no links, slugs or hreflang, yet wp_delete_post() fires delete_post for each one.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );

		// Still in the table here: deleted_post signals once the row is gone. No post to read: record (fail closed).
		if ( ! $post instanceof \WP_Post || $this->publicly_served( $post ) ) {
			$this->watch_visibility_loss();
			$this->deleting_public[ get_current_blog_id() . ':' . $post_id ] = true;
		}

		// Clear hreflang first: it finds the siblings through the translation link the unlink below removes.
		$this->clear_hreflang_for_post_and_siblings( $post_id );

		// Core reparents a deleted parent's children by a direct update (no post_updated): their paths move.
		if ( is_post_type_hierarchical( (string) get_post_type( $post_id ) ) ) {
			$this->cache->invalidate_group( 'perflocale_hreflang' );
		}

		// Remove the translation link so deleted posts don't leave stale references.
		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );
		$repo->unlink_by_object_id( $post_id, 'post' );

		$this->cache->flush_object( $post_id, 'post' );
	}

	/**
	 * Invalidate caches when a term is edited.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function on_edited_term( int $term_id, int $tt_id, string $taxonomy ): void {
		// Flushes the hreflang group, so the sibling archives of a renamed term drop the old URL.
		$this->clear_hreflang_for_term_and_siblings( $term_id, $taxonomy );

		$this->cache->flush_object( $term_id, 'term' );
	}

	/**
	 * Purge a translation after machine translation wrote its meta.
	 *
	 * Sends the purge signal again once the field values are final. Hreflang stays: it never reads meta.
	 *
	 * @param mixed $translation_id Translation post id.
	 * @param mixed $written_keys   Meta keys written by the run.
	 * @return void
	 */
	public function on_meta_translated( $translation_id = 0, $written_keys = [] ): void {
		$translation_id = is_numeric( $translation_id ) ? (int) $translation_id : 0;

		if ( $translation_id <= 0 || ! is_array( $written_keys ) || [] === $written_keys ) {
			return;
		}

		$this->cache->flush_object( $translation_id, 'post' );
	}

	/**
	 * Invalidate caches when a term is deleted.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @param mixed  $deleted_term Deleted term object.
	 * @return void
	 */
	public function on_delete_term( int $term_id, int $tt_id, string $taxonomy, mixed $deleted_term ): void {
		// Clear hreflang before the unlink, as in on_delete_post().
		$this->clear_hreflang_for_term_and_siblings( $term_id, $taxonomy );

		// Remove the translation link so deleted terms don't leave stale references.
		$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache );
		$repo->unlink_by_object_id( $term_id, 'term' );

		// Drop the term's slug_translations rows, which would otherwise orphan. The tables guard covers the
		// deactivation and uninstall ordering window.
		if ( \PerfLocale\Database\Schema::tables_exist() ) {
			global $wpdb;
			// Its old URL slugs (term_h1..term_h5) too.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_id = %d AND object_type IN ('term','term_h1','term_h2','term_h3','term_h4','term_h5')", \PerfLocale\Database\Schema::table( 'slug_translations' ), $term_id ) );

			// And its content_hashes row: ContentChangeDetector boots only in admin, REST and CLI, so its own
			// cleanup misses a term deleted elsewhere.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete(
				\PerfLocale\Database\Schema::table( 'content_hashes' ),
				[
					'object_id'   => $term_id,
					'object_type' => 'term',
				],
				[ '%d', '%s' ]
			);
		}

		$this->cache->flush_object( $term_id, 'term' );
	}

	/**
	 * Flush all language caches when languages are modified.
	 *
	 * @param mixed ...$args Hook arguments (ignored; the firing hooks have different signatures).
	 * @return void
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- variadic captures heterogeneous hook signatures we deliberately ignore.
	public function on_language_changed( mixed ...$args ): void {
		$this->cache->flush_languages();

		// Rewrite rules embed a regex of the language slugs, so they must be regenerated.
		update_option( 'perflocale_flush_rules', 1, true );
		delete_transient( 'perflocale_rewrites_verified' );
	}

	/**
	 * Invalidate the caches a settings save can stale. The per-key blocks
	 * are not exclusive: one save can change several kinds of keys.
	 *
	 * @param mixed ...$args Hook arguments (new_settings, old_settings); both needed (2 accepted args).
	 * @return void
	 */
	public function on_settings_changed( mixed ...$args ): void {
		$new_settings = $args[0] ?? [];
		$old_settings = $args[1] ?? [];

		// The settings a converted price is read from (MultiCurrency::load_currencies()); auto-sync is an operational key below.
		if ( is_array( $new_settings ) && is_array( $old_settings ) && class_exists( 'WC_Widget', false ) ) {
			foreach ( [ 'wc_currencies', 'wc_currency_per_lang', 'wc_exchange_rate_auto' ] as $key ) {
				if ( ( $new_settings[ $key ] ?? null ) !== ( $old_settings[ $key ] ?? null ) ) {
					\PerfLocale\WooCommerce\ExchangeRateSync::clear_widget_cache();
					break;
				}
			}
		}

		// A save of operational keys only (jobs, MT, ...) keeps the warmed hreflang entries.
		if ( is_array( $new_settings ) && is_array( $old_settings ) && $old_settings !== [] && OperationalSettings::only_these_changed( $new_settings, $old_settings ) ) {
			return;
		}

		// Language data underpins slug/hreflang derivation; this also bumps
		// the hreflang generation and sweeps its L3 rows.
		$this->cache->flush_languages();

		// Without both payloads there is nothing to diff: the flush above is all.
		if ( ! is_array( $new_settings ) || ! is_array( $old_settings ) || $old_settings === [] ) {
			return;
		}

		// SEO plugins' stored sitemaps were built under the old switch (no indexable reset: URLs are unchanged).
		if ( (bool) ( $new_settings['seo_sitemap_enabled'] ?? true ) !== (bool) ( $old_settings['seo_sitemap_enabled'] ?? true ) ) {
			\PerfLocale\Router\UrlBases\Publication::flush_seo_sitemaps();
		}

		// Fallback pages change status, robots or target with these: page caches must drop every page (flush_all's hook).
		if ( ( $new_settings['missing_translation_action'] ?? null ) !== ( $old_settings['missing_translation_action'] ?? null )
			|| ( $new_settings['language_fallbacks'] ?? null ) !== ( $old_settings['language_fallbacks'] ?? null ) ) {
			$this->cache->flush_all();
		}

		// URL settings shape the URLs in cached hreflang alternates and found-rows counts.
		$url_keys = [ 'url_mode', 'url_prefix_type', 'hide_default_prefix', 'excluded_paths', 'translate_slugs', 'language_domains' ];

		foreach ( $url_keys as $key ) {
			if ( ( $new_settings[ $key ] ?? null ) !== ( $old_settings[ $key ] ?? null ) ) {
				// invalidate_group(), not a bare bump: L3 transient names are not generation-aware.
				$this->cache->invalidate_group( 'perflocale_hreflang' );
				$this->cache->invalidate_group( 'perflocale_found_rows' );
				break;
			}
		}

		// Cached countries are the previous provider's or file's answers: the new one applies on the next visit.
		if ( ( $new_settings['geo_provider'] ?? null ) !== ( $old_settings['geo_provider'] ?? null )
			|| ( $new_settings['geo_database_path'] ?? null ) !== ( $old_settings['geo_database_path'] ?? null ) ) {
			$this->cache->invalidate_group( 'perflocale_geo_lookup' );
		}

		// Type translatability: cached hreflang alternates are not re-checked at serve time, and superseded
		// found-rows transients would linger.
		$trans_keys = [ 'translatable_post_types', 'translatable_taxonomies' ];

		foreach ( $trans_keys as $key ) {
			if ( ( $new_settings[ $key ] ?? null ) !== ( $old_settings[ $key ] ?? null ) ) {
				$this->cache->invalidate_group( 'perflocale_hreflang' );
				$this->cache->invalidate_group( 'perflocale_found_rows' );
				break;
			}
		}

		// String mode change: every active language's string cache goes (do not narrow it to one), and files
		// mode regenerates the .l10n.php files before the next front-end request.
		if ( ( $new_settings['string_translation_mode'] ?? null ) !== ( $old_settings['string_translation_mode'] ?? null ) ) {
			$lang_repo = new \PerfLocale\Database\Repository\LanguageRepository( $this->cache );
			$languages = $lang_repo->get_active();

			foreach ( $languages as $lang ) {
				$this->cache->delete( "all_str3_translations_{$lang->id}", 'perflocale_strings' );
			}

			require_once __DIR__ . '/CacheDiagnostics.php';
			CacheDiagnostics::forget_map_sizes( $this->cache, array_column( $languages, 'id' ) );

			$to_files = 'files' === ( $new_settings['string_translation_mode'] ?? '' );

			// The generated files' list, which pages read in files mode only; kept, as the next files run and the clean-up use it.
			wp_set_option_autoload( 'perflocale_l10n_manifest', $to_files );

			if ( $to_files ) {
					// Tells TranslationFileLoader the files are regenerating, so a first miss does not end its retries.
				if ( false === set_transient( 'perflocale_strings_regenerating', 1, 5 * MINUTE_IN_SECONDS ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic; without this flag files-mode strings may read untranslated until the next regen.
					error_log( 'PerfLocale: failed to set the strings-regenerating flag; files-mode strings may read untranslated until regeneration completes.' );
				}

				/**
				 * Fires when string translation mode is switched to files.
				 * Hooked by Bootstrap to run TranslationFileGenerator::generate_all().
				 *
				 * @hook perflocale/strings/regenerate_files
				 * @param CacheManager $cache Cache manager instance.
				 */
				do_action( 'perflocale/strings/regenerate_files', $this->cache );
			}
		}
	}

	/**
	 * Flush static caches on multisite blog switch.
	 *
	 * @param int $new_blog_id New blog ID (unused: the reset is blog-agnostic).
	 * @return void
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP switch_blog hook signature; reset_static() is blog-agnostic.
	public function on_switch_blog( int $new_blog_id ): void {
		// Only the request-scoped static caches: the persistent layers are per-blog already, and touching them
		// would fatal on a fresh subsite whose tables do not exist yet (switch_blog fires before the activator).
		$this->cache->reset_static();
	}

	/**
	 * Purge full-page caches for a post whose PUBLIC visibility changed.
	 *
	 * Resolves the group's front-end URLs itself: a page cache computes them in an admin request, without the
	 * language prefix. Narrow on purpose: only this post's group, never a global flush.
	 *
	 * @param string    $new_status New post status.
	 * @param string    $old_status Previous post status.
	 * @param \WP_Post|null $post   The post.
	 * @return void
	 */
	public function on_visibility_transition( $new_status, $old_status, $post = null ): void {
		// Every non-attachment wp_insert_post() fires this before post_updated.
		$this->watch_visibility_loss();

		if ( ! $post instanceof \WP_Post || $new_status === $old_status ) {
			return;
		}

		// Told by on_save_post(), or here in a request without it.
		if ( self::save_handler_attached() ) {
			self::$moved[ get_current_blog_id() . ':' . $post->ID ] = true;
		} else {
			$this->flush_siblings( (int) $post->ID );
		}

		$was_public = $this->status_is_public( (string) $old_status );
		$is_public  = $this->status_is_public( (string) $new_status );

		// Only a change in public readability can strand a cached page.
		if ( $was_public === $is_public ) {
			return;
		}

		// A public change alters every sibling's alternates. Where on_save_post() is hooked it clears them, so this
		// covers only requests without it (a publication in a front-end GET). Block templates have no singular entry.
		if ( ! self::save_handler_attached()
			&& ! \PerfLocale\Translation\BlockTemplateSupport::is_template_type( (string) $post->post_type ) ) {
			$this->clear_hreflang_for_post_and_siblings( (int) $post->ID );
		}

		// The stored count of untranslated content changes with any public change.
		self::forget_fallback_counts();

		$urls = array_values( array_unique( array_merge( $this->public_translation_urls( (int) $post->ID ), $this->fallback_aliases( (int) $post->ID ) ) ) );

		if ( $urls === [] ) {
			return;
		}

		/**
		 * Fires with every public URL affected by a visibility change.
		 *
		 * @hook perflocale/cache/purge_urls Purge these exact URLs from a full-page cache.
		 * @param array<int, string> $urls    Absolute front-end URLs, language prefixes included.
		 * @param int                $post_id The post whose visibility changed.
		 */
		do_action( 'perflocale/cache/purge_urls', $urls, (int) $post->ID );

		// No direct calls into page-cache plugins: their per-post purges (Breeze's, for one) also purge CDNs over
		// the network inside the save request. Sites hook `perflocale/cache/purge_urls` to their cache instead.
	}

	/**
	 * Hook the visibility-loss handlers once per request.
	 *
	 * @return void
	 */
	private function watch_visibility_loss(): void {
		if ( $this->loss_watched ) {
			return;
		}

		$this->loss_watched = true;
		add_action( 'post_updated', [ $this, 'on_post_updated' ], 20, 3 );
		add_action( 'save_post', [ $this, 'on_saved_post' ], PHP_INT_MAX, 1 );
		add_action( 'deleted_post', [ $this, 'on_deleted_post' ], 20, 1 );
	}

	/**
	 * Record a write that takes a publicly served post out of public view (on_saved_post() signals it) or to an internal type.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post_after  The post after the update.
	 * @param mixed $post_before The post before the update.
	 * @return void
	 */
	public function on_post_updated( $post_id, $post_after = null, $post_before = null ): void {
		if ( $post_before instanceof \WP_Post && $this->loses_public_view( $post_after, $post_before ) ) {
			$this->losing_public[ get_current_blog_id() . ':' . (int) $post_before->ID ] = true;
		}

		if ( $post_before instanceof \WP_Post && \PerfLocale\Translation\SaveHookGuards::is_internal( $post_after ) && ! \PerfLocale\Translation\SaveHookGuards::is_internal( $post_before ) ) {
			$this->turned_internal[ get_current_blog_id() . ':' . (int) $post_before->ID ] = true;
		}
	}

	/**
	 * Was the post publicly served before this write and not after? An unreadable after-state counts as lost (fail closed).
	 *
	 * @param mixed $post_after  The post after the write.
	 * @param mixed $post_before The post before the write.
	 * @return bool
	 */
	private function loses_public_view( mixed $post_after, mixed $post_before ): bool {
		return $post_before instanceof \WP_Post && $this->publicly_served( $post_before )
			&& ( ! $post_after instanceof \WP_Post || ! $this->publicly_served( $post_after ) );
	}

	/**
	 * Signal a recorded visibility loss once the save's own cache clears (save_post 999) have run.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $post_id Post ID (any type: other plugins fire this hook too).
	 * @return void
	 */
	public function on_saved_post( $post_id ): void {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		$key = get_current_blog_id() . ':' . (int) $post_id;

		if ( isset( $this->losing_public[ $key ] ) ) {
			unset( $this->losing_public[ $key ] );
			$this->signal_visibility_loss();
		}
	}

	/**
	 * `wp_insert_attachment_data` on every attachment save: BlockSkipFilter::keep_on_save() unchanged, and attachment_updated
	 * hooked once (core fires neither transition_post_status nor post_updated for an attachment).
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $data        Slashed attachment data about to be written.
	 * @param mixed $postarr     Sanitized arguments of the save.
	 * @param mixed $unsanitized Arguments of the save before the content filters.
	 * @return mixed
	 */
	public static function keep_attachment_save( mixed $data, mixed $postarr = [], mixed $unsanitized = [] ): mixed {
		if ( ! self::$attachments_watched ) {
			self::$attachments_watched = true;
			add_action( 'attachment_updated', [ self::class, 'on_attachment_updated' ], 20, 3 );
		}

		return \PerfLocale\Translation\BlockSkipFilter::keep_on_save( $data, $postarr, $unsanitized );
	}

	/**
	 * `attachment_updated`: signal at once; core returns after it, an attachment save fires no save_post (post.php:5440-5453).
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $post_id     Attachment ID.
	 * @param mixed $post_after  The attachment after the update.
	 * @param mixed $post_before The attachment before the update.
	 * @return void
	 */
	public static function on_attachment_updated( $post_id, $post_after = null, $post_before = null ): void {
		$invalidator = \PerfLocale\Plugin::get_instance()->get( 'cache_invalidator' );

		if ( $invalidator instanceof self && $invalidator->loses_public_view( $post_after, $post_before ) ) {
			$invalidator->signal_visibility_loss();
		}
	}

	/**
	 * Signal a full page-cache purge after a publicly served post was deleted.
	 *
	 * @since 1.0.8.3
	 *
	 * @param mixed $post_id Post ID (any type: other plugins fire this hook too).
	 * @return void
	 */
	public function on_deleted_post( $post_id ): void {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		$key = get_current_blog_id() . ':' . (int) $post_id;

		if ( isset( $this->deleting_public[ $key ] ) ) {
			unset( $this->deleting_public[ $key ] );
			$this->signal_visibility_loss();
		}
	}

	/**
	 * Can an anonymous visitor read this post: a public status (core's, inherit resolved), no password, and a viewable
	 * type or a synced pattern (core renders one only while published without a password, blocks/block.php:42)?
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function publicly_served( \WP_Post $post ): bool {
		$type = (string) $post->post_type;

		// empty(): core's post_password_required() treats "0" as no password.
		return empty( $post->post_password )
			&& ( 'wp_block' === $type || is_post_type_viewable( $type ) )
			&& $this->status_is_public( (string) get_post_status( $post ) );
	}

	/**
	 * Every cached page may hold the post (archives, feeds, aliases): no exact URL list can be proven complete.
	 *
	 * The first loss signals at once, later ones at most every LOSS_SIGNAL_SECONDS and once after the last: only a signal
	 * after a loss drops the pages visitors had cached again before it.
	 *
	 * @return void
	 */
	private function signal_visibility_loss(): void {
		$this->loss_owed[ get_current_blog_id() ] = true;
		$this->signal_owed( false );

		if ( [] === $this->loss_owed || $this->loss_end_hooked ) {
			return;
		}

		$this->loss_end_hooked = true;

		// Before a page cache sends its purge headers (LiteSpeed: shutdown 0); again for losses in later shutdown callbacks. Both
		// also run after core's fatal error page, which does not exit.
		add_action( 'shutdown', [ $this, 'signal_losses_at_end' ], PHP_INT_MIN, 0 );
		register_shutdown_function( [ $this, 'signal_losses_at_end' ] );

		// A run that goes on after its last loss: its next write or background action sends what is due.
		foreach ( [ 'save_post', 'deleted_post', 'added_post_meta', 'updated_post_meta', 'set_object_terms', 'updated_option', 'action_scheduler_after_execute' ] as $hook ) {
			add_action( $hook, [ $this, 'signal_due_losses' ], PHP_INT_MAX, 0 );
		}
	}

	/**
	 * Send the owed signals whose LOSS_SIGNAL_SECONDS are over.
	 *
	 * @internal Public only for its hooks.
	 * @since 1.0.8.3
	 * @return void
	 */
	public function signal_due_losses(): void {
		$this->signal_owed( false );
	}

	/**
	 * Send every owed signal: the request ends. A loss after this counts as a first one.
	 *
	 * @internal Public only for its hooks.
	 * @since 1.0.8.3
	 * @return void
	 */
	public function signal_losses_at_end(): void {
		$this->loss_end_hooked = false;
		$this->signal_owed( true );
		$this->loss_signalled = [];
	}

	/**
	 * signal_losses_at_end() of the shared invalidator, before an update replaces our own files (Util\OwnFilesReplaced).
	 *
	 * @internal
	 * @since 1.0.8.3
	 * @return void
	 */
	public static function flush_owed_signals(): void {
		$plugin      = \PerfLocale\Plugin::get_instance();
		$invalidator = $plugin->has( 'cache_invalidator' ) ? $plugin->get( 'cache_invalidator' ) : null;

		if ( $invalidator instanceof self ) {
			$invalidator->signal_losses_at_end();
		}
	}

	/**
	 * Fire the owed signals, each in its own blog.
	 *
	 * @param bool $all Also those whose LOSS_SIGNAL_SECONDS are not over.
	 * @return void
	 */
	private function signal_owed( bool $all ): void {
		foreach ( array_keys( $this->loss_owed ) as $blog ) {
			$now = time();
			$age = $now - ( $this->loss_signalled[ $blog ] ?? 0 );

			// A negative age is a clock set back: signal.
			if ( ! $all && $age >= 0 && $age < self::LOSS_SIGNAL_SECONDS ) {
				continue;
			}

			// Before the action: a listener that writes must not come back here for the same loss.
			unset( $this->loss_owed[ $blog ] );
			$this->loss_signalled[ $blog ] = $now;

			$switched = get_current_blog_id() !== $blog;

			if ( $switched ) {
				switch_to_blog( $blog );
			}

			try {
				/** This action is documented in src/Cache/CacheManager.php */
				do_action( 'perflocale/cache/flush_all' );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Is a post with this status readable by an anonymous visitor?
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	private function status_is_public( string $status ): bool {
		$object = get_post_status_object( $status );

		return is_object( $object ) && ! empty( $object->public );
	}

	/**
	 * Every post id in this post's translation group, including itself.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, int>
	 */
	private function translation_group_post_ids( int $post_id ): array {
		$ids = [ $post_id ];

		try {
			$repo  = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
			$links = $repo->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post );

			foreach ( $links as $link ) {
				$sibling = (int) $link->object_id;

				if ( $sibling > 0 ) {
					$ids[] = $sibling;
				}
			}
		} catch ( \Throwable $e ) {
			// A missing container or table must never block a status change.
			unset( $e );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Each group member's URL in every other active language: where it was, or now is, served as a fallback.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, string>
	 */
	private function fallback_aliases( int $post_id ): array {
		$urls = [];

		try {
			$plugin    = \PerfLocale\Plugin::get_instance();
			$converter = $plugin->get( 'url_converter' );
			$langs     = new \PerfLocale\Database\Repository\LanguageRepository( $this->cache );
			$members   = [];

			if ( ! $converter instanceof \PerfLocale\Router\UrlConverter ) {
				return [];
			}

			foreach ( ( new \PerfLocale\Database\Repository\TranslationGroupRepository( $this->cache ) )->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post ) as $link ) {
				if ( is_object( $link ) && isset( $link->object_id, $link->language_slug ) && is_numeric( $link->object_id ) && is_string( $link->language_slug ) ) {
					$members[ (int) $link->object_id ] = $link->language_slug;
				}
			}

			// An unlinked post is default-language content.
			if ( $members === [] ) {
				$default             = $langs->get_default();
				$members[ $post_id ] = $default !== null && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';
			}

			foreach ( $members as $id => $own ) {
				$permalink = get_permalink( $id );

				if ( ! is_string( $permalink ) || $permalink === '' ) {
					continue;
				}

				foreach ( $langs->get_active() as $lang ) {
					$slug = isset( $lang->slug ) && is_string( $lang->slug ) ? $lang->slug : '';

					if ( $slug !== '' && $slug !== $own ) {
						$alias = $converter->convert( $permalink, $slug );

						if ( $alias !== '' ) {
							$urls[] = $alias;
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			// A missing container or table must never block a status change.
			unset( $e );
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Front-end URLs for every post in this post's translation group.
	 *
	 * Uses get_permalink() on purpose: it gives the URL a visitor requests, even in this admin request. URLs that
	 * cannot be resolved are skipped, never guessed.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, string>
	 */
	private function public_translation_urls( int $post_id ): array {
		$urls = [];

		foreach ( $this->translation_group_post_ids( $post_id ) as $id ) {
			$permalink = get_permalink( $id );

			if ( is_string( $permalink ) && $permalink !== '' ) {
				$urls[] = $permalink;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Drop the stored untranslated-content count (Admin\SiteHealth\FallbackPages::OPTION) unless it is confirmed absent.
	 * Read first: delete_option() costs a query even without the row; a read that failed deletes (it proves nothing).
	 *
	 * @internal Also TranslationGroupWrites (term links).
	 * @return void
	 */
	public static function forget_fallback_counts(): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$queries = $wpdb->num_queries;

		if ( false === get_option( 'perflocale_fallback_counts' ) && ( $wpdb->num_queries === $queries || '' === $wpdb->last_error ) ) {
			return;
		}

		delete_option( 'perflocale_fallback_counts' );
	}
}
