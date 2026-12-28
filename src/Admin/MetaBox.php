<?php
/**
 * Translation meta box for the classic editor.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Router\LanguageRouter;
use PerfLocale\Translation\PostSlugCheck;
use PerfLocale\Translation\PostTranslationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the translation meta box to the classic post editor.
 */
final class MetaBox {

	/**
	 * Redirect query argument: how many translations a save or Bulk Edit's Sync Fields did not reach.
	 */
	public const SYNC_SKIPPED_ARG = 'perflocale_sync_skipped';

	/**
	 * Redirect query argument: the Sync Fields a save kept on its post alone, comma-separated under the reason.
	 */
	public const SYNC_KEPT_ARG = 'perflocale_sync_kept';

	/**
	 * Redirect query argument: what a product save did not copy (InventoryFieldSync::save_notices()).
	 */
	public const WC_NOTICE_ARG = 'perflocale_wc_notice';

	/**
	 * The admin-post.php action (and nonce prefix) that drops a translation's copy warning.
	 */
	public const DISMISS_COPY_ERRORS = 'perflocale_dismiss_copy_errors';

	/**
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Published URL per post before this request's metabox save.
	 *
	 * @var array<int, string>
	 */
	private array $url_before = [];

	/**
	 * Constructor.
	 *
	 * @param LanguageRouter $router Language router.
	 * @param CacheManager   $cache Cache manager.
	 */
	public function __construct( LanguageRouter $router, CacheManager $cache ) {
		$this->cache = $cache;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'pre_post_update', [ $this, 'remember_url' ] );
		add_action( 'save_post', [ $this, 'save_meta_box' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_notices', [ $this, 'maybe_show_meta_copy_errors' ] );
		add_action( 'admin_notices', [ $this, 'maybe_show_language_save_error' ] );
		add_action( 'admin_notices', [ $this, 'maybe_show_sync_skipped' ] );
		add_action( 'admin_notices', [ $this, 'maybe_show_sync_kept' ] );
		add_filter( 'redirect_post_location', [ $this, 'add_sync_skipped_arg' ], 10, 2 );
		add_filter( 'wp_redirect', [ $this, 'add_bulk_sync_skipped_arg' ], 10, 1 );
		add_filter( 'removable_query_args', [ $this, 'remove_sync_skipped_arg' ] );
		// The `_perflocale_meta_copy_errors` cleanup is a save_post hook in Bootstrap: REST and CLI saves skip MetaBox.

		// The term checklist shows only terms in the post's language.
		add_filter( 'wp_terms_checklist_args', [ $this, 'filter_terms_checklist_by_language' ], 10, 2 );
	}

	/**
	 * Restrict the post editor's term checklist to the post's language (two or more languages, opt-out filter).
	 *
	 * @param mixed $args    Checklist args as the caller passed them: an array, a query string or an object.
	 * @param int   $post_id Post ID the checklist is for.
	 * @return mixed The args, language-scoped when they were an array, otherwise unchanged.
	 */
	public function filter_terms_checklist_by_language( $args, int $post_id ) {
		// A query string or object is valid input (no array type hint): return it unchanged, not coerced.
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$screen = get_current_screen();

		if ( ! $screen || ( $screen->base !== 'post' && $screen->id !== 'post' ) ) {
			return $args;
		}

		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );

		if ( ! in_array( $screen->post_type, $settings->get_translatable_post_types(), true ) ) {
			return $args;
		}

		/**
		 * Filter whether to scope the taxonomy checklist to the post's language.
		 *
		 * Return false to show all terms, as core does.
		 *
		 * @hook perflocale/admin/filter_terms_checklist
		 * @param bool $enabled Default true when 2+ languages active.
		 * @param int  $post_id Post ID.
		 * @param array $args    Checklist args.
		 */
		$enabled = apply_filters( 'perflocale/admin/filter_terms_checklist', true, $post_id, $args );

		if ( ! $enabled ) {
			return $args;
		}

		$lang_repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );

		if ( count( $lang_repo->get_active() ) < 2 ) {
			return $args;
		}

