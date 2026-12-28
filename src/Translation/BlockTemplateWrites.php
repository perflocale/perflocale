<?php
/**
 * Block templates: creating and shaping their translations (writes only).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Enum\TranslationStatus;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The save and create paths of BlockTemplateSupport, which forwards here after its cheap template-type checks.
 *
 * @internal
 */
final class BlockTemplateWrites {

	/**
	 * Language slug a translation belongs to, or '' when unknown.
	 *
	 * @param int $post_id Translation post ID.
	 * @return string
	 */
	private static function language_of( int $post_id ): string {
		try {
			$plugin = \PerfLocale\Plugin::get_instance();

			if ( ! $plugin->has( 'group_repo' ) || ! $plugin->has( 'lang_repo' ) ) {
				return '';
			}

			global $wpdb;

			$links = $wpdb->prefix . 'perflocale_translation_links';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$lang_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT language_id FROM %i WHERE object_id = %d AND type = 'post' LIMIT 1", $links, $post_id )
			);

			if ( $lang_id <= 0 ) {
				return '';
			}

			$lang = $plugin->get( 'lang_repo' )->find( $lang_id );

			return is_object( $lang ) && ! empty( $lang->slug ) ? (string) $lang->slug : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Give every active language a copy of this template as soon as it is saved.
	 *
	 * Templates auto-create, unlike posts: each copy is a draft (core ignores a draft
	 * template) seeded with the source's blocks. Only the source fans out, or the
	 * group would grow a second original.
	 *
	 * @param int           $post_id Post being saved.
	 * @param \WP_Post|null $post    The post, as WordPress passes it.
	 * @return void
	 */
	public static function ensure_translations_exist( int $post_id, $post = null ): void {
		static $running = false;

		if ( $running || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! BlockTemplateSupport::is_template_type( $post->post_type ) ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// An auto-draft is the Site Editor's scratch state and a trashed template is
		// on its way out; neither should seed anything.
		if ( in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) ) {
			return;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'settings' ) || ! $plugin->has( 'cache' ) || ! $plugin->has( 'lang_repo' ) ) {
			return;
		}

		$settings = $plugin->get( 'settings' );

		// Full Site Editing is opt-in; this type is translatable only while it is on.
		if ( ! in_array( $post->post_type, $settings->get_translatable_post_types(), true ) ) {
			return;
		}

		/**
		 * Filter whether saving a block template fans out copies to every language.
		 *
		 * Return false to keep template translations entirely manual.
		 *
		 * @hook  perflocale/fse/auto_create_translations
		 * @since 1.0.5
		 *
		 * @param bool     $enabled Whether to create the missing translations.
		 * @param \WP_Post $post    The template being saved.
		 * @return bool
		 */
		if ( ! apply_filters( 'perflocale/fse/auto_create_translations', true, $post ) ) {
			return;
		}

		// No `wp_theme` term yet: core cannot see the row, and the create path's
		// active-theme fallback would file every copy under that theme for good.
		// See docs-ai/11-code-rationale.md, "BlockTemplateWrites: theme term on fan-out".
		$themes = get_the_terms( $post_id, 'wp_theme' );

		if ( ! is_array( $themes ) ) {
			return;
		}

		$theme     = reset( $themes );
		$lang_repo = $plugin->get( 'lang_repo' );
		$default   = $lang_repo->get_default();

		if ( ! is_object( $default ) || empty( $default->slug ) ) {
			return;
		}

		$manager   = new PostTranslationManager( $plugin->get( 'cache' ), $settings );
		$post_lang = $manager->detect_post_language( $post_id );

		// No language yet (auto_assign_default_language could not place it), or this
		// is itself a translation. Either way, not the post that fans out.
		if ( ! is_object( $post_lang ) || empty( $post_lang->slug ) || $post_lang->slug !== $default->slug ) {
			return;
		}

		// The host refuses this user the template: no copy and no relink, as by hand.
		if ( \PerfLocale\Util\ObjectPermission::saver( $post_id ) < 0 ) {
			return;
		}

		$existing = $manager->get_translations( $post_id );
		$running  = true;

		try {
			foreach ( $lang_repo->get_active() as $lang ) {
				$slug = (string) ( $lang->slug ?? '' );

				if ( $slug === '' || $slug === $default->slug ) {
					continue;
				}

				// A link row can outlive the post it names, so confirm the target is
				// really there before deciding this language is covered.
				if ( isset( $existing[ $slug ] ) && get_post( (int) $existing[ $slug ] ) instanceof WP_Post ) {
					continue;
				}

				if ( $theme instanceof \WP_Term && self::relink_orphan( $post, $theme, $slug, (int) $lang->id, (int) $default->id ) > 0 ) {
					continue;
				}

				$manager->create_translation( $post_id, $slug, true );
			}
		} catch ( \Throwable $e ) {
			// One language failing must not break the save the operator asked for. Silent:
			// this runs on every template save, including anonymous front-end ones.
			unset( $e );
		} finally {
			$running = false;
		}
	}

