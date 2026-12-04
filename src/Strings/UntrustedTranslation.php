<?php
/**
 * String translations saved or imported by a writer without unfiltered_html.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

defined( 'ABSPATH' ) || exit;

/**
 * Stopgap (L-9224) for core printing some translations raw in a double-quoted attribute (admin-bar.php `value="'
 * . __( 'Search' )`); REMOVE it when MUST #10 lands (L-9225). Loaded by save and import paths only.
 *
 * @since 1.0.8.1
 */
final class UntrustedTranslation {

	/**
	 * Whether the acting writer keeps its bytes: `unfiltered_html`, or WP-CLI without a user (shell access).
	 *
	 * @return bool
	 */
	public static function trusted(): bool {
		return current_user_can( 'unfiltered_html' ) || ( defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id() );
	}

	/**
	 * Kses with the post allowlist (only with `<`: kses would encode `&` and `>`), then quotes().
	 *
	 * @param string $value    Translation as supplied.
	 * @param string $original The string's original; '' when unknown (strict).
	 * @return string
	 */
	public static function clean( string $value, string $original = '' ): string {
		return self::quotes( str_contains( $value, '<' ) ? wp_kses_post( $value ) : $value, $original );
	}

	/**
	 * A kses'd or tag-free value with no raw `"` unless the original has one: `"` becomes `&quot;` (shown the same in
	 * HTML), and a tag holding one becomes text, since `&quot;` inside a tag would unquote its attribute.
	 *
	 * @param string $value    Kses'd or tag-free translation.
	 * @param string $original The string's original; '' when unknown (strict).
	 * @return string
	 */
	public static function quotes( string $value, string $original = '' ): string {
		if ( ! str_contains( $value, '"' ) || str_contains( $original, '"' ) ) {
			return $value;
		}

		// Tags split as wp_kses_split() splits them.
		$out = preg_replace_callback(
			'%<!--.*?(?:-->|$)|<[^>]*(?:>|$)%s',
			static fn( array $tag ): string => str_contains( $tag[0], '"' ) ? strtr( $tag[0], [ '<' => '&lt;', '>' => '&gt;' ] ) : $tag[0],
			$value
		);

		// A failed split escapes every tag.
		return str_replace( '"', '&quot;', $out ?? strtr( $value, [ '<' => '&lt;', '>' => '&gt;' ] ) );
	}
}
