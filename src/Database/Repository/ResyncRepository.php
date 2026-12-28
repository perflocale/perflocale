<?php
/**
 * Content ReSync tables: bases and per-translation states.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

use PerfLocale\Database\CasOwner;
use PerfLocale\Database\CasResult;
use PerfLocale\Database\CasSeen;
use PerfLocale\Database\CasTable;
use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\Readback;
use PerfLocale\Database\RowCas;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes `{prefix}perflocale_resync_base` and `{prefix}perflocale_resync_state`.
 *
 * Tables are resolved per call (switch_to_blog()); datetimes are UTC; snapshot columns are bytes.
 *
 * @phpstan-type BaseRow array{id: int, source_id: int, source_hash: string, fields_hash: string, origin: string, revision_id: int, title: string, content: string, excerpt: string, fields: string, created_at: string, last_used_at: string}
 * @phpstan-type StateRow array{id: int, translation_id: int, source_id: int, language_id: int, base_id: int, prev_base_id: int, source_hash: string, fields_hash: string, translation_hash: string, translation_fields_hash: string, how: string, base_quality: string, complete: int, fields_owned: string, fields_unknown: string, block_map: string|null, intent: string, intent_at: string, synced_at: string}
 */
final class ResyncRepository {

	/** How an intent naming the stored post hash starts before its post write (the key leads, no hash yet). */
	public const INTENT_OPEN = '{"post_written":null';

	/** How such an intent starts before core's UPDATE of its post (the writing key follows, no hash yet). */
	public const INTENT_OPEN_WRITING = '{"post_written":null,"post_writing":null';

	/** An intent's top-level id is its last key: it ends with ID_HEAD, the id, ID_END (SyncRecorder::encode_intent()). */
	public const ID_HEAD = '"id":"';

	/** See ID_HEAD. */
	public const ID_END = '"}';

	/** Seconds touch_bases() leaves a newer last_used_at as it is; base retention adds them to its cutoff. */
	public const TOUCH_EVERY = 86400;

	/** Ids per orphan-check window: one statement reads at most this many primary-key entries. */
	public const WINDOW = 2000;

	/** A begin_writes() answer: a transaction was open already and the writes nest in it. */
	public const WRITES_JOINED = 'joined';

	/** A begin_writes() answer: this call opened the transaction; end_writes() or abort_writes() closes it. */
	public const WRITES_STARTED = 'started';

	/** A begin_writes() answer: START TRANSACTION failed; nothing may be written. */
	public const WRITES_FAILED = 'failed';

	/** The `object_type` of every row this repository reads or writes: its ids are post ids. */
	public const OBJECT_TYPE = 'post';

	/** Pending post rows per page read of bases_named_by_pending(). */
	private const PENDING_PAGE = 50;

	/**
	 * Payload bytes one page read of bases_named_by_pending() may carry; a payload longer than
	 * PENDING_PAGE_BYTES / PENDING_PAGE is read alone.
	 */
	private const PENDING_PAGE_BYTES = 8388608;

	/**
	 * State columns a caller may write, with their placeholder.
	 *
	 * @var array<string, string>
	 */
	private const STATE_COLUMNS = [
		'translation_id'          => '%d',
		'source_id'               => '%d',
		'language_id'             => '%d',
		'base_id'                 => '%d',
		'prev_base_id'            => '%d',
		'source_hash'             => '%s',
		'fields_hash'             => '%s',
		'translation_hash'        => '%s',
		'translation_fields_hash' => '%s',
		'how'                     => '%s',
		'base_quality'            => '%s',
		'complete'                => '%d',
		'fields_owned'            => '%s',
		'fields_unknown'          => '%s',
		'block_map'               => '%s',
		'intent'                  => '%s',
		'intent_at'               => '%s',
		'synced_at'               => '%s',
	];

	/**
	 * The columns of the narrow state read: no JSON columns.
	 *
	 * @var string[]
	 */
	private const STATE_NARROW = [
		'id',
		'translation_id',
		'source_id',
		'language_id',
		'base_id',
		'prev_base_id',
		'source_hash',
		'fields_hash',
		'translation_hash',
		'translation_fields_hash',
		'how',
		'base_quality',
		'complete',
		'intent_at',
		'synced_at',
	];

	/**
	 * WordPress's database object.
	 *
	 * @var \wpdb
	 */
	private readonly \wpdb $wpdb;

	/**
	 * The connection marker of the open begin_writes() transaction (MySQL/MariaDB), shared by every instance.
	 *
	 * @var ConnectionGuard|null
	 */
	private static ?ConnectionGuard $tx_guard = null;

	/**
	 * Whether a begin_writes() transaction this request started is open.
	 *
	 * @var bool
	 */
	private static bool $writing = false;

	/**
	 * Constructor.
	 *
	 * @throws \RuntimeException When WordPress's database object is missing.
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			throw new \RuntimeException( 'The WordPress database object is not available.' );
		}

		$this->wpdb = $wpdb;
	}

	/**
	 * The base table of the current blog.
	 *
	 * @return string
	 */
	public static function base_table(): string {
		return Schema::table( 'resync_base' );
	}

	/**
	 * The state table of the current blog.
	 *
	 * @return string
	 */
	public static function state_table(): string {
		return Schema::table( 'resync_state' );
	}

	/**
	 * Now, in UTC, as the tables store it.
	 *
	 * @return string
	 */
	public static function now(): string {
		return current_time( 'mysql', true );
	}

