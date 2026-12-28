<?php
/**
 * Menu and synced-pattern references stored in translated templates and
 * template parts.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\MachineTranslation\WrittenRecord;
use PerfLocale\Settings;
use PerfLocale\Translation\TemplateRefs\RefCommit;
use PerfLocale\Translation\TemplateRefs\RefOutbox;
use PerfLocale\Translation\TemplateRefs\RefPageRead;
use PerfLocale\Translation\TemplateRefs\RefPlan;
use PerfLocale\Translation\TemplateRefs\RefRecord;
use PerfLocale\Translation\TemplateRefs\RefRecordStore;
use PerfLocale\Util\BlockGrammar;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Points the menu and pattern refs of stored translated templates at that language's translations.
 *
 * The Site Editor edits the stored template, so a render-time swap alone would let
 * "Header (de)" edit the original menu. A reference the user changed or switched back
 * is never rewritten: see docs-ai/11-code-rationale.md, "TemplateBlockRefs: the rules".
 */
final class TemplateBlockRefs {

	/**
	 * Referenced post type => the core block that references it by `ref`.
	 *
	 * @var array<string, string>
	 */
	private const TARGETS = [
		'wp_navigation' => 'navigation',
		'wp_block'      => 'block',
	];

	/**
	 * Post types whose translations hold the references.
	 *
	 * @var array<int, string>
	 */
	private const CONTAINERS = [ 'wp_template', 'wp_template_part' ];

	/**
	 * Statuses the block editor opens, per referenced post type. core's
	 * Navigation block treats any other menu status as missing; core/block
	 * shows a pattern the REST route returns in the edit context.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const OPENABLE = [
		'wp_navigation' => [ 'publish', 'draft' ],
		'wp_block'      => [ 'publish', 'draft', 'pending' ],
	];

	/**
	 * Noted links processed early once this many wait, and the size of one
	 * post-type query.
	 */
	private const QUEUE_LIMIT = 500;

	/**
	 * Post meta of a removed menu or pattern translation: its source and, per container,
	 * the blocks its removal pointed back ({@see RefRecord}). Its restore points exactly those again.
	 */
	public const FALLBACK_META = '_perflocale_ref_fallback';

	/**
	 * Post meta of a container translation: the blocks these rules wrote ({@see RefRecord}).
	 * A block naming the source where its entry says another id was written was switched back.
	 */
	public const REWRITTEN_META = '_perflocale_ref_rewritten';

	/**
	 * Statuses a back target may have at commit (any but trash, auto-draft, inherit).
	 *
	 * @var array<int, string>
	 */
	private const LIVE = [ 'publish', 'draft', 'pending', 'private', 'future' ];

	/**
	 * Containers a menu or pattern event reads and rewrites in the request
	 * that made the change; the rest goes to a job.
	 */
	private const SYNC_LIMIT = 20;

	/**
	 * Kinds of fan-out over one language's containers: `forward` (source to its
	 * translation), `back` (removed translation to its source, recorded), `left`
	 * (to the language's own member), `restore` (the recorded ones again; never queued).
	 *
	 * @var array<int, string>
	 */
	private const KINDS = [ 'forward', 'back', 'left', 'restore' ];

	/**
	 * While the upgrade backfill runs ({@see self::backfill_page()}): the rules
	 * apply to every container, whoever the current user is.
	 *
	 * @var bool
	 */
	private static bool $system = false;

	/**
	 * While a TemplateRefsFanoutJob page runs (a back task then names the menu it left as gone).
	 *
	 * @var bool
	 */
	private static bool $job = false;

	/**
	 * Why the last localise_container() call that returned null failed: a write_container()
	 * cause ('database', 'conflict', 'busy', 'grammar', 'parser', 'record', 'denied', ...); '' otherwise.
	 *
	 * @var string
	 */
	private static string $write_failure = '';

	/**
	 * References rewritten by the writes of this request (the backfill reports it).
	 *
	 * @var int
	 */
	private static int $rewritten = 0;

	/**
	 * This request's own rewrites per blog and container: md5 of the content before => md5 after ({@see self::rewritten_hash()}).
	 *
	 * @var array<int, array<int, array<string, string>>>
	 */
	private static array $rewrites = [];

	/**
	 * Posts linked in this request and not processed yet, by blog.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $queue = [];

	/**
	 * Menus and patterns that changed language in this request, by blog:
	 * post id => the language id they left.
	 *
	 * @var array<int, array<int, int>>
	 */
	private static array $left = [];

	/**
	 * Whether the end-of-request handlers are attached.
	 *
	 * @var bool
	 */
	private static bool $flush_attached = false;

	/**
	 * Post types a save hook passed for posts about to be linked, by blog: post
	 * id => post type. An entry goes when the post's cache is cleaned, since its
	 * type may have changed.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static array $known_types = [];

	/**
	 * Whether forget_known_type() is attached to `clean_post_cache`.
	 *
	 * @var bool
	 */
	private static bool $forget_attached = false;

	/**
	 * A translation was created: `perflocale/translation/created`.
	 *
	 * @param mixed $new_id      New translation's id.
	 * @param mixed $object_type 'post' or 'term'.
	 * @param mixed $target_slug Language slug of the new translation.
	 * @return void
	 */
	public static function on_created( $new_id, $object_type = '', $target_slug = '' ): void {
		if ( 'post' !== $object_type || ! is_numeric( $new_id ) || ! is_string( $target_slug ) || '' === $target_slug ) {
			return;
		}

		$post = get_post( (int) $new_id );

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		if ( isset( self::TARGETS[ $post->post_type ] ) ) {
			self::target_available( $post );
		} elseif ( in_array( $post->post_type, self::CONTAINERS, true ) ) {
			self::localise_container( $post, $target_slug );
		} else {
			return;
		}

		// The create linked the post just before this ran: that note is done.
		unset( self::$queue[ get_current_blog_id() ][ $post->ID ] );
	}

	/**
	 * The type of a post that is about to be linked, from the post object a
	 * save hook passed ({@see \PerfLocale\Bootstrap::auto_assign_default_language()}),
	 * so the end-of-request rules do not read the post again to learn it.
	 *
	 * @param int    $post_id   Post id.
	 * @param string $post_type Its type.
	 * @return void
	 */
	public static function note_known_type( int $post_id, string $post_type ): void {
		if ( $post_id <= 0 || '' === $post_type ) {
			return;
		}

		$blog = get_current_blog_id();

		if ( count( self::$known_types[ $blog ] ?? [] ) >= self::QUEUE_LIMIT ) {
			self::$known_types[ $blog ] = [];
		}

		self::$known_types[ $blog ][ $post_id ] = $post_type;

		if ( ! self::$forget_attached ) {
			self::$forget_attached = true;
			add_action( 'clean_post_cache', [ self::class, 'forget_known_type' ], 10, 1 );
		}
	}

	/**
	 * `clean_post_cache`: a post's cached row was dropped, so the type noted
	 * for it may be stale; relevant_types() reads it again.
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 */
	public static function forget_known_type( $post_id ): void {
		if ( is_numeric( $post_id ) ) {
			unset( self::$known_types[ get_current_blog_id() ][ (int) $post_id ] );
		}
	}

	/**
	 * A non-user write (machine translation, XLIFF import) replaced a template
	 * translation's content: its rewrite record does not describe it, so it goes
	 * and the forward rules run on the new content, as for a new translation.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function content_replaced( int $post_id ): void {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::CONTAINERS, true ) ) {
			return;
		}

		if ( ! self::$system && is_user_logged_in() && ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
			return;
		}

		// The record goes by compare-and-set on the bytes read; a failed read or write keeps it, and so does a replay:
		// a record of these very bytes was written by the first run's rewrite.
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$read = RefRecordStore::read( $post_id, self::REWRITTEN_META );
			$rows = RefRecordStore::ROW === $read['state'] ? RefPageRead::page( [ $post_id ] ) : null;
			$now  = null === $rows ? null : RefRecord::rewritten( RefRecordStore::decode( $read['raw'] ) );

			if ( null === $rows || ( null !== $now && null === $now['pending'] && isset( $rows[ $post_id ] ) && $now['post'] === md5( $rows[ $post_id ]['content'] ) ) ) {
				break;
			}

			$gone = RefRecordStore::delete( $read['meta_id'], $read['raw'] );

			if ( true === $gone ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}

			if ( false !== $gone ) {
				break;
			}
		}

		$context = self::context();
		$slug    = null === $context ? false : array_search( $post_id, $context['manager']->get_translations( $post_id ), true );

		if ( is_string( $slug ) ) {
			self::localise_container( $post, $slug );
		}
	}

	/**
	 * A post was linked to a translation group or changed its language there.
	 *
	 * Called where the linked object is known to be a post. Only notes it; the
	 * rules run once at the end of the request.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function note_post_link( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		$blog = get_current_blog_id();

		self::$queue[ $blog ][ $post_id ] = true;

		if ( ! self::$flush_attached ) {
			self::$flush_attached = true;
			add_filter( 'rest_request_after_callbacks', [ self::class, 'flush_after_rest' ], 10, 1 );
			add_action( 'shutdown', [ self::class, 'flush' ], 1 );
		}

		if ( count( self::$queue[ $blog ] ) >= self::QUEUE_LIMIT ) {
			self::flush();
		}
	}

	/**
	 * A post changed its language inside its translation group
	 * ({@see PostTranslationManager::set_post_language()}).
	 *
	 * Noted like a link; a menu or pattern also has the references to it in the
	 * containers of the language it left pointed back.
	 *
	 * @param int $post_id          Post id.
	 * @param int $left_language_id Language it had before.
	 * @return void
	 */
	public static function note_language_change( int $post_id, int $left_language_id ): void {
		if ( $post_id > 0 && $left_language_id > 0 ) {
			self::$left[ get_current_blog_id() ][ $post_id ] = $left_language_id;
		}

		self::note_post_link( $post_id );
	}

