<?php
/**
 * SEO text of translations in All in One SEO's own table.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

use PerfLocale\Database\Readback;
use PerfLocale\Translation\SyncMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the `_aioseo_*` meta PerfLocale wrote in the `aioseo_posts` row AIOSEO reads and saves; an empty row makes its
 * next save empty the meta. Loaded only by PerfLocaleAioseo's write hooks.
 */
final class PerfLocaleAioseoRows {

	/**
	 * Text column => the meta key AIOSEO mirrors it to.
	 */
	public const COLUMNS = [
		'title'               => '_aioseo_title',
		'description'         => '_aioseo_description',
		'og_title'            => '_aioseo_og_title',
		'og_description'      => '_aioseo_og_description',
		'twitter_title'       => '_aioseo_twitter_title',
		'twitter_description' => '_aioseo_twitter_description',
	];

	/**
	 * Robots settings of a post, copied once to its new translation. Never `primary_term`: it names a source term.
	 */
	private const ROBOTS = [ 'robots_default', 'robots_noindex', 'robots_noarchive', 'robots_nosnippet', 'robots_nofollow', 'robots_noimageindex', 'robots_noodp', 'robots_notranslate', 'robots_max_snippet', 'robots_max_videopreview', 'robots_max_imagepreview' ];

	/**
	 * Post meta: column => md5 of the text this class stored there, written with its own successful write only, or PERSON
	 * once a person saved another text; `row` => the id of that row, because an import or a duplicate brings the meta
	 * without it. The same words without the md5 count as typed.
	 */
	public const COPIED_META = '_perflocale_aioseo_copied';

	/**
	 * Record of a column that holds a person's text.
	 */
	private const PERSON = 'person';

	/**
	 * Record entry: how often a post whose read or write failed is still tried again.
	 */
	private const TRIES = 'tries';

	/**
	 * AIOSEO's accessor function.
	 */
	private static string $vendor = 'aioseo';

	/**
	 * `perflocale/translation/created`: store the SEO text the translation was created with, and its source's own robots
	 * settings.
	 *
	 * @param int    $post_id     New post or term.
	 * @param string $type        'post' or 'term'.
	 * @param string $slug        Target language.
	 * @param int    $source_id   Post it was created from.
	 * @param int    $copied_from Post its content came from.
	 * @return void
	 */
	public static function created( $post_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		if ( 'post' !== $type ) {
			return;
		}

		$source = self::row( (int) ( $copied_from ?: $source_id ) );

		null === $source ? self::retry( (int) $post_id ) : self::fill( (int) $post_id, array_values( self::COLUMNS ), $source['robots'] );
	}

	/**
	 * `perflocale/mt/meta_translated`.
	 *
	 * @param int               $post_id Translation.
	 * @param array<int, mixed> $keys    Meta keys written, or removed by an undo.
	 * @return void
	 */
	public static function translated( $post_id, $keys = [] ): void {
		self::fill( (int) $post_id, (array) $keys, [], true );
	}

	/**
	 * `perflocale/sync/after_seed`.
	 *
	 * @param int               $source_id Original.
	 * @param int               $post_id   Translation.
	 * @param array<int, mixed> $keys      Meta keys written.
	 * @return void
	 */
	public static function seeded( $source_id, $post_id = 0, $keys = [] ): void {
		self::fill( (int) $post_id, (array) $keys );
	}

	/**
	 * Store the text of just-written meta keys where the row holds none, or still the text this class stored.
	 *
	 * @param int                  $post_id   Translation.
	 * @param array<int, mixed>    $keys      Meta keys.
	 * @param array<string, mixed> $robots    Robots columns of a new row.
	 * @param bool                 $removed   An undo may have removed the text: the text this class stored goes too.
	 * @return void
	 */
	private static function fill( int $post_id, array $keys, array $robots = [], bool $removed = false ): void {
		$columns = array_intersect( self::COLUMNS, array_filter( $keys, 'is_string' ) );

		if ( [] === $columns ) {
			return;
		}

		$meta = self::meta( $post_id );

		if ( null === $meta ) {
			self::retry( $post_id );

			return;
		}

		$text = array_filter( array_intersect_key( self::not_cleared( $meta ), $columns ), static fn( string $value ): bool => $removed || '' !== $value );

		if ( ! self::store( $post_id, $text, $meta['copied'], $robots ) ) {
			self::retry( $post_id );
		}
	}

