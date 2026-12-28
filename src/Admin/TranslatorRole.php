<?php
/**
 * Translator user role and capabilities.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Translator role and the PerfLocale capabilities of each role.
 *
 * `perflocale_approve_translations` is never a Translator capability: translators submit, reviewers approve.
 */
final class TranslatorRole {

	/**
	 * Role slug.
	 */
	public const ROLE_SLUG = 'perflocale_translator';

	/** Option: the role as a keep-data uninstall removed it (name, caps), for the next activation; never exported. */
	public const ROLE_SNAPSHOT_OPTION = 'perflocale_translator_role_snapshot';

	/**
	 * All custom capabilities.
	 */
	public const CAPABILITIES = [
		'perflocale_translate',
		'perflocale_manage_translations',
		'perflocale_approve_translations',
		'perflocale_manage_languages',
		'perflocale_manage_addons',
		'perflocale_use_mt',
		'perflocale_import_export',
	];

	/**
	 * Core capabilities of the Translator role: edit others' posts and pages, upload media; no publish or delete.
	 */
	private const TRANSLATOR_BASE_CAPS = [
		'read'                 => true,
		'edit_posts'           => true,
		'edit_others_posts'    => true,
		'edit_published_posts' => true,
		'edit_pages'           => true,
		'edit_others_pages'    => true,
		'edit_published_pages' => true,
		'upload_files'         => true,
	];

	/**
	 * Capabilities granted to the Translator role.
	 */
	private const TRANSLATOR_CAPS = [
		'perflocale_translate' => true,
		'perflocale_use_mt'    => true,
	];

	/**
	 * The Translator capabilities an absent ledger reads as (capability version 4).
	 *
	 * Never edit it with the defaults: it is what every site without a ledger holds.
	 */
	private const TRANSLATOR_CAPS_V4 = [
		'read'                 => true,
		'edit_posts'           => true,
		'edit_others_posts'    => true,
		'edit_published_posts' => true,
		'edit_pages'           => true,
		'edit_others_pages'    => true,
		'edit_published_pages' => true,
		'upload_files'         => true,
		'perflocale_translate' => true,
		'perflocale_use_mt'    => true,
	];

	/**
	 * Option holding the Translator capability ledger (`granted`, `removed`, `denied`); not autoloaded.
	 *
	 * It only narrows the role: docs-ai/11-code-rationale.md, "TranslatorRole: capability ledger".
	 */
	private const TRANSLATOR_LEDGER_OPTION = 'perflocale_translator_caps';

	/**
	 * Capabilities granted once to WooCommerce's Shop Manager role.
	 *
	 * No `perflocale_use_mt`: it spends the site's MT budget.
	 */
	private const SHOP_MANAGER_CAPS = [
		'perflocale_translate' => true,
	];

	/**
	 * WooCommerce's Shop Manager role slug.
	 */
	private const SHOP_MANAGER_ROLE = 'shop_manager';

	/**
	 * Option recording the Shop Manager grant (`granted`, and `removed` once the grant came off).
	 *
	 * Autoloaded: read on every admin_init of a WooCommerce site. While it exists the grant is never repeated.
	 */
	private const SHOP_MANAGER_OPTION = 'perflocale_shop_manager_caps';

	/**
	 * PerfLocale capabilities granted to Editors.
	 */
	private const EDITOR_CAPS = [
		'perflocale_translate'            => true,
		'perflocale_manage_translations'  => true,
		'perflocale_approve_translations' => true,
		'perflocale_use_mt'               => true,
	];

	/**
	 * PerfLocale capabilities granted to Administrators (all of them).
	 */
	private const ADMIN_CAPS = [
		'perflocale_translate'            => true,
		'perflocale_manage_translations'  => true,
		'perflocale_approve_translations' => true,
		'perflocale_manage_languages'     => true,
		'perflocale_manage_addons'        => true,
		'perflocale_use_mt'               => true,
		'perflocale_import_export'        => true,
	];

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', [ $this, 'ensure_roles_exist' ] );

