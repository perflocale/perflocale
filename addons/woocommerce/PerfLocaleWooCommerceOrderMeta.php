<?php
/**
 * PerfLocale WooCommerce addon: order item meta display, loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Variation attribute values in order item meta (order views and e-mails); its own file because every checkout renders them.
 */
final class PerfLocaleWooCommerceOrderMeta {

	/**
	 * An attribute value of an order line in the current language, changed before WooCommerce builds the HTML.
	 *
	 * Only when the value shown is the term's own name; any other text is left as it is.
	 *
	 * @param mixed    $value Display value.
	 * @param mixed    $meta  Meta row (key and value URL-decoded by WooCommerce).
	 * @param \Closure $terms Returns the add-on's TermTranslationManager.
	 * @return mixed
	 */
	public static function translate_value( $value, $meta, \Closure $terms ) {
		if ( ! is_string( $value ) || $value === '' || ! is_object( $meta ) || ! isset( $meta->key, $meta->value ) || ! is_scalar( $meta->key ) || ! is_scalar( $meta->value ) ) {
			return $value;
		}

		// As WooCommerce reads the row (WC_Order_Item::get_formatted_meta_data()).
		$taxonomy = str_replace( 'attribute_', '', (string) $meta->key );

		if ( $taxonomy === '' || ! taxonomy_exists( $taxonomy ) ) {
			return $value;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return $value;
		}

		$router       = $plugin->get( 'router' );
		$current_slug = $router->get_current_slug();
		$default      = $router->get_default_language();

		// Stored values are already right in the default language.
		if ( $current_slug === '' || ( $default && $current_slug === $default->slug ) ) {
			return $value;
		}

		$term = get_term_by( 'slug', (string) $meta->value, $taxonomy );

		if ( ! $term instanceof \WP_Term ) {
			// The row can hold the term's name instead of its slug.
			$term = get_term_by( 'name', (string) $meta->value, $taxonomy );
		}

		// Decoded: a term name is stored with entities, a typed value is not.
		if ( ! $term instanceof \WP_Term || wp_specialchars_decode( $value, ENT_QUOTES ) !== wp_specialchars_decode( $term->name, ENT_QUOTES ) ) {
			return $value;
		}

		$translated_id = $terms()->get_translation_id( $term->term_id, $current_slug );
		$translated    = $translated_id !== null && $translated_id !== $term->term_id ? get_term( $translated_id ) : null;

		return $translated instanceof \WP_Term && $translated->name !== '' ? $translated->name : $value;
	}

	/**
	 * Hide a variation line's attribute rows whose value, in any language, is already in its name.
	 *
	 * @param array<array-key, mixed>                                  $formatted_meta Formatted meta rows.
	 * @param object                                                   $item           WC_Order_Item_Product.
	 * @param \Closure(): \PerfLocale\Translation\TermTranslationManager $terms          Returns the add-on's manager.
	 * @return array<array-key, mixed>
	 */
	public static function hide_attribute_meta_in_item_name( array $formatted_meta, object $item, \Closure $terms ): array {
		if ( ! method_exists( $item, 'get_name' ) || ! function_exists( 'wc_is_attribute_in_product_name' ) ) {
			return $formatted_meta;
		}

		$item_name    = \PerfLocale\Util\Scalar::str( $item->get_name() );
		$term_manager = null;

		foreach ( $formatted_meta as $id => $meta ) {
			$taxonomy = is_object( $meta ) && isset( $meta->key, $meta->value ) ? str_replace( 'attribute_', '', \PerfLocale\Util\Scalar::str( $meta->key ) ) : '';
			$value    = is_object( $meta ) && isset( $meta->value ) ? \PerfLocale\Util\Scalar::str( $meta->value ) : '';

			if ( $taxonomy === '' || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$term = get_term_by( 'slug', $value, $taxonomy );

			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$term_manager ??= $terms();
			$translations   = $term_manager->get_translations( (int) $term->term_id );

			// The translated terms in one query, rather than one per language.
			_prime_term_caches( array_values( array_diff( array_map( 'intval', $translations ), [ (int) $term->term_id ] ) ), false );

			foreach ( $translations as $translated_id ) {
				$translated = (int) $translated_id === (int) $term->term_id ? $term : get_term( (int) $translated_id );

				if ( $translated instanceof \WP_Term && $translated->name !== '' && wc_is_attribute_in_product_name( $translated->name, $item_name ) ) {
					unset( $formatted_meta[ $id ] );
					break;
				}
			}
		}

		return $formatted_meta;
	}
}