	/**
	 * After a failed read or write: only this post is tried again, by the job now and once more by the daily jobs GC. The
	 * whole pass would bring back texts emptied since.
	 *
	 * @param int $post_id Translation.
	 * @return void
	 */
	private static function retry( int $post_id ): void {
		self::note_tries( $post_id, 2 );
		self::queue_retry();
	}

	/**
	 * `perflocale_jobs_gc`: queue the job while a post is to be tried again.
	 *
	 * @return void
	 */
	public static function retry_waiting(): void {
		if ( [] !== ( self::waiting( 0, 1 ) ?? [] ) ) {
			self::queue_retry();
		}
	}

	/**
	 * Queue the job for the waiting posts; one still in flight takes them along.
	 *
	 * @return void
	 */
	private static function queue_retry(): void {
		\PerfLocale\Background\Dispatcher::enqueue( \PerfLocaleAioseo::backfill_job(), [ 'again' => true, 'system' => true ] );
	}

	/**
	 * Note in the post's record how often it is still tried again; an unread record is left alone.
	 *
	 * @param int      $post_id Translation.
	 * @param int|null $tries   Tries left, 0 for none; null: one less than noted.
	 * @return void
	 */
	private static function note_tries( int $post_id, ?int $tries ): void {
		$meta = self::meta( $post_id );

		if ( null === $meta ) {
			return;
		}

		$stored  = is_array( $meta['copied'] ) ? $meta['copied'] : [];
		$tries ??= ( is_int( $stored[ self::TRIES ] ?? null ) ? $stored[ self::TRIES ] : 1 ) - 1;
		$next    = array_diff_key( $stored, [ self::TRIES => 0 ] ) + ( $tries > 0 ? [ self::TRIES => $tries ] : [] );

		if ( $next !== $stored ) {
			[] === $next ? delete_post_meta( $post_id, self::COPIED_META ) : update_post_meta( $post_id, self::COPIED_META, $next );
		}
	}

	/**
	 * `perflocale/sync/after_mirror`: a translation's row follows. Never the original's row, so a save of a translation
	 * cannot change the original's live text.
	 *
	 * @param int               $source_id Saved post.
	 * @param int               $post_id   Post the keys were written to.
	 * @param array<int, mixed> $keys      Meta keys written or cleared.
	 * @return void
	 */
	public static function mirrored( $source_id, $post_id = 0, $keys = [] ): void {
		$post_id = (int) $post_id;
		$columns = array_intersect( self::COLUMNS, array_filter( (array) $keys, 'is_string' ) );

		if ( [] === $columns || ! self::is_translation( $post_id ) ) {
			return;
		}

		$meta = self::meta( $post_id );
		$row  = null === $meta ? null : self::row( $post_id );

		$from = null === $row ? null : self::row( (int) $source_id );

		if ( null === $meta || null === $row ) {
			self::retry( $post_id );

			return;
		}

		// The posts list and importers write AIOSEO's row only: a source without the meta is no clear while its row holds
		// text or was not read.
		$text = array_filter( array_intersect_key( $meta['text'], $columns ), static fn( string $value, string $column ): bool => '' !== $value || ( null !== $from && '' === $from['text'][ $column ] ), ARRAY_FILTER_USE_BOTH );

		if ( 0 === $row['id'] ) {
			if ( ! self::store( $post_id, array_filter( $text, static fn( string $value ): bool => '' !== $value ), $meta['copied'] ) ) {
				self::retry( $post_id );
			}

			return;
		}

		$own     = self::copied( $meta['copied'], $row['id'] );
		$written = [];
		$failed  = false;

		foreach ( $text as $column => $value ) {
			$done = $row['text'][ $column ] !== $value ? self::replace( $row['id'], $column, $row['text'][ $column ], $value ) : false;

			// Only over a text stored here: the next try writes nothing else into an existing row.
			$failed = $failed || ( null === $done && md5( $row['text'][ $column ] ) === ( $own[ $column ] ?? '' ) );

			if ( true === $done ) {
				$written[ $column ] = $value;
			}
		}

		self::settle( $post_id, $row['id'], $written, $meta['copied'] );

		if ( $failed ) {
			self::retry( $post_id );
		}
	}

