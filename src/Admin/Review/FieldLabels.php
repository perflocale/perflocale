<?php
/**
 * Names of custom fields on the Review update screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A field's name for people: the SEO add-ons' keys from a fixed map, ACF, Meta Box and Pods fields from their own
 * settings; "Field <key>" otherwise. No filter yet: review-screen hooks come with the review API (L-9480).
 */
final class FieldLabels {

	/**
	 * Pods field labels read this request, by post type (field name => label).
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $pods_labels = [];

	/** SEO add-on keys, in the order the screen lists them. */
	private const SEO = [
		'_yoast_wpseo_title'                 => 'seo_title',
		'_yoast_wpseo_metadesc'              => 'meta_description',
		'_yoast_wpseo_focuskw'               => 'focus',
		'_yoast_wpseo_opengraph-title'       => 'facebook_title',
		'_yoast_wpseo_opengraph-description' => 'facebook_description',
		'_yoast_wpseo_twitter-title'         => 'x_title',
		'_yoast_wpseo_twitter-description'   => 'x_description',
		'rank_math_title'                    => 'seo_title',
		'rank_math_description'              => 'meta_description',
		'rank_math_focus_keyword'            => 'focus',
		'rank_math_facebook_title'           => 'facebook_title',
		'rank_math_facebook_description'     => 'facebook_description',
		'rank_math_twitter_title'            => 'x_title',
		'rank_math_twitter_description'      => 'x_description',
		'_aioseo_title'                      => 'seo_title',
		'_aioseo_description'                => 'meta_description',
		'_aioseo_og_title'                   => 'facebook_title',
		'_aioseo_og_description'             => 'facebook_description',
		'_aioseo_twitter_title'              => 'x_title',
		'_aioseo_twitter_description'        => 'x_description',
		'_seopress_titles_title'             => 'seo_title',
		'_seopress_titles_desc'              => 'meta_description',
		'_seopress_social_fb_title'          => 'facebook_title',
		'_seopress_social_fb_desc'           => 'facebook_description',
		'_seopress_social_twitter_title'     => 'x_title',
		'_seopress_social_twitter_desc'      => 'x_description',
		'_genesis_title'                     => 'seo_title',
		'_genesis_description'               => 'meta_description',
		'_open_graph_title'                  => 'facebook_title',
		'_open_graph_description'            => 'facebook_description',
		'_twitter_title'                     => 'x_title',
		'_twitter_description'               => 'x_description',
	];

	/**
	 * Whether a key is one of the SEO add-ons' keys.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_seo( string $key ): bool {
		return isset( self::SEO[ $key ] );
	}

	/**
	 * The SEO keys in their listing order, then the others by label.
	 *
	 * @param array<int, string>    $keys   Meta keys.
	 * @param array<string, string> $labels Key => label.
	 * @return list<string>
	 */
	public static function order( array $keys, array $labels ): array {
		$rank = array_flip( array_keys( self::SEO ) );

		usort(
			$keys,
			static function ( string $a, string $b ) use ( $rank, $labels ): int {
				$ra = $rank[ $a ] ?? PHP_INT_MAX;
				$rb = $rank[ $b ] ?? PHP_INT_MAX;

				return $ra !== $rb ? $ra <=> $rb : strnatcasecmp( $labels[ $a ] ?? $a, $labels[ $b ] ?? $b );
			}
		);

		return $keys;
	}

	/**
	 * A field's label.
	 *
	 * @param string   $key         Meta key.
	 * @param \WP_Post $translation The translation.
	 * @return string Plain text; the caller escapes it.
	 */
	public static function label( string $key, \WP_Post $translation ): string {
		$label = self::seo( $key );

		if ( '' === $label ) {
			$label = trim( self::registered( $key, $translation ) );
		}

		/* translators: %s: custom field key */
		return '' === $label ? sprintf( __( 'Field %s', 'perflocale' ), $key ) : $label;
	}

	/**
	 * The SEO name of a key; '' when it is none of the add-ons'.
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	private static function seo( string $key ): string {
		return match ( self::SEO[ $key ] ?? '' ) {
			'seo_title'            => __( 'SEO title', 'perflocale' ),
			'meta_description'     => __( 'Meta description', 'perflocale' ),
			'focus'                => __( 'Focus keyphrase', 'perflocale' ),
			'facebook_title'       => __( 'Facebook title', 'perflocale' ),
			'facebook_description' => __( 'Facebook description', 'perflocale' ),
			'x_title'              => __( 'X title', 'perflocale' ),
			'x_description'        => __( 'X description', 'perflocale' ),
			default                => '',
		};
	}

	/**
	 * The label ACF, Meta Box or Pods holds for a field; '' when none is active or knows it.
	 *
	 * @param string   $key         Meta key.
	 * @param \WP_Post $translation The translation.
	 * @return string
	 */
	private static function registered( string $key, \WP_Post $translation ): string {
		$post_id = $translation->ID;

		if ( function_exists( 'acf_get_field' ) ) {
			// ACF keeps the field key in the `_<name>` reference meta (read from the post's meta cache).
			$ref   = get_post_meta( $post_id, '_' . $key, true );
			$field = is_string( $ref ) && str_starts_with( $ref, 'field_' ) ? acf_get_field( $ref ) : false;

			if ( is_array( $field ) && is_string( $field['label'] ?? null ) && '' !== $field['label'] ) {
				return wp_strip_all_tags( $field['label'] );
			}
		}

		if ( function_exists( 'pods_api' ) ) {
			$label = self::pods( $translation->post_type )[ $key ] ?? '';

			if ( '' !== $label ) {
				return $label;
			}
		}

		if ( function_exists( 'rwmb_get_field_settings' ) ) {
			$field = rwmb_get_field_settings( $key, [], $post_id );

			if ( is_array( $field ) && is_string( $field['name'] ?? null ) && '' !== $field['name'] ) {
				return wp_strip_all_tags( $field['name'] );
			}
		}

		return '';
	}

	/**
	 * Pods field labels of a post type's pod (field name => label), read once per post type and request.
	 *
	 * @param string $post_type The translation's post type.
	 * @return array<string, string>
	 */
	private static function pods( string $post_type ): array {
		if ( isset( self::$pods_labels[ $post_type ] ) ) {
			return self::$pods_labels[ $post_type ];
		}

		self::$pods_labels[ $post_type ] = [];

		/** @var object|null $api Not every Pods has load_pod(). */
		$api = function_exists( 'pods_api' ) ? pods_api() : null;
		$pod = is_object( $api ) && method_exists( $api, 'load_pod' ) ? $api->load_pod( [ 'name' => $post_type ], false ) : null;

		if ( ! is_object( $pod ) || ! method_exists( $pod, 'get_fields' ) ) {
			return [];
		}

		foreach ( (array) $pod->get_fields() as $field ) {
			if ( ! is_object( $field ) || ! method_exists( $field, 'get_arg' ) ) {
				continue;
			}

			$name  = $field->get_arg( 'name' );
			$label = $field->get_arg( 'label' );

			if ( is_string( $name ) && '' !== $name && is_string( $label ) && '' !== $label ) {
				self::$pods_labels[ $post_type ][ $name ] = wp_strip_all_tags( $label );
			}
		}

		return self::$pods_labels[ $post_type ];
	}
}
