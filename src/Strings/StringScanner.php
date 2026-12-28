<?php
/**
 * String scanner - finds translatable strings in PHP files.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\StringRepository;
use PerfLocale\Util\FilePath;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../Util/FilePath.php';

/**
 * Scans PHP files for WordPress i18n calls, with batched inserts and a file size cap.
 */
final class StringScanner {

	/**
	 * Maximum file size to scan (2 MB). Larger files are skipped.
	 */
	private const MAX_FILE_SIZE = 2 * 1024 * 1024;

	/**
	 * The count of _n() and _nx(): one whole argument (quotes, and commas inside up to three levels of parentheses), set
	 * as a group; else anything without a comma. Possessive: no backtracking into it.
	 */
	private const COUNT = '(?:((?>[^(),\'"]++|\'(?>\\\\.|[^\'\\\\])*+\'|"(?>\\\\.|[^"\\\\])*+"|\((?>[^()]++|\((?>[^()]++|\([^()]*+\))*+\))*+\))++)|[^,]+)';

	/**
	 * Regex patterns for translation function calls.
	 *
	 * Atomic groups `(?>...)` stop catastrophic backtracking on malformed files (long backslash runs, open quotes).
	 * A trailing comma is part of a call; after _n() and _nx() only when the count was read as one whole argument.
	 */
	private const PATTERNS = [
		// The simple i18n functions; a single-argument call has the domain 'default'.
		'simple'         => '/\b(?:__|_e|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\s*\(\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*(?:,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*)?(?:,\s*)?\)/s',

		// The context-aware i18n functions.
		'context'        => '/\b(?:_x|_ex|esc_html_x|esc_attr_x)\s*\(\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*(?:,\s*)?\)/s',

		// _n() - singular + plural.
		'plural'         => '/\b_n\s*\(\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*+' . self::COUNT . ',\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*(?(5),?+\s*)\)/s',

		// _nx() - plural with context.
		'plural_context' => '/\b_nx\s*\(\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*+' . self::COUNT . ',\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*(?(5),?+\s*)\)/s',

		// _n_noop(), _nx_noop() - nooped plurals (for later translation).
		'noop'           => '/\b_n_noop\s*\(\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*,\s*(?:\'((?>\\\\.|[^\'\\\\])*)\'|"((?>\\\\.|[^"\\\\])*)")\s*(?:,\s*)?\)/s',
	];

	/**
	 * @var StringRepository
	 */
	private readonly StringRepository $repo;

	/**
	 * Precompiled exclusion regex (built once from excluded paths).
	 *
	 * @var string|null
	 */
	private ?string $exclusion_regex = null;

	/**
	 * Whether the most recent scan() read everything it walked.
	 *
	 * @var bool
	 */
	private bool $last_scan_complete = true;

	/**
	 * Batches of the most recent scan() whose stored strings could not be re-marked as seen.
	 *
	 * @var int
	 */
	private int $last_scan_unmarked_batches = 0;

	/**
	 * Stored path of the first file the most recent scan() left unread though it may run (over the size cap, or skipped
	 * only through its real path); '' for none. A row keeps its first writer's path, so nothing is then proven absent.
	 *
	 * @var string
	 */
	private string $last_scan_unread = '';

