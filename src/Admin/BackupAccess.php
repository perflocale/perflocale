<?php
/**
 * Who may make, restore, see and download a PerfLocale backup.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one backup access decision: core's `export` / `import` (wp-admin/export.php, import.php) plus manage_options,
 * perflocale_import_export and every string domain; a backup job row also needs its owner or a super admin.
 * Loaded on first use (export/import screens, upload, download, jobs rows of the two types, their worker).
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class BackupAccess {

	/**
	 * Backup job type => the core capability it needs.
	 *
	 * @var array<string, string>
	 */
	public const TYPES = [
		'data_export' => 'export',
		'data_import' => 'import',
	];

	/**
	 * Fixed text written in place of a backup file's name in job texts and logs.
	 */
	public const NAME_LABEL = '(backup file)';

	/**
	 * Whether the current user may make a backup.
	 *
	 * @return bool
	 */
	public static function may_export(): bool {
		return self::may( 'export' );
	}

	/**
	 * Whether the current user may restore a backup.
	 *
	 * @return bool
	 */
	public static function may_import(): bool {
		return self::may( 'import' );
	}

	/**
	 * Whether the current user holds the capabilities and sees every string domain (a backup holds them all).
	 *
	 * @param string $core Core capability: export or import.
	 * @return bool
	 */
	private static function may( string $core ): bool {
		return current_user_can( $core ) && current_user_can( 'manage_options' ) && current_user_can( 'perflocale_import_export' )
			&& self::sees_all_strings();
	}

	/**
	 * Whether no string domain is hidden from the current user; a failed read refuses.
	 *
	 * @return bool
	 */
	public static function sees_all_strings(): bool {
		try {
			return [] === \PerfLocale\Strings\Domains::restricted_for_current_user();
		} catch ( \Throwable $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * The refusal for a user who holds the capabilities but not every string domain; '' for any other refusal.
	 *
	 * @param string $core Core capability: export or import.
	 * @return string
	 */
	public static function domain_refusal( string $core ): string {
		if ( ! current_user_can( $core ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'perflocale_import_export' ) ) {
			return '';
		}

		return __( 'A backup holds the strings of every text domain, and your account may not see all of them. Ask a user who can see every domain, or use WP-CLI.', 'perflocale' );
	}

	/**
	 * Whether the current user may see and act on this backup job row: the type's capabilities now, and the row's
	 * owner or a super admin. Reads only `type` and `created_by` (summary rows are enough).
	 *
	 * @param array<string, mixed> $row Job row.
	 * @return bool
	 */
	public static function may_handle_job( array $row ): bool {
		$type = is_string( $row['type'] ?? null ) ? $row['type'] : '';

		if ( ! isset( self::TYPES[ $type ] ) || ! self::may( self::TYPES[ $type ] ) ) {
			return false;
		}

		// Raw rows (Site Health) carry created_by as a string.
		$owner = is_numeric( $row['created_by'] ?? null ) ? (int) $row['created_by'] : 0;

		return ( $owner > 0 && (int) get_current_user_id() === $owner ) || is_super_admin();
	}

	/**
	 * A backup job's REST body without the fields that name its file (the download works by job id).
	 *
	 * @param array<string, mixed> $state Job row.
	 * @return array<string, mixed>
	 */
	public static function for_response( array $state ): array {
		if ( ! isset( self::TYPES[ is_string( $state['type'] ?? null ) ? $state['type'] : '' ] ) ) {
			return $state;
		}

		if ( is_array( $state['args'] ?? null ) ) {
			unset( $state['args']['file_path'], $state['args']['path'] );
		}

		if ( is_array( $state['result'] ?? null ) ) {
			unset( $state['result']['path'], $state['result']['ino'], $state['result']['dev'] );
		}

		return $state;
	}

	/**
	 * $text with the backup file $path named nowhere: the path, its realpath, its base name and each random token of
	 * that name (a staged upload's claimed and unclaimed names share it) become NAME_LABEL.
	 *
	 * @param string $text Text.
	 * @param string $path The file.
	 * @return string
	 */
	public static function without_name( string $text, string $path ): string {
		if ( '' === $path || '' === $text ) {
			return $text;
		}

		$names = [ $path ];
		$real  = realpath( $path );

		if ( false !== $real ) {
			$names[] = $real;
		}

		$names[] = basename( $path );

		// Longest first, so a path is replaced whole before its base name.
		usort( $names, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$text = str_replace( $names, self::NAME_LABEL, $text );

		if ( preg_match_all( '/[A-Za-z0-9]{16,}/', basename( $path ), $tokens ) > 0 ) {
			$text = str_replace( $tokens[0], self::NAME_LABEL, $text );
		}

		return $text;
	}

	/**
	 * The text of without_name(), with any other staged upload name replaced too (the text may name a file other than $path).
	 *
	 * @param string $text Text.
	 * @param string $path The file, or '' when unknown.
	 * @return string
	 */
	public static function without_staged_name( string $text, string $path ): string {
		$text = self::without_name( $text, $path );

		return preg_replace( '/import-[A-Za-z0-9-]+\.json/', self::NAME_LABEL, $text ) ?? $text;
	}
}
