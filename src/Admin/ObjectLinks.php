<?php
/**
 * Edit and view URLs for translatable objects.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use Stringable;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the admin edit URL and the front-end view URL of a translatable object.
 *
 * Core's helpers return relative or 404 URLs for non-public add-on types: see
 * docs-ai/11-code-rationale.md, "ObjectLinks: non-public post types". '' means "render no link".
 */
final class ObjectLinks {

	/**
	 * Absolute admin URL for editing an object, or '' when nothing can edit it.
	 *
	 * @param int         $post_id   Object to link.
	 * @param string|null $post_type Its post type; resolved when null.
	 * @param bool        $core_only Only shape a link core gave, and only an admin URL on this site (before the filter and after).
	 * @return string
	 */
	public static function edit_url( int $post_id, ?string $post_type = null, bool $core_only = false ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		// ⚠️ A stale ID or mismatched hint must not become an unrelated form-editor URL.
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || ( $post_type !== null && $post_type !== $post->post_type ) ) {
			return '';
		}

		$post_type = $post_type ?? $post->post_type;
		$url       = get_edit_post_link( $post_id, 'raw' );
		$url       = is_string( $url ) ? $url : '';

		if ( $core_only && '' === self::site_admin( $url ) ) {
			return '';
		}

		/**
		 * Filter the admin URL used to edit a translatable object.
		 *
		 * Return an absolute admin URL for a type with its own editor, or '' for no link.
		 *
		 * @hook perflocale/admin/edit_post_link Filter the edit URL for a translatable object.
		 * @param string $url       URL core resolved, '' when it could not.
		 * @param int    $post_id   Object being linked.
		 * @param string $post_type Its post type.
		 */
		$url = apply_filters( 'perflocale/admin/edit_post_link', $url, $post_id, $post_type );

		return $core_only ? self::site_admin( $url ) : self::absolute( $url );
	}

	/**
	 * Absolute front-end URL for an object, or '' when there is nothing to view.
	 *
	 * @param WP_Post $post Object to link.
	 * @return string
	 */
	public static function view_url( WP_Post $post ): string {
		$url = is_post_type_viewable( $post->post_type ) ? (string) get_permalink( $post ) : '';

		/**
		 * Filter the front-end URL used to preview a translatable object.
		 *
		 * Add-ons restore a working permalink of a non-viewable type here (`product_variation`).
		 *
		 * @hook perflocale/admin/view_post_link Filter the front-end URL for a translatable object.
		 * @param string   $url  URL resolved so far, '' when the type is not viewable.
		 * @param WP_Post $post Object being linked.
		 */
		$url = apply_filters( 'perflocale/admin/view_post_link', $url, $post );

		return self::absolute( $url );
	}

	/**
	 * Reject anything that is not an absolute http(s) URL.
	 *
	 * A relative result resolves against the current page and looks like a working link.
	 *
	 * @param mixed $url Candidate returned by a filter.
	 * @return string
	 */
	private static function absolute( $url ): string {
		// A Stringable URI object counts as its string.
		if ( $url instanceof Stringable ) {
			$url = (string) $url;
		}

		if ( ! is_string( $url ) || $url === '' || ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		// The scheme check alone accepts 'https://' and 'https:///editor': require a parsed host.
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || $parts['host'] === '' ) {
			return '';
		}

		return $url;
	}

	/**
	 * An absolute URL under this site's admin_url(), read raw and as a browser decodes it; else ''.
	 *
	 * Userinfo, a backslash and dot segments are refused: PHP and a browser can read a different host or path from them.
	 *
	 * @param mixed $url Candidate.
	 * @return string
	 */
	private static function site_admin( $url ): string {
		$url   = self::absolute( $url );
		$admin = wp_parse_url( admin_url() );

		if ( '' === $url || ! is_array( $admin ) || ! isset( $admin['host'], $admin['path'] ) ) {
			return '';
		}

		// Same origin: scheme, host and effective port (an omitted port is the scheme's default).
		$scheme  = strtolower( $admin['scheme'] ?? '' );
		$default = 'https' === $scheme ? 443 : 80;
		$port    = $admin['port'] ?? $default;

		foreach ( [ $url, \PerfLocale\Resync\MarkupRemoval::url_target( $url ) ] as $read ) {
			$parts = wp_parse_url( $read );

			if (
				! is_array( $parts ) || 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $read ) || isset( $parts['user'] ) || isset( $parts['pass'] )
				// The port is digits only: PHP reads "81x" or "+81" as 81, a browser rejects the URL.
				|| 1 !== preg_match( '#^https?://(?:\[[0-9a-f:.]+\]|[^/?\#\[\]:@]+)(?::[0-9]*)?(?:[/?\#]|$)#i', $read )
				|| ! in_array( $scheme, [ 'http', 'https' ], true ) || strtolower( $parts['scheme'] ?? '' ) !== $scheme
				|| strtolower( $parts['host'] ?? '' ) !== strtolower( $admin['host'] ) || ( $parts['port'] ?? $default ) !== $port
				|| ! str_starts_with( $parts['path'] ?? '', $admin['path'] ) || 1 === preg_match( '#/(?:\.|%2e){1,2}(?:/|$)#i', $parts['path'] ?? '' )
			) {
				return '';
			}
		}

		return $url;
	}
}
