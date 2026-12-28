<?php
/**
 * Translation link repository.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Contract\RepositoryInterface;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Low-level access to the translation links table for the post and term managers, and the status counts.
 */
final class TranslationLinkRepository implements RepositoryInterface {

	/** Live posts of a status group (posts alias p): a live translation marked Outdated also counts as published. */
	private const LIVE_SQL = "SUM( CASE WHEN p.post_status = 'publish' THEN 1 ELSE 0 END )";

	/**
	 * @var \wpdb
	 */
	private readonly \wpdb $wpdb;

	/**
	 * Constructor.
	 *
	 * @param CacheManager $cache Cache manager.
	 */
	public function __construct( CacheManager $cache ) {
		global $wpdb;

		$this->wpdb = $wpdb;
	}

	/**
	 * The full table name for the current blog, computed per call so switch_to_blog() is followed.
	 *
	 * @return string
	 */
	private function table(): string {
		return Schema::table( 'translation_links' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function find( int $id ): ?object {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->table(),
				$id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * SQL for a link's effective status joined to its post: TranslationStatus::effective()'s arms in its order, so a
	 * filter and a cell agree. A NULL post (term or string link, missing post) keeps the stored value.
	 *
	 * @param literal-string $link_alias Alias of the translation_links table (a literal in the caller's SQL).
	 * @param literal-string $post_alias Alias of the posts table, LEFT JOINed on object_id (a literal in the caller's SQL).
	 * @return literal-string CASE expression.
	 */
	public static function effective_status_sql( string $link_alias, string $post_alias ): string {
		return "CASE
			WHEN {$post_alias}.post_status IN ( 'trash', 'auto-draft' ) THEN 'empty'
			WHEN {$link_alias}.status = 'needs_update' THEN 'needs_update'
			WHEN {$post_alias}.post_status = 'publish' THEN 'published'
			WHEN {$post_alias}.post_status = 'draft' THEN 'draft'
			WHEN {$post_alias}.post_status = 'pending' THEN 'pending'
			ELSE {$link_alias}.status
		END";
	}

	/**
	 * SQL for "this link is in the Dashboard's number for a status", with the sums of add_count(): the number and the
	 * list behind its link use one rule.
	 *
	 * @param string         $status     'published' (outdated ones too), 'published_outdated', 'needs_update', 'draft',
	 *                                   'pending', or 'empty' = the link leaves the language missing.
	 * @param literal-string $link_alias Alias of translation_links.
	 * @param literal-string $post_alias Alias of the joined posts table.
	 * @return literal-string Condition; never true for another status.
	 */
	public static function counted_sql( string $status, string $link_alias, string $post_alias ): string {
		$effective = self::effective_status_sql( $link_alias, $post_alias );
		$outdated  = "( {$effective} = 'needs_update' AND {$post_alias}.post_status = 'publish' )";

		return match ( $status ) {
			'published'          => "( {$effective} = 'published' OR {$outdated} )",
			'published_outdated' => $outdated,
			'needs_update'       => "{$effective} = 'needs_update'",
			'draft'              => "{$effective} = 'draft'",
			'pending'            => "{$effective} = 'pending'",
			'empty'              => "{$effective} NOT IN ( 'published', 'needs_update', 'draft', 'pending' )",
			default              => '1 = 0',
		};
	}

	/**
	 * Add an effective-status group to the counts. 'published' counts every live translation, as core counts posts by
	 * post_status; 'needs_update' every Outdated one; 'published_outdated' the live ones among them (in both).
	 *
	 * @param array<string, int> $counts Status => count.
	 * @param string             $status Effective status.
	 * @param int                $count  Links in the group.
	 * @param int                $live   Of them, live posts.
	 * @return void
	 */
	private static function add_count( array &$counts, string $status, int $count, int $live ): void {
		$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + $count;

		if ( 'needs_update' === $status && $live > 0 ) {
			$counts['published']          = ( $counts['published'] ?? 0 ) + $live;
			$counts['published_outdated'] = ( $counts['published_outdated'] ?? 0 ) + $live;
		}
	}

	/**
	 * Count a language's translations by status (add_count(): a live Outdated one is in 'published' too).
	 *
	 * @param int    $language_id Language ID.
	 * @param string $type        Post type filter (optional).
	 * @param string $group_type  Group type filter: post, term or string (optional; '' counts every link).
	 * @return array<string, int> Status => count.
	 */
	public function count_by_status( int $language_id, string $type = '', string $group_type = '' ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$groups_table = Schema::table( 'translation_groups' );
		$posts_table  = $this->wpdb->posts;

		$where = 'l.language_id = %d';
		$args  = [ $language_id ];
		$join  = 'INNER JOIN %i g ON l.group_id = g.id';

		// Post links count by effective status, as the Translations screen and Dashboard show it. Posts join only for post
		// groups: object_id is polymorphic, and a term would borrow a same-numbered post's status.
		$join       .= " LEFT JOIN {$posts_table} p ON l.object_id = p.ID AND g.type = 'post'";
		$status_expr = self::effective_status_sql( 'l', 'p' );

		if ( $type !== '' ) {
			// One post type; p is NULL for term links, so they drop out too.
			$where .= " AND g.type = 'post' AND p.post_type = %s";
			$args[] = $type;
		}

		if ( $group_type !== '' ) {
			$where .= ' AND g.type = %s';
			$args[] = $group_type;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// Not aliased `status`: GROUP BY resolves a bare name against the FROM columns first, so it would group by l.status.
				"SELECT {$status_expr} AS effective_status, COUNT(*) as count, " . self::LIVE_SQL . " AS live
				FROM %i l
				{$join}
				WHERE {$where}
				GROUP BY effective_status",
				array_merge( [ $this->table(), $groups_table ], $args )
			)
		);

		$counts = [];

		if ( is_array( $results ) ) {
			foreach ( $results as $row ) {
				self::add_count( $counts, Scalar::str( Scalar::prop( $row, 'effective_status' ) ), Scalar::int( Scalar::prop( $row, 'count' ) ), Scalar::int( Scalar::prop( $row, 'live' ) ) );
			}
		}

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $counts;
	}

	/**
	 * Status counts per (language, post type, status) in one query for the Dashboard, as count_by_status().
	 *
	 * @param int[]    $language_ids       Languages to count for.
	 * @param string[] $post_types         Post types to count for.
	 * @param int      $source_language_id When > 0, only links whose group has a published post in this language (the
	 *                                     count_source_published() denominator), so progress never exceeds it.
	 * @param array{user?: int, hide?: array<string, array<int, string>>} $rules DashboardPage::private_rules(): private
	 *                                     translations of others this user may not read are left out.
	 * @return array<int, array<string, array<string, int>>>
	 *     [language_id][post_type][status] => count
	 */
	public function count_status_matrix( array $language_ids, array $post_types, int $source_language_id = 0, array $rules = [] ): array {
		$matrix = [];

		// Nothing to count: no query (IN () is a SQL error).
		if ( empty( $language_ids ) || empty( $post_types ) ) {
			return $matrix;
		}

		// Integers and non-empty strings before building placeholders.
		$lang_ids = array_values( array_unique( array_map( 'intval', $language_ids ) ) );
		$lang_ids = array_filter( $lang_ids, static fn( $i ) => $i > 0 );

		$pt_safe = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $p ) => is_string( $p ) ? $p : '', $post_types ),
					static fn( $p ) => $p !== ''
				)
			)
		);

