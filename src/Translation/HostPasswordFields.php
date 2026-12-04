<?php
/**
 * Password-type fields of an active field plugin whose PerfLocale add-on is not booted, kept out of a new translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The add-on's own exclusion, run on the copy path when the add-on is off (disabled, filtered off, incompatible or
 * quarantined): turning an integration off never widens what a copy carries. Meta Box group rows are filtered on
 * every copy. Cold: PSR-4 fallback, copy path only.
 */
final class HostPasswordFields {

	/** Add-on id => its main class (file addons/<id>/<class>.php). */
	private const ADDONS = [
		'acf'     => 'PerfLocaleAcf',
		'metabox' => 'PerfLocaleMetabox',
		'pods'    => 'PerfLocalePods',
	];

	/**
	 * Add-on objects made for this request (never booted).
	 *
	 * @var array<string, object>
	 */
	private static array $made = [];

	/**
	 * The keys to leave out, with each off add-on's password exclusions added.
	 *
	 * @param array<mixed> $excluded  Keys excluded so far.
	 * @param int          $source_id Post the translation is copied from.
	 * @return array<mixed>
	 */
	public static function exclude( array $excluded, int $source_id ): array {
		$registry = self::registry();

		foreach ( self::ADDONS as $id => $class ) {
			if ( ! self::host_active( $id ) || ( null !== $registry && $registry->is_booted( $id ) ) ) {
				continue;
			}

			$addon = self::addon( $id, $class );

			if ( null === $addon ) {
				continue;
			}

			// Meta Box's own exclusion reads the field map its booted add-on produces: read the definitions directly instead.
			$own      = [ $addon, 'exclude_password_fields' ];
			$out      = 'metabox' === $id ? self::metabox_passwords( $excluded, $source_id ) : ( is_callable( $own ) ? $own( $excluded, $source_id ) : $excluded );
			$excluded = is_array( $out ) ? $out : $excluded;

			// Group password sub-fields are stripped from the copied rows once the translation exists, as the booted add-on does.
			$drop = [ $addon, 'drop_group_password_values' ];

			if ( 'metabox' === $id && is_callable( $drop ) && false === has_action( 'perflocale/translation/created', $drop ) ) {
				add_action( 'perflocale/translation/created', $drop, 5, 2 );
			}
		}

		return $excluded;
	}

	/**
	 * A key's rows without Meta Box group password sub-fields, filtered before they are written (add-on booted or not).
	 *
	 * @param string       $key       Meta key.
	 * @param array<mixed> $rows      Decoded rows.
	 * @param int          $target_id New translation.
	 * @return array<mixed>
	 */
	public static function rows( string $key, array $rows, int $target_id ): array {
		if ( ! self::host_active( 'metabox' ) ) {
			return $rows;
		}

		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$addon = self::addon( 'metabox', self::ADDONS['metabox'] );
			$strip = [ $addon, 'seed_without_password_sub_fields' ];

			// The add-on's own group rule; a missing add-on file (broken install) skips Meta Box, as in exclude().
			if ( null !== $addon && is_callable( $strip ) ) {
				$rows[ $i ] = $strip( $row, $key, $target_id );
			}
		}

		return $rows;
	}

	/**
	 * Top-level Meta Box password fields stored as post meta, cloneable or not (the booted add-on's rule).
	 *
	 * @param array<mixed> $excluded  Keys excluded so far.
	 * @param int          $source_id Source post.
	 * @return array<mixed>
	 */
	private static function metabox_passwords( array $excluded, int $source_id ): array {
		$post_type = $source_id > 0 ? get_post_type( $source_id ) : false;

		if ( ! is_string( $post_type ) || ! function_exists( 'rwmb_get_object_fields' ) ) {
			return $excluded;
		}

		foreach ( (array) rwmb_get_object_fields( $post_type, 'post' ) as $field ) {
			if ( is_array( $field ) && 'password' === ( $field['type'] ?? '' ) && is_scalar( $field['id'] ?? null ) && '' !== (string) $field['id']
				&& ( ! isset( $field['storage'] ) || ( is_object( $field['storage'] ) && is_a( $field['storage'], 'RWMB_Post_Storage' ) ) ) ) {
				$excluded[] = (string) $field['id'];
			}
		}

		return $excluded;
	}

	/**
	 * Whether the field plugin itself is active, by the bundled manifest's presence rule.
	 *
	 * @param string $id Add-on id.
	 * @return bool
	 */
	private static function host_active( string $id ): bool {
		return match ( $id ) {
			'acf'     => class_exists( 'ACF', false ) || function_exists( 'acf_get_field_groups' ),
			'metabox' => defined( 'RWMB_VER' ) || class_exists( 'RWMB_Loader', false ),
			'pods'    => defined( 'PODS_VERSION' ) || function_exists( 'pods' ),
			default   => false,
		};
	}

	/**
	 * The add-on registry, or null when the plugin has none (then no add-on counts as booted).
	 *
	 * @return \PerfLocale\Addon\AddonRegistry|null
	 */
	private static function registry(): ?\PerfLocale\Addon\AddonRegistry {
		if ( ! class_exists( \PerfLocale\Plugin::class, false ) ) {
			return null;
		}

		$plugin = \PerfLocale\Plugin::get_instance();
		$found  = $plugin->has( 'addon_registry' ) ? $plugin->get( 'addon_registry' ) : null;

		return $found instanceof \PerfLocale\Addon\AddonRegistry ? $found : null;
	}

	/**
	 * A not booted add-on object for its exclusion methods; null when its file is missing.
	 *
	 * @param string $id    Add-on id.
	 * @param string $class Main class.
	 * @return object|null
	 */
	private static function addon( string $id, string $class ): ?object {
		if ( isset( self::$made[ $id ] ) ) {
			return self::$made[ $id ];
		}

		$file = dirname( __DIR__, 2 ) . '/addons/' . $id . '/' . $class . '.php';

		if ( ! class_exists( $class, false ) ) {
			if ( ! is_file( $file ) ) {
				return null;
			}

			require_once $file;
		}

		$addon = new $class();

		return is_callable( [ $addon, 'exclude_password_fields' ] ) ? ( self::$made[ $id ] = $addon ) : null;
	}
}
