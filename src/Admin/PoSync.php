<?php
/**
 * Gettext PO export and import of the strings and string_translations tables.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Database\Repository\StringRepository;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts between the string tables and PO files, one language per file. The text domain travels as a
 * `#. domain:` comment and, when not default, in msgctxt; carriage returns become `\n` (lossless: JSON export).
 * Docs: docs-ai/11-code-rationale.md, "PoSync: PO round trip".
 */
final class PoSync {

	/**
	 * Comment prefix carrying the `domain` column through PO files.
	 */
	private const DOMAIN_PREFIX = 'domain: ';

	/**
	 * Separator of the text domain folded into msgctxt, so entries sharing (context, msgid) across domains stay
	 * distinct; domains are slugs and never contain it.
	 */
	private const CTX_DOMAIN_SEP = '|';

	/**
	 * PO entries per batch whose held translations are read together.
	 */
	private const HELD_BATCH = 250;

	/**
	 * Most values in one pairing read of an export: under SQLite's old 999-variable limit.
	 */
	private const PAIR_READ_VALUES = 500;

	/**
	 * Fold a non-default text domain into msgctxt (PO keys entries by (context, msgid) only); the default domain keeps
	 * its bare context or null.
	 *
	 * @param string $domain  Text domain.
	 * @param string $context Gettext context.
	 * @return string|null
	 */
	private static function compose_context( string $domain, string $context ): ?string {
		if ( $domain !== '' && $domain !== 'default' ) {
			return $domain . self::CTX_DOMAIN_SEP . $context;
		}

		return $context !== '' ? $context : null;
	}

	/**
	 * Reverse compose_context(), only when the prefix is exactly the entry's comment domain, so a foreign context that
	 * contains the separator is left alone.
	 *
	 * @param string $raw_context The msgctxt as read from the PO file.
	 * @param string $domain      Domain from the entry's `domain:` comment.
	 * @return string
	 */
	private static function decompose_context( string $raw_context, string $domain ): string {
		if ( $domain === '' || $domain === 'default' ) {
			return $raw_context;
		}

		$prefix = $domain . self::CTX_DOMAIN_SEP;

		if ( str_starts_with( $raw_context, $prefix ) ) {
			return substr( $raw_context, strlen( $prefix ) );
		}

		return $raw_context;
	}

	/**
	 * Export every translation for one language as a PO file.
	 *
	 * @param string             $path            Output path.
	 * @param string             $lang_slug       Target language slug (matches `languages.slug`).
	 * @param string             $domain          Optional domain filter; empty = all domains.
	 * @param array              $report          Receives the export report.
	 * @param array<int, string> $exclude_domains Domains left out of the export (the ones the exporting user may not see).
	 * @return int|false Bytes written, or false on failure.
	 * @phpstan-param array<int, string> $exclude_domains
	 */
	public static function export_to_file( string $path, string $lang_slug, string $domain = '', array &$report = [], array $exclude_domains = [] ) {
		self::load_pomo();

		// Set on every exit path, so a caller can read it without checking the return value.
		$report = [
			'emitted'               => 0,
			'rows'                  => 0,
			'unhashable'            => 0,
			'unhashable_ids'        => [],
			'dup_groups'            => 0,
			'dup_rows'              => 0,
			'forms_not_written'     => 0,
			'forms_not_written_ids' => [],
		];

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$lang = self::resolve_language( $wpdb, $lang_slug );

		if ( ! $lang ) {
			return false;
		}

		$strings      = Schema::table( 'strings' );
		$translations = Schema::table( 'string_translations' );
		$locale       = (string) $lang->locale;
		$nplurals     = \PerfLocale\Strings\PluralRules::nplurals( $locale );

		$where = '1=1';
		$args  = [ (int) $lang->id ];

		if ( $domain !== '' ) {
			$where .= ' AND s.domain = %s';
			$args[] = $domain;
		}

		$exclude_domains = array_values( array_unique( array_filter( $exclude_domains, static fn( string $d ): bool => '' !== $d ) ) );

		if ( $domain !== '' && in_array( $domain, $exclude_domains, true ) ) {
			// A domain the user may not see: an empty file says so; a file of someone else's strings would not.
			$where .= ' AND 1=0';
		} else {
			[ $deny_sql, $deny_args ] = self::exclusion( 's.domain', $exclude_domains );
			$where                   .= $deny_sql;
			$args                     = array_merge( $args, $deny_args );
		}

		$pairs = self::plural_pairs( $strings, $domain, $exclude_domains );

		if ( null === $pairs ) {
			return false;
		}

		[ $plural_of, $singular_of ] = $pairs;
		$written                     = [];

		// The header through core's PO class, as every gettext consumer writes it.
		$po = new \PO();

		$po->set_header( 'Project-Id-Version', 'PerfLocale ' . ( defined( 'PERFLOCALE_VERSION' ) ? PERFLOCALE_VERSION : '0.0' ) );
		$po->set_header( 'Language', $locale );
		$po->set_header( 'MIME-Version', '1.0' );
		$po->set_header( 'Content-Type', 'text/plain; charset=UTF-8' );
		$po->set_header( 'Content-Transfer-Encoding', '8bit' );
		// Every plural entry carries exactly this nplurals of msgstr (msgfmt -c refuses any other count).
		$po->set_header( 'Plural-Forms', \PerfLocale\Strings\PluralRules::header( $locale ) );
		$po->set_header( 'X-Generator', 'PerfLocale' );

		if ( ! self::plural_rule_known( $locale ) ) {
			$po->set_comment_before_headers( sprintf( 'No plural rule is known for %s: nplurals=2 (n != 1) is assumed. Check Plural-Forms before translating.', $locale ) );
		}

		// Keyset batches written as produced (memory: one batch), into a sibling temp renamed over $path on success.
		$tmp = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming write; WP_Filesystem has no streaming API.
		$fh = fopen( $tmp, 'xb' );

		if ( ! $fh ) {
			return false;
		}

		$bytes = 0;
		$write = static function ( string $data ) use ( $fh, &$bytes ): bool {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write.
			$ok     = fwrite( $fh, $data ) === strlen( $data );
			$bytes += strlen( $data );

			return $ok;
		};
		$abort = static function () use ( $fh, $tmp ): bool {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
			fclose( $fh );
			wp_delete_file( $tmp );

			return false;
		};

		if ( ! $write( $po->export_headers() ) ) {
			return $abort();
		}

		$cursor = 0;

		/**
		 * Filter the rows per keyset batch of the PO export (default 1000, clamped): more rows, fewer queries and more memory.
		 *
		 * @hook perflocale/strings/po_export_batch_size
		 * @param int $batch_size Default 1000.
		 */
		$batch_size = (int) apply_filters( 'perflocale/strings/po_export_batch_size', 1000 );
		$batch_size = max( 100, min( 10000, $batch_size ) );

		do {
			// Cursor and batch size are internal integers cast into the query; the language id and domain stay placeholders.
			$cursor_sql = (int) $cursor;
			$limit_sql  = (int) $batch_size;

			// Placeholder order: the two %i tables, the %d language and any %s of $where (in $args), then cursor and batch size.
			// $where is built from literals only.
			$q_args = array_merge( [ $strings, $translations ], $args, [ $cursor_sql, $limit_sql ] );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = self::read_rows(
				$wpdb,
				$wpdb->prepare(
					"SELECT s.id, s.original, s.original_hash, s.context, s.domain, COALESCE(t.translation, '') AS translation, t.extra_forms
				 FROM %i s
				 LEFT JOIN %i t ON t.string_id = s.id AND t.language_id = %d
				 WHERE {$where} AND s.id > %d
				 ORDER BY s.id
				 LIMIT %d",
					...$q_args
				)
			);
			// phpcs:enable

			// Unread (failed, or cancelled with another statement's rows left): no file rather than a truncated or foreign one.
			if ( null === $rows ) {
				return $abort();
			}

			$page = [];

			foreach ( $rows as $row ) {
				$page[ (int) self::field( $row, 'id' ) ] = $row;
			}

			foreach ( $rows as $row ) {
				$cursor  = (int) self::field( $row, 'id' );
				$partner = $plural_of[ $cursor ] ?? $singular_of[ $cursor ] ?? 0;

				// A pair is written at its earlier row; the later one is skipped only then, so a partner deleted meanwhile
				// leaves the other row as its own entry.
				if ( $partner > 0 && $partner < $cursor && isset( $written[ $partner ] ) ) {
					unset( $written[ $partner ] );
					continue;
				}

				$pair_row = $partner > $cursor ? ( $page[ $partner ] ?? self::export_row( $strings, $translations, $where, $args, $partner ) ) : null;

				if ( false === $pair_row ) {
					return $abort();
				}

				$entry_rows = [ $row ];

				if ( null !== $pair_row ) {
					$written[ $cursor ]  = true;
					[ $single, $plural ] = isset( $plural_of[ $cursor ] ) ? [ $row, $pair_row ] : [ $pair_row, $row ];
					$entry_rows          = [ $single, $plural ];
					$forms               = array_merge( [ self::field( $single, 'translation' ), self::field( $plural, 'translation' ) ], self::decode_extra_forms( self::field( $plural, 'extra_forms' ) ) );
					$entries             = [ self::plural_entry( $single, $plural, array_pad( array_slice( $forms, 0, $nplurals ), $nplurals, '' ) ) ];

					// A 1-form language has no msgstr[1]: the plural row's own text stays a flat entry.
					if ( 1 === $nplurals && self::field( $plural, 'translation' ) !== '' ) {
						$entries[] = self::flat_entry( $plural );
					}

					$unwritten = array_slice( $forms, max( 2, $nplurals ) );
				} else {
					$entries   = [ self::flat_entry( $row ) ];
					$unwritten = self::decode_extra_forms( self::field( $row, 'extra_forms' ) );
				}

				// Stored forms the file has no msgstr for; an import of it keeps them.
				if ( [] !== array_filter( $unwritten, static fn( string $form ): bool => $form !== '' ) ) {
					++$report['forms_not_written'];

					if ( count( $report['forms_not_written_ids'] ) < 20 ) {
						$report['forms_not_written_ids'][] = (int) self::field( $entry_rows[ count( $entry_rows ) - 1 ], 'id' );
					}
				}

				foreach ( $entries as $entry ) {
					$serialized = \PO::export_entry( $entry );

					if ( ! is_string( $serialized ) || $serialized === '' ) {
						continue; // False for an entry core cannot serialise.
					}

					// One blank line between entries, as core's PO::export().
					if ( ! $write( "\n\n" . $serialized ) ) {
						return $abort();
					}
					++$report['emitted'];
				}

				$report['rows'] += count( $entry_rows );

				/*
				 * A row whose stored original_hash is not the hash of its `original` would get a phantom twin on re-import (the
				 * importer hashes the msgid it reads); counted per row, retaining nothing. The raw original is hashed; a row still
				 * under the old identity rule is not counted, as the import moves it.
				 */
				foreach ( $entry_rows as $entry_row ) {
					if ( ! in_array( self::field( $entry_row, 'original_hash' ), StringRepository::identity_hashes( self::field( $entry_row, 'domain' ), self::field( $entry_row, 'context' ), self::field( $entry_row, 'original' ) ), true ) ) {
						++$report['unhashable'];

						if ( count( $report['unhashable_ids'] ) < 20 ) {
							$report['unhashable_ids'][] = (int) self::field( $entry_row, 'id' );
						}
					}
				}
			}
		} while ( count( $rows ) === $batch_size );

		/*
		 * Rows composing to the same (msgctxt, msgid) collapse into one PO entry: counted in SQL over the loop's WHERE, as an
		 * in-PHP set would materialise the corpus the keyset loop avoids.
		 */
		// ReplacementsWrongNumber is a false positive here: six placeholders, six values, passed through a spread the
		// sniff counts as one argument.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// CAST AS BINARY, not the BINARY operator: the SQLite integration's translator refuses `BINARY REPLACE(`. The domain
		// test is byte-exact too, as compose_context(): under a *_ci or NOCASE column `DEFAULT` would equal `default`.
		// Context '0' groups with '': core's PO::export_entry() writes no msgctxt for a falsy one.
		$dupes = self::read_rows(
			$wpdb,
			$wpdb->prepare(
				"SELECT COUNT(*) AS grps, COALESCE(SUM(c), 0) AS rows_in_grps FROM (
					SELECT COUNT(*) AS c
					FROM %i s
					WHERE {$where} AND s.original <> ''
					GROUP BY CAST( CASE WHEN CAST( s.domain AS BINARY ) NOT IN ( CAST( '' AS BINARY ), CAST( 'default' AS BINARY ) ) THEN CONCAT( s.domain, %s, s.context ) WHEN CAST( s.context AS BINARY ) = CAST( '0' AS BINARY ) THEN '' ELSE s.context END AS BINARY ),
						CAST( REPLACE( REPLACE( s.original, %s, %s ), %s, %s ) AS BINARY )
					HAVING COUNT(*) > 1
				) d",
				// $args[0] is the row query's language id; this aggregate has no such join, so only the domain filter is bound.
				...array_merge( [ $strings ], array_slice( $args, 1 ), [ self::CTX_DOMAIN_SEP, "\r\n", "\n", "\r", "\n" ] )
			)
		);
		// phpcs:enable

		// An aggregate answers one row: anything else is unread, and the file is not published without its report.
		if ( null === $dupes || 1 !== count( $dupes ) ) {
			return $abort();
		}

		$report['dup_groups'] = (int) self::field( $dupes[0], 'grps' );
		$report['dup_rows']   = (int) self::field( $dupes[0], 'rows_in_grps' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Streaming write.
		$ok = fflush( $fh );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
		$ok = fclose( $fh ) && $ok;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The mode put_contents() gave the file.
		$ok = $ok && chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publish of the file written above.
		if ( ! $ok || ! rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );

			return false;
		}