	/**
	 * Of some restored post ids, the linked menus, patterns, templates and parts:
	 * one query per QUEUE_LIMIT ids. A paged restore merges the pages and calls
	 * process_restored() once.
	 *
	 * @param array<int, int> $post_ids Post ids the restore linked.
	 * @return array<int, string> Post id => post type.
	 */
	public static function restored_types( array $post_ids ): array {
		if ( [] === $post_ids ) {
			return [];
		}

		$wanted = array_merge( array_keys( self::TARGETS ), self::CONTAINERS );

		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		// Placeholders only: one %s per type.
		$in_types = implode( ',', array_fill( 0, count( $wanted ), '%s' ) );
		$restored = array_values( array_filter( array_unique( array_map( 'intval', $post_ids ) ), static fn( int $id ): bool => $id > 0 ) );
		$types    = [];

		foreach ( array_chunk( $restored, self::QUEUE_LIMIT ) as $chunk ) {
			// Placeholders only: one %d per id.
			$in_ids = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- built from placeholders only; the lists are spread.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT p.ID, p.post_type FROM %i p INNER JOIN %i l ON l.object_id = p.ID AND l.type = 'post' WHERE p.ID IN ({$in_ids}) AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND p.post_type IN ({$in_types})", $wpdb->posts, $wpdb->prefix . 'perflocale_translation_links', ...$chunk, ...$wanted ) );

			foreach ( (array) $rows as $row ) {
				if ( isset( $row->ID, $row->post_type ) && is_numeric( $row->ID ) && is_string( $row->post_type ) ) {
					$types[ (int) $row->ID ] = $row->post_type;
				}
			}
		}

		return $types;
	}

	/**
	 * Run the rules once for restored posts of known type
	 * ({@see self::restored_types()}). A failure leaves the references as
	 * they were, which the Site Editor notice shows.
	 *
	 * @param array<int, string> $types Post id => post type.
	 * @return void
	 */
	public static function process_restored( array $types ): void {
		if ( [] === $types ) {
			return;
		}

		try {
			self::process_types( $types );
		} catch ( \Throwable $e ) {
			// The restore itself is written.
			unset( $e );
		}
	}

	/**
	 * Process the noted links when a REST route has answered, so the response
	 * reaches the client with the containers already pointing at the right
	 * menus and patterns.
	 *
	 * @param mixed $response Route response.
	 * @return mixed The response, unchanged.
	 */
	public static function flush_after_rest( $response ) {
		self::flush();

		return $response;
	}

