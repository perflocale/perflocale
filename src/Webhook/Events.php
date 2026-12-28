<?php
/**
 * Webhook event listeners and the stored webhook list.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Webhook;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires translation events to Dispatcher; loaded by a literal require on write-context requests with webhooks or on
 * multisite, so it stays small (outside the classmap).
 *
 * @internal
 */
final class Events {

	/**
	 * Option holding the registered webhooks.
	 */
	public const OPTION_KEY = 'perflocale_webhooks';

	/**
	 * Blogs whose autoloaded list this request already tried to move out (one attempt each, so a lost race costs no more).
	 *
	 * @var array<int, true>
	 */
	private static array $move_out_tried = [];

	/**
	 * Add the event listeners when webhooks may fire on this request.
	 *
	 * @param \PerfLocale\Database\OptionRead|null $row The row as the caller just read it past the caches, or null.
	 * @return void
	 */
	public static function register( ?\PerfLocale\Database\OptionRead $row = null ): void {
		// No webhooks, no listeners. Single site only: on multisite this blog's option says nothing about blogs
		// the request may switch into, so Dispatcher::fire() decides per blog.
		if ( ! is_multisite() ) {
			$webhooks = self::stored( $row );

			// Unread: listened to, so an event waits for the list (Dispatcher::fire()) instead of being lost.
			if ( [] === $webhooks ) {
				return;
			}

			// Secrets stay out of alloptions; a writer that keeps the autoload (WP-CLI, a row restore) leaves them in.
			if ( null !== $webhooks && isset( wp_load_alloptions()[ self::OPTION_KEY ] ) ) {
				\PerfLocale\Activator::seed_webhooks_row();
			}
		} else {
			self::move_autoloaded_list_out();
		}

		add_action( 'perflocale/translation/created', [ self::class, 'translation_created' ], 10, 3 );
		add_action( 'perflocale/translation/linked', [ self::class, 'translation_linked' ], 10, 3 );
		add_action( 'perflocale/translation/status_changed', [ self::class, 'status_changed' ], 10, 3 );
		add_action( 'perflocale/content/changed', [ self::class, 'content_changed' ], 10, 3 );
		add_action( 'perflocale/strings/changed', [ self::class, 'strings_changed' ], 10, 0 );
	}

	/**
	 * Single site, a list outside alloptions that get_option() answered empty: webhooks, an empty or absent row, or a
	 * failed read core cached as absent. The row past the caches decides.
	 *
	 * @return void
	 */
	public static function register_unlisted(): void {
		$row = is_array( get_option( self::OPTION_KEY, false ) ) ? null : \PerfLocale\Database\OptionRead::of( self::OPTION_KEY );

		// Empty, absent or blank: an empty list outside alloptions is a query per request, so autoload it.
		if ( null === $row || $row->absent() || '' === $row->bytes ) {
			\PerfLocale\Activator::seed_webhooks_row( $row );

			return;
		}

		self::register( $row );
	}

	/**
	 * `perflocale/translation/created` listener.
	 *
	 * @param int    $object_id   Object ID.
	 * @param string $type        Object type.
	 * @param string $target_slug Language slug.
	 * @return void
	 */
	public static function translation_created( int $object_id, string $type, string $target_slug ): void {
		// Our files were replaced in this request: load nothing from them.
		if ( defined( 'PERFLOCALE_FILES_REPLACED' ) ) {
			return;
		}

		require_once __DIR__ . '/Dispatcher.php';
		Dispatcher::fire(
			'translation.created',
			[
				'object_id'     => $object_id,
				'object_type'   => $type,
				'language_slug' => $target_slug,
			]
		);
	}

	/**
	 * `perflocale/translation/linked` listener.
	 *
	 * @param int $group_id    Group ID.
	 * @param int $object_id   Object ID.
	 * @param int $language_id Language ID.
	 * @return void
	 */
	public static function translation_linked( int $group_id, int $object_id, int $language_id ): void {
		// Our files were replaced in this request: load nothing from them.
		if ( defined( 'PERFLOCALE_FILES_REPLACED' ) ) {
			return;
		}

		require_once __DIR__ . '/Dispatcher.php';
		Dispatcher::linked( $group_id, $object_id, $language_id );
	}

