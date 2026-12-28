<?php
/**
 * Hosts of the site's languages that a redirect may go to.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Settings;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by LanguageRouter::filter_allowed_redirect_hosts() (a wp_safe_redirect() in domain or subdomain mode).
 * Out of the always-loaded classmap (tools/build-classmap.php).
 *
 * @internal
 */
final class RedirectHosts {

	/**
	 * The site's own host from `home` and every active language's host.
	 *
	 * @param array<string, object> $slug_map Active languages by slug.
	 * @param LanguageRouter        $router   Router.
	 * @param Settings              $settings Settings.
	 * @return array<int, string>
	 */
	public static function of( array $slug_map, LanguageRouter $router, Settings $settings ): array {
		$url_mode  = $settings->get_url_mode();
		$base_host = LanguageRouter::normalize_host( Scalar::str( wp_parse_url( Scalar::str( get_option( 'home' ) ), PHP_URL_HOST ) ) );
		$add       = $base_host !== '' ? [ $base_host ] : [];

		if ( $url_mode === 'domain' ) {
			foreach ( $settings->get_language_domains() as $slug => $domain ) {
				$domain = trim( (string) $domain );

				if ( ! isset( $slug_map[ $slug ] ) || $domain === '' ) {
					continue;
				}

				// A stored value may carry a scheme, a path or a port.
				$host = (string) wp_parse_url( str_contains( $domain, '//' ) ? $domain : '//' . $domain, PHP_URL_HOST );

				if ( $host === '' ) {
					continue;
				}

				// Core compares the target host case-sensitively; add the host
				// as a converted URL spells it and in its normalised form.
				$add[] = $host;
				$add[] = LanguageRouter::normalize_host( $host );
			}
		} elseif ( $url_mode === 'subdomain' && $base_host !== '' ) {
			$default_slug = Scalar::str( Scalar::prop( $router->get_default_language(), 'slug' ) );

			foreach ( array_keys( $slug_map ) as $slug ) {
				if ( (string) $slug !== $default_slug ) {
					$add[] = $slug . '.' . $base_host;
				}
			}
		}

		return array_values( array_filter( $add ) );
	}
}
