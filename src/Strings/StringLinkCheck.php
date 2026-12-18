<?php
/**
 * String group and replaced-link checks of `wp perflocale health-check`.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\Readback;
use PerfLocale\Database\Repository\StringGroupAssigner;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\SourceType;

defined( 'ABSPATH' ) || exit;

/**
 * Reports post and term links a string import replaced, and gives each string without a string group of its own
 * one. Loaded only by WP-CLI.
 */
final class StringLinkCheck {

	/**
	 * Rows read per statement.
	 */
	private const BATCH = 500;

	/**
	 * Repairs run() committed so far; kept when a later read throws.
	 *
	 * @var array{fixed: int, moved: int, linked: int}
	 */
	private array $committed = [
		'fixed'  => 0,
		'moved'  => 0,
		'linked' => 0,
	];

	/**
	 * Why the last repair was refused for the tables' storage engine, or null.
	 *
	 * @var string|null
	 */
	private ?string $engine = null;

	/**
	 * Repairs the last run() committed, also when it threw.
	 *
	 * @return array{fixed: int, moved: int, linked: int}
	 */
	public function committed(): array {
		return $this->committed;
	}

	/**
	 * Both checks, replaced links first: once a string has left a post group, the link stops showing it.
	 *
	 * @param bool $fix Give the strings their own groups.
	 * @return array{replaced: list<array{link_id: int, group_id: int, group_type: string, object_id: int, language_id: int, flags: list<string>, members: list<int>}>, missing: int, not_string: int, shared: int, foreign_link: int, sample: list<int>, fixed: int, failed: int, moved: int, linked: int, engine: string|null, blocked: list<array{string: int, member: int, language: int, link_group: int}>}
	 *
	 * @throws \RuntimeException When a read failed.
	 */
	public function run( bool $fix ): array {
		$this->committed = [
			'fixed'  => 0,
			'moved'  => 0,
			'linked' => 0,
		];

		$report = [
			'replaced'     => $this->replaced_links(),
			'missing'      => 0,
			'not_string'   => 0,
			'shared'       => 0,
			'foreign_link' => 0,
			'sample'       => [],
			'fixed'        => 0,
			'failed'       => 0,
			'moved'        => 0,
			'linked'       => 0,
			'engine'       => null,
			'blocked'      => [],
		];
		$after  = 0;

		do {
			$rows = $this->strings_without_own_group( $after );

			foreach ( $rows as $row ) {
				++$report[ $row['reason'] ];
				$after = $row['id'];

				if ( count( $report['sample'] ) < 20 ) {
					$report['sample'][] = $row['id'];
				}

				if ( ! $fix ) {
					continue;
				}

				$done = $this->give_own_group( $row, $report['blocked'] );

				if ( null === $done ) {
					++$report['failed'];

					// Every later string would be refused the same way: count them, fix none.
					if ( null !== $this->engine ) {
						$report['engine'] = $this->engine;
						$fix              = false;
					}

					continue;
				}

				++$report['fixed'];
				$report['moved']  += $done['moved'];
				$report['linked'] += $done['linked'];
				$this->committed   = [
					'fixed'  => $report['fixed'],
					'moved'  => $report['moved'],
					'linked' => $report['linked'],
				];
			}
			$more = count( $rows ) === self::BATCH;
		} while ( $more );

		return $report;
	}

