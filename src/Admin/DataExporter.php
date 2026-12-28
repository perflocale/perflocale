<?php
/**
 * Data exporter - exports selected plugin data as JSON.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Database\DataRegistry;
use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports the selected PerfLocale sections as one JSON envelope, streamed from batched reads.
 */
final class DataExporter {

	/** pending_changes columns before payload and after summary, in DataRegistry's order (ExportPendingChangesFetchTest holds them equal). */
	private const PENDING_CHANGES_HEAD = 'id, area, object_type, object_id, source_id, language_id, origin, trigger_name, job_id, user_id, actor, decision, reason, status';

	/** See PENDING_CHANGES_HEAD. */
	private const PENDING_CHANGES_TAIL = 'base_hash, result_hash, result_status, result_modified, NULL AS previous, created_at, decided_at, decided_by';

	/** Bytes of payload and summary one pending_changes page holds; a larger value is read alone, one row at a time. */
	private const PENDING_PAGE_BYTES = 8388608;

	/**
	 * Rows per batch for large tables.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Envelope format version written: bump only for an incompatible shape change (not a new optional section).
	 *
	 * 1: string hashes in 1.0.7.5's rule, so 1.0.7.5 imports them matched; DataImporter re-hashes every string row.
	 */
	public const FORMAT_VERSION = 1;

	/** Highest format DataImporter reads; 2: "\x04" string hashes, re-hashed on import; 3: as 2, with add-on values left out. */
	public const READ_VERSION = 3;

	/**
	 * The importer's default limit for one value, in bytes (DataImporter::find_data_quality_issues()).
	 */
	private const MAX_IMPORT_VALUE_BYTES = 1048576;

	/**
	 * Envelope keys an add-on section may not use, shared by exporter and importer.
	 *
	 * The addon_settings and disabled_addons keys carry redacted credentials, so only the core exporter writes them.
	 */
	public const RESERVED_SECTION_KEYS = [
		'perflocale_export',
		'version',
		'format_version',
		'exported_at',
		'site_url',
		'sections',
		'settings',
		'addon_settings',
		'addon_settings_left_out',
		'addon_settings_proof',
		'disabled_addons',
		'roles',
		'data',
		'addon_groups',
		'object_max_ids',
	];

	/**
	 * Credential-shaped setting keys: redacted on export; the importer keeps the target's value for a redacted key.
	 *
	 * `_token` and `_auth` match only as a whole name part, so `max_tokens` and `show_author` are not credentials.
	 */
	public const CREDENTIAL_KEY_PATTERN = '/_api_?key|_secret|_password|_credentials?|_encrypted|_token(?:_|$)|_auth(?:_|$)|_key$/i';

	/**
	 * Credential words, for a URL's query and for add-on setting names (word_name() form); any other word is a known limit.
	 */
	private const CREDENTIAL_WORDS = '(?:api|auth|access|client|license|private|refresh|secret|session)_?(?:keys?|secrets?|tokens?)|key|token|auth|authorization|bearer|jwt|secrets?|[a-z0-9]*passwords?|passwd|passphrase|passcode|pass|pwd|credentials?|licen[cs]e';

	/** A credential URL query parameter name: a whole name, optionally after other words. */
	private const CREDENTIAL_QUERY_PATTERN = '/^(?:[a-z0-9]+_)*(?:' . self::CREDENTIAL_WORDS . '|sig|signature|code)$/i';

	/** A setting name: without `code` and `signature`, which name ordinary values there; also `tokens` and `..._live`, `..._2`. */
	private const CREDENTIAL_WORD_PATTERN = '/^(?:[a-z0-9]+_)*(?:' . self::CREDENTIAL_WORDS . '|tokens)(?:_?(?:live|test|header|\d+))?$/i';

	/**
	 * Export sections with their labels and tables (DataRegistry::sections(), in export screen order).
	 *
	 * `type_scope` limits a shared table to the `type` slice a section owns; an unscoped claim exports the table whole.
	 * See docs-ai/11-code-rationale.md, "DataExporter: section type scope".
	 *
	 * @return array<string, array{label: string, tables: list<string>, type_scope?: array<string, string>}>
	 */
	public static function sections(): array {
		return DataRegistry::sections();
	}

	/**
	 * Tables whose rows name a post or term by `object_id`, with the type column that says which (`object_ref:` columns).
	 *
	 * @return array<string, string> Table => type column.
	 */
	public static function fingerprint_columns(): array {
		$out = [];

		foreach ( DataRegistry::import_tables() as $table ) {
			foreach ( DataRegistry::table_columns( $table ) as $class ) {
				if ( 0 === strpos( $class, 'object_ref:' ) ) {
					$out[ $table ] = substr( $class, strlen( 'object_ref:' ) );
				}
			}
		}

		return $out;
	}

	/**
	 * The options or meta of one kind the sections carry as row lists: [ kind, name, object, merge rule, sanitizer, regex ].
	 *
	 * Entries with their own envelope key (settings, roles) are left out.
	 *
	 * @param string             $kind     `option`, `post_meta`, `term_meta` or `order_meta`.
	 * @param array<int, string> $sections Section keys.
	 * @return array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5: string}>
	 */
	public static function row_list_items( string $kind, array $sections ): array {
		$out = [];

		foreach ( $sections as $section ) {
			foreach ( DataRegistry::section_entries( (string) $section, $kind ) as $id => $entry ) {
				if ( isset( DataRegistry::ENVELOPE_KEYS[ $id ] ) ) {
					continue;
				}

				$out[] = self::item( $kind, (string) $id, $entry );
			}
		}

		return $out;
	}

	/**
	 * The options or meta of one kind that one add-on part carries, shaped as row_list_items() returns them.
	 *
	 * @param string $kind `option`, `post_meta`, `term_meta` or `order_meta`.
	 * @param string $part Part key (DataRegistry::addon_parts()).
	 * @return array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5: string}>
	 */
	public static function part_items( string $kind, string $part ): array {
		$out = [];

		foreach ( DataRegistry::addon_parts()[ $part ]['entries'] ?? [] as $id => $entry ) {
			if ( $kind === $entry['kind'] ) {
				$out[] = self::item( $kind, (string) $id, $entry );
			}
		}

		return $out;
	}

	/**
	 * One registry entry as a row list item.
	 *
	 * @param string               $kind  Entry kind.
	 * @param string               $id    Entry id.
	 * @param array<string, mixed> $entry Entry.
	 * @return array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5: string}
	 */
	private static function item( string $kind, string $id, array $entry ): array {
		$import = is_array( $entry['import'] ?? null ) ? $entry['import'] : [];
		$name   = Typed::str( $entry['name'] ?? '' );

		return [ $kind, $name, isset( $import['object'] ) ? Typed::str( $import['object'] ) : null, isset( $import['merge'] ) ? Typed::str( $import['merge'] ) : null, DataRegistry::import_sanitizer( $id ), DataRegistry::to_regex( $name ) ];
	}

	/**
	 * The add-on data with its own export and import checkbox: group part (`<owner>/<group id>`) => label.
	 *
	 * @return array<string, string>
	 */
	public static function addon_groups(): array {
		return DataRegistry::addon_groups();
	}

	/**
	 * Whether a value is an add-on data choice: `addon_data` (the shared checkbox) or a group part (`<owner>/<group id>`).
	 *
	 * @param string $choice Value.
	 * @return bool
	 */
	public static function is_addon_choice( string $choice ): bool {
		if ( DataRegistry::ADDON_SECTION === $choice ) {
			return true;
		}

		$parsed = DataRegistry::parse_part_member( DataRegistry::part_member( $choice, DataRegistry::ROW_LISTS['option'] ) );

		return null !== $parsed && str_contains( $parsed[0], '/' );
	}

	/**
	 * The add-on parts an export carries, in registry order: ungrouped parts with Add-on data, plus the chosen group parts.
	 *
	 * @param array<int, string>      $sections Section keys.
	 * @param array<int, string>|null $groups   Group parts (DataRegistry::addon_groups() keys), or null for
	 *                                          every group when the sections include Add-on data.
	 * @return list<string>
	 */
	public static function export_parts( array $sections, ?array $groups ): array {
		$shared = in_array( DataRegistry::ADDON_SECTION, $sections, true );
		$out    = [];

		foreach ( DataRegistry::addon_parts() as $part => $p ) {
			$chosen = null === $p['group'] || null === $groups ? $shared : in_array( $part, $groups, true );

			if ( $chosen ) {
				$out[] = (string) $part;
			}
		}

		return $out;
	}

	/**
	 * Data no section carries, with the reason (a `*` name is a prefix): every Schema::REQUIRED_TABLES table no section
	 * names (a unit test holds the lists together) and the ReSync and field-layer meta, options and transients.
	 */
	public const NOT_EXPORTED = [
		'jobs'                               => 'Table. This site\'s background job rows (runs in progress, their results and logs).',
		'migration_source_map'               => 'Table. The ids a WPML, Polylang or TranslatePress import on this site mapped to its translation groups; a re-run of that import reads it.',
		'resync_base'                        => 'Table. Copies of post content keyed by post ids, rebuilt by the next resync; cleared with the translation links on a Replace (DataImporter).',
		'resync_state'                       => 'Table. Per-translation sync state keyed by post ids, rebuilt by the next resync; cleared with the translation links on a Replace (DataImporter).',
		'_perflocale_stub_title'             => 'Post meta of a translation PerfLocale created empty. The export carries no posts or post meta: it travels with its post (a WXR export or a database copy).',
		'_perflocale_mt_written'             => 'Post meta of a translation (hashes of the text PerfLocale last wrote to it). The export carries no posts or post meta: it travels with its post (a WXR export or a database copy).',
		'_perflocale_meta_written'           => 'Post meta of a translation (hashes of the meta fields PerfLocale last wrote to it). The export carries no posts or post meta: it travels with its post (a WXR export or a database copy).',
		'_perflocale_field_override'         => 'Post meta of a translation (the field keys it keeps apart from its source). The export carries no posts or post meta: it travels with its post (a WXR export or a database copy).',
		'perflocale_scope_removals_*'        => 'Option. A string scope\'s deferred removals and pending copies, naming this site\'s string ids; a Replace of the strings deletes them and the next sync of the scope derives them again.',
		'perflocale_resync_run_*'            => 'Option. A running ReSync job\'s cursor, bound to a job row of this site (jobs are not exported).',
		'perflocale_resync_pending_pass'     => 'Option. Where this site\'s housekeeping pass over pending post payloads continues.',
		'perflocale_resync_stale_after'      => 'Option. Where this site\'s next housekeeping run continues its repairs of stale intents.',
		'perflocale_automation_housekeeping' => 'Option. Where this site\'s automation housekeeping continues its checks of old changes and ReSync records.',
		'perflocale_resync_kept_*'           => 'Option. The index of kept machine-translation outputs (transients) of this site\'s runs; they expire.',
		'perflocale_resync_units_*'          => 'Transient. A kept machine-translation output of a run, keyed by this site\'s post ids and versions; it expires, and the next machine run rebuilds it.',
		'perflocale_resync_request_*'        => 'Transient (30 minutes). A run request between its estimate and its start.',
		'perflocale_resync_result_*'         => 'Transient (5 minutes). A run\'s result for the next screen of its user.',
		'perflocale_string_tables_engine'    => 'Option. Legacy storage engine record of the string tables; not read or written.',
	];

	/**
	 * Deepest level redact_credentials() walks: an unserialized `R:` back-reference can make a settings array cyclic.
	 *
	 * A deeper subtree is dropped, not passed through: it could hold credentials the walk never checked.
	 */
	private const REDACT_MAX_DEPTH = 8;