	/**
	 * Whether the database takes `FOR UPDATE` / `LOCK IN SHARE MODE`: SQLite (DB_ENGINE `sqlite`) does not,
	 * and needs none since it runs one writer at a time.
	 *
	 * @return bool
	 */
	private static function locking_reads(): bool {
		return ! ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE );
	}

	/**
	 * Run a prepared statement (false when prepare() refused it).
	 *
	 * @param string|null $sql Prepared SQL.
	 * @return int|bool Rows affected, true for statements without a row count, false on failure.
	 */
	private function run( ?string $sql ): int|bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every caller passes the result of $this->wpdb->prepare().
		return null === $sql ? false : $this->wpdb->query( $sql );
	}

	/**
	 * Open a transaction for the writes that follow, unless one is open already (they then nest in it). Its
	 * connection is marked first (ConnectionGuard): a write wpdb resends on a new connection then matches nothing.
	 *
	 * @return string WRITES_JOINED, WRITES_STARTED (end_writes() closes it) or WRITES_FAILED.
	 */
	public function begin_writes(): string {
		if ( TranslationGroupWrites::in_transaction() ) {
			return self::WRITES_JOINED;
		}

		$guard = ConnectionGuard::applies() ? new ConnectionGuard( 'resync_tx' ) : null;

		// A database that refuses the marker (a db.php drop-in without user variables) runs the writes unmarked.
		self::$tx_guard = null !== $guard && $guard->begin() ? $guard : null;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		if ( false === $this->wpdb->query( 'START TRANSACTION' ) ) {
			self::$tx_guard?->end();
			self::$tx_guard = null;

			return self::WRITES_FAILED;
		}

		self::$writing = true;

		return self::WRITES_STARTED;
	}

	/**
	 * Whether a plugin transaction is open (begin_writes(), a joined one or a unit): its reads may be a snapshot.
	 *
	 * @return bool
	 */
	public static function in_writes(): bool {
		return self::$writing
			|| ( class_exists( TranslationGroupWrites::class, false ) && TranslationGroupWrites::in_transaction() )
			|| ( class_exists( ConnectionGuard::class, false ) && ConnectionGuard::in_transaction() );
	}

	/**
	 * Commit the transaction begin_writes() opened, only while it ran on one connection; otherwise, or when the
	 * commit fails, roll back so the connection never stays in it.
	 *
	 * @return bool Whether it committed.
	 */
	public function end_writes(): bool {
		$guard          = self::$tx_guard;
		self::$tx_guard = null;
		self::$writing  = false;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$done = ( null === $guard || $guard->kept() ) && false !== $this->wpdb->query( 'COMMIT' );

		// After the COMMIT too: one resent on a new connection committed nothing (the server rolled the unit back).
		$done = $done && ( null === $guard || $guard->kept() );
		$guard?->end();

		if ( $done ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$this->wpdb->query( 'ROLLBACK' );

		return false;
	}

	/**
	 * Roll back the transaction begin_writes() opened.
	 *
	 * @return void
	 */
	public function abort_writes(): void {
		self::$tx_guard?->end();
		self::$tx_guard = null;
		self::$writing  = false;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$this->wpdb->query( 'ROLLBACK' );
	}

	/**
	 * The marker condition a write inside the begin_writes() transaction carries (' AND @perflocale_resync_tx = ...'), else ''.
	 *
	 * @return string
	 */
	private static function guarded(): string {
		$condition = null === self::$tx_guard ? '' : self::$tx_guard->condition();

		return '' === $condition ? '' : ' AND ' . $condition;
	}

	/**
	 * A database row as a typed base row.
	 *
	 * @param array<mixed> $row Row (ARRAY_A).
	 * @return array<string, int|string>
	 * @phpstan-return BaseRow
	 */
	private static function shape_base( array $row ): array {
		$int = static fn ( string $key ): int => Scalar::int( $row[ $key ] ?? 0 );
		$str = static fn ( string $key ): string => Scalar::str( $row[ $key ] ?? '' );

		return [
			'id'           => $int( 'id' ),
			'source_id'    => $int( 'source_id' ),
			'source_hash'  => $str( 'source_hash' ),
			'fields_hash'  => $str( 'fields_hash' ),
			'origin'       => $str( 'origin' ),
			'revision_id'  => $int( 'revision_id' ),
			'title'        => $str( 'title' ),
			'content'      => $str( 'content' ),
			'excerpt'      => $str( 'excerpt' ),
			'fields'       => $str( 'fields' ),
			'created_at'   => $str( 'created_at' ),
			'last_used_at' => $str( 'last_used_at' ),
		];
	}

	/**
	 * A database row as a typed state row (missing columns are '' / 0).
	 *
	 * @param array<mixed> $row Row (ARRAY_A).
	 * @return array<string, int|string>
	 * @phpstan-return StateRow
	 */
	private static function shape_state( array $row ): array {
		$int = static fn ( string $key ): int => Scalar::int( $row[ $key ] ?? 0 );
		$str = static fn ( string $key ): string => Scalar::str( $row[ $key ] ?? '' );

		return [
			'id'                      => $int( 'id' ),
			'translation_id'          => $int( 'translation_id' ),
			'source_id'               => $int( 'source_id' ),
			'language_id'             => $int( 'language_id' ),
			'base_id'                 => $int( 'base_id' ),
			'prev_base_id'            => $int( 'prev_base_id' ),
			'source_hash'             => $str( 'source_hash' ),
			'fields_hash'             => $str( 'fields_hash' ),
			'translation_hash'        => $str( 'translation_hash' ),
			'translation_fields_hash' => $str( 'translation_fields_hash' ),
			'how'                     => $str( 'how' ),
			'base_quality'            => $str( 'base_quality' ),
			'complete'                => $int( 'complete' ),
			'fields_owned'            => $str( 'fields_owned' ),
			'fields_unknown'          => $str( 'fields_unknown' ),
			// Missing or SQL NULL stays null: no map, never a valid empty one.
			'block_map'               => isset( $row['block_map'] ) ? $str( 'block_map' ) : null,
			'intent'                  => $str( 'intent' ),
			'intent_at'               => $str( 'intent_at' ),
			'synced_at'               => $str( 'synced_at' ),
		];
	}

	/**
	 * The id of the base row of a source state, 0 when none (the unique key).
	 *
	 * @param int    $source_id   Source post id.
	 * @param string $source_hash Content hash.
	 * @param string $fields_hash Field digest ('' when fields were not read).
	 * @param bool   $latest      A locking read on MySQL and MariaDB: the latest committed row, also inside a transaction that has read before.
	 * @param bool   $empty       Set to whether the row only names a revision ({@see self::fill_base()}).
	 * @return int
	 */
	public function find_base( int $source_id, string $source_hash, string $fields_hash, bool $latest = false, bool &$empty = false ): int {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$row = (array) $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT id, revision_id FROM %i WHERE source_id = %d AND source_hash = %s AND fields_hash = %s AND object_type = %s LIMIT 1' . ( $latest && self::locking_reads() ? ' LOCK IN SHARE MODE' : '' ),
				self::base_table(),
				$source_id,
				$source_hash,
				$fields_hash,
				self::OBJECT_TYPE
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		$empty = '' !== $fields_hash && Scalar::int( $row['revision_id'] ?? 0 ) > 0;

		return Scalar::int( $row['id'] ?? 0 );
	}

	/**
	 * Store the text of a base that only names a revision, as 1.0.8 to 1.0.8.2 wrote them; its hash was compared. May run twice.
	 *
	 * @param int      $id   Base id.
	 * @param \WP_Post $post The source or the revision, whichever holds the base's text.
	 * @return bool False when the statement failed.
	 */
	public function fill_base( int $id, \WP_Post $post ): bool {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- The marker is a checked literal.
		$sql = $this->wpdb->prepare( "UPDATE %i SET revision_id = 0, title = %s, content = %s, excerpt = %s WHERE id = %d AND origin = 'live' AND revision_id > 0", self::base_table(), $post->post_title, $post->post_content, $post->post_excerpt, $id );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $this->run( null === $sql ? null : $sql . self::guarded() );
	}

	/**
	 * The bases of these sources that only name a revision ({@see self::fill_base()}).
	 *
	 * @param array<int> $source_ids Source ids, at least one.
	 * @return array<mixed>|null Rows of id, source_id, source_hash, revision_id; null when the read failed.
	 */
	public function empty_bases( array $source_ids ): ?array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT id, source_id, source_hash, revision_id FROM %i WHERE source_id IN (' . implode( ', ', array_fill( 0, count( $source_ids ), '%d' ) ) . ") AND object_type = %s AND origin = 'live' AND revision_id > 0", array_merge( [ self::base_table() ], $source_ids, [ self::OBJECT_TYPE ] ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return is_array( $rows ) && '' === $this->wpdb->last_error ? $rows : null;
	}

	/**
	 * Insert a base row (the caller ran find_base() first, so an existing state never re-sends its content).
	 *
	 * A concurrent duplicate is left as it is (`id = id`), so no failed statement lands in a caller's
	 * transaction. The id is read back with a locking read, never insert_id: SQLite's is stale when nothing was inserted.
	 *
	 * @param array<string, mixed> $row source_id, source_hash, fields_hash, origin, revision_id, title, content, excerpt, fields.
	 * @return int The id of the new or the existing row, or 0 on failure.
	 */
	public function insert_base( array $row ): int {
		// Before the row: while the marker stands a permanent delete skips this cleanup.
		if ( ! \PerfLocale\Util\ResyncUnused::clear() ) {
			return 0;
		}

		$now         = self::now();
		$source_id   = max( 0, Scalar::int( $row['source_id'] ?? 0 ) );
		$source_hash = Scalar::str( $row['source_hash'] ?? '' );
		$fields_hash = Scalar::str( $row['fields_hash'] ?? '' );

		$guard = self::guarded();

		// In the begin_writes() transaction the row is a SELECT whose WHERE carries the marker, appended after prepare().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One of two constant statements; the marker is a checked literal.
		$sql    = $this->wpdb->prepare(
			'' === $guard
				? 'INSERT INTO %i (source_id, source_hash, fields_hash, origin, revision_id, title, content, excerpt, fields, created_at, last_used_at, object_type)
				 VALUES (%d, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE id = id'
				: 'INSERT INTO %i (source_id, source_hash, fields_hash, origin, revision_id, title, content, excerpt, fields, created_at, last_used_at, object_type)
				 SELECT %d, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s FROM DUAL WHERE 1 = 1',
			self::base_table(),
			$source_id,
			$source_hash,
			$fields_hash,
			Scalar::str( $row['origin'] ?? 'live' ),
			max( 0, Scalar::int( $row['revision_id'] ?? 0 ) ),
			Scalar::str( $row['title'] ?? '' ),
			Scalar::str( $row['content'] ?? '' ),
			Scalar::str( $row['excerpt'] ?? '' ),
			Scalar::str( $row['fields'] ?? '' ),
			$now,
			$now,
			self::OBJECT_TYPE
		);
		$result = $this->run( null === $sql || '' === $guard ? $sql : $sql . $guard . ' ON DUPLICATE KEY UPDATE id = id' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		if ( false === $result ) {
			return 0;
		}

		$id = $this->find_base( $source_id, $source_hash, $fields_hash, true );

		return '' === $this->wpdb->last_error ? $id : 0;
	}

	/**
	 * One base row by id.
	 *
	 * @param int $id Base id.
	 * @return array<string, int|string>|null
	 * @phpstan-return BaseRow|null
	 */
	public function base( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND object_type = %s', self::base_table(), $id, self::OBJECT_TYPE ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $row ) ? self::shape_base( $row ) : null;
	}

	/**
	 * The text bytes a read of a base's document holds (its own text, or its revision's when empty), in one
	 * statement without reading the text.
	 *
	 * @param int $id Base id.
	 * @return int|false|null Null when the row does not exist; false when the read failed.
	 */
	public function base_bytes( int $id ): int|false|null {
		if ( $id <= 0 ) {
			return null;
		}

		$own      = \PerfLocale\Resync\PostReads::base_bytes_sql();
		$revision = \PerfLocale\Resync\PostReads::bytes_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The byte expressions are built from fixed column names.
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT b.revision_id, $own AS own_bytes, $revision AS revision_bytes FROM %i b LEFT JOIN %i p ON p.ID = b.revision_id WHERE b.id = %d AND b.object_type = %s",
				self::base_table(),
				$this->wpdb->posts,
				$id,
				self::OBJECT_TYPE
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error ) {
			return false;
		}

		if ( ! is_array( $row ) ) {
			return null;
		}

		$own_bytes = Scalar::int( $row['own_bytes'] ?? 0 );

		return 0 === $own_bytes && Scalar::int( $row['revision_id'] ?? 0 ) > 0 ? Scalar::int( $row['revision_bytes'] ?? 0 ) : $own_bytes;
	}

	/**
	 * Set `last_used_at` of base rows to now: the listed ids and, with a translation id, its state row's bases.
	 * The state row is read by its unique key, then one primary-key UPDATE, so the base table is never scanned.
	 * A row touched less than TOUCH_EVERY ago is left as it is, so a busy base is written at most once a day.
	 *
	 * @param array<int> $ids            Base ids (0 ignored).
	 * @param int        $translation_id Translation whose current row's bases are touched too (0 for none).
	 * @return int Rows updated (0 when all were touched recently); -1 when a statement failed (a failed state read runs no UPDATE).
	 */
	public function touch_bases( array $ids, int $translation_id = 0 ): int {
		if ( $translation_id > 0 ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
			$read = $this->run( $this->wpdb->prepare( 'SELECT base_id, prev_base_id FROM %i WHERE translation_id = %d AND object_type = %s', self::state_table(), $translation_id, self::OBJECT_TYPE ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

			if ( ! is_int( $read ) ) {
				return -1;
			}

			$row = ( (array) $this->wpdb->last_result )[0] ?? null;

			if ( null !== $row ) {
				$row   = (array) $row;
				$ids[] = Scalar::int( $row['base_id'] ?? 0 );
				$ids[] = Scalar::int( $row['prev_base_id'] ?? 0 );
			}
		}

		$ids = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return 0;
		}

		$now = self::now();
		$sql = 'UPDATE %i SET last_used_at = %s WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND object_type = %s AND last_used_at < %s';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only; the marker is a checked literal.
		$prepared = $this->wpdb->prepare( $sql, array_merge( [ self::base_table(), $now ], $ids, [ self::OBJECT_TYPE, gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - self::TOUCH_EVERY ) ] ) );
		$result   = $this->run( null === $prepared ? null : $prepared . self::guarded() );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return false === $result ? -1 : (int) $result;
	}

	/**
	 * The bases (base_id, prev_base_id) of these translations' state rows, by one read on their unique key.
	 *
	 * @param array<int> $translation_ids Translation ids.
	 * @return list<int>|null Base ids (0 included), null when the read failed.
	 */
	public function state_bases( array $translation_ids ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( [ Scalar::class, 'int' ], $translation_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( 'SELECT base_id, prev_base_id FROM %i WHERE translation_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND object_type = %s', array_merge( [ self::state_table() ], $ids, [ self::OBJECT_TYPE ] ) ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		if ( '' !== $this->wpdb->last_error ) {
			return null;
		}

		$out = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$out[] = Scalar::int( $row['base_id'] ?? 0 );
			$out[] = Scalar::int( $row['prev_base_id'] ?? 0 );
		}

		return $out;
	}

	/**
	 * Keep a reused base out of the retention prune: touch it; when the touch wrote nothing (0 is never "gone"), a
	 * current read tells a recently touched base, which is no prune candidate, from one the prune deleted.
	 *
	 * @param int $id Base id.
	 * @return bool|null Whether the base exists; null when a statement failed.
	 */
	public function claim_base( int $id ): ?bool {
		$touched = $this->touch_bases( [ $id ] );

		if ( $touched < 0 ) {
			return null;
		}

		if ( $touched > 0 ) {
			return true;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND object_type = %s' . ( self::locking_reads() ? ' LOCK IN SHARE MODE' : '' ), self::base_table(), $id, self::OBJECT_TYPE )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return '' === $this->wpdb->last_error ? null !== $found : null;
	}

	/**
	 * The key list and `seen` map of a base's field snapshot.
	 *
	 * @param int $id Base id.
	 * @return array{keys: list<string>, seen: array<string, string>|null}|null Null when the row does not exist.
	 */
	public function base_keys( int $id ): ?array {
		$fields = $this->base_fields( $id );

		return null === $fields ? null : \PerfLocale\Resync\Store::base_keys( $fields );
	}

	/**
	 * A base's field snapshot as stored: the `fields` column alone, never the content.
	 *
	 * @param int $id Base id.
	 * @return string|null Null when the row does not exist or the read failed.
	 */
	public function base_fields( int $id ): ?string {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$fields = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT fields FROM %i WHERE id = %d AND object_type = %s', self::base_table(), $id, self::OBJECT_TYPE ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return is_string( $fields ) ? $fields : null;
	}

	/**
	 * The key lists and `seen` maps of several bases' field snapshots, in one read.
	 *
	 * @param array<int, int> $ids Base ids.
	 * @return array<int, array{keys: list<string>, seen: array<string, string>|null}>|null By base id (missing rows absent); null when the read failed.
	 */
	public function base_keys_of( array $ids ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is built from placeholders.
		$sql = $this->wpdb->prepare( "SELECT id, fields FROM %i WHERE id IN ($in) AND object_type = %s", array_merge( [ self::base_table() ], $ids, [ self::OBJECT_TYPE ] ) );

		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		// query() answers an int only without an error (get_results() answers [] for a failed read).
		$read = $this->wpdb->query( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( ! is_int( $read ) ) {
			return null;
		}

		$out = [];

		foreach ( (array) $this->wpdb->last_result as $row ) {
			$row = (array) $row;

			$out[ Scalar::int( $row['id'] ?? 0 ) ] = \PerfLocale\Resync\Store::base_keys( Scalar::str( $row['fields'] ?? '' ) );
		}

		return $out;
	}

	/**
	 * The state row of a translation.
	 *
	 * @param int $translation_id Translation post id.
	 * @return array<string, int|string>|null
	 * @phpstan-return StateRow|null
	 */
	public function state( int $translation_id ): ?array {
		if ( $translation_id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE translation_id = %d AND object_type = %s', self::state_table(), $translation_id, self::OBJECT_TYPE ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $row ) ? self::shape_state( $row ) : null;
	}

	/**
	 * The state row of a translation by a verified read (Readback::select()), with the server's HEX( intent ): the bytes
	 * as stored, also after a charset conversion PHP never sees.
	 *
	 * @param int $translation_id Translation post id.
	 * @return array{0: array<string, int|string>, 1: string}|false|null Null: no row; false: not read (failed, cancelled, two rows).
	 * @phpstan-return array{0: StateRow, 1: string}|false|null
	 */
	public function state_read( int $translation_id ): array|false|null {
		if ( $translation_id <= 0 ) {
			return null;
		}

		$sql  = $this->wpdb->prepare( 'SELECT *, HEX( intent ) AS intent_hex FROM %i WHERE translation_id = %d AND object_type = %s LIMIT 2', self::state_table(), $translation_id, self::OBJECT_TYPE );
		$rows = Readback::select( $this->wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows || count( $rows ) > 1 ) {
			return false;
		}

		if ( [] === $rows ) {
			return null;
		}

		$hex = $rows[0]['intent_hex'] ?? null;

		return is_string( $hex ) && self::is_hex( $hex ) ? [ self::shape_state( $rows[0] ), $hex ] : false;
	}

	/**
	 * The hash columns of a translation's state (no JSON columns).
	 *
	 * @param int $translation_id Translation post id.
	 * @return array<string, int|string>|null
	 * @phpstan-return StateRow|null
	 */
	public function state_hashes( int $translation_id ): ?array {
		if ( $translation_id <= 0 ) {
			return null;
		}

		$sql = 'SELECT ' . implode( ', ', self::STATE_NARROW ) . ' FROM %i WHERE translation_id = %d AND object_type = %s';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Column names come from the constant above.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $sql, self::state_table(), $translation_id, self::OBJECT_TYPE ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $row ) ? self::shape_state( $row ) : null;
	}

	/**
	 * The hash columns of several translations' states in one statement, by translation id.
	 * Null when the read failed: a failed read is not "no state".
	 *
	 * @param array<int, int> $translation_ids Translation post ids.
	 * @return array<int, array<string, int|string>>|null
	 * @phpstan-return array<int, StateRow>|null
	 */
	public function state_hashes_of( array $translation_ids ): ?array {
		$ids = [];

		foreach ( $translation_ids as $id ) {
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Column names come from the constant above; the IN list is built from placeholders.
		$sql = $this->wpdb->prepare( 'SELECT ' . implode( ', ', self::STATE_NARROW ) . " FROM %i WHERE translation_id IN ($in) AND object_type = %s", array_merge( [ self::state_table() ], array_values( $ids ), [ self::OBJECT_TYPE ] ) );

		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		// query() answers an int only without an error (get_results() answers [] for a failed read).
		$read = $this->wpdb->query( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( ! is_int( $read ) ) {
			return null;
		}

		$out = [];

		foreach ( (array) $this->wpdb->last_result as $row ) {
			$state = self::shape_state( (array) $row );

			$out[ $state['translation_id'] ] = $state;
		}

		return $out;
	}

	/**
	 * The translations of sources in the given languages (every language when none) in one statement, as a ReSync or
	 * bulk run pairs them. Null when the read failed.
	 *
	 * @param array<int, int> $source_ids   Source post ids.
	 * @param array<int, int> $language_ids Language ids.
	 * @return list<int>|null
	 */
	public function translations_of( array $source_ids, array $language_ids ): ?array {
		if ( [] === $source_ids ) {
			return [];
		}

		$links   = Schema::table( 'translation_links' );
		$src_in  = implode( ',', array_fill( 0, count( $source_ids ), '%d' ) );
		$lang_in = [] === $language_ids ? '' : ' AND t.language_id IN (' . implode( ',', array_fill( 0, count( $language_ids ), '%d' ) ) . ')';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN lists are built from placeholders.
		$sql = $this->wpdb->prepare(
			"SELECT DISTINCT t.object_id FROM %i s INNER JOIN %i t ON t.group_id = s.group_id AND t.type = 'post'
			 WHERE s.type = 'post' AND s.object_id IN ($src_in) AND t.object_id <> s.object_id$lang_in",
			array_merge( [ $links, $links ], array_values( $source_ids ), array_values( $language_ids ) )
		);

		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		$read = $this->wpdb->query( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( ! is_int( $read ) ) {
			return null;
		}

		return array_values( array_map( static fn ( $row ): int => Scalar::int( ( (array) $row )['object_id'] ?? 0 ), (array) $this->wpdb->last_result ) );
	}

	/**
	 * Upsert a translation's state on the `translation` key (columns not given keep their value); with
	 * `$only_without_intent` a row holding an intent is left, and a `fields_unknown` the column would cut is refused. The
	 * id is read back by the key (`FOR UPDATE`): SQLite's insert_id is stale.
	 *
	 * @param int          $translation_id      Translation post id.
	 * @param array<mixed> $values              Columns to write (see STATE_COLUMNS).
	 * @param bool         $only_without_intent Write an existing row only while it holds no intent.
	 * @return int The row id, 0 on failure, when the row is gone or (with $only_without_intent) when it holds another intent.
	 */
	public function upsert_state( int $translation_id, array $values, bool $only_without_intent = false ): int {
		if ( $translation_id <= 0 ) {
			return 0;
		}

		$intent = Scalar::str( $values['intent'] ?? '' );

		if ( $only_without_intent && '' === $intent ) {
			return 0;
		}

		// Before the row: while the marker stands a permanent delete skips this cleanup.
		if ( ! \PerfLocale\Util\ResyncUnused::clear() ) {
			return 0;
		}

		$values['translation_id'] = $translation_id;

		$insert_columns = [];
		$insert_holders = [];
		$insert_values  = [];
		$updates        = [];
		$update_values  = [];
		$intent_at      = null;
		$now            = self::now();

		foreach ( self::STATE_COLUMNS as $column => $holder ) {
			$given = array_key_exists( $column, $values );
			$value = $given ? $values[ $column ] : null;

			if ( 'intent_at' === $column ) {
				$insert_columns[] = $column;

				if ( $given && null !== $value && '' !== $value ) {
					$insert_holders[] = '%s';
					$insert_values[]  = Scalar::str( $value );
					$intent_at        = [ '%s', Scalar::str( $value ) ];
				} else {
					$insert_holders[] = 'NULL';

					if ( $given ) {
						$intent_at = [ 'NULL', null ];
					}
				}

				continue;
			}

			$insert_columns[] = $column;
			$insert_holders[] = $holder;

			if ( '%d' === $holder ) {
				$insert_values[] = $given ? max( 0, Scalar::int( $value ) ) : 0;
			} elseif ( 'synced_at' === $column ) {
				$insert_values[] = $given ? Scalar::str( $value ) : $now;
			} else {
				$insert_values[] = $given ? Scalar::str( $value ) : '';
			}

			if ( $given && 'translation_id' !== $column ) {
				$updates[]       = [ $column, $holder ];
				$update_values[] = '%d' === $holder ? max( 0, Scalar::int( $value ) ) : Scalar::str( $value );
			}
		}

		// Part of the `translation` key, never updated.
		$insert_columns[] = 'object_type';
		$insert_holders[] = '%s';
		$insert_values[]  = self::OBJECT_TYPE;

		// intent_at is assigned last: with $only_without_intent every other column tests its old value.
		if ( null !== $intent_at ) {
			$updates[] = [ 'intent_at', $intent_at[0] ];

			if ( null !== $intent_at[1] ) {
				$update_values[] = $intent_at[1];
			}
		}

		$assignments = [];

		foreach ( $updates as [ $column, $holder ] ) {
			$assignments[] = $column . ' = ' . ( $only_without_intent ? 'IF( intent_at IS NULL, ' . $holder . ', ' . $column . ' )' : $holder );
		}

		// An existing row with nothing to update still has a valid clause.
		$assignments[] = 'id = id';

		$guard  = self::guarded();
		$update = ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $assignments );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Column names and placeholders come from the constant above; the marker is a checked literal.
		if ( '' === $guard ) {
			$sql = $this->wpdb->prepare( 'INSERT INTO %i (' . implode( ', ', $insert_columns ) . ') VALUES (' . implode( ', ', $insert_holders ) . ')' . $update, array_merge( [ self::state_table() ], $insert_values, $update_values ) );
		} else {
			// In the begin_writes() transaction the row is a SELECT whose WHERE carries the marker, between the two prepared parts.
			$head = $this->wpdb->prepare( 'INSERT INTO %i (' . implode( ', ', $insert_columns ) . ') SELECT ' . implode( ', ', $insert_holders ) . ' FROM DUAL WHERE 1 = 1', array_merge( [ self::state_table() ], $insert_values ) );
			$tail = [] === $update_values ? $update : $this->wpdb->prepare( $update, $update_values );
			$sql  = null === $head || null === $tail ? null : $head . $guard . $tail;
		}

		$result = $this->run( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		if ( false === $result ) {
			return 0;
		}

		$read = 'SELECT id' . ( $only_without_intent ? ', intent' : '' ) . ' FROM %i WHERE translation_id = %d AND object_type = %s' . ( self::locking_reads() ? ' FOR UPDATE' : '' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- The statement is built from fixed text above.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $read, self::state_table(), $translation_id, self::OBJECT_TYPE ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error || ! is_array( $row ) ) {
			return 0;
		}

		// A row that holds another writer's intent was left as it was.
		if ( $only_without_intent && Scalar::str( $row['intent'] ?? '' ) !== $intent ) {
			return 0;
		}

		return max( 0, Scalar::int( $row['id'] ?? 0 ) );
	}

	/**
	 * Store the stored post's hash in the open intent `$intent_id` by replacing only its INTENT_OPEN lead,
	 * so the statement carries the hash, not the intent. A gone, already marked or foreign intent matches no row.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The writer's intent id.
	 * @param string $post_hash      sha256 hex of the stored post.
	 * @return bool Whether one row now holds the hash.
	 */
	public function mark_post_written( int $translation_id, string $intent_id, string $post_hash ): bool {
		return $this->replace_lead( $translation_id, $intent_id, self::INTENT_OPEN, '{"post_written":"', $post_hash );
	}

	/**
	 * Store the hash core's UPDATE is about to store in the open intent, right before it (INTENT_OPEN_WRITING, once).
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The writer's intent id.
	 * @param string $post_hash      sha256 hex of the post being written.
	 * @return bool Whether one row now holds the hash.
	 */
	public function mark_post_writing( int $translation_id, string $intent_id, string $post_hash ): bool {
		return $this->replace_lead( $translation_id, $intent_id, self::INTENT_OPEN_WRITING, '{"post_written":null,"post_writing":"', $post_hash );
	}

	/**
	 * Mark the open intent as being put back, before the put-back writes anything (a leading `restoring` key;
	 * true: the intent's own `previous`), with this call's own `restore_token`. An intent marked already, or another
	 * writer's, matches no row; a 0-row answer is this call's only when the row now leads with its token (a resend).
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The intent id.
	 * @param string $restoring      The JSON value of the key.
	 * @param string $own_slug       The slug the write's own save left ('' none): a leading `own_slug` key.
	 * @return bool Whether this call marked the row.
	 */
	public function mark_restoring( int $translation_id, string $intent_id, string $restoring, string $own_slug = '' ): bool {
		$named = self::named( $intent_id );
		$slug  = '' === $own_slug ? '' : wp_json_encode( $own_slug, JSON_UNESCAPED_SLASHES );

		try {
			$token = bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return false;
		}

		if ( $translation_id <= 0 || null === $named || '' === $restoring || ! is_string( $slug ) ) {
			return false;
		}

		$slug = '' === $slug ? '' : '"own_slug":' . $slug . ',';
		$open = '{"post_written":';
		$lits = [ self::lit( '{"restoring":' ), self::lit( ',' ), self::lit( '"restore_token":"' ), self::lit( '",' ) ];

		if ( in_array( null, $lits, true ) ) {
			return false;
		}

		$done  = '{"restoring":' . $restoring . ',' . $slug . '"restore_token":"' . $token . '",';
		$bytes = $this->open_bytes( $translation_id, $intent_id, $open );

		if ( null === $bytes ) {
			return $this->leads_with( $translation_id, $intent_id, $done );
		}

		$same = self::same_bytes( $bytes );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed literals from lit(); named() and same_bytes() bring their placeholders and values.
		$sql = $this->wpdb->prepare(
			"UPDATE %i SET intent = CONCAT( {$lits[0]}, %s, {$lits[1]}, %s, {$lits[2]}, %s, {$lits[3]}, SUBSTR( intent, 2 ) ) WHERE translation_id = %d AND object_type = %s AND HEX( SUBSTR( intent, 1, %d ) ) = %s AND {$named[0]} AND {$same[0]}",
			self::state_table(),
			$restoring,
			$slug,
			$token,
			$translation_id,
			self::OBJECT_TYPE,
			strlen( $open ),
			self::hex( $open ),
			...$named[1],
			...$same[1]
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = is_string( $sql ) ? $sql : null;

		return Readback::written( $this->wpdb, $sql, $this->run( $sql ), PHP_INT_MAX )['held'] || $this->leads_with( $translation_id, $intent_id, $done );
	}

	/**
	 * Replace the lead `$lead` of the open intent `$intent_id` with `$prefix` + the hash + `"`.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The intent id.
	 * @param literal-string $lead   The lead the intent must start with.
	 * @param literal-string $prefix The new lead up to the hash.
	 * @param string $post_hash      The hash (a state hash, StateHash::is_valid(): no byte to escape).
	 * @return bool Whether one row now leads with the new lead.
	 */
	private function replace_lead( int $translation_id, string $intent_id, string $lead, string $prefix, string $post_hash ): bool {
		$named = self::named( $intent_id );

		$lits = [ self::lit( $prefix ), self::lit( '"' ) ];

		if ( $translation_id <= 0 || null === $named || ! StateHash::is_valid( $post_hash ) || in_array( null, $lits, true ) ) {
			return false;
		}

		$done  = $prefix . $post_hash . '",';
		$bytes = $this->open_bytes( $translation_id, $intent_id, $lead . ',' );

		if ( null === $bytes ) {
			return $this->leads_with( $translation_id, $intent_id, $done );
		}

		$same = self::same_bytes( $bytes );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed literals from lit(); named() and same_bytes() bring their placeholders and values.
		$sql = $this->wpdb->prepare(
			"UPDATE %i SET intent = CONCAT( {$lits[0]}, %s, {$lits[1]}, SUBSTR( intent, %d ) ) WHERE translation_id = %d AND object_type = %s AND HEX( SUBSTR( intent, 1, %d ) ) = %s AND {$named[0]} AND {$same[0]}",
			self::state_table(),
			$post_hash,
			strlen( $lead ) + 1,
			$translation_id,
			self::OBJECT_TYPE,
			strlen( $lead . ',' ),
			self::hex( $lead . ',' ),
			...$named[1],
			...$same[1]
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = is_string( $sql ) ? $sql : null;

		return Readback::written( $this->wpdb, $sql, $this->run( $sql ), PHP_INT_MAX )['held'] || $this->leads_with( $translation_id, $intent_id, $done );
	}

	/**
	 * The bytes of this intent's row when a mark may change it: they lead with $lead and are exactly the writer's form of
	 * what they decode to (usable(), encode_intent()'s key order: the two hashes lead, the top-level id $intent_id last).
	 * The mark then changes only these bytes (same_bytes()). Null otherwise: a failed read, another intent, or unusable.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The intent id.
	 * @param string $lead           The lead the intent must start with.
	 * @return string|null
	 */
	private function open_bytes( int $translation_id, string $intent_id, string $lead ): ?string {
		$sql   = $this->wpdb->prepare( 'SELECT intent FROM %i WHERE translation_id = %d AND object_type = %s LIMIT 2', self::state_table(), $translation_id, self::OBJECT_TYPE );
		$tail  = self::ID_HEAD . $intent_id . self::ID_END;
		$proof = Readback::row(
			$this->wpdb,
			is_string( $sql ) ? $sql : null,
			static fn( array $row ): bool => is_string( $row['intent'] ?? null ) && str_starts_with( $row['intent'], $lead ) && str_ends_with( $row['intent'], $tail )
		);
		$bytes = $proof['held'] ? ( $proof['row']['intent'] ?? null ) : null;

		if ( ! is_string( $bytes ) ) {
			return null;
		}

		$decoded = self::usable( $bytes );

		if ( null !== $decoded && [ 'post_written', 'post_writing' ] === array_slice( array_keys( $decoded ), 0, 2 ) && 'id' === array_key_last( $decoded ) && $decoded['id'] === $intent_id ) {
			return $bytes;
		}

		self::unusable();

		return null;
	}

	/**
	 * What stored intent bytes decode to, only when they are exactly intent_json() of it: a duplicate key, another
	 * spelling or a literal non-ASCII byte (a charset conversion) makes SQL's bytes and PHP's value differ. Null otherwise.
	 *
	 * @param string $bytes The intent as read.
	 * @return array<mixed>|null
	 */
	public static function usable( string $bytes ): ?array {
		$decoded = json_decode( $bytes, true );

		return is_array( $decoded ) && self::intent_json( $decoded ) === $bytes ? $decoded : null;
	}

	/**
	 * The writer's encoding of an intent (SyncRecorder::encode_intent()): ASCII-only JSON, slashes as they are.
	 *
	 * @param array<mixed> $intent Intent.
	 * @return string|null Null when it cannot be encoded.
	 */
	public static function intent_json( array $intent ): ?string {
		$json = wp_json_encode( $intent, JSON_UNESCAPED_SLASHES );

		return is_string( $json ) ? $json : null;
	}

	/**
	 * Log once per request that an unusable intent (usable()) is never marked.
	 *
	 * @return void
	 */
	public static function unusable(): void {
		static $noted = false;

		if ( ! $noted && function_exists( 'error_log' ) ) {
			$noted = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: another component stored this intent.
			error_log( '[PerfLocale] a ReSync intent not stored exactly as its writer encodes it is never marked; a reconcile clears it.' );
		}
	}

	/**
	 * Whether this intent's row now starts with exactly $lead (a mark wpdb resent after a lost reply counts 0 rows): the
	 * row is read by its unique key, is usable() and its top-level id is its last key, $intent_id; a failed read is false.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The intent id.
	 * @param string $lead           The lead the mark wrote.
	 * @return bool
	 */
	private function leads_with( int $translation_id, string $intent_id, string $lead ): bool {
		$sql  = $this->wpdb->prepare( 'SELECT intent FROM %i WHERE translation_id = %d AND object_type = %s LIMIT 2', self::state_table(), $translation_id, self::OBJECT_TYPE );
		$tail = self::ID_HEAD . $intent_id . self::ID_END;

		return Readback::row(
			$this->wpdb,
			is_string( $sql ) ? $sql : null,
			static function ( array $row ) use ( $intent_id, $lead, $tail ): bool {
				$intent = $row['intent'] ?? null;

				if ( ! is_string( $intent ) || ! str_starts_with( $intent, $lead ) || ! str_ends_with( $intent, $tail ) ) {
					return false;
				}

				$decoded = self::usable( $intent );

				return null !== $decoded && ( $decoded['id'] ?? null ) === $intent_id;
			}
		)['held'];
	}

	/**
	 * The predicate that holds only for the intent whose top-level id is $intent_id: its last key (encode_intent()), so a
	 * nested "id" never matches. With its values; null for an id outside [A-Za-z0-9_-]{1,64} (begin_intent(): uuid4).
	 *
	 * @param string $intent_id Intent id.
	 * @return array{0: literal-string, 1: list<int|string>}|null The predicate and its values in order.
	 */
	private static function named( string $intent_id ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $intent_id ) ) {
			static $noted = false;

			if ( '' !== $intent_id && ! $noted && function_exists( 'error_log' ) ) {
				$noted = true;
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic: only a hand-made id gets here.
				error_log( '[PerfLocale] a ReSync intent id outside [A-Za-z0-9_-] is never marked or cleared by id.' );
			}

			return null;
		}

		$tail = self::ID_HEAD . $intent_id . self::ID_END;

		return [ 'HEX( SUBSTR( intent, -%d ) ) = %s', [ strlen( $tail ), self::hex( $tail ) ] ];
	}

	/**
	 * ASCII text as the HEX() of its bytes: compared as HEX( SUBSTR( intent, ... ) ), so the column's collation (_ci, PAD
	 * SPACE) does not apply. Supported intent charsets: utf8mb4, utf8mb3, latin1 (ASCII bytes as stored); ucs2/utf16 never match.
	 *
	 * @param string $text ASCII text.
	 * @return string Upper-case hex digits, as MySQL, MariaDB and SQLite HEX() answer.
	 */
	private static function hex( string $text ): string {
		return strtoupper( bin2hex( $text ) );
	}

	/**
	 * Whether $hex is a HEX() answer ('' included). No PCRE: its JIT stack ends at about 24 KB of intent, a post's text.
	 *
	 * @param string $hex Text.
	 * @return bool
	 */
	private static function is_hex( string $hex ): bool {
		return 0 === strlen( $hex ) % 2 && strspn( $hex, '0123456789ABCDEF' ) === strlen( $hex );
	}

	/**
	 * The predicate that holds only while the intent holds $bytes: byte length and MD5, no collation. Length via HEX():
	 * SQLite LENGTH() counts characters, OCTET_LENGTH() is missing before 3.43 and the drivers map CAST() differently.
	 *
	 * @param string $bytes The intent bytes as read.
	 * @return array{0: literal-string, 1: list<int|string>} The predicate and its values in order.
	 */
	private static function same_bytes( string $bytes ): array {
		return [ 'LENGTH( HEX( intent ) ) = %d AND MD5( intent ) = %s', [ 2 * strlen( $bytes ), md5( $bytes ) ] ];
	}

	/**
	 * Fixed text as a quoted SQL literal for a prepare() template, so a mark carries no escape (Rule S can read it); null
	 * for a byte a driver escapes or prepare() reads (`'`, `\`, `%`, NUL, >= 0x80).
	 *
	 * @param literal-string $text Fixed text.
	 * @return literal-string|null
	 */
	private static function lit( string $text ): ?string {
		return 1 === preg_match( '/[\'\\\\%\x00\x80-\xff]/', $text ) ? null : "'" . $text . "'";
	}

	/**
	 * Move the id of an intent stored by an earlier build (id first) to its last key through RowCas, only while the row
	 * holds the bytes read and the caller still holds the target lock. Only the reconciler calls it.
	 *
	 * @param int      $translation_id Translation post id.
	 * @param string   $stored         The intent bytes as read.
	 * @param string   $intent_id      Its decoded top-level id.
	 * @param CasOwner $owner          The target lock, renewed right before the statement.
	 * @return string|null The new bytes when this row now holds them, null when unproven (busy: try on the next run).
	 */
	public function id_last( int $translation_id, string $stored, string $intent_id, CasOwner $owner ): ?string {
		$seen = $this->observe_state( $translation_id );

		if ( ! $seen instanceof CasSeen || ! self::seen_intent_is( $seen, $stored ) ) {
			return null;
		}

		$res    = $this->cas_id_last( $owner, $seen, $intent_id );
		$intent = $res->done() ? $res->seen?->value( 'intent' ) : null;

		return is_string( $intent ) ? $intent : null;
	}

	/**
	 * How many intents are open, set since `$stale_before` and older (one read on the `intent_at` key). Every object type:
	 * it guards wipe(), which clears every type.
	 *
	 * @param string $stale_before GMT datetime.
	 * @return array{fresh: int, stale: int}|null Null when the read failed.
	 */
	public function open_intents( string $stale_before ): ?array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT COUNT(*) AS open_n, COALESCE( SUM( intent_at < %s ), 0 ) AS stale_n FROM %i WHERE intent_at IS NOT NULL',
				$stale_before,
				self::state_table()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_array( $row ) ) {
			return null;
		}

		$stale = Scalar::int( $row['stale_n'] ?? 0 );

		return [
			'fresh' => max( 0, Scalar::int( $row['open_n'] ?? 0 ) - $stale ),
			'stale' => $stale,
		];
	}

	/**
	 * Replace a state row's block map while it holds the map read; safe to run twice.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $from           The map as read.
	 * @param string $to             The new map.
	 * @return bool Whether the statement ran.
	 */
	public function replace_map( int $translation_id, string $from, string $to ): bool {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$result = $this->run( $this->wpdb->prepare( 'UPDATE %i SET block_map = %s WHERE translation_id = %d AND object_type = %s AND block_map = %s', self::state_table(), $to, $translation_id, self::OBJECT_TYPE, $from ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $result;
	}

	/**
	 * Make an update's incomplete row a recording while it holds the base and field list read; a second run matches nothing.
	 *
	 * @param int    $translation_id Translation post id.
	 * @param int    $base_id        The base as read.
	 * @param string $listed         The field list as read.
	 * @param array  $keep           Its fields that stay listed.
	 * @phpstan-param list<string> $keep
	 * @return bool Whether the statement ran.
	 */
	public function confirm_listed( int $translation_id, int $base_id, string $listed, array $keep ): bool {
		$json = [] === $keep ? '' : wp_json_encode( $keep, JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $json ) ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$result = $this->run( $this->wpdb->prepare( 'UPDATE %i SET how = %s, prev_base_id = 0, fields_unknown = %s WHERE translation_id = %d AND object_type = %s AND how = %s AND complete = 0 AND base_id = %d AND fields_unknown = %s AND intent = %s', self::state_table(), 'confirmed', $json, $translation_id, self::OBJECT_TYPE, 'applied', $base_id, $listed, '' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $result;
	}

	/**
	 * Clear one intent of a translation's state row by its id, so one another writer began since stands ('' is refused).
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The intent to clear.
	 * @return bool Whether the statement ran.
	 */
	public function clear_intent( int $translation_id, string $intent_id ): bool {
		if ( $translation_id <= 0 ) {
			return false;
		}

		$named = self::named( $intent_id );

		if ( null === $named ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed predicate from named(), with its placeholders and values.
		$result = $this->run( $this->wpdb->prepare( "UPDATE %i SET intent = '', intent_at = NULL WHERE translation_id = %d AND object_type = %s AND " . $named[0], self::state_table(), $translation_id, self::OBJECT_TYPE, ...$named[1] ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return false !== $result;
	}

	/**
	 * Clear the intent a state_read() saw through RowCas, only while the row holds exactly those bytes and the caller
	 * still holds the target lock; a lost reply is decided by RowCas's read-back, never by a resend.
	 *
	 * @param int      $translation_id Translation post id.
	 * @param string   $hex            HEX( intent ) from that read.
	 * @param CasOwner $owner          The target lock, renewed right before the statement.
	 * @return string cleared (the intent is gone) | changed (another intent stands) | not_owner | unknown
	 */
	public function clear_read( int $translation_id, string $hex, CasOwner $owner ): string {
		$bytes = '' !== $hex && self::is_hex( $hex ) ? hex2bin( $hex ) : false;

		if ( false === $bytes ) {
			return 'unknown';
		}

		$seen = $this->observe_state( $translation_id );

		if ( false === $seen ) {
			return 'unknown';
		}

		if ( null === $seen || '' === $seen->value( 'intent' ) ) {
			return 'cleared';
		}

		if ( ! self::seen_intent_is( $seen, $bytes ) ) {
			return 'changed';
		}

		$res = $this->cas_clear( $owner, $seen );

		// Read back still holding the bytes: the statement did not apply, which proves nothing (unknown).
		return match ( true ) {
			CasResult::DONE === $res->status      => 'cleared',
			CasResult::NOT_OWNER === $res->status => 'not_owner',
			CasResult::CHANGED !== $res->status   => 'unknown',
			null === $res->seen                   => 'cleared',
			default                               => self::seen_intent_is( $res->seen, $bytes ) ? 'unknown' : 'changed',
		};
	}

	/**
	 * Whether the observed intent holds exactly $bytes: the server's HEX up to RowCas::HEX_MAX, else its length and MD5.
	 *
	 * @param CasSeen $seen  The row as observed.
	 * @param string  $bytes Intent bytes.
	 * @return bool
	 */
	private static function seen_intent_is( CasSeen $seen, string $bytes ): bool {
		$fp = $seen->fp['intent'] ?? [ 'null' ];

		if ( 'hex' === $fp[0] ) {
			return $fp[1] === strtoupper( bin2hex( $bytes ) );
		}

		return 'md5' === $fp[0] && $fp[1] === strlen( $bytes ) && $fp[2] === md5( $bytes );
	}

	/**
	 * Whether an intent id is one a mark or a clear can name (named(); a hand-made id is logged once).
	 *
	 * @param string $intent_id Intent id.
	 * @return bool
	 */
	public static function id_ok( string $intent_id ): bool {
		return null !== self::named( $intent_id );
	}

	/**
	 * How many intents are open, with a locking read in the caller's transaction: an intent set after it waits. Every
	 * object type, as open_intents().
	 *
	 * @return int|null Null when the read did not run as sent (Readback).
	 */
	public function open_intents_for_update(): ?int {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The locking clause is a fixed literal.
		return Readback::count( $this->wpdb, $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE intent_at IS NOT NULL' . ( self::locking_reads() ? ' FOR UPDATE' : '' ), self::state_table() ) );
	}

	/**
	 * The state row as RowCas observed it (every column's fingerprint).
	 *
	 * @param int $translation_id Translation post id.
	 * @return CasSeen|null|false Null: no row; false: not read (busy).
	 */
	public function observe_state( int $translation_id ): CasSeen|null|false {
		return $translation_id > 0 ? RowCas::observe( CasTable::state(), self::state_key( $translation_id ) ) : false;
	}

	/**
	 * An observed state row shaped as state() reads it, so the two compare column for column.
	 *
	 * @param CasSeen $seen The row as observed.
	 * @return array<string, int|string|null>
	 * @phpstan-return StateRow
	 */
	public static function seen_state( CasSeen $seen ): array {
		return self::shape_state( $seen->row );
	}

	/**
	 * Write state columns through RowCas: over the observed row, or a new row (upsert_state()'s defaults) when none.
	 *
	 * @param CasOwner             $owner          The target lock, renewed right before the statement.
	 * @param int                  $translation_id Translation post id.
	 * @param CasSeen|null         $seen           The row as observed; null when observed absent.
	 * @param array<string, mixed> $values         State columns (STATE_COLUMNS but translation_id).
	 * @return CasResult
	 */
	public function cas_state( CasOwner $owner, int $translation_id, ?CasSeen $seen, array $values ): CasResult {
		$set = [];

		foreach ( $values as $column => $value ) {
			$holder = self::STATE_COLUMNS[ $column ] ?? null;

			if ( null === $holder || 'translation_id' === $column ) {
				return new CasResult( CasResult::REFUSED, 'column ' . $column );
			}

			if ( 'intent_at' === $column ) {
				$set[ $column ] = null === $value || '' === $value ? null : Scalar::str( $value );
			} else {
				$set[ $column ] = '%d' === $holder ? max( 0, Scalar::int( $value ) ) : Scalar::str( $value );
			}
		}

		if ( null !== $seen ) {
			return $translation_id > 0 && self::state_key( $translation_id ) === $seen->key ? RowCas::update( CasTable::state(), $owner, $seen, $set ) : new CasResult( CasResult::REFUSED, 'another row' );
		}

		$row = [];

		foreach ( self::STATE_COLUMNS as $column => $holder ) {
			$row[ $column ] = match ( true ) {
				array_key_exists( $column, $set ) => $set[ $column ],
				'intent_at' === $column           => null,
				'synced_at' === $column           => self::now(),
				'%d' === $holder                  => 0,
				default                           => '',
			};
		}

		$row['translation_id'] = $translation_id;
		$row['object_type']    = self::OBJECT_TYPE;

		if ( $translation_id <= 0 ) {
			return new CasResult( CasResult::REFUSED, 'translation' );
		}

		// Before the row: while the marker stands a permanent delete skips this cleanup.
		if ( ! \PerfLocale\Util\ResyncUnused::clear() ) {
			return new CasResult( CasResult::REFUSED, 'marker' );
		}

		return RowCas::insert( CasTable::state(), $owner, $row );
	}

	/**
	 * Clear the observed intent (intent '', intent_at NULL) while every byte of it still holds.
	 *
	 * @param CasOwner $owner The target lock.
	 * @param CasSeen  $seen  The row as observed.
	 * @return CasResult
	 */
	public function cas_clear( CasOwner $owner, CasSeen $seen ): CasResult {
		return RowCas::update(
			CasTable::state(),
			$owner,
			$seen,
			[
				'intent'    => '',
				'intent_at' => null,
			]
		);
	}

	/**
	 * Delete the observed row while every column holds its observed bytes (positive proof).
	 *
	 * @param CasOwner $owner The target lock.
	 * @param CasSeen  $seen  The row as observed.
	 * @return CasResult
	 */
	public function cas_delete( CasOwner $owner, CasSeen $seen ): CasResult {
		return RowCas::delete( CasTable::state(), $owner, $seen );
	}

	/**
	 * Store the observed intent again with its id last (an earlier build's order), as id_last() does, through RowCas.
	 *
	 * @param CasOwner $owner     The target lock.
	 * @param CasSeen  $seen      The row as observed (its intent fetched).
	 * @param string   $intent_id The intent's id.
	 * @return CasResult `refused` when the intent is not that id's or cannot be re-encoded.
	 */
	public function cas_id_last( CasOwner $owner, CasSeen $seen, string $intent_id ): CasResult {
		$stored  = $seen->value( 'intent' );
		$decoded = is_string( $stored ) ? json_decode( $stored, true ) : null;

		if ( null === self::named( $intent_id ) || ! is_array( $decoded ) || ( $decoded['id'] ?? null ) !== $intent_id ) {
			return new CasResult( CasResult::REFUSED, 'not this intent' );
		}

		unset( $decoded['id'] );
		$decoded['id'] = $intent_id;
		$json          = self::intent_json( $decoded );

		if ( null === $json || ! str_ends_with( $json, self::ID_HEAD . $intent_id . self::ID_END ) ) {
			return new CasResult( CasResult::REFUSED, 'not encodable' );
		}

		return RowCas::update( CasTable::state(), $owner, $seen, [ 'intent' => $json ] );
	}

	/**
	 * The state row's RowCas key.
	 *
	 * @param int $translation_id Translation post id.
	 * @return array<string, int|string>
	 */
	private static function state_key( int $translation_id ): array {
		return [
			'translation_id' => $translation_id,
			'object_type'    => self::OBJECT_TYPE,
		];
	}

	/**
	 * Delete the state row of a translation; with `$intent_id` only while it holds that intent (a resend or a lease
	 * takeover never drops a newer one).
	 *
	 * @param int    $translation_id Translation post id.
	 * @param string $intent_id      The caller's own intent, '' for any.
	 * @return bool Whether the statement ran.
	 */
	public function delete_state( int $translation_id, string $intent_id = '' ): bool {
		$named = '' === $intent_id ? [ '', [] ] : self::named( $intent_id );

		if ( $translation_id <= 0 || null === $named ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed predicates from named().
		$result = $this->run( $this->wpdb->prepare( 'DELETE FROM %i WHERE translation_id = %d AND object_type = %s' . ( '' === $named[0] ? '' : ' AND ' . $named[0] ), self::state_table(), $translation_id, self::OBJECT_TYPE, ...$named[1] ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return false !== $result;
	}

	/**
	 * Delete the rows of a post being deleted: its own state row, the state rows naming it as source, then its bases that
	 * no state row of any type names any more. A failed read deletes nothing.
	 *
	 * Other bases those rows referenced are touched so they stay for the retention period an undo may need.
	 * Another translation's row holding an intent stays for the reconciler, and so does its base; the DELETEs re-check.
	 *
	 * @param int $post_id Post id.
	 * @return int Rows deleted.
	 */
	public function forget_post( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT id, base_id, prev_base_id FROM %i WHERE ( translation_id = %d AND object_type = %s ) OR ( source_id = %d AND object_type = %s AND intent_at IS NULL )',
				self::state_table(),
				$post_id,
				self::OBJECT_TYPE,
				$post_id,
				self::OBJECT_TYPE
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error || ! is_array( $rows ) ) {
			return 0;
		}

		$ids     = [];
		$bases   = [];
		$deleted = 0;

		foreach ( $rows as $row ) {
			$ids[]   = Scalar::int( $row['id'] ?? 0 );
			$bases[] = Scalar::int( $row['base_id'] ?? 0 );
			$bases[] = Scalar::int( $row['prev_base_id'] ?? 0 );
		}

		$ids = array_values( array_filter( array_map( [ Scalar::class, 'int' ], $ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( [] !== $ids ) {
			// The DELETE repeats the read's condition: a row given an intent or another source since the read stays.
			$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
			$result = $this->run( $this->wpdb->prepare( "DELETE FROM %i WHERE id IN ({$in}) AND object_type = %s AND ( translation_id = %d OR ( source_id = %d AND intent_at IS NULL ) )", array_merge( [ self::state_table() ], $ids, [ self::OBJECT_TYPE, $post_id, $post_id ] ) ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

			$deleted = false === $result ? 0 : (int) $result;
		}

		$base  = self::base_table();
		$state = self::state_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$result = $this->run(
			$this->wpdb->prepare(
				'DELETE FROM %i WHERE source_id = %d AND object_type = %s
				 AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.base_id = %i.id )
				 AND NOT EXISTS ( SELECT 1 FROM %i s2 WHERE s2.prev_base_id = %i.id )',
				$base,
				$post_id,
				self::OBJECT_TYPE,
				$state,
				$base,
				$state,
				$base
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		// The post's unreferenced bases are gone, so the touch keeps only the others.
		$this->touch_bases( $bases );

		return $deleted + ( false === $result ? 0 : (int) $result );
	}

	/**
	 * Translations whose state holds an intent older than a time, oldest first, after the given position.
	 * Ordered by (intent_at, id), the order of KEY intent_at, so a page reads no more rows than it returns.
	 *
	 * @param string $before   UTC datetime.
	 * @param int    $limit    Maximum rows.
	 * @param string $after_at The intent time of the position ('' for the start).
	 * @param int    $after_id The state row id of the position.
	 * @return list<array{0: int, 1: string, 2: int}>|null Translation id, intent time, state row id; null when the read failed.
	 */
	public function stale_intents( string $before, int $limit, string $after_at = '', int $after_id = 0 ): ?array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$rows = '' === $after_at
			? $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT translation_id, intent_at, id FROM %i WHERE intent_at IS NOT NULL AND intent_at < %s AND object_type = %s ORDER BY intent_at, id LIMIT %d',
					self::state_table(),
					$before,
					self::OBJECT_TYPE,
					max( 1, $limit )
				),
				ARRAY_N
			)
			: $this->wpdb->get_results(
				$this->wpdb->prepare(
					'SELECT translation_id, intent_at, id FROM %i WHERE intent_at IS NOT NULL AND intent_at < %s AND ( intent_at > %s OR ( intent_at = %s AND id > %d ) ) AND object_type = %s ORDER BY intent_at, id LIMIT %d',
					self::state_table(),
					$before,
					$after_at,
					$after_at,
					$after_id,
					self::OBJECT_TYPE,
					max( 1, $limit )
				),
				ARRAY_N
			);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error ) {
			return null;
		}

		$out = [];

		foreach ( (array) $rows as $row ) {
			$id = Scalar::int( $row[0] ?? 0 );

			if ( $id > 0 ) {
				$out[] = [ $id, Scalar::str( $row[1] ?? '' ), Scalar::int( $row[2] ?? 0 ) ];
			}
		}

		return $out;
	}

	/**
	 * Delete state rows with an id in (after, after + WINDOW] whose translation, source or language is gone. A row
	 * holding a write intent stays: the reconciler may still have to put its translation back.
	 *
	 * @param int $batch Maximum rows.
	 * @param int $after Window start (exclusive); moves to where the next call starts, 0 once past the last row.
	 * @return int Rows deleted, -1 when a read failed (the cursor stays).
	 */
	public function delete_orphan_states( int $batch, int &$after ): int {
		$batch = max( 1, $batch );
		$until = $after + self::WINDOW;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT s.id FROM %i s
				 LEFT JOIN %i t ON t.ID = s.translation_id
				 LEFT JOIN %i p ON p.ID = s.source_id
				 LEFT JOIN %i l ON l.id = s.language_id
				 WHERE s.id > %d AND s.id <= %d AND s.object_type = %s AND s.intent_at IS NULL AND ( t.ID IS NULL OR p.ID IS NULL OR l.id IS NULL )
				 ORDER BY s.id LIMIT %d',
				self::state_table(),
				$this->wpdb->posts,
				$this->wpdb->posts,
				Schema::table( 'languages' ),
				$after,
				$until,
				self::OBJECT_TYPE,
				$batch
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error || ! $this->next_window( self::state_table(), (array) $ids, $batch, $until, $after ) ) {
			return -1;
		}

		$ids = array_values( array_filter( array_map( [ Scalar::class, 'int' ], (array) $ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( [] === $ids ) {
			return 0;
		}

		// The DELETE repeats the read's condition: a row a writer gave an intent since the read stays.
		$state = self::state_table();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$result = $this->run(
			$this->wpdb->prepare(
				"DELETE FROM %i WHERE id IN ({$in}) AND object_type = %s AND intent_at IS NULL
				 AND ( NOT EXISTS ( SELECT 1 FROM %i t WHERE t.ID = %i.translation_id )
				    OR NOT EXISTS ( SELECT 1 FROM %i p WHERE p.ID = %i.source_id )
				    OR NOT EXISTS ( SELECT 1 FROM %i l WHERE l.id = %i.language_id ) )",
				array_merge( [ $state ], $ids, [ self::OBJECT_TYPE, $this->wpdb->posts, $state, $this->wpdb->posts, $state, Schema::table( 'languages' ), $state ] )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Delete base rows with an id in (after, after + WINDOW] whose source post no longer exists; the DELETE re-checks the
	 * source and that no state row of any type names the base.
	 *
	 * @param int $batch Maximum rows.
	 * @param int $after Window start (exclusive); moves to where the next call starts, 0 once past the last row.
	 * @return int Rows deleted, -1 when a read failed (the cursor stays).
	 */
	public function delete_bases_of_gone_sources( int $batch, int &$after ): int {
		$batch = max( 1, $batch );
		$until = $after + self::WINDOW;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT b.id FROM %i b LEFT JOIN %i p ON p.ID = b.source_id WHERE b.id > %d AND b.id <= %d AND b.object_type = %s AND p.ID IS NULL ORDER BY b.id LIMIT %d',
				self::base_table(),
				$this->wpdb->posts,
				$after,
				$until,
				self::OBJECT_TYPE,
				$batch
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( '' !== $this->wpdb->last_error || ! $this->next_window( self::base_table(), (array) $ids, $batch, $until, $after ) ) {
			return -1;
		}

		$ids = array_values( array_filter( array_map( [ Scalar::class, 'int' ], (array) $ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( [] === $ids ) {
			return 0;
		}

		$base  = self::base_table();
		$state = self::state_table();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$result = $this->run(
			$this->wpdb->prepare(
				"DELETE FROM %i WHERE id IN ({$in}) AND object_type = %s
				 AND NOT EXISTS ( SELECT 1 FROM %i p WHERE p.ID = %i.source_id )
				 AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.base_id = %i.id )
				 AND NOT EXISTS ( SELECT 1 FROM %i s2 WHERE s2.prev_base_id = %i.id )",
				array_merge( [ $base ], $ids, [ self::OBJECT_TYPE, $this->wpdb->posts, $base, $state, $base, $state, $base ] )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Move a window cursor: past the last id read when the batch was full (the window has more), else to just
	 * before the next row after the window (gaps are skipped), 0 when none follows. Any object type: it only places the cursor.
	 *
	 * @param string       $table Table name.
	 * @param array<mixed> $ids   Ids the window read returned.
	 * @param int          $batch The read's LIMIT.
	 * @param int          $until The window end (inclusive).
	 * @param int          $after The cursor.
	 * @return bool False when the read failed (the cursor stays).
	 */
	private function next_window( string $table, array $ids, int $batch, int $until, int &$after ): bool {
		// The ids are in order: the last is the highest.
		if ( count( $ids ) >= $batch ) {
			$after = Scalar::int( end( $ids ) );

			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$next = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT MIN(id) FROM %i WHERE id > %d', $table, $until ) );

		if ( '' !== $this->wpdb->last_error ) {
			return false;
		}

		$after = max( 0, Scalar::int( $next ) - 1 );

		return true;
	}

	/**
	 * Retention prune candidates in (last_used_at, id) order after a cursor: bases unused since a time. Read on
	 * KEY last_used_at alone (covering, type included), so a statement reads $batch post entries; delete_bases() checks the references.
	 *
	 * @param string                          $cutoff UTC datetime.
	 * @param int                             $batch  Maximum rows.
	 * @param array{at: string, id: int}|null $after  The cursor; moves to the last row read, null once the pass read the last one.
	 * @return list<int>|null Base ids, null when the read failed (the cursor stays).
	 */
	public function old_bases( string $cutoff, int $batch, ?array &$after ): ?array {
		$batch = max( 1, $batch );
		$range = '';
		$args  = [ self::base_table(), $cutoff, self::OBJECT_TYPE ];

		// The plain `>=` lets SQLite read the key as a range.
		if ( null !== $after ) {
			$range = ' AND last_used_at >= %s AND ( last_used_at > %s OR ( last_used_at = %s AND id > %d ) )';
			array_push( $args, $after['at'], $after['at'], $after['at'], $after['id'] );
		}

		$args[] = $batch;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $range is placeholders only.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT id, last_used_at FROM %i WHERE last_used_at < %s AND object_type = %s{$range} ORDER BY last_used_at, id LIMIT %d", $args ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		if ( '' !== $this->wpdb->last_error ) {
			return null;
		}

		$ids  = [];
		$last = null;

		foreach ( (array) $rows as $row ) {
			$row = (array) $row;
			$id  = Scalar::int( $row['id'] ?? 0 );

			if ( $id > 0 ) {
				$ids[] = $id;
				$last  = [
					'at' => Scalar::str( $row['last_used_at'] ?? '' ),
					'id' => $id,
				];
			}
		}

		$after = count( $ids ) >= $batch ? $last : null;

		return $ids;
	}

	/**
	 * Continue collecting the bases pending post payloads name, after `$after`, in pages of PENDING_PAGE
	 * (a payload over the page's byte share is read alone). `$after` and `$named` move row by row, so a pass
	 * stopped by time or a failed read resumes; ids only grow, so a row added meanwhile comes after the cursor.
	 *
	 * @param callable         $in_time Whether another statement may run.
	 * @param int              $after   The id the pass continues after; set to the last row read.
	 * @param array<int, true> $named   Base ids as keys; the bases read are added.
	 * @return bool Whether the pass read the last row.
	 */
	public function bases_named_by_pending( callable $in_time, int &$after, array &$named ): bool {
		$table = Schema::table( 'pending_changes' );
		$cap   = intdiv( self::PENDING_PAGE_BYTES, self::PENDING_PAGE );
		$bytes = \PerfLocale\Resync\PostReads::payload_bytes_sql();

		do {
			if ( ! $in_time() ) {
				return false;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
			$result = $this->run(
				$this->wpdb->prepare(
					'SELECT id, CASE WHEN ' . $bytes . ' <= %d THEN payload END AS payload FROM %i FORCE INDEX (status_decided) WHERE status = %s AND decided_at IS NULL AND object_type = %s AND id > %d ORDER BY id LIMIT %d',
					$cap,
					$table,
					PendingChangeRepository::STATUS_PENDING,
					'post',
					$after,
					self::PENDING_PAGE
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

			if ( ! is_int( $result ) ) {
				return false;
			}

			$rows = (array) $this->wpdb->last_result;
			$read = count( $rows );

			foreach ( $rows as $row ) {
				$row     = (array) $row;
				$id      = Scalar::int( $row['id'] ?? 0 );
				$payload = $row['payload'] ?? null;

				if ( null === $payload ) {
					$payload = $this->pending_payload( $table, $id, $in_time );

					if ( null === $payload ) {
						return false;
					}
				}

				$base = PendingChangeRepository::decode( Scalar::str( $payload ) )['base_id'] ?? null;

				if ( is_int( $base ) && $base > 0 ) {
					$named[ $base ] = true;
				}

				$after = max( $after, $id );
			}
		} while ( $read >= self::PENDING_PAGE );

		return true;
	}

	/**
	 * The payload of one pending post row, read alone ('' when no longer pending).
	 *
	 * @param string   $table   The pending changes table.
	 * @param int      $id      Row id.
	 * @param callable $in_time Whether another statement may run.
	 * @return string|null Null when the time ran out or the read failed.
	 */
	private function pending_payload( string $table, int $id, callable $in_time ): ?string {
		if ( ! $in_time() ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
		$result = $this->run(
			$this->wpdb->prepare(
				'SELECT payload FROM %i WHERE id = %d AND status = %s AND object_type = %s',
				$table,
				$id,
				PendingChangeRepository::STATUS_PENDING,
				'post'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_int( $result ) ) {
			return null;
		}

		$row = ( (array) $this->wpdb->last_result )[0] ?? null;

		return null === $row ? '' : Scalar::str( ( (array) $row )['payload'] ?? '' );
	}

	/**
	 * Delete retention candidates by id unless a state row of any object type references them or they were used since the cutoff.
	 *
	 * @param array<int> $ids    Base ids.
	 * @param string     $cutoff The UTC datetime the candidates were read with.
	 * @return int Rows deleted.
	 */
	public function delete_bases( array $ids, string $cutoff ): int {
		$ids = array_values( array_filter( array_map( [ Scalar::class, 'int' ], $ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( [] === $ids ) {
			return 0;
		}

		$base = self::base_table();
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
		$result = $this->run(
			$this->wpdb->prepare(
				"DELETE FROM %i WHERE id IN ({$in}) AND object_type = %s AND last_used_at < %s
				 AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.base_id = %i.id )
				 AND NOT EXISTS ( SELECT 1 FROM %i s2 WHERE s2.prev_base_id = %i.id )",
				array_merge( [ $base ], $ids, [ self::OBJECT_TYPE, $cutoff, self::state_table(), $base, self::state_table(), $base ] )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Empty both tables, every object type (a Replace import whose plan wipes the links).
	 *
	 * @param string $guard The import's connection-guard condition ('' outside one): on a new connection nothing matches.
	 * @return string '' when both statements ran, else the database error.
	 */
	public function wipe( string $guard = '' ): string {
		foreach ( [ self::state_table(), self::base_table() ] as $table ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- The guard's condition is prepared by the guard.
			$result = $this->run( $this->wpdb->prepare( 'DELETE FROM %i', $table ) . ( '' === $guard ? '' : ' WHERE ' . $guard ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared

			if ( false === $result ) {
				$error = $this->wpdb->last_error;

				return '' === $error ? $table : $error;
			}
		}

		return '';
	}
}
