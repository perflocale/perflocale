<?php
/**
 * Country code from a GeoIP database file (.mmdb) on this server.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Concurrency\Breaker;
use PerfLocale\Router\Geo\MmdbReader;
use PerfLocale\Settings;
use PerfLocale\Util\FilePath;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../Util/FilePath.php';

/**
 * The `local_mmdb` geo provider: path checks, the open file per blog and request, lookups. Loaded by GeoRedirect on a
 * cache-miss lookup with this provider, and by the settings screen and Site Health.
 *
 * @since 1.0.8.1
 */
final class GeoDatabaseSource {

	public const ID = 'local_mmdb';

	public const BREAKER = 'geo_local_mmdb';

	/** Days after the file's build date that Site Health and the screen call it old. */
	public const STALE_DAYS = 35;

	/**
	 * Per blog: [reader or null, field path, status code, path shown to admins, metadata, real path of an existing file].
	 *
	 * @var array<int, array{0: MmdbReader|null, 1: list<string>, 2: string, 3: string, 4: array{type: string, epoch: int, ip_version: int}, 5: string}>
	 */
	private static array $open = [];

	/**
	 * Country code for a visitor IP: '' when the file lists none, null when it cannot be read or the breaker is open.
	 * Only file errors count toward the breaker.
	 *
	 * @param Settings $settings Plugin settings.
	 * @param string   $ip       Visitor IP.
	 * @return string|null
	 */
	public static function lookup( Settings $settings, string $ip ): ?string {
		self::breaker_profile();

		if ( Breaker::is_open( self::BREAKER ) ) {
			return null;
		}

		[ $reader, $path ] = self::open( $settings );

		try {
			$code = null === $reader ? null : $reader->country( $ip, $path );
		} catch ( \Throwable $e ) {
			$code = null;
		}

		if ( null === $code ) {
			Breaker::record_failure( self::BREAKER, 'database_file' );
			return null;
		}

		Breaker::record_success( self::BREAKER );

		return $code;
	}

	/**
	 * The file's state for the settings screen and Site Health; reads the file, never at boot.
	 *
	 * @param Settings $settings Plugin settings.
	 * @return array{code: string, path: string, type: string, epoch: int, ip_version: int, public: bool}
	 */
	public static function status( Settings $settings ): array {
		[ $reader, $path, $code, $shown, $meta, $file ] = self::open( $settings );

		if ( null !== $reader ) {
			require_once __DIR__ . '/Geo/GeoFileCheck.php';
			$code = Geo\GeoFileCheck::content( $reader );
			$code = '' === $code ? 'ok' : $code;
		}

		if ( 'ok' === $code && $meta['epoch'] < time() - self::STALE_DAYS * DAY_IN_SECONDS ) {
			$code = 'old';
		}

		return [
			'code'       => $code,
			'path'       => $shown,
			'type'       => $meta['type'],
			'epoch'      => $meta['epoch'],
			'ip_version' => $meta['ip_version'],
			'public'     => '' !== $file && self::reachable( $file ),
		];
	}