	/**
	 * Next step after a refused job file: the direct download streams only when the export is not sent to the background.
	 *
	 * @internal
	 */
	public const REFUSED_NEXT_STEP = 'Use Export under PerfLocale → Settings → Export & Import while Background Processing is not set to Always (a direct download), or run wp perflocale export <file> to a folder you choose.';

	/**
	 * Next step after a refused network-export file: no other path writes the network envelope.
	 *
	 * @internal
	 */
	public const REFUSED_NEXT_STEP_NETWORK = 'Choose a folder on a disk that keeps file permissions, then run network-export again.';

	/**
	 * Add-ons whose settings the last export left out (left_out()).
	 *
	 * @var list<string>
	 */
	private array $left_out = [];

	/**
	 * Single add-on settings the last export left out (redact_addon_credentials()).
	 *
	 * @var array{undeclared?: list<string>, cut?: list<string>}
	 */
	private array $named = [];

	/**
	 * Temp files write_to_file() created but has not published, by absolute path (so no per-blog state).
	 *
	 * The shutdown sweep removes them after a fatal, which would leave a partial export in web-served uploads.
	 *
	 * @var array<string, bool>
	 */
	private static array $pending_temp_files = [];

	/**
	 * Whether the shutdown sweep is registered: once per request, since network export writes one file per site per process.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Blog whose state begin_site() refreshed for this export; 0 before it ran.
	 *
	 * @var int
	 */
	private int $site = 0;

	/**
	 * Blog whose autoload list begin_options() refreshed; 0 before it ran.
	 *
	 * @var int
	 */
	private int $options_site = 0;

	/**
	 * Rows per table that the last estimate_bytes() counted.
	 *
	 * @var array<string, int>
	 */
	private array $counted = [];

	/**
	 * The format the running export writes: FORMAT_VERSION, 2 when two of its strings share 1.0.7.5's hash, or 3 when it leaves
	 * add-on values out.
	 *
	 * @var int
	 */
	private int $format = self::FORMAT_VERSION;

	/**
	 * Format 1: every emitted 1.0.7.5 hash, raw, in 16 php://temp buckets by its first nibble (bounded memory at any size).
	 *
	 * @var array<int, resource>
	 */
	private array $legacy_parts = [];

	/**
	 * Format 1: hashes written per bucket, so a short read of one is never taken for the whole record.
	 *
	 * @var array<int, int>
	 */
	private array $legacy_counts = [];

	/**
	 * The exception legacy_unique() threw: write_checked() retries on this very object only, never on a class or code.
	 *
	 * @var \RuntimeException|null
	 */
	private ?\RuntimeException $twin_refusal = null;

	/**
	 * Set when legacy_unique() refused format 1: write_checked() rewrites the handle once in format 2.
	 *
	 * @since 1.0.8.2
	 * @var bool
	 */
	private bool $legacy_twin = false;

	/**
	 * Export selected sections as an HTTP JSON download, then exit; CLI and code callers use write_to_file().
	 *
	 * @param array<int, string>      $sections Section keys to export. Empty, with no group either, = all.
	 * @param array<int, string>|null $groups   Add-on group parts to export (DataRegistry::addon_groups()
	 *                                          keys), or null for every group when the sections include
	 *                                          Add-on data.
	 * @return void Dies after sending the file.
	 * @throws \Throwable Any non-RuntimeException, so a bug is not disguised as a refused export.
	 */
	public function download( array $sections = [], ?array $groups = null ): void {
		$this->send_download( $sections, $groups );
		exit;
	}