		return $bytes;
	}

	/**
	 * One row as its own entry. Carriage returns out: core's PO::poify() does not escape \r, and one raw CR makes the
	 * whole file unparseable.
	 *
	 * @param mixed $row Export row (original, context, domain, translation).
	 * @return \Translation_Entry
	 */
	private static function flat_entry( $row ): \Translation_Entry {
		return new \Translation_Entry(
			[
				'singular'           => self::normalise_newlines( self::field( $row, 'original' ) ),
				'context'            => self::compose_context( self::field( $row, 'domain' ), self::field( $row, 'context' ) ),
				'translations'       => [ self::normalise_newlines( self::field( $row, 'translation' ) ) ],
				'extracted_comments' => self::DOMAIN_PREFIX . self::field( $row, 'domain' ),
			]
		);
	}

	/**
	 * A singular and plural row as one gettext plural entry; the msgctxt is the base context entry_to_forms() reads back.
	 *
	 * @param mixed              $single Singular row.
	 * @param mixed              $plural Plural row ('plural' or '<ctx> (plural)').
	 * @param array<int, string> $forms  msgstr[0..nplurals-1].
	 * @return \Translation_Entry
	 */
	private static function plural_entry( $single, $plural, array $forms ): \Translation_Entry {
		$context = self::field( $plural, 'context' );
		$base    = 'plural' === $context ? '' : substr( $context, 0, -strlen( ' (plural)' ) );
		$msgctxt = self::compose_context( self::field( $single, 'domain' ), $base );
		$args    = [
			'singular'           => self::normalise_newlines( self::field( $single, 'original' ) ),
			'plural'             => self::normalise_newlines( self::field( $plural, 'original' ) ),
			'translations'       => array_values( array_map( static fn( string $form ): string => self::normalise_newlines( $form ), $forms ) ),
			'extracted_comments' => self::DOMAIN_PREFIX . self::field( $single, 'domain' ),
		];

		if ( null !== $msgctxt ) {
			$args['context'] = $msgctxt;
		}

		return new \Translation_Entry( $args );
	}

	/**
	 * A column of a database row as a string ('' when missing or NULL).
	 *
	 * @param mixed  $row Row object.
	 * @param string $key Column.
	 * @return string
	 */
	private static function field( $row, string $key ): string {
		$value = is_object( $row ) ? ( get_object_vars( $row )[ $key ] ?? null ) : null;

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Stored extra_forms JSON as a list of strings ([] for none or unreadable).
	 *
	 * @param string $json Column value.
	 * @return array<int, string>
	 */
	private static function decode_extra_forms( string $json ): array {
		$forms = $json !== '' ? json_decode( $json, true ) : null;

		return is_array( $forms ) ? array_values( array_map( static fn( $form ): string => is_scalar( $form ) ? (string) $form : '', $forms ) ) : [];
	}

	/**
	 * Whether PluralRules has a rule of its own for the locale (rule_for()'s lookup), not its 2-form fallback.
	 *
	 * @param string $locale Locale.
	 * @return bool
	 */
	private static function plural_rule_known( string $locale ): bool {
		$key  = strtolower( str_replace( '-', '_', $locale ) );
		$base = strtok( $key, '_' );

		return isset( \PerfLocale\Strings\PluralRules::RULES[ $key ] ) || ( is_string( $base ) && isset( \PerfLocale\Strings\PluralRules::RULES[ $base ] ) );
	}

	/**
	 * One export row by id, for a pair whose other row is on a later page, under the export's own WHERE.
	 *
	 * @param string            $strings      The strings table.
	 * @param string            $translations The string_translations table.
	 * @param string            $where        The export's WHERE (literals and placeholders only).
	 * @param array<int, mixed> $args         Its values: the language id, then the WHERE's.
	 * @param int               $id           String id.
	 * @return object|null|false The row, null when gone or left out, false when unread.
	 *
	 * @phpstan-param literal-string $where
	 */
	private static function export_row( string $strings, string $translations, string $where, array $args, int $id ) {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A primary-key read during an export; $where is literals and placeholders.
		$rows = self::read_rows(
			$wpdb,
			$wpdb->prepare(
				"SELECT s.id, s.original, s.original_hash, s.context, s.domain, COALESCE(t.translation, '') AS translation, t.extra_forms
				 FROM %i s
				 LEFT JOIN %i t ON t.string_id = s.id AND t.language_id = %d
				 WHERE {$where} AND s.id = %d",
				...array_merge( [ $strings, $translations ], $args, [ $id ] )
			)
		);
		// phpcs:enable

		if ( null === $rows ) {
			return false;
		}

		return $rows[0] ?? null;
	}

	/**
	 * The rows of exactly this read, as objects; null when it did not run (Readback: a cancelled read leaves
	 * another statement's rows, a restricted one included).
	 *
	 * @param \wpdb       $wpdb Database.
	 * @param string|null $sql  Prepared SELECT.
	 * @return list<object>|null
	 */
	private static function read_rows( \wpdb $wpdb, ?string $sql ): ?array {
		$rows = Readback::select( $wpdb, $sql );

		return null === $rows ? null : array_map( static fn( array $row ): object => (object) $row, $rows );
	}

	/**
	 * A byte-exact exclusion of the denied domains, as Domains::is_restricted() compares: SQL and its values.
	 *
	 * @param string             $column  Domain column.
	 * @param array<int, string> $exclude Denied domains ('' entries dropped).
	 * @return array{0: string, 1: list<string>} ' AND ...' or '' for none.
	 *
	 * @phpstan-param literal-string $column
	 * @phpstan-return array{0: literal-string, 1: list<string>}
	 */
	private static function exclusion( string $column, array $exclude ): array {
		$exclude = array_values( array_unique( array_filter( $exclude, static fn( string $d ): bool => '' !== $d ) ) );

		if ( [] === $exclude ) {
			return [ '', [] ];
		}

		return [ " AND CAST({$column} AS BINARY) NOT IN (" . implode( ',', array_fill( 0, count( $exclude ), 'CAST(%s AS BINARY)' ) ) . ')', $exclude ];
	}

	/**
	 * The singular row of each plural row, as one gettext entry needs them; nothing stores the link, so it is inferred.
	 * Rules: docs-ai/03-features/import-export-and-cli.md, "PO plural entries".
	 *
	 * @param string             $strings The strings table.
	 * @param string             $domain  Domain filter, '' for all.
	 * @param array<int, string> $exclude Denied domains: never read.
	 * @return array{0: array<int, int>, 1: array<int, int>}|null Singular id => plural id, plural id => singular id;
	 *                                                         null when a read failed or was not this statement's.
	 */
	private static function plural_pairs( string $strings, string $domain, array $exclude = [] ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$plural_of                = [];
		$singular_of              = [];
		$cursor                   = 0;
		$suffix                   = ' (plural)';
		[ $deny_sql, $deny_args ] = self::exclusion( 'domain', $exclude );

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Keyset read of an export; the domain clause is a literal with a placeholder; the replacements arrive as one array.
			$rows = self::read_rows(
				$wpdb,
				$wpdb->prepare(
					"SELECT id, domain, context, original, file_path, line_number FROM %i
					 WHERE ( context = 'plural' OR context LIKE %s )" . ( '' !== $domain ? ' AND domain = %s' : '' ) . $deny_sql . ' AND id > %d
					 ORDER BY id
					 LIMIT 1000',
					array_merge( [ $strings, '%' . $suffix ], '' !== $domain ? [ $domain ] : [], $deny_args, [ $cursor ] )
				)
			);
			// phpcs:enable

			if ( null === $rows ) {
				return null;
			}

			$full = count( $rows ) === 1000;
			$page = [];

			foreach ( $rows as $plural ) {
				$cursor  = (int) self::field( $plural, 'id' );
				$context = self::field( $plural, 'context' );
				$text    = self::field( $plural, 'original' );

				// Strict here: SQL compares case-insensitively. A plural of '' or '0' would not make a plural entry.
				if ( 'plural' === $context ) {
					$single_context = 'singular';
				} elseif ( strlen( $context ) > strlen( $suffix ) && str_ends_with( $context, $suffix ) ) {
					$single_context = substr( $context, 0, -strlen( $suffix ) );
				} else {
					continue;
				}

				if ( '' !== $text && '0' !== $text ) {
					$page[ $cursor ] = [ $plural, $single_context ];
				}
			}

			$found = self::singular_candidates( $wpdb, $strings, $page, $exclude );

			if ( null === $found ) {
				return null;
			}

			[ $candidates, $twins ] = $found;

			foreach ( $page as $plural_id => [ $plural, $single_context ] ) {
				$single = self::singular_row( $plural, $single_context, $candidates[ $plural_id ], $plural_of );

				if ( null === $single ) {
					continue;
				}

				// Without its own context the entry's key is the msgid alone, which a context-free string may also use.
				if ( 'singular' === $single_context && [] !== array_intersect_key( $twins, array_flip( StringRepository::identity_hashes( self::field( $plural, 'domain' ), '', self::field( $single, 'original' ) ) ) ) ) {
					continue;
				}

				$single_id                 = (int) self::field( $single, 'id' );
				$plural_of[ $single_id ]   = $plural_id;
				$singular_of[ $plural_id ] = $single_id;
			}
		} while ( $full );

		return [ $plural_of, $singular_of ];
	}

	/**
	 * Every row one page of plural rows may pair with (same domain, singular context, file and line; else the row
	 * just before), read in a few batched queries, and the twin hashes among them (see plural_pairs()).
	 *
	 * @param \wpdb                                  $wpdb    Database.
	 * @param string                                 $strings The strings table.
	 * @param array<int, array{0: mixed, 1: string}> $page    Plural id => [plural row, singular context], in id order.
	 * @param array<int, string>                     $exclude Denied domains: never read.
	 * @return array{0: array<int, array<int, object>>, 1: array<string, true>}|null Plural id => its candidates in id
	 *                                                                             order, and the hashes that exist.
	 */
	private static function singular_candidates( \wpdb $wpdb, string $strings, array $page, array $exclude = [] ): ?array {
		$terms  = [];
		$before = [];

		foreach ( $page as $id => [ $plural, $single_context ] ) {
			$file = self::field( $plural, 'file_path' );

			if ( '' === $file ) {
				$before[] = $id;
				continue;
			}

			$key = self::field( $plural, 'domain' ) . "\0" . $single_context . "\0" . $file;

			$terms[ $key ] ??= [ self::field( $plural, 'domain' ), $single_context, $file, [] ];
			$terms[ $key ][3][ (int) self::field( $plural, 'line_number' ) ] = true;
		}

		$on_line                  = [];
		[ $deny_sql, $deny_args ] = self::exclusion( 'domain', $exclude );

		// SQL matches by collation, so a row is kept under its own exact key; a row two queries return is kept once.
		foreach ( self::line_queries( $strings, $terms ) as [ $sql, $values ] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One read per batch of an export; the clauses are placeholders only.
			$rows = self::read_rows( $wpdb, $wpdb->prepare( $sql . $deny_sql, array_merge( $values, $deny_args ) ) );

			if ( null === $rows ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$on_line[ self::line_key( $row, self::field( $row, 'context' ) ) ][ (int) self::field( $row, 'id' ) ] = $row;
			}
		}

		$previous = self::rows_before( $wpdb, $strings, $before, $exclude );

		if ( null === $previous ) {
			return null;
		}

		// Sorted once per line and shared by its plural rows: a copy per plural row would hold plurals times candidates.
		foreach ( $on_line as $key => $rows ) {
			ksort( $rows );
			$on_line[ $key ] = array_values( $rows );
		}

		$candidates = [];
		$hashes     = [];
		$hashed     = [];
		$state      = get_option( 'perflocale_str_ident' );
		$both       = is_string( $state ) && str_contains( $state, '"phase":"done"' ) ? 1 : 2;

		foreach ( $page as $id => [ $plural, $single_context ] ) {
			$key = '' === self::field( $plural, 'file_path' ) ? '' : self::line_key( $plural, $single_context );

			$candidates[ $id ] = '' === $key ? ( isset( $previous[ $id ] ) ? [ $previous[ $id ] ] : [] ) : ( $on_line[ $key ] ?? [] );

			// A line's rows share the plural's domain (it is in the key): their hashes once per line.
			if ( 'singular' !== $single_context || isset( $hashed[ $key ] ) ) {
				continue;
			}

			if ( '' !== $key ) {
				$hashed[ $key ] = true;
			}

			// While the identity switch-over runs, a row it has not moved yet (other-form hash) is a twin too.
			foreach ( $candidates[ $id ] as $row ) {
				$hashes += array_fill_keys( array_slice( StringRepository::identity_hashes( self::field( $plural, 'domain' ), '', self::field( $row, 'original' ) ), 0, $both ), true );
			}
		}

		$twins = [];

		foreach ( array_chunk( array_keys( $hashes ), self::PAIR_READ_VALUES ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Unique-key read per batch of an export; one %s per hash.
			$found = self::read_rows( $wpdb, $wpdb->prepare( 'SELECT original_hash FROM %i WHERE original_hash IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ')' . $deny_sql, array_merge( [ $strings ], $chunk, $deny_args ) ) );

			if ( null === $found ) {
				return null;
			}

			foreach ( $found as $row ) {
				$twins[ self::field( $row, 'original_hash' ) ] = true;
			}
		}

		return [ $candidates, $twins ];
	}

	/**
	 * The reads of the rows on the lines of file-backed plural rows: (domain, context, file, line IN ...) terms, at most
	 * PAIR_READ_VALUES values per query (a SQLite driver may bind each one).
	 *
	 * @param string                                                                     $strings The strings table.
	 * @param array<string, array{0: string, 1: string, 2: string, 3: array<int, true>}> $terms   Domain, context, file, lines.
	 * @return array<int, array{0: string, 1: array<int, int|string>}> SQL and its values.
	 */
	private static function line_queries( string $strings, array $terms ): array {
		$queries = [];
		$clauses = [];
		$values  = [];

		foreach ( $terms as [ $domain, $context, $file, $lines ] ) {
			foreach ( array_chunk( array_keys( $lines ), self::PAIR_READ_VALUES - 3 ) as $chunk ) {
				if ( [] !== $clauses && count( $values ) + 3 + count( $chunk ) > self::PAIR_READ_VALUES ) {
					$queries[] = [ 'SELECT id, domain, context, original, file_path, line_number FROM %i WHERE ( ' . implode( ' OR ', $clauses ) . ' )', array_merge( [ $strings ], $values ) ];
					$clauses   = [];
					$values    = [];
				}

				$clauses[] = '( domain = %s AND context = %s AND file_path = %s AND line_number IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') )';
				$values    = array_merge( $values, [ $domain, $context, $file ], $chunk );
			}
		}

		if ( [] !== $clauses ) {
			$queries[] = [ 'SELECT id, domain, context, original, file_path, line_number FROM %i WHERE ( ' . implode( ' OR ', $clauses ) . ' )', array_merge( [ $strings ], $values ) ];
		}

		return $queries;
	}

	/**
	 * The row just before each of these ids (none for the first row).
	 *
	 * @param \wpdb              $wpdb    Database.
	 * @param string             $strings The strings table.
	 * @param array<int, int>    $ids     Plural ids.
	 * @param array<int, string> $exclude Denied domains: never read.
	 * @return array<int, object>|null Plural id => that row; null when a read failed or was not this statement's.
	 */
	private static function rows_before( \wpdb $wpdb, string $strings, array $ids, array $exclude = [] ): ?array {
		$previous                 = [];
		[ $deny_sql, $deny_args ] = self::exclusion( 'domain', $exclude );

		foreach ( array_chunk( $ids, self::PAIR_READ_VALUES ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Primary-key reads per batch of an export; one %d per id, values in one array.
			$ids_before = self::read_rows( $wpdb, $wpdb->prepare( "SELECT p.id AS plural_id, ( SELECT m.id FROM %i m WHERE m.id < p.id ORDER BY m.id DESC LIMIT 1 ) AS prev_id FROM %i p WHERE p.id IN ({$in})", array_merge( [ $strings, $strings ], $chunk ) ) );

			if ( null === $ids_before ) {
				return null;
			}

			$prev_ids = array_values( array_unique( array_filter( array_map( static fn( $row ): int => (int) self::field( $row, 'prev_id' ), $ids_before ) ) ) );
			$rows     = [] !== $prev_ids
				? self::read_rows( $wpdb, $wpdb->prepare( 'SELECT id, domain, context, original, file_path, line_number FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $prev_ids ), '%d' ) ) . ')' . $deny_sql, array_merge( [ $strings ], $prev_ids, $deny_args ) ) )
				: [];
			// phpcs:enable

			if ( null === $rows ) {
				return null;
			}

			$by_id = [];

			foreach ( $rows as $row ) {
				$by_id[ (int) self::field( $row, 'id' ) ] = $row;
			}

			foreach ( $ids_before as $row ) {
				$prev = $by_id[ (int) self::field( $row, 'prev_id' ) ] ?? null;

				if ( is_object( $prev ) ) {
					$previous[ (int) self::field( $row, 'plural_id' ) ] = $prev;
				}
			}
		}

		return $previous;
	}

	/**
	 * A row's exact (domain, context, file, line) key.
	 *
	 * @param mixed  $row     Row.
	 * @param string $context The context to key by.
	 * @return string
	 */
	private static function line_key( $row, string $context ): string {
		return self::field( $row, 'domain' ) . "\0" . $context . "\0" . self::field( $row, 'file_path' ) . "\0" . (int) self::field( $row, 'line_number' );
	}

	/**
	 * The first unclaimed candidate that fits one plural row (see plural_pairs()).
	 *
	 * @param mixed              $plural         Plural row (id, domain, file_path, line_number).
	 * @param string             $single_context The singular context to match.
	 * @param array<int, object> $candidates     Its candidates (singular_candidates()), in id order.
	 * @param array<int, int>    $claimed        Singular ids already paired.
	 * @return object|null The row, or null when none fits.
	 */
	private static function singular_row( $plural, string $single_context, array $candidates, array $claimed ): ?object {
		$domain = self::field( $plural, 'domain' );
		$file   = self::field( $plural, 'file_path' );
		$line   = self::field( $plural, 'line_number' );

		// Several calls on one line pair in id order: the plural rows are visited in id order too.
		foreach ( $candidates as $row ) {
			if ( self::field( $row, 'domain' ) === $domain && self::field( $row, 'context' ) === $single_context && self::field( $row, 'file_path' ) === $file
				&& (int) self::field( $row, 'line_number' ) === (int) $line && '' !== self::field( $row, 'original' ) && ! isset( $claimed[ (int) self::field( $row, 'id' ) ] ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Log a database error when WP_DEBUG_LOG is on, as a fixed code: the server's text can name tables and values; the
	 * import result (notice, REST) gets a short message.
	 *
	 * @param string $where What the import was doing.
	 * @param string $error The database error.
	 * @return void
	 */
	private static function log_db_error( string $where, string $error ): void {
		if ( $error === '' || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic, only when WP_DEBUG_LOG is on.
		error_log( '[PerfLocale] PO import: database error while ' . $where . ' - code ' . \PerfLocale\Util\DbErrorCode::of( $error ) );
	}

	/**
	 * Make a language's string translations visible on both serving paths: drop its gettext map (database mode),
	 * regenerate its `.l10n` bundles (files mode). Only after a confirmed write: the generator repairs orphans first.
	 *
	 * @param object $lang Language row (needs `id`).
	 * @return void
	 */
	private static function flush_language_caches( object $lang ): void {
		$cache = self::invalidate_language_caches( $lang );

		if ( null !== $cache && \PerfLocale\Plugin::get_instance()->get( 'settings' )->get( 'string_translation_mode' ) === 'files' ) {
			( new \PerfLocale\Strings\TranslationFileGenerator( $cache ) )->generate_all( [ (int) $lang->id ] );
		}
	}

	/**
	 * Drop a language's cached string state (cache layers only, no database write): what an aborted import read is discarded.
	 *
	 * @param object $lang Language row (needs `id`).
	 * @return \PerfLocale\Cache\CacheManager|null The cache service; null when unavailable.
	 */
	private static function invalidate_language_caches( object $lang ): ?\PerfLocale\Cache\CacheManager {
		$cache = \PerfLocale\Plugin::get_instance()->get( 'cache' );

		if ( ! $cache instanceof \PerfLocale\Cache\CacheManager ) {
			return null;
		}

		$cache->delete( "all_str3_translations_{$lang->id}", 'perflocale_strings' );
		$cache->invalidate_group( 'perflocale_strings' );
		$cache->invalidate_group( 'perflocale_trans' );

		return $cache;
	}

	/**
	 * Convert CRLF and bare CR to LF.
	 *
	 * @see the export loop for why: core's PO serialiser does not escape \r.
	 *
	 * @param string $text Text to normalise.
	 */
	private static function normalise_newlines( string $text ): string {
		return str_replace( [ "\r\n", "\r" ], "\n", $text );
	}

	/**
	 * Whether the file's texts are what the export writes for the stored ones: LF line ends, and outer ones as the
	 * original has them (core's PO::match_begin_and_end_newlines()); stored forms past the file's count do not matter.
	 *
	 * @param array<int, string> $stored Stored texts.
	 * @param array<int, string> $file   The file's.
	 */
	private static function same_in_po( array $stored, array $file ): bool {
		$count = count( $file );

		return array_map( self::in_po( ... ), array_pad( array_slice( $stored, 0, $count ), $count, '' ) ) === array_map( self::in_po( ... ), array_values( $file ) );
	}

	/**
	 * A text without what a PO file cannot state of it, to compare it with a file's: see same_in_po().
	 *
	 * @param string $text Stored or file text.
	 */
	private static function in_po( string $text ): string {
		return trim( self::normalise_newlines( $text ), "\n" );
	}

	/**
	 * The result's line about changed texts that stand beside their old plural forms.
	 *
	 * @param array<int, string> $texts The plural texts, at least one.
	 */
	private static function kept_forms_line( array $texts ): string {
		$names = array_map( static fn( string $text ): string => '"' . mb_substr( $text, 0, 60 ) . '"', array_slice( $texts, 0, 3 ) );
		$count = count( $texts );
		$more  = $count - count( $names );

		if ( $more > 0 ) {
			/* translators: %d: number of further translations; the last item of a list ("A, B, and 3 more"). */
			$names[] = sprintf( _n( '%d more', '%d more', $more, 'perflocale' ), $more );
		}

		return sprintf(
			/* translators: 1: number of plural translations, 2: list of up to three of their texts. */
			_n( 'The text of %1$s plural translation changed, but its other plural forms are still the old ones, because the file has none: %2$s. Check them on the Strings screen.', 'The texts of %1$s plural translations changed, but their other plural forms are still the old ones, because the file has none: %2$s. Check them on the Strings screen.', $count, 'perflocale' ),
			number_format_i18n( $count ),
			wp_sprintf( '%l', $names )
		);
	}

	/**
	 * Whether `$bytes` is well-formed UTF-8: an empty /u pattern fails on invalid UTF-8. Not mb_check_encoding(), which
	 * core does not polyfill (a fatal without ext-mbstring).
	 *
	 * @param string $bytes Candidate.
	 */
	private static function is_valid_utf8( string $bytes ): bool {
		return $bytes === '' || preg_match( '//u', $bytes ) === 1;
	}

	/**
	 * Import a PO file into the string tables: each entry finds or creates its `strings` row, links it to the language
	 * in `translation_links` and only then upserts its msgstr; an entry that cannot be linked is skipped with an error
	 * and writes nothing. Entries without a `domain:` comment use 'default'.
	 *
	 * @param string        $path      Input PO path.
	 * @param string        $lang_slug Target language slug.
	 * @param bool          $replace   Then delete this language's other translations in the text domains the file names and
	 *                                 wrote (sources, other domains and other languages kept). Entries without a `domain:`
	 *                                 comment are only added; a file of only those is merged, with a `note`. A text the
	 *                                 file lists is never deleted, a fuzzy or untranslated entry included.
	 * @param callable|null $sanitize  Called ( value, the row's original, language id ) for every non-empty value of an importable entry
	 *                                 before it writes; returns what to store. Null stores the file's bytes (WP-CLI); the
	 *                                 admin upload passes one for users without `unfiltered_html`.
	 * @param string[]      $exclude_domains Domains skipped and counted in `restricted` (the user may not see them); a
	 *                                 replace keeps their values and links.
	 * @param bool          $plan      Replace only: write nothing, answer `unlisted`, `links` and `domains` (absent when the
	 *                                 file cannot be imported).
	 * @param mixed         $confirmed Replace only: those three as the user confirmed them; others under the lock roll back
	 *                                 and answer the current ones. True: anything goes (WP-CLI --yes). Any other value deletes
	 *                                 nothing; not typed, as a weakly typed caller's 1 or "no" would become true.
	 * @phpstan-param array{unlisted: int, links: int, domains: list<string>, language?: int}|bool|null $confirmed
	 * @since 1.0.8.3 A Replace needs $confirmed: a call with only $replace deletes nothing and answers an error.
	 * @return array{
	 *     imported:int,
	 *     skipped:int,
	 *     errors:array<int,string>,
	 *     inserted:int,
	 *     updated:int,
	 *     unchanged:int,
	 *     no_translation:int,
	 *     fuzzy_skipped:int,
	 *     total_entries:int,
	 *     sanitized:int,
	 *     sanitized_empty:int,
	 *     unlisted?:int,
	 *     links?:int,
	 *     domains?:list<string>,
	 *     language?:int,
	 *     note?:string,
	 *     kept_forms?:string,
	 * } The first three keys are the standard importer shape; the rest break it down for the notice. `sanitized`:
	 * entries $sanitize or the NUL removal changed; `sanitized_empty`: those left with no translation (always with an error line).
	 * `unlisted`: translations a Replace deletes, in `domains`; `links`: links without a translation it deletes when that is 0.
	 * `note`: why a Replace deleted nothing. `kept_forms`: the changed texts whose stored plural forms the file did not replace.
	 *
	 * @throws \Throwable Re-thrown after the replace-mode transaction is rolled back, so the next statement cannot
	 *                     commit half a Replace.
	 */
	public static function import_from_file( string $path, string $lang_slug, bool $replace = false, ?callable $sanitize = null, array $exclude_domains = [], bool $plan = false, mixed $confirmed = null ): array {
		$result = [
			'imported'        => 0,
			'skipped'         => 0,
			'errors'          => [],
			'inserted'        => 0,
			'updated'         => 0,
			'unchanged'       => 0,
			'no_translation'  => 0,
			'fuzzy_skipped'   => 0,
			'total_entries'   => 0,
			'sanitized'       => 0,
			'sanitized_empty' => 0,
			'restricted'      => 0,
		];

		$excluded = array_fill_keys( array_filter( $exclude_domains, static fn( string $d ): bool => '' !== $d ), true );

		if ( ! is_readable( $path ) ) {
			$result['errors'][] = __( 'Cannot read PO file.', 'perflocale' );
			return $result;
		}

		self::load_pomo();

		global $wpdb;

		/** @var object{id: int|string}|false|null $lang */
		$lang = $wpdb instanceof \wpdb ? self::resolve_language( $wpdb, $lang_slug ) : false;

		// Unread (failed or cancelled lookup, no database): nothing is wiped or written.
		if ( false === $lang ) {
			$result['errors'][] = sprintf(
				/* translators: %s: language slug */
				__( 'Could not read language "%s" from the database; nothing was imported. Try again.', 'perflocale' ),
				$lang_slug
			);
			return $result;
		}

		if ( ! $lang ) {
			$result['errors'][] = sprintf(
				/* translators: %s: language slug */
				__( 'Could not load language "%s". Check the language and try again.', 'perflocale' ),
				$lang_slug
			);
			return $result;
		}

		// The slug names another language than the confirmed one (renamed meanwhile): nothing is written, it is asked again.
		if ( $replace && ! $plan && is_array( $confirmed ) && isset( $confirmed['language'] ) && self::language_id( $lang ) !== $confirmed['language'] ) {
			$result = self::import_from_file( $path, $lang_slug, true, $sanitize, $exclude_domains, true );

			if ( [] === $result['errors'] ) {
				$result['errors'][] = __( 'Replace import did not start, so nothing was changed.', 'perflocale' );
			}

			return $result;
		}

		// The language decides the quote marks UntrustedTranslation::clean() writes.
		$sanitize = null === $sanitize ? null : static fn( string $value, string $original ): mixed => $sanitize( $value, $original, (int) $lang->id );
		$po       = new \PO();

		if ( ! $po->import_from_file( $path ) ) {
			$result['errors'][] = __( 'Failed to parse PO file.', 'perflocale' );
			return $result;
		}

		/*
		 * A replace import deletes the language's values the file lacks, so a file that would write nothing is refused first:
		 * not valid UTF-8, no entries, only empty, fuzzy or extra-plural translations. Docs: docs-ai/11-code-rationale.md,
		 * "PoSync: what an import may write".
		 */
		if ( ! self::is_valid_utf8( (string) file_get_contents( $path ) ) ) {
			$result['errors'][] = __( 'The PO file is not valid UTF-8. Re-save it as UTF-8 and try again - importing it as-is would discard the entries it cannot read.', 'perflocale' );
			return $result;
		}

		// The entry loop's own tests, in its order: a domain it may write (Replace only), a translation on row 0 or 1, no fuzzy
		// flag, then a row no write path refuses (Replace only). A Replace with no such entry would delete without a write;
		// a Merge goes on so the loop counts the restricted entry and names a barred domain.
		$has_entries = false;
		$saw_fuzzy   = false;
		$restricted  = 0;

		foreach ( (array) $po->entries as $po_entry ) {
			if ( ! $po_entry instanceof \Translation_Entry || (string) $po_entry->singular === '' ) {
				continue;
			}

			$po_domain = self::extract_domain( (string) ( $po_entry->extracted_comments ?? '' ) );
			$po_forms  = self::entry_to_forms(
				$po_entry,
				(string) $po_entry->singular,
				$po_entry->context !== null ? (string) $po_entry->context : '',
				$po_domain
			);

			if ( $replace && self::skipped_domain( $po_domain, $excluded ) ) {
				// A denied entry the loop would import is counted for the refusal below.
				if ( isset( $excluded[ $po_domain ] ) && ! in_array( 'fuzzy', (array) $po_entry->flags, true ) && self::forms_have_translation( $po_forms ) ) {
					++$restricted;
				}

				continue;
			}

			if ( ! self::forms_have_translation( $po_forms ) ) {
				continue;
			}

			if ( in_array( 'fuzzy', (array) $po_entry->flags, true ) ) {
				$saw_fuzzy = true;
				continue;
			}

			if ( $replace && ! self::forms_writable( $po_forms, $po_domain ) ) {
				continue;
			}

			$has_entries = true;
			break;
		}

		$nothing = __( 'Nothing was replaced. Include at least one translation you can import and try again.', 'perflocale' );

		if ( ! $has_entries && $restricted > 0 ) {
			$result['restricted']    = $restricted;
			$result['skipped']       = $restricted;
			$result['total_entries'] = $restricted;
			$result['errors'][]      = $nothing;

			return $result;
		}

		// Such a file can also hold translations only in extra plural forms, which never write alone: the message names both.
		if ( ! $has_entries ) {
			$result['errors'][] = $saw_fuzzy
				? __( 'Nothing was imported: every translation in the PO file is either marked fuzzy (needs review) or an extra plural form that is not imported on its own, and fuzzy translations are never imported. Review the fuzzy translations in your translation tool, then import again.', 'perflocale' )
				: __( 'The PO file contains no translatable entries. If it was exported from another tool, check that it is saved as UTF-8.', 'perflocale' );
			return $result;
		}

		// Importable values the sanitizer empties entirely: returned here before any write, with the loop's counters.
		if ( $sanitize !== null ) {
			$emptied_file = self::counts_if_sanitizer_empties_file( $po, $sanitize, $excluded );

			if ( $emptied_file !== null ) {
				$result             = array_merge( $result, $emptied_file );
				$result['errors'][] = __( 'Nothing was imported: removing HTML that is not allowed left every importable translation in the PO file empty.', 'perflocale' );

				return $result;
			}
		}

		global $wpdb;
		$strings_table = Schema::table( 'strings' );
		$st_table      = Schema::table( 'string_translations' );

		// Resolved once before any write: every value needs a link through the repository, so a missing one is reported
		// up front instead of storing rows nothing can serve.
		$plugin        = \PerfLocale\Plugin::get_instance();
		$cache_service = $plugin->has( 'cache' ) ? $plugin->get( 'cache' ) : null;

		if ( ! $cache_service instanceof \PerfLocale\Cache\CacheManager ) {
			$result['errors'][] = __( 'The PerfLocale cache service is not available, so imported translations could not be linked to a language. Nothing was imported.', 'perflocale' );

			return $result;
		}

		$group_repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $cache_service );

		// Every entry validated before the first write (a merge's identity moves); the sanitized forms are kept.
		$entries  = array_values( (array) $po->entries );
		$prepared = [];
		$named    = []; // Indexes of entries that name their domain, as keys: only those let a Replace delete in it.
		$in_file  = []; // text_key() of every text the file lists, stored or not: a Replace deletes none of them.

		foreach ( $entries as $index => $entry ) {
			if ( ! $entry instanceof \Translation_Entry ) {
				continue;
			}

			$singular = (string) ( $entry->singular ?? '' );

			if ( $singular === '' ) {
				continue; // The PO header.
			}

			++$result['total_entries'];

			$raw_context = $entry->context !== null ? (string) $entry->context : '';
			$named_as    = self::named_domain( (string) ( $entry->extracted_comments ?? '' ) );
			$domain      = $named_as ?? 'default';
			$keep        = [];
			// A gettext plural entry (msgid + msgid_plural, as in a translate.wordpress.org pack or PerfLocale's export)
			// becomes the two rows the scanner and loader expect.
			$forms = self::entry_to_forms( $entry, $singular, $raw_context, $domain );

			foreach ( $replace ? $forms : [] as $form ) {
				$in_file[ self::text_key( $domain, $form['context'], $form['original'] ) ] = true;
			}

			if ( null !== $named_as ) {
				$named[ $index ] = true;
			}

			// A domain with a bar is no text domain: the hash is over `domain|context|text`, so such an entry could
			// carry another domain's hash and be stored or served in its place.
			if ( str_contains( $domain, '|' ) ) {
				++$result['skipped'];
				$result['errors'][] = sprintf(
					/* translators: 1: PO msgid, 2: the domain named by the entry */
					__( 'Not imported: "%1$s" names the domain "%2$s", which is not a text domain (a domain cannot carry "|").', 'perflocale' ),
					mb_substr( $singular, 0, 60 ),
					mb_substr( $domain, 0, 60 )
				);
				self::refuse_forms( $forms, $keep, array_keys( $forms ), $replace );

				if ( [] !== $keep ) {
					$prepared[ $index ] = [
						'domain'      => $domain,
						'forms'       => $forms,
						'extra_jsons' => [],
						'keep'        => $keep,
					];
				}

				continue;
			}

			// A domain the importing user may not see (perflocale/strings/domain_capability): skipped and counted.
			if ( isset( $excluded[ $domain ] ) ) {
				++$result['restricted'];
				++$result['skipped'];
				continue;
			}

			if ( ! self::forms_have_translation( $forms ) ) {
				// No translation on any form (a fresh PO): counted apart, so the notice can say msgid-only.
				++$result['no_translation'];
				++$result['skipped'];
				continue;
			}

			// Fuzzy is msgmerge's guess from another string; every standard consumer skips it.
			if ( in_array( 'fuzzy', (array) $entry->flags, true ) ) {
				++$result['fuzzy_skipped'];
				++$result['skipped'];
				continue;
			}

			// entry_to_forms() dropped it already.
			$nul_dropped          = str_contains( implode( '', \PerfLocale\Util\Scalar::strings( $entry->translations ) ), "\0" );
			$result['sanitized'] += (int) $nul_dropped;

			// Sanitized only once importable, so msgid-only and fuzzy entries count as without a sanitizer; an emptied value
			// is reported.
			if ( $sanitize !== null ) {
				[ $clean_forms, $altered ] = self::sanitize_forms( $forms, $sanitize );

				if ( $altered && ! $nul_dropped ) {
					++$result['sanitized'];
				}

				if ( ! self::forms_have_translation( $clean_forms ) ) {
					++$result['sanitized_empty'];
					++$result['skipped'];
					$result['errors'][] = sprintf(
						/* translators: %s: PO msgid */
						__( 'Not imported: removing HTML that is not allowed left the translation of "%s" empty.', 'perflocale' ),
						mb_substr( $singular, 0, 60 )
					);
					self::refuse_forms( $forms, $keep, array_keys( $forms ), $replace );

					if ( [] !== $keep ) {
						$prepared[ $index ] = [
							'domain'      => $domain,
							'forms'       => $forms,
							'extra_jsons' => [],
							'keep'        => $keep,
						];
					}

					continue;
				}

				[ $rows_not_imported, $partial_errors ] = self::report_partly_sanitized( $forms, $clean_forms, $singular, $replace );

				// A form the sanitizer emptied is refused like the others.
				self::refuse_forms( $forms, $keep, array_keys( array_filter( $clean_forms, static fn( array $form ): bool => '' === $form['translation'] ) ), $replace );

				$result['skipped'] += $rows_not_imported;

				foreach ( $partial_errors as $partial_error ) {
					$result['errors'][] = $partial_error;
				}

				$forms = $clean_forms;
			}

			// Each authoritative row's extra_forms as stored: forms the sanitiser left unencodable skip the entry, and stop a
			// Replace import before it starts.
			$extra_jsons = [];

			foreach ( $forms as $i => $form ) {
				if ( array_key_exists( 'extra_forms', $form ) ) {
					$extra_jsons[ $i ] = is_array( $form['extra_forms'] ) ? \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( $form['extra_forms'] ) : null;
				}
			}

			if ( in_array( false, $extra_jsons, true ) ) {
				$result['errors'][] = sprintf(
					/* translators: %s: PO msgid */
					__( 'Not imported: the site could not read the plural forms of "%s". Ask your host to enable the PHP mbstring extension, then import the file again.', 'perflocale' ),
					mb_substr( $singular, 0, 60 )
				);

				if ( $replace ) {
					array_unshift( $result['errors'], __( 'Replace import did not start, so nothing was changed.', 'perflocale' ) );
					return $result;
				}

				$result['skipped'] += count( array_filter( array_column( $forms, 'translation' ), static fn( string $msgstr ): bool => '' !== $msgstr ) );
				continue;
			}

			// A form every write path refuses (a gettext separator in its context or text) is dropped here, before any write.
			foreach ( $forms as $i => $form ) {
				if ( '' !== $form['translation'] && StringRepository::refused( $domain, $form['context'], $form['original'] ) ) {
					$result['errors'][] = sprintf(
						/* translators: %s: PO msgid */
						__( 'Not imported: "%s" holds a control character gettext uses as a separator.', 'perflocale' ),
						mb_substr( $form['original'], 0, 60 )
					);
					++$result['skipped'];
					self::refuse_forms( $forms, $keep, [ $i ], $replace );
				}
			}

			// A form the pages' sprintf() would throw on (L-8970) is not imported.
			require_once __DIR__ . '/../Strings/Placeholders.php';

			foreach ( $forms as $i => $form ) {
				if ( '' === $form['translation'] ) {
					continue;
				}

				$why = \PerfLocale\Strings\Placeholders::row_refusal( $domain, $form['context'], $form['original'], array_merge( [ $form['translation'] ], array_map( 'strval', (array) ( $form['extra_forms'] ?? [] ) ) ), self::language_id( $lang ), 0, count( $forms ) > 1 );

				if ( '' !== $why ) {
					$result['errors'][] = sprintf(
						/* translators: 1: PO msgid, 2: why the pages could not print it */
						__( 'Not imported: the pages that show "%1$s" could not print its translation: %2$s.', 'perflocale' ),
						mb_substr( $form['original'], 0, 60 ),
						\PerfLocale\Strings\Placeholders::message( $why, $form['original'], '', count( $forms ) > 1 || \PerfLocale\Strings\Placeholders::plural_context( $form['context'] ) )
					);
					++$result['skipped'];
					self::refuse_forms( $forms, $keep, [ $i ], $replace );
				}
			}

			if ( ! self::forms_have_translation( $forms ) && [] === $keep ) {
				continue;
			}

			$prepared[ $index ] = [
				'domain'      => $domain,
				'forms'       => $forms,
				'extra_jsons' => $extra_jsons,
				'keep'        => $keep,
			];
		}

		// A Replace that would write nothing deletes nothing (wp_insert_post() refuses before its insert).
		if ( $replace && [] === array_filter( $prepared, static fn( array $entry ): bool => self::forms_have_translation( $entry['forms'] ) ) ) {
			array_unshift( $result['errors'], __( 'Replace import did not start, so nothing was changed.', 'perflocale' ) );

			return $result;
		}

		$domains = $replace ? self::replaced_domains( array_intersect_key( $prepared, $named ) ) : [];

		// No stored entry names its domain: nothing proves which rows the file replaces, so it is merged.
		if ( $replace && ! $plan && [] === $domains ) {
			$header = mb_substr( trim( Scalar::str( ( (array) $po->headers )['X-Domain'] ?? '' ) ), 0, 60 );

			return self::import_from_file( $path, $lang_slug, false, $sanitize, $exclude_domains ) + [
				'note' => '' === $header
					? __( 'The file does not say which plugin or theme it belongs to, so nothing was deleted.', 'perflocale' )
					/* translators: %1$s: text domain. */
					: sprintf( __( 'Nothing was deleted: the file names "%1$s" only in its header. To replace, each entry needs the comment line "#. domain: %1$s".', 'perflocale' ), $header ),
			];
		}

		if ( $replace && $plan ) {
			$goes = [] === $domains ? [] : self::unlisted( self::language_id( $lang ), $domains, $in_file );

			if ( null === $goes ) {
				array_unshift( $result['errors'], __( 'Replace import did not start, so nothing was changed.', 'perflocale' ) );

				return $result;
			}

			return self::announced( $goes, $domains, self::language_id( $lang ) ) + $result;
		}

		// Nobody confirmed what goes: a caller whose plan failed, or that forgot to ask.
		if ( $replace && true !== $confirmed && ! is_array( $confirmed ) ) {
			array_unshift( $result['errors'], __( 'Replace import did not start, so nothing was changed.', 'perflocale' ) );

			return $result;
		}

		// Failed queries before the replace transaction (Schema::transaction_lost()).
		$tx_errors = Schema::query_error_count();

		// The Replace's connection marker (MySQL/MariaDB): every write of the unit carries it, so one wpdb resends after a
		// reconnect matches nothing.
		/** @var ConnectionGuard|null $guard */
		$guard = null;

		// Whether the Replace transaction is open: every way out of it sends ROLLBACK first.
		/** @var bool $open */
		$open = false;

		// The Replace's link notifications, fired after its COMMIT: a listener inside could end the transaction.
		$linked = [];

		// A lost connection or a refused COMMIT: writes sent on a new connection committed alone, so the answer goes first.
		$not_confirmed = __( 'Replace import not confirmed: the database reported an error while saving it. Check this language\'s translations and run the import again.', 'perflocale' );

		// The unit's connection changed (no query when wpdb exposes its handle).
		$gone = static function () use ( &$guard ): bool {
			return null !== $guard && ! $guard->kept();
		};

		// The one abort of an open Replace: ROLLBACK, counters 0, its answer first (the admin notice keeps three; on a
		// changed connection the not-confirmed answer instead), caches dropped.
		$abort = static function ( string $message ) use ( &$result, &$open, &$gone, $not_confirmed, $lang ): void {
			$lost = $gone();

			// Disarmed only once the ROLLBACK ran: a throw or false keeps the catch and shutdown rollbacks armed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statement; constant SQL, no value/identifier, caching N/A.
			$open = false === Typed::wpdb()->query( 'ROLLBACK' );

			array_unshift( $result['errors'], $lost ? $not_confirmed : $message );

			$result['imported']  = 0;
			$result['inserted']  = 0;
			$result['updated']   = 0;
			$result['unchanged'] = 0;

			self::invalidate_language_caches( $lang );
		};

		// Replace writes as Merge does and deletes the rest last (wp_set_object_terms()). $written: string id => group id
		// of each stored value; $intended: string id => the translation and forms it must hold. $held is what each string
		// held before its write, for the inserted / updated / unchanged counts (SQLite's upsert reports 1 for all three).
		$held      = [];
		$written   = [];
		$intended  = [];
		$kept      = [];
		$old_forms = []; // String id => text of each changed plural whose forms 2..N stay as stored: the file has none.
		$scope     = []; // Domains named by written entries, as keys: a Replace deletes in no other.

		// In a replace transaction no statement may fail (on SQLite one failure ends it): a failed write stops the import.
		$refused = __( 'Replace import rolled back: the database refused a write, so nothing was changed.', 'perflocale' );

		// From here every exit while the Replace is open rolls back, a throw included (the catch rethrows): an outer handler
		// would otherwise leave the unit for the next statement to commit.
		try {
			if ( $replace ) {
				$not_started = __( 'Replace import did not start: the database could not open a transaction, so nothing was changed.', 'perflocale' );

				// Without the transaction claim, as StringDeletion::delete(): the loop's writers keep their own behaviour.
				$guard = ConnectionGuard::applies() ? new ConnectionGuard( 'po_replace' ) : null;

				// No marker, no proof of the connection: nothing starts.
				if ( null !== $guard && ! $guard->begin() ) {
					array_unshift( $result['errors'], $not_started );

					return $result;
				}

				// A fatal or exit inside the unit runs shutdown with the unit open: rolled back before any other callback.
				add_action(
					'shutdown',
					static function () use ( &$open ): void {
						if ( $open ) {
							$open = false;
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statement; constant SQL, no value/identifier, caching N/A.
							Typed::wpdb()->query( 'ROLLBACK' );
						}
					},
					PHP_INT_MIN
				);

				// The writes and the delete of the rest in one transaction. Checked against false only: success returns 0.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statement; constant SQL, no value/identifier, caching N/A.
				if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
					array_unshift( $result['errors'], $not_started );

					return $result;
				}

				$open = true;

				// Inside the transaction, so the tables' metadata locks hold until it ends: a Replace only where ROLLBACK is real.
				$engine = \PerfLocale\Strings\StringDeletion::engine_refusal( Typed::wpdb() );

				if ( null !== $engine ) {
					// An unread catalogue gets the import's own answer: the shared text names a sync as the next step.
					$unread = __( 'Nothing was changed: the storage engine of the string tables could not be read. The next sync tries again.', 'perflocale' );
					$abort( $unread === $engine ? $not_started : $engine );

					return $result;
				}
			}

			foreach ( array_keys( $entries ) as $index ) {
				// The batch's own validated entries, by its indexes.
				if ( ! $replace && 0 === $index % self::HELD_BATCH ) {
					$batch = range( $index, min( $index + self::HELD_BATCH, count( $entries ) ) - 1 );
					$held  = self::held_translations( $strings_table, $st_table, $lang, array_values( array_filter( array_map( static fn( int $at ): ?array => $prepared[ $at ] ?? null, $batch ) ) ) );
				}

				if ( ! isset( $prepared[ $index ] ) ) {
					continue;
				}

				[ 'domain' => $domain, 'forms' => $forms, 'extra_jsons' => $extra_jsons, 'keep' => $keep ] = $prepared[ $index ];

				$changed = false; // Whether a text of the entry differs from the stored one.

				foreach ( $forms as $i => $form ) {
					$singular = $form['original'];
					$context  = $form['context'];
					$msgstr   = $form['translation'];

					if ( $msgstr === '' && ! isset( $keep[ $i ] ) ) {
						continue; // No translation for this form, or one the pre-pass refused.
					}

					// A Replace whose connection changed sends nothing more (holds(): no query).
					if ( null !== $guard && ! $guard->holds() ) {
						$abort( $not_confirmed );
						return $result;
					}
					// Find the source row by its sha256 original_hash (unique, indexed); group_id comes along for the link below.
					// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					// An other-form row of the msgid moves to its new hash first; a failed move is a failed write.
					$adopted    = \PerfLocale\Strings\StrIdentMigration::adopt( [ StringRepository::compute_hash( $domain, $context, $singular ) => compact( 'domain', 'context' ) + [ 'original' => $singular ] ], $guard );
					$found      = Readback::select(
						Typed::wpdb(),
						Typed::wpdb()->prepare(
							'SELECT id, group_id, domain, context, original, original_hash FROM %i WHERE original_hash = %s LIMIT 1',
							$strings_table,
							StringRepository::compute_hash( $domain, $context, $singular )
						)
					);
					$string_row = isset( $found[0] ) ? (object) $found[0] : null;

					// Before the foreign check: a row the failed move left on this hash is no reason to skip. Unread = refused.
					if ( $replace && ( $gone() || Schema::transaction_lost( $tx_errors, ! $adopted || null === $found ) ) ) {
						$abort( $refused );
						return $result;
					}

					if ( ! $adopted || null === $found ) {
						++$result['skipped'];
						$result['errors'][] = sprintf(
							/* translators: %s: the source string (msgid), shortened to 60 characters */
							__( '%s: the database refused this translation.', 'perflocale' ),
							mb_substr( $singular, 0, 60 )
						);
						continue;
					}

					if ( ! isset( $keep[ $i ] ) && is_object( $string_row ) && StringRepository::foreign( $string_row, StringRepository::compute_hash( $domain, $context, $singular ) ) ) {
						$result['errors'][] = sprintf(
							/* translators: %s: PO msgid */
							__( 'Not imported: "%s" has the identity of another string kept for review on the Strings page.', 'perflocale' ),
							mb_substr( $singular, 0, 60 )
						);
						++$result['skipped'];

						if ( ! $replace ) {
							continue;
						}

						// Kept as the pre-pass refusals are: the row on this hash stays.
						$keep[ $i ] = true;
					}

					$string_id       = $string_row ? (int) $string_row->id : 0;
					$string_group_id = $string_row ? (int) $string_row->group_id : 0;

					// Line-ending fallback: PO reads \r back as \n, so a row stored with CRLF or CR is matched normalised (CHAR(13) and
					// CHAR(10), as prepare() would escape '\r'). Only when the msgid has a newline: the scan is not sargable.
					if ( $string_id === 0 && $singular !== '' && str_contains( $singular, "\n" ) ) {
						$found           = Readback::select(
							Typed::wpdb(),
							Typed::wpdb()->prepare(
								'SELECT id, group_id, domain FROM %i
							 WHERE domain = %s
							   AND context = %s
							   AND CAST( domain AS BINARY ) = CAST( %s AS BINARY )
							   AND CAST( context AS BINARY ) = CAST( %s AS BINARY )
							   AND CAST( REPLACE(REPLACE(original, CONCAT(CHAR(13), CHAR(10)), CHAR(10)), CHAR(13), CHAR(10)) AS BINARY ) = CAST( %s AS BINARY )
							 LIMIT 1',
								$strings_table,
								$domain,
								$context,
								$domain,
								$context,
								$singular
							)
						);
						$string_row      = isset( $found[0] ) ? (object) $found[0] : null;
						$string_id       = $string_row ? (int) $string_row->id : 0;
						$string_group_id = $string_row ? (int) $string_row->group_id : 0;
					}

					// An unread fallback is no miss: a replace import ends before any write, Merge skips the entry.
					if ( $replace && Schema::transaction_lost( $tx_errors, null === $found ) ) {
						$abort( $refused );
						return $result;
					}

					if ( null === $found ) {
						++$result['skipped'];
						$result['errors'][] = sprintf(
							/* translators: %s: the source string (msgid), shortened to 60 characters */
							__( '%s: the database refused this translation.', 'perflocale' ),
							mb_substr( $singular, 0, 60 )
						);
						continue;
					}

					// A refused form of a Replace: its stored value and link are listed as kept (rule 23), nothing is written or created.
					if ( isset( $keep[ $i ] ) ) {
						if ( $string_id > 0 ) {
							$kept[ $string_id ] = $string_group_id;
						}

						continue;
					}

					// True only when this iteration created the group (then known to be a string group); any other group_id is verified.
					$group_verified = false;

					if ( $string_id === 0 ) {
						// Create the source row as the scanner does: the sha256 original_hash and its own type='string' group.
							$groups_table = Schema::table( 'translation_groups' );

							// An id no string or link names (theirs would serve this string); in a Replace every write carries the marker.
							$group_id = \PerfLocale\Database\Repository\StringGroupAssigner::mint( Typed::wpdb(), $replace, $guard );

						if ( $group_id > 0 ) {
							$source_row = [
								'original'      => $singular,
								'context'       => $context,
								'domain'        => $domain,
								'original_hash' => StringRepository::compute_hash( $domain, $context, $singular ),
								'group_id'      => $group_id,
							];
							$inserted   = null === $guard ? $wpdb->insert( $strings_table, $source_row, [ '%s', '%s', '%s', '%s', '%d' ] ) : $guard->insert( $strings_table, $source_row, [ '%s', '%s', '%s', '%s', '%d' ] );

							if ( is_int( $inserted ) && $inserted > 0 && (int) $wpdb->insert_id > 0 ) {
								$string_id       = (int) $wpdb->insert_id;
								$string_group_id = $group_id;
								$group_verified  = true;
							} elseif ( $replace ) {
								$abort( $refused );
								return $result;
							} else {
								// Lost the unique-hash race: drop the orphan group and use the existing row.
								$wpdb->delete( $groups_table, [ 'id' => $group_id ], [ '%d' ] );
								$found           = Readback::select(
									Typed::wpdb(),
									Typed::wpdb()->prepare(
										'SELECT id, group_id, domain FROM %i WHERE original_hash = %s LIMIT 1',
										$strings_table,
										StringRepository::compute_hash( $domain, $context, $singular )
									)
								);
								$string_row      = isset( $found[0] ) ? (object) $found[0] : null;
								$string_id       = $string_row ? (int) $string_row->id : 0;
								$string_group_id = $string_row ? (int) $string_row->group_id : 0;
							}
						}
					}

					if ( $string_id <= 0 && $replace ) {
						$abort( $refused );
						return $result;
					}

					if ( $string_id <= 0 ) {
						$result['errors'][] = sprintf(
							/* translators: %s: PO msgid */
							__( 'Could not create source row for: %s', 'perflocale' ),
							mb_substr( $singular, 0, 60 )
						);
						++$result['skipped'];
						continue;
					}

					// The stored row's domain decides, not the entry's comment, as the Strings page save decides per row.
					if ( ! $group_verified && is_object( $string_row ) && isset( $excluded[ Scalar::str( Scalar::prop( $string_row, 'domain' ) ) ] ) ) {
						++$result['restricted'];
						++$result['skipped'];
						continue;
					}

					// The link before the value, its group healed first (as BulkStringTranslateJob::save_translation()): a value
					// without a link is never served or retried. group_id can be 0, gone, or a post or term group's.
					// A Merge entry with forms 2..N can still be refused below: its link is relabelled after the value.
					$late       = ! $replace && isset( $extra_jsons[ $i ] );
					$link_error = self::link_string_translation(
						$group_repo,
						$string_id,
						$string_group_id,
						(int) $lang->id,
						$group_verified,
						$replace,
						$late,
						$guard
					);

					if ( $replace && ( $gone() || Schema::transaction_lost( $tx_errors, $link_error !== '' ) ) ) {
						$abort( self::stranded_links_message( $string_id ) === $link_error ? $link_error : $refused );
						return $result;
					}

					// Fired after the COMMIT, with the group as healed.
					if ( $replace ) {
						$linked[] = [ $string_group_id, $string_id, self::language_id( $lang ) ];
					}

					if ( $link_error !== '' ) {
						++$result['skipped'];
						$result['errors'][] = $link_error;
						continue;
					}

					// Upsert the value; updated_at moves by its ON UPDATE clause (SQLite: Schema::touch_write_time()). Only an entry
					// that carries forms 2..N writes extra_forms: the export writes a plural it cannot pair, or forms its language has
					// no msgstr for, without them. Stored as the Strings screen stores them (trailing empty forms dropped).
					$extra_json    = $extra_jsons[ $i ] ?? null;
					$authoritative = null !== $extra_json;
					$old           = null;
					$upsert        = null;
					$as_read       = null;

					// A Replace keeps the stored bytes of what the file holds unchanged: a PO carries no CR and no outer line end.
					if ( ( $replace || $authoritative ) && ! $group_verified ) {
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The lock suffix is a constant.
						$stored = Readback::select( Typed::wpdb(), Typed::wpdb()->prepare( 'SELECT translation, extra_forms FROM %i WHERE string_id = %d AND language_id = %d' . ( $replace ? ConnectionGuard::lock_suffix() : '' ), $st_table, $string_id, self::language_id( $lang ) ) );

						if ( $replace && ( $gone() || Schema::transaction_lost( $tx_errors, null === $stored ) ) ) {
							$abort( $refused );
							return $result;
						}

						$upsert = null === $stored ? false : null; // Not read: refused below.

						if ( isset( $stored[0] ) ) {
							$text          = Scalar::str( $stored[0]['translation'] ?? '' );
							$json          = Scalar::str( $stored[0]['extra_forms'] ?? '' );
							$file_forms    = array_values( $form['extra_forms'] ?? [] );
							$held_forms    = self::decode_extra_forms( $json );
							$extra         = $file_forms;

							// A form without text, or none, in the file: the stored one stays.
							foreach ( $held_forms as $at => $held_form ) {
								$extra[ $at ] = '' === ( $extra[ $at ] ?? '' ) ? $held_form : $extra[ $at ];
							}

							$authoritative = $authoritative && ! self::same_in_po( $held_forms, $extra );

							if ( $authoritative && $extra !== $file_forms ) {
								$joined     = \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( $extra );
								$extra_json = is_string( $joined ) ? $joined : null;
								$upsert     = is_string( $joined ) ? null : false;
								$as_read    = $replace ? null : [ $text, $json ];
							}

							if ( $replace ) {
								$old    = self::held_pair( $stored[0] );
								$msgstr = self::same_in_po( [ $text ], [ $msgstr ] ) ? $text : $msgstr;
							}
						}
					}

					// IF(%d, VALUES(extra_forms), extra_forms) takes the value only when authoritative; NULLIF(%s, '') restores the NULL
					// prepare() flattens. One unique key (string_id, language_id), unlike translation_links.
					$touch = \PerfLocale\Database\Schema::touch_write_time(
						$authoritative
							? [ [ 'extra_forms', 'VALUES(extra_forms)', 'text_null' ], [ 'translation', 'VALUES(translation)', 'text' ] ]
							: [ [ 'translation', 'VALUES(translation)', 'text' ] ]
					);
					// A string the batch read did not cover (created here, or found by the fallback or after the race) is read now.
					if ( ! $replace && ! array_key_exists( $string_id, $held ) ) {
						$held[ $string_id ] = $group_verified ? null : self::held_translation( $st_table, $lang, $string_id );
					}

					// Merge holds no lock: forms taken from the stored row are saved only over the row as read. 2: a changed row, as below.
					if ( null !== $as_read && null === $upsert ) {
						$saved  = \PerfLocale\Strings\StringCellWrite::save( $group_repo, $string_group_id, $string_id, self::language_id( $lang ), $as_read[0], $as_read[1], $msgstr, $extra_json, false, strict: true );
						$upsert = in_array( $saved, [ 'saved', 'unlinked', 'same' ], true ) ? 2 : false;
					}

					// In a Replace on MySQL/MariaDB the row comes from a SELECT on the marker: resent on a new connection it writes nothing.
					$row_sql = null === $guard ? "VALUES (%d, %d, %s, NULLIF(%s, ''))" : "SELECT %d, %d, %s, NULLIF(%s, '') FROM DUAL WHERE " . $guard->condition();

					// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $touch is Schema::touch_write_time(): column names and VALUES() only, '' on MySQL; $row_sql is placeholders and the guard's marker.
					$upsert ??= $wpdb->query(
						$wpdb->prepare(
							"INSERT INTO %i (string_id, language_id, translation, extra_forms)
						 {$row_sql}
						 ON DUPLICATE KEY UPDATE
							extra_forms = IF(%d, VALUES(extra_forms), extra_forms),
							translation = VALUES(translation)" . $touch,
							$st_table,
							$string_id,
							(int) $lang->id,
							$msgstr,
							$extra_json,
							$authoritative ? 1 : 0
						)
					);
					// phpcs:enable

					// 0 rows on a changed connection is a resent upsert that matched nothing, not an unchanged value.
					if ( $replace && false !== $upsert && $gone() ) {
						$abort( $not_confirmed );
						return $result;
					}

					if ( $upsert !== false ) {
						++$result['imported'];
						$written[ $string_id ] = $string_group_id;

						if ( $replace ) {
							$intended[ $string_id ] = $authoritative ? [ $msgstr, $extra_json ] : [ $msgstr ];

							if ( isset( $named[ $index ] ) ) {
								$scope[ $domain ] = true;
							}
						}

						$was      = $held[ $string_id ] ?? $old; // A Replace reads the row just before its write.
						$now_held = [
							sha1( $msgstr ),
							$authoritative ? ( null === $extra_json ? null : sha1( (string) $extra_json ) ) : ( $was[1] ?? null ),
							sha1( self::in_po( $msgstr ) ),
						];
						$old    ??= $was;
						$changed = $changed || $now_held[2] !== ( $old[2] ?? null );

						if ( $changed && null === $extra_json && isset( $old[1] ) ) {
							$old_forms[ $string_id ] = $singular;
						}

						if ( null === $was ) {
							++$result['inserted'];
						} elseif ( $was === $now_held ) {
							++$result['unchanged'];
						} else {
							++$result['updated'];
						}

						$held[ $string_id ] = $now_held;

						// A skip-existing MT run may relabel the link between the link and value writes. Only a changed row (MySQL: 2)
						// can have held that run's text; SQLite reports 1 for every upsert. Replace runs in one transaction.
						if ( ! $replace && ( $late || ( is_int( $upsert ) && $upsert > 1 ) || ! \PerfLocale\Database\ConnectionGuard::applies() ) ) {
							$claim = static fn(): ?bool => \PerfLocale\Strings\StringLinkLabel::claim( $group_repo, $string_group_id, $string_id, self::language_id( $lang ), \PerfLocale\Enum\SourceType::Manual, $msgstr );

							if ( null === ( $claim() ?? $claim() ) ) {
								$result['errors'][] = sprintf(
									/* translators: %s: the source string (msgid), shortened to 60 characters */
									__( '%s: imported, but it could not be marked as a manual translation (a database error). Import the file again.', 'perflocale' ),
									mb_substr( $singular, 0, 60 )
								);
							}
						}
					} else {
						++$result['skipped'];
						self::log_db_error( 'saving a translation', (string) $wpdb->last_error );
						$result['errors'][] = sprintf(
							/* translators: %s: the source string (msgid), shortened to 60 characters */
							__( '%s: the database refused this translation.', 'perflocale' ),
							mb_substr( $singular, 0, 60 )
						);

						// A Replace stops at a refused value: on SQLite the failure ended the transaction. Returned, not thrown, to keep
						// the array contract.
						if ( $replace ) {
							$abort( __( 'Replace import rolled back: the database refused a translation, so nothing was changed.', 'perflocale' ) );

							return $result;
						}
					}
				}
			}

			if ( $replace ) {
				// A failed query that ended the transaction: reported, never committed.
				if ( Schema::transaction_lost( $tx_errors ) ) {
					$abort( $refused );

					return $result;
				}

				// Nothing is deleted without a written translation: the loop can still skip every entry (a kept legacy row).
				if ( [] === $written ) {
					$abort( __( 'Replace import did not start, so nothing was changed.', 'perflocale' ) );

					return $result;
				}

				if ( $gone() ) {
					$abort( $not_confirmed );

					return $result;
				}

				$domains = array_map( 'strval', array_keys( $scope ) );
				$goes    = $confirmed;
				$refusal = self::delete_unlisted( self::language_id( $lang ), $written + $kept, $intended, $domains, null === $guard ? '' : $guard->condition(), $in_file, $goes );

				if ( is_array( $goes ) && $goes !== $confirmed && ! $gone() ) {
					$result += $goes;
				}

				if ( '' !== $refusal ) {
					// Read before the ROLLBACK clears it.
					self::log_db_error( 'removing the existing translations', (string) $wpdb->last_error );
					$abort( $refusal );

					return $result;
				}

				if ( $gone() ) {
					$abort( $not_confirmed );

					return $result;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statement; constant SQL, no value/identifier, caching N/A.
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					// Read before the ROLLBACK clears it.
					self::log_db_error( 'committing a replace import', (string) $wpdb->last_error );
					$abort( $not_confirmed );

					return $result;
				}

				$open = false;

				// After the COMMIT too: one resent on a new connection committed nothing (the server rolled the unit back).
				if ( $gone() ) {
					$abort( $not_confirmed );

					return $result;
				}
			}
		} catch ( \Throwable $e ) {
			if ( $open ) {
				try {
					// Still armed for shutdown until this ROLLBACK ran.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control statement; constant SQL, no value/identifier, caching N/A.
					$open = false === Typed::wpdb()->query( 'ROLLBACK' );
				} catch ( \Throwable $rollback ) {
					unset( $rollback ); // The first throw is the one reported.
				}
			}

			if ( $replace ) {
				self::invalidate_language_caches( $lang );
			}

			throw $e;
		}

		if ( [] !== $old_forms ) {
			$result['kept_forms'] = self::kept_forms_line( $old_forms );
		}

		// Only after a write (a Replace here always wrote): caches and files first, then the listeners, as core fires its
		// actions after the write.
		if ( $result['imported'] > 0 ) {
			self::flush_language_caches( $lang );

			foreach ( $linked as $link ) {
				/** This action is documented in src/Database/Repository/TranslationGroupWrites.php */
				do_action( 'perflocale/translation/linked', ...$link );
			}

			/**
			 * Fires after a PO import writes string translations, so add-ons deriving state from the string tables can refresh
			 * it (an import can touch any domain, and --replace deletes a language's translations).
			 *
			 * @hook perflocale/strings/changed
			 *
			 * @param string $origin What changed the strings ('po_import').
			 */
			do_action( 'perflocale/strings/changed', 'po_import' );
		}

		return $result;
	}

	/**
	 * Blank refused forms; in a Replace each that carried a translation is marked kept, so delete_unlisted() leaves its
	 * stored value and link (rule 23: a refusal never deletes).
	 *
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $forms   The entry's forms.
	 * @param array<int, true>                                                                                            $keep    The entry's kept form indexes.
	 * @param array<int, int>                                                                                             $at      Refused form indexes.
	 * @param bool                                                                                                        $replace Replace mode.
	 * @return void
	 */
	private static function refuse_forms( array &$forms, array &$keep, array $at, bool $replace ): void {
		foreach ( $at as $i ) {
			if ( $replace && '' !== ( $forms[ $i ]['translation'] ?? '' ) ) {
				$keep[ $i ] = true;
			}

			if ( isset( $forms[ $i ] ) ) {
				$forms[ $i ]['translation'] = '';
			}
		}
	}

	/**
	 * Whether a row of the entry carries a translation to store (extra plural forms ride on a row and do not count).
	 *
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $forms Output of {@see self::entry_to_forms()}.
	 */
	private static function forms_have_translation( array $forms ): bool {
		foreach ( $forms as $form ) {
			if ( $form['translation'] !== '' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a translated row of the entry is one every write path accepts (StringRepository::refused()).
	 *
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $forms  Output of {@see self::entry_to_forms()}.
	 * @param string                                                                                                      $domain The entry's domain.
	 */
	private static function forms_writable( array $forms, string $domain ): bool {
		foreach ( $forms as $form ) {
			if ( $form['translation'] !== '' && ! StringRepository::refused( $domain, $form['context'], $form['original'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the entry loop skips every entry of this domain: one with a bar, or one the importing user may not see.
	 *
	 * @param string              $domain   The entry's domain.
	 * @param array<string, true> $excluded Denied domains as keys.
	 */
	private static function skipped_domain( string $domain, array $excluded ): bool {
		return str_contains( $domain, '|' ) || isset( $excluded[ $domain ] );
	}

	/**
	 * The counters for a file whose importable translations the sanitizer empties entirely, else null (also when nothing
	 * is importable before sanitizing). Importable follows the entry loop's order; stops at the first surviving value.
	 *
	 * @param \PO                 $po       Parsed file.
	 * @param callable            $sanitize Import sanitizer.
	 * @param array<string, true> $excluded Denied domains as keys.
	 * @return array{total_entries: int, no_translation: int, fuzzy_skipped: int, skipped: int, sanitized: int, sanitized_empty: int, restricted: int}|null
	 */
	private static function counts_if_sanitizer_empties_file( \PO $po, callable $sanitize, array $excluded ): ?array {
		$counts = [
			'total_entries'   => 0,
			'no_translation'  => 0,
			'fuzzy_skipped'   => 0,
			'skipped'         => 0,
			'sanitized'       => 0,
			'sanitized_empty' => 0,
			'restricted'      => 0,
		];

		foreach ( (array) $po->entries as $entry ) {
			if ( ! $entry instanceof \Translation_Entry || (string) $entry->singular === '' ) {
				continue;
			}

			++$counts['total_entries'];
			++$counts['skipped'];

			$raw_context = $entry->context !== null ? (string) $entry->context : '';
			$domain      = self::extract_domain( (string) ( $entry->extracted_comments ?? '' ) );

			if ( self::skipped_domain( $domain, $excluded ) ) {
				// As the loop: a barred domain is skipped before the restriction is counted.
				$counts['restricted'] += (int) ! str_contains( $domain, '|' );
				continue;
			}

			$forms = self::entry_to_forms( $entry, (string) $entry->singular, $raw_context, $domain );

			if ( ! self::forms_have_translation( $forms ) ) {
				++$counts['no_translation'];
				continue;
			}

			if ( in_array( 'fuzzy', (array) $entry->flags, true ) ) {
				++$counts['fuzzy_skipped'];
				continue;
			}

			if ( ! self::forms_writable( $forms, $domain ) ) {
				continue;
			}

			[ $clean_forms ] = self::sanitize_forms( $forms, $sanitize );

			if ( self::forms_writable( $clean_forms, $domain ) ) {
				return null;
			}

			++$counts['sanitized'];
			++$counts['sanitized_empty'];
		}

		return $counts['sanitized_empty'] > 0 ? $counts : null;
	}

	/**
	 * Describe the rows and plural forms of a partly surviving entry that the sanitizer emptied, so the import never
	 * reads as complete: an emptied row is not written (merge mode keeps what is stored), an emptied msgstr[2..N] is
	 * stored as an empty form.
	 *
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $forms       Forms as read from the file.
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $clean_forms The same forms after the sanitizer.
	 * @param string                                                                                                      $msgid       The entry's msgid, for the messages.
	 * @param bool                                                                                                        $replace     Replace mode (nothing stored is kept).
	 * @return array{0: int, 1: array<int, string>} Rows left unwritten (each a skip), and one message per emptied value.
	 */
	private static function report_partly_sanitized( array $forms, array $clean_forms, string $msgid, bool $replace ): array {
		$name     = mb_substr( $msgid, 0, 60 );
		$rows     = 0;
		$messages = [];

		foreach ( $forms as $i => $form ) {
			if ( $form['translation'] === '' ) {
				continue;
			}

			if ( $clean_forms[ $i ]['translation'] === '' ) {
				$later_forms = isset( $form['extra_forms'] ) && [] !== array_filter( $form['extra_forms'], static fn( string $extra ): bool => $extra !== '' );

				$message = $later_forms
					? sprintf(
						/* translators: %s: PO msgid */
						__( 'Partly imported: removing HTML that is not allowed left msgstr[1] of "%s" empty, so msgstr[1] and the plural forms after it were not imported.', 'perflocale' ),
						$name
					)
					: sprintf(
						/* translators: 1: plural form index (0 or 1), 2: PO msgid */
						__( 'Partly imported: removing HTML that is not allowed left msgstr[%1$d] of "%2$s" empty, so that form was not imported.', 'perflocale' ),
						(int) $i,
						$name
					);

				if ( ! $replace ) {
					$message .= ' ' . __( 'Any translation already stored for it was kept.', 'perflocale' );
				}

				++$rows;
				$messages[] = $message;
				continue;
			}

			foreach ( $form['extra_forms'] ?? [] as $k => $extra ) {
				if ( $extra !== '' && ( $clean_forms[ $i ]['extra_forms'][ $k ] ?? '' ) === '' ) {
					$messages[] = sprintf(
						/* translators: 1: plural form index (2 or higher), 2: PO msgid */
						__( 'Partly imported: removing HTML that is not allowed left msgstr[%1$d] of "%2$s" empty, and that plural form was stored without a translation.', 'perflocale' ),
						(int) $k + 2,
						$name
					);
				}
			}
		}

		return [ $rows, $messages ];
	}

	/**
	 * Run the sanitizer over every value of one entry; an emptied extra form stays '' in its slot (forms are indexed by
	 * CLDR category).
	 *
	 * @param array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}> $forms    Output of {@see self::entry_to_forms()}.
	 * @param callable                                                                                                    $sanitize Maps ( non-empty value, original ) to the string to store.
	 * @return array{0: array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}>, 1: bool}
	 *         The sanitized forms, and whether any value changed.
	 */
	private static function sanitize_forms( array $forms, callable $sanitize ): array {
		$altered = false;

		$apply = static function ( string $value, string $original ) use ( $sanitize, &$altered ): string {
			if ( $value === '' ) {
				return '';
			}

			$clean = self::apply_sanitizer( $sanitize, $value, $original );

			if ( $clean !== $value ) {
				$altered = true;
			}

			return $clean;
		};

		foreach ( $forms as $i => $form ) {
			$forms[ $i ]['translation'] = $apply( $form['translation'], $form['original'] );

			if ( isset( $form['extra_forms'] ) ) {
				$forms[ $i ]['extra_forms'] = array_map( static fn( string $extra ): string => $apply( $extra, $form['original'] ), $form['extra_forms'] );
			}
		}

		return [ $forms, $altered ];
	}

	/**
	 * Call the sanitizer; a non-scalar answer (null, an array) counts as nothing left.
	 *
	 * @param callable $sanitize Import sanitizer.
	 * @param string   $value    Non-empty translated value.
	 * @param string   $original The row's original.
	 * @return string
	 */
	private static function apply_sanitizer( callable $sanitize, string $value, string $original ): string {
		$clean = $sanitize( $value, $original );

		return is_scalar( $clean ) ? (string) $clean : '';
	}

	/**
	 * Why a Replace was rolled back: the string's group link for the language is another item's (health-check repairs it).
	 *
	 * @param int $string_id Row in the `strings` table.
	 * @return string
	 */
	private static function stranded_links_message( int $string_id ): string {
		return sprintf(
			/* translators: %d: id of the row in the plugin's strings table. */
			__( 'Replace import rolled back: string #%d shares its translation group with another item, so nothing was changed. Run "wp perflocale health-check --fix", then import again.', 'perflocale' ),
			$string_id
		);
	}

	/**
	 * Make one imported translation servable: heal the string's group when it cannot own a link, then write the link
	 * (upsert_link() takes only what is this string's). A group minted here is reclaimed on failure. Docs: docs-ai/11-code-rationale.md, "PoSync: string links and their two keys".
	 *
	 * @param \PerfLocale\Database\Repository\TranslationGroupRepository $group_repo  Group/link repository.
	 * @param int                                                        $string_id   Row in the `strings` table being linked.
	 * @param int                                                        $group_id    The string's group id; updated in place when healed, so the caller's later forms reuse it.
	 * @param int                                                        $language_id Target language id.
	 * @param bool                                                       $verified    True when the caller minted this exact group as `type = 'string'` moments ago, so the type probe can be skipped.
	 * @param bool                                                       $in_transaction True inside a replace import's transaction: a failed link write is returned at once, with no retry (no statement may run after a failure there).
	 * @param bool                                                       $preserve_owner Insert-only link write (upsert_link()): the own link is kept as it is, and the caller relabels it.
	 * @param \PerfLocale\Database\ConnectionGuard|null                  $guard          The Replace's open unit: every write carries its marker.
	 * @return string Empty string on success; otherwise the operator-facing reason nothing was linked.
	 */
	private static function link_string_translation(
		\PerfLocale\Database\Repository\TranslationGroupRepository $group_repo,
		int $string_id,
		int &$group_id,
		int $language_id,
		bool $verified = false,
		bool $in_transaction = false,
		bool $preserve_owner = false,
		?\PerfLocale\Database\ConnectionGuard $guard = null
	): string {
		global $wpdb;

		$original_group_id = $group_id;
		$minted_group_id   = 0;

		if ( $verified ) {
			\PerfLocale\Database\Repository\TranslationGroupRepository::remember_string_group( $group_id );
		}

		$fits  = ( $verified || $in_transaction ) ? $verified : $group_repo->is_string_group( $group_id );
		$owner = [];

		// In a Replace the group's type and its link for this language are read under the lock. The link must be this
		// string's: serving joins on group and language only, so another item's row may serve this string's other languages.
		// The type is compared by the column's collation, as serving does.
		if ( ! $verified && $in_transaction ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The lock suffix is a constant.
			$type = $group_id > 0 ? Readback::select( Typed::wpdb(), Typed::wpdb()->prepare( "SELECT type FROM %i WHERE id = %d AND type = 'string'" . ConnectionGuard::lock_suffix(), Schema::table( 'translation_groups' ), $group_id ) ) : [];
			$fits = null === $type ? null : isset( $type[0] );

			if ( $fits ) {
				// upsert_link() checks the type again: this locked read answers it.
				\PerfLocale\Database\Repository\TranslationGroupRepository::remember_string_group( $group_id );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The lock suffix is a constant.
				$owner = Readback::select( Typed::wpdb(), Typed::wpdb()->prepare( 'SELECT type, object_id FROM %i WHERE group_id = %d AND language_id = %d LIMIT 1' . ConnectionGuard::lock_suffix(), Schema::table( 'translation_links' ), $group_id, $language_id ) );
			}
		}

		// An unread type or owner is no proof the group serves nothing: refused (a Merge skips the entry), never moved.
		if ( null === $fits || null === $owner ) {
			return sprintf(
				/* translators: %d: id of the row in the plugin's strings table. */
				__( 'Could not link string #%d to the target language; its translation was not imported. Re-run the import to retry.', 'perflocale' ),
				$string_id
			);
		}

		if ( isset( $owner[0] ) && ! ( \PerfLocale\Enum\ObjectType::String->value === Scalar::str( $owner[0]['type'] ?? '' ) && $string_id === Scalar::int( $owner[0]['object_id'] ?? 0 ) ) ) {
			return self::stranded_links_message( $string_id );
		}

		// Only a missing or non-string group (it serves nothing) is replaced by one of the string's own.
		if ( ! $fits ) {
			$own = false;

			// In a Replace every write of the repair carries the unit's marker (assign()); Merge keeps the shared repair.
			if ( $in_transaction ) {
				$group_id = \PerfLocale\Database\Repository\StringGroupAssigner::assign( Typed::wpdb(), $string_id, true, $guard, $original_group_id );
				$own      = $group_id > 0;
			} else {
				$group_id = self::mint_string_group( $string_id, $original_group_id, false, $own );
			}

			$minted_group_id = $own ? $group_id : 0;

			if ( $group_id === 0 ) {
				$group_id = $original_group_id;

				return sprintf(
					/* translators: %d: id of the row in the plugin's strings table. */
					__( 'Could not create a translation group for string #%d; its translation was not imported. Re-run the import to retry.', 'perflocale' ),
					$string_id
				);
			}
		}

		// object_id is the string id; one upsert, so the string's other language links stay.
		$linked = $group_repo->upsert_link(
			$group_id,
			$string_id,
			$language_id,
			'translated',
			\PerfLocale\Enum\SourceType::Manual,
			$in_transaction,
			$preserve_owner,
			$guard
		);

		if ( $linked === false && $in_transaction ) {
			return sprintf(
				/* translators: %d: id of the row in the plugin's strings table. */
				__( 'Could not link string #%d to the target language; its translation was not imported. Re-run the import to retry.', 'perflocale' ),
				$string_id
			);
		}

		// No reap here: upsert_link() reaps a colliding row only with proof that it serves nobody.
		if ( $linked === false ) {
			// A group this call minted is reclaimed by primary key and the row put back.
			if ( $minted_group_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback of a write this method just made.
				$wpdb->delete(
					Schema::table( 'translation_groups' ),
					[ 'id' => $minted_group_id ],
					[ '%d' ]
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback of a write this method just made.
				$wpdb->update(
					Schema::table( 'strings' ),
					[ 'group_id' => $original_group_id ],
					[ 'id' => $string_id ],
					[ '%d' ],
					[ '%d' ]
				);

				$group_id = $original_group_id;
			}

			return sprintf(
				/* translators: %d: id of the row in the plugin's strings table. */
				__( 'Could not link string #%d to the target language; its translation was not imported. Re-run the import to retry.', 'perflocale' ),
				$string_id
			);
		}

		return '';
	}

	/**
	 * Mint a string group and point one string at it, exactly as the other self-heal paths do (same statements, order
	 * and checks). A failed INSERT changes nothing; a failed repoint reclaims the group. Then 0.
	 *
	 * @param int  $string_id      Row in the `strings` table to repair.
	 * @param int  $from           The group the caller read: the string moves only while it names it.
	 * @param bool $in_transaction True inside a replace import's transaction: a failed write is not
	 *                             followed by the clean-up DELETE (the caller rolls back).
	 * @param bool $own            Receives whether the group is this call's (false: another writer's repair won).
	 * @return int New group id, the winner's string group, or 0 when the repair could not be completed.
	 */
	private static function mint_string_group( int $string_id, int $from, bool $in_transaction = false, bool &$own = false ): int {
		global $wpdb;

		if ( $string_id <= 0 || ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Self-heal write; there is no cache to consult and no repository accessor that mints a bare string group.
		$inserted = $wpdb->insert(
			Schema::table( 'translation_groups' ),
			[ 'type' => \PerfLocale\Enum\ObjectType::String->value ],
			[ '%s' ]
		);

		if ( ! $inserted ) {
			return 0;
		}

		// insert_id only after a confirmed INSERT: after a failed one it can hold an earlier row's id.
		$group_id = (int) $wpdb->insert_id;

		if ( $group_id <= 0 ) {
			return 0;
		}

		$taken = \PerfLocale\Database\Repository\StringGroupAssigner::repoint( $wpdb, $string_id, $from, $group_id );

		if ( 0 === $taken ) {
			// In a transaction nothing follows a failed update: the caller's ROLLBACK removes the group.
			if ( ! $in_transaction ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reclaiming the group this method just created, by primary key.
				$wpdb->delete( Schema::table( 'translation_groups' ), [ 'id' => $group_id ], [ '%d' ] );
			}

			return 0;
		}

		$own = $taken === $group_id;

		return $taken;
	}

	/**
	 * Replace's last step, in its transaction: list what goes (unlisted()) under a lock, prove every written row holds the
	 * file's text and forms, then delete only the listed rest, each chunk by its exact row count.
	 *
	 * @param int                                       $language_id Language ID.
	 * @param array<int, int>                           $written     String id => group id of each stored or kept value.
	 * @param array<int, array{0: string, 1?: ?string}> $intended    String id => the translation, and extra_forms when written.
	 * @param string[]                                  $domains     Domains to delete in; none deletes nothing.
	 * @param string                                    $marker      The guard's condition, '' when none.
	 * @param array<string, true>                       $in_file     text_key() of the file's texts, as keys.
	 * @param array|bool|null                           $confirmed   announced() as the user confirmed it, true for anything; becomes the current one when that differs.
	 * @phpstan-param list<string> $domains
	 * @phpstan-param array{unlisted: int, links: int, domains: list<string>, language?: int}|bool|null $confirmed
	 * @return string '' when done, else the Replace-level refusal.
	 */
	private static function delete_unlisted( int $language_id, array $written, array $intended, array $domains, string $marker, array $in_file, array|bool|null &$confirmed ): string {
		if ( [] === $domains ) {
			return '';
		}

		$wpdb   = Typed::wpdb();
		$st     = Schema::table( 'string_translations' );
		$links  = Schema::table( 'translation_links' );
		$failed = __( 'Replace import rolled back: the database could not remove the existing translations, so nothing was changed.', 'perflocale' );
		$goes   = self::unlisted( $language_id, $domains, $in_file, $written, ConnectionGuard::lock_suffix() );

		if ( null === $goes ) {
			return $failed;
		}

		$now = self::announced( $goes, $domains, $language_id );

		if ( true !== $confirmed && ( ! is_array( $confirmed ) || self::sorted( $now ) !== self::sorted( $confirmed ) ) ) {
			$confirmed = $now;

			return __( 'Replace import did not start, so nothing was changed.', 'perflocale' );
		}

		// The stored-value proof, under the same lock: each written row holds the file's text and forms byte for byte (an
		// existing row an upsert skipped still holds its old ones).
		foreach ( array_chunk( array_keys( $intended ), 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %d per id; the lock suffix is a constant.
			$rows = Readback::select( $wpdb, $wpdb->prepare( 'SELECT string_id, translation, extra_forms FROM %i WHERE language_id = %d AND string_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')' . ConnectionGuard::lock_suffix(), $st, $language_id, ...$chunk ) );

			if ( null === $rows ) {
				return $failed;
			}

			$stored = [];

			foreach ( $rows as $row ) {
				$stored[ Scalar::int( $row['string_id'] ?? 0 ) ] = [ Scalar::str( $row['translation'] ?? '' ), null === ( $row['extra_forms'] ?? null ) ? null : Scalar::str( $row['extra_forms'] ) ];
			}

			foreach ( $chunk as $id ) {
				if ( array_slice( $stored[ $id ] ?? [], 0, count( $intended[ $id ] ) ) !== $intended[ $id ] ) {
					return __( 'Replace import rolled back: the database did not store every translation of the file, so nothing was changed.', 'perflocale' );
				}
			}
		}

		$guard = '' === $marker ? '' : ' AND ' . $marker;
		$drop  = static function ( bool $link_ids, array $ids ) use ( $wpdb, $language_id, $guard, $st, $links ): bool {
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %d per id.
				$prepared = $link_ids
					? $wpdb->prepare( "DELETE FROM %i WHERE language_id = %d AND id IN ({$in})", $links, $language_id, ...$chunk )
					: $wpdb->prepare( "DELETE FROM %i WHERE language_id = %d AND string_id IN ({$in})", $st, $language_id, ...$chunk );

				// The rows are locked: fewer is a statement that ran elsewhere (a resent one matches nothing).
				if ( ! is_string( $prepared ) || count( $chunk ) !== $wpdb->query( $prepared . $guard ) ) {
					return false;
				}
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}

			return true;
		};

		return $drop( false, $goes['values'] ) && $drop( true, $goes['links'] ) ? '' : $failed;
	}

	/**
	 * The condition "a strings row is in one of these domains", byte for byte; its values are the domains.
	 *
	 * @param string[] $domains Domains, at least one.
	 * @phpstan-param list<string> $domains
	 * @phpstan-return literal-string
	 */
	private static function inclusion( array $domains ): string {
		return 'CAST(domain AS BINARY) IN (' . implode( ',', array_fill( 0, count( $domains ), 'CAST(%s AS BINARY)' ) ) . ')';
	}

	/**
	 * The domains a Replace of these entries deletes in: those they store a translation in, never one only named.
	 *
	 * @param array<int, array{domain: string, forms: array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}>, extra_jsons: array<int, string|null>, keep: array<int, true>}> $prepared Validated entries.
	 * @return list<string>
	 */
	private static function replaced_domains( array $prepared ): array {
		$domains = [];

		foreach ( $prepared as $entry ) {
			if ( self::forms_have_translation( $entry['forms'] ) ) {
				$domains[ $entry['domain'] ] = true;
			}
		}

		return array_map( 'strval', array_keys( $domains ) );
	}

	/**
	 * What a Replace deletes in these domains (byte for byte): the language's values and string links whose text the file
	 * does not list. A link goes only by its own string, and only from a group that neither another domain's string nor a
	 * text of the file names. The plan reads it without a lock, delete_unlisted() again under one.
	 *
	 * @param int                 $language_id Language ID.
	 * @param string[]            $domains     Domains, at least one.
	 * @param array<string, true> $in_file     text_key() of the file's texts, as keys.
	 * @param array<int, int>     $written     String id => group id of each stored or kept value.
	 * @param literal-string      $lock        ConnectionGuard::lock_suffix() inside the transaction, '' without a lock.
	 * @phpstan-param list<string> $domains
	 * @return array{values: list<int>, links: list<int>}|null String ids of the values and link ids; null when a read failed.
	 */
	private static function unlisted( int $language_id, array $domains, array $in_file, array $written = [], string $lock = '' ): ?array {
		$wpdb    = Typed::wpdb();
		$strings = Schema::table( 'strings' );
		$in_sql  = self::inclusion( $domains );
		$values  = self::listed( $wpdb, "SELECT string_id FROM %i WHERE language_id = %d AND string_id > %d AND string_id IN ( SELECT id FROM %i WHERE {$in_sql} ) ORDER BY string_id", [ Schema::table( 'string_translations' ), $language_id ], array_merge( [ $strings ], $domains ), false, $lock );
		$links   = self::listed( $wpdb, "SELECT id, group_id FROM %i WHERE language_id = %d AND id > %d AND type = %s AND group_id IN ( SELECT id FROM %i WHERE type = 'string' ) AND object_id IN ( SELECT id FROM %i WHERE {$in_sql} ) AND group_id NOT IN ( SELECT group_id FROM %i WHERE NOT ( {$in_sql} ) ) ORDER BY id", [ Schema::table( 'translation_links' ), $language_id ], array_merge( [ \PerfLocale\Enum\ObjectType::String->value, Schema::table( 'translation_groups' ), $strings ], $domains, [ $strings ], $domains ), true, $lock );

		if ( null === $values || null === $links ) {
			return null;
		}

		$groups = array_flip( $written );
		$values = array_diff_key( $values, $written );
		$links  = array_filter( $links, static fn( int $group ): bool => ! isset( $groups[ $group ] ) );
		$ids    = self::held_by_file( $wpdb, 'id', array_keys( $values ), $in_file, $lock );
		$groups = null === $ids ? null : self::held_by_file( $wpdb, 'group_id', array_values( array_unique( $links ) ), $in_file, $lock );

		return null === $ids || null === $groups ? null : [
			'values' => array_keys( array_diff_key( $values, $ids ) ),
			'links'  => array_keys( array_filter( $links, static fn( int $group ): bool => ! isset( $groups[ $group ] ) ) ),
		];
	}

	/**
	 * What the user is told that goes: the number of values; of links only while no value goes (a value's own link is not news).
	 *
	 * @param array    $goes    unlisted(), [] for nothing.
	 * @param string[] $domains The domains it covers.
	 * @param int      $language_id The language it is for.
	 * @phpstan-param array{values?: list<int>, links?: list<int>} $goes
	 * @phpstan-param list<string> $domains
	 * @return array{unlisted: int, links: int, domains: list<string>, language: int}
	 */
	private static function announced( array $goes, array $domains, int $language_id ): array {
		$values = count( $goes['values'] ?? [] );

		return [
			'unlisted' => $values,
			'links'    => 0 === $values ? count( $goes['links'] ?? [] ) : 0,
			'domains'  => $domains,
			'language' => $language_id,
		];
	}

	/**
	 * An announced() with its domains in byte order, to compare two of them.
	 *
	 * @param array{unlisted: int, links: int, domains: list<string>, language?: int} $goes The announcement.
	 * @return array{0: int, 1: int, 2: list<string>}
	 */
	private static function sorted( array $goes ): array {
		sort( $goes['domains'], SORT_STRING );

		return [ $goes['unlisted'], $goes['links'], $goes['domains'] ];
	}

	/**
	 * Which of these string or group ids belong to a text the file lists; an empty text counts as listed, as no PO entry can hold one.
	 *
	 * @param \wpdb               $wpdb    Database.
	 * @param string              $column  id or group_id.
	 * @param array<int, int>     $ids     Values of that column.
	 * @param array<string, true> $in_file text_key() of the file's texts, as keys.
	 * @param literal-string      $lock    As unlisted().
	 * @return array<int, true>|null As keys; null when a read failed.
	 */
	private static function held_by_file( \wpdb $wpdb, string $column, array $ids, array $in_file, string $lock ): ?array {
		$held = [];

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One %d per id; the lock suffix is a constant.
			$rows = Readback::select( $wpdb, $wpdb->prepare( 'SELECT %i AS held_by, domain, context, original FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')' . $lock, $column, Schema::table( 'strings' ), $column, ...$chunk ) );

			if ( null === $rows ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$text = Scalar::str( $row['original'] ?? '' );

				if ( '' === $text || isset( $in_file[ self::text_key( Scalar::str( $row['domain'] ?? '' ), Scalar::str( $row['context'] ?? '' ), $text ) ] ) ) {
					$held[ Scalar::int( $row['held_by'] ?? 0 ) ] = true;
				}
			}
		}

		return $held;
	}

	/**
	 * A text's identity as a PO file can state it: LF line ends, and no context for the default domain's '0' (core's
	 * PO::export_entry() writes none for a falsy one).
	 *
	 * @param string $domain   Text domain.
	 * @param string $context  Stored context.
	 * @param string $original Original text.
	 */
	private static function text_key( string $domain, string $context, string $original ): string {
		return \PerfLocale\Util\StateHash::plain( $domain, '0' === $context && 'default' === $domain ? '' : $context, self::normalise_newlines( $original ) );
	}

	/**
	 * A language's rows by checked reads (Readback: a failed or cancelled read is not "none") in pages of 5000 by key,
	 * locked to COMMIT with a lock suffix.
	 *
	 * @param \wpdb          $wpdb Database.
	 * @param literal-string $sql  SELECT key[, value] ... `key > %d` ... ORDER BY key, without LIMIT.
	 * @param array<mixed>   $head Arguments before the key bound.
	 * @param array<mixed>   $tail Arguments after it.
	 * @param bool           $pair Whether a second column is read.
	 * @param literal-string $lock As unlisted().
	 * @return array<int, int>|null Key => second column (or key), null when a read failed.
	 */
	private static function listed( \wpdb $wpdb, string $sql, array $head, array $tail, bool $pair, string $lock ): ?array {
		$rows  = [];
		$after = 0;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed texts and placeholders only.
			$page = Readback::select( $wpdb, $wpdb->prepare( $sql . ' LIMIT 5000' . $lock, ...array_merge( $head, [ $after ], $tail ) ) );

			if ( null === $page ) {
				return null;
			}

			foreach ( $page as $row ) {
				$cols           = array_values( $row );
				$after          = Scalar::int( $cols[0] ?? 0 );
				$rows[ $after ] = $pair ? Scalar::int( $cols[1] ?? 0 ) : $after;
			}

			$full = 5000 === count( $page );
		} while ( $full );

		return $rows;
	}

	/**
	 * Load WordPress's bundled gettext classes (wp-includes/pomo/ is not autoloaded).
	 *
	 * @return void
	 */
	private static function load_pomo(): void {
		if ( ! class_exists( 'PO' ) ) {
			require_once ABSPATH . WPINC . '/pomo/po.php';
		}
		if ( ! class_exists( 'Translation_Entry' ) ) {
			require_once ABSPATH . WPINC . '/pomo/entry.php';
		}
	}

	/**
	 * Resolve a language slug to its row, by a checked read: a cancelled lookup leaves another language's row in wpdb.
	 *
	 * @param \wpdb  $wpdb Database.
	 * @param string $slug Language slug.
	 * @return object|false|null Language row, null when there is none, false when unread.
	 */
	private static function resolve_language( \wpdb $wpdb, string $slug ): object|false|null {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One checked read per export or import.
		$rows = self::read_rows( $wpdb, $wpdb->prepare( 'SELECT id, slug, locale FROM %i WHERE slug = %s LIMIT 1', Schema::table( 'languages' ), $slug ) );

		return null === $rows ? false : ( $rows[0] ?? null );
	}

	/**
	 * The `domain: <name>` token of an entry's extracted comments.
	 *
	 * @param string $extracted PO `#.` comments for one entry.
	 * @return string Domain string, or 'default' when absent.
	 */
	private static function extract_domain( string $extracted ): string {
		return self::named_domain( $extracted ) ?? 'default';
	}

	/**
	 * As extract_domain(), null when the entry names none.
	 *
	 * @param string $extracted PO `#.` comments for one entry.
	 * @return string|null
	 */
	private static function named_domain( string $extracted ): ?string {
		foreach ( preg_split( '/\r?\n/', $extracted ) as $line ) {
			$line = trim( $line );

			if ( str_starts_with( $line, self::DOMAIN_PREFIX ) ) {
				return trim( substr( $line, strlen( self::DOMAIN_PREFIX ) ) );
			}
		}

		return null;
	}

	/**
	 * The source rows a PO entry maps to: one, or for a gettext plural entry two, as the scanner stores _n()/_nx()
	 * ('singular' / 'plural' or "<msgctxt> (plural)"); forms 2..N ride on the plural row's 'extra_forms'.
	 *
	 * @param \Translation_Entry $entry    Parsed PO entry.
	 * @param string             $singular The entry's msgid (already stringified).
	 * @param string             $raw_ctx  The entry's raw msgctxt.
	 * @param string             $domain   Domain resolved from the entry comment.
	 * @return array<int,array{original:string,context:string,translation:string,extra_forms?:array<int,string>}>
	 */
	private static function entry_to_forms( \Translation_Entry $entry, string $singular, string $raw_ctx, string $domain ): array {
		$plural = (string) ( $entry->plural ?? '' );
		// NUL ends a plural form in the translation files.
		$texts = array_map( static fn( mixed $text ): string => str_replace( "\0", '', \PerfLocale\Util\Scalar::str( $text ) ), (array) $entry->translations );

		if ( ! $entry->is_plural || $plural === '' ) {
			return [
				[
					'original'    => $singular,
					'context'     => self::decompose_context( $raw_ctx, $domain ),
					'translation' => $texts[0] ?? '',
				],
			];
		}

		$base = self::decompose_context( $raw_ctx, $domain );

		// Forms 2..N ride on the plural row; both runtimes pick one by the locale's CLDR form index.
		$extra = array_values( array_slice( $texts, 2 ) );

		return [
			[
				'original'    => $singular,
				'context'     => $base !== '' ? $base : 'singular',
				'translation' => $texts[0] ?? '',
			],
			[
				'original'    => $plural,
				'context'     => $base !== '' ? $base . ' (plural)' : 'plural',
				'translation' => $texts[1] ?? '',
				'extra_forms' => $extra,
			],
		];
	}

	/**
	 * What a batch's strings hold in a language, per string id: held_pair(), or null without a translation; one read by source hash, missing strings absent.
	 *
	 * @param string $strings_table The strings table.
	 * @param string $st_table      The string_translations table.
	 * @param object $lang          The language row.
	 * @param array  $entries       The batch's validated entries; a refused form has translation ''.
	 * @phpstan-param list<array{domain: string, forms: array<int, array{original: string, context: string, translation: string, extra_forms?: array<int, string>}>, extra_jsons: array<int, string|null>, keep: array<int, true>}> $entries
	 * @return array<int, array{0: string, 1: string|null, 2: string}|null>
	 */
	private static function held_translations( string $strings_table, string $st_table, object $lang, array $entries ): array {
		global $wpdb;

		$language_id = self::language_id( $lang );

		if ( ! $wpdb instanceof \wpdb || $language_id <= 0 ) {
			return [];
		}

		$hashes = [];

		foreach ( $entries as [ 'domain' => $domain, 'forms' => $forms ] ) {
			foreach ( $forms as $form ) {
				if ( $form['translation'] !== '' ) {
					$hashes[ StringRepository::compute_hash( $domain, $form['context'], $form['original'] ) ] = [ 'domain' => $domain ] + $form;
				}
			}
		}

		if ( $hashes === [] ) {
			return [];
		}

		$hashes = array_keys( $hashes );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read per batch of an import; tables bound with %i, one %s placeholder per hash.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id AS string_id, st.string_id AS held_id, st.translation, st.extra_forms
				 FROM %i s
				 LEFT JOIN %i st ON st.string_id = s.id AND st.language_id = %d
				 WHERE s.original_hash IN (' . implode( ', ', array_fill( 0, count( $hashes ), '%s' ) ) . ')',
				$strings_table,
				$st_table,
				$language_id,
				...$hashes
			),
			ARRAY_A
		);
		// phpcs:enable

		$held = [];

		foreach ( $rows as $row ) {
			$string_id = $row['string_id'] ?? null;

			if ( ! is_numeric( $string_id ) ) {
				continue;
			}

			$held[ (int) $string_id ] = null === ( $row['held_id'] ?? null ) ? null : self::held_pair( $row );
		}

		return $held;
	}

	/**
	 * What one string holds in a language, as held_translations() reports it.
	 *
	 * @param string $st_table  The string_translations table.
	 * @param object $lang      The language row.
	 * @param int    $string_id The string id.
	 * @return array{0: string, 1: string|null, 2: string}|null
	 */
	private static function held_translation( string $st_table, object $lang, int $string_id ): ?array {
		global $wpdb;

		$language_id = self::language_id( $lang );

		if ( ! $wpdb instanceof \wpdb || $language_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A primary-key read before one import write; the table is bound with %i.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT translation, extra_forms FROM %i WHERE string_id = %d AND language_id = %d',
				$st_table,
				$string_id,
				$language_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::held_pair( $row ) : null;
	}

	/**
	 * A language row's id, 0 when it has none.
	 *
	 * @param object $lang The language row.
	 * @return int
	 */
	private static function language_id( object $lang ): int {
		$id = get_object_vars( $lang )['id'] ?? null;

		return is_numeric( $id ) ? (int) $id : 0;
	}

	/**
	 * The SHA-1s of a string_translations row: the translation, the extra forms (null without), the translation as in_po().
	 *
	 * @param array<mixed> $row The row, with translation and extra_forms.
	 * @return array{0: string, 1: string|null, 2: string}
	 */
	private static function held_pair( array $row ): array {
		$translation = Scalar::str( $row['translation'] ?? '' );
		$extra       = $row['extra_forms'] ?? null;

		return [ sha1( $translation ), is_string( $extra ) ? sha1( $extra ) : null, sha1( self::in_po( $translation ) ) ];
	}
}