	/**
	 * `perflocale/strings/changed` listener.
	 *
	 * @return void
	 */
	public static function strings_changed(): void {
		// Our files were replaced in this request: load nothing from them.
		if ( defined( 'PERFLOCALE_FILES_REPLACED' ) ) {
			return;
		}

		require_once __DIR__ . '/Dispatcher.php';
		Dispatcher::strings_changed();
	}

	/**
	 * `perflocale/translation/status_changed` listener.
	 *
	 * @param int    $object_id   Object ID.
	 * @param string $status      New status.
	 * @param int    $language_id Language ID.
	 * @return void
	 */
	public static function status_changed( int $object_id, string $status, int $language_id ): void {
		// Our files were replaced in this request: load nothing from them.
		if ( defined( 'PERFLOCALE_FILES_REPLACED' ) ) {
			return;
		}

		require_once __DIR__ . '/Dispatcher.php';
		Dispatcher::fire(
			'translation.updated',
			[
				'object_id'   => $object_id,
				'status'      => $status,
				'language_id' => $language_id,
			]
		);
	}

	/**
	 * `perflocale/content/changed` listener.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $type      Object type.
	 * @param int    $group_id  Group ID.
	 * @return void
	 */
	public static function content_changed( int $object_id, string $type, int $group_id ): void {
		// Our files were replaced in this request: load nothing from them.
		if ( defined( 'PERFLOCALE_FILES_REPLACED' ) ) {
			return;
		}

		require_once __DIR__ . '/Dispatcher.php';
		Dispatcher::fire(
			'content.changed',
			[
				'object_id'   => $object_id,
				'object_type' => $type,
				'group_id'    => $group_id,
			]
		);
	}

	/**
	 * The current blog's webhooks; null when the list could not be read or is damaged.
	 *
	 * $row null: get_option() first, so filters and caches apply (listing and listener wiring only); every send
	 * decision passes a row. Core's get_option() answers a failed read, and a cached absence, with the default.
	 *
	 * @param \PerfLocale\Database\OptionRead|null $row The row as the caller just read it past the caches, or null.
	 * @return array<mixed>|null
	 */
	public static function stored( ?\PerfLocale\Database\OptionRead $row = null ): ?array {
		$webhooks = null === $row ? get_option( self::OPTION_KEY, false ) : false;

		// A switched blog's list is moved out of alloptions when its event fires (get_option() loaded them).
		if ( is_multisite() ) {
			self::move_autoloaded_list_out();
		}

		if ( is_array( $webhooks ) ) {
			return $webhooks;
		}

		$row ??= \PerfLocale\Database\OptionRead::of( self::OPTION_KEY );

		if ( $row->failed ) {
			return null;
		}

		if ( null === $row->bytes || '' === $row->bytes ) {
			return [];
		}

		$list = maybe_unserialize( $row->bytes );

		if ( ! is_array( $list ) ) {
			return null;
		}

		// A row the cache listed as absent: this request's later reads find it.
		\PerfLocale\Database\NotOptions::unlist( [ self::OPTION_KEY ] );
		wp_cache_delete( self::OPTION_KEY, 'options' );

		return $list;
	}

	/**
	 * Multisite: move the current blog's list out of autoload when its alloptions (already in memory) hold one.
	 * Per blog: seed_webhooks_row() writes $wpdb->options and drops cache keys, both repointed by switch_to_blog().
	 *
	 * @return void
	 */
	private static function move_autoloaded_list_out(): void {
		$blog = get_current_blog_id();
		$raw  = wp_load_alloptions()[ self::OPTION_KEY ] ?? null;

		if ( ! is_string( $raw ) || isset( self::$move_out_tried[ $blog ] ) ) {
			return;
		}

		$list = maybe_unserialize( $raw );

		if ( is_array( $list ) && [] !== $list ) {
			self::$move_out_tried[ $blog ] = true;
			\PerfLocale\Activator::seed_webhooks_row();
		}
	}
}
