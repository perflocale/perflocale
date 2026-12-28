<?php
/**
 * Early exits for post-save and status-change hooks, so a save of a post type PerfLocale ignores loads no write half.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Same outcomes as the write halves' own first checks, answered before their file is loaded. Loaded on the first
 * post save or status change, never on a page view.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class SaveHookGuards {

	/**
	 * Hook the three content services on a request's first content write (Bootstrap::boot_write_services_on_first_write()).
	 *
	 * @param Plugin $plugin Service container.
	 * @return void
	 */
	public static function boot_content_services( Plugin $plugin ): void {
		foreach ( [ 'content_sync', 'content_change_detector', 'term_assignment_filter' ] as $id ) {
			if ( ! $plugin->has( $id ) ) {
				continue;
			}

			$service = $plugin->get( $id );

			if ( method_exists( $service, 'register_hooks' ) ) {
				$service->register_hooks();
			}
		}
	}

	/**
	 * On transition_post_status: the status selection caches do not hold a type that is not translated.
	 *
	 * @param string        $new_status New post status.
	 * @param string        $old_status Previous post status.
	 * @param \WP_Post|null $post       The post.
	 * @return void
	 */
	public static function status_transition( $new_status, $old_status, $post = null ): void {
		if ( ! self::not_translatable( $post ) ) {
			\PerfLocale\Database\Repository\TranslationGroupWrites::on_post_status_transition( $new_status, $old_status, $post );
		}
	}

	/**
	 * On save_post:5: only a translatable type is assigned a language.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public static function auto_assign_default_language( int $post_id, ?\WP_Post $post = null ): void {
		$post ??= ContentSync::read_post( $post_id ) ?: null;

		if ( ! self::not_translatable( $post ) ) {
			\PerfLocale\BootstrapWrites::auto_assign_default_language( $post_id, $post );
		}
	}

	/**
	 * On save_post:20: a copy warning or stub title is only ever on a post carrying one of the two keys.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public static function clear_meta_copy_errors( int $post_id, ?\WP_Post $post = null ): void {
		if ( ! $post instanceof \WP_Post || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || self::is_internal( $post ) ) {
			return;
		}

		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$meta = get_post_meta( $post_id );

		// An unknown read is not "no keys": a non-array answer, or [] with a database error, goes to the old handler.
		if ( ! is_array( $meta ) || ( [] === $meta && '' !== $wpdb->last_error ) || isset( $meta['_perflocale_meta_copy_errors'] ) || isset( $meta['_perflocale_stub_title'] ) ) {
			\PerfLocale\BootstrapWrites::clear_meta_copy_errors( $post_id, $post );
		}
	}

	/**
	 * Whether no page, editor or translation shows a post of this type (order placeholders, refunds, logs, customizer drafts), so
	 * its saves change no answer PerfLocale keeps. Anything unknown stays false; before wp_loaded a type may not be registered yet.
	 *
	 * @param mixed $post Post, or the data of one.
	 * @return bool
	 */
	public static function is_internal( mixed $post ): bool {
		$type = $post instanceof \WP_Post ? $post->post_type : ( is_array( $post ) ? ( $post['post_type'] ?? '' ) : '' );

		if ( ! is_string( $type ) || '' === $type || ! did_action( 'wp_loaded' ) ) {
			return false;
		}

		$object = get_post_type_object( $type );

		return ( null === $object || ( ! $object->show_in_rest && ! is_post_type_viewable( $object ) ) ) && self::type_not_translatable( $type );
	}

	/**
	 * Whether the post is known to be of a type PerfLocale does not translate; anything unknown stays false.
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	private static function not_translatable( mixed $post ): bool {
		return $post instanceof \WP_Post && self::type_not_translatable( $post->post_type );
	}

	/**
	 * Whether PerfLocale is known not to translate a post type.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	private static function type_not_translatable( string $type ): bool {
		try {
			$plugin = Plugin::get_instance();

			if ( ! $plugin->has( 'settings' ) ) {
				return false;
			}

			/**
			 * The settings service.
			 *
			 * @var \PerfLocale\Settings $settings
			 */
			$settings = $plugin->get( 'settings' );

			return ! in_array( $type, $settings->get_translatable_post_types(), true );
		} catch ( \Throwable $e ) {
			unset( $e );

			return false;
		}
	}
}
