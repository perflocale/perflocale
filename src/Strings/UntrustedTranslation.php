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
 * . __( 'Search' )`); REMOVE it when MUST #10 lands (L-9225). Loaded by writers, and by map and file builds for a value
 * with a raw `"` (L-10896).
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

	/**
	 * A cell a source-text change carries (moved or copied), as it may be stored under the new original: its writer is
	 * unknown, so quotes() applies, and clean() when the actor lacks unfiltered_html (the least trusted of the two).
	 *
	 * @since 1.0.8.2
	 *
	 * @param string      $value    The carried translation.
	 * @param string|null $forms    Its extra_forms JSON, or null.
	 * @param string      $original The destination's stored original.
	 * @param bool        $trusted  Whether the actor keeps its bytes ({@see self::trusted()}).
	 * @return array{0: string, 1: string|false|null} The value and the forms JSON to store; forms that are not a JSON list
	 *                                                of strings carry as null; false: sanitised forms cannot be encoded.
	 */
	public static function carried( string $value, ?string $forms, string $original, bool $trusted ): array {
		$safe = static fn( string $text ): string => $trusted ? self::quotes( $text, $original ) : self::clean( $text, $original );
		$list = null === $forms ? null : json_decode( $forms, true );

		// Not array_is_list(): Plugin Check flags it as WordPress 6.5.
		if ( ! is_array( $list ) || array_values( $list ) !== $list || array_filter( $list, 'is_string' ) !== $list ) {
			return [ $safe( $value ), null ];
		}

		$safe_list = array_map( $safe, $list );

		return [ $safe( $value ), $safe_list === $list ? $forms : \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( $safe_list ) ];
	}
}
