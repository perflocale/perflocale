<?php
/**
 * Language labels for admin tables: the full name in the admin user's language, or the short chip code.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Helper;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin-only, loaded on first use by the list columns and PerfLocale tables.
 *
 * @since 1.0.8.1
 */
final class LanguageLabel {

	/**
	 * Labels of this request, by context, language and admin locale.
	 *
	 * @var array<string, string>
	 */
	private static array $memo = [];

	/**
	 * The label of a language: 'column' = the standard name in the admin user's language (intl; the stored name only
	 * without a real intl name), 'chip' = the short code of the Translations chips.
	 *
	 * @param mixed  $language Language row (slug, locale, name, native_name); a non-object reads as empty.
	 * @param string $context  'column' or 'chip'.
	 * @return string Plain text; escape on output.
	 */
	public static function get( mixed $language, string $context = 'column' ): string {
		$row   = self::row( $language );
		$admin = function_exists( 'get_user_locale' ) ? get_user_locale() : 'en_US';
		$key   = $context . '|' . implode( '|', $row ) . '|' . $admin;

		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}

		$label = 'chip' === $context ? Helper::format_locale_as_bcp47( $row['slug'] ) : self::full_name( $row, $admin );

		if ( has_filter( 'perflocale/admin/language_label' ) ) {
			/**
			 * Filters a language's label in admin tables (for example, to show codes everywhere).
			 *
			 * @hook perflocale/admin/language_label
			 * @since 1.0.8.1
			 *
			 * @param string                                                                $label    Full name ('column') or short code ('chip').
			 * @param array{slug: string, locale: string, name: string, native_name: string} $language The language.
			 * @param string                                                                $context  'column' or 'chip'.
			 */
			$filtered = Scalar::str( apply_filters( 'perflocale/admin/language_label', $label, $row, $context ) );
			$label    = '' !== trim( $filtered ) ? $filtered : $label;
		}