		// The user-deletion hooks live in Bootstrap (front-end deletes skip this class): adding them here runs them twice.
	}

	/**
	 * Capability version: install_caps() reruns (idempotently) while `perflocale_caps_version` is lower.
	 *
	 * Bump it when CAPABILITIES or the Translator defaults change; a new Editor or Administrator grant also gets its own
	 * step in grant_steps() (grant_v4() is never re-run).
	 */
	public const CAPS_VERSION = 4;

	/**
	 * Create the Translator role and add capabilities to existing roles.
	 *
	 * Activation calls it too: without that the first wp-admin redirect 403s on a stale allcaps cache.
	 * Runs on the current site only; network callers switch blogs.
	 *
	 * @since 1.0.8.2 Returns whether the site is at CAPS_VERSION with every step stored.
	 * @return bool False when a read failed or a step was not stored (admin_init retries).
	 */
	public static function install_caps(): bool {
		if ( (int) get_option( 'perflocale_caps_version', 0 ) >= self::CAPS_VERSION ) {
			return true;
		}

		// An unread role table: any role write would store it (every other role lost).
		if ( self::roles_unread() ) {
			return false;
		}

		// A failed or damaged read is no version and no ledger: rebuild nothing (rule A), admin_init retries.
		$version = self::stored_caps_version();
		$ledger  = null === $version ? null : self::translator_ledger();

		if ( null === $version || null === $ledger ) {
			return false;
		}

		if ( $version >= self::CAPS_VERSION ) {
			return true;
		}

		if ( ! self::sync_translator_role( $ledger ) ) {
			return false;
		}

		// The step's checkpoint first, confirmed (autoloaded: the guard above reads it on every admin_init): a grant whose
		// checkpoint was lost would run again over an owner's later removal. A grant that then fails is not retried.
		update_option( 'perflocale_caps_version', self::CAPS_VERSION, true );

		if ( ! self::stored_as( 'perflocale_caps_version', self::CAPS_VERSION ) ) {
			return false;
		}

		return self::grant_steps( $version );
	}

	/**
	 * The stored capability version past the caches: 0 when absent; null when unread or not a whole number >= 0 (a
	 * damaged checkpoint read as 0 would replay every grant step over the owner's removals).
	 *
	 * @internal TranslatorRole and DataImporter.
	 * @return int|null
	 */
	public static function stored_caps_version(): ?int {
		$value   = \PerfLocale\Database\OptionRead::value_or_null( 'perflocale_caps_version', 0 );
		$version = is_int( $value ) || is_string( $value ) ? \PerfLocale\Util\Scalar::parse_int( $value ) : null;

		return null !== $version && $version >= 0 ? $version : null;
	}

	/**
	 * The grant steps above a stored capability version. As core's populate_roles_NNN() (wp-admin/includes/upgrade.php):
	 * a step runs once, below its version, so a later bump never restores what the owner removed.
	 *
	 * @param int $from The stored capability version.
	 * @return bool Whether every step was stored.
	 */
	private static function grant_steps( int $from ): bool {
		return $from >= 4 || self::grant_v4();
	}

	/**
	 * Whether the stored row holds $value (a lost reply that committed counts).
	 *
	 * @param string                      $option Option name.
	 * @param int|array<array-key, mixed> $value  Value.
	 * @return bool
	 */
	private static function stored_as( string $option, int|array $value ): bool {
		$row = \PerfLocale\Database\OptionRead::of( $option );

		return ! $row->failed && $row->bytes === (string) maybe_serialize( $value );
	}

	/**
	 * Whether this request's role table is empty: core's WP_Roles reads a failed `user_roles` SELECT as [] and
	 * add_role() then stores that map plus the new role. A site always has roles (core's populate_roles()).
	 *
	 * @internal DataImporter and this class.
	 * @return bool
	 */
	public static function roles_unread(): bool {
		// As core's WP_Roles::init_roles(): a non-array row is empty() or fatal before this runs.
		return empty( wp_roles()->roles );
	}

	/**
	 * Capability version 4's Editor and Administrator grants, only where the stored role has no entry: a deny stays a
	 * deny, and a damaged capability map is a failed read that gets nothing. One write.
	 *
	 * @return bool Whether the grants were stored.
	 */
	private static function grant_v4(): bool {
		/**
		 * Filter the capabilities granted to the Editor role on plugin activation.
		 *
		 * Return [] or a subset to grant fewer; Administrators are not affected.
		 *
		 * @hook perflocale/roles/editor_caps
		 *
		 * @param array<string, bool> $caps Map of capability => grant. Default: all editor caps.
		 */
		$grants = [
			'editor'        => (array) apply_filters( 'perflocale/roles/editor_caps', self::EDITOR_CAPS ),
			'administrator' => self::ADMIN_CAPS,
		];

		$result = \PerfLocale\Database\RoleMap::change(
			static function ( array $stored ) use ( $grants ): array {
				foreach ( $grants as $slug => $caps ) {
					$have = is_array( $stored[ $slug ] ?? null ) ? $stored[ $slug ]['capabilities'] ?? null : null;

					if ( ! is_array( $have ) ) {
						continue;
					}

					foreach ( $caps as $cap => $grant ) {
						$cap = sanitize_key( (string) $cap );

						if ( '' !== $cap && ! array_key_exists( $cap, $have ) ) {
							$have[ $cap ] = (bool) $grant;
						}
					}

					$stored[ $slug ]['capabilities'] = $have;
				}

				return $stored;
			}
		);

		return \PerfLocale\Database\RoleMap::stored( $result );
	}

	/**
	 * Create the Translator role (from a waiting snapshot first), or apply only the plugin's own capability changes to it.
	 *
	 * Owner edits to the role survive: docs-ai/11-code-rationale.md, "TranslatorRole: capability ledger".
	 *
	 * @param array{granted: array<string, bool>, removed: array<int, string>, denied: array<int, string>} $ledger The ledger.
	 * @return bool Whether the role is ready for the capability checkpoint.
	 */
	private static function sync_translator_role( array $ledger ): bool {
		// A keep-data uninstall's copy wins over the defaults; the next activation would otherwise remove its edits.
		if ( ! self::restore_snapshot() ) {
			return false;
		}

		$defaults = self::translator_caps();
		$name     = __( 'Translator', 'perflocale' );

		$result = \PerfLocale\Database\RoleMap::change(
			static function ( array $stored ) use ( $defaults, $ledger, $name ): array {
				$entry = $stored[ self::ROLE_SLUG ] ?? null;

				if ( ! is_array( $entry ) ) {
					$caps = $defaults;

					// Only a default grant is subtracted: dropping a `false` lifts a deny for users with another role.
					foreach ( $ledger['removed'] as $cap ) {
						if ( true === ( $caps[ $cap ] ?? null ) ) {
							unset( $caps[ $cap ] );
						}
					}

					// An explicit `false`, not an absence: only that denies it to a user whose other role grants it.
					foreach ( $ledger['denied'] as $cap ) {
						if ( true === ( $defaults[ $cap ] ?? null ) ) {
							$caps[ $cap ] = false;
						}
					}

					$stored[ self::ROLE_SLUG ] = [
						'name'         => $name,
						'capabilities' => $caps,
					];

					return $stored;
				}

				$caps = is_array( $entry['capabilities'] ?? null ) ? $entry['capabilities'] : [];

				foreach ( $defaults as $cap => $grant ) {
					if ( ! array_key_exists( $cap, $ledger['granted'] ) || $ledger['granted'][ $cap ] !== $grant ) {
						$caps[ $cap ] = $grant;
					}
				}

				foreach ( array_keys( $ledger['granted'] ) as $cap ) {
					if ( ! array_key_exists( $cap, $defaults ) && ! empty( $caps[ $cap ] ) ) {
						unset( $caps[ $cap ] );
					}
				}

				$entry['capabilities']     = $caps;
				$stored[ self::ROLE_SLUG ] = $entry;

				return $stored;
			}
		);

		if ( ! \PerfLocale\Database\RoleMap::stored( $result ) ) {
			return false;
		}

		update_option(
			self::TRANSLATOR_LEDGER_OPTION,
			[
				'granted' => $defaults,
				'removed' => [],
				'denied'  => [],
			],
			false
		);

		return true;
	}

	/**
	 * Recreate the Translator role a keep-data uninstall removed, from its snapshot, once; a role already stored or an
	 * unusable copy consumes it too. The snapshot is never exported, so an import cannot widen the role.
	 *
	 * @internal Activator and this class.
	 * @since 1.0.8.2
	 * @return bool False when the snapshot or the role map could not be read or the role not stored (the snapshot stays).
	 */
	public static function restore_snapshot(): bool {
		$row = \PerfLocale\Database\OptionRead::of( self::ROLE_SNAPSHOT_OPTION );

		if ( $row->failed ) {
			return false;
		}

		if ( null === $row->bytes ) {
			return true;
		}

		$snapshot = maybe_unserialize( $row->bytes );

		if ( is_array( $snapshot ) && is_array( $snapshot['caps'] ?? null ) ) {
			$caps = [];

			// The keys exactly as stored: the owner's role may hold any capability name.
			foreach ( $snapshot['caps'] as $cap => $grant ) {
				if ( '' !== (string) $cap ) {
					$caps[ $cap ] = (bool) $grant;
				}
			}

			$name = is_string( $snapshot['name'] ?? null ) && '' !== $snapshot['name'] ? $snapshot['name'] : __( 'Translator', 'perflocale' );

			$result = \PerfLocale\Database\RoleMap::change(
				static function ( array $stored ) use ( $caps, $name ): array {
					if ( ! array_key_exists( self::ROLE_SLUG, $stored ) ) {
						$stored[ self::ROLE_SLUG ] = [
							'name'         => $name,
							'capabilities' => $caps,
						];
					}

					return $stored;
				}
			);

			if ( ! \PerfLocale\Database\RoleMap::stored( $result ) ) {
				return false;
			}
		}

		delete_option( self::ROLE_SNAPSHOT_OPTION );

		return true;
	}

	/**
	 * The Translator role's default capabilities, after the
	 * `perflocale/roles/translator_caps` filter.
	 *
	 * @return array<string, bool>
	 */
	private static function translator_caps(): array {
		/**
		 * Filter the capabilities of the Translator role.
		 *
		 * Changes apply when the role is created or on a capability version update; owner edits are kept.
		 *
		 * @hook perflocale/roles/translator_caps
		 *
		 * @param array<string, bool> $caps Map of capability => grant. Default: TRANSLATOR_BASE_CAPS plus translate and use_mt.
		 */
		$caps = apply_filters( 'perflocale/roles/translator_caps', array_merge( self::TRANSLATOR_BASE_CAPS, self::TRANSLATOR_CAPS ) );

		return self::normalise_caps( $caps );
	}

	/**
	 * Read the Translator role's capability ledger.
	 *
	 * An absent or malformed `granted` map reads as TRANSLATOR_CAPS_V4, and a malformed list as empty.
	 *
	 * @return array{granted: array<string, bool>, removed: array<int, string>, denied: array<int, string>}|null Null when the read failed.
	 */
	private static function translator_ledger(): ?array {
		$stored = \PerfLocale\Database\OptionRead::value_or_null( self::TRANSLATOR_LEDGER_OPTION, [] );

		if ( null === $stored ) {
			return null;
		}

		$stored = is_array( $stored ) ? $stored : [];

		$granted = isset( $stored['granted'] ) && is_array( $stored['granted'] )
			? self::normalise_caps( $stored['granted'] )
			: self::TRANSLATOR_CAPS_V4;

		return [
			'granted' => $granted,
			'removed' => self::normalise_cap_list( $stored['removed'] ?? null ),
			'denied'  => self::normalise_cap_list( $stored['denied'] ?? null ),
		];
	}

	/**
	 * Normalise a stored list of capability names: unique `sanitize_key()` strings, others dropped.
	 *
	 * @param mixed $caps Candidate list of capability names.
	 * @return array<int, string>
	 */
	private static function normalise_cap_list( $caps ): array {
		if ( ! is_array( $caps ) ) {
			return [];
		}

		$out = [];

		foreach ( $caps as $cap ) {
			$cap = is_string( $cap ) ? sanitize_key( $cap ) : '';

			if ( '' !== $cap ) {
				$out[ $cap ] = $cap;
			}
		}

		return array_values( $out );
	}

	/**
	 * Normalise a capability map: `sanitize_key()` string keys, boolean values, others dropped.
	 *
	 * @param mixed $caps Candidate map of capability => grant.
	 * @return array<string, bool>
	 */
	private static function normalise_caps( $caps ): array {
		$out = [];

		foreach ( (array) $caps as $cap => $grant ) {
			if ( ! is_string( $cap ) ) {
				continue;
			}

			$cap = sanitize_key( $cap );

			if ( '' !== $cap ) {
				$out[ $cap ] = (bool) $grant;
			}
		}

		return $out;
	}

	/**
	 * Admin_init: install the role and capabilities, and the Shop Manager grant.
	 *
	 * @return void
	 */
	public function ensure_roles_exist(): void {
		// A role step not stored stops the section: the next one would build on an unconfirmed map.
		if ( self::install_caps() ) {
			self::install_shop_manager_caps();
		}
	}

	/**
	 * Grant WooCommerce's Shop Manager role `perflocale_translate`, once per site.
	 *
	 * Once only, so an owner's removal sticks: docs-ai/11-code-rationale.md, "TranslatorRole: Shop Manager grant".
	 *
	 * @return void
	 */
	public static function install_shop_manager_caps(): void {
		if ( ! class_exists( 'WooCommerce' ) || \PerfLocale\Addon\AddonRegistry::is_disabled( 'woocommerce' ) ) {
			return;
		}

		/**
		 * Filter the PerfLocale capabilities granted once to WooCommerce's Shop Manager role.
		 *
		 * Return [] to grant nothing; delete the `perflocale_shop_manager_caps` option to grant again.
		 *
		 * @hook perflocale/roles/shop_manager_caps
		 *
		 * @param array<string, bool> $caps Map of capability => grant. Default: perflocale_translate.
		 */
		$caps = self::normalise_caps( apply_filters( 'perflocale/roles/shop_manager_caps', self::SHOP_MANAGER_CAPS ) );

		if ( [] === $caps ) {
			return;
		}

		$record = \PerfLocale\Database\OptionRead::value_or_null( self::SHOP_MANAGER_OPTION, false );

		// Already granted, or unread.
		if ( false !== $record && ! ( is_array( $record ) && isset( $record['removed'] ) ) ) {
			return;
		}

		$granted = null;
		$pending = [];

		$result = \PerfLocale\Database\RoleMap::change(
			static function ( array $stored ) use ( $caps, $record, &$granted, &$pending ): ?array {
				$current = is_array( $stored[ self::SHOP_MANAGER_ROLE ] ?? null ) ? $stored[ self::SHOP_MANAGER_ROLE ]['capabilities'] ?? null : null;
				$granted = null;

				if ( ! is_array( $current ) ) {
					return $stored;
				}

				if ( is_array( $record ) ) {
					// Restore only recorded entries still granted with the same value.
					$granted = is_array( $record['granted'] ?? null ) ? self::normalise_caps( $record['granted'] ) : [];
					$removed = is_array( $record['removed'] ) ? $record['removed'] : [];
					$pending = [];

					foreach ( $caps as $cap => $grant ) {
						if ( ( $granted[ $cap ] ?? null ) === $grant && ! in_array( $cap, $removed, true ) ) {
							$pending[ $cap ] = $grant;
						}
					}
				} else {
					$granted = array_diff_key( $caps, $current );
					$pending = $granted;
				}

				// The record first, confirmed: a lost record would replay the grant over an owner's removal.
				update_option( self::SHOP_MANAGER_OPTION, [ 'granted' => $granted ], true );

				if ( ! self::stored_as( self::SHOP_MANAGER_OPTION, [ 'granted' => $granted ] ) ) {
					$granted = null;

					return null;
				}

				$stored[ self::SHOP_MANAGER_ROLE ]['capabilities'] = $current + array_diff_key( $pending, $current );

				return $stored;
			}
		);

		// A write known not to have landed (a miss, a reverting filter, a refused statement) permits another attempt; a lost
		// reply may have landed.
		if ( \PerfLocale\Database\RoleMap::NOT_SAVED === $result && null !== \PerfLocale\Database\RoleMap::last_reason() && ! \PerfLocale\Database\RoleMap::last_unknown() && null !== $granted ) {
			update_option(
				self::SHOP_MANAGER_OPTION,
				[
					'granted' => $granted,
					'removed' => array_keys( array_diff_key( $granted, $pending ) ),
				],
				true
			);
		}
	}

	/**
	 * The Shop Manager rights whose absence proves no removal: those of the one-time grant, until its record says it was
	 * made (one with `removed` was taken off again by an uninstall or never landed).
	 *
	 * @internal DataExporter::snapshot_roles().
	 * @since 1.0.8.3
	 * @param mixed $record Stored SHOP_MANAGER_OPTION row; false when absent.
	 * @return array<int, string>
	 */
	public static function unproven_shop_manager_caps( $record ): array {
		if ( is_array( $record ) && ! isset( $record['removed'] ) ) {
			return [];
		}

		/** This filter is documented in src/Admin/TranslatorRole.php. */
		return array_keys( self::SHOP_MANAGER_CAPS + self::normalise_caps( apply_filters( 'perflocale/roles/shop_manager_caps', self::SHOP_MANAGER_CAPS ) ) );
	}

	/**
	 * On a preserve-mode uninstall, take the recorded Shop Manager grant off, judged on the stored role map; the record
	 * notes what the owner had already removed and stays, so a reinstall's grant pass puts the rest back. A record that
	 * has `removed` is kept as it is and its remaining grants still come off (a retry after a failed write).
	 *
	 * @internal Called by SiteCleanup's preserve-mode uninstall only.
	 *
	 * @return bool False when the record or the role map could not be read or written.
	 */
	public static function strip_shop_manager_caps(): bool {
		$row = \PerfLocale\Database\OptionRead::of( self::SHOP_MANAGER_OPTION );

		if ( $row->failed ) {
			return false;
		}

		$record = null === $row->bytes ? null : maybe_unserialize( $row->bytes );

		if ( ! is_array( $record ) || ! isset( $record['granted'] ) || ! is_array( $record['granted'] ) ) {
			return true;
		}

		$granted = self::normalise_caps( $record['granted'] );
		$noted   = isset( $record['removed'] ) ? ( is_array( $record['removed'] ) ? $record['removed'] : [] ) : null;

		$result = \PerfLocale\Database\RoleMap::change(
			static function ( array $stored ) use ( $granted, $noted ): ?array {
				$entry   = $stored[ self::SHOP_MANAGER_ROLE ] ?? null;
				$current = is_array( $entry ) ? $entry['capabilities'] ?? null : null;

				if ( ! is_array( $entry ) || ! is_array( $current ) ) {
					return $stored;
				}

				$removed = $noted;

				if ( null === $removed ) {
					$removed = [];

					foreach ( $granted as $cap => $grant ) {
						if ( ! array_key_exists( $cap, $current ) || (bool) $current[ $cap ] !== $grant ) {
							$removed[] = $cap;
						}
					}

					$next = [
						'granted' => $granted,
						'removed' => $removed,
					];

					update_option( self::SHOP_MANAGER_OPTION, $next, true );

					if ( ! self::stored_as( self::SHOP_MANAGER_OPTION, $next ) ) {
						return null;
					}
				}

				$left = $current;

				foreach ( $granted as $cap => $grant ) {
					if ( ! in_array( $cap, $removed, true ) && array_key_exists( $cap, $current ) && (bool) $current[ $cap ] === $grant ) {
						unset( $left[ $cap ] );
					}
				}

				$entry['capabilities']             = $left;
				$stored[ self::SHOP_MANAGER_ROLE ] = $entry;

				return $stored;
			}
		);

		return \PerfLocale\Database\RoleMap::stored( $result );
	}

	/**
	 * Before the Translator role is removed, record the owner's removed and denied defaults in the ledger, from the
	 * stored role's capabilities.
	 *
	 * @internal Called by SiteCleanup's preserve-mode uninstall only.
	 * @since 1.0.8.2 Takes the stored capabilities and returns whether the ledger was stored.
	 *
	 * @param array<mixed> $caps The Translator role's capabilities in the stored role map.
	 * @return bool
	 */
	public static function record_translator_ledger( array $caps ): bool {
		// Unread: the defaults, which the last sync stored as `granted`, so a removed default is recorded, not re-granted.
		$granted = self::translator_ledger()['granted'] ?? self::translator_caps();
		$removed = [];
		$denied  = [];

		foreach ( self::translator_caps() as $cap => $grant ) {
			if ( true === $grant && true === ( $granted[ $cap ] ?? null ) && empty( $caps[ $cap ] ) ) {
				if ( array_key_exists( $cap, $caps ) ) {
					$denied[] = $cap;
				} else {
					$removed[] = $cap;
				}
			}
		}

		$ledger = [
			'granted' => $granted,
			'removed' => $removed,
			'denied'  => $denied,
		];

		update_option( self::TRANSLATOR_LEDGER_OPTION, $ledger, false );

		return self::stored_as( self::TRANSLATOR_LEDGER_OPTION, $ledger );
	}
}