		$manager   = new PostTranslationManager( $this->cache, $settings );
		$post_lang = $manager->detect_post_language( $post_id );

		if ( ! $post_lang ) {
			// A new post has no language yet: use the default language.
			$default = $lang_repo->get_default();
			if ( ! $default ) {
				return $args;
			}
			$post_lang = $default;
		}

		// TermQueryFilter reads this arg first; explicit so post-new.php, without a post context, is scoped too.
		$args['perflocale_language_id'] = (int) $post_lang->id;

		return $args;
	}

	/**
	 * Enqueue the metabox stylesheet on the classic editor of a translatable post type.
	 *
	 * @param mixed $hook Current admin page hook (mixed: iframe_header() passes null outside admin.php).
	 * @return void
	 */
	public function enqueue_assets( mixed $hook ): void {
		if ( $hook !== 'post.php' && $hook !== 'post-new.php' ) {
			return;
		}

		$screen = get_current_screen();

		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			// Block editor uses its own React sidebar panel.
			return;
		}

		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );

		if ( ! $screen || ! in_array( $screen->post_type, $settings->get_translatable_post_types(), true ) ) {
			return;
		}

		wp_enqueue_style(
			'perflocale-metabox',
			PERFLOCALE_URL . 'assets/css/metabox.css',
			[],
			PERFLOCALE_VERSION
		);
	}

	/**
	 * Add the translation meta box to translatable post types.
	 *
	 * @return void
	 */
	public function add_meta_box(): void {
		// Skip in block editor - the Gutenberg PluginDocumentSettingPanel handles it.
		$screen = get_current_screen();

		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}

		$settings   = \PerfLocale\Plugin::get_instance()->get( 'settings' );
		$post_types = $settings->get_translatable_post_types();

		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'perflocale-translations',
				__( 'Translations', 'perflocale' ),
				[ $this, 'render' ],
				$post_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the meta box content.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( \WP_Post $post ): void {
		$plugin    = \PerfLocale\Plugin::get_instance();
		$lang_repo = $plugin->get( 'lang_repo' );
		$manager   = new PostTranslationManager( $this->cache, $plugin->get( 'settings' ) );
		$languages = $lang_repo->get_active();

		wp_nonce_field( 'perflocale_meta_box', 'perflocale_meta_nonce' );

		$post_lang = $manager->detect_post_language( $post->ID );

		// The shared language list. The inputs below stay here: only save_meta_box() handles them, see
		// docs-ai/11-code-rationale.md, "TranslationsPanel: host editors".
		$plugin->get( 'translations_panel' )->render( $post->ID, [ 'context' => 'metabox' ] );

		echo '<div class="perflocale-mb-footer">';
		$post_type_obj  = get_post_type_object( $post->post_type );
		$singular_label = $post_type_obj ? $post_type_obj->labels->singular_name : __( 'Post', 'perflocale' );
		/* translators: %s: post type singular name (e.g. "Product", "Page") */
		echo '<label for="perflocale_post_language">' . esc_html( sprintf( __( '%s Language', 'perflocale' ), $singular_label ) ) . '</label>';
		echo '<select id="perflocale_post_language" name="perflocale_post_language">';

		$select_allowed = [
			'option' => [
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			],
		];
		foreach ( $languages as $lang ) {
			echo wp_kses(
				'<option value="' . esc_attr( $lang->slug ) . '"' . selected( $post_lang && $post_lang->slug === $lang->slug, true, false ) . '>' . esc_html( LanguageLabel::get( $lang ) ) . '</option>',
				$select_allowed
			);
		}

		echo '</select>';
		echo '</div>';

		// Not on products: the WooCommerce Advanced-tab checkbox owns the same meta key there.
		if ( ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			$optout = get_post_meta( $post->ID, \PerfLocale\Translation\SyncMeta::SYNC_OPTOUT_META, true ) === 'yes';

			echo '<div class="perflocale-mb-footer">';
			echo '<label style="display:flex;gap:6px;align-items:flex-start;">';
			echo '<input type="checkbox" name="perflocale_sync_optout" value="yes"' . checked( $optout, true, false ) . ' style="margin-top:2px;">';
			echo '<span>' . esc_html__( 'Independent across languages - do not sync this post\'s shared fields (featured image, configured sync fields) with its translations, in either direction.', 'perflocale' ) . '</span>';
			echo '</label>';
			// Marker: an unchecked box sends nothing, so only a submit with this marker may clear the flag.
			echo '<input type="hidden" name="perflocale_sync_optout_present" value="1">';
			echo '</div>';
		}

		// SEO opt-out (hreflang and sitemap alternates), on products too: no other UI owns this flag.
		$seo_excluded = get_post_meta( $post->ID, \PerfLocale\Helper::SEO_EXCLUDE_META, true ) === 'yes';

		echo '<div class="perflocale-mb-footer">';
		echo '<label style="display:flex;gap:6px;align-items:flex-start;">';
		echo '<input type="checkbox" name="perflocale_seo_exclude" value="yes"' . checked( $seo_excluded, true, false ) . ' style="margin-top:2px;">';
		echo '<span>' . esc_html__( 'Hide from hreflang and sitemap alternates - search engines will not be told this translation is an alternate of its siblings.', 'perflocale' ) . '</span>';
		echo '</label>';
		echo '<input type="hidden" name="perflocale_seo_exclude_present" value="1">';
		echo '</div>';
	}

	/**
	 * Save meta box data when the post is saved.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function save_meta_box( int $post_id, ?\WP_Post $post = null ): void {
		// Nullable: core passes null for a post deleted after the write, and some plugins pass one argument.
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( ! isset( $_POST['perflocale_meta_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_key( $_POST['perflocale_meta_nonce'] ), 'perflocale_meta_box' ) ) {
			return;
		}

		// The form is for its own post (post_ID), not a sibling or stub saved in the same request.
		$form_post = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;

		if ( $form_post !== $post_id ) {
			return;
		}

		if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
			// The slug may have been decided for the form's language while the save was still allowed.
			require_once __DIR__ . '/../Translation/PostSlugCheck.php';
			PostSlugCheck::recheck( $post_id, null );

			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// Only when the box submitted (marker present), so REST and CLI saves never clear the flag.
		if ( isset( $_POST['perflocale_sync_optout_present'] ) ) {
			if ( isset( $_POST['perflocale_sync_optout'] ) ) {
				update_post_meta( $post_id, \PerfLocale\Translation\SyncMeta::SYNC_OPTOUT_META, 'yes' );
			} else {
				delete_post_meta( $post_id, \PerfLocale\Translation\SyncMeta::SYNC_OPTOUT_META );
			}
		}

		// Same marker guard; CacheInvalidator::on_save_post clears the hreflang caches on this save.
		if ( isset( $_POST['perflocale_seo_exclude_present'] ) ) {
			if ( isset( $_POST['perflocale_seo_exclude'] ) ) {
				update_post_meta( $post_id, \PerfLocale\Helper::SEO_EXCLUDE_META, 'yes' );
			} else {
				delete_post_meta( $post_id, \PerfLocale\Helper::SEO_EXCLUDE_META );
			}
		}

		$language = sanitize_key( $_POST['perflocale_post_language'] ?? '' );

		if ( $language !== '' ) {
			$manager = new PostTranslationManager( $this->cache, \PerfLocale\Plugin::get_instance()->get( 'settings' ) );
			$before  = $manager->detect_post_language( $post_id );
			$before  = $before ? ( get_object_vars( $before )['slug'] ?? '' ) : '';

			if ( $manager->set_post_language( $post_id, $language ) ) {
				// Only a language change: a slug, parent or date edit also moves the URL.
				if ( $before !== $language ) {
					$this->note_url_moved( $post_id );
				}
			} else {
				// The slug may have been decided for the refused language.
				require_once __DIR__ . '/../Translation/PostSlugCheck.php';
				PostSlugCheck::recheck( $post_id, null );

				// Shown once by maybe_show_language_save_error(); otherwise the editor silently shows the old language.
				$user_id = get_current_user_id();

				if ( $user_id > 0 ) {
					set_transient(
						'perflocale_lang_save_error_' . $user_id,
						sprintf(
							/* translators: 1: post ID, 2: language slug. */
							__( 'PerfLocale could not save the language selection ("%2$s") for post %1$d. The language may have been deleted, or a database error occurred - please try again.', 'perflocale' ),
							$post_id,
							$language
						),
						60
					);
				}
			}
		}

	}

	/**
	 * Remember a published post's URL before its metabox save, for the moved-URL notice.
	 *
	 * @param int|mixed $post_id Post about to be updated.
	 * @return void
	 */
	public function remember_url( $post_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reads a URL only; save_meta_box() verifies before any write.
		$form = isset( $_POST['perflocale_meta_nonce'], $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;

		if ( $form > 0 && is_numeric( $post_id ) && $form === (int) $post_id && 'publish' === get_post_status( $form ) ) {
			$this->url_before[ $form ] = (string) get_permalink( $form );
		}
	}

	/**
	 * Queue the one-shot notice naming the old and new URL when a language change moved a published post.
	 *
	 * @param int $post_id Saved post.
	 * @return void
	 */
	private function note_url_moved( int $post_id ): void {
		$before = $this->url_before[ $post_id ] ?? '';

		// The link memos still hold the language from before the change.
		\PerfLocale\Router\UrlConverter::reset_static_caches();

		$after   = 'publish' === get_post_status( $post_id ) ? (string) get_permalink( $post_id ) : '';
		$user_id = get_current_user_id();

		if ( '' !== $before && '' !== $after && $before !== $after && $user_id > 0 ) {
			set_transient( 'perflocale_lang_save_error_' . $user_id, [ $before, $after ], 60 );
		}
	}

	/**
	 * One-shot error notice when a post or term language save failed.
	 *
	 * TermMetaBox::save_term_language() writes the same per-user transient, so this covers term screens too.
	 *
	 * @return void
	 */
	public function maybe_show_language_save_error(): void {
		$user_id = get_current_user_id();
		if ( $user_id === 0 ) {
			return;
		}

		$key     = 'perflocale_lang_save_error_' . $user_id;
		$message = get_transient( $key );

		if ( ! $message ) {
			return;
		}

		delete_transient( $key );

		// An array is note_url_moved()'s old and new URL.
		if ( is_array( $message ) ) {
			$from = is_string( $message[0] ?? null ) ? $message[0] : '';
			$to   = is_string( $message[1] ?? null ) ? $message[1] : '';

			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				wp_kses(
					sprintf(
						/* translators: 1: old URL, 2: new URL. */
						__( 'The language change moved this post: its address is now %2$s (it was %1$s).', 'perflocale' ),
						'<code>' . esc_html( $from ) . '</code>',
						'<a href="' . esc_url( $to ) . '">' . esc_html( $to ) . '</a>'
					),
					[
						'a'    => [ 'href' => true ],
						'code' => [],
					]
				)
			);
			return;
		}

		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			esc_html( (string) $message )
		);
	}

	/**
	 * Add the skipped-translations count (ContentSync::skipped_siblings()) to the edit-screen save redirect.
	 *
	 * @param string|mixed $location Redirect URL.
	 * @param int|mixed    $post_id  Saved post.
	 * @return string|mixed
	 */
	public function add_sync_skipped_arg( mixed $location = '', mixed $post_id = 0 ): mixed {
		if ( ! is_string( $location ) || ! is_numeric( $post_id ) ) {
			return $location;
		}

		$count = \PerfLocale\Translation\ContentSync::skipped_siblings( (int) $post_id );

		$location = $count > 0 ? add_query_arg( self::SYNC_SKIPPED_ARG, $count, $location ) : $location;
		$kept     = self::kept_arg( \PerfLocale\Translation\ContentSync::kept_fields( (int) $post_id ) );

		return self::add_wc_notice_arg( [] === $kept ? $location : add_query_arg( self::SYNC_KEPT_ARG, $kept, $location ), (int) $post_id );
	}

	/**
	 * Add what the WooCommerce field sync did not copy, when it ran in this request.
	 *
	 * @param string $location Redirect URL.
	 * @param int    $post_id  Saved product, or 0 for any (Bulk Edit).
	 * @return string
	 */
	private static function add_wc_notice_arg( string $location, int $post_id ): string {
		$bits = class_exists( \PerfLocale\WooCommerce\InventoryFieldSync::class, false ) ? \PerfLocale\WooCommerce\InventoryFieldSync::save_notices( $post_id ) : 0;

		return $bits > 0 ? add_query_arg( self::WC_NOTICE_ARG, $bits, $location ) : $location;
	}

	/**
	 * The save notice's argument: reason => encoded names. One more than the notice shows (kept_sentences()), as an address has a limit.
	 *
	 * @param array<string, string> $kept ContentSync::kept_fields().
	 * @return array<string, string>
	 */
	private static function kept_arg( array $kept ): array {
		$out = [];

		foreach ( array_unique( $kept ) as $why ) {
			$out[ $why ] = implode( ',', array_map( static fn( int|string $field ): string => rawurlencode( (string) $field ), array_slice( array_keys( $kept, $why, true ), 0, 6 ) ) );
		}

		return $out;
	}

	/**
	 * Add the skipped-translations count (ContentSync::bulk_skipped()) to the Bulk Edit redirect.
	 *
	 * Core builds that redirect from the list's address, so an earlier count is removed first.
	 *
	 * @param string|mixed $location Redirect URL.
	 * @return string|mixed
	 */
	public function add_bulk_sync_skipped_arg( mixed $location = '' ): mixed {
		$count = \PerfLocale\Translation\ContentSync::bulk_skipped();

		if ( null === $count || ! is_string( $location ) ) {
			return $location;
		}

		$location = remove_query_arg( [ self::SYNC_SKIPPED_ARG, self::WC_NOTICE_ARG ], $location );

		if ( did_action( 'bulk_edit_posts' ) <= 0 ) {
			return $location;
		}

		return self::add_wc_notice_arg( $count > 0 ? add_query_arg( self::SYNC_SKIPPED_ARG, $count, $location ) : $location, 0 );
	}

	/**
	 * Core removes the notice argument from the address bar once shown.
	 *
	 * @param array<int, string>|mixed $args Removable query arguments.
	 * @return array<int, string>|mixed
	 */
	public function remove_sync_skipped_arg( mixed $args = [] ): mixed {
		if ( is_array( $args ) ) {
			$args[] = self::SYNC_SKIPPED_ARG;
			$args[] = self::WC_NOTICE_ARG;
			$args[] = self::SYNC_KEPT_ARG;
		}

		return $args;
	}

	/**
	 * Warnings that a save or Bulk Edit did not copy Sync Fields to translations the user may not edit, or prices.
	 *
	 * Display only: both come from that save's redirect.
	 *
	 * @return void
	 */
	public function maybe_show_sync_skipped(): void {
		if ( ! in_array( $GLOBALS['pagenow'] ?? '', [ 'post.php', 'edit.php' ], true ) ) {
			return;
		}

		$bits = isset( $_GET[ self::WC_NOTICE_ARG ] ) && is_string( $_GET[ self::WC_NOTICE_ARG ] ) ? absint( wp_unslash( $_GET[ self::WC_NOTICE_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: picks a fixed text.

		if ( 0 !== ( $bits & 1 ) ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'Some prices were not copied, because this product already has a different price in another language. Change the regular price too if every language should have the same price.', 'perflocale' )
			);
		}

		if ( 0 !== ( $bits & 2 ) ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'A change in this language was not copied to another language. Compare the languages and save the change again.', 'perflocale' )
			);
		}

		$count = isset( $_GET[ self::SYNC_SKIPPED_ARG ] ) && is_string( $_GET[ self::SYNC_SKIPPED_ARG ] ) ? absint( wp_unslash( $_GET[ self::SYNC_SKIPPED_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: a number shown back to the user who saved.

		if ( $count <= 0 ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of translations. */
					_n( 'Sync Fields were not copied to %d translation that you cannot edit.', 'Sync Fields were not copied to %d translations that you cannot edit.', $count, 'perflocale' ),
					$count
				)
			)
		);
	}

	/**
	 * Warning that a save did not copy Sync Fields (ContentSync::kept_fields()). The address only picks among the fields the
	 * post's own mark names now, a marked post's Sync Fields, and the site's languages.
	 */
	public function maybe_show_sync_kept(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Display only, compared with the post's own mark.
		$post_id = isset( $_GET['post'] ) && is_string( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$args    = isset( $_GET[ self::SYNC_KEPT_ARG ] ) && is_array( $_GET[ self::SYNC_KEPT_ARG ] ) ? wp_unslash( $_GET[ self::SYNC_KEPT_ARG ] ) : [];
		// phpcs:enable

		if ( 'post.php' !== ( $GLOBALS['pagenow'] ?? '' ) || $post_id <= 0 || [] === $args ) {
			return;
		}

		$mark  = get_post_meta( $post_id, \PerfLocale\Translation\SyncMeta::SYNC_STALE_META, true );
		$noted = is_array( $mark ) && is_array( $mark['pending'] ?? null ) ? array_filter( $mark['pending'], 'is_string' ) : [];
		$kept  = [];

		/** @var object{slug: string, name: string} $language */
		foreach ( \PerfLocale\Plugin::get_instance()->lang_repo()->get_active() as $language ) {
			$noted[] = 'lang:' . $language->slug;
		}

		// These reasons leave no note in the mark: any Sync Field counts, one a site's own filter adds too.
		$synced = is_array( $mark ) ? (array) \PerfLocale\Plugin::get_instance()->settings()->get( 'sync_fields', [] ) : [];

		if ( [] !== $synced ) {
			/** This filter is documented in src/Translation/ContentSync.php */
			$synced = array_filter( (array) apply_filters( 'perflocale/sync_fields', $synced, (string) get_post_type( $post_id ) ), 'is_string' );
		}

		foreach ( $args as $why => $fields ) {
			$names = in_array( $why, [ 'held', 'lack' ], true ) ? array_merge( $noted, $synced ) : $noted;
			$kept += array_fill_keys( array_intersect( is_string( $fields ) ? explode( ',', $fields ) : [], $names ), (string) $why );
		}

		foreach ( self::kept_sentences( $kept ) as $sentence ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $sentence ) );
		}
	}

	/**
	 * One sentence per reason for what a save did not copy; the edit screen and the block editor show them.
	 *
	 * @param array<string, string> $kept ContentSync::kept_fields().
	 * @return list<string>
	 */
	public static function kept_sentences( array $kept ): array {
		$labels = [
			'featured_image' => __( 'Featured Image', 'perflocale' ),
			'menu_order'     => __( 'Menu Order', 'perflocale' ),
			'post_author'    => __( 'Author', 'perflocale' ),
			'comment_status' => __( 'Comment Status', 'perflocale' ),
			'ping_status'    => __( 'Ping Status', 'perflocale' ),
		];
		$texts  = [
			/* translators: %s: field names, comma-separated. */
			'busy'    => __( '%s was not copied to the original, because the original was being saved. Change it on the original.', 'perflocale' ),
			/* translators: %s: field names, comma-separated. */
			'cut'     => __( '%s: WordPress removed code that your account may not save, so the other languages keep their own text.', 'perflocale' ),
			/* translators: %s: field names, comma-separated. */
			'other'   => __( '%s was kept on this translation only, because the original has another value. Change it on the original.', 'perflocale' ),
			/* translators: %s: field names, comma-separated. */
			'held'    => __( '%s was removed here only. The other languages hold a different value and keep it. To remove it everywhere, remove it on the original.', 'perflocale' ), // OWNER-STRING.
			/* translators: %s: field names, comma-separated. */
			'lack'    => __( '%s: the original has no value to give, so this translation keeps its own. Remove it here if it should go.', 'perflocale' ), // OWNER-STRING.
			/* translators: %s: language names, comma-separated. */
			'differs' => __( '%s kept its own value of a field you changed or removed here, because it differs. Change it there if it should go.', 'perflocale' ), // OWNER-STRING.
			/* translators: %s: language names, comma-separated. */
			'locked'  => __( '%s did not get your changes, because another save was running. Save this post again.', 'perflocale' ),
		];
		$out    = [];

		/** @var object{slug: string} $language */
		foreach ( [] !== array_intersect( [ 'locked', 'differs' ], $kept ) ? \PerfLocale\Plugin::get_instance()->lang_repo()->get_active() : [] as $language ) {
			$labels[ 'lang:' . $language->slug ] = LanguageLabel::get( $language );
		}

		foreach ( $texts as $why => $text ) {
			$names = array_map( static fn( $field ): string => $labels[ $field ] ?? (string) $field, array_keys( $kept, $why, true ) );

			if ( [] !== $names ) {
				$out[] = sprintf( $text, implode( ', ', array_slice( $names, 0, 5 ) ) . ( count( $names ) > 5 ? ', …' : '' ) );
			}
		}

		return $out;
	}

	/**
	 * Warn which steps of create_translation() failed to copy (`_perflocale_meta_copy_errors`).
	 *
	 * Read-only: a save that fills the items in (Bootstrap's save_post hook) or the Dismiss button clears it.
	 *
	 * @return void
	 */
	public function maybe_show_meta_copy_errors(): void {
		$screen = get_current_screen();
		if ( ! $screen || $screen->base !== 'post' ) {
			return;
		}

		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: Bootstrap's save_post callback clears the warning meta behind core's save nonce; the capability check below is defence in depth.
		if ( $post_id <= 0 ) {
			return;
		}

		// Defence in depth: post.php already refused a user who may not edit this post.
		if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
			return;
		}

		$errors = self::shown_copy_errors( $post_id );
		if ( [] === $errors ) {
			return;
		}

		// No state change on this GET: the notice stays until a save fills the items in, or its Dismiss button.
		$text = self::copy_errors_text( $errors, $post_id );

		// Escaped late. The button posts its hidden form through form="", so the form stays out of the paragraph.
		$form_id = 'perflocale-dismiss-copy-errors-' . $post_id;
		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><button type="submit" form="%2$s" class="button">%3$s</button></p>'
			. '<form id="%2$s" method="post" action="%4$s" hidden><input type="hidden" name="action" value="%5$s">'
			. '<input type="hidden" name="post" value="%6$d"><input type="hidden" name="_wpnonce" value="%7$s"></form></div>',
			esc_html( $text ),
			esc_attr( $form_id ),
			esc_html__( 'Dismiss this warning', 'perflocale' ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::DISMISS_COPY_ERRORS ),
			(int) $post_id,
			esc_attr( wp_create_nonce( self::DISMISS_COPY_ERRORS . '_' . $post_id ) )
		);
	}

	/**
	 * The block editor's copy warning for this post (it hides admin notices), null without one or edit rights.
	 *
	 * @param int $post_id The edited post.
	 * @return array{text: string, label: string, url: string, action: string, post: int, nonce: string}|null
	 */
	public static function copy_errors_editor( int $post_id ): ?array {
		if ( $post_id <= 0 || ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
			return null;
		}

		$errors = self::shown_copy_errors( $post_id );
		if ( [] === $errors ) {
			return null;
		}

		// The classic button's fields: its Dismiss posts to the same handler.
		return [
			'text'   => self::copy_errors_text( $errors, $post_id ),
			'label'  => __( 'Dismiss this warning', 'perflocale' ),
			'url'    => admin_url( 'admin-post.php' ),
			'action' => self::DISMISS_COPY_ERRORS,
			'post'   => $post_id,
			'nonce'  => wp_create_nonce( self::DISMISS_COPY_ERRORS . '_' . $post_id ),
		];
	}

	/**
	 * The copy warning's entries to show. A rewrite made of a post copies that post's entries with its meta: while it holds
	 * Duplicate Post's mark, "the mark was taken off" is not true of it.
	 *
	 * @param int $post_id The post.
	 * @return array<mixed>
	 */
	private static function shown_copy_errors( int $post_id ): array {
		$errors = get_post_meta( $post_id, '_perflocale_meta_copy_errors', true );
		$errors = is_array( $errors ) ? $errors : [];

		return '1' === get_post_meta( $post_id, '_dp_is_rewrite_republish_copy', true ) ? array_filter( $errors, static fn( mixed $err ): bool => ! self::is_rewrite_note( $err ) ) : $errors;
	}

	/**
	 * Whether an entry says that ForeignStateKeys::settle_rewrite() took a rewrite mark off; it is no failed copy.
	 *
	 * @param mixed $err One `_perflocale_meta_copy_errors` entry.
	 * @return bool
	 */
	private static function is_rewrite_note( mixed $err ): bool {
		return is_array( $err ) && 'rewrite_mark' === ( $err['step'] ?? '' );
	}

	/**
	 * The copy warning's text: the items that did not copy, and what to change for a refused value.
	 *
	 * @param array<mixed> $errors  The `_perflocale_meta_copy_errors` entries.
	 * @param int          $post_id The post.
	 * @return string Plain text.
	 */
	private static function copy_errors_text( array $errors, int $post_id ): string {
		$copy   = array_filter( $errors, static fn( mixed $err ): bool => ! self::is_rewrite_note( $err ) );
		$before = '';

		if ( count( $copy ) < count( $errors ) ) {
			$before = 'draft' === get_post_status( $post_id )
				? __( 'This post was marked as a Duplicate Post rewrite, but its original does not list it or no longer exists. It is now a normal draft.', 'perflocale' )
				: __( 'This post was marked as a Duplicate Post rewrite, but its original does not list it or no longer exists. It is now a normal post.', 'perflocale' );

			if ( [] === $copy ) {
				return $before;
			}

			$before .= ' ';
		}

		$errors = $copy;
		$text   = $before . sprintf(
			/* translators: %s is a comma-separated list of items (e.g. "custom fields (_price, gallery), featured image"). */
			__( 'PerfLocale created this translation, but the following items did not copy from the source post: %s. Please fill them in manually.', 'perflocale' ),
			\PerfLocale\Translation\CopyFailureWatch::items( $errors )
		);

		// A refused value fails the same way on every copy, and a hidden key cannot be filled in here: the button is the way out.
		if ( \PerfLocale\Translation\CopyFailureWatch::refused( $errors ) ) {
			$text .= ' ' . __( 'The database refused those custom fields (a value too large, or characters it cannot store). Fill them in with values it accepts, or dismiss this warning if this translation does not need them.', 'perflocale' );
		}

		if ( \PerfLocale\Translation\CopyFailureWatch::moves_items( $errors ) ) {
			$text .= ' ' . __( 'Exception: do not choose the original\'s items in the two-way Pods relationships. Pods would remove them from the original.', 'perflocale' );
		}

		return $text;
	}

	/**
	 * POST only (admin-post.php): drop one translation's copy warning (`_perflocale_meta_copy_errors`), then back to its editor.
	 *
	 * @return void
	 */
	public static function dismiss_copy_errors(): void {
		// The target first (it names the nonce action), then the capability, then POST only with the body nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Verified below, per post.
		$post_id = isset( $_REQUEST['post'] ) && is_scalar( $_REQUEST['post'] ) ? absint( wp_unslash( $_REQUEST['post'] ) ) : 0;
		$nonce   = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) && ! isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

		if ( $post_id <= 0 || ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// Nothing acts on a GET: back to the editor, which shows the warning and its button.
		if ( ! PostGate::is_post() ) {
			wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) ?? admin_url( 'edit.php' ), 303 );
			exit;
		}

		if ( ! wp_verify_nonce( $nonce, self::DISMISS_COPY_ERRORS . '_' . $post_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403, 'back_link' => true ] );
		}

		delete_post_meta( $post_id, '_perflocale_meta_copy_errors' );

		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) ?? admin_url( 'edit.php' ) );
		exit;
	}
}