		return self::$memo[ $key ] = $label;
	}

	/**
	 * Flag and full name as plain text, for options, labels and notices.
	 *
	 * @param mixed $language Language row; a non-object reads as empty.
	 * @return string Plain text; escape on output.
	 */
	public static function flagged( mixed $language ): string {
		$flag = is_object( $language ) ? Helper::get_flag_emoji( $language ) : '';

		return ( '' !== $flag ? $flag . ' ' : '' ) . self::get( $language );
	}

	/**
	 * The stored name (Languages screen) when it differs from the shown name, else ''.
	 *
	 * @param object $language Language row.
	 * @return string
	 */
	public static function stored_note( object $language ): string {
		$stored = self::row( $language )['name'];

		return '' !== $stored && $stored !== self::get( $language ) ? $stored : '';
	}

	/**
	 * The shown name plus the differing stored name, for titles and screen readers: "allemand (Autriche) (Österreich)".
	 *
	 * @param object $language Language row.
	 * @return string Plain text.
	 */
	public static function described( object $language ): string {
		$note = self::stored_note( $language );

		/* translators: 1: language name in the admin's language, 2: the name set on the Languages screen */
		return '' !== $note ? sprintf( __( '%1$s (%2$s)', 'perflocale' ), self::get( $language ), $note ) : self::get( $language );
	}

	/**
	 * The shown name in `<bdi>`, plus the differing stored name for screen readers, escaped.
	 *
	 * @param object $language Language row.
	 * @return string HTML.
	 */
	public static function name_html( object $language ): string {
		$note = self::stored_note( $language );

		return '<bdi>' . esc_html( self::get( $language ) ) . '</bdi>'
			. ( '' !== $note ? '<span class="screen-reader-text"> (<bdi>' . esc_html( $note ) . '</bdi>)</span>' : '' );
	}

	/**
	 * Flag and full name for a Language column cell, escaped; the stored name on hover when it differs.
	 *
	 * @param object $language Language row.
	 * @return string HTML.
	 */
	public static function badge_html( object $language ): string {
		$flag = Helper::get_flag_emoji( $language );
		$note = self::stored_note( $language );

		return '<span class="perflocale-badge perflocale-badge--green perflocale-badge--name"' . ( '' !== $note ? ' title="' . esc_attr( self::described( $language ) ) . '"' : '' ) . '>'
			. ( '' !== $flag ? '<span class="perflocale-badge__flag" aria-hidden="true">' . esc_html( $flag ) . '</span> ' : '' )
			. self::name_html( $language ) . '</span>';
	}

	/**
	 * A Translations chip: the short code shown, the full name and status as title and screen-reader text.
	 *
	 * @param object $language   Language row.
	 * @param bool   $translated Whether a translation exists.
	 * @param string $href       Edit URL, or '' for no link.
	 * @param string $class      Extra class.
	 * @return string HTML.
	 */
	public static function chip_html( object $language, bool $translated, string $href = '', string $class = '' ): string {
		$name = self::described( $language );

		if ( ! $translated ) {
			/* translators: %s: language name, e.g. "German (Austria)" */
			$text = sprintf( __( '%s: not translated', 'perflocale' ), $name );
		} elseif ( '' !== $href ) {
			/* translators: %s: language name, e.g. "German (Austria)" */
			$text = sprintf( __( '%s: translated (edit)', 'perflocale' ), $name );
		} else {
			/* translators: %s: language name, e.g. "German (Austria)" */
			$text = sprintf( __( '%s: translated', 'perflocale' ), $name );
		}

		$tag   = '' !== $href ? 'a' : 'span';
		$attrs = ( '' !== $href ? ' href="' . esc_url( $href ) . '"' : '' )
			. ' class="perflocale-badge perflocale-badge--' . ( $translated ? 'green' : 'none' ) . ( '' !== $class ? ' ' . esc_attr( $class ) : '' ) . '"'
			. ' title="' . esc_attr( $text ) . '"';

		return '<' . $tag . $attrs . '><span aria-hidden="true">' . esc_html( self::get( $language, 'chip' ) ) . '</span>'
			. '<span class="screen-reader-text">' . esc_html( $text ) . '</span></' . $tag . '>';
	}

	/**
	 * The fields this class reads, as trimmed strings ('' when missing or not scalar).
	 *
	 * @param mixed $language Language row.
	 * @return array{slug: string, locale: string, name: string, native_name: string}
	 */
	private static function row( mixed $language ): array {
		// Not Scalar::str(): the post panel loads no helper class for its text.
		$vars = is_object( $language ) ? get_object_vars( $language ) : [];
		$str  = static fn( mixed $v ): string => trim( is_scalar( $v ) ? (string) $v : '' );

		return [
			'slug'        => $str( $vars['slug'] ?? null ),
			'locale'      => $str( $vars['locale'] ?? null ),
			'name'        => $str( $vars['name'] ?? null ),
			'native_name' => $str( $vars['native_name'] ?? null ),
		];
	}

	/**
	 * The intl name in the admin's language, else the stored name, the native name, the code last.
	 *
	 * @param array{slug: string, locale: string, name: string, native_name: string} $row   The language.
	 * @param string                                                                $admin Admin user's locale.
	 * @return string
	 */
	private static function full_name( array $row, string $admin ): string {
		$intl = self::intl_name( $row['slug'], $row['locale'], $admin );

		if ( '' !== $intl ) {
			return $intl;
		}

		if ( '' !== $row['name'] ) {
			return $row['name'];
		}

		return '' !== $row['native_name'] ? $row['native_name'] : Helper::format_locale_as_bcp47( '' !== $row['locale'] ? $row['locale'] : $row['slug'] );
	}

	/**
	 * ICU's name; a region only when the slug names one (de = German, de-at = German (Austria)). '' without intl or a
	 * real name: ICU echoes an unknown language or region code (me_ME, xx_YY).
	 *
	 * @param string $slug   Language slug.
	 * @param string $locale WordPress locale.
	 * @param string $admin  Admin user's locale.
	 * @return string
	 */
	private static function intl_name( string $slug, string $locale, string $admin ): string {
		if ( ! class_exists( '\\Locale' ) ) {
			return '';
		}

		$tag     = Helper::format_locale_as_bcp47( '' !== $locale ? $locale : $slug );
		$display = Helper::format_locale_as_bcp47( $admin );

		// ICU reads an empty tag as its default locale (English).
		if ( '' === $tag ) {
			return '';
		}

		$primary = (string) \Locale::getPrimaryLanguage( $tag );
		$known   = '' !== $primary ? (string) \Locale::getDisplayLanguage( $primary, $display ) : '';

		if ( '' === $known || 0 === strcasecmp( $known, $primary ) ) {
			return '';
		}

		if ( ! str_contains( $slug, '-' ) ) {
			$script = (string) \Locale::getScript( $tag );
			$tag    = '' !== $script ? $primary . '-' . $script : $primary;
		} else {
			$region = (string) \Locale::getRegion( $tag );

			if ( '' !== $region && 0 === strcasecmp( (string) \Locale::getDisplayRegion( $tag, $display ), $region ) ) {
				return '';
			}
		}

		$name = (string) \Locale::getDisplayName( $tag, $display );

		return '' !== $name && 0 !== strcasecmp( $name, $tag ) ? $name : '';
	}
}
