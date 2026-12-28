<?php
/**
 * A language's own opening and closing quote marks.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the marks wptexturize() uses from the core language pack file. Never through gettext or its loaded entries:
 * both can hold a translator's text, and the marks go into values that translator must not control.
 *
 * Loaded only when UntrustedTranslation::quotes() has a quote to replace.
 *
 * @since 1.0.8.3
 */
final class QuoteMarks {

	/** For a language without a pack, or whose pack holds no usable mark. */
	private const FALLBACK = [ '“', '”' ];

	/** Core's texts and contexts (wptexturize()): opening, closing. */
	private const KEYS = [
		[ '&#8220;', 'opening curly double quote' ],
		[ '&#8221;', 'closing curly double quote' ],
	];

	/**
	 * Marks per locale, for this request.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private static array $marks = [];

	/**
	 * The marks of a language.
	 *
	 * @param int $language_id Language id; 0 when unknown.
	 * @return array{0: string, 1: string} Opening, closing: plain characters, never `"` or markup.
	 */
	public static function of( int $language_id ): array {
		$plugin   = Plugin::get_instance();
		$repo     = $language_id > 0 && $plugin->has( 'lang_repo' ) ? $plugin->get( 'lang_repo' ) : null;
		$language = $repo instanceof LanguageRepository ? $repo->find( $language_id ) : null;
		$locale   = $language->locale ?? '';

		return self::of_locale( is_string( $locale ) ? $locale : '' );
	}

	/**
	 * The marks of a locale.
	 *
	 * @param string $locale WordPress locale.
	 * @return array{0: string, 1: string}
	 */
	public static function of_locale( string $locale ): array {
		// The name becomes a file path.
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $locale ) ) {
			return self::FALLBACK;
		}

		return self::$marks[ $locale ] ??= self::usable( self::read( $locale ) );
	}

	/**
	 * The pack's two texts as stored; '' for one it lacks.
	 *
	 * @param string $locale A checked locale.
	 * @return array{0: string, 1: string}
	 */
	private static function read( string $locale ): array {
		$base = WP_LANG_DIR . '/' . $locale;
		$out  = [ '', '' ];

		// WordPress 6.5+; before it, core's MO class.
		if ( class_exists( \WP_Translation_File::class ) ) {
			$path = is_readable( $base . '.l10n.php' ) ? $base . '.l10n.php' : $base . '.mo';
			$file = \WP_Translation_File::create( $path );

			if ( false === $file ) {
				return $out;
			}

			foreach ( self::KEYS as $i => [ $text, $context ] ) {
				$out[ $i ] = (string) $file->translate( $context . "\x04" . $text );
			}

			return $out;
		}

		if ( ! is_readable( $base . '.mo' ) ) {
			return $out;
		}

		$mo = new \MO();
		$mo->import_from_file( $base . '.mo' );

		foreach ( self::KEYS as $i => [ $text, $context ] ) {
			// Not translate(): it answers a missing entry with the text itself.
			$asked     = new \Translation_Entry(
				[
					'singular' => $text,
					'context'  => $context,
				]
			);
			$entry     = $mo->translate_entry( $asked );
			$texts     = $entry ? $entry->translations : null;
			$out[ $i ] = \PerfLocale\Util\Scalar::str( is_array( $texts ) ? $texts[0] ?? '' : '' );
		}

		return $out;
	}

	/**
	 * Both marks decoded, or the fallback pair when either is not one quotation or bracket character beyond ASCII with
	 * at most a space on each side (the Hebrew pack holds `&quot;`).
	 *
	 * @param array{0: string, 1: string} $marks As read().
	 * @return array{0: string, 1: string}
	 */
	private static function usable( array $marks ): array {
		foreach ( $marks as $i => $mark ) {
			$marks[ $i ] = html_entity_decode( $mark, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( 1 !== preg_match( '/^\p{Zs}?(?![\x00-\x7F])[\p{Pi}\p{Pf}\p{Ps}\p{Pe}]\p{Zs}?$/Du', $marks[ $i ] ) ) {
				return self::FALLBACK;
			}
		}

		return $marks;
	}
}
