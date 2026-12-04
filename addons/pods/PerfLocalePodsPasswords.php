<?php
/**
 * PerfLocale Pods addon: password fields kept out of a new translation.
 *
 * Loaded only by PerfLocalePods when a translation's meta is copied.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Pods password fields of a post type, by field type (the credential-name patterns miss them).
 */
final class PerfLocalePodsPasswords {

	/**
	 * The keys to leave out, with the post type's Pods password fields added.
	 *
	 * Settings that cannot be read stop the meta copy (the copy warning lists custom fields): nothing unclassified is copied.
	 *
	 * @param array<int, string>             $excluded  Meta keys that are not copied.
	 * @param int                            $source_id Post the translation is copied from.
	 * @param \Closure(string): (object|null) $config    The add-on's cached pod lookup.
	 * @param array<int, string>             $types     Pod types the add-on supports.
	 * @return array<int, string>
	 * @throws \RuntimeException When Pods is loaded but its field settings cannot be read.
	 */
	public static function exclude( array $excluded, int $source_id, \Closure $config, array $types ): array {
		$post_type = $source_id > 0 ? get_post_type( $source_id ) : false;

		if ( ! is_string( $post_type ) ) {
			return $excluded;
		}

		$pod = function_exists( 'pods_api' ) ? $config( $post_type ) : self::unreadable( $post_type );

		// No pod for this post type: Pods stores nothing here.
		if ( ! $pod ) {
			return $excluded;
		}

		if ( ! is_callable( [ $pod, 'get_arg' ] ) || ! is_callable( [ $pod, 'get_fields' ] ) ) {
			self::unreadable( $post_type );
		}

		if ( ! in_array( $pod->get_arg( 'type' ), $types, true ) ) {
			return $excluded;
		}

		$fields = $pod->get_fields();

		if ( ! is_array( $fields ) ) {
			self::unreadable( $post_type );
		}

		foreach ( $fields as $field ) {
			if ( ! is_object( $field ) || ! is_callable( [ $field, 'get_arg' ] ) ) {
				self::unreadable( $post_type );
			}

			$name = $field->get_arg( 'name' );

			if ( is_string( $name ) && '' !== $name && 'password' === $field->get_arg( 'type' ) ) {
				$excluded[] = $name;
			}
		}

		return $excluded;
	}

	/**
	 * Stop the copy: the Pods field settings of a post type could not be read.
	 *
	 * @param string $post_type Post type.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function unreadable( string $post_type ): never {
		throw new \RuntimeException( esc_html( sprintf( 'Pods field settings for post type %s could not be read: no custom fields were copied.', $post_type ) ) );
	}
}
