<?php
/**
 * Post translation writes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\DataRegistry;
use PerfLocale\Database\Readback;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Enum\SourceType;
use PerfLocale\Enum\TranslationStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The writes of PostTranslationManager (create, link, set a language, the copy steps), which forwards to this subclass
 * (its statics are the parent's), so a page view does not compile them.
 *
 * @internal
 */
final class PostTranslationWrites extends PostTranslationManager {

	/**
	 * Seconds a creation lock may read free yet refuse to be taken before the wait gives up.
	 */
	private const CREATE_LOCK_REFUSED_SECONDS = 1.5;

	/**
	 * Key segments marking a credential meta key: never copied, seeded or sent to machine translation.
	 */
	/**
	 * sensitive_meta_patterns() by blog while a window is open (open_patterns_window()), with the filter's callback
	 * set it was asked with; null when none is.
	 *
	 * @var array<int, array{0: array<array-key, list<string>>, 1: list<string>}>|null
	 */
	private static ?array $patterns_window = null;

	/**
	 * Whether this request's last create_translation() refused because a read of the existing translation failed.
	 *
	 * @var bool
	 */
	private static bool $unread = false;

	/** @var int The trashed original the last create_translation() refused to copy, or 0. */
	private static int $trashed_source = 0;

	/** @var bool Whether the last create_translation() refused because kses failed on the copy. */
	private static bool $kses_failed = false;

	/**
	 * Whether that failure was a text kses cut short.
	 *
	 * @var bool
	 */
	private static bool $kses_cut = false;

	private const SENSITIVE_META_PATTERNS = [
		'_password',
		'_secret',
		'_token',
		'_api_key',
		'_apikey',
		'stripe',
		'paypal',
		'_credentials',
		'_encrypted',
		'_auth',
	];

	/**
	 * Extra key segments kept out of machine translation only; a copy between languages stays inside the site.
	 */
	private const MT_SENSITIVE_META_PATTERNS = [
		'token',
		'secret',
		'api_key',
		'apikey',
		'password',
		'license',
		'licence',
	];

	/**
	 * Single-value builder keys a builder writes on insert: the copied row replaces that default (lab B3, Elementor 4.4).
	 * Listed here, not in the add-on, so the add-on's front-end main file stays as it is (rule 13).
	 */
	private const SINGLE_VALUE_KEYS = [
		'_elementor_template_type'    => true,
		'_elementor_data_last_editor' => true,
	];

	/** Nesting depth a copied meta row is walked to; deeper rows are not copied. */
	private const ROW_DEPTH = 64;

	/**
	 * Create a translation of a post in a target language, copied from the group's default-language post.
	 *
	 * Applies no user policy: a caller acting for a user must also authorize get_copy_source_id()'s post.
	 *
	 * @param int        $source_id Source post ID (any language in the group).
	 * @param string     $target_slug Target language slug.
	 * @param bool       $copy_content Whether to copy content from source.
	 * @param SourceType $source Provenance tag persisted on the new link row.
	 * @param bool|null  $created True when this call inserted the translation; a caller that writes into the
	 *     returned post must check it, as an existing one may be another author's.
	 * @return int|false Post ID of the translation (new, or already linked, possibly by another process), or
	 *     false on failure or when another process's creation lock gave no answer.
	 */
	public function create_translation( int $source_id, string $target_slug, bool $copy_content = false, SourceType $source = SourceType::Manual, ?bool &$created = null ): int|false {
		self::$unread         = false;
		self::$trashed_source = 0;
		self::$kses_failed    = false;
		self::$kses_cut       = false;

		$created     = false;
		$source_post = get_post( $source_id );

		// An auto-draft is an unsaved placeholder WordPress may garbage-collect.
		if ( ! $source_post || 'auto-draft' === $source_post->post_status ) {
			return false;
		}

		$target_lang = $this->languages->find_by_slug( $target_slug );

		if ( ! $target_lang ) {
			return false;
		}

		// Fast path without the lock: a live translation already exists.
		$existing = $this->get_translation_id( $source_id, $target_slug );
		if ( $existing !== null && get_post( $existing ) ) {
			return $existing;
		}

		// Per-(source, target language) lock: no unique key stops a second insert, and linking it would take
		// the language's slot from the first. See docs-ai/11-code-rationale.md, "PostTranslationManager: creation lock".
		/**
		 * Lock TTL (seconds) for the create_translation() critical section; raise it for slow save_post integrations.
		 *
		 * @hook perflocale/translation/create_lock_ttl
		 *
		 * @param int $ttl Default 60.
		 */
		$lock_ttl = max( 5, (int) apply_filters( 'perflocale/translation/create_lock_ttl', 60 ) );

		return self::create_under_lock(
			'create_xlat_post_' . $source_id . '_' . $target_slug,
			$lock_ttl,
			function () use ( $source_id, $target_slug, $target_lang, $copy_content, $source, &$created ): int|false {
				require_once __DIR__ . '/ForeignForm.php';

				return ForeignForm::without(
					function () use ( $source_id, $target_slug, $target_lang, $copy_content, $source, &$created ): int|false {
						return $this->do_create_translation( $source_id, $target_slug, $target_lang, $copy_content, $source, $created );
					}
				);
			},
			function () use ( $source_id, $target_slug ): int|false {
				$existing_after = $this->get_translation_id( $source_id, $target_slug );

				return $existing_after !== null && get_post( $existing_after ) ? $existing_after : false;
			}
		);
	}

	/**
	 * Run a translation create under its creation lock, waiting a bounded time when another process holds it.
	 *
	 * Waits for the lock, not for a link: the holder links before it copies meta, image and terms.
	 *
	 * @internal Shared with TermTranslationManager (a post create copies terms): one wait budget and held-lock record.
	 *
	 * @param string   $lock_name Creation lock name.
	 * @param int      $lock_ttl  Lock TTL in seconds.
	 * @param callable $create    Critical section: the translation ID or false.
	 * @param callable $fallback  The answer when the create cannot wait: what this process already knows.
	 * @phpstan-param callable(): (int|false) $create
	 * @phpstan-param callable(): (int|false) $fallback
	 * @return int|false
	 */
	public static function create_under_lock( string $lock_name, int $lock_ttl, callable $create, callable $fallback ): int|false {
		$held_key = get_current_blog_id() . ':' . $lock_name;

		$run = static function () use ( $create, $held_key ): int|false {
			self::$creation_locks_held[ $held_key ] = true;

			try {
				return $create();
			} finally {
				unset( self::$creation_locks_held[ $held_key ] );
			}
		};

		$result = \PerfLocale\Concurrency\Lock::with( $lock_name, $lock_ttl, $run );

		if ( $result !== null ) {
			return is_int( $result ) ? $result : false;
		}

		// No wait while holding a creation lock (its own would never be released; another would outlive its
		// TTL and be taken over mid-create), nor once the wait budget is spent.
		if ( self::$creation_locks_held !== [] || self::$create_wait_left <= 0.0 ) {
			return $fallback();
		}

		return self::create_after_lock_wait( $lock_name, $lock_ttl, $run );
	}

	/**
	 * Wait for a creation lock held by another process, with doubling poll delays, then run the create under it.
	 *
	 * Sleep comes out of the process-wide budget, so a dead holder costs at most CREATE_LOCK_WAIT_SECONDS per process.
	 *
	 * @param string   $lock_name Lock name.
	 * @param int      $lock_ttl  Lock TTL in seconds.
	 * @param callable $run       The critical section passed to Lock::with().
	 * @phpstan-param callable(): (int|false) $run
	 * @return int|false The critical section's result; false when the budget ran out or the lock read free
	 *                   but refused for CREATE_LOCK_REFUSED_SECONDS.
	 */
	private static function create_after_lock_wait( string $lock_name, int $lock_ttl, callable $run ): int|false {
		$delay   = 0.02;
		$refused = 0.0;

		while ( true ) {
			$free = 0 === \PerfLocale\Concurrency\Lock::seconds_remaining( $lock_name );

			if ( $free ) {
				$result = \PerfLocale\Concurrency\Lock::with( $lock_name, $lock_ttl, $run );

				if ( $result !== null ) {
					return is_int( $result ) ? $result : false;
				}

				// Free but not taken: briefly an expiry second or a faster taker; longer, an unparsable row
				// (removed only by the daily reaper) or a failing write.
				if ( $refused >= self::CREATE_LOCK_REFUSED_SECONDS ) {
					return false;
				}
			} else {
				$refused = 0.0;
			}

			if ( self::$create_wait_left <= 0.0 ) {
				return false;
			}

			$sleep                   = min( $delay, self::$create_wait_left );
			self::$create_wait_left -= $sleep;

			if ( $free ) {
				$refused += $sleep;
			}

			usleep( (int) round( $sleep * 1000000 ) );
			$delay = min( $delay * 2, 0.2 );
		}
	}

	/**
	 * Whether the last create_translation() refused on a failed read of the existing translation (retryable).
	 *
	 * @return bool
	 */
	public static function create_was_unread(): bool {
		return self::$unread;
	}

	/**
	 * The trashed original the last create_translation() refused to copy from, or 0.
	 *
	 * @return int
	 */
	public static function create_refused_trashed(): int {
		return self::$trashed_source;
	}