	/**
	 * This template's translation in one language as a save would give it: the existing one, else the orphan "Reset
	 * to theme default" left, else a new copy; only that language, under ensure_translations_exist()'s conditions.
	 * Content ReSync's fill asks first with $create false, so it spends nothing on a language that needs no copy.
	 *
	 * @param WP_Post   $post      The source template.
	 * @param string    $lang_slug Target language slug.
	 * @param bool|null $created   Set to true when a new copy was inserted.
	 * @param bool      $create    Whether a missing copy is created.
	 * @param bool      $link      Whether an orphan is relinked; false (an estimate) only finds it.
	 * @return int The translation's id; 0 when the conditions refuse one or the create failed; -1 when a copy would be created but $create is false.
	 */
	public static function ensure_translation( WP_Post $post, string $lang_slug, ?bool &$created = null, bool $create = true, bool $link = true ): int {
		$created = false;

		if ( ! BlockTemplateSupport::is_template_type( $post->post_type ) || wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return 0;
		}

		if ( in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) ) {
			return 0;
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->settings();
		$langs    = $plugin->lang_repo();

		if ( ! in_array( $post->post_type, $settings->get_translatable_post_types(), true ) ) {
			return 0;
		}

		/** This filter is documented in src/Translation/BlockTemplateWrites.php */
		if ( ! apply_filters( 'perflocale/fse/auto_create_translations', true, $post ) ) {
			return 0;
		}

		$themes  = get_the_terms( $post->ID, 'wp_theme' );
		$theme   = is_array( $themes ) ? reset( $themes ) : null;
		$default = $langs->get_default();
		$lang    = $langs->find_by_slug( $lang_slug );
		$def     = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $default, 'slug' ) );
		$slug    = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $lang, 'slug' ) );

		if ( ! $theme instanceof \WP_Term || '' === $def || '' === $slug || $slug === $def ) {
			return 0;
		}

		$manager   = new PostTranslationManager( $plugin->cache(), $settings );
		$post_lang = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $manager->detect_post_language( $post->ID ), 'slug' ) );

		if ( $post_lang !== $def ) {
			return 0;
		}

		$found = \PerfLocale\Util\Scalar::int( $manager->get_translations( $post->ID )[ $slug ] ?? 0 );

		if ( $found > 0 && get_post( $found ) instanceof WP_Post ) {
			return $found;
		}

		$orphan = self::relink_orphan( $post, $theme, $slug, \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $lang, 'id' ) ), \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $default, 'id' ) ), $link );

		if ( $orphan > 0 ) {
			return $orphan;
		}

		if ( ! $create ) {
			return -1;
		}

		$inserted = false;
		$id       = $manager->create_translation( $post->ID, $slug, true, \PerfLocale\Enum\SourceType::Manual, $inserted );
		$created  = $inserted;

		return is_int( $id ) ? $id : 0;
	}

	/**
	 * Relink this language's orphaned translation into the source's group instead of seeding a copy ("Reset to theme
	 * default" deletes the source and leaves its translations). Match rules: docs-ai/11-code-rationale.md,
	 * "BlockTemplateWrites: orphan relink".
	 *
	 * @param WP_Post  $source     The template being saved (default language).
	 * @param \WP_Term $theme      The source's wp_theme term.
	 * @param string   $lang_slug  Target language slug.
	 * @param int      $lang_id    Target language ID.
	 * @param int      $default_id Default language ID.
	 * @param bool     $link       Whether it is relinked.
	 * @return int The orphan's id when one was found (the caller then seeds no copy), else 0.
	 */
	private static function relink_orphan( WP_Post $source, \WP_Term $theme, string $lang_slug, int $lang_id, int $default_id, bool $link = true ): int {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( $source->post_name === '' || ! $plugin->has( 'group_repo' ) ) {
			return 0;
		}

		global $wpdb;

		$links = $wpdb->prefix . 'perflocale_translation_links';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphan_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM %i p
				 INNER JOIN %i tr ON tr.object_id = p.ID AND tr.term_taxonomy_id = %d
				 INNER JOIN %i l ON l.object_id = p.ID AND l.type = 'post' AND l.language_id = %d
				 WHERE p.post_type = %s
				   AND p.post_name = %s
				   AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
				   AND NOT EXISTS ( SELECT 1 FROM %i d WHERE d.group_id = l.group_id AND d.language_id = %d )
				 ORDER BY ( p.post_status = 'publish' ) DESC, p.ID DESC
				 LIMIT 1",
				$wpdb->posts,
				$wpdb->term_relationships,
				(int) $theme->term_taxonomy_id,
				$links,
				$lang_id,
				$source->post_type,
				BlockTemplateSupport::translation_slug( $source->post_name, $lang_slug ),
				$links,
				$default_id
			)
		);

		if ( $orphan_id <= 0 || ! $link ) {
			return max( 0, $orphan_id );
		}

		$groups = $plugin->get( 'group_repo' );

		// A found orphan is never shadowed by a seeded copy, which would take its
		// slug. When the move cannot happen the language stays missing, and the
		// next save of the template tries again.
		if ( $groups instanceof TranslationGroupRepository ) {
			$group = $groups->find_for_object( $source->ID, ObjectType::Post );

			if ( $group !== null ) {
				$groups->link_object( (int) $group->id, $orphan_id, $lang_id, TranslationStatus::NeedsUpdate->value );
			}
		}

		return $orphan_id;
	}

	/**
	 * Give the new translation a distinct slug and a self-describing title.
	 *
	 * @param array<string, mixed> $data        Post data about to be inserted.
	 * @param int                  $source_id   Source post ID.
	 * @param string               $target_slug Target language slug.
	 * @return array<string, mixed>
	 */
	public static function shape_post_data( array $data, int $source_id, string $target_slug ): array {
		if ( ! BlockTemplateSupport::is_template_type( (string) ( $data['post_type'] ?? '' ) ) ) {
			return $data;
		}

		$source_name = (string) ( $data['post_name'] ?? '' );

		if ( $source_name === '' ) {
			$source = get_post( $source_id );
			$source_name = $source instanceof WP_Post ? $source->post_name : '';
		}

		if ( $source_name === '' ) {
			// No slug to derive from: a translation with no slug is never found by
			// core's query, the safe direction.
			return $data;
		}

		$data['post_name'] = BlockTemplateSupport::translation_slug( $source_name, $target_slug );

		// Two rows called "Header" look alike in the Site Editor and the Translations
		// list, so the title names the language.
		$title = (string) ( $data['post_title'] ?? '' );

		if ( $title !== '' ) {
			$data['post_title'] = sprintf(
				/* translators: 1: source template title, 2: language slug. */
				_x( '%1$s (%2$s)', 'translated block template title', 'perflocale' ),
				$title,
				$target_slug
			);
		}

		return $data;
	}

	/**
	 * Give the new translation the terms core's own lookup requires.
	 *
	 * Set here rather than through `tax_input` on the insert:
	 * `wp_insert_post()` capability-gates `tax_input`, which is wrong in CLI,
	 * cron and machine-translation contexts where there is no user.
	 *
	 * @param int    $new_post_id New translation post ID.
	 * @param string $object_type 'post' or 'term'.
	 * @param string $target_slug Target language slug.
	 * @param int    $source_id   Source post ID.
	 * @return void
	 */
	public static function attach_terms( int $new_post_id, string $object_type, string $target_slug, int $source_id ): void {
		unset( $target_slug );

		if ( $object_type !== 'post' ) {
			return;
		}

		$new_post = get_post( $new_post_id );

		if ( ! $new_post instanceof WP_Post || ! BlockTemplateSupport::is_template_type( $new_post->post_type ) ) {
			return;
		}

		// Core's query needs this term. Mirror the source's theme, not the active one
		// (core stores one `get_stylesheet()` term per template, so no `get_template()`
		// fallback); the active theme only for a source with none, which core rejects.
		$source_theme = get_the_terms( $source_id, 'wp_theme' );
		$theme_name   = get_stylesheet();

		if ( is_array( $source_theme ) && isset( $source_theme[0]->name ) && (string) $source_theme[0]->name !== '' ) {
			$theme_name = (string) $source_theme[0]->name;
		}

		wp_set_object_terms( $new_post_id, $theme_name, 'wp_theme', false );

		// Re-assert the slug: with `default_translation_status = 'pending'` core blanks
		// `post_name` on an insert with no user (CLI, cron, MT queue), and publishing
		// then derives one from the "X (de)" title that never matches.
		$source = get_post( $source_id );

		if ( $source instanceof WP_Post && $source->post_name !== '' ) {
			$lang_slug = self::language_of( $new_post_id );

			if ( $lang_slug !== '' ) {
				$expected = BlockTemplateSupport::translation_slug( $source->post_name, $lang_slug );

				if ( $new_post->post_name !== $expected ) {
					$sent = [
						'ID'        => $new_post_id,
						'post_name' => $expected,
					];

					// Core blanks the slug again on this update too (no publish_post): put it back for this save only.
					$blog  = get_current_blog_id();
					$named = null;
					$named = static function ( $data, $postarr = [] ) use ( $new_post_id, $expected, $blog, &$named ) {
						if ( is_array( $data ) && is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) && (int) $postarr['ID'] === $new_post_id && get_current_blog_id() === $blog ) {
							remove_filter( 'wp_insert_post_data', $named, 10 );

							if ( '' === ( $data['post_name'] ?? '' ) ) {
								$data['post_name'] = $expected;
							}
						}

						return $data;
					};

					add_filter( 'wp_insert_post_data', $named, 10, 2 );

					// The text columns keep the bytes the insert stored: a slug repair decides no trust again.
					require_once __DIR__ . '/UnwrittenPin.php';
					$unkeep = UnwrittenPin::keep( $new_post_id, $sent );

					try {
						wp_update_post( $sent );
					} finally {
						$unkeep();
						remove_filter( 'wp_insert_post_data', $named, 10 );
					}
				}
			}
		}

		// The area term drives which slot the Site Editor offers the part in
		// (header/footer/uncategorized). Mirror the source so a translation is
		// never orphaned into the wrong area.
		if ( $new_post->post_type === 'wp_template_part' ) {
			$areas = wp_get_object_terms( $source_id, 'wp_template_part_area', [ 'fields' => 'slugs' ] );

			if ( ! is_wp_error( $areas ) && $areas !== [] ) {
				wp_set_object_terms( $new_post_id, $areas, 'wp_template_part_area', false );
			}
		}
	}
}