	/**
	 * Process every noted link, each in the blog it was noted in.
	 *
	 * @return void
	 */
	public static function flush(): void {
		$queues      = self::$queue;
		$lefts       = self::$left;
		$known       = self::$known_types;
		self::$queue = [];
		self::$left  = [];

		self::$known_types = [];

		foreach ( array_unique( array_merge( array_keys( $queues ), array_keys( $lefts ) ) ) as $blog ) {
			$ids  = array_keys( $queues[ $blog ] ?? [] );
			$left = $lefts[ $blog ] ?? [];

			if ( [] === $ids && [] === $left ) {
				continue;
			}

			$switched = is_multisite() && $blog !== get_current_blog_id();

			if ( $switched ) {
				switch_to_blog( $blog );
			}

			try {
				self::process_left( $left );
				self::process_links( $ids, $known[ $blog ] ?? [] );
			} catch ( \Throwable $e ) {
				// The links themselves are written; a failure here leaves the
				// references as they were, which the Site Editor notice shows.
				unset( $e );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * The container translations the upgrade backfill reads after one id, in id
	 * order: non-default, not trashed, content holding a `ref`. Null when they
	 * could not be read: "could not read" is never "nothing to read".
	 *
	 * @param int $after Last id read, 0 to start.
	 * @param int $limit Rows to read.
	 * @return array<int, int>|null Container id => language id, or null.
	 */
	private static function backfill_rows( int $after, int $limit ): ?array {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$context = self::context();
		$default = null === $context ? null : $context['languages']->get_default();
		$default = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		if ( 0 === $default ) {
			return null;
		}

		$from = "FROM %i p
			INNER JOIN %i l ON l.object_id = p.ID AND l.type = 'post' AND l.language_id <> %d
			WHERE p.ID > %d
			  AND p.post_type IN ( %s, %s )
			  AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
			  AND p.post_content LIKE %s";
		$args = [ $wpdb->posts, $wpdb->prefix . 'perflocale_translation_links', $default, $after, self::CONTAINERS[0], self::CONTAINERS[1], '%' . $wpdb->esc_like( '"ref"' ) . '%' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only (in $from).
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, l.language_id ' . $from . ' ORDER BY p.ID LIMIT %d', ...array_merge( $args, [ $limit ] ) ) );

		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		$out = [];

		foreach ( (array) $rows as $row ) {
			if ( isset( $row->ID, $row->language_id ) && is_numeric( $row->ID ) && is_numeric( $row->language_id ) ) {
				$out[ (int) $row->ID ] = (int) $row->language_id;
			}
		}

		return $out;
	}

	/**
	 * One page of the upgrade backfill: localise_container() for existing container translations.
	 *
	 * Runs for every container whoever the current user is: a rewrite only points a
	 * reference at the same group's member in the container's language, which the
	 * page already renders.
	 *
	 * @param int        $after Last container id read, 0 to start.
	 * @param int        $limit Containers per page.
	 * @param float|null $until A microtime( true ) deadline, checked after each container; null: none.
	 * @return array{next: int, read: int, updated: int, references: int, error: bool, failed: int, cause: string} next
	 *         is 0 after the last page; on a failed write, failed is its id and cause 'database' or 'conflict'.
	 */
	public static function backfill_page( int $after, int $limit, ?float $until = null ): array {
		$rows    = self::backfill_rows( $after, max( 1, $limit ) );
		$context = self::context();
		$updated = 0;
		$before  = self::$rewritten;
		$slugs   = [];

		if ( ! is_array( $rows ) || null === $context ) {
			return [
				'next'       => $after,
				'read'       => 0,
				'updated'    => 0,
				'references' => 0,
				'error'      => true,
				'failed'     => 0,
				'cause'      => '',
			];
		}

		// One batch read per kind for the page instead of reads per container.
		self::prime_page( array_keys( $rows ), $context );

		$read    = 0;
		$last    = $after;
		$failed  = 0;
		$cause   = '';
		$stopped = false;

		self::$system = true;

		try {
			foreach ( $rows as $id => $language_id ) {
				if ( ! isset( $slugs[ $language_id ] ) ) {
					$language              = $context['languages']->find( $language_id );
					$slugs[ $language_id ] = is_object( $language ) && isset( $language->slug ) && is_string( $language->slug ) ? $language->slug : '';
				}

				$post    = get_post( $id );
				$written = '' !== $slugs[ $language_id ] && $post instanceof WP_Post ? self::localise_container( $post, $slugs[ $language_id ] ) : false;

				// A write that failed stops the page at this container: the
				// page is an error, and the backfill is not recorded as done.
				if ( null === $written ) {
					$failed = $id;
					$cause  = self::$write_failure;
					break;
				}

				if ( $written ) {
					++$updated;
				}

				++$read;
				$last = $id;

				if ( null !== $until && microtime( true ) >= $until && $read < count( $rows ) ) {
					$stopped = true;
					break;
				}
			}
		} finally {
			self::$system = false;
		}

		if ( $failed > 0 ) {
			return [
				'next'       => $last,
				'read'       => $read,
				'updated'    => $updated,
				'references' => self::$rewritten - $before,
				'error'      => true,
				'failed'     => $failed,
				'cause'      => $cause,
			];
		}

		return [
			'next'       => $stopped ? $last : ( count( $rows ) < max( 1, $limit ) ? 0 : (int) array_key_last( $rows ) ),
			'read'       => $read,
			'updated'    => $updated,
			'references' => self::$rewritten - $before,
			'error'      => false,
			'failed'     => 0,
			'cause'      => '',
		];
	}

	/**
	 * Read what the rules read for a page of containers, one batch per kind:
	 * posts, meta, groups, originals, and the menus and patterns they name.
	 *
	 * @param array<int, int>                                                                        $ids     Container ids.
	 * @param array{manager: PostTranslationManager, languages: LanguageRepository, default: string} $context Services.
	 * @return void
	 */
	private static function prime_page( array $ids, array $context ): void {
		$groups = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );

		_prime_post_caches( $ids, false, false );
		update_meta_cache( 'post', $ids );

		if ( ! $groups instanceof \PerfLocale\Database\Repository\TranslationGroupRepository ) {
			return;
		}

		$groups->prime_translations( \PerfLocale\Enum\ObjectType::Post, $ids );

		$originals = [];
		$refs      = [];

		foreach ( $ids as $id ) {
			$original = (int) ( $context['manager']->get_translations( $id )[ $context['default'] ] ?? 0 );

			if ( $original > 0 && $original !== $id ) {
				$originals[] = $original;
			}

			$post = get_post( $id );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			foreach ( self::TARGETS as $block ) {
				$refs = array_merge( $refs, self::block_refs( (string) $post->post_content, $block ) );
			}
		}

		$refs = array_values( array_unique( $refs ) );

		_prime_post_caches( array_merge( $originals, $refs ), false, false );

		if ( [] === $refs ) {
			return;
		}

		$groups->prime_translations( \PerfLocale\Enum\ObjectType::Post, $refs );

		$targets = [];

		foreach ( $refs as $ref ) {
			$targets = array_merge( $targets, array_values( $context['manager']->get_translations( $ref ) ) );
		}

		_prime_post_caches( array_values( array_unique( $targets ) ), false, false );
	}

	/**
	 * Run the rules for the groups of some linked posts.
	 *
	 * @param array<int, int>    $ids   Linked post ids.
	 * @param array<int, string> $known Post id => type a save hook passed ({@see self::note_known_type()}).
	 * @return void
	 */
	private static function process_links( array $ids, array $known = [] ): void {
		$types = self::relevant_types( $ids, $known );

		if ( [] !== $types ) {
			self::process_types( $types );
		}
	}

	/**
	 * Run the rules for the groups of some posts of known type.
	 *
	 * @param array<int, string> $types Post id => post type (a referenced or container type).
	 * @return void
	 */
	private static function process_types( array $types ): void {
		$context = self::context();

		if ( null === $context ) {
			return;
		}

		$seen = [];

		foreach ( $types as $id => $type ) {
			foreach ( $context['manager']->get_translations( $id ) as $slug => $member ) {
				if ( $slug === $context['default'] || isset( $seen[ $member ] ) ) {
					continue;
				}

				$seen[ $member ] = true;
				$post            = get_post( $member );

				if ( ! $post instanceof WP_Post || $post->post_type !== $type ) {
					continue;
				}

				if ( isset( self::TARGETS[ $type ] ) ) {
					self::target_available( $post );
				} else {
					self::localise_container( $post, $slug );
				}
			}
		}
	}

	/**
	 * Point the references to menus and patterns that left a language back, in
	 * that language's containers ({@see self::left_target()}).
	 *
	 * @param array<int, int> $left Post id => the language id it left.
	 * @return void
	 */
	private static function process_left( array $left ): void {
		if ( [] === $left ) {
			return;
		}

		$context = self::context();

		if ( null === $context ) {
			return;
		}

		foreach ( $left as $post_id => $language_id ) {
			$post     = get_post( $post_id );
			$language = $context['languages']->find( $language_id );
			$slug     = is_object( $language ) && isset( $language->slug ) && is_string( $language->slug ) ? $language->slug : '';

			// The default language's containers are the originals: never rewritten.
			if ( ! $post instanceof WP_Post || ! isset( self::TARGETS[ $post->post_type ] ) || '' === $slug || $slug === $context['default'] ) {
				continue;
			}

			$to = self::left_target( $post, $slug, $context );

			if ( $to > 0 ) {
				self::fan_out( 'left', $language_id, $post->post_type, $post->ID, $to );
			}
		}
	}

	/**
	 * Where the references to a menu or pattern that left a language point
	 * in that language's containers: the language's own member of its group
	 * when the editor opens it, else 0 (never the default-language member).
	 *
	 * @param WP_Post                                                                                $post    Menu or pattern that left.
	 * @param string                                                                                 $slug    The language it left.
	 * @param array{manager: PostTranslationManager, languages: LanguageRepository, default: string} $context Services.
	 * @return int
	 */
	private static function left_target( WP_Post $post, string $slug, array $context ): int {
		$translations = $context['manager']->get_translations( $post->ID );
		$own          = (int) ( $translations[ $slug ] ?? 0 );
		$own_post     = $own > 0 && $own !== $post->ID ? get_post( $own ) : null;

		return $own_post instanceof WP_Post && self::is_openable( $own_post, $post->post_type ) ? $own : 0;
	}

	/**
	 * Post type of each id that is a referenced or container type. A type a
	 * save hook passed is used as it is; posts in the cache are read there;
	 * the rest in one query per QUEUE_LIMIT ids.
	 *
	 * @param array<int, int>    $ids   Post ids.
	 * @param array<int, string> $known Post id => type a save hook passed.
	 * @return array<int, string> Post id => post type.
	 */
	private static function relevant_types( array $ids, array $known = [] ): array {
		$wanted  = array_merge( array_keys( self::TARGETS ), self::CONTAINERS );
		$types   = [];
		$missing = [];

		foreach ( $ids as $id ) {
			if ( isset( $known[ $id ] ) ) {
				if ( in_array( $known[ $id ], $wanted, true ) ) {
					$types[ $id ] = $known[ $id ];
				}

				continue;
			}

			$cached = wp_cache_get( $id, 'posts' );

			if ( is_object( $cached ) && isset( $cached->post_type ) && is_string( $cached->post_type ) ) {
				if ( in_array( $cached->post_type, $wanted, true ) ) {
					$types[ $id ] = $cached->post_type;
				}
			} else {
				$missing[] = $id;
			}
		}

		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		foreach ( array_chunk( $missing, self::QUEUE_LIMIT ) as $chunk ) {
			// Placeholders only: one %d per id and one %s per type.
			$in_ids   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$in_types = implode( ',', array_fill( 0, count( $wanted ), '%s' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- built from placeholders only; the lists are spread.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID IN ({$in_ids}) AND post_type IN ({$in_types})", $wpdb->posts, ...$chunk, ...$wanted ) );

			foreach ( (array) $rows as $row ) {
				if ( isset( $row->ID, $row->post_type ) && is_numeric( $row->ID ) && is_string( $row->post_type ) ) {
					$types[ (int) $row->ID ] = $row->post_type;
				}
			}
		}

		return $types;
	}

	/**
	 * A post is about to be deleted for good (`before_delete_post`, before the
	 * link cleanup removes its language) or moved to the trash
	 * (`wp_trash_post`).
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 */
	public static function on_removed( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;

		if ( ! $post instanceof WP_Post || ! isset( self::TARGETS[ $post->post_type ] ) || 'trash' === $post->post_status ) {
			return;
		}

		$member = self::translation_member( $post->ID );

		if ( null === $member ) {
			return;
		}

		$source = get_post( $member['source'] );

		if ( ! $source instanceof WP_Post || $source->post_type !== $post->post_type || 'trash' === $source->post_status ) {
			return;
		}

		// The occurrences pointed back, those a user chose included, are
		// recorded in FALLBACK_META as each page writes them.
		self::fan_out( 'back', $member['language_id'], $post->post_type, $post->ID, $source->ID );
	}


	/**
	 * A post came back from the trash (`untrashed_post`): forward rules. No restore is
	 * queued: a translation's box stays as its removal wrote it.
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 */
	public static function on_restored( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;

		if ( ! $post instanceof WP_Post || ! isset( self::TARGETS[ $post->post_type ] ) ) {
			return;
		}

		self::target_available( $post );

		$read     = self::read_record( $post->ID, self::FALLBACK_META );
		$recorded = null === $read || RefRecordStore::ABSENT === $read['state'] ? null : RefRecord::fallback( $read['value'] );

		if ( null === $read || null === $recorded ) {
			return;
		}

		$member = self::translation_member( $post->ID );

		if ( $recorded['source'] > 0 && null !== $member && self::is_openable( $post, $post->post_type ) ) {
			return;
		}

		// Deleted only on proof the post is no translation now, checked again in the DELETE; a failed read keeps it.
		$original = self::is_original( $post->ID ) ? self::original_condition( $post->ID ) : '';

		if ( '' !== $original && true === RefRecordStore::delete( $read['meta_id'], $read['raw'], $original ) ) {
			wp_cache_delete( $post->ID, 'post_meta' );
		}
	}

	/**
	 * SQL true while a post is linked in the default language and in no other; '' when it cannot be built. The
	 * language row is read in the statement too: a default changed after this read never passes.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function original_condition( int $post_id ): string {
		global $wpdb;

		$default = self::default_language_id();

		if ( $default <= 0 || ! $wpdb instanceof \wpdb ) {
			return '';
		}

		$links = \PerfLocale\Database\Schema::table( 'translation_links' );
		$sql   = $wpdb->prepare(
			'EXISTS (SELECT 1 FROM %i dl INNER JOIN %i dg ON dg.id = dl.language_id WHERE dl.object_id = %d AND dl.type = %s AND dl.language_id = %d AND dg.is_default = 1) AND NOT EXISTS (SELECT 1 FROM %i ol WHERE ol.object_id = %d AND ol.type = %s AND ol.language_id <> %d)',
			$links,
			\PerfLocale\Database\Schema::table( 'languages' ),
			$post_id,
			'post',
			$default,
			$links,
			$post_id,
			'post',
			$default
		);

		return is_string( $sql ) ? $sql : '';
	}

	/**
	 * The default language's id; 0 when it cannot be read.
	 *
	 * @return int
	 */
	private static function default_language_id(): int {
		$context = self::context();
		$default = null === $context ? null : $context['languages']->get_default();

		return is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;
	}

	/**
	 * Whether a post is, as read now, its group's default-language member.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private static function is_original( int $post_id ): bool {
		$context = self::context();

		return null !== $context && (int) ( $context['manager']->get_translations( $post_id )[ $context['default'] ] ?? 0 ) === $post_id;
	}

	/**
	 * Rewrite the references to a menu or pattern translation's source in the
	 * containers of its language.
	 *
	 * @param WP_Post $target Menu or pattern translation.
	 * @return void
	 */
	private static function target_available( WP_Post $target ): void {
		if ( ! self::is_openable( $target, $target->post_type ) ) {
			return;
		}

		$member = self::translation_member( $target->ID );

		if ( null === $member || get_post_type( $member['source'] ) !== $target->post_type ) {
			return;
		}

		self::fan_out( 'forward', $member['language_id'], $target->post_type, $member['source'], $target->ID );
	}


	/**
	 * Rewrite a container translation's references to source-language menus
	 * and patterns that have a translation in its language.
	 *
	 * @param WP_Post $container Container translation.
	 * @param string  $lang_slug Its language.
	 * @return bool|null Whether the container was written; null when its write
	 *                   failed (self::$write_failure says why).
	 */
	private static function localise_container( WP_Post $container, string $lang_slug ): ?bool {
		self::$write_failure = '';
		$content             = (string) $container->post_content;

		if ( ! str_contains( $content, '"ref"' ) ) {
			return false;
		}

		$context = self::context();

		if ( null === $context || $lang_slug === $context['default'] ) {
			return false;
		}

		$original = self::original_content( $container->ID, $context );
		$pairs    = [];
		$tasks    = [];

		foreach ( self::TARGETS as $type => $block ) {
			$from_original = self::named_refs( $original, $block );
			$named         = self::named_refs( $content, $block );

			if ( null === $from_original || null === $named ) {
				self::$write_failure = 'grammar';

				return null;
			}

			foreach ( $named as $ref ) {
				if ( ! in_array( $ref, $from_original, true ) || get_post_type( $ref ) !== $type ) {
					continue;
				}

				$translations = $context['manager']->get_translations( $ref );

				// Only the source-language one: a reference to any other is one
				// the user chose.
				if ( (int) ( $translations[ $context['default'] ] ?? 0 ) !== $ref ) {
					continue;
				}

				$target = (int) ( $translations[ $lang_slug ] ?? 0 );
				$post   = $target > 0 && $target !== $ref ? get_post( $target ) : null;

				if ( $post instanceof WP_Post && self::is_openable( $post, $type ) ) {
					$pairs[] = [
						'block' => $block,
						'from'  => $ref,
						'to'    => $target,
					];
					$tasks[] = [ $type, $ref, $target ];
				}
			}
		}

		if ( [] === $pairs ) {
			return false;
		}

		$language = $context['languages']->find_by_slug( $lang_slug );
		$task     = [
			'kind'     => 'forward',
			'language' => is_object( $language ) && isset( $language->id ) && is_numeric( $language->id ) ? (int) $language->id : 0,
			'type'     => '',
			'from'     => 0,
			'to'       => 0,
		];
		$result   = self::write_container(
			$container->ID,
			[
				'kind'  => 'forward',
				'pairs' => $pairs,
			],
			$task
		);

		if ( in_array( $result['outcome'], [ 'nothing', 'moved', 'gone' ], true ) ) {
			return false;
		}

		if ( 'done' === $result['outcome'] ) {
			return true;
		}

		// Held as the forward fan-out of each pair, which covers this container.
		if ( ! self::$system && $task['language'] > 0 ) {
			foreach ( $tasks as [ $type, $from, $to ] ) {
				RefOutbox::put(
					[
						'type' => $type,
						'from' => $from,
						'to'   => $to,
					] + $task,
					$result['cause'],
					$container->ID
				);
			}
		}

		self::$write_failure = $result['cause'];

		return null;
	}

	/**
	 * Apply a menu or pattern event to the containers of one language: the first
	 * SYNC_LIMIT now, the rest (and a failed page) in a TemplateRefsFanoutJob.
	 * Without a job the task waits in the outbox ({@see RefOutbox::sweep()}).
	 *
	 * @param string $kind        One of KINDS.
	 * @param int    $language_id Language of the containers.
	 * @param string $type        wp_navigation or wp_block.
	 * @param int    $from        Post the references name now.
	 * @param int    $to          Post they name afterwards.
	 * @return void
	 */
	private static function fan_out( string $kind, int $language_id, string $type, int $from, int $to ): void {
		$task = [
			'kind'     => $kind,
			'language' => $language_id,
			'type'     => $type,
			'from'     => $from,
			'to'       => $to,
		];

		// The request's own page runs as its user, even from inside a job's hook.
		$job       = self::$job;
		self::$job = false;

		try {
			$page = self::fan_out_page( $task, 0, self::SYNC_LIMIT );
		} finally {
			self::$job = $job;
		}

		if ( 0 === $page['next'] && ! $page['error'] ) {
			if ( '' === $page['held'] ) {
				RefOutbox::done( $task );
			}

			return;
		}

		if ( ! self::defer( $task, $page['next'], $page['held'], $page['held_id'] ) ) {
			RefOutbox::put( $task, 'enqueue', 0 );
		}
	}

	/**
	 * Queue the rest of a fan-out as a TemplateRefsFanoutJob.
	 *
	 * @param array{kind: string, language: int, type: string, from: int, to: int} $task    The fan-out.
	 * @param int                                                                  $after   Last container done (0: none).
	 * @param string                                                               $held    Cause of a container the page held ('' none): the job then keeps the task in the outbox.
	 * @param int                                                                  $held_id That container.
	 * @return bool Whether a job holds it now.
	 */
	private static function defer( array $task, int $after, string $held = '', int $held_id = 0 ): bool {
		$job = new \PerfLocale\Background\Jobs\TemplateRefsFanoutJob();

		if ( ! current_user_can( $job->get_required_capability() ) ) {
			return false;
		}

		$queued = \PerfLocale\Background\Dispatcher::enqueue(
			$job,
			[
				'task'    => $task,
				'after'   => $after,
				'held'    => $held,
				'held_id' => $held_id,
			],
			unattended: true
		);

		return '' !== ( $queued['job_id'] ?? '' );
	}

	/**
	 * A fan-out read from a job's args, or null when they do not hold one.
	 *
	 * @param mixed $raw The job's `task` arg.
	 * @return array{kind: string, language: int, type: string, from: int, to: int}|null
	 */
	public static function fan_out_task( mixed $raw ): ?array {
		$kind = is_array( $raw ) ? ( $raw['kind'] ?? null ) : null;
		$type = is_array( $raw ) ? ( $raw['type'] ?? null ) : null;

		if ( ! is_array( $raw ) || ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) || ! is_string( $type ) || ! isset( self::TARGETS[ $type ] ) ) {
			return null;
		}

		$task = [
			'kind'     => $kind,
			'language' => is_numeric( $raw['language'] ?? null ) ? (int) $raw['language'] : 0,
			'type'     => $type,
			'from'     => is_numeric( $raw['from'] ?? null ) ? (int) $raw['from'] : 0,
			'to'       => is_numeric( $raw['to'] ?? null ) ? (int) $raw['to'] : 0,
		];

		return $task['language'] > 0 && $task['from'] > 0 && $task['to'] > 0 && $task['from'] !== $task['to'] ? $task : null;
	}


	/**
	 * One page of a queued fan-out, after a check that its event still stands
	 * (self::standing_task()); an event that does not is done with nothing written.
	 * Each container is checked as the job's user (edit_post and the host), as in the request.
	 *
	 * @param array{kind: string, language: int, type: string, from: int, to: int} $task  The fan-out.
	 * @param int                                                                  $after Last container done, 0 to start.
	 * @param int                                                                  $limit Containers per page.
	 * @param float|null                                                           $until A microtime( true ) deadline, checked after each container. Null: none.
	 * @param bool                                                                 $held  An earlier page of this run held a container: the task stays in the outbox.
	 * @return array{next: int, read: int, updated: int, references: int, error: bool, failed: int, cause: string, held: string, held_id: int, stands: bool}
	 *         As {@see self::fan_out_page()}; stands is false when the event does not stand (next is 0).
	 */
	public static function fan_out_job_page( array $task, int $after, int $limit, ?float $until = null, bool $held = false ): array {
		$out = [
			'next'       => 0,
			'read'       => 0,
			'updated'    => 0,
			'references' => 0,
			'error'      => false,
			'failed'     => 0,
			'cause'      => '',
			'held'       => '',
			'held_id'    => 0,
			'stands'     => true,
		];

		if ( 'back' !== $task['kind'] && null === self::context() ) {
			RefOutbox::put( $task, 'language', 0 );

			return [
				'next'  => $after,
				'error' => true,
				'cause' => 'language',
			] + $out;
		}

		$standing = self::standing_task( $task );

		if ( false === $standing ) {
			RefOutbox::put( $task, 'database', 0 );

			return [
				'next'  => $after,
				'error' => true,
				'cause' => 'database',
			] + $out;
		}

		if ( null === $standing ) {
			RefOutbox::done( $task );

			return [ 'stands' => false ] + $out;
		}

		self::$job = true;

		try {
			$page = self::fan_out_page( $standing, $after, max( 1, $limit ), $until, $task );
		} finally {
			self::$job = false;
		}

		if ( 0 === $page['next'] && ! $page['error'] && '' === $page['held'] && ! $held ) {
			RefOutbox::done( $task );
		}

		return $page + [ 'stands' => true ];
	}

	/**
	 * A queued fan-out as it applies now, from typed reads: null when its event does not stand (the target is not that
	 * source's openable translation, the removed one is back, or the menu or pattern returned to the language it left),
	 * false when that could not be read.
	 *
	 * @param array{kind: string, language: int, type: string, from: int, to: int} $task The fan-out.
	 * @return array{kind: string, language: int, type: string, from: int, to: int}|false|null
	 */
	private static function standing_task( array $task ): array|false|null {
		$rows = RefPageRead::page( [ $task['from'], $task['to'] ] );

		if ( null === $rows ) {
			return false;
		}

		$from = $rows[ $task['from'] ] ?? null;
		$to   = $rows[ $task['to'] ] ?? null;

		if ( 'back' === $task['kind'] ) {
			$gone = null === $from || 'trash' === $from['status'];

			return $gone && null !== $to && $to['type'] === $task['type'] && 'trash' !== $to['status'] ? $task : null;
		}

		$default = self::default_language_id();

		if ( $default <= 0 ) {
			return false;
		}

		if ( 'left' === $task['kind'] ) {
			if ( null === $from || $from['type'] !== $task['type'] || $task['language'] === $default || $from['language_id'] === $task['language'] ) {
				return null;
			}

			$task['to'] = self::left_target_read( $from, $task['language'] );

			return false === $task['to'] ? false : ( $task['to'] > 0 ? $task : null );
		}

		if ( null === $to || null === $from || $to['type'] !== $task['type'] || ! in_array( $to['status'], self::OPENABLE[ $task['type'] ] ?? [], true ) || $to['language_id'] !== $task['language'] || null === $to['group_id'] || $from['group_id'] !== $to['group_id'] || $from['language_id'] !== $default ) {
			return null;
		}

		if ( 'forward' === $task['kind'] ) {
			return $task;
		}

		$read = self::read_record( $task['to'], self::FALLBACK_META );

		// A failed read or an unreadable record stands: the page fails or holds it.
		$recorded = null === $read ? null : RefRecord::fallback( $read['value'] );

		return null === $recorded || $recorded['source'] === $task['from'] ? $task : null;
	}

	/**
	 * The left_target() answer from typed reads: the group's member in the language left when openable, else 0; false
	 * when that could not be read.
	 *
	 * @param array{id: int, type: string, status: string, content: string, language_id: int|null, group_id: int|null} $from     The menu or pattern that left.
	 * @param int                                                                                                      $language The language it left.
	 * @return int|false
	 */
	private static function left_target_read( array $from, int $language ): int|false {
		if ( null === $from['group_id'] ) {
			return 0;
		}

		$members = RefPageRead::members( $from['group_id'] );
		$ids     = null === $members ? null : array_filter( [ $members[ $language ] ?? 0 ], static fn( int $id ): bool => $id > 0 && $id !== $from['id'] );
		$rows    = null === $ids ? null : RefPageRead::page( $ids );

		if ( null === $members || null === $rows ) {
			return false;
		}

		$own = $rows[ $members[ $language ] ?? 0 ] ?? null;

		return null !== $own && $own['id'] !== $from['id'] && $own['type'] === $from['type'] && in_array( $own['status'], self::OPENABLE[ $from['type'] ] ?? [], true ) ? $own['id'] : 0;
	}

	/**
	 * One page of a fan-out: the containers after one id, in id order, each planned and committed
	 * (self::write_container()). A `restore` reads its ids from the translation's FALLBACK_META and
	 * drops each container done, moved or gone from it after the page.
	 *
	 * A container held (undecidable, denied) waits in the outbox and the page goes on; a failed read
	 * or write stops the page there.
	 *
	 * @param array{kind: string, language: int, type: string, from: int, to: int}      $task   The fan-out.
	 * @param int                                                                       $after  Last container done, 0 to start.
	 * @param int                                                                       $limit  Containers per page.
	 * @param float|null                                                                $until  A microtime( true ) deadline, checked after each container. Null: none.
	 * @param array{kind: string, language: int, type: string, from: int, to: int}|null $origin The task as queued (its outbox key); null: $task.
	 * @return array{next: int, read: int, updated: int, references: int, error: bool, failed: int, cause: string, held: string, held_id: int}
	 *         next is 0 after the last page; held is the cause of the first container held ('' none).
	 */
	private static function fan_out_page( array $task, int $after, int $limit, ?float $until = null, ?array $origin = null ): array {
		$out    = [
			'next'       => 0,
			'read'       => 0,
			'updated'    => 0,
			'references' => 0,
			'error'      => false,
			'failed'     => 0,
			'cause'      => '',
			'held'       => '',
			'held_id'    => 0,
		];
		$origin = $origin ?? $task;

		$block   = self::TARGETS[ $task['type'] ] ?? '';
		$from    = $task['from'];
		$to      = $task['to'];
		$forward = 'forward' === $task['kind'];
		$restore = 'restore' === $task['kind'];

		if ( '' === $block || $from <= 0 || $to <= 0 || $from === $to || $task['language'] <= 0 ) {
			return $out;
		}

		$context  = self::context();
		$more     = false;
		$recorded = null;

		if ( $restore ) {
			$read     = self::read_record( $to, self::FALLBACK_META );
			$recorded = null === $read ? null : RefRecord::fallback( $read['value'] );

			if ( null === $read ) {
				return self::page_failure( $out, $origin, 'database', 0, $after );
			}

			if ( null === $recorded ) {
				RefOutbox::put( $origin, 'record', 0 );

				$out['held'] = 'record';

				return $out;
			}

			$all  = $recorded['source'] === $from ? array_values( array_filter( array_keys( $recorded['containers'] ), static fn( int $id ): bool => $id > $after ) ) : [];
			$ids  = array_slice( $all, 0, $limit );
			$more = count( $all ) > count( $ids );
		} else {
			$ids = self::containers_page( $task['language'], $from, $after, $limit );
		}

		if ( null === $ids || ( $forward && null === $context ) ) {
			return self::page_failure( $out, $origin, null === $ids ? 'database' : 'language', 0, $after );
		}

		// Liveness by id, type, status and language: never a LIKE, so a container that names the ref in another form is still seen.
		$rows = [] === $ids ? [] : RefPageRead::page( $ids );

		if ( null === $rows ) {
			return self::page_failure( $out, $origin, 'database', 0, $after );
		}

		$originals = $forward ? $context : null;

		if ( null !== $originals ) {
			self::prime_containers( $ids, $originals );
		}

		$before   = self::$rewritten;
		$last     = $after;
		$consumed = [];
		$stopped  = false;
		$pair     = [
			'block' => $block,
			'from'  => $from,
			'to'    => $to,
		];

		if ( 'back' === $task['kind'] ) {
			$pair['src'] = $to;
		}

		foreach ( $ids as $id ) {
			$row   = $rows[ $id ] ?? null;
			$named = null !== $originals ? self::named_refs( self::original_content( $id, $originals ), $block ) : [ $from ];

			if ( null === $row ) {
				$result = self::outcome( 'gone' );
			} elseif ( ! in_array( $row['type'], self::CONTAINERS, true ) || in_array( $row['status'], [ 'trash', 'auto-draft', 'inherit' ], true ) || $row['language_id'] !== $task['language'] ) {
				$result = self::outcome( 'moved' );
			} elseif ( null === $named ) {
				$result = self::outcome( 'undecidable', 'grammar' );
			} elseif ( ! in_array( $from, $named, true ) ) {
				$result = self::outcome( 'nothing' );
			} else {
				$result = self::write_container(
					$id,
					[
						'kind'  => $task['kind'],
						'pairs' => [ $pair ],
					],
					$task,
					$row
				);
			}

			if ( 'error' === $result['outcome'] ) {
				$out['references'] = self::$rewritten - $before;
				$page              = self::page_failure( $out, $origin, $result['cause'], $id, $last );

				if ( $restore && ! self::consume( $to, $from, $consumed ) ) {
					$page['cause'] = 'database';
				}

				return $page;
			}

			if ( in_array( $result['outcome'], [ 'undecidable', 'denied' ], true ) ) {
				if ( ! RefOutbox::put( $origin, $result['cause'], $id ) ) {
					return self::page_failure( $out, $origin, 'database', $id, $after );
				}

				if ( '' === $out['held'] ) {
					$out['held']    = $result['cause'];
					$out['held_id'] = $id;
				}
			} elseif ( $restore && 'veto' !== $result['cause'] && ! in_array( $result['cause'], [ 'target', 'target_status', 'target_language', 'target_group' ], true ) && 'done' !== $result['outcome'] && isset( $recorded['containers'][ $id ] ) ) {
				// A veto keeps the entry: the filter narrows this run, not the record. So does a translation removed
				// again before the write: the next restore needs it. A done restore dropped its own.
				$consumed[ $id ] = RefRecord::box_stored( $recorded['containers'][ $id ] );
			}

			if ( 'done' === $result['outcome'] ) {
				++$out['updated'];
			}

			++$out['read'];
			$last = $id;

			if ( null !== $until && microtime( true ) >= $until && $out['read'] < count( $ids ) ) {
				$stopped = true;
				break;
			}
		}

		$out['references'] = self::$rewritten - $before;

		if ( $restore && ! self::consume( $to, $from, $consumed ) ) {
			return self::page_failure( $out, $origin, 'database', 0, $after );
		}

		if ( $restore ) {
			$out['next'] = $stopped || $more ? $last : 0;
		} else {
			$out['next'] = $stopped ? $last : ( count( $ids ) < $limit ? 0 : (int) end( $ids ) );
		}

		return $out;
	}

	/**
	 * A failed page: the task waits in the outbox and the page is an error at $next.
	 *
	 * @param array{next: int, read: int, updated: int, references: int, error: bool, failed: int, cause: string, held: string, held_id: int} $out    The page so far.
	 * @param array{kind: string, language: int, type: string, from: int, to: int}                                                            $origin The task as queued.
	 * @param string                                                                                                                          $cause  Cause.
	 * @param int                                                                                                                             $id     Container that failed (0: the page's read).
	 * @param int                                                                                                                             $next   Resume point.
	 * @return array{next: int, read: int, updated: int, references: int, error: bool, failed: int, cause: string, held: string, held_id: int}
	 */
	private static function page_failure( array $out, array $origin, string $cause, int $id, int $next ): array {
		RefOutbox::put( $origin, $cause, $id );

		$out['next']   = $next;
		$out['error']  = true;
		$out['failed'] = $id;
		$out['cause']  = $cause;

		return $out;
	}

	/**
	 * Drop some containers from a translation's FALLBACK_META by compare-and-set, read again first since a removal may
	 * have added to it: each only while its box is still the one the page read (a later back's stays). The row goes
	 * once empty; a record this version cannot read, or of another source, is kept.
	 *
	 * @param int                              $translation The restored menu or pattern translation.
	 * @param int                              $source      The source the page restored.
	 * @param array<int, array<string, mixed>> $done        Container done, moved or gone => its box as read (stored form).
	 * @return bool False when the record could not be read or written.
	 */
	private static function consume( int $translation, int $source, array $done ): bool {
		if ( [] === $done ) {
			return true;
		}

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$read = self::read_record( $translation, self::FALLBACK_META );

			if ( null === $read ) {
				return false;
			}

			$record = RefRecordStore::ABSENT === $read['state'] ? null : RefRecord::fallback( $read['value'] );

			if ( null === $record || $record['source'] !== $source ) {
				return true;
			}

			$value = $read['value'];
			$drop  = false;

			foreach ( $done as $container => $box ) {
				$now = $record['containers'][ $container ] ?? null;

				if ( null === $now || RefRecord::box_stored( $now ) !== $box ) {
					continue;
				}

				$value = RefRecord::fallback_without( $value, $container );
				$drop  = true;

				if ( ! is_array( $value ) ) {
					break;
				}
			}

			if ( ! $drop || false === $value ) {
				return true;
			}

			$landed = null === $value
				? RefRecordStore::delete( $read['meta_id'], $read['raw'] )
				: RefRecordStore::replace( $read['meta_id'], $read['raw'], RefRecordStore::encode( $value ) );

			if ( null === $landed ) {
				return false;
			}

			if ( $landed ) {
				wp_cache_delete( $translation, 'post_meta' );

				return true;
			}
		}

		return false;
	}

	/**
	 * Read what a forward page reads, one batch per kind: the containers' groups and their originals.
	 *
	 * @param array<int, int>                                                                        $ids     Container ids.
	 * @param array{manager: PostTranslationManager, languages: LanguageRepository, default: string} $context Services.
	 * @return void
	 */
	private static function prime_containers( array $ids, array $context ): void {
		$groups = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );

		if ( [] === $ids || ! $groups instanceof \PerfLocale\Database\Repository\TranslationGroupRepository ) {
			return;
		}

		$groups->prime_translations( \PerfLocale\Enum\ObjectType::Post, $ids );

		$originals = [];

		foreach ( $ids as $id ) {
			$original = (int) ( $context['manager']->get_translations( $id )[ $context['default'] ] ?? 0 );

			if ( $original > 0 && $original !== $id ) {
				$originals[] = $original;
			}
		}

		if ( [] !== $originals ) {
			_prime_post_caches( $originals, false, false );
		}
	}

	/**
	 * The containers linked in a language, not trashed, whose content may name an id: those after
	 * one id, in id order (keyset paging). Null when they could not be read.
	 *
	 * @param int $language_id Language of the containers.
	 * @param int $ref         Menu or pattern id.
	 * @param int $after       Last id read, 0 to start.
	 * @param int $limit       Rows to read.
	 * @return array<int, int>|null Container ids.
	 */
	private static function containers_page( int $language_id, int $ref, int $after, int $limit ): ?array {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		// Discovery only (accepted): a container naming the ref in an escaped form is missed, so never written or recorded.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p INNER JOIN %i l ON l.object_id = p.ID AND l.type = 'post' AND l.language_id = %d WHERE p.ID > %d AND p.post_type IN ( %s, %s ) AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND p.post_content LIKE %s AND p.post_content LIKE %s ORDER BY p.ID LIMIT %d", $wpdb->posts, $wpdb->prefix . 'perflocale_translation_links', $language_id, $after, self::CONTAINERS[0], self::CONTAINERS[1], '%' . $wpdb->esc_like( '"ref"' ) . '%', '%' . $wpdb->esc_like( (string) $ref ) . '%', max( 1, $limit ) ) );

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return array_values( array_map( 'intval', array_filter( $ids, 'is_numeric' ) ) );
	}

	/**
	 * Plan and commit one container's rewrite, both again on every attempt
	 * ({@see RefPlan::make()}, {@see RefCommit::commit()}). Not wp_update_post(): it would run
	 * kses for a user without `unfiltered_html` and add a revision the user did not make.
	 *
	 * @param int                                                                                                           $id     Container id.
	 * @param array{kind: string, pairs: list<array{block: string, from: int, to: int, src?: int}>}                         $intent The rewrite (RefPlan intent without the container).
	 * @param array{kind: string, language: int, type: string, from: int, to: int}                                          $task   The fan-out, for the hooks.
	 * @param array{id: int, type: string, status: string, content: string, language_id: int|null, group_id: int|null}|null $row    The container as just read; null: read it.
	 * @return array{outcome: string, cause: string} outcome done, nothing, moved, gone, undecidable, denied or error.
	 */
	private static function write_container( int $id, array $intent, array $task, ?array $row = null ): array {
		if ( ! self::$system && is_user_logged_in() && ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $id ) ) {
			return self::outcome( 'denied', 'denied' );
		}

		/**
		 * Filter whether PerfLocale may rewrite the menu and pattern references of one template or template part.
		 * Only a strict false vetoes; it cannot add a rewrite.
		 *
		 * @hook  perflocale/template_refs/rewrite_container
		 * @since 1.0.8.1
		 *
		 * @param bool                 $allow        True.
		 * @param int                  $container_id Template or template part id.
		 * @param array<string, mixed> $task         {kind, language, type, from, to}; from and to are 0 for a container's own rewrite.
		 */
		if ( false === apply_filters( 'perflocale/template_refs/rewrite_container', true, $id, $task ) ) {
			return self::outcome( 'nothing', 'veto' );
		}

		$intent['container'] = $id;
		$single              = in_array( $intent['kind'], [ 'back', 'restore' ], true );
		$first               = $intent['pairs'][0];
		$owner               = $single ? ( 'back' === $intent['kind'] ? $first['from'] : $first['to'] ) : 0;
		$planned             = null;
		$why                 = '';

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			if ( null === $row ) {
				$rows = RefPageRead::page( [ $id ] );

				if ( null === $rows ) {
					return self::outcome( 'error', 'database' );
				}

				$row = $rows[ $id ] ?? null;

				if ( null === $row ) {
					return self::outcome( 'gone' );
				}
			}

			if ( ! in_array( $row['type'], self::CONTAINERS, true ) || null === $row['language_id'] || null === $row['group_id'] ) {
				return self::outcome( 'moved' );
			}

			// Every retry: still live, in the language and group of the first read (after a content conflict: 'conflict').
			if ( null !== $planned && ( in_array( $row['status'], [ 'trash', 'auto-draft', 'inherit' ], true ) || $row['language_id'] !== $planned['language_id'] || $row['group_id'] !== $planned['group_id'] ) ) {
				return 'status' === $why ? self::outcome( 'moved', 'status' ) : self::outcome( 'error', 'conflict' );
			}

			$planned ??= $row;

			$rewritten = self::read_record( $id, self::REWRITTEN_META );
			$fallback  = $single ? self::read_record( $owner, self::FALLBACK_META ) : null;

			if ( null === $rewritten || ( $single && null === $fallback ) ) {
				return self::outcome( 'error', 'database' );
			}

			$plan = RefPlan::make(
				$row['content'],
				$intent,
				[
					'rewritten' => $rewritten['value'],
					'fallback'  => null === $fallback ? null : $fallback['value'],
				]
			);

			if ( RefPlan::CHANGED !== $plan['outcome'] || ! is_array( $plan['rewritten'] ) ) {
				return RefPlan::UNDECIDABLE === $plan['outcome'] ? self::outcome( 'undecidable', $plan['cause'] ) : self::outcome( 'nothing' );
			}

			$records = [ self::record_write( $id, self::REWRITTEN_META, $rewritten, $plan['rewritten'] ) ];
			$confirm = [ self::confirm_write( $records[0], RefRecord::confirm_rewritten( $plan['rewritten'] ) ) ];

			if ( 'back' === $intent['kind'] && null !== $fallback ) {
				$staged = is_array( $plan['fallback'] ) ? RefRecord::fallback_with( $fallback['value'], $first['to'], $id, $plan['fallback'] ) : null;

				if ( null === $staged ) {
					return self::outcome( 'undecidable', 'record' );
				}

				$records[] = self::record_write( $owner, self::FALLBACK_META, $fallback, $staged );
				$confirm[] = self::confirm_write( $records[1], RefRecord::confirm_fallback( $staged, $id ) );
			}

			// A restore drops its own box with the content, under the same compare-and-set: never a later back's.
			if ( 'restore' === $intent['kind'] && null !== $fallback && RefRecordStore::ROW === $fallback['state'] ) {
				$left = RefRecord::fallback_without( $fallback['value'], $id );

				if ( false !== $left ) {
					$confirm[] = [
						'op'      => null === $left ? 'delete' : 'replace',
						'post_id' => $owner,
						'key'     => self::FALLBACK_META,
						'meta_id' => $fallback['meta_id'],
						'old'     => $fallback['raw'],
						'new'     => null === $left ? '' : RefRecordStore::encode( $left ),
					];
				}
			}

			// The written record moves with the content it names: this rewrite is no person's edit. Two records stay as
			// they are: the text then counts as edited and is kept.
			require_once __DIR__ . '/../MachineTranslation/WrittenRecord.php';
			$written = RefRecordStore::read( $id, WrittenRecord::KEY, true );

			if ( RefRecordStore::ERROR === $written['state'] ) {
				return self::outcome( 'error', 'database' );
			}

			$moved = RefRecordStore::ROW === $written['state'] ? WrittenRecord::rewritten( $written['raw'], $row['content'], $plan['bytes'] ) : null;

			if ( null !== $moved ) {
				$confirm[] = [
					'op'      => 'replace',
					'post_id' => $id,
					'key'     => WrittenRecord::KEY,
					'meta_id' => $written['meta_id'],
					'old'     => $written['raw'],
					'new'     => $moved,
				];
			}

			$targets = [];

			foreach ( $intent['pairs'] as $pair ) {
				$type  = 'navigation' === $pair['block'] ? 'wp_navigation' : 'wp_block';
				$plain = 'back' === $intent['kind'];
				// A left's replacement is an openable member of the moved post's group in the container's language.
				$targets[] = [
					'id'          => $pair['to'],
					'type'        => $type,
					'statuses'    => $plain ? self::LIVE : self::OPENABLE[ $type ],
					'language_id' => $plain ? null : $row['language_id'],
					'source'      => 'back' === $intent['kind'] ? null : $pair['from'],
				];
			}

			$result = RefCommit::commit(
				[
					'id'          => $id,
					'type'        => $row['type'],
					'status'      => $row['status'],
					// The first read's language and group; the UPDATE also needs a live status, on every attempt.
					'language_id' => $planned['language_id'],
					'group_id'    => $planned['group_id'],
					'old'         => $row['content'],
					'new'         => $plan['bytes'],
					'targets'     => $targets,
					'records'     => $records,
					'confirm'     => $confirm,
					// A queued back writes only while the removed post is still gone (the request's own page runs before it is).
					'gone'        => 'back' === $intent['kind'] && self::$job ? $first['from'] : 0,
					// A left writes only while the post that left is still out of this language.
					'left'        => 'left' === $intent['kind'] ? $first['from'] : 0,
				]
			);

			if ( RefCommit::DONE === $result['outcome'] ) {
				self::$rewritten += $plan['references'];
				self::$rewrites[ get_current_blog_id() ][ $id ][ md5( $row['content'] ) ] = md5( $plan['bytes'] );

				/**
				 * Fires after PerfLocale rewrote the menu and pattern references of one template or template part.
				 *
				 * @hook  perflocale/template_refs/container_rewritten
				 * @since 1.0.8.1
				 *
				 * @param int                  $container_id Template or template part id.
				 * @param array<string, mixed> $task         As perflocale/template_refs/rewrite_container.
				 * @param int                  $references   References no longer named.
				 */
				do_action( 'perflocale/template_refs/container_rewritten', $id, $task, $plan['references'] );

				return self::outcome( 'done' );
			}

			if ( RefCommit::MOVED === $result['outcome'] && 'status' !== $result['cause'] ) {
				return self::outcome( 'moved', $result['cause'] );
			}

			if ( RefCommit::MOVED === $result['outcome'] ) {
				// Published or drafted between the plan and the UPDATE: planned again on the row as it is now.
				$why = 'status';
			} elseif ( RefCommit::REPLAN !== $result['outcome'] ) {
				return self::outcome( 'error', '' === $result['cause'] ? 'database' : $result['cause'] );
			} else {
				$why = 'content';
			}

			$row = null;
		}

		return self::outcome( 'error', 'conflict' );
	}

