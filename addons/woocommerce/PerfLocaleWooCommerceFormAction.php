<?php
/**
 * WooCommerce add-to-cart form action on a product shown in another language's page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by PerfLocaleWooCommerce::localize_form_action() (single product pages render the form).
 *
 * @internal
 */
final class PerfLocaleWooCommerceFormAction {

	/**
	 * On a fallback view (product language differs from the page's), the product's own form posts to the page's language.
	 *
	 * @param mixed $action Form action URL.
	 * @return mixed
	 */
	public static function action( mixed $action ): mixed {
		// A form that already posts to the page being viewed (the product in the page's language) needs nothing: no lookup.
		if ( ! is_string( $action ) || '' === $action || ! function_exists( 'is_product' ) || ! is_product()
			|| str_ends_with( $action, '//' . \PerfLocale\Util\Scalar::str( $_SERVER['HTTP_HOST'] ?? '' ) . \PerfLocale\Util\Scalar::str( $_SERVER['REQUEST_URI'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.
			return $action;
		}

		$plugin    = \PerfLocale\Plugin::get_instance();
		$id        = (int) get_queried_object_id();
		$router    = $plugin->has( 'router' ) ? $plugin->get( 'router' ) : null;
		$groups    = $plugin->has( 'group_repo' ) ? $plugin->get( 'group_repo' ) : null;
		$converter = $plugin->has( 'url_converter' ) ? $plugin->get( 'url_converter' ) : null;
		$current   = is_object( $router ) && method_exists( $router, 'get_current_slug' ) ? \PerfLocale\Util\Scalar::str( $router->get_current_slug() ) : '';

		// Only the queried product's own form: block forms already post to the page they are on.
		if ( $id <= 0 || '' === $current || $action !== get_permalink( $id ) || ! is_object( $groups ) || ! method_exists( $groups, 'get_translations' )
			|| ! is_object( $converter ) || ! method_exists( $converter, 'convert' ) ) {
			return $action;
		}

		$links = $groups->get_translations( $id, \PerfLocale\Enum\ObjectType::Post );

		foreach ( is_array( $links ) ? $links : [] as $link ) {
			$lang = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $link, 'language_slug' ) );

			if ( \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $link, 'object_id' ) ) === $id && '' !== $lang && $lang !== $current ) {
				/**
				 * Whether the single product's add-to-cart form posts to the page's language (a product shown in another
				 * language's view). False: it posts where WooCommerce would, and the shopper lands on the product's language.
				 *
				 * @hook perflocale/woocommerce/form_action_language
				 * @since 1.0.8.3
				 * @param bool   $keep     Whether to keep the page's language. Default true.
				 * @param string $action   The form action WooCommerce built.
				 * @param string $language The page's language slug.
				 */
				return (bool) apply_filters( 'perflocale/woocommerce/form_action_language', true, $action, $current ) ? $converter->convert( $action, $current ) : $action;
			}
		}

		return $action;
	}
}
