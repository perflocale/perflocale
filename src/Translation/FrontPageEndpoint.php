<?php
/**
 * Requests that look like a static front page but ask for something else.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Router\UrlConverter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * /random/ and endpoints (a plugin's, WooCommerce's) on a static front page. Loaded by PostQueryFilter on such a request only.
 */
final class FrontPageEndpoint {

	/**
	 * Whether core or the endpoint's plugin answers: as page_on_front, core's canonical redirect would go to the home page.
	 *
	 * @param \WP_Query $query           The main query; its page_id is not set.
	 * @param bool      $shows_front_page Whether page_on_front itself, not a translation or a fallback, would be shown.
	 * @return bool
	 */
	public static function left_to_core( \WP_Query $query, bool $shows_front_page ): bool {
		// WordPress 7.2: core picks a post, in every language.
		if ( ! empty( $query->is_random ) && function_exists( 'wp_is_random_content_redirect_enabled' ) && wp_is_random_content_redirect_enabled() ) {
			return true;
		}

		if ( ! $shows_front_page ) {
			return false;
		}

		$vars = $query->query;

		if ( ( $vars['pagename'] ?? null ) === '' ) {
			unset( $vars['pagename'] );
		}

		// Names a front page has: WP_Query::parse_query()'s and the language. The rest of the query string (an ad tag) never counts.
		$allowed = array_flip( [ 'preview', 'page', 'paged', 'cpage', 'embed', UrlConverter::query_var() ] );

		// phpcs:ignore WordPress.Security.NonceVerification -- Key names only, to tell path variables from request ones.
		return array_diff_key( $vars, $_GET, $_POST, $allowed ) !== [];
	}
}
