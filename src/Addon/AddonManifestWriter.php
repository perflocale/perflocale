<?php
/**
 * Addon manifest writer.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Addon;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes and reads the per-addon uninstall manifest, one non-autoloaded option per addon.
 *
 * The manifest drives the purge even after the addon's files are gone; it is rewritten only when its checksum changes.
 */
final class AddonManifestWriter {

	/** Option-name prefix. */
	public const OPTION_PREFIX = 'perflocale_addon_manifest_';

	/** Result of refresh_result(): the row now holds the new manifest. */
	public const WRITTEN = 'written';

	/** Result of refresh_result(): the stored manifest already matches. */
	public const UNCHANGED = 'unchanged';

	/** Result of refresh_result(): nothing to store, or the caller's gate refused the write. */
	public const SKIPPED = 'skipped';

	/** Result of refresh_result(): another request holds the upgrade lock; the next refresh writes. */
	public const BUSY = 'busy';

	/** Result of refresh_result(): the row could not be read, or does not read back as written. */
	public const FAILED = 'failed';

	/**
	 * Rewrite an addon's manifest when its live targets changed.
	 *
	 * @param AddonInterface          $addon     The addon.
	 * @param (\Closure(): bool)|null $may_write Asked only before a write; false skips it.
	 * @return bool True if the write read back, false otherwise (refresh_result() tells why).
	 */
	public static function refresh( AddonInterface $addon, ?\Closure $may_write = null ): bool {
		return self::WRITTEN === self::refresh_result( $addon, $may_write );
	}

	/**
	 * Rewrite an addon's manifest when its live targets changed, under the upgrade lock an add-on purge holds.
	 *
	 * HasUninstallTargets stores the targets, HasCustomUninstall the flag; an addon with neither gets no manifest.
	 *
	 * @param AddonInterface          $addon     The addon.
	 * @param (\Closure(): bool)|null $may_write Asked only before a write; false skips it.
	 * @param bool                    $held      The caller holds UpgradeRunner::LOCK.
	 * @return string One of WRITTEN, UNCHANGED, SKIPPED, BUSY, FAILED.
	 */
	public static function refresh_result( AddonInterface $addon, ?\Closure $may_write = null, bool $held = false ): string {
		$addon_id = $addon->get_id();

		if ( ! AddonSchemaManager::validate_addon_id( $addon_id ) ) {
			return self::SKIPPED;
		}

		$has_targets = $addon instanceof HasUninstallTargets;
		$has_custom  = $addon instanceof HasCustomUninstall;

		// Nothing to store if the addon opts into neither capability.
		if ( ! $has_targets && ! $has_custom ) {
			return self::SKIPPED;
		}

		$raw_targets = $has_targets ? $addon->get_uninstall_targets() : [];
		$normalized  = self::normalize( $raw_targets );

		// WP_DEBUG nudge for entries without the per-addon sub-namespace, which is a convention, not enforced.
		self::warn_unscoped_soft_prefixes( $addon_id, $normalized );

		$manifest = [
			'id'                      => $addon_id,
			'tables'                  => $normalized['tables'],
			'options'                 => $normalized['options'],
			'site_options'            => $normalized['site_options'],
			'transient_prefixes'      => $normalized['transient_prefixes'],
			'meta'                    => $normalized['meta'],
			'capabilities'            => $normalized['capabilities'],
			'cron_hooks'              => $normalized['cron_hooks'],
			'had_custom_uninstall'    => $has_custom,
			'last_seen_version'       => $addon instanceof HasSchema
				? (int) $addon->get_schema_version()
				: 0,
			'plugin_version_at_write' => defined( 'PERFLOCALE_VERSION' ) ? (string) PERFLOCALE_VERSION : '',
			'updated_at'              => gmdate( 'c' ),
		];

		// Checksum excludes updated_at so identical shape doesn't cause writes.
		$checksum_input = $manifest;
		unset( $checksum_input['updated_at'] );
		$manifest['checksum'] = sha1( (string) wp_json_encode( $checksum_input ) );

		// Lock-free fast path: an unchanged manifest costs no query more.
		$existing = self::read( $addon_id );
		if ( null !== $existing && ( $existing['checksum'] ?? '' ) === $manifest['checksum'] ) {
			return self::UNCHANGED;
		}

		if ( null !== $may_write && ! $may_write() ) {
			return self::SKIPPED;
		}

		// A missing lock class or a held lock is busy, never "unchanged": the caller must not act on the old claims.
		if ( ! $held && ( ! class_exists( \PerfLocale\Concurrency\Lock::class ) || ! \PerfLocale\Concurrency\Lock::acquire( \PerfLocale\Database\UpgradeRunner::LOCK, 30 ) ) ) {
			return self::BUSY;
		}

		try {
			$result = self::write_locked( $addon_id, $manifest );
		} finally {
			if ( ! $held ) {
				\PerfLocale\Concurrency\Lock::release( \PerfLocale\Database\UpgradeRunner::LOCK );
			}
		}

		if ( self::WRITTEN === $result ) {
			/** @hook perflocale/addon/manifest_written Fires after a manifest refresh that read back. */
			do_action( 'perflocale/addon/manifest_written', $addon_id, $manifest );
		}

		return $result;
	}