	/**
	 * Whether the last create_translation() refused because kses failed on the copy.
	 *
	 * @return bool
	 */
	public static function create_kses_failed(): bool {
		return self::$kses_failed;
	}

	/**
	 * Whether that refusal was for a text kses cut short.
	 *
	 * @return bool
	 */
	public static function create_kses_cut(): bool {
		return self::$kses_cut;
	}

	/**
	 * Whether the post row is confirmed absent; null when the read failed.
	 *
	 * @param int $post_id Post.
	 * @return bool|null
	 */
	private static function post_row_gone( int $post_id ): ?bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cache cannot prove a row absent; COUNT always answers, so "no row" means a failed read.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );

		return is_numeric( $found ) ? 0 === (int) $found : null;
	}

	/**
	 * The create_translation() body, run under its creation lock.
	 *
	 * @param int        $source_id    Source post ID.
	 * @param string     $target_slug  Target language slug.
	 * @param object     $target_lang  Target language row (resolved by the caller).
	 * @param bool       $copy_content Whether to copy source content.
	 * @param SourceType $source       Provenance tag.
	 * @param bool       $inserted     Set to true once a new post is inserted and linked.
	 * @return int|false New post ID, a live post already linked in the target language, or false on failure
	 *                   (including no answer from the existence query, or a linked post that could not be read).
	 */
	private function do_create_translation( int $source_id, string $target_slug, object $target_lang, bool $copy_content, SourceType $source, bool &$inserted ): int|false {
		// A variation has its parent's language: a copy of its own would be an orphan with no product.
		$source_type = get_post_type( $source_id );

		if ( is_string( $source_type ) && \PerfLocale\BootstrapWrites::inherits_parent_language( $source_type ) ) {
			return false;
		}

		// A template translation always starts from the source's blocks: a template is structure, and an
		// empty one given a line of text and published renders without header and footer.
		if ( ! $copy_content ) {
			$source_type = get_post_type( $source_id );

			if ( is_string( $source_type ) && BlockTemplateSupport::is_template_type( $source_type ) ) {
				$copy_content = true;
			}
		}

		// Re-check inside the lock from the database, never the memo (docs-ai/04-do-not-fix.md 2.33);
		// no answer returns false, as inserting on it risks a duplicate.
		$linked = $this->groups->find_translation_link_uncached( $source_id, ObjectType::Post, (int) $target_lang->id );

		if ( $linked === false ) {
			self::$unread = true;
			return false;
		}

		if ( $linked !== null ) {
			$existing = $linked['object_id'];

			if ( get_post( $existing ) ) {
				// Later reads in this process must not answer from the view that missed it.
				if ( $this->get_translation_id( $source_id, $target_slug ) !== $existing ) {
					$this->groups->forget_stale_group( $linked['group_id'], ObjectType::Post );
					self::forget_post_language( $existing );
				}

				return $existing;
			}

			// A failed read is not a deleted post: unlink only a row confirmed absent, else refuse.
			if ( true !== self::post_row_gone( $existing ) ) {
				self::$unread = true;
				return false;
			}

			$this->groups->unlink_by_object_id( $existing, 'post' );
		}

		// Resolve the default-language post as the content source.
		$content_source = $this->resolve_source_post( $source_id );

		// The source can be hard-deleted since the public method's check.
		if ( ! $content_source instanceof \WP_Post ) {
			return false;
		}

		// A trashed original would give its `__trashed` slug and outgoing content to a new post.
		if ( 'trash' === $content_source->post_status ) {
			self::$trashed_source = (int) $content_source->ID;
			return false;
		}

		// Resolve post status from the Default Translation Status setting.
		$post_status = 'pending' === $this->settings->get( 'default_translation_status', 'draft' ) ? 'pending' : 'draft';

		// Copied title, content and excerpt as the verdict of one row read leaves them (unreadable: undecided).
		require_once __DIR__ . '/SourceTrust.php';
		$read    = SourceTrust::read( (int) $content_source->ID );
		$changed = array_fill_keys( [ 'post_title', 'post_content', 'post_excerpt' ], false );

		// A private original's copy is private: a draft opens to roles without the private capabilities. Asked of the
		// clicked post too: machine translation and XLIFF write its text into the copy.
		$private = $read->needs_private_copy()
			|| ( $source_id !== (int) $content_source->ID && SourceTrust::read( $source_id )->needs_private_copy() );

		// The source's password comes along even without content: it protects the same page. Kses failing: nothing inserted.
		try {
			$new_post_data = [
				'post_type'     => $content_source->post_type,
				'post_status'   => $private ? 'private' : $post_status,
				'post_author'   => $content_source->post_author,
				'post_title'    => $read->title( $changed['post_title'] ),
				'post_name'     => $content_source->post_name,
				'post_content'  => $copy_content ? $read->content( $changed['post_content'] ) : '',
				'post_excerpt'  => $copy_content ? $read->excerpt( $changed['post_excerpt'] ) : '',
				'post_password' => $content_source->post_password,
			];
		} catch ( KsesFailed $e ) {
			self::$kses_cut = 'kses_cut' === $e->reason();
			self::$kses_failed = true;

			return false;
		}

		// Start with the group's value for each synced column, so the first save mirrors nothing back.
		$synced_columns = (array) $this->settings->get( 'sync_fields', [] );

		foreach ( [ 'menu_order', 'comment_status', 'ping_status' ] as $column ) {
			if ( in_array( $column, $synced_columns, true ) ) {
				$new_post_data[ $column ] = 'menu_order' === $column ? (int) $content_source->menu_order : $content_source->{$column};
			}
		}

		// Synced Publish Date: start with the default-language member's date, unless it floats (no date set),
		// which the mirror does not move either.
		$seeded_date = in_array( 'post_date', $synced_columns, true )
			&& ! ContentSync::date_floats( $content_source )
			&& $this->is_group_default_member( $content_source, $source_id );

		if ( $seeded_date ) {
			$new_post_data['post_date']     = $content_source->post_date;
			$new_post_data['post_date_gmt'] = $content_source->post_date_gmt;
		}

		// Hierarchical types: the parent is the source parent's translation in this language, else top level.
		if ( is_post_type_hierarchical( $content_source->post_type ) && (int) $content_source->post_parent > 0 ) {
			$parent_translation = (int) $this->get_translation_id( (int) $content_source->post_parent, $target_slug );

			if ( ContentSync::usable_parent( $parent_translation, $content_source->post_type ) ) {
				$new_post_data['post_parent'] = $parent_translation;
			}
		}

		/**
		 * @hook perflocale/translation/post_data Filter the new translation post data before insertion.
		 * For a private original, a status that is not private is replaced by `private`.
		 */
		$new_post_data = (array) apply_filters( 'perflocale/translation/post_data', $new_post_data, $source_id, $target_slug );

		// The verdict again after the filter, so it can only narrow; a copy's cleaned columns are named in the copy warning.
		$verdict = $read->verdict();

		try {
			foreach ( array_keys( $changed ) as $column ) {
				if ( is_scalar( $new_post_data[ $column ] ?? null ) ) {
					$value                    = (string) $new_post_data[ $column ];
					$new_post_data[ $column ] = match ( $column ) {
						'post_title'   => $verdict->title( $value, $changed[ $column ] ),
						'post_excerpt' => $verdict->excerpt( $value, $changed[ $column ] ),
						default        => $verdict->bytes( $value, null, $changed[ $column ] ),
					};
				}
			}
		} catch ( KsesFailed $e ) {
			self::$kses_cut = 'kses_cut' === $e->reason();
			self::$kses_failed = true;

			return false;
		}

		if ( $private && ! ( is_string( $new_post_data['post_status'] ?? null ) && SourceRead::is_private_status( $new_post_data['post_status'] ) ) ) {
			$new_post_data['post_status'] = 'private';
		}

		$cleaned = $copy_content ? array_keys( array_filter( $changed ) ) : [];

		// After the filter: no password value in copied ACF block data. ACF's field API, add-on on or off: turning the
		// integration off never widens a copy.
		$derive  = null;
		$dropped = [];

		if ( $copy_content && is_string( $new_post_data['post_content'] ?? null ) && function_exists( 'acf_get_field' ) ) {
			require_once dirname( __DIR__, 2 ) . '/addons/acf/PerfLocaleAcfFields.php';
			$stripped = \PerfLocaleAcfFields::strip_block_secrets( $new_post_data['post_content'], $dropped );

			// A copy that lost a value keeps the source's markup only as the strip of the source stored at save time.
			if ( $stripped !== $new_post_data['post_content'] ) {
				$derive = static fn( string $value, string $column ): string => 'post_content' === $column ? \PerfLocaleAcfFields::strip_block_secrets( $value ) : $value;
			}

			$new_post_data['post_content'] = $stripped;
		}

		// A filter that publishes it with the seeded future date would get it scheduled: drop the date instead.
		if ( $seeded_date && 'publish' === ( $new_post_data['post_status'] ?? '' ) && ( $new_post_data['post_date_gmt'] ?? '' ) === $content_source->post_date_gmt ) {
			$seeded_at = strtotime( $content_source->post_date_gmt );

			if ( false !== $seeded_at && $seeded_at - time() >= MINUTE_IN_SECONDS ) {
				unset( $new_post_data['post_date'], $new_post_data['post_date_gmt'] );
			}
		}

		// No auto-assign during the insert: the link is written below.
		remove_action( 'save_post', [ \PerfLocale\Bootstrap::class, 'auto_assign_default_language' ], 5 );

		// Language hint for the wp_unique_post_slug filter: the new post has no link row yet.
		self::$creating_translation_lang_slug = $target_slug;

		// An untitled source copied without content is "empty" to core, which refuses it; the translation still needs its
		// row (machine translation fills it next). Early priority: core's verdict only, other filters still decide.
		$not_empty = static fn(): bool => false;

		// wp_slash(): get_post() values are unslashed and wp_insert_post() unslashes. The hint and
		// auto-assign are restored in finally; CopiedContentSave keeps copied markup past the user's content filters.
		$copied = $copy_content ? CopiedContentSave::for_insert( $new_post_data, (int) $content_source->ID, $source_id, $verdict, $derive ) : null;

		add_filter( 'wp_insert_post_empty_content', $not_empty, 1, 0 );

		try {
			$copied?->arm();

			$new_post_id = wp_insert_post( wp_slash( $new_post_data ), true );
		} finally {
			$copied?->disarm();
			remove_filter( 'wp_insert_post_empty_content', $not_empty, 1 );

			self::$creating_translation_lang_slug = null;

			add_action( 'save_post', [ \PerfLocale\Bootstrap::class, 'auto_assign_default_language' ], 5, 2 );
		}

		if ( is_wp_error( $new_post_id ) || $new_post_id === 0 ) {
			return false;
		}

		// The copy is PerfLocale's own text: a later machine translation may replace it until a person edits it.
		require_once __DIR__ . '/../MachineTranslation/WrittenRecord.php';
		\PerfLocale\MachineTranslation\WrittenRecord::record( (int) $new_post_id, \PerfLocale\MachineTranslation\WrittenRecord::COLUMNS );

		if ( [] !== $dropped && has_action( 'perflocale/copy/secret_values_dropped' ) ) {
			foreach ( $dropped as $reason => $count ) {
				/**
				 * Fires after a new translation's post was inserted with copied content that left values out, once per reason.
				 *
				 * @hook  perflocale/copy/secret_values_dropped
				 * @since 1.0.8.1
				 * @api
				 *
				 * @param int    $translation_id New translation post.
				 * @param int    $source_id      Post the content was copied from.
				 * @param int    $count          Values left out for this reason.
				 * @param string $reason         secret_type, unresolved (field not found), password_hash or too_deep.
				 */
				do_action( 'perflocale/copy/secret_values_dropped', $new_post_id, (int) $content_source->ID, $count, (string) $reason );
			}
		}

		// A marked creation (CreationMark) claims its pair here, then links insert-only: it never takes the slot from a
		// translation another creator linked. Refused either way, its draft is kept and reported, never deleted.
		$marked = class_exists( CreationMark::class, false ) && CreationMark::gated();

		if ( $marked && ! CreationMark::may_link( $new_post_id ) ) {
			return false;
		}

		// A failed link deletes the new post, so no language-less draft is left; a successful one
		// has already invalidated the group's caches.
		$link_ok = $this->link_posts( $source_id, $new_post_id, $target_slug, $source, ! $marked );

		if ( ! $link_ok ) {
			// A write that landed with its reply lost answers false too: deleted only when the tables show no link.
			$landed = $marked ? null : $this->groups->adopt_landed_link( ObjectType::Post, $new_post_id, $source_id, (int) $target_lang->id );

			if ( false === $landed ) {
				wp_delete_post( $new_post_id, true );
			}

			if ( true !== $landed ) {
				return false;
			}

			self::forget_post_language( $source_id );
			self::forget_post_language( $new_post_id );
		}

		$inserted = true;

		$this->finish_new_translation( $content_source, $new_post_id, $target_slug, $source_id, false, $cleaned );

		// An empty translation records its given title, so a machine fill tells it from a typed one; an MT create writes
		// its output right after.
		if ( SourceType::MachineTranslation !== $source ) {
			$new_post = get_post( $new_post_id );

			if ( $new_post instanceof \WP_Post ) {
				StubTitle::record( $new_post );
			}
		}

		return $new_post_id;
	}

	/**
	 * Whether the content source is its group's default-language member, as ContentSync decides for the mirror.
	 *
	 * @param \WP_Post $content_source Post the translation is copied from (resolve_source_post()).
	 * @param int      $source_id      Post the translation was asked for.
	 * @return bool
	 */
	private function is_group_default_member( \WP_Post $content_source, int $source_id ): bool {
		$default = $this->languages->get_default();
		$slug    = $default && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';

		if ( '' === $slug ) {
			return true;
		}

		$translations = $this->get_translations( $source_id );

		if ( [] !== $translations ) {
			return ( $translations[ $slug ] ?? 0 ) === $content_source->ID;
		}

		$language = $this->detect_post_language( $content_source->ID );

		return null === $language || ( isset( $language->slug ) && $language->slug === $slug );
	}

	/**
	 * Give an imported, linked translation what create_translation() gives its own: meta, image, terms, the action.
	 *
	 * Runs as a translation create (is_creating() is true), so sync listeners take it as the starting state.
	 *
	 * @param int    $new_post_id Translation post, already linked in the source's group.
	 * @param int    $source_id   Post it translates.
	 * @param string $target_slug Language slug of the translation.
	 * @return bool False when the source post is gone; nothing is copied then.
	 */
	public function complete_imported_translation( int $new_post_id, int $source_id, string $target_slug ): bool {
		$content_source = $this->resolve_source_post( $source_id );

		if ( ! $content_source instanceof \WP_Post || ! get_post( $new_post_id ) instanceof \WP_Post ) {
			return false;
		}

		$held_key = get_current_blog_id() . ':import_xlat_post_' . $new_post_id;

		self::$creation_locks_held[ $held_key ] = true;

		try {
			$this->finish_new_translation( $content_source, $new_post_id, $target_slug, $source_id, true );
		} finally {
			unset( self::$creation_locks_held[ $held_key ] );
		}

		return true;
	}

	/**
	 * Copy meta, featured image and terms to a new linked translation, then fire `perflocale/translation/created`.
	 *
	 * Failures keep the link (missing meta is re-syncable) and are recorded in `_perflocale_meta_copy_errors`.
	 *
	 * @param \WP_Post $content_source Post the meta, image and terms come from.
	 * @param int      $new_post_id    New translation post ID.
	 * @param string   $target_slug    Target language slug.
	 * @param int      $source_id      Post the translation was created from.
	 * @param bool     $replace        A re-run: its result replaces an earlier run's warning (none left: deleted).
	 * @param string[] $cleaned        Columns the source verdict cleaned (SourceVerdict), named in the copy warning.
	 * @return void
	 */
	private function finish_new_translation( \WP_Post $content_source, int $new_post_id, string $target_slug, int $source_id, bool $replace = false, array $cleaned = [] ): void {
		$copy_errors = [];
		$stopped     = [];
		$left_out    = [];
		$thrown      = [];

		try {
			$this->copy_post_meta( $content_source->ID, $new_post_id, $stopped, $left_out );
		} catch ( \Throwable $e ) {
			$thrown['post_meta'] = get_class( $e );

			$copy_errors[] = [
				'step'    => 'post_meta',
				'message' => [] !== $stopped ? 'rows_not_saved' : 'copy_failed',
			] + ( [] !== $stopped ? [ 'rows' => $stopped ] : [] );
		}

		// The copied MT-able fields are PerfLocale's copies: a meta run translates them again after the source changes.
		$mt_keys = $this->settings->mt_enabled() ? \PerfLocale\MachineTranslation\MetaTranslator::keys_of( $this->settings, $content_source->post_type, $source_id, $new_post_id ) : [];

		if ( [] !== $mt_keys ) {
			require_once __DIR__ . '/../MachineTranslation/MetaWritten.php';
			\PerfLocale\MachineTranslation\MetaWritten::note_copies( $new_post_id, $content_source->ID, array_map( 'strval', $mt_keys ) );
		}

		// Rows or parts of rows the copy left out on purpose (writer trust, damaged data): named in the copy warning.
		foreach ( ( [] === $cleaned ? [] : [ 'cleaned_content' => $cleaned ] ) + $left_out as $step => $keys ) {
			$copy_errors[] = [
				'step'    => $step,
				'message' => '',
				'keys'    => array_values( array_unique( $keys ) ),
			];
		}

		try {
			$this->copy_featured_image( $content_source->ID, $new_post_id, $target_slug );
		} catch ( \Throwable $e ) {
			$thrown['featured_image'] = get_class( $e );

			$copy_errors[] = [
				'step'    => 'featured_image',
				'message' => 'copy_failed',
			];
		}

		try {
			$this->copy_taxonomy_terms( $content_source->ID, $new_post_id, $target_slug );
		} catch ( \Throwable $e ) {
			$thrown['taxonomy_terms'] = get_class( $e );

			$copy_errors[] = [
				'step'    => 'taxonomy_terms',
				'message' => 'copy_failed',
			];
		}

		if ( $replace && empty( $copy_errors ) ) {
			delete_post_meta( $new_post_id, '_perflocale_meta_copy_errors' );
		}

		if ( ! empty( $copy_errors ) ) {
			update_post_meta( $new_post_id, '_perflocale_meta_copy_errors', wp_slash( $copy_errors ) );

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				foreach ( $copy_errors as $err ) {
					// A fixed code and the class only: an exception's text may hold stored data.
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional debug logging
					error_log( 'PerfLocale: copy_' . $err['step'] . ' failed during create_translation for post ' . $new_post_id . ': ' . $err['message'] . ( isset( $thrown[ $err['step'] ] ) ? ' (' . $thrown[ $err['step'] ] . ')' : '' ) );
				}
			}

			/**
			 * Fires when copy steps failed during translation creation; the post and link still exist.
			 *
			 * @hook  perflocale/translation/meta_copy_failed
			 * @since 1.0.0
			 *
			 * @param int                                                  $new_post_id Newly-created translation post ID.
			 * @param int                                                  $source_id   Source post ID the translation was created from.
			 * @param string                                               $target_slug Target language slug.
			 * @param array<int, array{step: string, message: string}>     $errors      One entry per failed copy step; message is a
			 *                                                                          fixed code (copy_failed, rows_not_saved) or ''.
			 */
			do_action( 'perflocale/translation/meta_copy_failed', $new_post_id, $content_source->ID, $target_slug, $copy_errors );
		}

		/**
		 * Fires after a translation post is created. In a machine translation, a title, content or excerpt changed here is
		 * replaced by the machine text.
		 *
		 * @hook perflocale/translation/created
		 *
		 * @param int $new_id Newly-created post ID.
		 * @param string $type Object type ('post' or 'term').
		 * @param string $target_slug Target language slug.
		 * @param int $source_id Source post ID the translation was created from.
		 * @param int $copied_from Post ID the content came from: the default-language post, when $source_id is a translation (since 1.0.8.3).
		 */
		do_action( 'perflocale/translation/created', $new_post_id, 'post', $target_slug, $source_id, $content_source->ID );
	}

	/**
	 * The post create_translation() would copy from, for a caller to authorize.
	 *
	 * Mirrors create_translation()'s decisions on the same cached group map; side-effect free, no user policy.
	 *
	 * @param int    $source_id   Post ID the caller was given.
	 * @param string $target_slug Target language slug.
	 * @return int Post ID that would be copied, or 0 when nothing would be.
	 */
	public function get_copy_source_id( int $source_id, string $target_slug ): int {
		$source_post = get_post( $source_id );

		if ( ! $source_post || 'auto-draft' === $source_post->post_status ) {
			return 0;
		}

		if ( ! $this->languages->find_by_slug( $target_slug ) ) {
			return 0;
		}

		$existing = $this->get_translation_id( $source_id, $target_slug );

		if ( $existing !== null && get_post( $existing ) ) {
			return 0;
		}

		$content_source = $this->resolve_source_post( $source_id );

		return $content_source instanceof \WP_Post ? (int) $content_source->ID : 0;
	}

	/**
	 * Resolve the default-language post as the content source, whatever its status (trash included).
	 *
	 * @param int $source_id Any post ID in the translation group.
	 * @return \WP_Post|null The default-language post, else the source post; null when it was hard-deleted.
	 */
	private function resolve_source_post( int $source_id ): ?\WP_Post {
		$default_lang = $this->languages->get_default();

		if ( ! $default_lang ) {
			return get_post( $source_id );
		}

		$translations = $this->get_translations( $source_id );
		$default_id   = $translations[ $default_lang->slug ] ?? null;

		if ( $default_id && $default_id !== $source_id ) {
			$default_post = get_post( $default_id );

			if ( $default_post ) {
				return $default_post;
			}
		}

		return get_post( $source_id );
	}

	/**
	 * The meta-key patterns never sent to machine translation, filtered with the context 'machine_translation'.
	 *
	 * @return array<int, string>
	 */
	public static function mt_sensitive_meta_patterns(): array {
		/** This filter is documented in src/Translation/PostTranslationManager.php */
		$patterns = apply_filters( 'perflocale/translation/dangerous_meta_patterns', array_merge( self::SENSITIVE_META_PATTERNS, self::MT_SENSITIVE_META_PATTERNS ), 'machine_translation' );

		if ( ! is_array( $patterns ) ) {
			return [];
		}

		return array_values( array_filter( $patterns, 'is_string' ) );
	}

	/**
	 * The sensitive meta-key patterns in force for the current site.
	 *
	 * Asked once per operation: inside a save's sync window (open_patterns_window()) one answer per blog and callback
	 * set, so a callback added or removed during the save is asked at once.
	 *
	 * @return array<int, string>
	 */
	public static function sensitive_meta_patterns(): array {
		$blog = get_current_blog_id();
		$set  = null === self::$patterns_window ? [] : self::patterns_callbacks();

		if ( isset( self::$patterns_window[ $blog ] ) && $set === self::$patterns_window[ $blog ][0] ) {
			return self::$patterns_window[ $blog ][1];
		}

		/** @hook perflocale/translation/dangerous_meta_patterns Filter patterns for meta keys that should never be copied, nor sent to machine translation. The second argument names the list: 'copy', or 'machine_translation' (that list adds token, secret, api_key, apikey, password, license and licence). */
		$patterns = apply_filters( 'perflocale/translation/dangerous_meta_patterns', self::SENSITIVE_META_PATTERNS, 'copy' );
		$patterns = is_array( $patterns ) ? array_values( array_filter( $patterns, 'is_string' ) ) : [];

		if ( null !== self::$patterns_window ) {
			self::$patterns_window[ $blog ] = [ $set, $patterns ];
		}

		return $patterns;
	}

	/**
	 * The patterns filter's callback ids by priority, as core's WP_Hook holds them.
	 *
	 * @return array<array-key, list<string>>
	 */
	private static function patterns_callbacks(): array {
		global $wp_filter;

		$hook = is_array( $wp_filter ) ? ( $wp_filter['perflocale/translation/dangerous_meta_patterns'] ?? null ) : null;
		$out  = [];

		foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : [] as $priority => $at ) {
			$out[ $priority ] = is_array( $at ) ? array_map( 'strval', array_keys( $at ) ) : [];
		}

		return $out;
	}

	/**
	 * Open the window in which sensitive_meta_patterns() answers once per blog: a save's sync and the field-map
	 * producers it runs ask for the same list.
	 *
	 * @return bool Whether this call opened it; only that caller closes it (close_patterns_window()).
	 */
	public static function open_patterns_window(): bool {
		if ( null !== self::$patterns_window ) {
			return false;
		}

		self::$patterns_window = [];

		return true;
	}

	/**
	 * Close the window open_patterns_window() opened.
	 *
	 * @return void
	 */
	public static function close_patterns_window(): void {
		self::$patterns_window = null;
	}

	/**
	 * Whether a meta key matches one of the sensitive patterns, ignoring case.
	 *
	 * Built-in patterns match whole key segments (`_auth` matches `_authTokenHash`, not `_authority`); filter-added
	 * ones match anywhere. See docs-ai/11-code-rationale.md, "PostTranslationManager: sensitive meta key matching".
	 *
	 * @param string       $key      Meta key.
	 * @param array<mixed> $patterns Patterns from sensitive_meta_patterns(); non-strings are ignored.
	 * @return bool
	 */
	public static function is_sensitive_meta_key( string $key, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( ! is_string( $pattern ) ) {
				continue;
			}

			if ( in_array( strtolower( $pattern ), self::SENSITIVE_META_PATTERNS, true ) || in_array( strtolower( $pattern ), self::MT_SENSITIVE_META_PATTERNS, true ) ) {
				// Boundaries are case-sensitive; each glued alternative consumes its own text (one digit, not a run),
				// so the repeated group cannot backtrack exponentially.
				$left  = preg_match( '/^[a-z0-9]/i', $pattern ) ? '(?:(?<![a-zA-Z0-9])|(?<=[a-z])(?=[A-Z]))' : '';
				$right = preg_match( '/[a-z0-9]$/i', $pattern ) ? '(?i:s|[0-9]|key|token|secret|hash|salt|code|id|oriz(?:e|ation)|entication)*(?:(?![a-zA-Z0-9])|(?<=[a-z])(?=[A-Z]))' : '';

				if ( preg_match( '/' . $left . '(?i:' . preg_quote( $pattern, '/' ) . ')' . $right . '/', $key ) ) {
					return true;
				}
			} elseif ( stripos( $key, $pattern ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Copy post meta from source to target, excluding internal WP keys.
	 *
	 * @param int                               $source_id Source post ID.
	 * @param int                               $target_id Target post ID.
	 * @param array<string, int>                $stopped   Set to each key a failed insert stopped => the rows it should hold.
	 * @param array<string, array<int, string>> $left_out  Set to step => keys: 'cleaned_values' (writer trust left a part
	 *                                                     out), 'damaged_rows' (damaged data), 'unreadable_rows' (an
	 *                                                     object of a class not loaded), 'switched' (not copied across
	 *                                                     sites), 'unchecked_keys' (keys_matched_as_own() was not read),
	 *                                                     PodsRelations::LIMITED and ::UNREAD (Pods relations).
	 * @return void
	 * @throws \RuntimeException On an unreadable source or, after the other keys, for stopped inserts.
	 */
	private function copy_post_meta( int $source_id, int $target_id, array &$stopped = [], array &$left_out = [] ): void {
		global $wpdb;

		$stopped  = [];
		$left_out = [];

		// Core can cache an empty array after a failed load. Keep its raw values and row order only on a proven read.
		$stored = $wpdb instanceof \wpdb
			? Readback::select( $wpdb, $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d ORDER BY meta_id ASC', $wpdb->postmeta, $source_id ) )
			: null;

		if ( null === $stored ) {
			throw new \RuntimeException( 'Source meta unreadable.' );
		}

		$all_meta = [];

		foreach ( $stored as $row ) {
			if ( ! is_string( $row['meta_key'] ?? null ) || ! array_key_exists( 'meta_value', $row ) ) {
				throw new \RuntimeException( 'Source meta unreadable.' );
			}

			$all_meta[ $row['meta_key'] ][] = $row['meta_value'];
		}

		unset( $stored );

		// The proven rows replace a stale core cache, in update_meta_cache()'s shape: the exclusions read get_post_meta().
		// A day at most, as every cache write of the plugin; core refills it after.
		wp_cache_set( $source_id, $all_meta, 'post_meta', DAY_IN_SECONDS );

		// WordPress's own per-post bookkeeping, never copied.
		$excluded = [
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_wp_old_date',
			'_encloseme',
			'_pingme',
			'_thumbnail_id',
		];

		// Another plugin's record of what it did with the source (a pending rewrite, a synced product, a shared post).
		require_once __DIR__ . '/ForeignStateKeys.php';
		$excluded = array_merge( $excluded, ForeignStateKeys::KEYS );

		// A product's sales and ratings are its own: its translation starts at 0, as a new product does.
		$own_counts = array_filter( ForeignStateKeys::PRODUCT_KEYS, static fn( string $key ): bool => isset( $all_meta[ $key ] ) && ForeignStateKeys::has( $key, $source_id ) );
		$all_meta   = array_replace( $all_meta, array_fill_keys( $own_counts, [ '0' ] ) );

		// The plugin's own keys with copy `no` in the data registry.
		$own = array_merge( [ '_edit_last' ], DataRegistry::copy_excluded_post_meta() );

		// Copy `if_synced` keys (such as the SEO exclusion) only when Sync Fields lists them.
		$sync_fields = (array) $this->settings->get( 'sync_fields', [] );

		foreach ( DataRegistry::copy_if_synced_post_meta() as $synced_only ) {
			if ( ! in_array( $synced_only, $sync_fields, true ) ) {
				$own[] = $synced_only;
			}
		}

		$excluded = array_merge( $excluded, $own );

		/** @hook perflocale/translation/excluded_meta_keys Filter meta keys excluded from copying. */
		$excluded = apply_filters( 'perflocale/translation/excluded_meta_keys', $excluded, $source_id );

		// Password fields of a field plugin whose add-on is off: leaving the add-on off never widens the copy.
		$excluded = HostPasswordFields::exclude( (array) $excluded, $source_id );

		// Prefixes with copy `no`, such as the per-language featured-image overrides, which would shadow the
		// translation's own image with no panel there to clear them.
		$excluded_prefixes = array_merge( DataRegistry::copy_excluded_post_meta_prefixes(), ForeignStateKeys::PREFIXES );

		$unchecked = [];
		$excluded  = array_merge( (array) $excluded, self::keys_matched_as_own( $source_id, array_keys( $all_meta ), $own, $excluded_prefixes, $unchecked ) );

		$dangerous_patterns = self::sensitive_meta_patterns();
		$pending            = 0;

		// This call's own insert: core fires add_post_meta right before it and added_post_meta after it. A nested add_post_meta
		// (another plugin's filter or listener) is another post, key or blog, or balances itself.
		$blog    = get_current_blog_id();
		$current = '';
		$mine    = static function ( mixed $object_id, mixed $meta_key ) use ( &$current, $target_id, $blog ): bool {
			return is_numeric( $object_id ) && (int) $object_id === $target_id && is_scalar( $meta_key ) && (string) $meta_key === $current && get_current_blog_id() === $blog;
		};
		$tried   = static function ( mixed $object_id = 0, mixed $meta_key = '' ) use ( $mine, &$pending ): void {
			if ( $mine( $object_id, $meta_key ) ) {
				++$pending;
			}
		};
		$landed  = static function ( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ) use ( $mine, &$pending ): void {
			if ( $mine( $object_id, $meta_key ) ) {
				--$pending;
			}
		};
		// A closure by reference, not an arrow function (that copies the count when it is made).
		$started = static function () use ( &$pending ): bool {
			return $pending > 0;
		};

		// Switched to another blog, a field plugin's key cannot be told from a password there: only known keys travel.
		$own_only = \PerfLocale\Translation\Fields\FieldMap::definitions_unavailable();
		// Least trust: rows of a post an author or last editor without unfiltered_html wrote are copied as such a user
		// may store them (core never filters meta); the same rows every run, so a resumed copy matches.
		require_once __DIR__ . '/SourceTrust.php';
		$least = ! SourceTrust::verdict( $source_id )->with_actor();
		// A builder document is copied whole or not at all: an emptied leaf could break the layout. JSON on its own keeps
		// every leaf; an array with a cleaned JSON leaf cannot be told from one with an emptied leaf.
		$documents = $least ? array_fill_keys( array_merge( [], ...array_column( \PerfLocale\MachineTranslation\BuilderLayout::declared(), 'keys' ) ), true ) : [];

		// Pods relations are written through Pods, never as rows: its add_post_meta() filter takes related items off the original.
		$relations = ! $own_only && defined( 'PODS_VERSION' ) ? PodsRelations::of( $source_id, array_keys( $all_meta ) ) : [];
		$all_meta += array_fill_keys( array_keys( $relations ), [] );

		add_action( 'add_post_meta', $tried, PHP_INT_MAX, 2 );
		add_action( 'added_post_meta', $landed, PHP_INT_MIN, 3 );

		try {
			foreach ( $all_meta as $key => $values ) {
				$key = (string) $key; // "123" is an int as an array key.

				if ( in_array( $key, $excluded, true ) || str_starts_with( $key, '_wp_trash' ) ) {
					continue;
				}

				foreach ( $excluded_prefixes as $prefix ) {
					if ( str_starts_with( (string) $key, $prefix ) ) {
						continue 2;
					}
				}

				// Skip keys matching dangerous patterns (credentials, tokens, secrets).
				if ( self::is_sensitive_meta_key( (string) $key, $dangerous_patterns ) ) {
					continue;
				}

				// Not known to be another field than one of ours: this key stays out, the others are copied.
				if ( in_array( (string) $key, $unchecked, true ) ) {
					$left_out['unchecked_keys'][] = (string) $key;
					continue;
				}

				if ( $own_only && ! \PerfLocale\Translation\Fields\FieldMap::travels_switched( (string) $key ) ) {
					$left_out['switched'][] = (string) $key;
					continue;
				}

				$relation = $relations[ $key ] ?? null;

				if ( null !== $relation || ( str_starts_with( (string) $key, '_pods_' ) && isset( $relations[ substr( (string) $key, 6 ) ] ) ) ) {
					$step = null === $relation ? '' : PodsRelations::copy( $source_id, $target_id, (string) $key, $relation, $values );

					if ( '' !== $step ) {
						$left_out[ $step ][] = (string) $key;
					}

					continue;
				}

				$rows = [];

				// One key's failure (a throw from another plugin's filter or listener) stops that key only.
				try {
					foreach ( $values as $value ) {
						// Meta is user data: no class with unserialize side effects is instantiated.
						if ( is_string( $value ) && is_serialized( $value ) ) {
							// Only stdClass (no gadget): Beaver Builder stores stdClass nodes, which an incomplete class breaks.
							// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- allowed_classes restricted to gadget-free stdClass.
							$decoded = @unserialize( $value, [ 'allowed_classes' => [ 'stdClass' ] ] );
							$damaged = false === $decoded && 'b:0;' !== trim( $value );
						} else {
							$decoded = $value;
							// Serialized-looking but unreadable: WordPress never stores such a string itself (it would serialize it).
							// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- No class is instantiated.
							$damaged = is_string( $value ) && is_serialized( $value, false ) && false === @unserialize( $value, [ 'allowed_classes' => false ] );
						}

						// Damaged data is skipped and reported, never stored as a string.
						if ( $damaged ) {
							$left_out['damaged_rows'][] = (string) $key;
							continue;
						}

						// An object of a class not loaded here cannot be written back (core's slashing throws on it).
						if ( self::unreadable_row( $decoded ) ) {
							$left_out['unreadable_rows'][] = (string) $key;
							continue;
						}

						if ( $least && null !== $decoded ) {
							$cut     = false;
							$changed = false;
							$decoded = SourceTrust::least_row( $decoded, 0, $cut, $changed );

							if ( $cut && ! is_string( $decoded ) && isset( $documents[ $key ] ) ) {
								$decoded = null;
							}

							if ( null === $decoded || $cut || $changed ) {
								$left_out['cleaned_values'][] = (string) $key;
							}

							if ( null === $decoded ) {
								continue;
							}
						}

						$rows[] = $decoded;
					}

					// Meta Box group rows lose their password sub-fields before they are written, not after.
					$rows = HostPasswordFields::rows( (string) $key, $rows, $target_id );

					// The name core's actions pass and store: the write below slashes it.
					$current = (string) $key;
					$added   = false;

					$pods_off = function_exists( 'pods_no_conflict_on' ) && PodsRelations::rows_begin();

					try {
						foreach ( $rows as $decoded ) {
							$pending = 0;

							// add_post_meta() unslashes key and value: deep_slash() (arrays and objects) keeps builder JSON intact.
							// Stock and sales rows only once: a sale already written to the new copy keeps its row.
							$added = add_post_meta( $target_id, \PerfLocale\Helper::deep_slash( $current ), \PerfLocale\Helper::deep_slash( $decoded ), '_stock' === $current || '_stock_status' === $current || in_array( $current, $own_counts, true ) );

							// False after this insert started and did not land is a failed insert, not a filter's refusal or a resume's
							// skip: it stops the key, so a stopped copy holds a prefix of the rows, as the resume rules need. The count
							// of rows it should hold lets a save tell a partly copied key from a copied one.
							if ( $started() && false === $added ) {
								$stopped[ $current ] = count( $rows );
								break;
							}
						}
					} finally {
						if ( $pods_off ) {
							PodsRelations::rows_end( $target_id );
						}
					}

					if ( 1 === count( $rows ) && is_int( $added ) && $added > 0 && isset( self::SINGLE_VALUE_KEYS[ $current ] ) ) {
						self::drop_insert_defaults( $target_id, $current, $added );
					}
				} catch ( \Throwable $e ) {
					unset( $e );
					$stopped[ (string) $key ] = [] !== $rows ? count( $rows ) : count( (array) $values );
				}
			}
		} finally {
			remove_action( 'add_post_meta', $tried, PHP_INT_MAX );
			remove_action( 'added_post_meta', $landed, PHP_INT_MIN );
		}

		if ( [] !== $stopped ) {
			throw new \RuntimeException( esc_html( 'Meta rows not saved, key stopped: ' . implode( ', ', array_keys( $stopped ) ) ) );
		}
	}

	/**
	 * Whether any of a key's decoded rows cannot be written back here (unreadable_row()).
	 *
	 * @param array<array-key, mixed> $rows Decoded rows.
	 * @return bool
	 */
	public static function has_unreadable_row( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( self::unreadable_row( $row ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a decoded row holds an object of a class not loaded here, or nests deeper than ROW_DEPTH.
	 *
	 * @param mixed $value Decoded row.
	 * @param int   $depth Nesting depth.
	 * @return bool
	 */
	private static function unreadable_row( mixed $value, int $depth = 0 ): bool {
		if ( $value instanceof \__PHP_Incomplete_Class ) {
			return true;
		}

		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return false;
		}

		if ( $depth >= self::ROW_DEPTH ) {
			return true;
		}

		foreach ( is_array( $value ) ? $value : get_object_vars( $value ) as $leaf ) {
			if ( self::unreadable_row( $leaf, $depth + 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The source's keys that the meta_key column matches with one of PerfLocale's own keys that are never copied: they stay
	 * out too. One read, only when a key can match.
	 *
	 * @param int               $source_id Source post.
	 * @param list<int|string>  $keys      The source's keys.
	 * @param list<string>      $own       Our keys never copied (at least one).
	 * @param list<string>      $prefixes  Our key prefixes never copied.
	 * @param list<string>      $unchecked Set to the keys that needed the read when it failed.
	 * @return list<string>
	 */
	private static function keys_matched_as_own( int $source_id, array $keys, array $own, array $prefixes, array &$unchecked = [] ): array {
		global $wpdb;

		// Lower-case letters, digits and ASCII signs match only themselves in WordPress's default collations.
		$keys = array_values( array_filter( array_map( 'strval', $keys ), static fn( string $key ): bool => 1 === preg_match( '/[^\x21-\x40\x5B-\x7E]/', $key ) ) );

		if ( [] === $keys || ! $wpdb instanceof \wpdb ) {
			return [];
		}

		// Not LIKE: Readback cannot compare a statement with a backslash when a `query` filter adds a comment. LOWER(): SQLite's LEFT() compares bytes.
		$where = 'meta_key IN (' . implode( ', ', array_fill( 0, count( $own ), '%s' ) ) . ')';

		$args  = $own;

		foreach ( $prefixes as $prefix ) {
			$where .= ' OR LOWER(LEFT(meta_key, %d)) = %s';
			$args[] = strlen( $prefix );
			$args[] = $prefix;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds one %s per key, a %d and a %s per prefix.
		$found = Readback::select( $wpdb, $wpdb->prepare( "SELECT meta_key FROM %i WHERE post_id = %d AND ( {$where} )", $wpdb->postmeta, $source_id, ...$args ) );

		if ( null === $found ) {
			$unchecked = $keys;

			return [];
		}

		return array_values( array_diff( array_intersect( $keys, array_filter( array_column( $found, 'meta_key' ), 'is_string' ) ), $own ) );
	}

	/**
	 * Delete the rows an insert hook wrote before the copied row of a single-value key, by their exact ids.
	 *
	 * Positive proof: the read must see the copied row; a failed read deletes nothing.
	 *
	 * @param int    $post_id The new translation.
	 * @param string $key     A SINGLE_VALUE_KEYS key.
	 * @param int    $mine    Meta id of the copied row.
	 * @return void
	 */
	private static function drop_insert_defaults( int $post_id, string $key, int $mine ): void {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Meta ids, which no meta API returns; read once.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $post_id, $key ), ARRAY_A );
		$ids  = array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, array_column( \PerfLocale\Database\MetaRows::only( $rows, $key ), 'meta_id' ) );

		if ( '' !== $wpdb->last_error || ! in_array( $mine, $ids, true ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			if ( $id > 0 && $id !== $mine ) {
				delete_metadata_by_mid( 'post', $id );
			}
		}
	}

	/**
	 * Take keys out of a post's copy notice, and the notice away with its last entry. A compare-and-set on its row: what
	 * another request took out in between never comes back, and a dismissed notice stays dismissed. The entry of a copy that
	 * failed as a whole names no key: it lists the ones taken out as `changed`.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $keys    Meta keys.
	 * @return void
	 */
	public static function forget_copy_keys( int $post_id, array $keys ): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		require_once __DIR__ . '/MirrorRows.php';

		for ( $round = 0; $round < 5; $round++ ) {
			$rows = MirrorRows::rows( $post_id, '_perflocale_meta_copy_errors' ) ?? [];
			$mid  = array_key_first( $rows );
			$left = [];

			if ( null === $mid ) {
				break;
			}

			foreach ( (array) maybe_unserialize( $rows[ $mid ] ) as $entry ) {
				if ( is_array( $entry ) && is_array( $entry['keys'] ?? null ) ) {
					$entry['keys'] = array_values( array_filter( $entry['keys'], static fn( mixed $key ): bool => ! in_array( $key, $keys, true ) ) );
				}

				if ( is_array( $entry ) && is_array( $entry['rows'] ?? null ) ) {
					$entry['rows'] = array_diff_key( $entry['rows'], array_flip( $keys ) );
				} elseif ( is_array( $entry ) && 'post_meta' === ( $entry['step'] ?? '' ) ) {
					$entry['changed'] = array_values( array_unique( array_merge( array_filter( (array) ( $entry['changed'] ?? [] ), 'is_string' ), $keys ) ) );
				}

				if ( ! is_array( $entry ) || ( [] !== ( $entry['keys'] ?? null ) && [] !== ( $entry['rows'] ?? null ) ) ) {
					$left[] = $entry;
				}
			}

			$value = maybe_serialize( $left );

			if ( $value === $rows[ $mid ] ) {
				break;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set; the post's meta cache is dropped below.
			if ( [] === $left ) {
				$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->postmeta, $mid, $rows[ $mid ] ) ?? '' );
			} else {
				$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->postmeta, $value, $mid, $rows[ $mid ] ) ?? '' );
			}
			// phpcs:enable

			if ( 0 !== $affected ) {
				break;
			}
		}

		wp_cache_delete( $post_id, 'post_meta' );
		wp_cache_set_posts_last_changed();
	}

	/**
	 * Add one entry to a new translation's copy notice (`_perflocale_meta_copy_errors`), for a step an add-on left out.
	 *
	 * @param int                  $post_id The new translation.
	 * @param array<string, mixed> $entry   step, message, and the step's own fields.
	 * @return void
	 */
	public static function note_copy_step( int $post_id, array $entry ): void {
		$errors   = get_post_meta( $post_id, '_perflocale_meta_copy_errors', true );
		$errors   = is_array( $errors ) ? $errors : [];
		$errors[] = $entry;

		update_post_meta( $post_id, '_perflocale_meta_copy_errors', wp_slash( $errors ) );
	}

	/**
	 * Whether a stopped creation's redo keeps this step (RedoKeep); the class is loaded only by a redo.
	 *
	 * @param int         $post_id  The translation.
	 * @param string      $step     'featured_image' or 'taxonomy_terms'.
	 * @param string|null $taxonomy The taxonomy, for 'taxonomy_terms'.
	 * @return bool
	 */
	private static function kept_on_redo( int $post_id, string $step, ?string $taxonomy = null ): bool {
		return class_exists( RedoKeep::class, false ) && RedoKeep::keeps( $post_id, $step, $taxonomy );
	}

	/**
	 * Copy featured image from source to target.
	 *
	 * @param int    $source_id   Source post ID.
	 * @param int    $target_id   Target post ID.
	 * @param string $target_slug Target language slug.
	 * @return void
	 * @throws \RuntimeException When the image could not be read.
	 */
	private function copy_featured_image( int $source_id, int $target_id, string $target_slug ): void {
		if ( self::kept_on_redo( $target_id, 'featured_image' ) ) {
			return;
		}

		$thumbnail_id = ContentSync::stored_image( $source_id );

		// Unread is not "no image": the caller records the failed step.
		if ( null === $thumbnail_id ) {
			throw new \RuntimeException( 'featured_image' );
		}

		if ( $thumbnail_id ) {
			set_post_thumbnail( $target_id, $this->attachment_in_language( $thumbnail_id, $target_slug ) );
		}
	}

	/**
	 * The copy of an attachment that belongs to a language, when the site has one.
	 *
	 * Sites migrated from per-language media duplicates keep those copies linked in a group.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $lang_slug     Language slug.
	 * @return int The language's copy, or $attachment_id when it has none.
	 */
	public function attachment_in_language( int $attachment_id, string $lang_slug ): int {
		if ( $attachment_id <= 0 || $lang_slug === '' ) {
			return $attachment_id;
		}

		$copy_id = $this->get_translations( $attachment_id )[ $lang_slug ] ?? 0;

		if ( $copy_id > 0 && $copy_id !== $attachment_id && get_post_type( $copy_id ) === 'attachment' ) {
			return (int) $copy_id;
		}

		return $attachment_id;
	}

	/**
	 * Copy taxonomy terms from source to target, creating translated term copies parents-first.
	 *
	 * @param int    $source_id Source post ID.
	 * @param int    $target_id Target post ID.
	 * @param string $target_slug Target language slug.
	 * @return void
	 * @throws \RuntimeException When a term was not assigned, or in a redo a source term got no translation, the terms did
	 *                           not land, the placeholder stayed or other terms are beside it.
	 */
	private function copy_taxonomy_terms( int $source_id, int $target_id, string $target_slug ): void {
		$taxonomies   = $this->settings->get_translatable_taxonomies();
		$term_manager = new TermTranslationManager( $this->cache );
		$failed       = false;

		foreach ( $taxonomies as $taxonomy ) {
			$terms = wp_get_object_terms( $source_id, $taxonomy );

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			// Before any term translation is looked up or created: a redo's kept taxonomy gets none.
			if ( self::kept_on_redo( $target_id, 'taxonomy_terms', (string) $taxonomy ) ) {
				$failed = $failed || RedoKeep::fails( $target_id, (string) $taxonomy );
				continue;
			}

			// Sort by ancestor depth (parents first) for hierarchical taxonomies.
			usort(
				$terms,
				function ( \WP_Term $a, \WP_Term $b ) use ( $taxonomy ): int {
					return count( get_ancestors( $a->term_id, $taxonomy ) )
					- count( get_ancestors( $b->term_id, $taxonomy ) );
				}
			);

			$target_term_ids = [];

			foreach ( $terms as $term ) {
				// Find existing translation or create a new one.
				$translated_id = $term_manager->get_translation_id( $term->term_id, $target_slug );

				if ( $translated_id === null ) {
					$translated_id = $term_manager->create_translation(
						$term->term_id,
						$taxonomy,
						$target_slug,
						true
					);
				}

				if ( $translated_id ) {
					$target_term_ids[] = (int) $translated_id;
				}
			}

			// In a redo, a source term without a translation (busy lock, failed read or insert, deleted term) fails the step
			// and none is written, so the retry finds the taxonomy as it was (core writes the earlier rows, then fails).
			if ( count( $target_term_ids ) < count( $terms ) && class_exists( RedoKeep::class, false ) && RedoKeep::fail( $target_id, (string) $taxonomy ) ) {
				$failed = true;
				continue;
			}

			if ( [] === $target_term_ids ) {
				continue;
			}

			// A redo appends and removes only the insert's placeholder (RedoKeep); its failure fails the step.
			$redo     = class_exists( RedoKeep::class, false ) ? RedoKeep::set_terms( $target_id, (string) $taxonomy, $target_term_ids ) : null;
			$assigned = $redo ?? wp_set_object_terms( $target_id, $target_term_ids, $taxonomy );
			// Core skips a term deleted since its lookup.
			$failed = $failed || is_wp_error( $redo ) || ( null === $redo && is_array( $assigned ) && count( $assigned ) < count( array_unique( $target_term_ids ) ) );

			// A WP_Error is not a throw, so the caller's try/catch cannot see it.
			if ( is_wp_error( $assigned ) && function_exists( 'error_log' ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on a silent term-copy failure path.
				error_log(
					sprintf(
						'[perflocale] copy_taxonomy_terms: failed to assign %s terms to post %d: %s',
						$taxonomy,
						$target_id,
						$assigned->get_error_message()
					)
				);
			}
		}

		if ( $failed ) {
			throw new \RuntimeException( 'Terms not copied.' );
		}
	}

	/**
	 * Link two posts as translations of each other, in the source's group or a new one.
	 * A published target that leaves another language, or had none, is re-checked as set_post_language() does.
	 *
	 * @param int        $source_id Source post ID.
	 * @param int        $target_id Target post ID.
	 * @param string     $target_slug Target language slug.
	 * @param SourceType $source Provenance tag persisted on the new link row.
	 * @param bool       $replace False: never take the language's slot from another post (a creation mark's link).
	 * @return bool
	 */
	public function link_posts( int $source_id, int $target_id, string $target_slug, SourceType $source = SourceType::Manual, bool $replace = true ): bool {
		$published = in_array( get_post_status( $target_id ), [ 'publish', 'future', 'private' ], true );
		$left      = $published ? $this->detect_post_language( $target_id ) : null;

		if ( ! $this->link_into_group( $source_id, $target_id, $target_slug, $source, $replace ) ) {
			return false;
		}

		$lang = $this->languages->find_by_slug( $target_slug );
		// No language before: its slug was checked as the default language's.
		$was = $left ?? ( $published ? $this->languages->get_default() : null );

		if ( $was && $lang && ( get_object_vars( $was )['id'] ?? 0 ) !== ( get_object_vars( $lang )['id'] ?? 0 ) ) {
			$this->recheck_slug( $target_id, $lang );
		}

		return true;
	}

	/**
	 * Re-check a moved post's slug in its new language (PostSlugCheck, required here: it stays out of the classmap).
	 *
	 * @param int    $post_id Post ID.
	 * @param object $lang    Its new language.
	 * @return void
	 */
	private function recheck_slug( int $post_id, object $lang ): void {
		require_once __DIR__ . '/PostSlugCheck.php';

		PostSlugCheck::recheck( $post_id, $lang );
	}

	/**
	 * Write the link row of link_posts().
	 *
	 * @param int        $source_id Source post ID.
	 * @param int        $target_id Target post ID.
	 * @param string     $target_slug Target language slug.
	 * @param SourceType $source Provenance tag persisted on the new link row.
	 * @param bool       $replace False: never take the language's slot from another post.
	 * @return bool
	 */
	private function link_into_group( int $source_id, int $target_id, string $target_slug, SourceType $source, bool $replace ): bool {
		$target_lang = $this->languages->find_by_slug( $target_slug );

		if ( ! $target_lang ) {
			return false;
		}

		// Find existing group for the source.
		$group = $this->groups->find_for_object( $source_id, ObjectType::Post );

		if ( $group ) {
			// Add target to existing group.
			$result = $this->groups->link_object(
				(int) $group->id,
				$target_id,
				(int) $target_lang->id,
				TranslationStatus::Empty->value,
				$source,
				$replace
			);

			if ( $result !== false ) {
				// The memo may hold null for the target from before the link (the slug filter during its insert).
				unset( self::$lang_cache[ self::lang_cache_key( $target_id ) ] );
			}

			return $result !== false;
		}

		// First group: no unique key on (type, object_id), so concurrent callers would create two groups.
		$lock_name = 'link_post_first_group_' . $source_id;

		$lock_result = \PerfLocale\Concurrency\Lock::with(
			$lock_name,
			30,
			function () use ( $source_id, $target_id, $target_slug, $target_lang, $source, $replace ): bool {
				// Re-read inside the lock, after dropping the memoised null, or a second group is created.
				$this->groups->invalidate_find_cache( $source_id, ObjectType::Post );
				$double_check = $this->groups->find_for_object( $source_id, ObjectType::Post );
				if ( $double_check ) {
					$result = $this->groups->link_object(
						(int) $double_check->id,
						$target_id,
						(int) $target_lang->id,
						TranslationStatus::Empty->value,
						$source,
						$replace
					);
					if ( $result !== false ) {
						unset( self::$lang_cache[ self::lang_cache_key( $target_id ) ] );
					}
					return $result !== false;
				}

				// A source deleted while a dead worker held the lock would leave an orphan group.
				if ( ! get_post( $source_id ) ) {
					return false;
				}

				$source_lang = $this->detect_post_language( $source_id );

				if ( ! $source_lang ) {
					$source_lang = $this->languages->get_default();
				}

				if ( ! $source_lang ) {
					return false;
				}

				// The source row stays Manual; only the target link takes $source.
				$group_id = $this->groups->create_group(
					ObjectType::Post,
					$source_id,
					(int) $source_lang->id,
					TranslationStatus::Published->value
				);

				if ( $group_id === false ) {
					return false;
				}

				$result = $this->groups->link_object(
					$group_id,
					$target_id,
					(int) $target_lang->id,
					TranslationStatus::Empty->value,
					$source,
					$replace
				);

				if ( $result !== false ) {
					unset(
						self::$lang_cache[ self::lang_cache_key( $source_id ) ],
						self::$lang_cache[ self::lang_cache_key( $target_id ) ]
					);
				}

				return $result !== false;
			}
		);

		if ( $lock_result !== null ) {
			return $lock_result;
		}

		// Lost the lock: re-read once (memoised null dropped) and join the other worker's group if it landed.
		$this->groups->invalidate_find_cache( $source_id, ObjectType::Post );
		$retry_group = $this->groups->find_for_object( $source_id, ObjectType::Post );
		if ( ! $retry_group ) {
			// Sibling hasn't committed yet; caller can retry.
			return false;
		}

		$result = $this->groups->link_object(
			(int) $retry_group->id,
			$target_id,
			(int) $target_lang->id,
			TranslationStatus::Empty->value,
			$source,
			$replace
		);
		if ( $result !== false ) {
			unset( self::$lang_cache[ self::lang_cache_key( $target_id ) ] );
		}
		return $result !== false;
	}

	/**
	 * Bump the found_rows generation when a published post's language changes outside a save (no status transition).
	 *
	 * @param int $post_id Post whose language changed.
	 * @return void
	 */
	private function maybe_flush_found_rows( int $post_id ): void {
		if ( get_post_status( $post_id ) === 'publish' ) {
			\PerfLocale\Cache\CacheManager::bump_group_generation( 'perflocale_found_rows' );
		}
	}

	/**
	 * Clear the cached hreflang of a post's group after its language changed, through CacheInvalidator.
	 *
	 * @param int             $post_id    Post whose language changed.
	 * @param array<int, int> $member_ids Its group's members.
	 * @return void
	 */
	private function clear_group_hreflang( int $post_id, array $member_ids ): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'cache_invalidator' ) ) {
			return;
		}

		$invalidator = $plugin->get( 'cache_invalidator' );

		if ( $invalidator instanceof \PerfLocale\Cache\CacheInvalidator ) {
			$invalidator->clear_hreflang_after_member_change( $post_id, $member_ids );
		}
	}

	/**
	 * Swap a post's wrong-language terms for their current-language siblings, when that service is loaded.
	 *
	 * @param int $post_id Post whose language changed.
	 * @return void
	 */
	private function normalize_terms_to_language( int $post_id ): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'term_assignment_filter' ) ) {
			return;
		}

		$filter = $plugin->get( 'term_assignment_filter' );

		if ( $filter instanceof TermAssignmentFilter ) {
			$filter->normalize_post_terms( $post_id );
		}
	}

	/**
	 * Set the language for a post (creating a group if needed).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $lang_slug Language slug.
	 * @return bool
	 */
	public function set_post_language( int $post_id, string $lang_slug ): bool {
		/** @var object{id: int|string}|null $lang */
		$lang = $this->languages->find_by_slug( $lang_slug );

		if ( ! $lang ) {
			return false;
		}

		/** @var object{id: int|string}|null $group */
		$group = $this->groups->find_for_object( $post_id, ObjectType::Post );

		if ( $group ) {
			global $wpdb;

			$links_table = \PerfLocale\Database\Schema::table( 'translation_links' );

			// The post's own row, and the one of another post holding the target language (unique key on group_id, language_id).
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			/** @var list<\stdClass&object{object_id: int|string, language_id: int|string}>|null $rows */
			$rows = $wpdb instanceof \wpdb ? $wpdb->get_results(
				$wpdb->prepare(
					'SELECT object_id, language_id FROM %i
					WHERE group_id = %d AND ( language_id = %d OR object_id = %d )',
					$links_table,
					(int) $group->id,
					(int) $lang->id,
					$post_id
				)
			) : null;
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

			// No rows is also a query error.
			if ( ! is_array( $rows ) || $wpdb->last_error ) {
				return false;
			}

			$held = false;

			foreach ( $rows as $row ) {
				if ( (int) $row->object_id === $post_id ) {
					$held = (int) $row->language_id === (int) $lang->id;
				} elseif ( (int) $row->language_id === (int) $lang->id ) {
					// Language is already taken by a sibling in this translation group.
					return false;
				}
			}

			// The language it leaves, for that language's template references.
			$left_language = $this->detect_post_language( $post_id );
			$left_id       = is_object( $left_language ) && isset( $left_language->id ) && is_numeric( $left_language->id ) ? (int) $left_language->id : 0;

			// Unchanged in the table and in this request's copy: nothing to write or invalidate. A copy that differs is repaired below.
			if ( $held && $left_id === (int) $lang->id ) {
				return true;
			}

			$new_lang = (int) $lang->id;
			$group_id = (int) $group->id;
			$touch    = \PerfLocale\Database\Schema::touch_write_time( [ [ 'language_id', '%d', 'int' ] ] );

			if ( '' === $touch || ! $wpdb instanceof \wpdb ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update(
					$links_table,
					[ 'language_id' => $new_lang ],
					[
						'group_id'  => $group_id,
						'object_id' => $post_id,
					],
					[ '%d' ],
					[ '%d', '%d' ]
				);
			} else {
				// SQLite: the write time MySQL's ON UPDATE CURRENT_TIMESTAMP gives, as Schema::touch_write_time() builds it.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET language_id = %d, updated_at = CASE WHEN language_id = %d THEN updated_at ELSE NOW() END WHERE group_id = %d AND object_id = %d',
						$links_table,
						$new_lang,
						$new_lang,
						$group_id,
						$post_id
					) ?? ''
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			// False also when a concurrent writer took the slot after the check (duplicate key).
			if ( $updated === false ) {
				return false;
			}

			// 0 rows is a deleted row (failure) or an unchanged language (MySQL counts changed rows): re-read.
			if ( $updated === 0 ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$current_lang = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT language_id FROM %i WHERE group_id = %d AND object_id = %d LIMIT 1',
						$links_table,
						(int) $group->id,
						$post_id
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

				if ( $current_lang === null || (int) $current_lang !== (int) $lang->id ) {
					return false;
				}
				// Else the language already had this value: success.
			}

			$member_ids = $this->groups->invalidate_group_cache( (int) $group->id );

			// invalidate_group_cache() leaves this memo holding the prior language.
			unset( self::$lang_cache[ self::lang_cache_key( $post_id ) ] );

			// A move between languages: re-check the slug once the memos hold the new language (its update hooks build
			// links), before the cache clears below, so they also cover a rename.
			if ( $left_id > 0 && $left_id !== $new_lang ) {
				$this->recheck_slug( $post_id, $lang );
			}

			// No transition_post_status fires here.
			$this->maybe_flush_found_rows( $post_id );

			// Terms follow the post to its new language.
			if ( $updated === 1 ) {
				$this->normalize_terms_to_language( $post_id );

				// Cached WP_Query lists are keyed by SQL and last_changed; the SQL is unchanged, so restamp.
				wp_cache_set_posts_last_changed();

				// Outside a post save nothing else clears the group's hreflang.
				$this->clear_group_hreflang( $post_id, $member_ids );

				// Template menu and pattern references follow the new language at the end of the request.
				TemplateBlockRefs::note_language_change( $post_id, $left_id );
			}

			return true;
		}

		$lang_id  = (int) $lang->id;
		$group_id = $this->groups->create_group(
			ObjectType::Post,
			$post_id,
			$lang_id,
			TranslationStatus::Published->value
		);

		if ( $group_id !== false ) {
			// Both memos may hold null from before the post had a language.
			$this->groups->invalidate_find_cache( $post_id, ObjectType::Post );
			unset( self::$lang_cache[ self::lang_cache_key( $post_id ) ] );

			// A slug checked without a language counted as the default one: re-check under any other first language.
			$default = $this->languages->get_default();
			$default = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

			if ( $default > 0 && $default !== $lang_id ) {
				$this->recheck_slug( $post_id, $lang );
			}

			// No transition_post_status fires here.
			$this->maybe_flush_found_rows( $post_id );

			// The post joins its language's cached WP_Query lists.
			wp_cache_set_posts_last_changed();
		}

		return $group_id !== false;
	}
}
