<?php
/**
 * The random content base the current blog's rewrite rules need (WordPress 7.2+).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Database\OptionRead;
use PerfLocale\Database\Readback;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the base as an admin flush in the site language would, without switching any locale: the custom base, or core's
 * word from the site locale's core file. A read that fails is 'failed', never a guess (the store is then refused).
 * No PerfLocale filter or setting: core's wp_random_base option and wp_is_random_content_redirect_enabled() control it, per blog.
 */
final class SiteBase {

	/**
	 * The translation key of core's default base (class-wp-rewrite.php get_random_base()).
	 */
	private const KEY = "random content permalink base\4random";

	/**
	 * The language file word() tried last.
	 *
	 * @var string
	 */
	private static string $file = '';

	/**
	 * The base for the current blog.
	 *
	 * @return array{kind: 'not_needed'|'custom'|'word'|'failed', value: string} For 'failed' the value names the failed read: option:<name> or file:<path>.
	 */
	public static function resolve(): array {
		if ( ! self::needed() ) {
			return [
				'kind'  => 'not_needed',
				'value' => '',
			];
		}

		// As WP_Rewrite::init() reads it for this blog; false is absent or a failed read, told apart past the caches.
		$custom = get_option( 'wp_random_base' );

		if ( false === $custom && OptionRead::of( 'wp_random_base' )->failed ) {
			return self::failed( 'option:wp_random_base' );
		}

		if ( is_string( $custom ) && '' !== $custom ) {
			return [
				'kind'  => 'custom',
				'value' => $custom,
			];
		}

		$locale = self::site_locale();

		if ( null === $locale ) {
			return self::failed( 'option:WPLANG' );
		}

		$word = self::word( $locale );

		return null === $word ? self::failed( 'file:' . self::$file ) : [
			'kind'  => 'word',
			'value' => $word,
		];
	}

	/**
	 * Whether this core and site need a random content base (no read).
	 *
	 * @return bool
	 */
	public static function needed(): bool {
		global $wp_rewrite;

		return $wp_rewrite instanceof \WP_Rewrite && method_exists( $wp_rewrite, 'get_random_base' ) && property_exists( $wp_rewrite, 'random_base' )
			&& function_exists( 'wp_is_random_content_redirect_enabled' ) && wp_is_random_content_redirect_enabled();
	}