	/**
	 * `perflocale/translation/excluded_meta_keys`: keep version 3's `_aioseop_*` meta with the source. AIOSEO migrates it
	 * on the first view of a post without a row, canonical URL included.
	 *
	 * @param array<int, string> $keys      Keys not copied.
	 * @param int                $source_id Source post.
	 * @return array<int, string>
	 */
	public static function exclude_v3_meta( $keys, $source_id = 0 ): array {
		$v3 = array_filter( array_keys( (array) get_post_meta( (int) $source_id ) ), static fn( $key ): bool => str_starts_with( (string) $key, '_aioseop_' ) );

		return array_merge( (array) $keys, array_map( 'strval', array_values( $v3 ) ) );
	}

	/**
	 * The next linked translations whose meta holds SEO text, for the one-time fill; never the default-language member,
	 * whose meta is AIOSEO's own. The link order says nothing: a Polylang import links the last saved post first.
	 *
	 * @param int $after Last post ID done.
	 * @param int $limit Posts per page.
	 * @return list<int>|null Post IDs; null when unread.
	 */
	public static function candidates( int $after, int $limit ): ?array {
		$db      = self::db();
		$default = \PerfLocale\Plugin::get_instance()->lang_repo()->get_default()->id ?? 0;
		$default = is_numeric( $default ) ? (int) $default : 0;

		if ( $default <= 0 ) {
			return null;
		}

		$links = \PerfLocale\Database\Schema::table( 'translation_links' );
		$keys  = array_values( self::COLUMNS );
		$sql   = "SELECT DISTINCT l.object_id AS post_id
			FROM %i l INNER JOIN %i o ON o.group_id = l.group_id AND o.type = 'post' AND o.object_id <> l.object_id
			WHERE l.type = 'post' AND l.language_id <> %d AND l.object_id > %d
			AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = l.object_id AND m.meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . " ) AND m.meta_value <> '' )
			ORDER BY l.object_id ASC LIMIT %d";

		return self::ids( Readback::select( $db, $db->prepare( $sql, $links, $links, $default, $after, $db->postmeta, ...[ ...$keys, $limit ] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One %s per key.
	}

	/**
	 * The next posts noted for another try.
	 *
	 * @param int $after Last post ID done.
	 * @param int $limit Posts per page.
	 * @return list<int>|null Post IDs; null when unread.
	 */
	public static function waiting( int $after, int $limit ): ?array {
		$db = self::db();

		return self::ids( Readback::select( $db, $db->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND post_id > %d AND INSTR( meta_value, %s ) > 0 ORDER BY post_id ASC LIMIT %d', $db->postmeta, self::COPIED_META, $after, '"' . self::TRIES . '"', $limit ) ) );
	}

	/**
	 * The `post_id` column of rows read.
	 *
	 * @param list<array<string, mixed>>|null $rows Rows; null when unread.
	 * @return list<int>|null
	 */
	private static function ids( ?array $rows ): ?array {
		if ( null === $rows ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			if ( is_numeric( $row['post_id'] ?? null ) ) {
				$out[] = (int) $row['post_id'];
			}
		}

		return $out;
	}

	/**
	 * Give a translation without a row, or whose all-empty row only AIOSEO's image scan wrote, its meta's texts. Any other
	 * all-empty row stays: a person may have cleared its text in the posts list, which leaves the meta. Another try also
	 * replaces the texts stored here that the meta has moved past.
	 *
	 * @param int  $post_id Translation.
	 * @param bool $again   Another try of a post that failed.
	 * @return bool|null Whether it was filled; null when a read or the write failed (noted for another try).
	 */
	public static function backfill( int $post_id, bool $again = false ): ?bool {
		$meta   = self::meta( $post_id );
		$row    = null === $meta ? null : self::row( $post_id );
		$filled = null;

		if ( null !== $meta && null !== $row ) {
			$text  = array_filter( self::not_cleared( $meta ), static fn( string $value ): bool => '' !== $value );
			$times = 0 !== $row['id'] && [] !== $text && '' === implode( '', $row['text'] ) ? self::scan_times( $row['id'] ) : [];

			// Unread times are no answer: another try, as after a failed write.
			if ( null !== $times ) {
				if ( 0 !== $row['id'] && [] === $times ) {
					$own  = $again ? self::copied( $meta['copied'], $row['id'] ) : [];
					$text = array_filter( $text, static fn( string $value, string $column ): bool => $row['text'][ $column ] !== $value && md5( $row['text'][ $column ] ) === ( $own[ $column ] ?? '' ), ARRAY_FILTER_USE_BOTH );
				}

				$filled = [] !== $text && [] === $times ? ( self::store( $post_id, $text, $meta['copied'] ) ? true : null ) : false;
				$filled = [] !== $times ? self::fill_scanned( $post_id, $row['id'], $text, $times, $meta['copied'] ) : $filled;
			}
		}

		if ( null === $filled ) {
			self::note_tries( $post_id, $again ? null : 1 );
		} elseif ( $again ) {
			self::note_tries( $post_id, 0 );
		}

		return $filled;
	}

	/**
	 * The times of a row that AIOSEO's image scan made and nobody saved since: every save by AIOSEO moves `updated`, and only
	 * the scan sets `image_scan_date`, just before `created`.
	 *
	 * @param int $row_id Row id.
	 * @return array<string, string>|null Column => time; empty for any other row or a table without these columns; null when unread.
	 */
	private static function scan_times( int $row_id ): ?array {
		$db    = self::db();
		$quiet = $db->suppress_errors( true );
		// Every column: naming one an older table lacks would fail as a lost connection does.
		$rows = Readback::select( $db, $db->prepare( 'SELECT * FROM %i WHERE id = %d', $db->prefix . 'aioseo_posts', $row_id ) );
		$db->suppress_errors( $quiet );

		if ( null === $rows ) {
			return null;
		}

		$times = array_filter( array_intersect_key( $rows[0] ?? [], [ 'created' => 0, 'updated' => 0, 'image_scan_date' => 0 ] ), 'is_string' );
		$made  = (int) strtotime( $times['created'] ?? '' );
		$known = 3 === count( $times ) && $made > 0 && $times['created'] === $times['updated'];

		return $known && in_array( $made - (int) strtotime( $times['image_scan_date'] ), [ 0, 1 ], true ) ? $times : [];
	}

	/**
	 * Write all texts at once into a row that is still all empty and as the scan left it. Safe to run twice.
	 *
	 * @param int                   $post_id Translation.
	 * @param int                   $row_id  Row id.
	 * @param array<string, string> $text    Column => text.
	 * @param array<string, string> $times   Column => time, from scan_times().
	 * @param mixed                 $stored  Saved record (COPIED_META).
	 * @return bool|null Whether this call filled it; null on a database error.
	 */
	private static function fill_scanned( int $post_id, int $row_id, array $text, array $times, mixed $stored ): ?bool {
		$db   = self::db();
		$sql  = 'UPDATE %i SET ' . implode( ', ', array_fill( 0, count( $text ), '%i = %s' ) ) . ' WHERE id = %d AND created = %s AND updated = %s AND image_scan_date = %s AND COALESCE( ' . implode( ", '' ) = '' AND COALESCE( ", array_keys( self::COLUMNS ) ) . ", '' ) = ''";
		$args = [ $db->prefix . 'aioseo_posts', ...array_merge( ...array_map( null, array_keys( $text ), array_values( $text ) ) ), $row_id, $times['created'], $times['updated'], $times['image_scan_date'] ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- AIOSEO's table; every part is a literal.
		$done = $db->query( (string) $db->prepare( $sql, $args ) );

		if ( 1 === $done ) {
			self::settle( $post_id, $row_id, $text, $stored );
		}

		return false === $done ? null : 1 === $done;
	}

	/**
	 * A post's texts without the ones a person cleared.
	 *
	 * @param array{text: array<string, string>, cleared: array<string, true>, copied: mixed} $meta Read by meta().
	 * @return array<string, string> Column => text.
	 */
	private static function not_cleared( array $meta ): array {
		return array_filter( $meta['text'], static fn( string $column ): bool => ! isset( $meta['cleared'][ self::COLUMNS[ $column ] ] ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * `aioseo_insert_post`: a person saved AIOSEO's fields, in the editor or the posts list. A stored text they changed is
	 * theirs from then on. A recorded column that is empty now held text before: they emptied it, so the meta is emptied
	 * and marked as cleared (the list sends empty fields too, and leaves the meta). No record of
	 * this row: nothing is proven.
	 *
	 * @param int $post_id Saved post.
	 * @return void
	 */
	public static function person_saved( int $post_id ): void {
		$stored = get_post_meta( $post_id, self::COPIED_META, true );
		$row    = is_array( $stored ) ? self::row( $post_id ) : null;

		if ( null === $row ) {
			return;
		}

		$copied = self::copied( $stored, $row['id'] );
		$next   = [];

		foreach ( $copied as $column => $sum ) {
			$text = $row['text'][ $column ];

			if ( '' !== $text ) {
				$next[ $column ] = md5( $text ) === $sum ? $sum : self::PERSON;
				continue;
			}

			if ( 'title' === $column ) {
				update_post_meta( $post_id, '_aioseo_title', '' );
			} elseif ( 'description' === $column ) {
				update_post_meta( $post_id, '_aioseo_description', '' );
			}

			\PerfLocale\Translation\ContentSync::mark_cleared( $post_id, self::COLUMNS[ $column ] );
		}

		if ( $next !== $copied ) {
			self::remember( $post_id, $next, $row['id'] );
		}
	}

	/**
	 * Insert the row, or write the columns of an existing one that are empty or still hold the text stored here.
	 *
	 * @param int                   $post_id Translation.
	 * @param array<string, string> $text    Column => text; '' removes the text stored here.
	 * @param mixed                 $stored  Saved record (COPIED_META).
	 * @param array<string, mixed>  $robots  Robots columns of a new row.
	 * @return bool False when a read or a write failed.
	 */
	private static function store( int $post_id, array $text, mixed $stored, array $robots = [] ): bool {
		if ( [] === $text && [] === $robots ) {
			return true;
		}

		$row = self::row( $post_id );

		if ( null === $row ) {
			return false;
		}

		$ok      = true;
		$written = [];

		if ( 0 === $row['id'] ) {
			$values = array_filter( $text, static fn( string $value ): bool => '' !== $value ) + $robots;

			if ( [] === $values ) {
				return true;
			}

			$inserted = self::insert( $post_id, $values );
			$row      = self::row( $post_id );

			if ( null === $row || 0 === $row['id'] ) {
				return false;
			}

			// Another request's row came first: only its empty columns are filled below.
			$written = $inserted === $row['id'] ? array_filter( $text, static fn( string $value, string $column ): bool => $row['text'][ $column ] === $value, ARRAY_FILTER_USE_BOTH ) : [];
		}

		$copied = self::copied( $stored, $row['id'] );

		foreach ( $text as $column => $value ) {
			$now = $row['text'][ $column ];

			if ( $now !== $value && ( '' === $now || md5( $now ) === ( $copied[ $column ] ?? '' ) ) ) {
				$done = self::replace( $row['id'], $column, $now, $value );
				$ok   = $ok && null !== $done;

				if ( true === $done ) {
					$written[ $column ] = $value;
				}
			}
		}

		self::settle( $post_id, $row['id'], $written, $stored );

		return $ok;
	}

	/**
	 * After writes: note the texts stored, and drop AIOSEO's request caches of the row.
	 *
	 * @param int                   $post_id Post ID.
	 * @param int                   $row_id  Row id.
	 * @param array<string, string> $written Column => text written.
	 * @param mixed                 $stored  Saved record (COPIED_META).
	 * @return void
	 */
	private static function settle( int $post_id, int $row_id, array $written, mixed $stored ): void {
		if ( [] === $written ) {
			return;
		}

		$copied = self::copied( $stored, $row_id );
		$next   = array_diff_key( $copied, $written );

		foreach ( $written as $column => $value ) {
			if ( '' !== $value ) {
				$next[ $column ] = md5( $value );
			}
		}

		if ( $next !== $copied ) {
			self::remember( $post_id, $next, $row_id );
		}

		$db = self::vendor_db();

		if ( null !== $db && method_exists( $db, 'bustCache' ) ) {
			$db->bustCache( 'aioseo_posts' );
		}

		$meta      = self::vendor()->meta ?? null;
		$meta_data = is_object( $meta ) ? ( $meta->metaData ?? null ) : null;

		if ( is_object( $meta_data ) && method_exists( $meta_data, 'bustPostCache' ) ) {
			$meta_data->bustPostCache( $post_id );
		}
	}

	/**
	 * Insert a post's row through AIOSEO's model, which knows its own defaults.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $values  Column => value.
	 * @return int Row id, 0 when nothing was inserted.
	 */
	private static function insert( int $post_id, array $values ): int {
		$model = 'AIOSEO\\Plugin\\Common\\Models\\Post';
		$db    = self::vendor_db();

		// AIOSEO keeps the table prefix it started with: after switch_to_blog() it would write to the other site's table.
		if ( null === $db || ! is_callable( [ $model, 'getPost' ] ) || ( $db->prefix ?? null ) !== self::db()->prefix ) {
			return 0;
		}

		try {
			$post = $model::getPost( $post_id );

			if ( ! is_object( $post ) || ! method_exists( $post, 'save' ) || ! method_exists( $post, 'exists' ) || $post->exists() ) {
				return 0;
			}

			foreach ( [ 'post_id' => $post_id ] + $values as $column => $value ) {
				$post->$column = $value;
			}

			// AIOSEO 5.0.7 updates a row that appeared meanwhile with what differs from this baseline: nothing.
			if ( method_exists( $post, 'setInsertBaseline' ) ) {
				$post->setInsertBaseline();
			}

			$post->save();

			return is_numeric( $post->id ?? null ) ? (int) $post->id : 0;
		} catch ( \Throwable $e ) {
			// The translation itself is saved; without a row AIOSEO still shows the meta.
			unset( $e );

			return 0;
		}
	}

	/**
	 * Replace one column's text while it still holds $now: a save that came between wins. Safe to run twice.
	 *
	 * @param int    $row_id Row id.
	 * @param string $column Text column.
	 * @param string $now    Text read from it ('' for empty or NULL).
	 * @param string $value  New text; '' stores NULL.
	 * @return bool|null Whether this call changed the row; null on a database error.
	 */
	private static function replace( int $row_id, string $column, string $now, string $value ): ?bool {
		$db   = self::db();
		$sql  = 'UPDATE %i SET %i = ' . ( '' === $value ? 'NULL' : '%s' ) . ' WHERE id = %d AND ' . ( '' === $now ? "( %i IS NULL OR %i = '' )" : 'CAST( %i AS BINARY ) = CAST( %s AS BINARY )' );
		$args = array_merge( [ $db->prefix . 'aioseo_posts', $column ], '' === $value ? [] : [ $value ], [ $row_id, $column, '' === $now ? $column : $now ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- AIOSEO's table; every part is a literal.
		$done = $db->query( (string) $db->prepare( $sql, $args ) );

		return false === $done ? null : 1 === $done;
	}

	/**
	 * A post's AIOSEO row (the lowest id, the one AIOSEO reads), past every cache.
	 *
	 * @param int $post_id Post ID.
	 * @return array{id: int, text: array<string, string>, robots: array<string, mixed>}|null Id 0 and empty texts for no
	 *         row, robots empty for the site's defaults; null when it could not be read, a missing table included.
	 * @phpstan-impure
	 */
	private static function row( int $post_id ): ?array {
		$db    = self::db();
		$quiet = $db->suppress_errors( true );
		$rows  = Readback::select( $db, $db->prepare( 'SELECT id, ' . implode( ', ', [ ...array_keys( self::COLUMNS ), ...self::ROBOTS ] ) . ' FROM %i WHERE post_id = %d ORDER BY id ASC LIMIT 1', $db->prefix . 'aioseo_posts', $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Literal column names.
		$db->suppress_errors( $quiet );

		if ( null === $rows ) {
			return null;
		}

		$text = [];

		foreach ( array_keys( self::COLUMNS ) as $column ) {
			$value           = $rows[0][ $column ] ?? '';
			$text[ $column ] = is_scalar( $value ) ? (string) $value : '';
		}

		return [
			'id'     => is_numeric( $rows[0]['id'] ?? null ) ? (int) $rows[0]['id'] : 0,
			'text'   => $text,
			'robots' => [] === $rows || ! empty( $rows[0]['robots_default'] ) ? [] : array_intersect_key( $rows[0], array_flip( self::ROBOTS ) ),
		];
	}

	/**
	 * A post's SEO texts, cleared keys and saved record from the meta table, past the cache.
	 *
	 * @param int $post_id Post ID.
	 * @return array{text: array<string, string>, cleared: array<string, true>, copied: mixed}|null Null when unread; a
	 *         serialized value is no text and is left out.
	 */
	private static function meta( int $post_id ): ?array {
		$db   = self::db();
		$keys = [ ...array_values( self::COLUMNS ), SyncMeta::SEED_CLEARED_META, self::COPIED_META ];
		$rows = Readback::select( $db, $db->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ( ' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' ) ORDER BY meta_id ASC', $db->postmeta, $post_id, ...$keys ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One %s per key.

		if ( null === $rows ) {
			return null;
		}

		$first   = [];
		$cleared = [];

		foreach ( $rows as $row ) {
			$key   = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';
			$value = is_string( $row['meta_value'] ?? null ) ? $row['meta_value'] : '';

			if ( SyncMeta::SEED_CLEARED_META === $key ) {
				$cleared[ $value ] = true;
			} else {
				$first[ $key ] ??= $value;
			}
		}

		return [
			// As AIOSEO's own save stores a text: the meta may hold bytes it never checked, and it trusts its row.
			'text'    => array_map( 'sanitize_text_field', array_filter( array_map( static fn( string $key ): string => $first[ $key ] ?? '', self::COLUMNS ), static fn( string $value ): bool => ! is_serialized( $value ) ) ),
			'cleared' => $cleared,
			'copied'  => maybe_unserialize( $first[ self::COPIED_META ] ?? '' ),
		];
	}

	/**
	 * The saved record of a row; empty when it was made for another row.
	 *
	 * @param mixed $stored Saved record (COPIED_META).
	 * @param int   $row_id Row id.
	 * @return array<string, string> Column => md5 of the text stored here.
	 */
	private static function copied( mixed $stored, int $row_id ): array {
		return is_array( $stored ) && ( $stored['row'] ?? null ) === $row_id ? array_filter( array_intersect_key( $stored, self::COLUMNS ), 'is_string' ) : [];
	}

	/**
	 * Save the record.
	 *
	 * @param int                   $post_id Post ID.
	 * @param array<string, string> $copied  Column => md5.
	 * @param int                   $row_id  Row id.
	 * @return void
	 */
	private static function remember( int $post_id, array $copied, int $row_id ): void {
		[] === $copied ? delete_post_meta( $post_id, self::COPIED_META ) : update_post_meta( $post_id, self::COPIED_META, $copied + [ 'row' => $row_id ] );
	}

	/**
	 * AIOSEO's database object, or null.
	 *
	 * @return object|null
	 */
	private static function vendor_db(): ?object {
		$core = self::vendor()->core ?? null;
		$db   = is_object( $core ) ? ( $core->db ?? null ) : null;

		return is_object( $db ) ? $db : null;
	}

	/**
	 * AIOSEO's main object, or null.
	 *
	 * @return object|null
	 */
	private static function vendor(): ?object {
		$vendor = is_callable( self::$vendor ) ? call_user_func( self::$vendor ) : null;

		return is_object( $vendor ) ? $vendor : null;
	}

	/**
	 * WordPress's database object.
	 *
	 * @return \wpdb
	 */
	private static function db(): \wpdb {
		/** @var \wpdb $wpdb */
		global $wpdb;

		return $wpdb;
	}

	/**
	 * Whether a post is a linked translation, not the default-language member; false when that is not known.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_translation( int $post_id ): bool {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = $plugin->lang_repo()->get_default()->slug ?? '';

		foreach ( is_string( $default ) && '' !== $default ? $plugin->group_repo()->get_translations( $post_id, \PerfLocale\Enum\ObjectType::Post ) : [] as $link ) {
			if ( is_object( $link ) && is_numeric( $link->object_id ?? null ) && (int) $link->object_id === $post_id ) {
				return is_string( $link->language_slug ?? null ) && $link->language_slug !== $default;
			}
		}

		return false;
	}
}
