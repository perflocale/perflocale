<?php
/**
 * Checks a GeoIP database file before its path is saved or imported.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router\Geo;

use PerfLocale\Router\GeoDatabaseSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../GeoDatabaseSource.php';
require_once __DIR__ . '/MmdbReader.php';

/**
 * The settings field's path and file checks plus the content: metadata, a country database type, one test lookup.
 * Reads the end of the file and a few nodes only. Loaded by the settings save, the import and Site Health.
 *
 * @since 1.0.8.1
 */
final class GeoFileCheck {

	/**
	 * Per stored value that passed check(): [whether the file was needed, the file's state then].
	 *
	 * @var array<string, array{0: bool, 1: string}>
	 */
	private static array $checked = [];

	/**
	 * Stored values the locked write refused: value => refused (never checked) or changed.
	 *
	 * @var array<string, string>
	 */
	private static array $refused = [];

	/**
	 * Why a path may not be stored, and the form to store: ['', stored] when it may; else refused, missing, unreadable,
	 * invalid, wrong_type or changed. A save ($need_file false) may name a file it cannot read yet (unreadable), never a
	 * missing one.
	 *
	 * @param string $setting   Typed or imported path; over 1,024 bytes as given is refused, else checked in its shown() form.
	 * @param bool   $need_file Whether the file must exist and pass (import).
	 * @return array{0: string, 1: string}
	 */
	public static function check( string $setting, bool $need_file ): array {
		if ( strlen( $setting ) > 1024 ) {
			return [ 'refused', '' ];
		}

		$setting          = GeoDatabaseSource::shown( trim( $setting ) );
		[ $code, $state ] = self::inspect( $setting );

		if ( ! self::passes( $code, $need_file ) ) {
			return [ $code, '' ];
		}

		$stored                   = GeoDatabaseSource::storable( $setting );
		self::$checked[ $stored ] = [ $need_file, $state ];
		unset( self::$refused[ $stored ] );

		return [ '', $stored ];
	}

	/**
	 * Run inside the settings lock before each write attempt: a new path is written only when check() passed it and
	 * its file is still the one checked; else it is left out (the stored path stays) and refused() names why.
	 *
	 * @param array<string, mixed> $applied Values to merge onto the row.
	 * @param array<string, mixed> $current The row.
	 * @return array<string, mixed>
	 */
	public static function at_write( array $applied, array $current ): array {
		$value = $applied['geo_database_path'] ?? '';

		if ( ! is_string( $value ) || '' === $value || $value === ( $current['geo_database_path'] ?? '' ) ) {
			return $applied;
		}

		$seen = self::$checked[ $value ] ?? null;
		$now  = null === $seen ? null : self::inspect( $value );

		if ( null !== $seen && null !== $now && $now[1] === $seen[1] && self::passes( $now[0], $seen[0] ) ) {
			unset( self::$refused[ $value ] );
			return $applied;
		}

		self::$refused[ $value ] = null === $seen ? 'refused' : 'changed';
		unset( $applied['geo_database_path'] );

		return $applied;
	}

	/**
	 * Why the last locked write left out this stored value: refused, changed, or ''.
	 *
	 * @param string $stored Value check() returned.
	 * @return string
	 */
	public static function refused( string $stored ): string {
		return self::$refused[ $stored ] ?? '';
	}

	/**
	 * Content of an open file: '' when it names a country database and one test lookup finds a code, else invalid or
	 * wrong_type.
	 *
	 * @param MmdbReader|null $reader Reader; null when the file did not open as a MaxMind DB.
	 * @return string
	 */
	public static function content( ?MmdbReader $reader ): string {
		if ( null === $reader ) {
			return 'invalid';
		}

		$path = GeoDatabaseSource::field_path( $reader->metadata()['type'] );

		try {
			$has = [] === $path ? false : $reader->has_codes( $path );
		} catch ( \Throwable $e ) {
			$has = null;
		}

		return null === $has ? 'invalid' : ( $has ? '' : 'wrong_type' );
	}

	/**
	 * Whether a code lets the path be stored.
	 *
	 * @param string $code      inspect() code.
	 * @param bool   $need_file Whether the file must exist and pass.
	 * @return bool
	 */
	private static function passes( string $code, bool $need_file ): bool {
		return '' === $code || ( ! $need_file && 'unreadable' === $code );
	}

	/**
	 * The field's path checks, the file checks of a lookup, then the content: [code, state of the file found].
	 *
	 * @param string $setting Trimmed path.
	 * @return array{0: string, 1: string}
	 */
	private static function inspect( string $setting ): array {
		// Resolved and read afresh: PHP's realpath and stat caches would repeat an earlier answer.
		clearstatcache( true );

		if ( '' === $setting || ! GeoDatabaseSource::allowed_setting( $setting ) ) {
			return [ 'refused', '' ];
		}

		[ $real, $code, , $file ] = GeoDatabaseSource::examine( GeoDatabaseSource::absolute( $setting ) );

		if ( null === $real ) {
			return [ $code, $code . '|' . self::identity( $file ) ];
		}

		$state = self::identity( $real );
		$code  = self::content( GeoDatabaseSource::read( $real ) );
		clearstatcache( true );

		return $state === self::identity( $real ) && @realpath( $real ) === $real ? [ $code, $state ] : [ 'changed', '' ]; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false when gone.
	}

	/**
	 * A file's path, device, inode, size and times; '' when there is none.
	 *
	 * @param string $path Real path or ''.
	 * @return string
	 */
	private static function identity( string $path ): string {
		$stat = '' === $path ? false : @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false when gone.

		return is_array( $stat ) ? implode( ':', [ $path, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'] ] ) : '';
	}
}