	/**
	 * Post and term links a string import replaced: imported, naming a string id, and flagged
	 * string_group (that string names the group), missing (no such post or term), other_group
	 * (linked in another group too) or post_type (not the type of the group's own posts).
	 *
	 * @return list<array{link_id: int, group_id: int, group_type: string, object_id: int, language_id: int, flags: list<string>, members: list<int>}>
	 *
	 * @throws \RuntimeException When a read failed.
	 */
	public function replaced_links(): array {
		$wpdb = self::db();

		$found = [];
		$after = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off check from WP-CLI; must read the stored rows.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT l.id, l.group_id, l.object_id, l.language_id, l.type, g.type AS group_type, s.group_id AS string_group
					FROM %i l INNER JOIN %i g ON g.id = l.group_id INNER JOIN %i s ON s.id = l.object_id
					WHERE l.id > %d AND l.type <> 'string' AND g.type IN ('post', 'term') AND l.source IN (%s, %s, %s)
					ORDER BY l.id LIMIT %d",
					Schema::table( 'translation_links' ),
					Schema::table( 'translation_groups' ),
					Schema::table( 'strings' ),
					$after,
					SourceType::ImportedTrp->value,
					SourceType::ImportedWpml->value,
					SourceType::ImportedPolylang->value,
					self::BATCH
				),
				ARRAY_A
			);
			self::check_read();

			$rows = self::rows( $rows );

			if ( [] !== $rows ) {
				$after = self::int( $rows[ count( $rows ) - 1 ]['id'] ?? 0 );
				$found = array_merge( $found, $this->flag( $rows ) );
			}
			$more = count( $rows ) === self::BATCH;
		} while ( $more );

		return $found;
	}

	/**
	 * Language slugs by id.
	 *
	 * @return array<int, string>
	 *
	 * @throws \RuntimeException When the read failed.
	 */
	public function language_slugs(): array {
		$wpdb = self::db();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off check from WP-CLI.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, slug FROM %i', Schema::table( 'languages' ) ), ARRAY_A );
		self::check_read();

		$slugs = [];

		foreach ( self::rows( $rows ) as $row ) {
			$slugs[ self::int( $row['id'] ?? 0 ) ] = is_scalar( $row['slug'] ?? null ) ? (string) $row['slug'] : '';
		}

		return $slugs;
	}

	/**
	 * The flags of one batch of candidates; candidates with none are dropped.
	 *
	 * @param list<array<mixed>> $rows Candidates.
	 * @return list<array{link_id: int, group_id: int, group_type: string, object_id: int, language_id: int, flags: list<string>, members: list<int>}>
	 *
	 * @throws \RuntimeException When a read failed.
	 */
	private function flag( array $rows ): array {
		$candidates = [];

		foreach ( $rows as $row ) {
			$candidates[ self::int( $row['id'] ?? 0 ) ] = true;
		}

		$group_ids  = array_values( array_unique( array_map( static fn( array $row ): int => self::int( $row['group_id'] ?? 0 ), $rows ) ) );
		$object_ids = array_values( array_unique( array_map( static fn( array $row ): int => self::int( $row['object_id'] ?? 0 ), $rows ) ) );
		$members    = self::read_links( 'group_id IN', $group_ids );
		$elsewhere  = self::read_links( "type <> 'string' AND object_id IN", $object_ids );

		// Posts: the candidates of post groups and the other posts of those groups.
		$post_ids = [];
		$term_ids = [];

		foreach ( $rows as $row ) {
			if ( 'post' === ( $row['group_type'] ?? '' ) ) {
				$post_ids[] = self::int( $row['object_id'] ?? 0 );
			} else {
				$term_ids[] = self::int( $row['object_id'] ?? 0 );
			}
		}

		foreach ( $members as $member ) {
			if ( 'post' === $member['type'] ) {
				$post_ids[] = $member['object_id'];
			}
		}

		$post_types = self::post_types( $post_ids );
		$terms      = self::existing_terms( $term_ids );
		$found      = [];

		foreach ( $rows as $row ) {
			$link_id = self::int( $row['id'] ?? 0 );
			$group   = self::int( $row['group_id'] ?? 0 );
			$object  = self::int( $row['object_id'] ?? 0 );
			$type    = is_string( $row['type'] ?? null ) ? $row['type'] : '';
			$is_post = 'post' === ( $row['group_type'] ?? '' );
			$flags   = [];
			$others  = [];
			$kinds   = [];

			foreach ( $members as $member ) {
				if ( $member['group_id'] !== $group || $member['id'] === $link_id ) {
					continue;
				}

				$others[] = $member['object_id'];

				// The group's own posts: not themselves read as replaced links.
				if ( 'post' === $member['type'] && ! isset( $candidates[ $member['id'] ] ) && isset( $post_types[ $member['object_id'] ] ) ) {
					$kinds[ $post_types[ $member['object_id'] ] ] = true;
				}
			}

			if ( self::int( $row['string_group'] ?? 0 ) === $group ) {
				$flags[] = 'string_group';
			}

			if ( $is_post ? ! isset( $post_types[ $object ] ) : ! isset( $terms[ $object ] ) ) {
				$flags[] = 'missing';
			}

			foreach ( $elsewhere as $link ) {
				if ( $link['object_id'] === $object && $link['type'] === $type && $link['group_id'] !== $group ) {
					$flags[] = 'other_group';
					break;
				}
			}

			if ( $is_post && isset( $post_types[ $object ] ) && [] !== $kinds && ! isset( $kinds[ $post_types[ $object ] ] ) ) {
				$flags[] = 'post_type';
			}

			if ( [] === $flags ) {
				continue;
			}

			sort( $others );

			$found[] = [
				'link_id'     => $link_id,
				'group_id'    => $group,
				'group_type'  => $is_post ? 'post' : 'term',
				'object_id'   => $object,
				'language_id' => self::int( $row['language_id'] ?? 0 ),
				'flags'       => $flags,
				'members'     => $others,
			];
		}

		return $found;
	}

	/**
	 * Strings without a string group of their own, in id order: the group is
	 * missing, is not a string group, a lower-id string has it too, or it holds
	 * a link no string of the group owns (serving joins on group and language
	 * only; a sharer's link is freed by the sharer's own repair).
	 *
	 * @param int $after Last string id read.
	 * @return list<array{id: int, group_id: int, reason: 'missing'|'not_string'|'shared'|'foreign_link'}>
	 *
	 * @throws \RuntimeException When the read failed.
	 */
	private function strings_without_own_group( int $after ): array {
		$wpdb = self::db();

		$strings = Schema::table( 'strings' );

		// The column's collation compares the type, as serving does ('String' is a string group on MySQL).
		$rows = Readback::select(
			$wpdb,
			$wpdb->prepare(
				"SELECT s.id, s.group_id, g.type AS group_type, g.type = 'string' AS is_string,
				EXISTS ( SELECT 1 FROM %i o WHERE o.group_id = s.group_id AND o.id < s.id ) AS shared
				FROM %i s LEFT JOIN %i g ON g.id = s.group_id
				WHERE s.id > %d AND ( g.id IS NULL OR g.type <> 'string'
				OR EXISTS ( SELECT 1 FROM %i o WHERE o.group_id = s.group_id AND o.id < s.id )
				OR EXISTS ( SELECT 1 FROM %i f WHERE f.group_id = s.group_id AND ( CAST(f.type AS BINARY) <> CAST('string' AS BINARY)
					OR NOT EXISTS ( SELECT 1 FROM %i x WHERE x.id = f.object_id AND x.group_id = s.group_id ) ) ) )
				ORDER BY s.id LIMIT %d",
				$strings,
				$strings,
				Schema::table( 'translation_groups' ),
				$after,
				$strings,
				Schema::table( 'translation_links' ),
				$strings,
				self::BATCH
			)
		);

		if ( null === $rows ) {
			throw new \RuntimeException( 'A database read failed: ' . esc_html( '' !== $wpdb->last_error ? $wpdb->last_error : 'the read did not run' ) );
		}

		$out = [];

		foreach ( $rows as $row ) {
			$type   = $row['group_type'] ?? null;
			$reason = null === $type ? 'missing' : ( 1 !== self::int( $row['is_string'] ?? 0 ) ? 'not_string' : ( 1 === self::int( $row['shared'] ?? 0 ) ? 'shared' : 'foreign_link' ) );
			$out[]  = [
				'id'       => self::int( $row['id'] ?? 0 ),
				'group_id' => self::int( $row['group_id'] ?? 0 ),
				'reason'   => $reason,
			];
		}

		return $out;
	}

	/**
	 * Give one string a new string group in one transaction: its string links move there as whole rows (type made
	 * byte-exact 'string') and its translated languages are linked; each language a move frees in a group goes to that
	 * group's lowest member with a value and no string link in it. A repair that would stop serving a value rolls back.
	 * Every write carries the connection marker, so after a lost connection none lands.
	 *
	 * @param array{id: int, group_id: int, reason: string}                         $row     String.
	 * @param list<array{string: int, member: int, language: int, link_group: int}> $blocked Receives the values a refused
	 *                                                                                       repair would have stopped serving.
	 * @return array{moved: int, linked: int}|null Null when refused or a statement failed (rolled back).
	 */
	private function give_own_group( array $row, array &$blocked ): ?array {
		$wpdb = self::db();

		$errors = Schema::query_error_count();
		$guard  = new ConnectionGuard( 'string_group' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One string's repair, in its own transaction; the guard's condition is built by the guard.
		if ( ! $guard->begin() || false === $wpdb->query( 'START TRANSACTION' ) ) {
			return null;
		}

		$marker    = $guard->condition();
		$string_id = $row['id'];
		// Inside the transaction, so the tables stay open until it ends: repair only where ROLLBACK is real.
		$this->engine = StringDeletion::engine_refusal( $wpdb );
		// The links the move takes, held: the groups they leave and the languages each one loses.
		$moving = null === $this->engine ? Readback::select( $wpdb, $wpdb->prepare( "SELECT group_id, language_id FROM %i WHERE type = 'string' AND object_id = %d", Schema::table( 'translation_links' ), $string_id ) . ConnectionGuard::lock_suffix() ) : null;
		$freed  = [];

		foreach ( $moving ?? [] as $link ) {
			$freed[ self::int( $link['group_id'] ?? 0 ) ][ self::int( $link['language_id'] ?? 0 ) ] = true;
		}

		$before   = null === $moving ? null : $this->served( $string_id, $freed );
		$group_id = null === $before ? 0 : StringGroupAssigner::assign( $wpdb, $string_id, true, $guard, $row['group_id'] );
		$moved    = $group_id > 0 ? $wpdb->query(
			( $wpdb->prepare(
				"UPDATE %i SET group_id = %d, type = 'string', updated_at = updated_at WHERE type = 'string' AND object_id = %d AND group_id <> %d",
				Schema::table( 'translation_links' ),
				$group_id,
				$string_id,
				$group_id
			) ?? '' ) . ( '' === $marker ? '' : ' AND ' . $marker )
		) : false;
		$linked   = is_int( $moved ) ? $this->link_translated( $string_id, $group_id, $marker ) : null;

		foreach ( $freed as $old => $langs ) {
			$more   = null === $linked ? null : $this->relink_freed( $old, array_keys( $langs ), $marker );
			$linked = null === $more ? null : $linked + $more;
		}

		$after = null === $linked ? null : $this->served( $string_id, $freed );
		$lost  = null === $before || null === $after ? [] : array_diff_key( $before, $after );

		// A COMMIT wpdb sent again on a new connection committed nothing.
		if ( ! is_int( $moved ) || null === $linked || null === $after || [] !== $lost || Schema::transaction_lost( $errors ) || ! $guard->verify() || false === $wpdb->query( 'COMMIT' ) || ! $guard->kept() ) {
			$wpdb->query( 'ROLLBACK' );
			TranslationGroupRepository::reset_static_caches();

			foreach ( $lost as [ $member, $language ] ) {
				$blocked[] = [
					'string'     => $string_id,
					'member'     => $member,
					'language'   => $language,
					'link_group' => $this->link_group( $member, $language ),
				];
			}

			return null;
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return [
			'moved'  => $moved,
			'linked' => $linked,
		];
	}

	/**
	 * The values the string map serves (its joins) of this string, and of the members of each group in $freed in the
	 * languages listed for it.
	 *
	 * @param int                          $string_id String.
	 * @param array<int, array<int, true>> $freed     Group => languages.
	 * @return array<string, array{0: int, 1: int}>|null "string:language" => [ string, language ]; null when unread.
	 */
	private function served( int $string_id, array $freed ): ?array {
		$wpdb = self::db();

		$where = 's.id = %d';
		$args  = [ $string_id ];

		foreach ( $freed as $group => $langs ) {
			$where .= ' OR ( s.group_id = %d AND st.language_id IN (' . implode( ', ', array_fill( 0, count( $langs ), '%d' ) ) . ') )';
			array_push( $args, $group, ...array_keys( $langs ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is built from placeholders only.
		$rows = Readback::select( $wpdb, $wpdb->prepare( "SELECT s.id, st.language_id FROM %i s INNER JOIN %i g ON g.id = s.group_id AND g.type = 'string' INNER JOIN %i st ON st.string_id = s.id AND st.translation <> '' INNER JOIN %i l ON l.group_id = s.group_id AND l.language_id = st.language_id WHERE {$where}", Schema::table( 'strings' ), Schema::table( 'translation_groups' ), Schema::table( 'string_translations' ), Schema::table( 'translation_links' ), ...$args ) );

		if ( null === $rows ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $r ) {
			$id                         = self::int( $r['id'] ?? 0 );
			$lang                       = self::int( $r['language_id'] ?? 0 );
			$out[ $id . ':' . $lang ] = [ $id, $lang ];
		}

		return $out;
	}

	/**
	 * Give each language a move freed in a string group to its lowest member with a value in it and no string link for it.
	 *
	 * @param int    $group_id Group the string's links left.
	 * @param int[]  $langs    Languages they freed.
	 * @param string $marker   The unit's connection marker, or '' (SQLite).
	 * @return int|null Links written; null when the statement failed.
	 */
	private function relink_freed( int $group_id, array $langs, string $marker ): ?int {
		$wpdb = self::db();

		$links = Schema::table( 'translation_links' );
		$in    = implode( ', ', array_fill( 0, count( $langs ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Inside the string's transaction; the list is built from placeholders only.
		$written = $wpdb->query(
			( $wpdb->prepare(
				"INSERT INTO %i (group_id, object_id, language_id, type, status, source)
				SELECT %d, MIN(s.id), t.language_id, 'string', 'translated', 'manual'
				FROM %i s INNER JOIN %i g ON g.id = s.group_id AND g.type = 'string'
				INNER JOIN %i t ON t.string_id = s.id AND t.translation <> ''
				WHERE s.group_id = %d AND t.language_id IN ({$in})
				AND NOT EXISTS ( SELECT 1 FROM %i h WHERE h.group_id = %d AND h.language_id = t.language_id )
				AND NOT EXISTS ( SELECT 1 FROM %i o WHERE o.type = 'string' AND o.object_id = s.id AND o.language_id = t.language_id )",
				$links,
				$group_id,
				Schema::table( 'strings' ),
				Schema::table( 'translation_groups' ),
				Schema::table( 'string_translations' ),
				$group_id,
				...array_merge( $langs, [ $links, $group_id, $links ] )
			) ?? '' ) . ( '' === $marker ? '' : ' AND ' . $marker ) . ' GROUP BY t.language_id'
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_int( $written ) ? $written : null;
	}

	/**
	 * The group holding a string's own link for a language (what blocked a repair), or 0.
	 *
	 * @param int $string_id String.
	 * @param int $language  Language.
	 * @return int
	 */
	private function link_group( int $string_id, int $language ): int {
		$wpdb = self::db();
		$rows = Readback::select( $wpdb, $wpdb->prepare( "SELECT group_id FROM %i WHERE type = 'string' AND object_id = %d AND language_id = %d LIMIT 1", Schema::table( 'translation_links' ), $string_id, $language ) );

		return self::int( $rows[0]['group_id'] ?? 0 );
	}

	/**
	 * Link each language the string has a translation in, no string link in, and a free place in the group.
	 *
	 * @param int    $string_id String.
	 * @param int    $group_id  Its string group.
	 * @param string $marker    The unit's connection marker, or '' (SQLite).
	 * @return int|null Links written; null when a statement failed.
	 */
	private function link_translated( int $string_id, int $group_id, string $marker ): ?int {
		$wpdb = self::db();

		$links = Schema::table( 'translation_links' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Inside the string's transaction; the value list is built from placeholders only.
		$langs = Readback::select(
			$wpdb,
			$wpdb->prepare(
				"SELECT DISTINCT t.language_id FROM %i t WHERE t.string_id = %d AND t.translation <> ''
				AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.type = 'string' AND l.object_id = t.string_id AND l.language_id = t.language_id )
				AND NOT EXISTS ( SELECT 1 FROM %i h WHERE h.group_id = %d AND h.language_id = t.language_id )
				ORDER BY t.language_id",
				Schema::table( 'string_translations' ),
				$string_id,
				$links,
				$links,
				$group_id
			)
		);

		if ( null === $langs ) {
			return null;
		}

		$values = [];

		foreach ( $langs as $lang ) {
			array_push( $values, $group_id, $string_id, self::int( $lang['language_id'] ?? 0 ) );
		}

		$count = intdiv( count( $values ), 3 );

		if ( 0 === $count ) {
			return 0;
		}

		// With a marker, the rows are a SELECT that returns nothing on another connection.
		$first   = "SELECT %d AS group_id, %d AS object_id, %d AS language_id, 'string' AS type, 'translated' AS status, 'manual' AS source";
		$rows    = '' === $marker
			? 'VALUES ' . implode( ', ', array_fill( 0, $count, "(%d, %d, %d, 'string', 'translated', 'manual')" ) )
			: 'SELECT * FROM ( ' . implode( ' UNION ALL ', array_merge( [ $first ], array_fill( 0, $count - 1, "SELECT %d, %d, %d, 'string', 'translated', 'manual'" ) ) ) . ' ) AS v';
		$written = $wpdb->query( ( $wpdb->prepare( "INSERT INTO %i (group_id, object_id, language_id, type, status, source) {$rows}", $links, ...$values ) ?? '' ) . ( '' === $marker ? '' : ' WHERE ' . $marker ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $written === $count ? $count : null;
	}

	/**
	 * Links matching a condition on a list of ids.
	 *
	 * @param literal-string $where Condition ending in a column and IN.
	 * @param int[]          $ids   Ids.
	 * @return list<array{id: int, group_id: int, object_id: int, type: string}>
	 *
	 * @throws \RuntimeException When the read failed.
	 */
	private static function read_links( string $where, array $ids ): array {
		$wpdb = self::db();

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is one of two literals; the list is built from placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, group_id, object_id, type FROM %i WHERE {$where} ({$in})", Schema::table( 'translation_links' ), ...$ids ), ARRAY_A );
		self::check_read();

		$out = [];

		foreach ( self::rows( $rows ) as $row ) {
			$out[] = [
				'id'        => self::int( $row['id'] ?? 0 ),
				'group_id'  => self::int( $row['group_id'] ?? 0 ),
				'object_id' => self::int( $row['object_id'] ?? 0 ),
				'type'      => is_string( $row['type'] ?? null ) ? $row['type'] : '',
			];
		}

		return $out;
	}

	/**
	 * Post types of the posts that exist among the ids.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int, string>
	 *
	 * @throws \RuntimeException When the read failed.
	 */
	private static function post_types( array $ids ): array {
		$wpdb = self::db();

		$ids = array_values( array_unique( $ids ) );

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The list is built from placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID IN ({$in})", $wpdb->posts, ...$ids ), ARRAY_A );
		self::check_read();

		$types = [];

		foreach ( self::rows( $rows ) as $row ) {
			$types[ self::int( $row['ID'] ?? 0 ) ] = is_string( $row['post_type'] ?? null ) ? $row['post_type'] : '';
		}

		return $types;
	}

	/**
	 * The terms that exist among the ids.
	 *
	 * @param int[] $ids Term ids.
	 * @return array<int, true>
	 *
	 * @throws \RuntimeException When the read failed.
	 */
	private static function existing_terms( array $ids ): array {
		$wpdb = self::db();

		$ids = array_values( array_unique( $ids ) );

		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The list is built from placeholders only.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM %i WHERE term_id IN ({$in})", $wpdb->terms, ...$ids ) );
		self::check_read();

		$terms = [];

		foreach ( (array) $found as $id ) {
			$terms[ self::int( $id ) ] = true;
		}

		return $terms;
	}

	/**
	 * Stop when the read that just ran failed (wpdb clears last_error at the
	 * start of every query).
	 *
	 * @phpstan-impure
	 * @return void
	 *
	 * @throws \RuntimeException When it failed.
	 */
	private static function check_read(): void {
		$wpdb = self::db();

		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'A database read failed: ' . esc_html( $wpdb->last_error ) );
		}
	}

	/**
	 * The database handle.
	 *
	 * @return \wpdb
	 *
	 * @throws \RuntimeException When there is none.
	 */
	private static function db(): \wpdb {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			throw new \RuntimeException( 'No database connection.' );
		}

		return $wpdb;
	}

	/**
	 * Result rows as arrays.
	 *
	 * @param mixed $rows get_results() answer.
	 * @return list<array<mixed>>
	 */
	private static function rows( mixed $rows ): array {
		$out = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * A column value as an int (0 when it is not numeric).
	 *
	 * @param mixed $value Column value.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
