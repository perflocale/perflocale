<?php
/**
 * New files only this server account can open.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one birth place of import staging and export files: owner-only from their first byte, proven on the handle.
 * Cold: loaded on first use by an import or export path.
 *
 * @since 1.0.8.3
 * @internal
 */
final class OwnerOnlyFile {

	/**
	 * Why the last create() or temp() refused (names the file, not its folder); '' when it did not.
	 *
	 * @var string
	 */
	private static string $refusal = '';

	/**
	 * Whether $refusal already names its next step (umask() disabled).
	 *
	 * @var bool
	 */
	private static bool $has_step = false;

	/**
	 * Mode of the last file create() kept with $shared_ok although it is not owner-only; null when none.
	 *
	 * @var int|null
	 */
	private static ?int $shared_mode = null;

	/**
	 * Create $path read-write, owner-only; an existing file is never opened ('x') and a link at $path is refused.
	 *
	 * @param string $path      New file.
	 * @param bool   $shared_ok Keep a file others can read (shared_mode() says so); only for a folder the operator named.
	 * @param string $name      File name refusal() shows ('': $path's); a temp names the file it becomes.
	 * @return resource|false Handle at offset 0; false when it could not be made or was refused (refusal() says why).
	 */
	public static function create( string $path, bool $shared_ok = false, string $name = '' ) {
		$name = '' !== $name ? $name : basename( $path );
		self::forget();

		if ( ! function_exists( 'umask' ) ) {
			self::$has_step = true;
			self::$refusal  = sprintf(
				/* translators: %s: a file name. */
				__( '%s was not made: PHP\'s umask() function is disabled, so no file can be made that only this account can read. Remove umask from PHP\'s disable_functions setting, then try again.', 'perflocale' ),
				$name
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale: a file in ' . dirname( $path ) . ' was not made: umask() is disabled.' );

			return false;
		}

		// umask(), not chmod(): no other account can open it even before its first byte; restored also after a throw.
		$umask = umask( 0077 );

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive create of a kept handle; WP_Filesystem has neither. The result is checked.
			$handle = @fopen( $path, 'x+b' );
		} finally {
			umask( $umask );
		}

		if ( false === $handle ) {
			return false;
		}

		$stat = fstat( $handle );

		// A failed read never grants: no proof of the node or its mode. Nothing is deleted (no proof either).
		if ( ! is_array( $stat ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
			fclose( $handle );
			self::$has_step = true;
			self::$refusal  = sprintf(
				/* translators: %s: a file name. */
				__( '%s was not made: its permissions could not be read. Try again.', 'perflocale' ),
				$name
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale: a file in ' . dirname( $path ) . ' was not made: fstat() failed.' );

			return false;
		}

		// PHP 8.1/8.2 keep the last lstat() of a path: each proof reads the disk.
		clearstatcache( true, $path );

		// 'x' follows a dangling symlink and makes its target: the path must name the opened file. Nothing is deleted.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing node is no proof; false refuses.
		if ( ! self::same_node( @lstat( $path ), $stat ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
			fclose( $handle );
			self::$has_step = true;
			self::$refusal  = sprintf(
				/* translators: %s: a file name. */
				__( '%s was not made: its name in the folder leads to another file (a link). Remove the link, then try again.', 'perflocale' ),
				$name
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale: a file in ' . dirname( $path ) . ' was not made: the path is not the file opened (a link).' );

			return false;
		}

		if ( self::owner_only( $stat ) ) {
			return $handle;
		}

		if ( $shared_ok ) {
			self::$shared_mode = $stat['mode'] & 07777;

			return $handle;
		}

		// A default ACL or a fixed-mode mount gave the file to others.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
		fclose( $handle );
		self::remove_own( $path, $stat, true );
		self::refuse( dirname( $path ), $name, $stat );

		return false;
	}

	/**
	 * PHP's tmpfile() (removed at fclose() or shutdown), proven owner-only.
	 *
	 * @return resource|false Read-write handle; false when none was made or it was refused (refusal() says why).
	 */
	public static function temp() {
		self::forget();

		// PHP 8 removes a disabled function, so it is asked for first.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- No usable temp dir: the caller tries its own folder.
		$handle = function_exists( 'tmpfile' ) ? @tmpfile() : false;

		if ( false === $handle ) {
			return false;
		}

		$stat = fstat( $handle );

		if ( self::owner_only( $stat ) ) {
			return $handle;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with tmpfile(); this removes it.
		fclose( $handle );
		self::refuse( sys_get_temp_dir(), __( 'A temporary file', 'perflocale' ), $stat );

		return false;
	}

	/**
	 * Why the last create() or temp() refused, then $next_step (else a generic one); '' when it did not.
	 *
	 * @param string $next_step What to do next; not added when the cause names its own (umask() disabled).
	 * @return string
	 */
	public static function refusal( string $next_step = '' ): string {
		if ( '' === self::$refusal || self::$has_step ) {
			return self::$refusal;
		}

		return self::$refusal . ' ' . ( '' !== $next_step ? $next_step : __( 'Ask your host to fix the folder\'s permissions, then try again.', 'perflocale' ) );
	}

	/**
	 * Mode of the file the last create() kept with $shared_ok although it is not owner-only; null when none.
	 *
	 * @return int|null
	 */
	public static function shared_mode(): ?int {
		return self::$shared_mode;
	}

	/**
	 * Clear refusal() and shared_mode() before a step that may fail without calling create().
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$refusal     = '';
		self::$has_step    = false;
		self::$shared_mode = null;
	}

	/**
	 * Whether fstat() shows a regular file only its owner can read and write (with an ACL, the group bits are its mask).
	 *
	 * On Windows PHP reports 0666 for every file (no modes; NTFS ACLs as for core's files): a regular file is enough.
	 *
	 * @param array<int|string, mixed>|false $stat fstat()'s answer.
	 * @param string                         $os   PHP_OS_FAMILY.
	 * @return bool
	 */
	public static function owner_only( array|false $stat, string $os = PHP_OS_FAMILY ): bool {
		$mode = is_array( $stat ) ? ( $stat['mode'] ?? null ) : null;

		return is_int( $mode ) && 0100000 === ( $mode & 0170000 ) && ( 'Windows' === $os || 0600 === ( $mode & 0677 ) );
	}

	/**
	 * Whether lstat() of a path is the empty regular file a handle's fstat() showed (same device and inode).
	 *
	 * @param array<int|string, mixed>|false $lstat lstat() of the path.
	 * @param array<int|string, mixed>|false $fstat fstat() of the handle create() opened.
	 * @return bool
	 */
	public static function same_empty_node( array|false $lstat, array|false $fstat ): bool {
		return self::same_node( $lstat, $fstat ) && 0 === ( $lstat['size'] ?? null );
	}

	/**
	 * Whether lstat() of a path is a regular file with a handle's device and inode (not a link to it).
	 *
	 * @param array<int|string, mixed>|false $lstat lstat() of the path.
	 * @param array<int|string, mixed>|false $fstat fstat() of the handle.
	 * @return bool
	 */
	private static function same_node( array|false $lstat, array|false $fstat ): bool {
		if ( ! is_array( $lstat ) || ! is_array( $fstat ) ) {
			return false;
		}

		foreach ( [ 'dev', 'ino' ] as $key ) {
			if ( ! is_int( $lstat[ $key ] ?? null ) || $lstat[ $key ] !== ( $fstat[ $key ] ?? null ) ) {
				return false;
			}
		}

		return is_int( $lstat['mode'] ?? null ) && 0100000 === ( $lstat['mode'] & 0170000 );
	}

	/**
	 * Remove a closed file create() made only while its path still names that node; else the caller's sweep does.
	 *
	 * @param string                         $path     The file.
	 * @param array<int|string, mixed>|false $fstat    Its handle's fstat(), taken before the close.
	 * @param bool                           $no_bytes Also require no bytes (a refused file create() just made).
	 * @return void
	 */
	public static function remove_own( string $path, array|false $fstat, bool $no_bytes = false ): void {
		// PHP 8.1/8.2 keep the last lstat() of a path (the link check's): this proof must read the disk.
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing node is no proof; false is handled.
		$lstat = @lstat( $path );

		if ( ! ( $no_bytes ? self::same_empty_node( $lstat, $fstat ) : self::same_node( $lstat, $fstat ) ) ) {
			return;
		}

		// Not wp_delete_file(): a filter can cancel it.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Proven above; a failure leaves it for the sweep.
		@unlink( $path );
	}

	/**
	 * Record a mode refusal: the shown text names $name only, the log the folder only (a staged file's name is its secret).
	 *
	 * @param string                         $dir  Its folder, for the log.
	 * @param string                         $name What the shown text calls the file.
	 * @param array<int|string, mixed>|false $stat fstat()'s answer.
	 * @return void
	 */
	private static function refuse( string $dir, string $name, array|false $stat ): void {
		$mode          = is_array( $stat ) && is_int( $stat['mode'] ?? null ) ? $stat['mode'] & 07777 : 0;
		self::$refusal = sprintf(
			/* translators: 1: a file name, 2: a file mode, for example 644. */
			__( '%1$s was not made: new files in its folder can be read by other accounts (mode %2$o). Either the folder has a default ACL, or its disk sets one mode for every file (for example a CIFS, WSL or Docker Desktop mount).', 'perflocale' ),
			$name,
			$mode
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'PerfLocale: a file was not made: new files in %s get mode %o.', $dir, $mode ) );
	}
}