	/**
	 * The md5 of a container's content after this request's own rewrites of the content with $md5; $md5 when it made none.
	 * Follows only what write_container() wrote, so a person's save in between ends the chain.
	 *
	 * @since 1.0.8.3
	 * @param int    $id  Template or template part id.
	 * @param string $md5 md5 of the content before.
	 * @return string
	 */
	public static function rewritten_hash( int $id, string $md5 ): string {
		$links = self::$rewrites[ get_current_blog_id() ][ $id ] ?? [];

		while ( isset( $links[ $md5 ] ) ) {
			$next = $links[ $md5 ];
			unset( $links[ $md5 ] );
			$md5 = $next;
		}

		return $md5;
	}

	/**
	 * A write_container() answer.
	 *
	 * @param string $outcome Outcome.
	 * @param string $cause   Cause ('' for done, nothing, moved, gone).
	 * @return array{outcome: string, cause: string}
	 */
	private static function outcome( string $outcome, string $cause = '' ): array {
		return [
			'outcome' => $outcome,
			'cause'   => $cause,
		];
	}

	/**
	 * A record row read straight from the database: value null for no row, the decoded array, or
	 * false for bytes that do not decode (undecidable). Null when the read failed.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return array{state: string, meta_id: int, raw: string, value: array<mixed>|false|null}|null
	 */
	private static function read_record( int $post_id, string $key ): ?array {
		$read = RefRecordStore::read( $post_id, $key );

		if ( RefRecordStore::ERROR === $read['state'] ) {
			return null;
		}

		$read['value'] = RefRecordStore::ROW === $read['state'] ? ( RefRecordStore::decode( $read['raw'] ) ?? false ) : null;

		return $read;
	}

