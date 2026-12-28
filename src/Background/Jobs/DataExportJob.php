<?php
/**
 * Background job for DataExporter.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background\Jobs;

use PerfLocale\Admin\DataExporter;
use PerfLocale\Background\AbstractJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes a full-site export to a file in uploads for download from PerfLocale > Jobs (the inline download streams).
 * Args: `sections` (section keys; empty = all), `addon_groups` (DataExporter::addon_groups() keys; absent = all when
 * Add-on data is chosen), `path` (optional, confined to the uploads tree; default: a random name in the exports dir).
 */
final class DataExportJob extends AbstractJob {

	/** {@inheritDoc} */
	public function get_type(): string {
		return 'data_export';
	}

	/**
	 * {@inheritDoc}
	 *
	 * manage_options too (JobAccess::ALSO_REQUIRES), as the export form.
	 */
	public function get_required_capability(): string {
		return 'perflocale_import_export';
	}

	/**
	 * {@inheritDoc}
	 *
	 * The export streams and small sites finish in under a second, so only a large one goes async.
	 */
	public function get_default_threshold(): int {
		return 5000;
	}

	/**
	 * Two hours: one call streams tens of thousands of rows, past the 30-minute default on the largest sites.
	 */
	public function get_lock_ttl(): int {
		return 2 * HOUR_IN_SECONDS;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The rows of the tables the chosen sections export: a settings-only export counts 0; an unread count is above any cap.
	 */
	protected function args_size( array $args ): int {
		$sections = isset( $args['sections'] ) && is_array( $args['sections'] ) ? \PerfLocale\Admin\Typed::strs( $args['sections'] ) : [];
		$groups   = isset( $args['addon_groups'] ) && is_array( $args['addon_groups'] ) ? \PerfLocale\Admin\Typed::strs( $args['addon_groups'] ) : null;

		return ( new DataExporter() )->row_count( $sections, $groups ) ?? self::SIZE_UNKNOWN;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When the export path is outside wp-content/uploads/, or this blog's state was not read.
	 */
	public function execute( array $args, callable $progress ): array {
		$sections = isset( $args['sections'] ) && is_array( $args['sections'] ) ? $args['sections'] : [];
		$groups   = isset( $args['addon_groups'] ) && is_array( $args['addon_groups'] ) ? \PerfLocale\Admin\Typed::strs( $args['addon_groups'] ) : null;
		$path     = isset( $args['path'] ) ? (string) $args['path'] : '';
		$exporter = new DataExporter();

		// A worker may run after a switch whose reads did not run: the destination is decided on this blog's checked state.
		self::read(
			'autoloaded options or user roles',
			static function () use ( $exporter ): void {
				$exporter->begin_site();
			}
		);

		if ( $path === '' ) {
			$path = self::read( 'upload folder setting', static fn(): string => self::default_export_path() );

			if ( $path === '' ) {
				throw new \RuntimeException( esc_html( 'Export not written: the folder uploads/perflocale/exports could not be made or used. Check that folder\'s permissions and that umask() is not in PHP\'s disable_functions, then export again.' ) );
			}
		}

		if ( ! self::read( 'upload folder setting', static fn(): bool => self::is_safe_upload_path( $path, true ) ) ) {
			// No path: it may carry the export's name.
			throw new \RuntimeException( esc_html( 'Export not written: the export file is not inside wp-content/uploads/.' ) );
		}

		$progress( 0, 1 );

		$bytes = $exporter->write_to_file( $path, $sections, $groups );

		if ( $bytes === false ) {
			$cause = \PerfLocale\Util\OwnerOnlyFile::refusal( DataExporter::REFUSED_NEXT_STEP );

			// No path: a stored folder is not redacted, and the name keeps the export from HTTP.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the job's stored error; the Jobs screen and jobs.js escape it.
			throw new \RuntimeException( 'Failed to write the export.' . ( '' === $cause ? '' : ' ' . \PerfLocale\Admin\BackupAccess::without_name( $cause, $path ) ) );
		}

		$progress( 1, 1 );

		/**
		 * Fires after the job wrote the export file, before the result is stored: for offsite backups, webhooks or
		 * audit logs. The file stays at $path until the Jobs screen's download serves and deletes it.
		 *
		 * @hook  perflocale/export/written
		 * @since 1.0.0
		 *
		 * @param string             $path     Absolute path to the written export file (inside uploads/), readable by
		 *                                     this PHP account only.
		 * @param int                $bytes    Size of the written file.
		 * @param array<int,string>  $sections Exported section keys (DataExporter::sections()); empty: a full export.
		 */
		// A throwing listener must not lose the record of the written file (an orphan export only the 7-day sweep
		// removes): the result is kept and the listener's failure is reported beside it.
		$hook_error = '';

		try {
			do_action( 'perflocale/export/written', $path, (int) $bytes, $sections );
		} catch ( \Throwable $e ) {
			// Stored and logged without the file's name (the name keeps the export from HTTP).
			$hook_error = \PerfLocale\Admin\BackupAccess::without_name( $e->getMessage(), $path );

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExportJob: a perflocale/export/written listener threw - ' . $hook_error );
		}

		$result = [
			'path'  => $path,
			'bytes' => (int) $bytes,
		];

		// Record the file's identity, not only its name, so JobState::delete_owned_artifact() refuses to unlink another
		// file that later appears at this path. lstat(), not stat(): a symlink swapped in later cannot match.
		$identity = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished file is an expected race, not an error worth surfacing.

		if ( is_array( $identity ) && isset( $identity['ino'], $identity['dev'] ) ) {
			// Both halves: an inode number is only unique within a device.
			$result['ino'] = (string) $identity['ino'];
			$result['dev'] = (string) $identity['dev'];
		}

		if ( $hook_error !== '' ) {
			// Truncated and apart from `path`/`bytes`, so consumers of the result shape are unaffected.
			$result['hook_error'] = mb_substr( $hook_error, 0, 500 );
		}

		return $result;
	}

	/**
	 * Run a read; its failure is logged and stored as a fixed text: the database's error may name folders or tables.
	 *
	 * @template T
	 * @param string        $what This site's read, for the stored text.
	 * @param callable(): T $read The read.
	 * @return T What $read returns.
	 * @throws \RuntimeException When the read failed.
	 */
	private static function read( string $what, callable $read ): mixed {
		try {
			return $read();
		} catch ( \RuntimeException $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExportJob: ' . $e->getMessage() );

			throw new \RuntimeException( esc_html( sprintf( 'Export not written: reading this site\'s %s failed. The error log has the database error.', $what ) ) );
		}
	}

	/**
	 * A default export path inside the uploads exports dir; '' when that folder cannot be made or used.
	 *
	 * @return string
	 */
	private static function default_export_path(): string {
		$dir = DataExporter::exports_dir();

		if ( $dir === '' ) {
			return '';
		}

		// 32 random characters: two exports in one second never share a file, and the name is the secret (uploads is
		// web-served and not every server honours harden_directory()'s .htaccess), as for WP core's privacy exports.
		// Do not shorten it.
		$suffix = function_exists( 'wp_generate_password' )
			? wp_generate_password( 32, false, false )
			: bin2hex( random_bytes( 16 ) );

		return $dir . '/perflocale-export-' . gmdate( 'Y-m-d-His' ) . '-' . $suffix . '.json';
	}

	/**
	 * DataImportJob's upload-path guard, but a path to write may not exist yet: realpath runs on its dirname().
	 *
	 * @param string $file
	 * @param bool   $for_write Set true to allow not-yet-existing paths.
	 * @return bool
	 * @throws \RuntimeException When the uploads path option could not be read.
	 */
	private static function is_safe_upload_path( string $file, bool $for_write = false ): bool {
		$check = $for_write ? dirname( $file ) : $file;
		$real  = realpath( $check );

		if ( $real === false ) {
			return false;
		}

		$basedir = DataExporter::uploads_basedir();

		if ( '' === $basedir ) {
			return false;
		}

		// Any path inside the uploads tree, not only `uploads/perflocale/`; the realpath check below confines it.
		$uploads = realpath( $basedir );

		if ( $uploads === false ) {
			return false;
		}

		return str_starts_with( $real, rtrim( $uploads, '/\\' ) . DIRECTORY_SEPARATOR )
			|| $real === rtrim( $uploads, '/\\' );
	}
}