	/**
	 * Whether a typed path may be saved: '' (no file), or a .mmdb path anywhere on the server whose resolved name, as
	 * far as it exists, still ends in .mmdb. Relative paths are read from wp-content. Lookups check the file again.
	 *
	 * @param string $path Setting value.
	 * @return bool
	 */
	public static function allowed_setting( string $path ): bool {
		if ( '' === $path ) {
			return true;
		}

		if ( ! self::syntax_ok( $path ) ) {
			return false;
		}

		$abs = self::absolute( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false outside open_basedir or when missing.
		$real = @realpath( $abs );
		$dir  = is_string( $real ) ? false : @realpath( dirname( $abs ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$abs  = is_string( $real ) ? $real : ( is_string( $dir ) ? $dir . DIRECTORY_SEPARATOR . basename( $abs ) : $abs );

		return self::mmdb_name( $abs ) && ! self::unc( $abs );
	}

	/**
	 * Whether visitors may download the file: inside the WordPress or wp-content folder. True when it cannot be proven
	 * outside (a path or folder that does not resolve).
	 *
	 * @param string $path Full path.
	 * @return bool
	 */
	public static function reachable( string $path ): bool {
		$real = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false outside open_basedir or when gone.

		if ( ! is_string( $real ) ) {
			return true;
		}

		foreach ( [ ABSPATH, WP_CONTENT_DIR ] as $root ) {
			$root = self::real_root( $root );

			if ( null === $root || str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The form to store, in its shown() form: relative to wp-content when the file's folder is inside it, else the full
	 * path.
	 *
	 * @param string $path Setting value that passed syntax_refusal().
	 * @return string
	 */
	public static function storable( string $path ): string {
		$path    = self::shown( $path );
		$content = self::real_root( WP_CONTENT_DIR );

		if ( '' === $path || null === $content || ! FilePath::is_local_absolute( $path ) ) {
			return $path;
		}

		$dir = @realpath( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false outside open_basedir.

		if ( ! is_string( $dir ) ) {
			return $path;
		}

		$below = FilePath::local( $dir ) === FilePath::local( $content ) ? '' : FilePath::relative( $dir, $content, true );

		return null === $below ? $path : ltrim( $below . '/' . basename( $path ), '/' );
	}

	/**
	 * A path with '\' as '/' where it separates folders (Windows); elsewhere '\' is a name character. Other bytes are kept
	 * (a stored row reads back byte for byte).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function shown( string $path ): string {
		return FilePath::backslash_separates() ? str_replace( '\\', '/', $path ) : $path;
	}

	/**
	 * The setting as a full path for the field, in its shown() form: a stored path relative to wp-content gets the
	 * wp-content folder in front.
	 *
	 * @param string $setting Stored setting.
	 * @return string
	 */
	public static function full( string $setting ): string {
		return '' === $setting ? '' : self::shown( self::absolute( $setting ) );
	}

	/**
	 * A path made absolute: a relative one is read from wp-content. A string step only.
	 *
	 * @internal Also GeoFileCheck.
	 * @param string $path Path.
	 * @return string
	 */
	public static function absolute( string $path ): string {
		return FilePath::is_local_absolute( $path ) ? $path : rtrim( WP_CONTENT_DIR, '/\\' ) . '/' . $path;
	}

	/**
	 * The reader for this blog, opened once per request: [reader or null, field path, status code, shown path, metadata,
	 * real path of an existing file or ''].
	 *
	 * @param Settings $settings Plugin settings.
	 * @return array{0: MmdbReader|null, 1: list<string>, 2: string, 3: string, 4: array{type: string, epoch: int, ip_version: int}, 5: string}
	 */
	private static function open( Settings $settings ): array {
		$blog = get_current_blog_id();

		if ( isset( self::$open[ $blog ] ) ) {
			return self::$open[ $blog ];
		}

		[ $real, $code, $shown, $file ] = self::locate( $settings );
		$reader                         = null;
		$path                           = [];
		$meta                           = [
			'type'       => '',
			'epoch'      => 0,
			'ip_version' => 0,
		];

		if ( null !== $real ) {
			$reader = self::read( $real );

			// Resolved again after the open: a folder swapped for a link meanwhile is refused.
			if ( null !== $reader && @realpath( $real ) !== $real ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false when gone.
				$reader = null;
			}

			$code = null === $reader ? 'invalid' : 'ok';
		}

		if ( null !== $reader ) {
			$meta = $reader->metadata();
			$path = self::field_path( $meta['type'] );

			if ( [] === $path ) {
				$reader = null;
				$code   = 'wrong_type';
			}
		}

		self::$open[ $blog ] = [ $reader, $path, $code, $shown, $meta, $file ];

		return self::$open[ $blog ];
	}

	/**
	 * Open a checked real path; null when the reader refuses the file or throws on it (a crafted file is a file error).
	 *
	 * @internal Also GeoFileCheck.
	 * @param string $real Real path from examine().
	 * @return MmdbReader|null
	 */
	public static function read( string $real ): ?MmdbReader {
		require_once __DIR__ . '/Geo/MmdbReader.php';

		try {
			return MmdbReader::open( $real );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The checked real path of the file, or null with the reason: empty, refused, missing, unreadable or invalid; then the
	 * shown path and the real path of an existing regular file ('' when there is none).
	 *
	 * @param Settings $settings Plugin settings.
	 * @return array{0: string|null, 1: string, 2: string, 3: string}
	 */
	private static function locate( Settings $settings ): array {
		$path = self::shown( self::saved( $settings->get( 'geo_database_path', '' ) ) );

		// Made absolute before the filter: a pure string step, the checks follow on the final value.
		if ( '' !== $path && self::syntax_ok( $path ) ) {
			$path = self::absolute( $path );
		}

		if ( has_filter( 'perflocale/geo/database_path' ) ) {
			/**
			 * Path of the .mmdb file the GeoIP database provider reads; the result is checked like the setting.
			 *
			 * @hook perflocale/geo/database_path
			 * @since 1.0.8.1
			 * @param string $path    Absolute path from the setting; '' when none is set.
			 * @param int    $blog_id Current blog id.
			 */
			$path = self::filtered_path( apply_filters( 'perflocale/geo/database_path', $path, get_current_blog_id() ), $path );

			if ( self::syntax_ok( $path ) ) {
				$path = self::absolute( $path );
			}
		}

		// No path set: no file is opened, and none is looked for in a default place.
		if ( '' === $path ) {
			return [ null, 'empty', '', '' ];
		}

		return self::examine( $path );
	}

	/**
	 * The saved path as lookups read it: trimmed; a row over 1,024 bytes as stored stays whole, so the checks refuse it.
	 *
	 * @internal Also Site Health.
	 * @param mixed $raw Stored geo_database_path.
	 * @return string
	 */
	public static function saved( mixed $raw ): string {
		return ! is_string( $raw ) ? '' : ( strlen( $raw ) > 1024 ? $raw : trim( $raw ) );
	}

	/**
	 * The file checks of locate() on an absolute path: [real path or null, status code ('' when usable), shown path,
	 * real path of an existing file or ''].
	 *
	 * @internal Also GeoFileCheck.
	 * @param string $path Absolute path.
	 * @return array{0: string|null, 1: string, 2: string, 3: string}
	 */
	public static function examine( string $path ): array {
		$shown = self::shown( $path );

		if ( ! self::syntax_ok( $path ) ) {
			return [ null, 'refused', $shown, '' ];
		}

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir warns; false is the answer.
		$real = @realpath( $path );

		if ( ! is_string( $real ) ) {
			return [ null, 'missing', $shown, '' ];
		}

		// Only the resolved name counts: a link named x.mmdb that leads to another kind of file or to a share is refused.
		if ( ! self::mmdb_name( $real ) || self::unc( $real ) ) {
			return [ null, 'refused', $shown, '' ];
		}

		if ( ! @is_file( $real ) ) {
			return [ null, 'invalid', $shown, '' ];
		}

		if ( ! @is_readable( $real ) ) {
			return [ null, 'unreadable', $shown, $real ];
		}

		$size = @filesize( $real );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

		return is_int( $size ) && $size >= 64 ? [ $real, '', $shown, $real ] : [ null, 'invalid', $shown, $real ];
	}

	/**
	 * Field path of the country code for a database type, after perflocale/geo/mmdb_country_path; [] refuses the file.
	 *
	 * @internal Also GeoFileCheck.
	 * @param string $type The file's database_type.
	 * @return list<string>
	 */
	public static function field_path( string $type ): array {
		$path = MmdbReader::country_path( $type );

		if ( ! has_filter( 'perflocale/geo/mmdb_country_path' ) ) {
			return $path;
		}

		/**
		 * Map keys from a record to its two-letter country code, for a database layout PerfLocale does not know.
		 * An empty array refuses the file; the value found is checked as for the known layouts.
		 *
		 * @hook perflocale/geo/mmdb_country_path
		 * @since 1.0.8.1
		 * @param string[] $path Keys for a known layout (['country', 'iso_code'] or ['country_code']), else [].
		 * @param string   $type The file's database_type, such as GeoLite2-Country.
		 */
		return self::filtered_keys( apply_filters( 'perflocale/geo/mmdb_country_path', $path, $type ), $path );
	}

	/**
	 * A filtered path: a string, else reported and the unfiltered one.
	 *
	 * @param mixed  $filtered Filter result.
	 * @param string $path     Unfiltered path.
	 * @return string
	 */
	private static function filtered_path( mixed $filtered, string $path ): string {
		return is_string( $filtered ) ? $filtered : \PerfLocale\Util\FilterReturn::rejected( 'perflocale/geo/database_path', $filtered, $path );
	}

	/**
	 * Filtered map keys: a list of 1-64 byte strings, at most 8, else reported and the unfiltered list.
	 *
	 * @param mixed        $filtered Filter result.
	 * @param list<string> $path     Unfiltered keys.
	 * @return list<string>
	 */
	private static function filtered_keys( mixed $filtered, array $path ): array {
		// Not array_is_list(): Plugin Check flags it as WordPress 6.5. The limit first: array_values() copies.
		if ( is_array( $filtered ) && count( $filtered ) <= 8 && array_values( $filtered ) === $filtered ) {
			$keys = [];

			foreach ( $filtered as $key ) {
				if ( is_string( $key ) && '' !== $key && strlen( $key ) <= 64 ) {
					$keys[] = $key;
				}
			}

			if ( count( $keys ) === count( $filtered ) ) {
				return $keys;
			}
		}

		return \PerfLocale\Util\FilterReturn::rejected( 'perflocale/geo/mmdb_country_path', $filtered, $path );
	}

	/**
	 * Checks before any filesystem call: length, no control byte, no stream wrapper or network share, no `..` segment,
	 * a .mmdb name.
	 *
	 * @param string $path Candidate.
	 * @return bool
	 */
	private static function syntax_ok( string $path ): bool {
		$len = strlen( $path );

		if ( $len < 1 || $len > 1024 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) || self::unc( $path ) ) {
			return false;
		}

		// phar://, php://, data:, file://, http:// and the like; a Windows drive is no scheme.
		if ( wp_is_stream( $path ) || ( 1 === preg_match( '~\A[A-Za-z][A-Za-z0-9+.\-]*:~', $path ) && 1 !== preg_match( '~\A[A-Za-z]:[\\\\/]~', $path ) ) ) {
			return false;
		}

		return 1 !== preg_match( '~(?:\A|/)\.\.(?:/|\z)~', str_replace( '\\', '/', $path ) ) && self::mmdb_name( $path );
	}

	/**
	 * Whether a path is a network share (\\server\share or //server/share) on any OS: Windows would contact the server.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function unc( string $path ): bool {
		return 1 === preg_match( '~\A[\\\\/]{2}~', $path );
	}

	/**
	 * Whether a path ends in .mmdb (any case).
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function mmdb_name( string $path ): bool {
		return 0 === strcasecmp( substr( $path, -5 ), '.mmdb' );
	}

	/**
	 * Real path of a root folder without a trailing separator; null when it cannot be resolved.
	 *
	 * @param string $root ABSPATH or WP_CONTENT_DIR.
	 * @return string|null
	 */
	private static function real_root( string $root ): ?string {
		$real = @realpath( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false outside open_basedir.

		return is_string( $real ) ? rtrim( $real, '/\\' ) : null;
	}

	/**
	 * The geo breaker thresholds for this provider (3 file errors in 5 minutes, then 15 minutes skipped).
	 *
	 * @return void
	 */
	private static function breaker_profile(): void {
		static $done = false;

		if ( $done ) {
			return;
		}

		$done = true;

		add_filter( 'perflocale/breaker/threshold/' . self::BREAKER, static fn(): int => GeoRedirect::CB_THRESHOLD );
		add_filter( 'perflocale/breaker/window_seconds/' . self::BREAKER, static fn(): int => GeoRedirect::CB_WINDOW );
		add_filter( 'perflocale/breaker/cooldown_seconds/' . self::BREAKER, static fn(): int => GeoRedirect::CB_COOLDOWN );
	}
}
