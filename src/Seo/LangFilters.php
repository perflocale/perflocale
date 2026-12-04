<?php
/**
 * The html lang and og:locale:alternate filters.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Util\FilterReturn;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs perflocale/seo/html_lang and perflocale/seo/og_locale_alternates; required only when one is hooked.
 *
 * @since 1.0.8.1
 * @internal
 */
final class LangFilters {

	/**
	 * The lang tag after perflocale/seo/html_lang; null keeps WordPress's own attributes.
	 *
	 * @param string $lang    BCP 47 tag PerfLocale would print.
	 * @param object $current Current language row.
	 * @return string|null
	 */
	public static function html_lang( string $lang, object $current ): ?string {
		/**
		 * The lang attribute PerfLocale puts on <html>; return false to keep WordPress's own attributes.
		 *
		 * @hook perflocale/seo/html_lang
		 * @since 1.0.8.1
		 * @param string $lang   BCP 47 tag, e.g. "de-DE".
		 * @param string $slug   Current language slug.
		 * @param string $locale Current language locale, e.g. "de_DE".
		 * @return string|false
		 */
		return self::lang( apply_filters( 'perflocale/seo/html_lang', $lang, Scalar::str( $current->slug ?? '' ), Scalar::str( $current->locale ?? '' ) ), $lang );
	}

	/**
	 * The og:locale:alternate locales after perflocale/seo/og_locale_alternates.
	 *
	 * @param array<int, string> $locales Locales of the page's other translations.
	 * @return array<int, string>
	 */
	public static function og_alternates( array $locales ): array {
		$router = \PerfLocale\Plugin::get_instance()->has( 'router' ) ? \PerfLocale\Plugin::get_instance()->get( 'router' ) : null;
		$slug   = is_object( $router ) && method_exists( $router, 'get_current_slug' ) ? Scalar::str( $router->get_current_slug() ) : '';

		/**
		 * The og:locale:alternate locales of the current page; return [] to print none.
		 *
		 * @hook perflocale/seo/og_locale_alternates
		 * @since 1.0.8.1
		 * @param string[] $locales Locales of the page's other translations, e.g. [ "fr_FR" ].
		 * @param string   $slug    Current language slug.
		 * @return string[]
		 */
		return self::locales( apply_filters( 'perflocale/seo/og_locale_alternates', $locales, $slug ), $locales );
	}

	/**
	 * A filtered lang: false, a BCP 47 tag, or reported and the unfiltered tag.
	 *
	 * @param mixed  $filtered Filter result.
	 * @param string $lang     Unfiltered tag.
	 * @return string|null
	 */
	private static function lang( mixed $filtered, string $lang ): ?string {
		if ( false === $filtered ) {
			return null;
		}

		return is_string( $filtered ) && 1 === preg_match( '/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8}){0,7}$/', $filtered ) ? $filtered : FilterReturn::rejected( 'perflocale/seo/html_lang', $filtered, $lang );
	}

	/**
	 * A filtered locale list: every item a locale, else reported and the unfiltered list.
	 *
	 * @param mixed              $filtered Filter result.
	 * @param array<int, string> $locales  Unfiltered locales.
	 * @return array<int, string>
	 */
	private static function locales( mixed $filtered, array $locales ): array {
		if ( ! is_array( $filtered ) ) {
			return FilterReturn::rejected( 'perflocale/seo/og_locale_alternates', $filtered, $locales );
		}

		$out = [];

		foreach ( $filtered as $locale ) {
			if ( ! is_string( $locale ) || 1 !== preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,3}$/', $locale ) ) {
				return FilterReturn::rejected( 'perflocale/seo/og_locale_alternates', $filtered, $locales );
			}

			$out[ $locale ] = $locale;
		}

		return array_values( $out );
	}
}
