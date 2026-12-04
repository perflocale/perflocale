<?php
/**
 * Strip absolute filesystem paths from text that will be stored or displayed.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one path-redaction rule for stored or shown PHP error text.
 *
 * WP_CONTENT_DIR becomes `<content>/`, ABSPATH `<wp>/`, any other absolute path ending in a file extension
 * `<path>/<file>` (the file name is actionable). POSIX and Windows paths (C:\ or C:/, \\server\share or //server/share),
 * either separator. POSIX names may hold single spaces (a symlinked plugin's real path does); Windows folder names any
 * character Windows allows, e.g. "Program Files (x86)".
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
final class PathRedactor {

	/** One folder or file name; single spaces allowed. */
	private const NAME = '[a-zA-Z0-9._-]+(?: [a-zA-Z0-9._-]+)*';

	/** One Windows folder name: anything but a separator, a character Windows refuses or a control character. */
	private const WIN_DIR = '[^\\\\/:*?"<>|\x00-\x1F]++';

	/**
	 * Redact absolute paths.
	 *
	 * @param string $message Raw exception/error message.
	 * @return string
	 */
	public static function redact( string $message ): string {
		if ( $message === '' ) {
			return $message;
		}

		// Longest prefix first: ABSPATH is usually a prefix of WP_CONTENT_DIR.
		$prefixes = [
			rtrim( (string) WP_CONTENT_DIR, '/\\' ) => '<content>/',
			rtrim( (string) ABSPATH, '/\\' )        => '<wp>/',
		];
		uksort( $prefixes, static fn( string $a, string $b ): int => strlen( $b ) - strlen( $a ) );

		foreach ( $prefixes as $prefix => $placeholder ) {
			if ( '' === $prefix ) {
				continue;
			}

			// Each separator as '/' or '\'; a drive letter in either case.
			$parts   = preg_split( '~[\\\\/]+~', $prefix );
			$pattern = implode( '[\\\\/]+', array_map( static fn( string $part ): string => preg_quote( $part, '~' ), false === $parts ? [] : $parts ) );
			$pattern = 1 === preg_match( '~\A[A-Za-z]:~', $prefix ) ? '[' . strtoupper( $prefix[0] ) . strtolower( $prefix[0] ) . ']' . substr( $pattern, 1 ) : $pattern;
			$message = (string) preg_replace( '~' . $pattern . '[\\\\/]+~', $placeholder, $message );
		}

		// Paths outside both prefixes, drive and share forms before POSIX (C:/x would read as /x). The leading boundary
		// skips paths rewritten above; {0,30} bounds backtracking; a share needs a boundary other than ':' (a URL's '//').
		$name    = self::NAME;
		$dir     = self::WIN_DIR;
		$message = preg_replace_callback(
			[
				'#(^|[\s\'",;:()\[\]])[A-Za-z]:[\\\\/](?:' . $dir . '[\\\\/]){0,30}(' . $name . '\.[a-zA-Z0-9]{1,8})#',
				'#(^|[\s\'",;()\[\]])(?:\\\\\\\\|//)(?:' . $dir . '[\\\\/]){1,30}(' . $name . '\.[a-zA-Z0-9]{1,8})#',
				'#(^|[\s\'",;:()\[\]])/(?:' . $name . '/){1,30}(' . $name . '\.[a-zA-Z0-9]{1,8})#',
			],
			static fn( array $m ): string => $m[1] . '<path>/' . $m[2],
			$message
		);

		return is_string( $message ) ? $message : '';
	}
}