	/**
	 * Under the lock: the row re-read past every cache, written, and read back.
	 *
	 * @param string               $addon_id Addon identifier.
	 * @param array<string, mixed> $manifest The new manifest, with its checksum.
	 * @return string WRITTEN, UNCHANGED or FAILED.
	 */
	private static function write_locked( string $addon_id, array $manifest ): string {
		$name   = self::option_name( $addon_id );
		$stored = self::stored_checksum( $name );

		if ( null === $stored ) {
			return self::FAILED;
		}

		if ( $stored === $manifest['checksum'] ) {
			return self::UNCHANGED;
		}

		update_option( $name, $manifest, false );

		return self::stored_checksum( $name ) === $manifest['checksum'] ? self::WRITTEN : self::FAILED;
	}

	/**
	 * The stored row's checksum ('' when absent or without one), or null when the read failed.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function stored_checksum( string $name ): ?string {
		$row = \PerfLocale\Database\OptionRead::of( $name );

		if ( $row->failed ) {
			return null;
		}

		$value = null !== $row->bytes ? maybe_unserialize( $row->bytes ) : null;

		return is_array( $value ) && is_string( $value['checksum'] ?? null ) ? $value['checksum'] : '';
	}

	/**
	 * Read an addon's manifest, or null if none.
	 *
	 * @param string $addon_id Addon identifier.
	 * @return array<string, mixed>|null
	 */
	public static function read( string $addon_id ): ?array {
		$raw = get_option( self::option_name( $addon_id ), null );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		return $raw;
	}

	/**
	 * Delete an addon's manifest.
	 *
	 * @param string $addon_id Addon identifier.
	 * @return bool
	 */
	public static function forget( string $addon_id ): bool {
		return delete_option( self::option_name( $addon_id ) );
	}