	/**
	 * The record write that stores a staged value: an insert while no row exists, else a replace of the row read.
	 *
	 * @param int                                                           $post_id Post id.
	 * @param string                                                        $key     Meta key.
	 * @param array{state: string, meta_id: int, raw: string, value: mixed} $read    The row as read.
	 * @param array<mixed>                                                  $value   Staged value.
	 * @return array{op: string, post_id: int, key: string, meta_id: int, old: string, new: string}
	 */
	private static function record_write( int $post_id, string $key, array $read, array $value ): array {
		$absent = RefRecordStore::ABSENT === $read['state'];

		return [
			'op'      => $absent ? 'insert' : 'replace',
			'post_id' => $post_id,
			'key'     => $key,
			'meta_id' => $absent ? 0 : $read['meta_id'],
			'old'     => $absent ? '' : $read['raw'],
			'new'     => RefRecordStore::encode( $value ),
		];
	}

	/**
	 * The write that drops a staged record's pending once the content landed (meta_id 0: the row the insert made).
	 *
	 * @param array{op: string, post_id: int, key: string, meta_id: int, old: string, new: string} $staged    The staging write.
	 * @param array<mixed>                                                                         $confirmed Value without pending.
	 * @return array{op: string, post_id: int, key: string, meta_id: int, old: string, new: string}
	 */
	private static function confirm_write( array $staged, array $confirmed ): array {
		return [
			'op'      => 'replace',
			'post_id' => $staged['post_id'],
			'key'     => $staged['key'],
			'meta_id' => $staged['meta_id'],
			'old'     => $staged['new'],
			'new'     => RefRecordStore::encode( $confirmed ),
		];
	}

