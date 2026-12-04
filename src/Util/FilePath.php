<?php
/**
 * Server path rules that hold on every OS.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Absolute vs relative, and folder containment, for POSIX and Windows paths; string checks only, no filesystem call.
 * Cold: loaded by a literal require where a path is decided.
 *
 * @since 1.0.8.1
 * @internal
 */
final class FilePath {

	/**
	 * Whether '\' separates folders on this server (Windows only); null until backslash_separates() first runs. Tests set it to
	 * run the other OS's rule.
	 *
	 * @var bool|null
	 */
	private static ?bool $backslash = null;

	/**
	 * Whether a portable path (stored or exported, from any OS) is absolute: /x, \x, C:\x, C:/x, \\server\share or
	 * //server/share. Core's path_is_absolute() refuses C:/x and calls realpath().
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_absolute( string $path ): bool {
		return 1 === preg_match( '~\A(?:[A-Za-z]:)?[/\\\\]~', $path );
	}

	/**
	 * Whether a path on this server's disk is absolute: is_absolute() on Windows, a leading '/' elsewhere.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_local_absolute( string $path ): bool {
		return self::backslash_separates() ? self::is_absolute( $path ) : str_starts_with( $path, '/' );
	}

	/**
	 * A stored or exported path for comparisons (never stored): core's wp_normalize_path() rule on every OS ('/'
	 * separators, no repeated '/' after the first character, upper-case drive letter).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function portable( string $path ): string {
		$path = (string) preg_replace( '~(?<=.)/+~', '/', str_replace( '\\', '/', $path ) );

		return ':' === substr( $path, 1, 1 ) ? ucfirst( $path ) : $path;
	}

	/**
	 * A path on this server's disk for comparisons: portable() on Windows; elsewhere '\' is part of a name and only
	 * repeated '/' collapse.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function local( string $path ): string {
		return self::backslash_separates() ? self::portable( $path ) : (string) preg_replace( '~(?<=.)/+~', '/', $path );
	}

	/**
	 * The part of a path below a folder, with '/' separators; null when the path is not inside it.
	 *
	 * @param string $path  Path.
	 * @param string $dir   Folder, with or without a trailing separator.
	 * @param bool   $local Both on this server's disk (local()); else portable().
	 * @return string|null
	 */
	public static function relative( string $path, string $dir, bool $local = false ): ?string {
		$dir  = rtrim( $local ? self::local( $dir ) : self::portable( $dir ), '/' ) . '/';
		$path = $local ? self::local( $path ) : self::portable( $path );

		return str_starts_with( $path, $dir ) && strlen( $path ) > strlen( $dir ) ? substr( $path, strlen( $dir ) ) : null;
	}

	/**
	 * Whether '\' separates folders on this server.
	 *
	 * @return bool
	 */
	public static function backslash_separates(): bool {
		return self::$backslash ??= '\\' === DIRECTORY_SEPARATOR;
	}
}
