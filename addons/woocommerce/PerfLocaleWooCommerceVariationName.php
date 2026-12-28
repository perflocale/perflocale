<?php
/**
 * PerfLocale WooCommerce addon: a variation line's name in the current language, loaded on first use.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One rule for the cart, a new order line and an order shown: only the name WooCommerce itself gives the variation is
 * translated. WooCommerce's own functions build it from the stored title and values, then from the translated ones; a name
 * that is not the first is a plugin's or a person's and stays.
 *
 * @since 1.0.8.3
 */
final class PerfLocaleWooCommerceVariationName {

	/**
	 * The name in the current language.
	 *
	 * @param \WC_Product_Variation                                          $variation Variation.
	 * @param string                                                         $name      The line's name, without a link.
	 * @param mixed                                                          $line      Cart line's `variation` array, or the order line: the values chosen for "any" attributes.
	 * @param \Closure(): ?string                                          $title     Returns the title of the product's public copy in the language, null for none; asked once the name is WooCommerce's.
	 * @param \Closure(): \PerfLocale\Translation\TermTranslationManager $terms     Returns the add-on's manager.
	 * @param string                                                         $slug      Current language.
	 * @return string|null Null when the name stays.
	 */
	public static function translate( \WC_Product_Variation $variation, string $name, mixed $line, \Closure $title, \Closure $terms, string $slug ): ?string { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		$stored = \PerfLocale\Util\Scalar::str( get_post_field( 'post_title', \PerfLocale\Util\Scalar::int( $variation->get_parent_id() ), 'raw' ) ); // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)

		if ( '' === $stored || '' === $name ) {
			return null;
		}

		$own = [];
		$any = [];

		foreach ( (array) $variation->get_attributes() as $key => $value ) { // @phpstan-ignore class.notFound (WooCommerce is not stubbed for PHPStan.)
			$value = \PerfLocale\Util\Scalar::str( $value );

			if ( '' !== $value ) {
				$own[ $key ] = $value;
			} else {
				$any[ $key ] = self::chosen( $line, (string) $key );
			}
		}

		// Decoded: a theme may pass the name escaped.
		$form = array_search( wp_specialchars_decode( $name, ENT_QUOTES ), array_map( static fn( string $n ): string => wp_specialchars_decode( $n, ENT_QUOTES ), self::names( $variation, $stored, $own, $any ) ), true );

		if ( false === $form ) {
			return null;
		}

		$translated = self::names( $variation, $title() ?? $stored, self::translated( $own, $terms, $slug ), self::translated( $any, $terms, $slug ) )[ $form ] ?? '';

		return '' === $translated || $translated === $name ? null : $translated;
	}

	/**
	 * The names WooCommerce can give the line: with the variation's values, with the chosen ones after them (from 11.2), and the
	 * title alone (three attributes, or an attribute of two words).
	 *
	 * @param \WC_Product_Variation    $variation Variation.
	 * @param string                   $title     Product title.
	 * @param array<array-key, string> $own       The variation's own values.
	 * @param array<array-key, string> $any       Values chosen for "any" attributes.
	 * @return array<string, string>
	 */
	private static function names( \WC_Product_Variation $variation, string $title, array $own, array $any ): array { // @phpstan-ignore class.notFound, class.notFound (WooCommerce is not stubbed for PHPStan.)
		/** This filter is documented in WooCommerce class-wc-product-variation-data-store-cpt.php */
		$separator = \PerfLocale\Util\Scalar::str( apply_filters( 'woocommerce_product_variation_title_attributes_separator', ' - ', $variation ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		$values    = \PerfLocale\Util\Scalar::str( wc_get_formatted_variation( $own, true, false ) ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
		$chosen    = \PerfLocale\Util\Scalar::str( wc_get_formatted_variation( $any, true, false ) ); // @phpstan-ignore function.notFound (WooCommerce is not stubbed for PHPStan.)
		$build     = static function ( string $suffix ) use ( $variation, $title, $separator ): string {
			/** This filter is documented in WooCommerce class-wc-product-variation-data-store-cpt.php */
			return \PerfLocale\Util\Scalar::str( apply_filters( 'woocommerce_product_variation_title', '' === $suffix ? $title : $title . $separator . $suffix, $variation, $title, $suffix ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		};
		$names     = [ 'values' => $build( $values ) ];

		if ( '' !== $chosen ) {
			$names['chosen'] = $names['values'] . ( '' === $values ? $separator : ', ' ) . $chosen;
		}

		return $names + [ 'title' => $build( '' ) ];
	}

	/**
	 * Attribute values with each term replaced by its copy in the language, as slugs: wc_get_formatted_variation() names them.
	 *
	 * @param array<array-key, string>                                       $values Values by attribute.
	 * @param \Closure(): \PerfLocale\Translation\TermTranslationManager $terms  Returns the add-on's manager.
	 * @param string                                                         $slug   Language.
	 * @return array<array-key, string>
	 */
	private static function translated( array $values, \Closure $terms, string $slug ): array {
		foreach ( $values as $key => $value ) {
			$name = '' === $value ? '' : \PerfLocale\WooCommerce\AttributeTaxonomy::name( (string) $key );
			$term = '' === $name ? false : get_term_by( 'slug', $value, $name );
			$id   = $term instanceof \WP_Term ? $terms()->get_translation_id( $term->term_id, $slug ) : null;
			$copy = null !== $id && $term instanceof \WP_Term && $id !== $term->term_id ? get_term( $id ) : null;

			if ( $copy instanceof \WP_Term && '' !== $copy->slug && '' !== $copy->name ) {
				$values[ $key ] = $copy->slug;
			}
		}

		return $values;
	}

	/**
	 * The value the customer chose for an attribute the variation leaves open.
	 *
	 * @param mixed  $line Cart line's `variation` array, or the order line.
	 * @param string $key  Attribute, as the variation names it.
	 * @return string '' for none.
	 */
	private static function chosen( mixed $line, string $key ): string {
		if ( is_array( $line ) ) {
			return \PerfLocale\Util\Scalar::str( $line[ 'attribute_' . $key ] ?? '' );
		}

		return is_object( $line ) && method_exists( $line, 'get_meta' ) ? \PerfLocale\Util\Scalar::str( $line->get_meta( $key ) ) : '';
	}
}