	/**
	 * Core's word in $locale from the file load_textdomain() would load; null when that file exists but cannot be used.
	 *
	 * @param string $locale Site locale.
	 * @return string|null
	 */
	private static function word( string $locale ): ?string {
		if ( 0 !== validate_file( $locale ) ) {
			return 'random';
		}

		$mofile = apply_filters( 'load_textdomain_mofile', WP_LANG_DIR . '/' . $locale . '.mo', 'default' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, as load_textdomain() applies it.
		$mofile = is_string( $mofile ) ? $mofile : '';
		$format = apply_filters( 'translation_file_format', 'php', 'default' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, as load_textdomain() applies it.
		$files  = 'mo' === $format ? [ $mofile ] : [ substr_replace( $mofile, '.l10n.php', -3 ), $mofile ];

		foreach ( $files as $file ) {
			$file = apply_filters( 'load_translation_file', $file, 'default', $locale ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, as load_textdomain() applies it.

			if ( ! is_string( $file ) || '' === $file || ! file_exists( $file ) ) {
				continue;
			}

			// The first file that exists decides, as in load_textdomain(); one that cannot be used is not "no entry".
			self::$file = $file;

			return self::from_file( $file );
		}

		return 'random';
	}

	/**
	 * The entry from one existing file: the word, 'random' when the file is complete and has none, null when unusable.
	 *
	 * @param string $file Translation file.
	 * @return string|null
	 */
	private static function from_file( string $file ): ?string {
		if ( ! is_readable( $file ) || ( str_ends_with( $file, '.mo' ) && ! self::mo_complete( $file ) ) ) {
			return null;
		}

		try {
			$tr   = \WP_Translation_File::create( $file );
			$word = $tr instanceof \WP_Translation_File ? $tr->translate( self::KEY ) : false;
		} catch ( \Throwable $e ) {
			return null;
		}

		// Errors are set by the lazy parse, so only after translate().
		if ( ! $tr instanceof \WP_Translation_File || null !== $tr->error() ) {
			return null;
		}

		return is_string( $word ) && '' !== $word ? $word : 'random';
	}

	/**
	 * Whether every string of a .mo file lies inside it: core's parser reads past the end without an error.
	 *
	 * @param string $file .mo file.
	 * @return bool
	 */
	private static function mo_complete( string $file ): bool {
		$h = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a bounded read of a local language file.

		if ( false === $h ) {
			return false;
		}

		try {
			// The open file's size: filesize() can return a stale stat cache (PHP 8.1 keeps it across copy()).
			$stat = fstat( $h );
			$size = is_array( $stat ) ? $stat['size'] : false;

			if ( ! is_int( $size ) ) {
				return false;
			}

			$head  = fread( $h, 28 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = is_string( $head ) && 28 === strlen( $head ) ? substr( $head, 0, 4 ) : '';
			$end   = "\xde\x12\x04\x95" === $magic ? 'V' : ( "\x95\x04\x12\xde" === $magic ? 'N' : '' );

			if ( '' === $end ) {
				return false;
			}

			$n = self::u32( $head, 8, $end );
			$o = self::u32( $head, 12, $end );
			$t = self::u32( $head, 16, $end );

			if ( $n > intdiv( $size, 16 ) || $o + 8 * $n > $size || $t + 8 * $n > $size ) {
				return false;
			}

			foreach ( [ $o, $t ] as $table ) {
				if ( 0 !== fseek( $h, $table ) ) {
					return false;
				}

				$rows = $n > 0 ? fread( $h, 8 * $n ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				if ( ! is_string( $rows ) || strlen( $rows ) !== 8 * $n ) {
					return false;
				}

				for ( $i = 0; $i < $n; $i++ ) {
					if ( self::u32( $rows, 8 * $i + 4, $end ) + self::u32( $rows, 8 * $i, $end ) > $size ) {
						return false;
					}
				}
			}

			return true;
		} finally {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * An unsigned 32-bit integer at $at ('V' little-endian, 'N' big-endian).
	 *
	 * @param string $bytes Bytes.
	 * @param int    $at    Offset.
	 * @param string $end   'V' or 'N'.
	 * @return int
	 */
	private static function u32( string $bytes, int $at, string $end ): int {
		$v = unpack( $end, $bytes, $at );

		return is_array( $v ) && is_int( $v[1] ?? null ) ? $v[1] : PHP_INT_MAX;
	}

	/**
	 * The site locale as get_locale() finds it before the locale filter; null when a stored setting could not be read.
	 *
	 * @return string|null
	 */
	private static function site_locale(): ?string {
		global $wpdb;

		$locale = $GLOBALS['wp_local_package'] ?? '';

		if ( defined( 'WPLANG' ) ) {
			$locale = WPLANG;
		}

		// Past the caches, so a failed read is told apart from an absent row (CODING-RULES A).
		$read = OptionRead::of( 'WPLANG' );

		if ( $read->failed ) {
			return null;
		}

		$db = $read->bytes;

		if ( null === $db && is_multisite() ) {
			$sql  = $wpdb instanceof \wpdb ? $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s AND site_id = %d LIMIT 1', $wpdb->sitemeta, 'WPLANG', get_current_network_id() ) : null;
			$rows = $wpdb instanceof \wpdb ? Readback::select( $wpdb, is_string( $sql ) ? $sql : null ) : null;

			if ( null === $rows ) {
				return null;
			}

			$db = $rows[0]['meta_value'] ?? null;
		}

		if ( null !== $db ) {
			$locale = $db;
		}

		return is_string( $locale ) && '' !== $locale ? $locale : 'en_US';
	}

	/**
	 * A failed resolve; the value says which read failed (Site Health shows it).
	 *
	 * @param string $why What could not be read.
	 * @return array{kind: 'failed', value: string}
	 */
	private static function failed( string $why ): array {
		return [
			'kind'  => 'failed',
			'value' => $why,
		];
	}
}