	/**
	 * Write the whole export to an owner-only handle, then send it: a refused export sends no header and no byte.
	 *
	 * @param array<int, string>      $sections Section keys, as download().
	 * @param array<int, string>|null $groups   Group parts, as download().
	 * @return void
	 * @throws \Throwable Any non-RuntimeException (write_checked()).
	 */
	private function send_download( array $sections, ?array $groups ): void {
		[ $sections, $groups ] = $this->normalize_sections( $sections, $groups );

		$named = '';

		try {
			$this->begin_site();

			// PHP's tmpfile() first; else never a folder PerfLocale did not harden (WP_TEMP_DIR may be web-served).
			$handle = self::owner_only_file();

			if ( false === $handle ) {
				$dir = self::exports_dir();

				if ( '' !== $dir ) {
					[ $handle, $named ] = self::private_export_file( $dir );
				}
			}
		} catch ( \RuntimeException $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: ' . $e->getMessage() );
			$handle = false;
		}

		if ( false === $handle ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: no owner-only file could be made to stage the download.' );
			wp_die( esc_html__( 'Failed to create export stream.', 'perflocale' ) );
		}

		try {
			// The refusal and its read are in the error log (write_checked()); the admin screen shows the existing message.
			if ( false === $this->write_checked( $handle, $sections, $groups ) ) {
				wp_die( esc_html__( 'Failed to create export stream.', 'perflocale' ) );
			}

			if ( ! rewind( $handle ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'PerfLocale DataExporter: the staged download could not be read back.' );
				wp_die( esc_html__( 'Failed to create export stream.', 'perflocale' ) );
			}

			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="perflocale-export-' . gmdate( 'Y-m-d-His' ) . '.json"' );
			nocache_headers();

			// The same handle, never reopened by path.
			fpassthru( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with tmpfile() / fopen().
			fclose( $handle );

			if ( '' !== $named ) {
				self::discard_temp_file( $named );
			}
		}
	}

	/**
	 * A new owner-only file in $dir with a random name (the download's fallback).
	 *
	 * @param string $dir Existing folder, no trailing slash.
	 * @return array{0: resource|false, 1: string} Its read-write handle and path; false and '' when none could be made.
	 */
	private static function private_export_file( string $dir ): array {
		// The random name is the secret, as DataExportJob's: uploads is web-served where .htaccess is not honoured.
		$path   = $dir . '/perflocale-export-' . bin2hex( random_bytes( 16 ) ) . '.json';
		$handle = self::owner_only_file( $path );

		return false === $handle ? [ false, '' ] : [ $handle, $path ];
	}

	/**
	 * An export handle from OwnerOnlyFile (owner-only, proven on its handle before its first byte); a named file is
	 * tracked until unlinked or published.
	 *
	 * @internal Also network-export's (its outer file) and `wp perflocale export`'s.
	 *
	 * @param string|null $path      New file; an existing file is never opened ('x'), a link is refused. Null: PHP's tmpfile().
	 * @param bool        $shared_ok Keep a named file others can read (OwnerOnlyFile::shared_mode() says so); only for a
	 *                               folder the operator named.
	 * @param string      $name      File name a refusal shows ('': $path's).
	 * @return resource|false Read-write handle; false when none was made or it was refused (OwnerOnlyFile::refusal()).
	 */
	public static function owner_only_file( ?string $path = null, bool $shared_ok = false, string $name = '' ) {
		if ( null === $path ) {
			return \PerfLocale\Util\OwnerOnlyFile::temp();
		}

		error_clear_last();
		$handle = \PerfLocale\Util\OwnerOnlyFile::create( $path, $shared_ok, $name );

		if ( false !== $handle ) {
			self::track_temp_file( $path );
		} elseif ( '' === \PerfLocale\Util\OwnerOnlyFile::refusal() ) {
			// A refusal is logged by create(); a failed open is not.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: could not create the export file (' . self::failure_reason() . '). Nothing was published.' );
		}

		return $handle;
	}

	/**
	 * Whether umask() is missing (disabled): then no named file can be made owner-only, and core's wp_mkdir_p() would fatal.
	 *
	 * @return bool
	 */
	private static function no_umask(): bool {
		if ( function_exists( 'umask' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( 'PerfLocale DataExporter: umask() is disabled; no export file can be made that only this account reads. Remove umask from PHP\'s disable_functions.' );

		return true;
	}

	/**
	 * The hardened exports folder, made when missing; '' when it cannot be (or umask() is missing: asked first).
	 *
	 * @internal Also DataExportJob's.
	 *
	 * @return string
	 * @throws \RuntimeException When the uploads path option could not be read.
	 */
	public static function exports_dir(): string {
		if ( self::no_umask() ) {
			return '';
		}

		$base = self::uploads_basedir();
		$dir  = '' === $base ? '' : trailingslashit( $base ) . 'perflocale/exports';

		if ( '' === $dir || ! ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) ) {
			return '';
		}

		\PerfLocale\Util\Uploads::harden_directory( $dir );

		return $dir;
	}

	/**
	 * Stream the export to a file on disk, for WP-CLI and code callers.
	 *
	 * Atomic: a sibling temp is checked (flush, size, closing brace) and then rename()d onto $path; a failed read gives false.
	 * See docs-ai/11-code-rationale.md, "DataExporter: atomic export file".
	 *
	 * @param string             $path Destination file path.
	 * @param array<int, string>      $sections Section keys to export. Empty, with no group either, = all.
	 * @param array<int, string>|null $groups   Add-on group parts to export (DataRegistry::addon_groups()
	 *                                          keys), or null for every group when the sections include
	 *                                          Add-on data.
	 * @param bool                    $shared_ok Keep a file others can read (owner_only_file()); only for a folder the
	 *                                           operator named.
	 * @return int|false Bytes written, or false on failure.
	 * @throws \Throwable Any non-RuntimeException; also random_bytes() when the CSPRNG is unavailable.
	 */
	public function write_to_file( string $path, array $sections = [], ?array $groups = null, bool $shared_ok = false ) {
		[ $sections, $groups ] = $this->normalize_sections( $sections, $groups );
		$tmp                   = '';

		try {
			$this->begin_site();
		} catch ( \RuntimeException $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: ' . $e->getMessage() );

			return false;
		}

		// Sibling temp, so rename() never crosses devices; both halves stay native to share a UID.
		// 'x' (O_EXCL) never opens an existing file and create() refuses a link at the path; rename() replaces a symlink at $path.
		$tmp = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		$out = self::owner_only_file( $tmp, $shared_ok, basename( $path ) );

		if ( false === $out ) {
			return false;
		}

		try {
			$size = $this->write_checked( $out, $sections, $groups );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to disk requires direct PHP file functions.
			fclose( $out );
			self::discard_temp_file( $tmp );

			throw $e;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to disk requires direct PHP file functions.
		$closed = fclose( $out );

		if ( false === $size || false === $closed ) {
			if ( false !== $size ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'PerfLocale DataExporter: flush/close failed - disk full or quota exhausted? Nothing was published.' );
			}

			self::discard_temp_file( $tmp );
			return false;
		}

		// Native rename() is atomic on one filesystem, so a reader never sees a partial export.
		// Not WP_Filesystem::move(): it can degrade to copy-then-delete, as another UID than the fopen() that wrote the temp.
		error_clear_last();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- See above; @: PHP's warning names the file, a job export's download secret.
		if ( ! @rename( $tmp, $path ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: could not publish the export (rename failed: ' . self::failure_reason() . '). Nothing was published.' );
			self::discard_temp_file( $tmp );
			return false;
		}

		unset( self::$pending_temp_files[ $tmp ] );

		return $size;
	}

	/**
	 * Refresh what a blog switch may have loaded unchecked (autoload list, roles, the current user's caps) before any
	 * decision about this blog: destination or capability. Once per blog per instance.
	 *
	 * @internal Also network-export's and DataExportJob's.
	 *
	 * @return void
	 * @throws \RuntimeException When the autoload list or the role map could not be read.
	 */
	public function begin_site(): void {
		global $wp_user_roles;

		$blog = get_current_blog_id();

		if ( $blog === $this->site ) {
			return;
		}

		$this->begin_options();
		$db = Typed::wpdb();

		// Core's switch read the roles and the user's caps unchecked (wp_switch_roles_and_user()); read them again.
		if ( is_multisite() && empty( $wp_user_roles ) ) {
			$map = \PerfLocale\Database\OptionRead::role_map();

			if ( null === $map ) {
				ExportItems::read_failed( 'the user roles' );
			}

			// Core cached what its unchecked read answered (a value or "absent"): drop both so for_site() reads the row.
			$key = $db->get_blog_prefix( $blog ) . 'user_roles';
			wp_cache_delete( $key, 'options' );
			\PerfLocale\Database\NotOptions::unlist( [ $key ] );

			$db->flush();
			wp_roles()->for_site( $blog );
			$user = wp_get_current_user();

			if ( $user->ID > 0 ) {
				$user->for_site( $blog );
			}

			// Narrow only: other plugins' role filters may change the map.
			if ( [] !== $map && empty( wp_roles()->roles ) ) {
				ExportItems::read_failed( 'the user roles' );
			}
		}

		$this->site = $blog;
	}

	/**
	 * Refresh the autoload list a blog switch may have loaded unchecked; begin_site()'s first step. Once per blog.
	 *
	 * @internal Also network-export's: its skip decision needs only this list, so a skipped site's roles are never read.
	 *
	 * @return void
	 * @throws \RuntimeException When the autoload list could not be read.
	 */
	public function begin_options(): void {
		$blog = get_current_blog_id();

		if ( $blog === $this->options_site ) {
			return;
		}

		wp_cache_delete( 'alloptions', 'options' );
		Typed::wpdb()->flush();

		// Every site autoloads rows (siteurl, home): an empty list is a load that did not run.
		if ( [] === wp_load_alloptions() ) {
			ExportItems::read_failed( 'the autoloaded options' );
		}

		$this->options_site = $blog;
	}

	/**
	 * This blog's uploads base folder, computed afresh (core caches it per blog) without making a folder; '' on error.
	 *
	 * @internal Also DataExportJob's.
	 *
	 * @return string
	 * @throws \RuntimeException When the uploads path option could not be read.
	 */
	public static function uploads_basedir(): string {
		$stored = ExportItems::option( 'upload_path', '' );
		// No folder is made (core's wp_mkdir_p() calls umask()), and the per-blog static cache is recomputed.
		$up = wp_upload_dir( null, false, true );

		// Core's own read of the option must be the checked one.
		if ( get_option( 'upload_path', '' ) !== $stored ) {
			ExportItems::read_failed( 'option upload_path' );
		}

		return empty( $up['error'] ) ? (string) $up['basedir'] : '';
	}

	/**
	 * Write the export to a read-write handle and check it on that handle: flushed, at least 2 bytes, ends with `}`.
	 *
	 * @param resource                $out      Empty read-write handle.
	 * @param array<int, string>      $sections Normalized section keys.
	 * @param array<int, string>|null $groups   Normalized group parts.
	 * @return int|false Bytes written, or false when the export was refused or is not whole (logged).
	 * @throws \Throwable Any non-RuntimeException, so a bug is not disguised as a refused export.
	 * @throws \LogicException When begin_site() did not run on this blog.
	 */
	private function write_checked( $out, array $sections, ?array $groups ) {
		if ( get_current_blog_id() !== $this->site ) {
			throw new \LogicException( 'PerfLocale DataExporter: begin_site() must run on this blog before the export is written.' );
		}

		$this->legacy_twin = false;

		for ( $attempt = 0; ; ++$attempt ) {
			try {
				$this->write_to( $out, $sections, $groups );
				break;
			} catch ( \Throwable $e ) {
				// A twin legacy_collision() missed: the same handle emptied and written once more in format 2 (idempotent).
				if ( 0 === $attempt && $e === $this->twin_refusal && ftruncate( $out, 0 ) && rewind( $out ) ) {
					$this->legacy_twin = true;
					continue;
				}

				// The DB error is logged because the job's message names only the path.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'PerfLocale DataExporter: export aborted before publication - ' . $e->getMessage() );

				// Only export_table()'s RuntimeException becomes `false`; any other error (a hooked third party) must stay loud.
				if ( ! $e instanceof \RuntimeException ) {
					throw $e;
				}

				return false;
			}
		}

		// A full disk surfaces only at flush, not from each fwrite().
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Streaming to disk requires direct PHP file functions.
		if ( false === fflush( $out ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'PerfLocale DataExporter: flush failed - disk full or quota exhausted?' );
			return false;
		}

		$stat = fstat( $out );
		$size = isset( $stat['size'] ) ? (int) $stat['size'] : 0;

		// The last 16 bytes: only whitespace may follow the closing brace (write_to() ends with "}\n").
		$tail_len = min( 16, max( 2, $size ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The closing bytes of the handle just written.
		$tail    = $size >= 2 && 0 === fseek( $out, $size - $tail_len ) ? fread( $out, $tail_len ) : false;
		$trimmed = is_string( $tail ) ? rtrim( $tail ) : '';

		if ( '' === $trimmed || ! str_ends_with( $trimmed, '}' ) ) {
			// The byte count only: the file's last bytes can be a stored secret.
			error_log( 'PerfLocale DataExporter: truncated export dropped (' . $size . ' bytes).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}

		return $size;
	}

	/**
	 * Why the last silenced file call failed: PHP's text after `func(paths): `, only when it holds no digit, dot or slash.
	 *
	 * @return string
	 */
	private static function failure_reason(): string {
		$msg    = error_get_last()['message'] ?? '';
		$at     = strrpos( $msg, '): ' );
		$reason = false === $at ? '' : substr( $msg, $at + 3 );

		return 1 === preg_match( "/^[A-Za-z][A-Za-z ,:'-]{0,120}\z/", $reason ) ? $reason : 'reason unknown';
	}

	/**
	 * Remember an in-flight temp file and arm the shutdown sweep once.
	 *
	 * @param string $tmp Absolute path to the temp file just created.
	 * @return void
	 */
	private static function track_temp_file( string $tmp ): void {
		self::$pending_temp_files[ $tmp ] = true;

		if ( self::$shutdown_registered ) {
			return;
		}

		self::$shutdown_registered = true;
		register_shutdown_function( [ self::class, 'sweep_pending_temp_files' ] );
	}

	/**
	 * Delete an unpublished temp file and forget it once it is gone.
	 *
	 * @param string $tmp Absolute path to the temp file.
	 * @return void
	 */
	private static function discard_temp_file( string $tmp ): void {
		// Forgotten only on a proven delete: file_exists() is also false when the folder cannot be searched.
		// Not wp_delete_file(): a filter can cancel it and older cores return nothing.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- PerfLocale's own temp file; the result is the proof.
		if ( @unlink( $tmp ) ) {
			unset( self::$pending_temp_files[ $tmp ] );
		}
	}

	/**
	 * Shutdown sweep for temp files left by a write that died mid-stream (a memory_limit fatal).
	 *
	 * Public only for register_shutdown_function(); a published export is safe: its entry goes when rename() succeeds.
	 *
	 * @return void
	 */
	public static function sweep_pending_temp_files(): void {
		foreach ( array_keys( self::$pending_temp_files ) as $tmp ) {
			self::discard_temp_file( $tmp );
		}
	}

	/**
	 * Every section and every group when the caller chose neither; otherwise what the caller chose.
	 *
	 * @param array<int, string>      $sections Raw section keys.
	 * @param array<int, string>|null $groups   Group parts, or null.
	 * @return array{0: array<int, string>, 1: array<int, string>|null}
	 */
	private function normalize_sections( array $sections, ?array $groups ): array {
		if ( empty( $sections ) && empty( $groups ) ) {
			return [ array_keys( self::sections() ), null ];
		}

		return [ $sections, null === $groups ? null : array_values( $groups ) ];
	}

	/**
	 * Strip every setting whose key looks like a credential, at any depth, and every credential-carrying URL value.
	 *
	 * The key is omitted, never rewritten: Settings::update() merges, so an import keeps the target's live value.
	 * See docs-ai/11-code-rationale.md, "DataExporter: credential redaction".
	 *
	 * @param array<string, mixed> $settings Raw settings array.
	 * @param int                  $depth    Depth of $settings in the stored value (see REDACT_MAX_DEPTH).
	 * @param bool                 $wide     Also names that are only a credential word (CREDENTIAL_WORD_PATTERN); false for the
	 *                                       main settings, which the registry classifies, and for an import file.
	 * @return array<string, mixed>
	 */
	public static function redact_credentials( array $settings, int $depth = 0, bool $wide = true ): array {
		$cut = [];

		return self::redact( $settings, $depth, $wide, '', $cut );
	}

	/**
	 * redact_credentials(), naming what it leaves out.
	 *
	 * @template K of array-key
	 * @param array<K, mixed> $settings Settings.
	 * @param int             $depth    Depth.
	 * @param bool            $wide     See redact_credentials().
	 * @param string          $path     Path of $settings, with a trailing dot.
	 * @param list<string>    $cut      Path of each value left out, unless empty (added to).
	 * @return array<K, mixed>
	 */
	private static function redact( array $settings, int $depth, bool $wide, string $path, array &$cut ): array {
		// A key/value or name/value row: `key` is a name there, and it says whether `value` is a secret.
		$row    = array_key_exists( 'value', $settings );
		$secret = $row && ( self::names_secret( $settings['key'] ?? null, $settings['value'] ) || self::names_secret( $settings['name'] ?? null, $settings['value'] ) );

		foreach ( $settings as $key => $value ) {
			$named = 1 === preg_match( self::CREDENTIAL_KEY_PATTERN, (string) $key );
			$word  = ! $named && $wide && ( $row && 'key' === $key ? false : self::is_credential_word( (string) $key, $value ) || ( $secret && 'value' === $key ) );

			if ( $named || $word || self::redacted_value( $value, $depth ) ) {
				unset( $settings[ $key ] );

				if ( ! in_array( $value, [ null, '', [] ], true ) ) {
					$cut[] = $path . $key;
				}
			} elseif ( is_array( $value ) ) {
				$settings[ $key ] = self::redact( $value, $depth + 1, $wide, $path . $key . '.', $cut );
			}
		}

		return $settings;
	}

	/**
	 * Whether a row's own name (a header, an option) says that its value is a secret.
	 *
	 * @param mixed $name  The row's `key` or `name`.
	 * @param mixed $value The row's `value`.
	 * @return bool
	 */
	private static function names_secret( mixed $name, mixed $value ): bool {
		return is_string( $name ) && ( self::is_credential_word( $name, $value ) || 1 === preg_match( self::CREDENTIAL_KEY_PATTERN, $name ) );
	}

	/**
	 * Whether a name is a credential word, alone or as its last part (`password`, `apiKey`), and its value can hold a secret.
	 *
	 * @param string $key   Setting name.
	 * @param mixed  $value Its value.
	 * @return bool
	 */
	private static function is_credential_word( string $key, mixed $value ): bool {
		return ! is_bool( $value ) && ! in_array( $value, [ null, '', [] ], true )
			&& ! ( is_numeric( $value ) && 1 === preg_match( '/tokens$/i', $key ) )
			&& 1 === preg_match( self::CREDENTIAL_WORD_PATTERN, self::word_name( $key ) );
	}

	/**
	 * A name with `_` between its words: `accessToken`, `APIToken` and `api.key` as `access_Token`, `API_Token`, `api_key`.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function word_name( string $name ): string {
		return (string) preg_replace( [ '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '/[^A-Za-z0-9]+/' ], '_', $name );
	}

	/**
	 * Whether redact_credentials() leaves this value out whatever its key: a credential URL, an object, or an array past the depth limit.
	 *
	 * DataImporter keeps a stored value this is true for when an import file lacks it.
	 *
	 * @param mixed $value Setting value.
	 * @param int   $depth Depth of the array holding it, as redact_credentials() counts it.
	 * @return bool
	 */
	public static function redacted_value( mixed $value, int $depth = 0 ): bool {
		if ( is_array( $value ) ) {
			return $depth >= self::REDACT_MAX_DEPTH;
		}

		// JSON would write an object's properties unchecked.
		return is_object( $value ) || ( is_string( $value ) && ( self::has_url_userinfo( $value ) || self::has_url_query_credential( $value ) ) );
	}

	/**
	 * Whether the whole trimmed value parses as a URL with a user or pass part.
	 *
	 * Whole value only: dropping a prose setting that mentions a URL would be silent data loss in the export.
	 *
	 * @param string $value Raw setting value.
	 * @return bool
	 */
	private static function has_url_userinfo( string $value ): bool {
		$value = trim( $value );

		if ( $value === '' || ! str_contains( $value, '@' ) || ! str_contains( $value, '//' ) ) {
			return false;
		}

		$parts = wp_parse_url( $value );

		if ( ! is_array( $parts ) || ! ( isset( $parts['scheme'] ) || self::is_address( $parts ) ) ) {
			return false;
		}

		return ( isset( $parts['user'] ) && $parts['user'] !== '' )
			|| ( isset( $parts['pass'] ) && $parts['pass'] !== '' );
	}

	/**
	 * Whether the whole trimmed value parses as a URL with a query parameter named like a credential.
	 *
	 * @param string $value Raw setting value.
	 * @return bool
	 */
	private static function has_url_query_credential( string $value ): bool {
		$value = trim( $value );

		if ( $value === '' || ! str_contains( $value, '?' ) ) {
			return false;
		}

		$parts = wp_parse_url( $value );

		// A host as wp_parse_url() reads `scheme://`, `//` and `host:port/`; prose parses without one.
		if ( ! is_array( $parts ) || ! isset( $parts['host'], $parts['query'] ) || ! ( isset( $parts['scheme'] ) || self::is_address( $parts ) ) ) {
			return false;
		}

		foreach ( explode( '&', (string) $parts['query'] ) as $pair ) {
			$name = rawurldecode( (string) strstr( $pair . '=', '=', true ) );

			if ( '' !== $name && 1 === preg_match( self::CREDENTIAL_QUERY_PATTERN, self::word_name( $name ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether parsed URL parts have no whitespace in host or user: `// TODO ask bob@x` is prose.
	 *
	 * Not for a URL with a scheme: a browser percent-encodes a space in its user part, so that URL works.
	 *
	 * @param array<mixed> $parts wp_parse_url() result.
	 * @return bool
	 */
	private static function is_address( array $parts ): bool {
		foreach ( [ 'host', 'user' ] as $part ) {
			if ( isset( $parts[ $part ] ) && is_string( $parts[ $part ] ) && 1 === preg_match( '/\s/', $parts[ $part ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The settings without their server paths (server_specific) when this user may not see them (multisite site admin).
	 *
	 * @param array<array-key, mixed> $settings Settings.
	 * @return array<array-key, mixed>
	 */
	public static function without_hidden_paths( array $settings ): array {
		require_once __DIR__ . '/SiteHealth/GeoDatabase.php';

		return \PerfLocale\Admin\SiteHealth\GeoDatabase::may_set_path() ? $settings : array_diff_key( $settings, array_flip( DataRegistry::settings_of_class( 'server_specific' ) ) );
	}

	/**
	 * Screen names of the settings an import may leave as this site has them (site_specific and server_specific keys).
	 *
	 * @return array<string, string>
	 */
	public static function setting_labels(): array {
		return [
			'language_domains'         => __( 'Per-language domain', 'perflocale' ),
			'mt_microsoft_region'      => __( 'Microsoft Region', 'perflocale' ),
			'mt_microsoft_endpoint'    => __( 'Microsoft Endpoint', 'perflocale' ),
			'mt_libre_url'             => __( 'LibreTranslate URL', 'perflocale' ),
			'mt_agency_url'            => __( 'Agency Endpoint URL', 'perflocale' ),
			'mt_agency_batch'          => __( 'My endpoint accepts batches', 'perflocale' ),
			'mt_agency_max_chars'      => __( 'Maximum characters per request', 'perflocale' ),
			'delete_data_on_uninstall' => __( 'Delete all plugin data when uninstalling', 'perflocale' ),
			'background_paused'        => __( 'Pause queue', 'perflocale' ),
			'geo_database_path'        => __( 'Database File', 'perflocale' ),
		];
	}

	/**
	 * The Export & Import screen's line on what an export leaves out and what an import keeps, from the registry.
	 *
	 * @return string
	 */
	public static function scope_note(): string {
		$reasons = [];

		foreach ( DataRegistry::entries() as $entry ) {
			if ( is_string( $entry['not_exported'] ?? null ) ) {
				$reasons[] = $entry['not_exported'];
			}
		}

		return self::scope_note_from( DataRegistry::SETTINGS, $reasons, self::setting_labels() );
	}

	/**
	 * The scope line for a classification: a part only for a class or reason that has items; null = not named on screen.
	 *
	 * @param array<string, string> $setting_classes Setting key => class (DataRegistry::SETTINGS).
	 * @param array<int, string>    $reasons         not_exported reason of each registry entry that has one.
	 * @param array<string, string> $labels          Setting key => screen name.
	 * @return string
	 */
	public static function scope_note_from( array $setting_classes, array $reasons, array $labels ): string {
		$named = static function ( string $setting_class ) use ( $setting_classes, $labels ): string {
			$names = [];

			foreach ( array_keys( $setting_classes, $setting_class, true ) as $key ) {
				$names[] = $labels[ $key ] ?? $key;
			}

			return implode( ', ', $names );
		};
		$data  = [];

		foreach ( self::scope_reason_parts() as $reason => $part ) {
			if ( null !== $part && in_array( $reason, $reasons, true ) && ! in_array( $part, $data, true ) ) {
				$data[] = $part;
			}
		}

		$left_out = [];

		if ( in_array( 'secret', $setting_classes, true ) || in_array( 'secret', $reasons, true ) ) {
			$left_out[] = __( 'API keys and passwords, for safety', 'perflocale' );
		}

		if ( [] !== $data ) {
			/* translators: %s: comma-separated kinds of data, for example "caches, background jobs". */
			$left_out[] = sprintf( __( '%s, which each site makes for itself', 'perflocale' ), implode( ', ', $data ) );
		}

		$lines = [];

		if ( [] !== $left_out ) {
			/* translators: %s: what an export leaves out, separated by semicolons. */
			$lines[] = sprintf( __( 'Not exported: %s.', 'perflocale' ), implode( '; ', $left_out ) );
		}

		if ( '' !== $named( 'server_specific' ) ) {
			/* translators: %s: comma-separated setting names, for example "Database File". */
			$lines[] = sprintf( __( 'Server file paths (%s) are applied only by a Replace import, never by Merge. They are applied only if you may set them and the file passes the checks on this server.', 'perflocale' ), $named( 'server_specific' ) );
			$lines[] = __( 'On multisite, an export by someone who is not a network administrator leaves them out.', 'perflocale' );
		}

		if ( '' !== $named( 'site_specific' ) ) {
			/* translators: %s: comma-separated setting names, for example "Per-language domain, Pause queue". */
			$lines[] = sprintf( __( 'A Replace import keeps this site\'s own %s.', 'perflocale' ), $named( 'site_specific' ) );
		}

		if ( in_array( 'secret', $setting_classes, true ) ) {
			$lines[] = __( 'If a Replace import keeps an add-on\'s own passwords or keys, it can also keep this site\'s other settings for that add-on.', 'perflocale' );
		}

		return implode( ' ', $lines );
	}

	/**
	 * What the scope line calls each registry not_exported reason; null: not named (other systems' data, legacy, sweeps).
	 *
	 * @return array<string, string|null>
	 */
	public static function scope_reason_parts(): array {
		return [
			'derived'         => __( 'caches', 'perflocale' ),
			'transient_state' => __( 'background jobs', 'perflocale' ),
			'site_specific'   => __( 'version and upgrade records', 'perflocale' ),
			'per_user'        => __( 'each user\'s screen choices', 'perflocale' ),
			'secret'          => null,
			'foreign'         => null,
			'legacy'          => null,
			'namespace'       => null,
		];
	}

	/**
	 * Strip password fields and credential-shaped keys out of every add-on's settings entry (`addon_id => fields`).
	 *
	 * The add-on id level is not key-matched. An entry whose field list is unread is left out whole (left_out_note() says
	 * so), or with $by_name (an import) only its credential-shaped keys and URLs are. An export also leaves out undeclared keys.
	 *
	 * @template K of array-key
	 * @param array<K, mixed> $addon_settings
	 * @param bool            $by_name        Keep an unread add-on's entry and undeclared keys, redacted by name and value.
	 * @param array{undeclared?: list<string>, cut?: list<string>} $named Set to the settings left out, as `add-on: key`: undeclared
	 *                                             ones, and ones only their name or type speaks against.
	 * @return array<K, mixed>
	 */
	public static function redact_addon_credentials( array $addon_settings, bool $by_name = false, array &$named = [] ): array {
		$named = [
			'undeclared' => [],
			'cut'        => [],
		];

		foreach ( $addon_settings as $addon_id => $entry ) {
			if ( ! is_array( $entry ) || [] === $entry ) {
				continue;
			}

			$fields = self::setting_fields( (string) $addon_id );

			if ( null === $fields && ! $by_name ) {
				unset( $addon_settings[ $addon_id ] );
				continue;
			}

			$addon_settings[ $addon_id ] = self::redact_entry( (string) $addon_id, $entry, $fields, $by_name, $named );
		}
		return $addon_settings;
	}

	/**
	 * One add-on's entry as redact_addon_credentials() writes it.
	 *
	 * @param string                                               $addon_id Add-on ID.
	 * @param array<array-key, mixed>                              $entry    Settings.
	 * @param array<array-key, mixed>|null                         $fields   setting_fields().
	 * @param bool                                                 $by_name  See redact_addon_credentials().
	 * @param array{undeclared?: list<string>, cut?: list<string>} $named    Added to.
	 * @return array<array-key, mixed>
	 */
	public static function redact_entry( string $addon_id, array $entry, ?array $fields, bool $by_name = false, array &$named = [] ): array {
		foreach ( array_map( 'strval', array_keys( $entry ) ) as $key ) {
			if ( null !== $fields && self::is_password_field( $fields, $key ) ) {
				unset( $entry[ $key ] );
			}
		}

		$cut   = [];
		$entry = self::redact( $entry, 0, ! $by_name, '', $cut );

		foreach ( $cut as $path ) {
			$named['cut'][] = $addon_id . ': ' . $path;
		}

		foreach ( array_map( 'strval', array_keys( $entry ) ) as $key ) {
			if ( null !== $fields && ! $by_name && self::is_undeclared( $addon_id, $fields, $key ) ) {
				unset( $entry[ $key ] );
				$named['undeclared'][] = $addon_id . ': ' . $key;
			}
		}

		return $entry;
	}

	/**
	 * What an exported entry leaves out: each value with its path.
	 *
	 * @param array<array-key, mixed> $stored   Stored values.
	 * @param array<array-key, mixed> $exported redact_entry() of them; its depth bounds this walk.
	 * @param list<int|string>        $path     Path of $stored.
	 * @return list<array{0: list<int|string>, 1: mixed}>
	 */
	public static function left_values( array $stored, array $exported, array $path = [] ): array {
		$out = [];

		foreach ( $stored as $key => $value ) {
			if ( ! array_key_exists( $key, $exported ) ) {
				$out[] = [ [ ...$path, $key ], $value ];
			} elseif ( is_array( $value ) && is_array( $exported[ $key ] ) && $value !== $exported[ $key ] ) {
				array_push( $out, ...self::left_values( $value, $exported[ $key ], [ ...$path, $key ] ) );
			}
		}

		return $out;
	}

	/**
	 * A keyed hash that ties an exported entry to the secrets it leaves out: an import that finds it matching knows that this
	 * site's secrets and the entry's addresses belong together. '' when none can be made.
	 *
	 * @param string                                     $addon_id Add-on ID.
	 * @param array<array-key, mixed>                    $entry    The entry as in the file.
	 * @param list<array{0: list<int|string>, 1: mixed}> $left     left_values().
	 * @return string
	 */
	public static function entry_proof( string $addon_id, array $entry, array $left ): string {
		try {
			$secrets = array_map( static fn( array $one ): array => [ $one[0], serialize( $one[1] ) ], $left ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only: keeps types, never unserialized.
			usort( $secrets, static fn( array $a, array $b ): int => strcmp( self::encode_or_fail( $a[0], 'a setting name' ), self::encode_or_fail( $b[0], 'a setting name' ) ) );
			$salt = wp_salt( 'auth' );

			return '' !== $salt
				? \PerfLocale\Util\StateHash::keyed( $salt, 'perflocale-addon-settings-proof', '1', (string) get_current_blog_id(), $addon_id, self::encode_or_fail( $entry, 'an add-on entry' ), self::encode_or_fail( $secrets, 'an add-on entry' ) )
				: '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * The proof of each exported entry that leaves something out.
	 *
	 * @param array<array-key, mixed> $stored   Stored entries.
	 * @param array<array-key, mixed> $exported redact_addon_credentials() of them.
	 * @return array<array-key, string> Add-on ID => entry_proof().
	 */
	public static function entry_proofs( array $stored, array $exported ): array {
		$out = [];

		foreach ( $exported as $addon_id => $entry ) {
			$own = $stored[ $addon_id ] ?? null;

			if ( is_array( $entry ) && is_array( $own ) && $entry !== $own ) {
				$out[ $addon_id ] = self::entry_proof( (string) $addon_id, $entry, self::left_values( $own, $entry ) );
			}
		}

		return array_filter( $out );
	}

	/**
	 * The add-ons whose entry redact_addon_credentials() left out.
	 *
	 * @param array<array-key, mixed> $stored   Stored entries.
	 * @param array<array-key, mixed> $exported The redacted ones.
	 * @return list<string> Add-on ids.
	 */
	private static function left_out( array $stored, array $exported ): array {
		return array_map( 'strval', array_keys( array_diff_key( $stored, $exported ) ) );
	}

	/**
	 * What an export of the Settings section leaves out because an add-on's fields are unread; '' when nothing.
	 *
	 * @param mixed $stored Stored add-on settings.
	 * @return string Plain text.
	 */
	public static function left_out_note( mixed $stored ): string {
		$stored   = is_array( $stored ) ? $stored : [];
		$named    = [];
		$exported = self::redact_addon_credentials( $stored, false, $named );

		return self::left_out_text( self::left_out( $stored, $exported ), $named );
	}

	/**
	 * left_out_note() of the last export this instance wrote, from what it left out.
	 *
	 * @return string Plain text.
	 */
	public function last_left_out_note(): string {
		return self::left_out_text( $this->left_out, $this->named );
	}

	/**
	 * The sentences naming left-out add-ons and settings; '' for none.
	 *
	 * @param array<int, string>                                   $ids   Add-on ids.
	 * @param array{undeclared?: list<string>, cut?: list<string>} $named Settings, as redact_addon_credentials() names them.
	 * @return string
	 */
	private static function left_out_text( array $ids, array $named ): string {
		$lines = [];

		if ( [] !== $ids ) {
			/* translators: %s: add-on IDs, as a list (wp_sprintf %l). */
			$lines[] = sprintf( __( 'The settings of add-on %s were not exported, because it is off or its settings fields could not be read, and they may hold passwords. To include them, activate or update that add-on first.', 'perflocale' ), wp_sprintf( '%l', $ids ) );
		}

		if ( [] !== ( $named['undeclared'] ?? [] ) ) {
			/* translators: %s: add-on IDs with a setting name each, for example "my-addon: license", as a list (wp_sprintf %l). */
			$lines[] = sprintf( __( 'These stored add-on settings were not exported, because their add-on does not list them as its settings, and they may hold old passwords: %s.', 'perflocale' ), wp_sprintf( '%l', self::shown_names( $named['undeclared'] ) ) );
		}

		if ( [] !== ( $named['cut'] ?? [] ) ) {
			/* translators: %s: add-on IDs with a setting name each, for example "my-addon: server.password", as a list (wp_sprintf %l). */
			$lines[] = sprintf( __( 'These add-on settings were not exported, because they look like passwords or keys, or could not be checked for them: %s.', 'perflocale' ), wp_sprintf( '%l', self::shown_names( $named['cut'] ) ) );
		}

		return implode( ' ', $lines );
	}

	/**
	 * The names that can be shown (first_ten()): a name an add-on built from a key or with control characters is only counted.
	 *
	 * @param array<int, string> $names Settings, as `add-on: key`.
	 * @return list<string>
	 */
	private static function shown_names( array $names ): array {
		$plain = array_filter( $names, static fn( string $n ): bool => 1 === preg_match( '/^[a-z0-9_-]{1,16}: [A-Za-z0-9_.-]{1,64}\z/', $n ) && \PerfLocale\Util\SecretMasker::mask( $n ) === $n );

		return self::first_ten( $plain, count( $names ) );
	}

	/**
	 * The first ten names, then how many more there are.
	 *
	 * @param array<int, string> $names Names that can be shown.
	 * @param int                $total How many there are in all.
	 * @return list<string>
	 */
	public static function first_ten( array $names, int $total ): array {
		$shown = array_slice( array_values( $names ), 0, 10 );
		$more  = $total - count( $shown );

		if ( $more > 0 ) {
			/* translators: %s: how many more, at the end of a list of names. */
			$shown[] = sprintf( __( '%s more', 'perflocale' ), number_format_i18n( $more ) );
		}

		return $shown;
	}

	/**
	 * An add-on's settings fields by key; null when unknown (not registered, or its list throws).
	 *
	 * @param string $addon_id Add-on ID.
	 * @return array<array-key, mixed>|null
	 */
	public static function setting_fields( string $addon_id ): ?array {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$registry = $plugin->has( 'addon_registry' ) ? $plugin->get( 'addon_registry' ) : null;
		$addon    = $registry instanceof \PerfLocale\Addon\AddonRegistry ? ( $registry->get_addons()[ $addon_id ] ?? null ) : null;

		if ( ! $addon instanceof \PerfLocale\Addon\AddonInterface ) {
			// A bundled add-on is not registered while its host plugin is off; none declares a password field.
			return self::is_bundled( $addon_id ) ? [] : null;
		}

		try {
			return $addon->get_settings_fields();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether a field is declared with the type password.
	 *
	 * @param array<array-key, mixed> $fields setting_fields().
	 * @param string                  $key    Stored key.
	 * @return bool
	 */
	private static function is_password_field( array $fields, string $key ): bool {
		return is_array( $fields[ $key ] ?? null ) && 'password' === ( $fields[ $key ]['type'] ?? '' );
	}

	/**
	 * Whether a stored key is no declared field: it may be the password of a field the add-on dropped. An add-on's own state
	 * is declared too (type `hidden`). Never for a bundled add-on: none has had a password field.
	 *
	 * @param string                  $addon_id Add-on ID.
	 * @param array<array-key, mixed> $fields   setting_fields().
	 * @param string                  $key      Stored key.
	 * @return bool
	 */
	private static function is_undeclared( string $addon_id, array $fields, string $key ): bool {
		return ! array_key_exists( $key, $fields ) && ! self::is_bundled( $addon_id );
	}

	/**
	 * Whether PerfLocale ships this add-on.
	 *
	 * @param string $addon_id Add-on ID.
	 * @return bool
	 */
	private static function is_bundled( string $addon_id ): bool {
		return \PerfLocale\Addon\AddonId::validate_addon_id( $addon_id ) && is_dir( dirname( __DIR__, 2 ) . '/addons/' . $addon_id );
	}

	/**
	 * Snapshot the PerfLocale role and capability state: the full Translator role, caps_version, grant_roles() grants, and
	 * per role the known PerfLocale capabilities it has no entry for (`role_missing`: a Replace import removes only those; left out
	 * below CAPS_VERSION, where a right may be missing because it was never granted).
	 *
	 * Other roles' caps are filtered to `perflocale_*`, so no unrelated plugin's capabilities leak into the export.
	 *
	 * The stored row, never a cache: core reads it unchecked on every blog switch.
	 *
	 * @return array{caps_version:int, translator:array<string,bool>, role_grants:array<string, array<string,bool>>, role_missing?:array<string, array<int,string>>}
	 * @throws \RuntimeException When an option could not be read.
	 */
	public static function snapshot_roles(): array {
		global $wp_user_roles;

		$roles = empty( $wp_user_roles ) ? \PerfLocale\Database\OptionRead::role_map() : $wp_user_roles;

		if ( null === $roles ) {
			ExportItems::read_failed( 'the user roles' );
		}

		$caps = static function ( string $slug ) use ( $roles ): ?array {
			$role = is_array( $roles ) ? ( $roles[ $slug ] ?? null ) : null;

			return is_array( $role ) && is_array( $role['capabilities'] ?? null ) ? $role['capabilities'] : null;
		};

		$translator_caps = [];

		foreach ( $caps( TranslatorRole::ROLE_SLUG ) ?? [] as $cap => $grant ) {
			$translator_caps[ (string) $cap ] = (bool) $grant;
		}

		$role_missing = [];
		foreach ( array_unique( [ TranslatorRole::ROLE_SLUG, ...self::grant_roles() ] ) as $role_slug ) {
			$role = $caps( $role_slug );

			if ( null !== $role ) {
				$unproven                   = 'shop_manager' === $role_slug ? TranslatorRole::unproven_shop_manager_caps( ExportItems::option( 'perflocale_shop_manager_caps', false ) ) : [];
				$role_missing[ $role_slug ] = array_values( array_diff( TranslatorRole::CAPABILITIES, array_map( 'strval', array_keys( $role ) ), $unproven ) );
			}
		}

		$role_grants = [];
		foreach ( self::grant_roles() as $role_slug ) {
			$role = $caps( $role_slug );

			if ( null === $role ) {
				continue;
			}

			$grants = [];
			foreach ( $role as $cap => $grant ) {
				if ( str_starts_with( (string) $cap, 'perflocale_' ) ) {
					$grants[ (string) $cap ] = (bool) $grant;
				}
			}

			if ( ! empty( $grants ) ) {
				$role_grants[ $role_slug ] = $grants;
			}
		}

		$version = \PerfLocale\Util\Scalar::int( ExportItems::option( 'perflocale_caps_version', 0 ) );

		return [
			'caps_version' => $version,
			'translator'   => $translator_caps,
			'role_grants'  => $role_grants,
		] + ( $version >= TranslatorRole::CAPS_VERSION ? [ 'role_missing' => $role_missing ] : [] );
	}

	/**
	 * The roles whose PerfLocale capabilities the Roles section carries (and the importer restores).
	 *
	 * Administrator, editor, the `perflocale/roles/cap_roles` roles and Shop Manager, whose grant record travels too.
	 *
	 * @return array<int, string>
	 */
	public static function grant_roles(): array {
		/** This filter is documented in src/Database/SiteCleanup.php. */
		$roles = (array) apply_filters( 'perflocale/roles/cap_roles', [ 'administrator', 'editor' ] );
		$roles = array_merge( [ 'administrator', 'editor' ], array_map( static fn( $r ): string => sanitize_key( Typed::str( $r ) ), $roles ), [ 'shop_manager' ] );

		return array_values( array_unique( array_filter( $roles ) ) );
	}

	/**
	 * Write one chunk to the export stream, or abort the export.
	 *
	 * A short fwrite() shows only in its return value; a mid-file hole would pass the flush and tail checks.
	 *
	 * @param resource     $out   Open write stream.
	 * @param string|false $chunk Bytes to write, or false from a failed encode.
	 * @return void
	 *
	 * @throws \RuntimeException When the chunk could not be encoded, or could not be written in full.
	 */
	/**
	 * JSON-encode a value for the export stream, or abort the export.
	 *
	 * JSON_THROW_ON_ERROR skips wp_json_encode()'s lossy fallback, which would turn invalid UTF-8 into "?" in a backup.
	 * See docs-ai/11-code-rationale.md, "DataExporter: lossless JSON encoding".
	 *
	 * @param mixed  $value   Value to encode.
	 * @param string $context Human-readable name of what is being encoded.
	 * @return string Encoded JSON.
	 * @throws \RuntimeException When the value cannot be encoded losslessly.
	 */
	private static function encode_or_fail( $value, string $context ): string {
		try {
			$encoded = wp_json_encode( $value, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: 1: what was being encoded, 2: the JSON encoder's message. */
						'PerfLocale export: %1$s could not be encoded as JSON (%2$s). Refusing to publish an export with unreadable bytes in it - the previous export file has been left untouched. This usually means the database connection charset does not match the column charset; compare DB_CHARSET in wp-config.php with the tables\' own charset before changing either.',
						$context,
						$e->getMessage()
					)
				),
				0,
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- FALSE POSITIVE. The sniff treats every argument of a thrown exception as output. This is the third constructor argument, $previous: a Throwable object that is never rendered. The MESSAGE argument above is wrapped in esc_html(), which is the one the rule exists to protect. Escaping $e here would be a type error.
				$e
			);
		}

		// wp_json_encode() can still return false without raising (a depth overrun).
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: what was being encoded. */
						'PerfLocale export: %s could not be encoded as JSON. Refusing to publish a partial export.',
						$context
					)
				)
			);
		}

		return $encoded;
	}

	private static function write_chunk( $out, $chunk ): void {
		if ( ! is_string( $chunk ) ) {
			throw new \RuntimeException( 'Export aborted: a section could not be encoded as JSON.' );
		}

		$length = strlen( $chunk );

		if ( 0 === $length ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write; WP_Filesystem has no streaming API.
		$written = fwrite( $out, $chunk );

		if ( false === $written || $written < $length ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						'Export aborted: wrote %1$d of %2$d bytes (disk full, quota exhausted, or the stream refused the write).',
						(int) $written,
						$length
					)
				)
			);
		}
	}

	/**
	 * The address this export is stamped with (`site_url`), shared with network-export's slices.
	 *
	 * The raw `home` option, not home_url(): PerfLocale's filter can add a language path, subdomain or domain.
	 *
	 * @return string Untrailingslashed site address.
	 * @throws \RuntimeException When the option could not be read.
	 */
	public static function site_address(): string {
		$home = ExportItems::option( 'home' );

		return is_string( $home ) ? untrailingslashit( $home ) : '';
	}

	/**
	 * Whether two strings may share 1.0.7.5's hash: the switch-over is not `done` (twins it has not counted yet), P1 kept
	 * twin pairs, or a bar context's `d|c|t` is another bar context's or a bar-free tuple's identity (stored under it, or
	 * under its pre-release form). Twins it misses are found by legacy_unique() and written again (write_checked()).
	 *
	 * @return bool
	 * @throws \RuntimeException When a read did not run as sent (neither answer is known).
	 */
	private static function legacy_collision(): bool {
		$wpdb = Typed::wpdb();
		// The state row as its writer reads it (raw, past the caches).
		$row = \PerfLocale\Database\OptionRead::of( \PerfLocale\Strings\StrIdentMigration::OPTION );

		if ( $row->failed ) {
			ExportItems::read_failed( 'option ' . \PerfLocale\Strings\StrIdentMigration::OPTION );
		}

		$state = json_decode( (string) $row->bytes, true );

		if ( ! is_array( $state ) || 'done' !== ( $state['phase'] ?? '' ) || ! empty( $state['held_n'] ) ) {
			return true;
		}

		$table = Schema::table( 'strings' );
		$seen  = [];
		$after = 0;

		do {
			$rows = ExportItems::confirmed( $wpdb->prepare( 'SELECT id, domain, context, original FROM %i WHERE id > %d AND context LIKE %s ORDER BY id LIMIT 500', $table, $after, '%' . $wpdb->esc_like( '|' ) . '%' ), 'table "' . $table . '"' );

			$probe = [];

			foreach ( $rows as $row ) {
				$id                          = Typed::int( $row['id'] ?? null );
				[ $domain, $context, $text ] = [ Typed::str( $row['domain'] ?? '' ), Typed::str( $row['context'] ?? '' ), Typed::str( $row['original'] ?? '' ) ];
				$legacy                      = \PerfLocale\Strings\StringTranslation::identity_hash( $domain, $context, $text, true );
				$bar                         = (int) strpos( $context, '|' );

				if ( isset( $seen[ $legacy ] ) ) {
					return true;
				}

				$seen[ $legacy ]  = true;
				$probe[ $legacy ] = $id;
				// The bar-free tuple whose identity is $legacy, under its pre-release form.
				$probe[ \PerfLocale\Strings\StringTranslation::identity_hash( $domain, substr( $context, 0, $bar ), substr( $context, $bar + 1 ) . '|' . $text, true ) ] = 0;
				$after = $id;
			}

			if ( [] === $probe ) {
				break;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One %s per hash.
			$held = ExportItems::confirmed( $wpdb->prepare( 'SELECT id, original_hash FROM %i WHERE original_hash IN (' . implode( ',', array_fill( 0, count( $probe ), '%s' ) ) . ')', $table, ...array_keys( $probe ) ), 'table "' . $table . '"' );

			foreach ( $held as $row ) {
				// Only the row itself, still under its 1.0.7.5 hash, holds its own legacy hash.
				if ( ( $probe[ Typed::str( $row['original_hash'] ?? '' ) ] ?? 0 ) !== Typed::int( $row['id'] ?? null ) ) {
					return true;
				}
			}
		} while ( 500 === count( $rows ) );

		return false;
	}

	/**
	 * Format 1: a batch of strings rows under 1.0.7.5's `domain|context|text` (the other form for a context with a bar),
	 * each hash recorded for legacy_unique().
	 *
	 * @param array<mixed> $rows A batch of strings rows.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When a hash cannot be recorded.
	 */
	private function legacy_rows( array $rows ): array {
		$out = [];

		foreach ( Typed::rows( $rows ) as $row ) {
			$context = Typed::str( $row['context'] ?? '' );
			$legacy  = \PerfLocale\Strings\StringTranslation::identity_hash( Typed::str( $row['domain'] ?? '' ), $context, Typed::str( $row['original'] ?? '' ), str_contains( $context, '|' ) );
			$raw     = (string) hex2bin( $legacy );
			$part    = ord( $raw[0] ) >> 4;

			if ( ! isset( $this->legacy_parts[ $part ] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A php://temp scratch stream.
				$stream = fopen( 'php://temp/maxmemory:262144', 'w+b' );

				if ( false === $stream ) {
					throw new \RuntimeException( 'PerfLocale export: recording a string identity failed - refusing to emit a partial export.' );
				}

				$this->legacy_parts[ $part ] = $stream;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A php://temp scratch stream.
			if ( 32 !== fwrite( $this->legacy_parts[ $part ], $raw ) ) {
				throw new \RuntimeException( 'PerfLocale export: recording a string identity failed - refusing to emit a partial export.' );
			}

			$this->legacy_counts[ $part ] = ( $this->legacy_counts[ $part ] ?? 0 ) + 1;

			$row['original_hash'] = $legacy;
			$out[]                 = $row;
		}

		return $out;
	}

	/**
	 * Format 1: no two emitted strings share a 1.0.7.5 hash (1.0.7.5 would keep one of them), also for rows added, or
	 * deleted and added, while the export ran.
	 *
	 * One bucket is loaded at a time: measured 20 MB peak for a 1M-row strings table, the supported scale.
	 *
	 * @return void
	 * @throws \RuntimeException On a shared hash or a read of the record that is not whole.
	 */
	private function legacy_unique(): void {
		$parts               = $this->legacy_parts;
		$counts              = $this->legacy_counts;
		$this->legacy_parts  = [];
		$this->legacy_counts = [];

		foreach ( $parts as $i => $part ) {
			$data = is_resource( $part ) && rewind( $part ) ? stream_get_contents( $part ) : false;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A php://temp scratch stream.
			is_resource( $part ) && fclose( $part );

			if ( ! is_string( $data ) || strlen( $data ) !== 32 * ( $counts[ $i ] ?? 0 ) ) {
				throw new \RuntimeException( 'PerfLocale export: reading the recorded string identities failed - refusing to emit a partial export.' );
			}

			$list = '' === $data ? [] : str_split( $data, 32 );

			if ( count( $list ) !== count( array_unique( $list ) ) ) {
				$this->twin_refusal = new \RuntimeException( 'PerfLocale export: two strings share a 1.0.7.5 identity - refusing to emit a file that would lose one.' );

				throw $this->twin_refusal;
			}
		}
	}

	/**
	 * The export's bytes, for write_to_file() (download() sends its staged file).
	 *
	 * @param resource                $out      Output stream.
	 * @param array<int, string>      $sections Normalized section keys.
	 * @param array<int, string>|null $groups   Group parts, or null (see export_parts()).
	 * @return void
	 * @throws \RuntimeException When a read fails or a stream write is refused or short; write_to_file() catches it.
	 */
	private function write_to( $out, array $sections, ?array $groups = null ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming to a JSON output stream; WP_Filesystem has no streaming API.

		// A blog below database version 2 has no automation table: the file does not declare the section, so a
		// Replace import of it leaves the target's automation history alone.
		if ( in_array( 'automation', $sections, true ) && \PerfLocale\Util\Scalar::int( ExportItems::option( 'perflocale_db_version', 0 ) ) < 2 ) {
			$sections = array_values( array_diff( $sections, [ 'automation' ] ) );
		}

		$this->named = [];

		// Add-on settings travel with 'settings', redacted the same way, so a staging to prod clone keeps add-on config.
		$stored         = in_array( 'settings', $sections, true ) ? ExportItems::option( 'perflocale_addon_settings', [] ) : [];
		$addon_settings = is_array( $stored ) ? self::redact_addon_credentials( $stored, false, $this->named ) : $stored;
		$this->left_out = is_array( $stored ) && is_array( $addon_settings ) ? self::left_out( $stored, $addon_settings ) : [];

		// Read first, for the header: versions before 1.0.8.3 would replace what such a file lacks, and refuse format 3 before
		// any write. 1.0.7.5 would keep one of two strings sharing its hash, and refuses format 2.
		$this->format        = $addon_settings !== $stored ? 3 : ( in_array( 'strings', self::tables_for( $sections )[0], true ) && ( $this->legacy_twin || self::legacy_collision() ) ? 2 : self::FORMAT_VERSION );
		$this->legacy_parts  = [];
		$this->legacy_counts = [];

		self::write_chunk( $out, "{\n" );
		self::write_chunk( $out, '"perflocale_export": true,' . "\n" );
		self::write_chunk( $out, '"version": "' . PERFLOCALE_VERSION . '",' . "\n" );
		self::write_chunk( $out, '"format_version": ' . $this->format . ',' . "\n" );
		self::write_chunk( $out, '"exported_at": "' . gmdate( 'c' ) . '",' . "\n" );
		self::write_chunk( $out, '"site_url": ' . self::encode_or_fail( self::site_address(), 'site_url' ) . ',' . "\n" );
		self::write_chunk( $out, '"sections": ' . self::encode_or_fail( $sections, 'sections' ) . ',' . "\n" );
		self::write_chunk( $out, '"object_max_ids": ' . self::encode_or_fail( ExportItems::object_max_ids(), 'object_max_ids' ) . ',' . "\n" );

		// Each add-on part travels as its own row lists in `data`; group parts are named, with labels, next to `sections`.
		$parts  = self::export_parts( $sections, $groups );
		$labels = array_intersect_key( DataRegistry::addon_groups(), array_flip( $parts ) );

		if ( [] !== $labels ) {
			self::write_chunk( $out, '"' . DataRegistry::ADDON_GROUPS_KEY . '": ' . self::encode_or_fail( $labels, DataRegistry::ADDON_GROUPS_KEY ) . ',' . "\n" );
		}

		if ( in_array( 'settings', $sections, true ) ) {
			$settings = ExportItems::option( 'perflocale_settings', [] );

			if ( is_array( $settings ) ) {
				$settings = self::without_hidden_paths( self::redact_credentials( $settings, 0, false ) );
			}

			self::write_chunk( $out, '"settings": ' . self::encode_or_fail( $settings, 'settings' ) . ',' . "\n" );

			$proofs = is_array( $stored ) && is_array( $addon_settings ) ? self::entry_proofs( $stored, $addon_settings ) : [];

			self::write_chunk( $out, '"addon_settings": ' . self::encode_or_fail( $addon_settings, 'addon_settings' ) . ',' . "\n" );

			if ( [] !== $proofs ) {
				self::write_chunk( $out, '"addon_settings_proof": ' . self::encode_or_fail( $proofs, 'addon_settings_proof' ) . ',' . "\n" );
			}

			// The import names them: the file does not hold their settings.
			if ( [] !== $this->left_out ) {
				self::write_chunk( $out, '"addon_settings_left_out": ' . self::encode_or_fail( $this->left_out, 'addon_settings_left_out' ) . ',' . "\n" );
			}

			// The disabled add-ons travel too, else a clone is "configured but disabled"; an empty list means none disabled.
			$disabled_addons = (array) ExportItems::option( 'perflocale_disabled_addons', [] );
			self::write_chunk( $out, '"disabled_addons": ' . self::encode_or_fail( array_values( array_filter( array_map( 'strval', $disabled_addons ) ) ), 'disabled_addons' ) . ',' . "\n" );
		}

		if ( in_array( 'roles', $sections, true ) ) {
			self::write_chunk( $out, '"roles": ' . self::encode_or_fail( self::snapshot_roles(), 'roles' ) . ',' . "\n" );
		}

		[ $tables, $scopes ] = self::tables_for( $sections );

		// The sections' options and meta (ExportItems) follow the tables as row lists, then each add-on part's lists.
		$items   = DataRegistry::section_row_lists( ...array_values( array_map( 'strval', $sections ) ) );
		$members = [];

		foreach ( $parts as $part ) {
			foreach ( DataRegistry::part_row_lists( $part ) as $list ) {
				$members[] = [ $part, $list ];
			}
		}

		self::write_chunk( $out, '"data": {' . "\n" );

		$table_count = count( $tables ) + count( $items ) + count( $members );
		$i           = 0;

		foreach ( $tables as $table_name ) {
			$is_last = ( $i === $table_count - 1 );
			$this->export_table( $out, $table_name, $is_last, $scopes[ $table_name ] ?? null );
			++$i;
		}

		$shared = array_values( array_diff( $sections, [ DataRegistry::ADDON_SECTION ] ) );

		foreach ( $items as $pseudo ) {
			$is_last = ( $i === $table_count - 1 );
			$kind    = (string) array_search( $pseudo, DataRegistry::ROW_LISTS, true );
			self::export_item_rows( $out, $pseudo, $pseudo, self::row_list_items( $kind, $shared ), $is_last );
			++$i;
		}

		foreach ( $members as [ $part, $pseudo ] ) {
			$is_last = ( $i === $table_count - 1 );
			$kind    = (string) array_search( $pseudo, DataRegistry::ROW_LISTS, true );
			self::export_item_rows( $out, DataRegistry::part_member( $part, $pseudo ), $pseudo, self::part_items( $kind, $part ), $is_last );
			++$i;
		}

		self::write_chunk( $out, '}' );

		/**
		 * Filter the extra top-level sections an add-on adds to the export envelope.
		 *
		 * Section name => JSON-serialisable value; the `perflocale/import/section/<name>` action imports it.
		 * Names in DataExporter::RESERVED_SECTION_KEYS are dropped.
		 *
		 * @hook  perflocale/export/sections
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $external_sections Empty by default.
		 * @param array{
		 *     requested: array<int,string>,
		 *     format_version: int,
		 * } $context Information about the in-progress export.
		 * @return array<string, mixed>
		 */
		$external_sections = (array) apply_filters(
			'perflocale/export/sections',
			[],
			[
				'requested'      => $sections,
				'format_version' => $this->format,
			]
		);

		foreach ( $external_sections as $name => $payload ) {
			// Add-ons append, never replace a reserved key; the charset keeps the import hook name well-formed.
			if (
				! is_string( $name )
				|| $name === ''
				|| in_array( $name, self::RESERVED_SECTION_KEYS, true )
				|| ! preg_match( '/^[A-Za-z0-9_-]+$/', $name )
			) {
				continue;
			}

			// Lossless, as every core section: an unencodable section stops the export.
			$encoded = self::encode_or_fail( $payload, 'add-on section ' . $name );

			self::write_chunk( $out, ',' . "\n" );
			// The key is encoded too, so the envelope is well-formed by construction.
			self::write_chunk( $out, self::encode_or_fail( (string) $name, 'addon section name' ) . ': ' . $encoded );
		}

		self::write_chunk( $out, "\n}\n" );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * The tables a set of sections exports, and the type scope of each.
	 *
	 * @param array<int, string> $sections Section keys.
	 * @return array{0: array<int, string>, 1: array<string, string|null>} Tables in export order; table => type scope (null = whole table).
	 */
	private static function tables_for( array $sections ): array {
		$tables = [];
		$scopes = [];

		$all = self::sections();

		foreach ( $sections as $section ) {
			if ( ! isset( $all[ $section ] ) ) {
				continue;
			}

			foreach ( $all[ $section ]['tables'] as $table_name ) {
				$tables[] = $table_name;

				$scope = $all[ $section ]['type_scope'][ $table_name ] ?? null;

				// Widest claim wins in any section order: an unscoped claim (null) needs every row.
				if ( $scope === null || ! array_key_exists( $table_name, $scopes ) ) {
					$scopes[ $table_name ] = $scope;
				}
			}
		}

		return [ array_values( array_unique( $tables ) ), $scopes ];
	}

	/**
	 * Rows the tables of these sections hold (each type-scoped table counts its slice): an export's size in rows.
	 *
	 * Options and meta row lists are not counted. One COUNT per table.
	 *
	 * @param array<int, string>      $sections Section keys. Empty, with no group either, = all.
	 * @param array<int, string>|null $groups   Group parts, or null.
	 * @return int|null Null when a count is not a whole non-negative number (a failed read never counts as 0).
	 */
	public function row_count( array $sections = [], ?array $groups = null ): ?int {
		$wpdb = Typed::wpdb();

		[ $tables, $scopes ] = self::tables_for( $this->normalize_sections( $sections, $groups )[0] );

		$total = 0;

		foreach ( $tables as $table_name ) {
			$scope = $scopes[ $table_name ] ?? null;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$count = null === $scope
				? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( $table_name ) ) )
				: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s', Schema::table( $table_name ), $scope ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			// Scalar::str(): a driver or drop-in may answer an int instead of a string.
			$rows = \PerfLocale\Util\Scalar::parse_int( \PerfLocale\Util\Scalar::str( $count ) );

			if ( null === $rows || $rows < 0 ) {
				return null;
			}

			$total += $rows;
		}

		return $total;
	}

	/**
	 * About how many bytes an export of these sections would write, for the screen's import size warning.
	 *
	 * Each table's row count times the average encoded size of its first 200 rows: two queries per table.
	 *
	 * @param array<int, string> $sections Section keys. Empty = all.
	 * @return int
	 */
	public function estimate_bytes( array $sections = [] ): int {
		$wpdb = Typed::wpdb();

		[ $tables, $scopes ] = self::tables_for( $this->normalize_sections( $sections, null )[0] );

		// The envelope, settings and roles: small next to any table.
		$total = 8192;

		foreach ( $tables as $table_name ) {
			$full_table = Schema::table( $table_name );
			$scope      = $scopes[ $table_name ] ?? null;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$count = null === $scope
				? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $full_table ) )
				: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s', $full_table, $scope ) );
			$count = is_numeric( $count ) ? (int) $count : 0;

			$this->counted[ $table_name ] = $count;

			if ( $count <= 0 ) {
				continue;
			}

			// pending_changes values are counted by their sizes, never read: one can be megabytes.
			[ $select, $select_args ] = self::select_of( $table_name, 0 );

			$sample = null === $scope
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- select_of()'s fixed SQL.
				? $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $select . ' FROM %i LIMIT 200', array_merge( $select_args, [ $full_table ] ) ), ARRAY_A )
				: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s LIMIT 200', $full_table, $scope ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( ! is_array( $sample ) || [] === $sample ) {
				continue;
			}

			$bytes = 0;

			foreach ( $sample as $row ) {
				$bytes += strlen( (string) wp_json_encode( 'pending_changes' === $table_name ? self::automation_export_row( (array) $row ) : $row ) ) + 2;

				foreach ( [ 'payload', 'summary' ] as $column ) {
					$size   = \PerfLocale\Util\Scalar::int( ( (array) $row )[ $column . '_bytes' ] ?? 0 );
					$bytes += $size <= self::MAX_IMPORT_VALUE_BYTES && ( 'summary' === $column || 'pending' === ( ( (array) $row )['status'] ?? '' ) ) ? $size : 0;
				}
			}

			$total += (int) ceil( $bytes / count( $sample ) * $count );
		}

		return $total;
	}

	/**
	 * Rows the last estimate_bytes() counted in a table (0 when it did not count it).
	 *
	 * @param string $table_name Table name without prefix.
	 * @return int
	 */
	public function counted_rows( string $table_name ): int {
		return $this->counted[ $table_name ] ?? 0;
	}

	/**
	 * Write one row list of options or meta (see ExportItems).
	 *
	 * @param resource                                                                                             $out     Output stream.
	 * @param string                                                                                               $member  The `data` member it is written as.
	 * @param string                                                                                               $pseudo  Row list (ROW_LISTS value).
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5: string}> $items   The items it carries.
	 * @param bool                                                                                                 $is_last Whether this is the last member of `data`.
	 * @return void
	 * @throws \RuntimeException When a read fails or a row cannot be encoded.
	 */
	private static function export_item_rows( $out, string $member, string $pseudo, array $items, bool $is_last ): void {
		self::write_chunk( $out, self::encode_or_fail( $member, 'row list name' ) . ': [' . "\n" );

		$first = true;

		foreach ( ExportItems::export_rows( $pseudo, $items ) as $row ) {
			self::write_chunk( $out, ( $first ? '' : ',' . "\n" ) . self::encode_or_fail( $row, $member . ' row' ) );
			$first = false;
		}

		self::write_chunk( $out, "\n" . ']' . ( $is_last ? '' : ',' ) . "\n" );
	}

	/**
	 * Add each row's object fingerprint (ObjectFingerprint::FIELD).
	 *
	 * @param array<int, array<string, mixed>> $rows        Rows of one batch.
	 * @param string                           $type_column The column that says whether `object_id` is a post or a term.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException When a fingerprint read did not run (a row without one would import as unchecked).
	 */
	public static function with_fingerprints( array $rows, string $type_column ): array {
		$ids = [];

		foreach ( $rows as $row ) {
			$kind = ObjectFingerprint::kind( $row[ $type_column ] ?? null );

			if ( '' !== $kind && is_numeric( $row['object_id'] ?? null ) ) {
				$ids[ $kind ][] = (int) $row['object_id'];
			}
		}

		$found = [];

		foreach ( $ids as $kind => $list ) {
			$unread         = '';
			$found[ $kind ] = ObjectFingerprint::for_ids( $kind, $list, $unread );

			if ( '' !== $unread ) {
				ExportItems::read_failed( $unread );
			}
		}

		foreach ( $rows as $i => $row ) {
			$kind = ObjectFingerprint::kind( $row[ $type_column ] ?? null );
			$id   = is_numeric( $row['object_id'] ?? null ) ? (int) $row['object_id'] : 0;

			if ( '' !== $kind && isset( $found[ $kind ][ $id ] ) ) {
				$rows[ $i ][ ObjectFingerprint::FIELD ] = $found[ $kind ][ $id ];
			}
		}

		return $rows;
	}

	/**
	 * The select list of a table read and its arguments: `*`, or for pending_changes its columns with `previous`, a
	 * decided row's `payload` and any value over `$inline` bytes left in the database (megabytes per row), plus their sizes.
	 *
	 * @param string $table_name Unprefixed table name.
	 * @param int    $inline     Bytes up to which payload and summary are read in the row.
	 * @return array{0: literal-string, 1: list<int>}
	 */
	private static function select_of( string $table_name, int $inline ): array {
		if ( 'pending_changes' !== $table_name ) {
			return [ '*', [] ];
		}

		$sqlite = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
		$p      = $sqlite ? 'LENGTH(HEX(payload)) / 2' : 'LENGTH(payload)';
		$s      = $sqlite ? 'LENGTH(HEX(summary)) / 2' : 'LENGTH(summary)';

		return [ self::PENDING_CHANGES_HEAD . ", CASE WHEN status = 'pending' AND {$p} <= %d THEN payload ELSE '' END AS payload, CASE WHEN {$s} <= %d THEN summary ELSE '' END AS summary, " . self::PENDING_CHANGES_TAIL . ", CASE WHEN status = 'pending' THEN {$p} ELSE 0 END AS payload_bytes, {$s} AS summary_bytes", [ $inline, $inline ] ];
	}

	/**
	 * A pending_changes row with each value its page left out read alone (one at a time, so a page never holds them);
	 * a value over the importer's limit stays out (automation_export_row() sees its size).
	 *
	 * @param array<mixed> $row    Row of a select_of() read.
	 * @param int          $inline The bytes the page read inline.
	 * @param string       $table  Full table name.
	 * @return array<mixed>
	 * @throws \RuntimeException When the read fails, so a value is never exported empty.
	 */
	private static function with_large_values( array $row, int $inline, string $table ): array {
		$read = [];

		foreach ( [ 'payload', 'summary' ] as $column ) {
			$size = \PerfLocale\Util\Scalar::int( $row[ $column . '_bytes' ] ?? 0 );

			if ( $size > $inline && $size <= self::MAX_IMPORT_VALUE_BYTES ) {
				$read[] = $column;
			}
		}

		if ( [] === $read ) {
			return $row;
		}

		$wpdb = Typed::wpdb();

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Column names from the fixed list above.
		$values = ExportItems::confirmed( $wpdb->prepare( 'SELECT ' . implode( ', ', $read ) . ' FROM %i WHERE id = %d', $table, \PerfLocale\Util\Scalar::int( $row['id'] ?? 0 ) ), 'a value of table "' . $table . '"' )[0] ?? null;

		if ( null === $values ) {
			throw new \RuntimeException( esc_html( sprintf( 'PerfLocale export: reading a value of table "%s" failed (row gone) - refusing to emit a partial export.', $table ) ) );
		}

		foreach ( $read as $column ) {
			$row[ $column ] = \PerfLocale\Util\Scalar::str( $values[ $column ] ?? '' );
		}

		return $row;
	}

	/**
	 * A strings row as exported: a full server path in file_path becomes the scanner's relative form.
	 *
	 * @param array<mixed> $row Table row.
	 * @return array<mixed>
	 */
	private static function strings_export_row( array $row ): array {
		require_once __DIR__ . '/../Util/FilePath.php';

		$path = $row['file_path'] ?? null;

		if ( is_string( $path ) && \PerfLocale\Util\FilePath::is_absolute( $path ) ) {
			$row['file_path'] = \PerfLocale\Strings\StringScanner::stored_path( $path );
		}

		return $row;
	}

	/**
	 * The exported form of one automation change: never `previous`, `payload` only for a pending change, no intent.
	 * A pending payload or summary over the importer's per-value limit travels as superseded (`export_too_large`),
	 * so the rest of the file is never refused.
	 *
	 * @param array<mixed> $row Table row.
	 * @return array<mixed>
	 */
	private static function automation_export_row( array $row ): array {
		$row['previous'] = null;
		$summary_large   = \PerfLocale\Util\Scalar::int( $row['summary_bytes'] ?? 0 ) > self::MAX_IMPORT_VALUE_BYTES || strlen( \PerfLocale\Util\Scalar::str( $row['summary'] ?? '' ) ) > self::MAX_IMPORT_VALUE_BYTES;
		$payload_large   = \PerfLocale\Util\Scalar::int( $row['payload_bytes'] ?? 0 ) > self::MAX_IMPORT_VALUE_BYTES || strlen( \PerfLocale\Util\Scalar::str( $row['payload'] ?? '' ) ) > self::MAX_IMPORT_VALUE_BYTES;

		unset( $row['payload_bytes'], $row['summary_bytes'] );

		if ( $summary_large ) {
			$row['summary'] = '{"export_too_large":true}';
		}

		if ( 'string' === ( $row['object_type'] ?? '' ) && in_array( $row['result_status'] ?? '', \PerfLocale\Database\Repository\PendingChangeRepository::INTENTS, true ) ) {
			$row['result_status'] = '';
		}

		if ( 'pending' !== ( $row['status'] ?? '' ) ) {
			$row['payload'] = '';

			return $row;
		}

		if ( $summary_large || $payload_large ) {
			$row['payload']    = '';
			$row['status']     = 'superseded';
			$row['reason']     = 'export_too_large';
			$row['decided_at'] = gmdate( 'Y-m-d H:i:s' );
		}

		return $row;
	}

	/**
	 * Export a single table in batches.
	 *
	 * @param resource    $out Output stream.
	 * @param string      $table_name Short table name (without prefix).
	 * @param bool        $is_last Whether this is the last table.
	 * @param string|null $type_scope Emit only the rows whose `type` column holds this value; null emits the whole table.
	 * @return void
	 * @throws \RuntimeException When a batch SELECT fails, so a partial table never passes as a complete one.
	 */
	private function export_table( $out, string $table_name, bool $is_last, ?string $type_scope = null ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming to the export file requires direct PHP file functions.
		$wpdb = Typed::wpdb();

		$full_table = Schema::table( $table_name );

		self::write_chunk( $out, '"' . $table_name . '": [' . "\n" );

		// Keyset cursors: every export table has an `id` PK except string_translations, keyed on (string_id, language_id).
		$has_id    = ( 'string_translations' !== $table_name );
		$last_id   = 0;
		$last_str  = 0;
		$last_lang = 0;
		$first_row = true;

		/**
		 * Rows read per batch during a streaming export, clamped to 50-10000.
		 *
		 * Higher values mean fewer queries; lower values a smaller peak memory.
		 *
		 * @hook perflocale/export/batch_size
		 * @param int    $size       Default 1000.
		 * @param string $table_name Table being exported, so callers can vary the size per table.
		 */
		$batch_size = (int) apply_filters( 'perflocale/export/batch_size', self::BATCH_SIZE, $table_name );
		$batch_size = max( 50, min( 10000, $batch_size ) );
		$fp_column  = self::fingerprint_columns()[ $table_name ] ?? null;
		$inline     = intdiv( self::PENDING_PAGE_BYTES, 2 * $batch_size );

		[ $select, $select_args ] = self::select_of( $table_name, $inline );

		do {
			// Keyset, not OFFSET: OFFSET is O(n^2), and a concurrent write shifts its window so rows are skipped or duplicated.
			if ( $has_id && $type_scope !== null ) {
				// Owned slice of a polymorphic table: the type is bound as a value, so the scope cannot widen the query.
				$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE type = %s AND id > %d ORDER BY id ASC LIMIT %d', $full_table, $type_scope, $last_id, $batch_size );
			} elseif ( $has_id ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- select_of()'s fixed SQL brings its own placeholders; the array holds their values.
				$sql = $wpdb->prepare( 'SELECT ' . $select . ' FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', array_merge( $select_args, [ $full_table, $last_id, $batch_size ] ) );
			} else {
				$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE string_id > %d OR ( string_id = %d AND language_id > %d ) ORDER BY string_id ASC, language_id ASC LIMIT %d', $full_table, $last_str, $last_str, $last_lang, $batch_size );
			}

			// Only rows of this very SELECT (Readback): a failed or cancelled read is not an empty table, whose
			// Replace restore would empty it. See docs-ai/11-code-rationale.md, "DataExporter: failed batch read".
			$rows = ExportItems::confirmed( $sql, 'table "' . $table_name . '"' );

			// Rows naming a post or term by ID carry its fingerprint (ObjectFingerprint), one query per kind and batch.
			if ( null !== $fp_column && [] !== $rows ) {
				$rows = self::with_fingerprints( Typed::rows( $rows ), $fp_column );
			}

			if ( 1 === $this->format && 'strings' === $table_name ) {
				$rows = $this->legacy_rows( $rows );
			}

			foreach ( $rows as $row ) {
				if ( 'pending_changes' === $table_name ) {
					$row = self::automation_export_row( self::with_large_values( $row, $inline, $full_table ) );
				}

				if ( 'strings' === $table_name ) {
					$row = self::strings_export_row( $row );
				}

				if ( ! $first_row ) {
					self::write_chunk( $out, ',' . "\n" );
				}

				self::write_chunk( $out, self::encode_or_fail( $row, 'table row' ) );
				$first_row = false;
			}

			// Advance the keyset cursor to this batch's last row.
			if ( $rows !== [] ) {
				$tail = end( $rows );

				if ( $has_id ) {
					$last_id = (int) $tail['id'];
				} else {
					$last_str  = (int) $tail['string_id'];
					$last_lang = (int) $tail['language_id'];
				}
			}

			$got_full_batch = ( count( $rows ) === $batch_size );
		} while ( $got_full_batch );

		if ( 1 === $this->format && 'strings' === $table_name ) {
			$this->legacy_unique();
		}

		self::write_chunk( $out, "\n" . ']' . ( $is_last ? '' : ',' ) . "\n" );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
}
