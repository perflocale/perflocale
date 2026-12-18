<?php
/**
 * The one writer of the current blog's role map (`<prefix>user_roles`).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One step on the stored role map: read past every cache, edit, one compare-and-set write. Never stores WP_Roles'
 * in-memory map, which can be stale or another blog's (core's WP_Roles writes it whole: class-wp-roles.php).
 * Cold: install, import, uninstall and add-on purge paths only.
 */
final class RoleMap {

	/** Written and confirmed. */
	public const SAVED = 'saved';

	/** The edit changes nothing: no write. */
	public const SAME = 'same';

	/** The row failed to read, is absent, empty or not a map: no write. */
	public const UNREAD = 'unread';

	/** WP_Roles holds no map or another blog's (core's failed load): no write. */
	public const DIFFERS = 'differs';

	/** The edit refused, or the write did not land (memory restored). */
	public const NOT_SAVED = 'not_saved';

	/**
	 * Why the last change() wrote nothing: OptionWriter::last_failure()'s reason, or null.
	 *
	 * @var string|null
	 */
	private static ?string $reason = null;

	/**
	 * Whether that 'database' failure may still have landed (OptionWriter::last_failure()'s unknown).
	 *
	 * @var bool
	 */
	private static bool $unknown = false;

	/**
	 * Apply $edit to the stored role map in one confirmed write. Only SAVED and SAME are success.
	 *
	 * @param \Closure $edit Gets the stored map; returns the next map, or null to refuse. Pure in the map (a proven
	 *                       compare-and-set miss runs it once more on the fresh row); side writes idempotent.
	 * @phpstan-param \Closure(array<mixed>): (array<mixed>|null) $edit
	 * @return string One of the constants.
	 */
	public static function change( \Closure $edit ): string {
		global $wpdb;

		self::$reason  = null;
		self::$unknown = false;
		$roles         = wp_roles();

		// $wp_user_roles: the map lives in memory only, as in core (class-wp-roles.php init_roles()).
		if ( ! $roles->use_db ) {
			$next = $edit( $roles->roles );

			if ( null === $next ) {
				return self::NOT_SAVED;
			}

			if ( $next === $roles->roles ) {
				return self::SAME;
			}

			self::apply( $roles, $roles->roles, $next );

			return self::SAVED;
		}

		if ( self::foreign( $roles ) || ! $wpdb instanceof \wpdb ) {
			return self::DIFFERS;
		}

		$key = $wpdb->get_blog_prefix( get_current_blog_id() ) . 'user_roles';

		for ( $try = 0; $try < 2; ++$try ) {
			self::$reason  = null;
			self::$unknown = false;
			$row           = OptionRead::of( $key );
			$stored        = $row->failed || null === $row->bytes ? null : maybe_unserialize( $row->bytes );

			if ( null === $row->bytes || ! is_array( $stored ) || [] === $stored ) {
				return self::UNREAD;
			}

			$next = $edit( $stored );

			if ( null === $next ) {
				return self::NOT_SAVED;
			}

			if ( $next === $stored ) {
				return self::SAME;
			}

			// Memory first, as core: the write's listeners read the new roles with get_role().
			$held = self::apply( $roles, $stored, $next );

			if ( true === OptionWriter::compare_and_set( $key, $next, $stored, $row->bytes, null, true ) ) {
				return self::SAVED;
			}

			self::restore( $roles, $held );
			$failure       = OptionWriter::last_failure( $key );
			self::$reason  = $failure['reason'] ?? null;
			self::$unknown = $failure['unknown'] ?? false;

			// Only a proven miss (another writer changed the row) is re-run; never after a database error.
			if ( 'changed' !== self::$reason ) {
				break;
			}
		}

		return self::NOT_SAVED;
	}

	/**
	 * Whether change() could read this blog's map now: WP_Roles holds this blog's, and its row reads as a map.
	 *
	 * @return bool
	 */
	public static function readable(): bool {
		$roles = wp_roles();

		if ( ! $roles->use_db ) {
			return true;
		}

		$map = self::foreign( $roles ) ? null : OptionRead::role_map();

		return null !== $map && [] !== $map;
	}