	/**
	 * Constructor.
	 *
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( CacheManager $cache ) {
		$this->repo = new StringRepository( $cache );
	}

	/**
	 * Scan a directory, or one PHP file (a single-file plugin), for translatable strings.
	 *
	 * @param string $directory Directory or PHP file to scan.
	 * @param string $domain Optional domain filter (only scan this domain).
	 * @param int    $batch_size Flush to DB every N strings.
	 * @return array{found: int, inserted: int}
	 */
	public function scan( string $directory, string $domain = '', int $batch_size = 500 ): array {
		$this->last_scan_complete         = true;
		$this->last_scan_unmarked_batches = 0;
		$this->last_scan_unread           = '';

		$single = is_file( $directory );

		if ( ! $single && ( ! is_dir( $directory ) || ! is_readable( $directory ) ) ) {
			$this->last_scan_complete = false;

			return [
				'found'    => 0,
				'inserted' => 0,
			];
		}

		$exclusion_regex = $this->get_exclusion_regex();
		$found           = 0;
		$inserted        = 0;
		$batch           = [];
		$capped          = [];

		// Exclusions match the path below the scan root, never the realpath: a site living under
		// `/var/www/test/` would otherwise have every file excluded.
		$scan_root = realpath( $directory );
		$scan_root = false === $scan_root ? '' : rtrim( $scan_root, '/' );

		/**
		 * Maximum size of a single PHP file the scanner reads; bigger files are skipped. At least 64 KB.
		 *
		 * @hook perflocale/strings/scanner/max_file_bytes
		 * @param int $bytes Default 2097152 (2 MB).
		 */
		$max_file_size = (int) apply_filters( 'perflocale/strings/scanner/max_file_bytes', self::MAX_FILE_SIZE );
		$max_file_size = max( 64 * 1024, $max_file_size );

		/**
		 * Strings buffered before each bulk insert. Clamped to 50-5000.
		 *
		 * Receives, and overrides, the batch size the caller passed to scan().
		 *
		 * @hook perflocale/strings/scanner/batch_size
		 * @param int $size Default whatever the caller passed (500).
		 */
		$batch_size = (int) apply_filters( 'perflocale/strings/scanner/batch_size', $batch_size );
		$batch_size = max( 50, min( 5000, $batch_size ) );

		try {
			$iterator = $single ? [ new \SplFileInfo( $directory ) ] : new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator(
					$directory,
					\RecursiveDirectoryIterator::SKIP_DOTS | \RecursiveDirectoryIterator::FOLLOW_SYMLINKS
				),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iterator as $file ) {
				// Not a file entry: nothing was read.
				if ( ! $file instanceof \SplFileInfo ) {
					$this->last_scan_complete = false;
					continue;
				}

				// Only scan PHP files (case-insensitive).
				if ( strtolower( $file->getExtension() ) !== 'php' ) {
					continue;
				}

				$filepath = $file->getRealPath();
				$pathname = (string) $file->getPathname();

				// Unresolved, or no file there (Windows resolves a broken link to its missing target): a failed read unless
				// the visible path is excluded.
				if ( false === $filepath || ! is_file( $filepath ) ) {
					$base       = rtrim( $directory, '/\\' );
					$unresolved = str_starts_with( $pathname, $base ) ? substr( $pathname, strlen( $base ) ) : $pathname;

					if ( '' === $exclusion_regex || ! preg_match( $exclusion_regex, '/' . ltrim( FilePath::local( $unresolved ), '/' ) ) ) {
						$this->last_scan_complete = false;
					}

					continue;
				}

				// Skip excluded paths, measured from the scan root.
				if ( '' !== $exclusion_regex ) {
					$relative = $filepath;

					if ( '' !== $scan_root && str_starts_with( $filepath, $scan_root ) ) {
						$relative = substr( $filepath, strlen( $scan_root ) );
					}

					// Leading slash, so the segment regex also matches the first directory below the root; '/' on Windows too.
					if ( preg_match( $exclusion_regex, '/' . ltrim( FilePath::local( $relative ), '/' ) ) ) {
						// Skipped through a link only: the GC sees the visible path, which it would not keep.
						$base    = rtrim( $directory, '/\\' );
						$visible = str_starts_with( $pathname, $base ) ? substr( $pathname, strlen( $base ) ) : $pathname;

						if ( '' === $this->last_scan_unread && 0 === preg_match( $exclusion_regex, '/' . ltrim( FilePath::local( $visible ), '/' ) ) ) {
							$this->last_scan_unread = sanitize_text_field( self::stored_path( $pathname, $directory ) );
						}

						continue;
					}
				}

				try {
					$filesize = $file->getSize();
				} catch ( \RuntimeException ) {
					$filesize = false;
				}

				// No size: not read, so coverage is incomplete.
				if ( ! is_int( $filesize ) ) {
					$this->last_scan_complete = false;
					continue;
				}

				// Over the size cap: not parsed; its stored rows are re-marked by path below.
				if ( $filesize > $max_file_size ) {
					$capped[]               = sanitize_text_field( self::stored_path( $pathname, $directory ) );
					$this->last_scan_unread = '' === $this->last_scan_unread ? $capped[ count( $capped ) - 1 ] : $this->last_scan_unread;
					continue;
				}

				if ( 0 === $filesize ) {
					continue;
				}

				// Named by the path below the scanned folder, not the real path: a linked theme stays under wp-content.
				$strings = $this->scan_file( $filepath, $domain, self::stored_path( $pathname, $directory ) );
				$found  += count( $strings );

				foreach ( $strings as $string ) {
					$batch[] = $string;

					if ( count( $batch ) >= $batch_size ) {
						$inserted += $this->repo->bulk_insert( $batch, $marked );
						$batch     = [];

						if ( ! $marked ) {
							++$this->last_scan_unmarked_batches;
						}
					}
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			// A directory that cannot be opened (or a symlink loop) ends the walk of the whole target.
			$this->last_scan_complete = false;

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'PerfLocale scanner: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		if ( ! empty( $batch ) ) {
			$inserted += $this->repo->bulk_insert( $batch, $marked );

			if ( ! $marked ) {
				++$this->last_scan_unmarked_batches;
			}
		}

		if ( [] !== $capped && ! $this->touch_files( $capped, $domain ) ) {
			++$this->last_scan_unmarked_batches;
		}

		return [
			'found'    => $found,
			'inserted' => $inserted,
		];
	}

	/**
	 * Whether the most recent scan() read every directory and PHP file it walked.
	 *
	 * If not, unread strings were not re-marked as seen. Excluded files count as read, as does a file over the size cap
	 * (its rows are re-marked by path); a file without a size or a path that does not resolve does not.
	 *
	 * @return bool
	 */
	public function last_scan_complete(): bool {
		return $this->last_scan_complete;
	}

	/**
	 * Stored path of the first file the most recent scan() left unread though it may run; '' for none.
	 *
	 * @return string
	 */
	public function last_scan_unread(): string {
		return $this->last_scan_unread;
	}

	/**
	 * Mark seen the stored rows whose file_path names one of the files (files over the size cap).
	 *
	 * Ids by a plain read (file_path has no index), then UPDATE by primary key: no lock on the whole table.
	 *
	 * @param array<int, string> $paths  Paths as stored.
	 * @param string             $domain Domain filter of the scan ('' = all).
	 * @return bool False when a read or write failed.
	 */
	private function touch_files( array $paths, string $domain ): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$table = \PerfLocale\Database\Schema::table( 'strings' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholder lists only.
		foreach ( array_chunk( array_values( array_unique( $paths ) ), 100 ) as $chunk ) {
			$where = 'file_path IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')';
			$bind  = array_merge( [ $table ], $chunk );

			if ( '' !== $domain ) {
				$where .= ' AND domain = %s';
				$bind[] = $domain;
			}

			$sql = $wpdb->prepare( "SELECT id FROM %i WHERE {$where}", $bind );
			$ids = is_string( $sql ) ? $wpdb->get_col( $sql ) : null;

			if ( ! is_array( $ids ) || '' !== $wpdb->last_error ) {
				return false;
			}

			$ids = array_values( array_filter( array_map( static fn( $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ) ) );

			foreach ( array_chunk( $ids, 500 ) as $id_chunk ) {
				$sql = $wpdb->prepare(
					'UPDATE %i SET last_seen_at = CURRENT_TIMESTAMP WHERE id IN (' . implode( ',', array_fill( 0, count( $id_chunk ), '%d' ) ) . ')',
					array_merge( [ $table ], $id_chunk )
				);

				if ( ! is_string( $sql ) || false === $wpdb->query( $sql ) ) {
					return false;
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return true;
	}

	/**
	 * Run preg_match_all() with offsets; a failed match (backtrack or JIT limit) is a failed read, not "no strings".
	 *
	 * @param string $pattern Pattern.
	 * @param string $content File content.
	 * @param mixed  $matches Set to the matches.
	 * @param-out list<array<array{string, int}>> $matches
	 * @return int Matches; 0 also after a failure.
	 */
	private function match_all( string $pattern, string $content, mixed &$matches ): int {
		$found = preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		if ( false === $found ) {
			$this->last_scan_complete = false;
			$matches                  = [];

			return 0;
		}

		return $found;
	}

	/**
	 * Batches of the most recent scan() whose stored strings kept their last_seen_at (a query failed).
	 *
	 * @return int
	 */
	public function last_scan_unmarked_batches(): int {
		return $this->last_scan_unmarked_batches;
	}

	/**
	 * Scan a single file for translatable strings.
	 *
	 * @param string      $filepath  Absolute file path.
	 * @param string      $domain    Optional domain filter.
	 * @param string|null $file_path Path to store; null: from $filepath (stored_path()).
	 * @return array<int, array{domain: string, context: string, original: string, file_path: string, line_number: int}>
	 */
	public function scan_file( string $filepath, string $domain = '', ?string $file_path = null ): array {
		if ( ! is_readable( $filepath ) ) {
			$this->last_scan_complete = false;

			return [];
		}

		$content = file_get_contents( $filepath ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( $content === false ) {
			$this->last_scan_complete = false;

			return [];
		}

		if ( $content === '' ) {
			return [];
		}

		$relative_path = $file_path ?? self::stored_path( $filepath );
		$strings       = [];
		$line_offsets  = $this->build_line_offsets( $content );

		// Simple i18n functions - __, _e, esc_html__, esc_attr__, esc_html_e, esc_attr_e.
		if ( $this->match_all( self::PATTERNS['simple'], $content, $matches ) ) {
			foreach ( $matches as $match ) {
				$text         = $this->decode_captured( $match, 1, 2 );
				$match_domain = $this->decode_captured( $match, 3, 4 );
				$match_domain = $match_domain !== '' ? $match_domain : 'default';

				if ( $text === '' ) {
					continue;
				}

				if ( $domain !== '' && $match_domain !== $domain ) {
					continue;
				}

				$strings[] = [
					'domain'      => $match_domain,
					'context'     => '',
					'original'    => $text,
					'file_path'   => $relative_path,
					'line_number' => $this->offset_to_line( $line_offsets, $match[0][1] ),
				];
			}
		}

		// Context-aware i18n functions - _x, _ex, esc_html_x, esc_attr_x.
		if ( $this->match_all( self::PATTERNS['context'], $content, $matches ) ) {
			foreach ( $matches as $match ) {
				$text         = $this->decode_captured( $match, 1, 2 );
				$context      = $this->decode_captured( $match, 3, 4 );
				$match_domain = $this->decode_captured( $match, 5, 6 );

				if ( $text === '' ) {
					continue;
				}

				if ( $domain !== '' && $match_domain !== $domain ) {
					continue;
				}

				$strings[] = [
					'domain'      => $match_domain,
					'context'     => $context,
					'original'    => $text,
					'file_path'   => $relative_path,
					'line_number' => $this->offset_to_line( $line_offsets, $match[0][1] ),
				];
			}
		}

		// Plural: _n() - two entries per match (singular + plural).
		if ( $this->match_all( self::PATTERNS['plural'], $content, $matches ) ) {
			foreach ( $matches as $match ) {
				$singular     = $this->decode_captured( $match, 1, 2 );
				$plural       = $this->decode_captured( $match, 3, 4 );
				$match_domain = $this->decode_captured( $match, 6, 7 );

				if ( $domain !== '' && $match_domain !== $domain ) {
					continue;
				}

				$line = $this->offset_to_line( $line_offsets, $match[0][1] );

				if ( $singular !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => 'singular',
						'original'    => $singular,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}

				if ( $plural !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => 'plural',
						'original'    => $plural,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}
			}
		}

		// Plural with context: _nx().
		if ( $this->match_all( self::PATTERNS['plural_context'], $content, $matches ) ) {
			foreach ( $matches as $match ) {
				$singular     = $this->decode_captured( $match, 1, 2 );
				$plural       = $this->decode_captured( $match, 3, 4 );
				$context      = $this->decode_captured( $match, 6, 7 );
				$match_domain = $this->decode_captured( $match, 8, 9 );

				if ( $domain !== '' && $match_domain !== $domain ) {
					continue;
				}

				$line = $this->offset_to_line( $line_offsets, $match[0][1] );

				if ( $singular !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => $context,
						'original'    => $singular,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}

				if ( $plural !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => $context . ' (plural)',
						'original'    => $plural,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}
			}
		}

		// Nooped plurals: _n_noop().
		if ( $this->match_all( self::PATTERNS['noop'], $content, $matches ) ) {
			foreach ( $matches as $match ) {
				$singular     = $this->decode_captured( $match, 1, 2 );
				$plural       = $this->decode_captured( $match, 3, 4 );
				$match_domain = $this->decode_captured( $match, 5, 6 );

				if ( $domain !== '' && $match_domain !== $domain ) {
					continue;
				}

				$line = $this->offset_to_line( $line_offsets, $match[0][1] );

				if ( $singular !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => 'singular',
						'original'    => $singular,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}

				if ( $plural !== '' ) {
					$strings[] = [
						'domain'      => $match_domain,
						'context'     => 'plural',
						'original'    => $plural,
						'file_path'   => $relative_path,
						'line_number' => $line,
					];
				}
			}
		}

		// Free content memory before returning.
		unset( $content, $line_offsets );

		return $strings;
	}

	/**
	 * Decode a captured i18n literal to its runtime value, by the quote style that matched.
	 *
	 * Not stripslashes(): it mis-decodes both styles, and the original must hash as gettext's runtime input.
	 *
	 * @param array<array{0: string, 1: int}> $match  One PREG_SET_ORDER match.
	 * @param int                             $single Capture index of the single-quoted body.
	 * @param int                             $double Capture index of the double-quoted body.
	 * @return string Decoded runtime string.
	 */
	private function decode_captured( array $match, int $single, int $double ): string {
		if ( isset( $match[ $single ] ) && $match[ $single ][1] !== -1 ) {
			return $this->decode_single_quoted( (string) $match[ $single ][0] );
		}

		if ( isset( $match[ $double ] ) && $match[ $double ][1] !== -1 ) {
			return $this->decode_double_quoted( (string) $match[ $double ][0] );
		}

		return '';
	}

	/**
	 * Decode a single-quoted PHP string body: only \\ and \' are escapes.
	 *
	 * @param string $body Raw bytes between the quotes.
	 * @return string
	 */
	private function decode_single_quoted( string $body ): string {
		return str_replace( [ '\\\\', "\\'" ], [ '\\', "'" ], $body );
	}

	/**
	 * Decode a double-quoted PHP string body as PHP does, so the original equals gettext's runtime input.
	 *
	 * @param string $body Raw bytes between the quotes.
	 * @return string
	 */
	private function decode_double_quoted( string $body ): string {
		return (string) preg_replace_callback(
			'/\\\\(\\\\|"|\$|n|r|t|v|e|f|[0-7]{1,3}|x[0-9A-Fa-f]{1,2}|u\{[0-9A-Fa-f]+\})/',
			static function ( array $m ): string {
				switch ( $m[1] ) {
					case '\\':
						return '\\';
					case '"':
						return '"';
					case '$':
						return '$';
					case 'n':
						return "\n";
					case 'r':
						return "\r";
					case 't':
						return "\t";
					case 'v':
						return "\v";
					case 'e':
						return "\033";
					case 'f':
						return "\f";
				}

				if ( $m[1][0] === 'x' ) {
					return chr( hexdec( substr( $m[1], 1 ) ) );
				}

				if ( $m[1][0] === 'u' ) {
					$hex = ltrim( substr( $m[1], 2, -1 ), '0' );

					// Over 6 digits is above U+10FFFF; hexdec() would overflow to a float.
					return self::codepoint_to_utf8( strlen( $hex ) > 6 ? -1 : (int) hexdec( $hex ) );
				}

				return chr( octdec( $m[1] ) ); // 1-3 octal digits.
			},
			$body
		);
	}

	/**
	 * Encode a Unicode codepoint as UTF-8 without mbstring.
	 *
	 * Not mb_chr(): WordPress polyfills it only from 7.1 and it is missing without mbstring.
	 * Invalid codepoints (out of range, surrogates) give U+FFFD, as mb_chr() does.
	 *
	 * @param int $codepoint Unicode codepoint.
	 * @return string UTF-8 encoded character.
	 */
	public static function codepoint_to_utf8( int $codepoint ): string {
		if ( $codepoint < 0 || $codepoint > 0x10FFFF || ( $codepoint >= 0xD800 && $codepoint <= 0xDFFF ) ) {
			return "\xEF\xBF\xBD"; // U+FFFD REPLACEMENT CHARACTER.
		}

		if ( $codepoint < 0x80 ) {
			return chr( $codepoint );
		}

		if ( $codepoint < 0x800 ) {
			return chr( 0xC0 | ( $codepoint >> 6 ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint < 0x10000 ) {
			return chr( 0xE0 | ( $codepoint >> 12 ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		return chr( 0xF0 | ( $codepoint >> 18 ) )
			. chr( 0x80 | ( ( $codepoint >> 12 ) & 0x3F ) )
			. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
			. chr( 0x80 | ( $codepoint & 0x3F ) );
	}

	/**
	 * Build line offset index for O(log n) line number lookups.
	 *
	 * @param string $content File content.
	 * @return array<int, int>
	 */
	private function build_line_offsets( string $content ): array {
		$offsets = [ 0 ];
		$offset  = 0;

		while ( ( $offset = strpos( $content, "\n", $offset ) ) !== false ) {
			++$offset;
			$offsets[] = $offset;
		}

		return $offsets;
	}

	/**
	 * Convert byte offset to line number via binary search.
	 *
	 * @param array<int, int> $offsets Line offset index.
	 * @param int             $offset Byte offset.
	 * @return int 1-based line number.
	 */
	private function offset_to_line( array $offsets, int $offset ): int {
		$low  = 0;
		$high = count( $offsets ) - 1;

		while ( $low <= $high ) {
			$mid = intdiv( $low + $high, 2 );

			if ( $offsets[ $mid ] <= $offset ) {
				$low = $mid + 1;
			} else {
				$high = $mid - 1;
			}
		}

		return $low;
	}

	/**
	 * A scanned file's path to store and export: below the WordPress folder, else below the folder holding wp-content,
	 * else below the scanned folder's parent, else the file name; '/' separators, never a full server path.
	 *
	 * @param string $path File path.
	 * @param string $root Scanned folder; '' when unknown.
	 * @return string
	 */
	public static function stored_path( string $path, string $root = '' ): string {
		if ( ! FilePath::is_absolute( $path ) ) {
			return FilePath::portable( $path );
		}

		$bases = [ ABSPATH, dirname( FilePath::portable( WP_CONTENT_DIR ) ) ];

		if ( '' !== $root ) {
			$bases[] = dirname( FilePath::portable( $root ) );
		}

		foreach ( $bases as $base ) {
			$below = FilePath::relative( $path, $base );

			if ( null !== $below ) {
				return $below;
			}
		}

		return basename( FilePath::portable( $path ) );
	}

	/**
	 * PHP files below the directory up to $limit, for a dispatch estimate; excluded directories are not entered.
	 *
	 * An unreadable directory answers $limit (size unknown).
	 *
	 * @param string $directory Directory.
	 * @param int    $limit     Stop counting at this number.
	 * @return int
	 */
	public function count_php_files( string $directory, int $limit ): int {
		if ( $limit <= 0 || ! is_dir( $directory ) ) {
			return 0;
		}

		$regex = $this->get_exclusion_regex();
		$base  = strlen( rtrim( $directory, '/\\' ) );
		$count = 0;

		try {
			$tree = new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $directory, \RecursiveDirectoryIterator::SKIP_DOTS | \RecursiveDirectoryIterator::FOLLOW_SYMLINKS ),
				static fn( \SplFileInfo $file, string $path, \RecursiveDirectoryIterator $it ): bool => '' === $regex || ! $it->hasChildren() || ! preg_match( $regex, '/' . trim( FilePath::local( substr( $path, $base ) ), '/' ) . '/' )
			);

			foreach ( new \RecursiveIteratorIterator( $tree ) as $file ) {
				if ( $file instanceof \SplFileInfo && strtolower( $file->getExtension() ) === 'php' && ++$count >= $limit ) {
					break;
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			return $limit;
		}

		return $count;
	}

	/**
	 * Build a single regex from excluded paths (compiled once, reused per scan).
	 *
	 * @return string Regex pattern or empty string if no exclusions.
	 */
	private function get_exclusion_regex(): string {
		if ( $this->exclusion_regex !== null ) {
			return $this->exclusion_regex;
		}

		$this->exclusion_regex = self::exclusion_pattern( $this->exclusion_list() );

		return $this->exclusion_regex;
	}

	/**
	 * The folders the scanner skips (filter `perflocale/strings/scanner/excluded_paths`), trimmed of slashes.
	 *
	 * @return list<string>
	 */
	public function exclusion_list(): array {
		$excluded = [ 'vendor/', 'node_modules/', '.git/', 'tests/', 'test/', 'cache/', 'build/', 'dist/' ];

		$defaults = $excluded;
		/** @hook perflocale/strings/scanner/excluded_paths Filter excluded directory patterns. */
		$excluded = apply_filters( 'perflocale/strings/scanner/excluded_paths', $excluded );

		if ( ! is_array( $excluded ) ) {
			_doing_it_wrong(
				'apply_filters( "perflocale/strings/scanner/excluded_paths", ... )',
				esc_html(
					sprintf(
						/* translators: %s is the offending return type. */
						__( 'A hook on perflocale/strings/scanner/excluded_paths returned %s - must be an array of path-prefix strings. Falling back to the default exclusion list.', 'perflocale' ),
						get_debug_type( $excluded )
					)
				),
				'1.0.0'
			);
			$excluded = $defaults;
		}

		$parts = array_map( static fn( $path ): string => trim( is_scalar( $path ) ? (string) $path : '', '/' ), $excluded );

		return array_values( array_filter( $parts, static fn( string $part ): bool => $part !== '' ) );
	}

	/**
	 * One alternation over the skipped folders, each anchored to slashes on both sides: 'cache' must not match
	 * /litespeed-cache/. Matched against '/' plus the path below the scan root.
	 *
	 * @param array<int, string> $parts exclusion_list().
	 * @return string Regex, '' for none.
	 */
	public static function exclusion_pattern( array $parts ): string {
		$parts = array_filter( array_map( static fn( string $part ): string => preg_quote( trim( $part, '/' ), '/' ), $parts ), static fn( string $part ): bool => $part !== '' );

		return [] === $parts ? '' : '/\/(?:' . implode( '|', $parts ) . ')\//';
	}
}
