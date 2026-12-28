<?php
/**
 * The registered taxonomy behind a WooCommerce attribute key.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce keys a variation's values by sanitize_title( taxonomy ): a non-Latin name is encoded there
 * (`pa_%d1%86...`) and registered decoded.
 */
final class AttributeTaxonomy {

	/**
	 * The registered taxonomy an attribute key names: the key itself, else the decoded `pa_*` name. No query.
	 *
	 * @param string $key Attribute key without `attribute_`, or a taxonomy's name.
	 * @return string '' for none (a local attribute).
	 */
	public static function name( string $key ): string {
		if ( taxonomy_exists( $key ) ) {
			return $key;
		}

		if ( ! str_starts_with( $key, 'pa_' ) || ! str_contains( $key, '%' ) ) {
			return '';
		}

		$name = urldecode( $key );

		// Read back: only the taxonomy WooCommerce writes this very key for.
		return taxonomy_exists( $name ) && sanitize_title( $name ) === $key ? $name : '';
	}

	/**
	 * The taxonomies of the global attributes (`pa_*`) among these keys.
	 *
	 * @param array<int, int|string> $keys Attribute keys or taxonomy names.
	 * @return list<string>
	 */
	public static function names( array $keys ): array {
		$names = [];

		foreach ( $keys as $key ) {
			$name = str_starts_with( (string) $key, 'pa_' ) ? self::name( (string) $key ) : '';

			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		return $names;
	}
}