	/**
	 * Ids of every addon with a manifest on this site (a prefix LIKE on the option_name index).
	 *
	 * @return array<int, string>
	 */
	public static function list_ids(): array {
		global $wpdb;
		$prefix = self::OPTION_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		if ( ! is_array( $names ) ) {
			return [];
		}
		$ids = [];
		foreach ( $names as $name ) {
			$id = substr( (string) $name, strlen( $prefix ) );
			if ( '' !== $id && AddonSchemaManager::validate_addon_id( $id ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Option name for an addon's manifest.
	 *
	 * @param string $addon_id Addon identifier.
	 * @return string
	 */
	public static function option_name( string $addon_id ): string {
		return self::OPTION_PREFIX . $addon_id;
	}

	/**
	 * Whether $name is in the add-on's namespace `perflocale_<id>_` (`-` as `_`; case and leading underscores aside); an
	 * exact name may be `perflocale_<id>`, a prefix never (`perflocale_zzb%` reaches `perflocale_zzbackup_*`).
	 *
	 * @param string $addon_id Add-on id.
	 * @param string $name     Declared name.
	 * @param bool   $prefix   Whether $name is a prefix.
	 * @return bool
	 */
	public static function in_namespace( string $addon_id, string $name, bool $prefix ): bool {
		$bare = strtolower( ltrim( $name, '_' ) );

		foreach ( self::id_spellings( $addon_id ) as $id ) {
			if ( str_starts_with( $bare, 'perflocale_' . $id . '_' ) || ( ! $prefix && 'perflocale_' . $id === $bare ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The id spellings a namespace accepts: as is and with `-` as `_`; a sibling's claim covers each one.
	 *
	 * @param string $addon_id Add-on id.
	 * @return list<string>
	 */
	public static function id_spellings( string $addon_id ): array {
		return array_values( array_unique( [ $addon_id, str_replace( '-', '_', $addon_id ) ] ) );
	}

	/**
	 * Under WP_DEBUG, a `_doing_it_wrong` for each soft-prefix entry outside the per-addon sub-namespace.
	 *
	 * That is `perflocale_{addon_id}_` (or `_perflocale_{addon_id}_` for meta); the uninstall skips an entry outside it.
	 *
	 * @param string               $addon_id   Addon identifier.
	 * @param array<string, mixed> $normalized Already-normalised manifest shape from self::normalize().
	 * @return void
	 */
	private static function warn_unscoped_soft_prefixes( string $addon_id, array $normalized ): void {
		// Before any message or filter runs.
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		/**
		 * Filters whether the soft-prefix nudge runs; false for an addon that claims a broader namespace on purpose.
		 *
		 * @hook perflocale/addon/manifest/check_soft_prefix_namespacing
		 * @param bool   $check    Default true.
		 * @param string $addon_id Identifier of the addon whose manifest is being written.
		 */
		if ( ! apply_filters( 'perflocale/addon/manifest/check_soft_prefix_namespacing', true, $addon_id ) ) {
			return;
		}

		$expected     = 'perflocale_' . $addon_id . '_';
		$expected_alt = '_perflocale_' . $addon_id . '_';

		$nudge = static function ( string $kind, string $entry ) use ( $addon_id, $expected, $expected_alt ): void {
			$message = sprintf(
				/* translators: 1: kind of manifest entry (transient prefix / cron hook / meta key), 2: the offending entry, 3: addon id, 4: expected prefix, 5: alt prefix for meta */
				'Addon "%3$s" declared a %1$s ("%2$s") that doesn\'t start with the recommended per-addon sub-namespace ("%4$s"%5$s). The addon\'s uninstall does not delete an entry outside it. Rename it, or suppress this notice via the perflocale/addon/manifest/check_soft_prefix_namespacing filter. See https://perflocale.com/docs/addon-system/#hard-vs-soft-prefixes.',
				$kind,
				$entry,
				$addon_id,
				$expected,
				'meta key' === $kind ? ' or "' . $expected_alt . '"' : ''
			);
			_doing_it_wrong( 'PerfLocale addon manifest', esc_html( $message ), '1.0.0' );
		};

		foreach ( $normalized['transient_prefixes'] ?? [] as $prefix ) {
			$p = (string) $prefix;
			if ( '' !== $p && ! self::in_namespace( $addon_id, $p, true ) ) {
				$nudge( 'transient prefix', $p );
			}
		}

		foreach ( $normalized['cron_hooks'] ?? [] as $hook ) {
			$h = (string) $hook;
			if ( '' !== $h && ! self::in_namespace( $addon_id, $h, false ) ) {
				$nudge( 'cron hook', $h );
			}
		}

		foreach ( [ 'post', 'user', 'term', 'comment' ] as $object_type ) {
			$keys = $normalized['meta'][ $object_type ] ?? [];
			foreach ( $keys as $key ) {
				$k = (string) $key;
				if ( '' === $k ) {
					continue;
				}
				if ( ! self::in_namespace( $addon_id, $k, false ) ) {
					$nudge( $object_type . ' meta key', $k );
				}
			}
		}
	}

	/**
	 * Normalize raw uninstall targets into the manifest shape, dropping non-string and empty entries.
	 *
	 * The namespace check that guards core data is AddonUninstaller's; this only coerces shape.
	 *
	 * @param array<string, mixed> $raw Targets as returned by get_uninstall_targets().
	 * @return array<string, array<int|string, mixed>>
	 */
	public static function normalize( array $raw ): array {
		$str_list = static function ( mixed $v ): array {
			if ( ! is_array( $v ) ) {
				return [];
			}
			$out = [];
			foreach ( $v as $item ) {
				if ( is_string( $item ) && '' !== $item ) {
					$out[] = $item;
				}
			}
			return array_values( array_unique( $out ) );
		};

		// Short names become part of a table identifier: only SHORT_NAME_PATTERN passes.
		$tables = array_values(
			array_filter(
				$str_list( $raw['tables'] ?? [] ),
				static fn( string $name ) => 1 === preg_match( AddonSchemaManager::SHORT_NAME_PATTERN, $name )
			)
		);

		$meta_by_type = [];
		if ( isset( $raw['meta'] ) && is_array( $raw['meta'] ) ) {
			foreach ( [ 'post', 'user', 'term', 'comment' ] as $type ) {
				$keys = $raw['meta'][ $type ] ?? [];
				// Bound values; the prefix keeps other plugins' meta out.
				$meta_by_type[ $type ] = array_values(
					array_filter(
						$str_list( $keys ),
						static fn( string $k ) => str_starts_with( $k, 'perflocale_' )
						|| str_starts_with( $k, '_perflocale_' )
					)
				);
			}
		} else {
			$meta_by_type = [
				'post'    => [],
				'user'    => [],
				'term'    => [],
				'comment' => [],
			];
		}

		// esc_like()'d values; the prefix keeps other plugins' transients out.
		$transients = array_values(
			array_filter(
				$str_list( $raw['transients'] ?? [] ),
				static fn( string $p ) => str_starts_with( $p, 'perflocale_' )
			)
		);

		return [
			'tables'             => $tables,
			'options'            => $str_list( $raw['options'] ?? [] ),
			'site_options'       => $str_list( $raw['site_options'] ?? [] ),
			'transient_prefixes' => $transients,
			'meta'               => $meta_by_type,
			'capabilities'       => $str_list( $raw['capabilities'] ?? [] ),
			'cron_hooks'         => $str_list( $raw['cron_hooks'] ?? [] ),
		];
	}
}
