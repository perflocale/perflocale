<?php
/**
 * PerfLocale WooCommerce addon: a variation's choices in the link of its cart line, loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The translated product opens with the attributes of the cart line selected.
 *
 * @since 1.0.8.3
 */
final class PerfLocaleWooCommerceCartLink {

	/**
	 * Put the attribute_* arguments of the source product's link on the translated product's.
	 *
	 * All others are the source's routing identity (?lang=, ?p=, ?product=) and would load the source.
	 *
	 * @param string                                         $url        Translated product's link.
	 * @param string                                         $query      Query string of the source link.
	 * @param int                                            $product_id Translated product.
	 * @param string                                         $lang       Its language slug.
	 * @param \PerfLocale\Translation\TermTranslationManager $terms      Term translations.
	 * @return string
	 */
	public static function with_choices( string $url, string $query, int $product_id, string $lang, \PerfLocale\Translation\TermTranslationManager $terms ): string {
		$choices = [];

		foreach ( wp_parse_args( $query ) as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) && str_starts_with( $key, 'attribute_' ) ) {
				// The taxonomy is registered under the decoded name. add_query_arg() writes new arguments as given: encoded
				// here, as WC_Product_Variation::get_permalink() does.
				$choices[ rawurlencode( $key ) ] = rawurlencode( self::choice( urldecode( substr( $key, 10 ) ), $value, $product_id, $lang, $terms ) );
			}
		}

		return [] === $choices ? $url : add_query_arg( $choices, $url );
	}

	/**
	 * An attribute value as the translated product offers it: the term's copy in the language when the product has that one.
	 *
	 * @param string                                         $taxonomy   Attribute, a taxonomy or the shop's own text.
	 * @param string                                         $value      Term slug or text.
	 * @param int                                            $product_id Translated product.
	 * @param string                                         $lang       Language slug.
	 * @param \PerfLocale\Translation\TermTranslationManager $terms      Term translations.
	 * @return string
	 */
	private static function choice( string $taxonomy, string $value, int $product_id, string $lang, \PerfLocale\Translation\TermTranslationManager $terms ): string {
		$term = '' !== $value && taxonomy_exists( $taxonomy ) ? get_term_by( 'slug', $value, $taxonomy ) : false;
		$id   = $term instanceof \WP_Term ? (int) $terms->get_translation_id( $term->term_id, $lang ) : 0;

		// The product's terms of all its attributes in one read, not one per attribute.
		if ( $id > 0 && false === get_object_term_cache( $product_id, $taxonomy ) ) {
			update_object_term_cache( [ $product_id ], 'product' );
		}

		$copy = $id > 0 && true === is_object_in_term( $product_id, $taxonomy, $id ) ? get_term( $id, $taxonomy ) : null;

		return $copy instanceof \WP_Term && '' !== $copy->slug ? $copy->slug : $value;
	}
}
