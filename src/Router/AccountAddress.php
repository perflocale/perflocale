<?php
/**
 * WooCommerce's account page and lost-password address on a network site in domain mode, loaded when WooCommerce builds them.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Account links of a network site keep an address the network knows.
 *
 * @since 1.0.8.3
 * @internal
 */
final class AccountAddress {

	/**
	 * The address as built when the network serves this site on its host, else on the site's own address, in the language
	 * served there.
	 *
	 * @param mixed  $url      Address as built.
	 * @param string $endpoint Endpoint of the account page, '' for the page itself.
	 * @return mixed
	 */
	public static function checked( mixed $url, string $endpoint = '' ): mixed {
		static $busy = false;

		if ( $busy || ! is_string( $url ) || 'domain' !== Plugin::get_instance()->settings()->get_url_mode()
			|| 1 !== preg_match( '#^(?:[a-z][a-z0-9+.-]*:)?//([^/?\#]*)#i', $url, $m ) ) {
			return $url;
		}

		$converter = Plugin::get_instance()->url_converter();
		$home      = $converter->home_authority();

		// A failed read may have left it empty: read once more.
		if ( '' === $home ) {
			UrlConverter::reset_static_caches();
			$home = $converter->home_authority();
		}

		if ( 0 === strcasecmp( $m[1], $home ) || self::known( $m[1] ) ) {
			return $url;
		}

		// Still empty: the host the network has for this site, else none.
		if ( '' === $home ) {
			$own = (string) ( get_site()->domain ?? '' );

			return '' === $own ? substr( $url, strlen( $m[0] ) ) : substr_replace( $url, $own, strlen( $m[0] ) - strlen( $m[1] ), strlen( $m[1] ) );
		}

		require_once __DIR__ . '/HostMap.php';
		require_once __DIR__ . '/HostSwap.php';

		$router   = Plugin::get_instance()->router();
		$slug     = HostMap::hosts()[ LanguageRouter::normalize_host( $home ) ] ?? '';
		$previous = $router->get_current_language();

		// A listener of the language change may throw, or ask for this address: marked busy after it.
		try {
			$router->override_current_language( array_column( $router->get_active_languages(), null, 'slug' )[ $slug ] ?? $router->get_default_language() );
			$busy = true;
			$own  = wc_get_page_permalink( 'myaccount' );

			return HostSwap::swap( '' === $endpoint ? $own : wc_get_endpoint_url( $endpoint, '', $own ), $home, true );
		} finally {
			$busy = false;
			$router->override_current_language( $previous );
		}
	}

	/**
	 * Whether the network serves this site on this host: core's own lookup (ms_load_current_site_and_network()), its filters
	 * included. No answer is a no. BrowserUrl::authority() wrote the host: lower-case ASCII without a default port, as core asks.
	 *
	 * @param string $host Host, with its port when it has one.
	 * @return bool
	 */
	private static function known( string $host ): bool {
		$own  = get_site();
		$site = $own instanceof \WP_Site ? get_site_by_path( $host, $own->path ) : null;

		return $site instanceof \WP_Site && (int) $site->blog_id === get_current_blog_id();
	}
}