	/**
	 * Whether WP_Roles holds no map or another blog's: a failed cold load leaves [] (and, after for_site(), the previous
	 * blog's role objects; core's init_roles()).
	 *
	 * @param \WP_Roles $roles Roles.
	 * @return bool
	 */
	private static function foreign( \WP_Roles $roles ): bool {
		return empty( $roles->roles ) || $roles->get_site_id() !== get_current_blog_id();
	}

	/**
	 * Whether a change() result leaves the stored map as the edit wants it (written, or already so).
	 *
	 * @param string $result change()'s result.
	 * @return bool
	 */
	public static function stored( string $result ): bool {
		return self::SAVED === $result || self::SAME === $result;
	}

	/**
	 * Why the last change() wrote nothing ('changed', 'unchanged', 'database'), or null.
	 *
	 * @return string|null
	 */
	public static function last_reason(): ?string {
		return self::$reason;
	}

	/**
	 * Whether the last change()'s failed write may still have landed (a lost reply): only then is it not known unwritten.
	 *
	 * @return bool
	 */
	public static function last_unknown(): bool {
		return self::$unknown;
	}

	/**
	 * Set the slugs whose entry changes in memory; other slugs and their WP_Role objects stay as they are.
	 *
	 * @param \WP_Roles    $roles  Roles.
	 * @param array<mixed> $stored The map the edit read.
	 * @param array<mixed> $next   The map to write.
	 * @return array<string, array{0: array<mixed>|null, 1: \WP_Role|null, 2: array<bool>|null, 3: string|null}> Per slug: entry, object, its caps, name.
	 */
	private static function apply( \WP_Roles $roles, array $stored, array $next ): array {
		$held = [];

		foreach ( array_keys( $stored + $next ) as $slug ) {
			$slug = (string) $slug;

			if ( ( $stored[ $slug ] ?? null ) === ( $next[ $slug ] ?? null ) ) {
				continue;
			}

			$object        = $roles->role_objects[ $slug ] ?? null;
			$held[ $slug ] = [ $roles->roles[ $slug ] ?? null, $object, null === $object ? null : $object->capabilities, $roles->role_names[ $slug ] ?? null ];
			$entry         = $next[ $slug ] ?? null;

			if ( ! is_array( $entry ) ) {
				unset( $roles->roles[ $slug ], $roles->role_objects[ $slug ], $roles->role_names[ $slug ] );
				continue;
			}

			// Booleans, as WP_Role holds them; has_cap() reads them with empty() either way.
			$caps                       = is_array( $entry['capabilities'] ?? null ) ? array_map( 'boolval', $entry['capabilities'] ) : [];
			$roles->roles[ $slug ]      = $entry;
			$roles->role_names[ $slug ] = is_string( $entry['name'] ?? null ) ? $entry['name'] : '';

			// As WP_Role::add_cap(): the object keeps its identity, its capabilities replaced.
			if ( null !== $object ) {
				$object->capabilities = $caps;
			} else {
				$roles->role_objects[ $slug ] = new \WP_Role( $slug, $caps );
			}
		}

		return $held;
	}

	/**
	 * Put back what apply() changed.
	 *
	 * @param \WP_Roles                                                          $roles Roles.
	 * @param array<string, array{0: array<mixed>|null, 1: \WP_Role|null, 2: array<bool>|null, 3: string|null}> $held  apply()'s capture.
	 * @return void
	 */
	private static function restore( \WP_Roles $roles, array $held ): void {
		foreach ( $held as $slug => [ $entry, $object, $caps, $name ] ) {
			unset( $roles->roles[ $slug ], $roles->role_objects[ $slug ], $roles->role_names[ $slug ] );

			if ( null !== $entry ) {
				$roles->roles[ $slug ] = $entry;
			}

			if ( null !== $object && null !== $caps ) {
				$object->capabilities          = $caps;
				$roles->role_objects[ $slug ] = $object;
			}

			if ( null !== $name ) {
				$roles->role_names[ $slug ] = $name;
			}
		}
	}
}