		if ( empty( $lang_ids ) || empty( $pt_safe ) ) {
			return $matrix;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$groups_table = Schema::table( 'translation_groups' );
		$posts_table  = $this->wpdb->posts;

		$lang_ph = implode( ',', array_fill( 0, count( $lang_ids ), '%d' ) );
		$pt_ph   = implode( ',', array_fill( 0, count( $pt_safe ), '%s' ) );

		// The stored status is not kept current, so links count by their effective status: a live post is published, a
		// trashed or auto-draft one is 'empty' (still needs a translation), a stored needs_update is kept.
		$status_expr = self::effective_status_sql( 'l', 'p' );
		// group_lang (group_id, language_id) answers the source lookup.
		$source_sql = $source_language_id > 0
			? "AND EXISTS ( SELECT 1 FROM %i s INNER JOIN {$posts_table} sp ON s.object_id = sp.ID WHERE s.group_id = l.group_id AND s.language_id = %d AND sp.post_status = 'publish' )"
			: '';

		$hidden_sql  = '';
		$hidden_args = [];

		foreach ( $rules['hide'] ?? [] as $type => $statuses ) {
			$hidden_sql .= ' AND NOT ( p.post_type = %s AND p.post_author <> %d AND p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') )';
			$hidden_args = array_merge( $hidden_args, [ $type, $rules['user'] ?? 0 ], $statuses );
		}

		$sql = "SELECT l.language_id AS lid, p.post_type AS pt,
				{$status_expr} AS effective_status,
				COUNT(*) AS cnt, " . self::LIVE_SQL . " AS live
			FROM %i l
			INNER JOIN %i g ON l.group_id = g.id
			INNER JOIN {$posts_table} p ON l.object_id = p.ID
			WHERE g.type = 'post'
				AND l.language_id IN ({$lang_ph})
				AND p.post_type IN ({$pt_ph})
				{$source_sql}{$hidden_sql}
			GROUP BY l.language_id, p.post_type, effective_status";

		$args = array_merge( $lang_ids, $pt_safe, $source_language_id > 0 ? [ $this->table(), $source_language_id ] : [], $hidden_args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, array_merge( [ $this->table(), $groups_table ], $args ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $rows ) ) {
			return $matrix;
		}

		foreach ( $rows as $row ) {
			$lid = Scalar::int( Scalar::prop( $row, 'lid' ) );
			$pt  = Scalar::str( Scalar::prop( $row, 'pt' ) );

			$matrix[ $lid ][ $pt ] ??= [];
			self::add_count( $matrix[ $lid ][ $pt ], Scalar::str( Scalar::prop( $row, 'effective_status' ) ), Scalar::int( Scalar::prop( $row, 'cnt' ) ), Scalar::int( Scalar::prop( $row, 'live' ) ) );
		}

		return $matrix;
	}

	/**
	 * Published source posts of a language and post type with a link: the denominator of translation progress.
	 *
	 * @param int    $language_id Default language ID.
	 * @param string $post_type Post type slug.
	 * @return int Number of published source posts.
	 */
	public function count_source_published( int $language_id, string $post_type ): int {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$groups_table = Schema::table( 'translation_groups' );
		$posts_table  = $this->wpdb->posts;

		// translation_groups.type is 'post' for every post type: filter by wp_posts.post_type.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i l
				INNER JOIN %i g ON l.group_id = g.id
				INNER JOIN %i p ON l.object_id = p.ID
				WHERE l.language_id = %d
					AND g.type = 'post'
					AND p.post_type = %s
					AND p.post_status = 'publish'",
				$this->table(),
				$groups_table,
				$posts_table,
				$language_id,
				$post_type
			)
		);

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $count;
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_all( array $args = [] ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$limit = absint( $args['limit'] ?? 100 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i ORDER BY updated_at DESC LIMIT %d',
				$this->table(),
				$limit
			)
		);

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $results ) ? $results : [];
	}

	/**
	 * {@inheritDoc}
	 */
	public function insert( array $data ): int|false {
		// An enum case or a raw string (REST); SourceType::from_db() falls back to Manual.
		$source_raw = $data['source'] ?? \PerfLocale\Enum\SourceType::Manual;
		if ( $source_raw instanceof \PerfLocale\Enum\SourceType ) {
			$source = $source_raw->value;
		} else {
			$source = \PerfLocale\Enum\SourceType::from_db( (string) $source_raw )->value;
		}

		// The object type column: omitted, the default '' is invisible to every typed lookup. A case or its value; 'post'
		// by default.
		$type_raw = $data['type'] ?? \PerfLocale\Enum\ObjectType::Post;
		if ( $type_raw instanceof \PerfLocale\Enum\ObjectType ) {
			$type = $type_raw->value;
		} else {
			$type = \PerfLocale\Enum\ObjectType::tryFrom( (string) $type_raw )?->value
				?? \PerfLocale\Enum\ObjectType::Post->value;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $this->wpdb->insert(
			$this->table(),
			[
				'group_id'    => absint( $data['group_id'] ),
				'object_id'   => absint( $data['object_id'] ),
				'language_id' => absint( $data['language_id'] ),
				'status'      => sanitize_key( $data['status'] ?? 'empty' ),
				'source'      => $source,
				'type'        => $type,
			],
			[ '%d', '%d', '%d', '%s', '%s', '%s' ]
		);

		return $result !== false ? (int) $this->wpdb->insert_id : false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function update( int $id, array $data ): bool {
		$update = [];
		$format = [];

		if ( isset( $data['status'] ) ) {
			$update['status'] = sanitize_key( $data['status'] );
			$format[]         = '%s';
		}

		if ( isset( $data['source'] ) ) {
			$update['source'] = $data['source'] instanceof \PerfLocale\Enum\SourceType
				? $data['source']->value
				: \PerfLocale\Enum\SourceType::from_db( (string) $data['source'] )->value;
			$format[]         = '%s';
		}

		$update['updated_at'] = current_time( 'mysql' );
		$format[]             = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->wpdb->update(
			$this->table(),
			$update,
			[ 'id' => $id ],
			$format,
			[ '%d' ]
		);

		return $result !== false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->wpdb->delete(
			$this->table(),
			[ 'id' => $id ],
			[ '%d' ]
		);

		return $result !== false;
	}
}