	/**
	 * The ids named by the `ref` of the core blocks of one name in some block
	 * markup, each once; none when the markup cannot be read as blocks.
	 *
	 * @param string $content Block markup.
	 * @param string $block   Block name without namespace: navigation or block.
	 * @return array<int, int>
	 */
	public static function block_refs( string $content, string $block ): array {
		return self::named_refs( $content, $block ) ?? [];
	}

	/**
	 * As block_refs(), null when the markup cannot be read as blocks (core's grammar unknown, a PCRE failure).
	 *
	 * @param string $content Block markup.
	 * @param string $block   Block name without namespace.
	 * @return array<int, int>|null
	 */
	private static function named_refs( string $content, string $block ): ?array {
		$tokens = str_contains( $content, '"ref"' ) ? BlockGrammar::tokens( $content ) : [];

		if ( null === $tokens ) {
			return null;
		}

		$refs = [];

		foreach ( $tokens as $token ) {
			$ref = $token['consumed'] ? RefPlan::token_ref( $token, $block ) : 0;

			if ( $ref > 0 ) {
				$refs[ $ref ] = $ref;
			}
		}

		return array_values( $refs );
	}

	/**
	 * Block markup with the `ref` of each core block that names a key of its map replaced by the
	 * value, as a forward rewrite without a record plans it ({@see RefPlan::make()}). Every other byte is kept;
	 * markup that cannot be read as blocks comes back unchanged.
	 *
	 * @param string                         $content Block markup.
	 * @param array<string, array<int, int>> $maps    Block name => ( post id => post id ).
	 * @return string
	 */
	public static function rewrite_refs( string $content, array $maps ): string {
		$pairs = [];

		foreach ( $maps as $block => $map ) {
			foreach ( $map as $from => $to ) {
				$pairs[] = [
					'block' => (string) $block,
					'from'  => (int) $from,
					'to'    => (int) $to,
				];
			}
		}

		$plan = [] === $pairs ? null : RefPlan::make(
			$content,
			[
				'kind'  => 'forward',
				'pairs' => $pairs,
			],
			[ 'rewritten' => null ]
		);

		return null !== $plan && RefPlan::CHANGED === $plan['outcome'] ? $plan['bytes'] : $content;
	}

