<?php
/**
 * Custom fields an original no longer has a text for while the translation keeps its own.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ReSync never empties a filled field (FieldMerge), so the run's result names it. Loaded by a run and by a result that has one.
 *
 * @since 1.0.8.3
 */
final class EmptiedFields {

	/** Names in the line; the rest are counted. */
	private const NAMED = 5;

	/** Fields kept in a run's result. */
	private const KEPT = 50;

	/**
	 * The fields this update finds emptied or removed on the source and filled on the translation, that the person may edit.
	 *
	 * @param array<string, mixed> $base        Values of the source as last synchronised.
	 * @param array<string, mixed> $source      The source's values now.
	 * @param array<string, mixed> $live        The translation's values.
	 * @param array<int, string>   $absent      Keys the source provably has no row for: null alone may be several rows or a failed read.
	 * @param \WP_Post             $translation The translation.
	 * @return array<string, string> Label per meta key.
	 */
	public static function find( array $base, array $source, array $live, array $absent, \WP_Post $translation ): array {
		$out = [];

		foreach ( $base as $key => $value ) {
			$key  = (string) $key;
			$gone = '' === ( $source[ $key ] ?? null ) || ( ! isset( $source[ $key ] ) && in_array( $key, $absent, true ) );

			if ( $gone && '' !== Scalar::str( $value ) && '' !== Scalar::str( $live[ $key ] ?? '' ) && self::may_edit( $key, $translation ) ) {
				$out[ $key ] = self::label( $key, $translation );
			}
		}

		return $out;
	}

	/**
	 * Add one pair's fields to a run's.
	 *
	 * @param mixed                     $all  The run's so far.
	 * @param array<int|string, string> $more The pair's.
	 * @return array<int|string, string> Label per meta key; a key of digits is an integer.
	 */
	public static function add( mixed $all, array $more ): array {
		return array_slice( array_filter( is_array( $all ) ? $all : [], 'is_string' ) + $more, 0, self::KEPT, true );
	}

	/**
	 * The result's line, '' for none; unescaped, as every line of a result view.
	 *
	 * @param mixed $all The run's fields.
	 * @return string
	 */
	public static function line( mixed $all ): string {
		$all   = self::add( $all, [] );
		$names = array_values( array_unique( $all ) );

		if ( [] === $names ) {
			return '';
		}

		$more = count( $names ) - self::NAMED;

		if ( $more > 0 ) {
			$names = array_slice( $names, 0, self::NAMED );
			/* translators: %d: number of further custom fields, the last item of a list ("A, B, and 2 more"). */
			$count = sprintf( _n( '%d more', '%d more', $more, 'perflocale' ), $more );
			/* translators: the last item of a list of custom fields when their number is not known ("A, B, and more"). */
			$names[] = count( $all ) < self::KEPT ? $count : __( 'more', 'perflocale' );
		}

		/* translators: %s: list of custom field names. */
		return sprintf( __( 'The original has no text for: %s. Empty these fields on the translation if they should go.', 'perflocale' ), wp_sprintf( '%l', $names ) );
	}

	/**
	 * Whether the field's own rule lets the person edit it. Core refuses everybody a protected key without a rule, also one
	 * registered without (as Yoast's), which says nothing about the person: they edit the translation it belongs to.
	 *
	 * @param string   $key         Meta key.
	 * @param \WP_Post $translation The translation.
	 * @return bool
	 */
	private static function may_edit( string $key, \WP_Post $translation ): bool {
		if ( is_protected_meta( $key, 'post' ) && ! self::has_rule( "auth_post_meta_{$key}_for_{$translation->post_type}" ) && ! self::has_rule( "auth_post_meta_{$key}" ) ) {
			return true;
		}

		return current_user_can( 'edit_post_meta', $translation->ID, $key );
	}

	/**
	 * Whether an auth hook has a callback other than __return_false, core's default for a protected key.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	private static function has_rule( string $hook ): bool {
		/** @var array<string, \WP_Hook> $wp_filter */
		global $wp_filter;

		foreach ( $wp_filter[ $hook ]->callbacks ?? [] as $callbacks ) {
			foreach ( (array) $callbacks as $callback ) {
				if ( ! is_array( $callback ) || '__return_false' !== ( $callback['function'] ?? null ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The name a person knows the field by: its registered label, ACF's or Meta Box's; else its key.
	 *
	 * @param string   $key         Meta key.
	 * @param \WP_Post $translation The translation.
	 * @return string
	 */
	private static function label( string $key, \WP_Post $translation ): string {
		$meta  = get_registered_meta_keys( 'post', $translation->post_type ) + get_registered_meta_keys( 'post' );
		$label = Scalar::str( $meta[ $key ]['label'] ?? '' );

		if ( '' === $label && function_exists( 'get_field_object' ) ) {
			$label = Scalar::str( Scalar::prop( (object) get_field_object( $key, $translation->ID, false, false ), 'label' ) );
		}

		if ( '' === $label && function_exists( 'rwmb_get_field_settings' ) ) {
			$label = Scalar::str( Scalar::prop( (object) rwmb_get_field_settings( $key, [], $translation->ID ), 'name' ) );
		}

		return '' === $label ? $key : mb_substr( $label, 0, 60 );
	}
}