	/**
	 * Whether the block editor opens this menu or pattern.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $type Referenced post type it must be.
	 * @return bool
	 */
	private static function is_openable( WP_Post $post, string $type ): bool {
		return $post->post_type === $type && in_array( $post->post_status, self::OPENABLE[ $type ] ?? [], true );
	}

	/**
	 * The content of a container translation's original (its group's
	 * default-language member), or '' when it has none.
	 *
	 * @param int                                                                                    $container_id Container translation.
	 * @param array{manager: PostTranslationManager, languages: LanguageRepository, default: string} $context      Services.
	 * @return string
	 */
	private static function original_content( int $container_id, array $context ): string {
		$translations = $context['manager']->get_translations( $container_id );
		$original_id  = (int) ( $translations[ $context['default'] ] ?? 0 );
		$original     = $original_id > 0 && $original_id !== $container_id ? get_post( $original_id ) : null;

		return $original instanceof WP_Post ? (string) $original->post_content : '';
	}

	/**
	 * For a post linked in a language other than the default: that language's
	 * id and the group's default-language member.
	 *
	 * @param int $post_id Post id.
	 * @return array{language_id: int, source: int}|null
	 */
	private static function translation_member( int $post_id ): ?array {
		$context = self::context();

		if ( null === $context ) {
			return null;
		}

		$translations = $context['manager']->get_translations( $post_id );
		$own          = array_search( $post_id, $translations, true );
		$source       = (int) ( $translations[ $context['default'] ] ?? 0 );

		if ( ! is_string( $own ) || $own === $context['default'] || $source <= 0 || $source === $post_id ) {
			return null;
		}

		$language = $context['languages']->find_by_slug( $own );

		if ( ! is_object( $language ) || ! isset( $language->id ) || ! is_numeric( $language->id ) || (int) $language->id <= 0 ) {
			return null;
		}

		return [
			'language_id' => (int) $language->id,
			'source'      => $source,
		];
	}

	/**
	 * The services the rules read, or null when the plugin is not set up.
	 *
	 * @return array{manager: PostTranslationManager, languages: LanguageRepository, default: string}|null
	 */
	private static function context(): ?array {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'settings' ) || ! $plugin->has( 'cache' ) || ! $plugin->has( 'lang_repo' ) ) {
			return null;
		}

		$settings  = $plugin->get( 'settings' );
		$cache     = $plugin->get( 'cache' );
		$languages = $plugin->get( 'lang_repo' );

		if ( ! $settings instanceof Settings || ! $cache instanceof CacheManager || ! $languages instanceof LanguageRepository ) {
			return null;
		}

		$default = $languages->get_default();
		$slug    = is_object( $default ) && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';

		if ( '' === $slug ) {
			return null;
		}

		return [
			'manager'   => new PostTranslationManager( $cache, $settings ),
			'languages' => $languages,
			'default'   => $slug,
		];
	}
}
