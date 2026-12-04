<?php
/**
 * The guarded commit of one container rewrite: its record writes, then its content, in one transaction.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

use PerfLocale\Database\ConnectionGuard;
use PerfLocale\Database\Schema;
use PerfLocale\Database\Tx;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Record first (write-ahead), so a failed record write leaves the content untouched. The content UPDATE carries every
 * guard; zero rows lead to one typed re-read that says why. Without transactions (MyISAM) the order still holds.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-type Write array{op: string, post_id: int, key: string, meta_id: int, old: string, new: string}
 * @phpstan-type Target array{id: int, type: string, statuses: list<string>, language_id: int|null, source: int|null}
 * @phpstan-type Spec array{id: int, type: string, status: string, language_id: int, group_id: int, old: string, new: string, targets: list<Target>, records: list<Write>, confirm: list<Write>, gone: int, left: int}
 */
final class RefCommit {

	public const DONE   = 'done';
	public const REPLAN = 'replan';
	public const MOVED  = 'moved';
	public const ERROR  = 'error';

	/**
	 * Statuses the container may never be written in, whatever the read saw.
	 *
	 * @var list<string>
	 */
	private const CLOSED = [ 'trash', 'auto-draft', 'inherit' ];

	/**
	 * Apply one rewrite. $c: id, type, status, language_id, group_id (the container as planned), old and new (its bytes),
	 * targets (list of {id, type, statuses, language_id|null, source|null}: the posts written in; source: a post the
	 * target must share a group with, only beside language_id), records (writes before the content), confirm (writes after it; meta_id 0 on a
	 * replace names the row records inserted for that post and key), gone (a post that must be in the trash or absent; 0 none),
	 * left (a post that must not be in the container's language; 0 none).
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $c The rewrite.
	 * @return array{outcome: string, cause: string} outcome 'done', 'replan' (content or record changed), 'moved' (a guard
	 *         failed: a positive skip) or 'error'.
	 */
	public static function commit( array $c ): array {
		$spec = self::spec( $c );

		if ( null === $spec ) {
			return self::out( self::ERROR, 'input' );
		}

		$state = 'start';

		try {
			$outcome = Tx::run(
				'template_refs',
				static function ( Tx $tx ) use ( $spec, &$state ): bool {
					$state = self::body( $tx, $spec );

					return 'ok' === $state;
				},
				static fn(): ?bool => self::landed( $spec ),
				'',
				static function () use ( $spec ): void {
					self::clean( $spec );
				}
			);
		} catch ( \Throwable $e ) {
			return self::out( self::ERROR, 'exception' );
		}

		if ( 'done' === $outcome->status ) {
			return self::out( self::DONE, '' );
		}

		if ( 'busy' === $outcome->status ) {
			return self::out( self::ERROR, 'busy' );
		}

		if ( 'unknown' === $outcome->status ) {
			return self::out( self::ERROR, 'unknown' );
		}

		// Rolled back: only a lost compare-and-set or zero rows is worth a re-read.
		return in_array( $state, [ 'record_lost', 'content_zero', 'confirm_lost' ], true ) ? self::classify( $spec, $state ) : self::out( self::ERROR, 'commit' === $outcome->why ? 'commit' : 'database' );
	}

	/**
	 * The writes in order; 'ok' or why it stopped.
	 *
	 * @param Tx                   $tx   Open unit.
	 * @param array<string, mixed> $spec Rewrite.
	 * @phpstan-param Spec $spec
	 * @return string 'ok', 'record_lost', 'record_error', 'content_zero', 'confirm_lost' or 'database'.
	 */
	private static function body( Tx $tx, array $spec ): string {
		$wpdb      = \PerfLocale\Admin\Typed::wpdb();
		$condition = $tx->guard()->condition();
		$and       = '' !== $condition ? ' AND ' . $condition : '';

		// Rows in id order, so two commits on one record owner queue instead of both inserting.
		if ( ConnectionGuard::applies() ) {
			$ids = array_merge( [ $spec['id'] ], array_column( $spec['records'], 'post_id' ), array_column( $spec['confirm'], 'post_id' ) );
			$ids = array_values( array_unique( $ids ) );
			sort( $ids );
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only %d placeholders; the suffix is a fixed ' FOR UPDATE'.
			$sql = $wpdb->prepare( "SELECT ID FROM %i WHERE ID IN ($in) ORDER BY ID" . ConnectionGuard::lock_suffix(), array_merge( [ $wpdb->posts ], $ids ) );

			if ( ! is_string( $sql ) || false === $tx->query( $sql ) ) {
				return 'database';
			}
		}

		$inserted = [];

		foreach ( $spec['records'] as $write ) {
			$done = self::apply( $write, $condition, $inserted );

			if ( true !== $done ) {
				return null === $done ? 'record_error' : 'record_lost';
			}
		}

		if ( ! $tx->alive() ) {
			return 'database';
		}

		$sql = self::update_sql( $wpdb, $spec );

		if ( null === $sql ) {
			return 'database';
		}

		$sql .= $and;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared in update_sql(); $and is ConnectionGuard's checked marker.
		$rows = $wpdb->query( $sql );

		// A `query` filter that cancelled or rewrote it counts as a failure.
		if ( ! is_int( $rows ) || '' !== $wpdb->last_error || ! \PerfLocale\Database\Readback::ran( $wpdb, $sql, $wpdb->last_query ) ) {
			return 'database';
		}

		if ( 1 !== $rows ) {
			return 'content_zero';
		}

		foreach ( $spec['confirm'] as $write ) {
			$done = self::apply( $write, $condition, $inserted );

			if ( true !== $done ) {
				return null === $done ? 'database' : 'confirm_lost';
			}
		}

		// Tx::run() checks the unit is alive before its COMMIT.
		return 'ok';
	}

	/**
	 * The content UPDATE with every guard in its WHERE; null when prepare() refused it.
	 *
	 * A target is counted in a derived table: MySQL refuses a subquery on the table being updated (error 1093) unless
	 * it is materialised, and an aggregate keeps it from being merged.
	 *
	 * @param \wpdb                $wpdb Database.
	 * @param array<string, mixed> $spec Rewrite.
	 * @phpstan-param Spec $spec
	 * @return string|null
	 */
	public static function update_sql( \wpdb $wpdb, array $spec ): ?string {
		$links = Schema::table( 'translation_links' );
		$sql   = 'UPDATE %i SET post_content = %s WHERE ID = %d AND MD5(post_content) = %s AND post_type = %s AND post_status = %s AND post_status NOT IN (%s,%s,%s)'
			. ' AND EXISTS (SELECT 1 FROM %i l WHERE l.object_id = %d AND l.type = %s AND l.language_id = %d AND l.group_id = %d)';
		$args  = [ $wpdb->posts, $spec['new'], $spec['id'], md5( $spec['old'] ), $spec['type'], $spec['status'], ...self::CLOSED, $links, $spec['id'], 'post', $spec['language_id'], $spec['group_id'] ];

		foreach ( $spec['targets'] as $target ) {
			$sql .= ' AND EXISTS (SELECT 1 FROM (SELECT COUNT(*) AS n FROM %i WHERE ID = %d AND post_type = %s AND post_status IN (' . implode( ',', array_fill( 0, count( $target['statuses'] ), '%s' ) ) . ')) AS t WHERE t.n > 0)';
			array_push( $args, $wpdb->posts, $target['id'], $target['type'], ...$target['statuses'] );

			if ( null !== $target['language_id'] && null !== $target['source'] ) {
				$sql .= ' AND EXISTS (SELECT 1 FROM %i tl INNER JOIN %i sl ON sl.group_id = tl.group_id AND sl.type = tl.type WHERE tl.object_id = %d AND tl.type = %s AND tl.language_id = %d AND sl.object_id = %d)';
				array_push( $args, $links, $links, $target['id'], 'post', $target['language_id'], $target['source'] );
			} elseif ( null !== $target['language_id'] ) {
				$sql .= ' AND EXISTS (SELECT 1 FROM %i tl WHERE tl.object_id = %d AND tl.type = %s AND tl.language_id = %d)';
				array_push( $args, $links, $target['id'], 'post', $target['language_id'] );
			}
		}

		if ( $spec['gone'] > 0 ) {
			$sql .= ' AND NOT EXISTS (SELECT 1 FROM (SELECT COUNT(*) AS n FROM %i WHERE ID = %d AND post_status <> %s) AS g WHERE g.n > 0)';
			array_push( $args, $wpdb->posts, $spec['gone'], 'trash' );
		}

		if ( $spec['left'] > 0 ) {
			$sql .= ' AND NOT EXISTS (SELECT 1 FROM %i ll WHERE ll.object_id = %d AND ll.type = %s AND ll.language_id = %d)';
			array_push( $args, $links, $spec['left'], 'post', $spec['language_id'] );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Built from fixed fragments and placeholders only.
		$prepared = $wpdb->prepare( $sql, $args );

		return is_string( $prepared ) && '' !== $prepared ? $prepared : null;
	}

	/**
	 * One record write; meta_id 0 on a replace or delete names the row this commit inserted for that post and key.
	 *
	 * @param array<string, mixed> $write     Write.
	 * @param string               $condition The unit's guard condition; '' on SQLite.
	 * @param array<string, int>   $inserted  Post id|key => meta_id inserted here.
	 * @phpstan-param Write $write
	 * @return bool|null
	 */
	private static function apply( array $write, string $condition, array &$inserted ): ?bool {
		$slot = $write['post_id'] . '|' . $write['key'];

		if ( 'insert' === $write['op'] ) {
			$id = RefRecordStore::insert( $write['post_id'], $write['key'], $write['new'], $condition );

			if ( null !== $id && $id > 0 ) {
				$inserted[ $slot ] = $id;
			}

			return null === $id ? null : $id > 0;
		}

		$meta_id = $write['meta_id'] > 0 ? $write['meta_id'] : ( $inserted[ $slot ] ?? 0 );

		if ( $meta_id <= 0 ) {
			return null;
		}

		return 'replace' === $write['op'] ? RefRecordStore::replace( $meta_id, $write['old'], $write['new'], $condition ) : RefRecordStore::delete( $meta_id, $write['old'], $condition );
	}

	/**
	 * One typed re-read after a rollback: a failed guard is 'moved', changed content or a lost record write 'replan'.
	 *
	 * @param array<string, mixed> $spec  Rewrite.
	 * @param string               $state What body() stopped at.
	 * @phpstan-param Spec $spec
	 * @return array{outcome: string, cause: string}
	 */
	private static function classify( array $spec, string $state ): array {
		$rows = RefPageRead::page( array_merge( [ $spec['id'], $spec['gone'], $spec['left'] ], array_column( $spec['targets'], 'id' ), array_filter( array_column( $spec['targets'], 'source' ) ) ) );

		if ( null === $rows ) {
			return self::out( self::ERROR, 'read' );
		}

		$row = $rows[ $spec['id'] ] ?? null;

		if ( null === $row ) {
			return self::out( self::MOVED, 'container' );
		}

		foreach ( [ 'type', 'status', 'language_id', 'group_id' ] as $field ) {
			if ( $row[ $field ] !== $spec[ $field ] ) {
				return self::out( self::MOVED, $field );
			}
		}

		// Read in a closed status (trashed before the first read): the live-status guard stops it.
		if ( in_array( $row['status'], self::CLOSED, true ) ) {
			return self::out( self::ERROR, 'conflict' );
		}

		foreach ( $spec['targets'] as $target ) {
			$t = $rows[ $target['id'] ] ?? null;

			if ( null === $t || $t['type'] !== $target['type'] ) {
				return self::out( self::MOVED, 'target' );
			}

			if ( ! in_array( $t['status'], $target['statuses'], true ) ) {
				return self::out( self::MOVED, 'target_status' );
			}

			if ( null !== $target['language_id'] && $t['language_id'] !== $target['language_id'] ) {
				return self::out( self::MOVED, 'target_language' );
			}

			if ( null !== $target['source'] && ( null === $t['group_id'] || ( $rows[ $target['source'] ]['group_id'] ?? null ) !== $t['group_id'] ) ) {
				return self::out( self::MOVED, 'target_group' );
			}
		}

		$back = $spec['gone'] > 0 ? ( $rows[ $spec['gone'] ] ?? null ) : null;

		if ( null !== $back && 'trash' !== $back['status'] ) {
			return self::out( self::MOVED, 'returned' );
		}

		if ( $spec['left'] > 0 && ( $rows[ $spec['left'] ]['language_id'] ?? null ) === $spec['language_id'] ) {
			return self::out( self::MOVED, 'rejoined' );
		}

		if ( md5( $row['content'] ) !== md5( $spec['old'] ) ) {
			return self::out( self::REPLAN, 'content' );
		}

		// Every guard holds and the bytes are the same: a lost record write, else nothing explains the zero rows.
		return 'content_zero' !== $state ? self::out( self::REPLAN, 'record' ) : self::out( self::ERROR, 'unexplained' );
	}

	/**
	 * After an unconfirmed COMMIT: true when the content and every record hold what was written, false when all hold
	 * what was read, null otherwise.
	 *
	 * @param array<string, mixed> $spec Rewrite.
	 * @phpstan-param Spec $spec
	 * @return bool|null
	 */
	private static function landed( array $spec ): ?bool {
		$rows = RefPageRead::page( [ $spec['id'] ] );

		if ( null === $rows || ! isset( $rows[ $spec['id'] ] ) ) {
			return null;
		}

		$hash   = md5( $rows[ $spec['id'] ]['content'] );
		$before = [];
		$after  = [];

		foreach ( array_merge( $spec['records'], $spec['confirm'] ) as $write ) {
			$slot = $write['post_id'] . '|' . $write['key'];

			// The first write of a slot says what was there before (null: no row).
			if ( ! array_key_exists( $slot, $before ) ) {
				$before[ $slot ] = 'insert' === $write['op'] ? null : $write['old'];
			}

			$after[ $slot ] = 'delete' === $write['op'] ? null : $write['new'];
		}

		$new = md5( $spec['new'] ) === $hash;
		$old = md5( $spec['old'] ) === $hash;

		foreach ( $after as $slot => $bytes ) {
			[ $post_id, $key ] = explode( '|', $slot, 2 );
			$read              = RefRecordStore::read( (int) $post_id, $key );

			if ( RefRecordStore::ERROR === $read['state'] ) {
				return null;
			}

			$now = RefRecordStore::ROW === $read['state'] ? $read['raw'] : null;
			$new = $new && $now === $bytes;
			$old = $old && $now === $before[ $slot ];
		}

		return $new ? true : ( $old ? false : null );
	}

	/**
	 * Drop the cached post and the cached meta of every record owner.
	 *
	 * @param array<string, mixed> $spec Rewrite.
	 * @phpstan-param Spec $spec
	 * @return void
	 */
	private static function clean( array $spec ): void {
		clean_post_cache( $spec['id'] );

		foreach ( array_unique( array_column( array_merge( $spec['records'], $spec['confirm'] ), 'post_id' ) ) as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
	}

	/**
	 * The rewrite checked and typed; null when any part is missing or of the wrong type.
	 *
	 * @param array<string, mixed> $c Input.
	 * @return Spec|null
	 */
	private static function spec( array $c ): ?array {
		$int = static fn( mixed $v ): int => is_int( $v ) && $v > 0 ? $v : 0;
		$str = static fn( mixed $v ): string => is_string( $v ) ? $v : '';

		$spec = [
			'id'          => $int( $c['id'] ?? null ),
			'type'        => $str( $c['type'] ?? null ),
			'status'      => $str( $c['status'] ?? null ),
			'language_id' => $int( $c['language_id'] ?? null ),
			'group_id'    => $int( $c['group_id'] ?? null ),
			'old'         => $str( $c['old'] ?? null ),
			'new'         => $str( $c['new'] ?? null ),
			'targets'     => [],
			'records'     => [],
			'confirm'     => [],
			'gone'        => $int( $c['gone'] ?? null ),
			'left'        => $int( $c['left'] ?? null ),
		];

		if ( 0 === $spec['id'] || '' === $spec['type'] || '' === $spec['status'] || 0 === $spec['language_id'] || 0 === $spec['group_id'] || ! is_string( $c['old'] ?? null ) || ! is_string( $c['new'] ?? null ) || $spec['old'] === $spec['new'] ) {
			return null;
		}

		foreach ( is_array( $c['targets'] ?? null ) ? $c['targets'] : [] as $t ) {
			$statuses = is_array( $t ) && is_array( $t['statuses'] ?? null ) ? array_values( array_filter( $t['statuses'], static fn( $s ): bool => is_string( $s ) && '' !== $s ) ) : [];
			$language = is_array( $t ) ? ( $t['language_id'] ?? null ) : null;
			$source   = is_array( $t ) ? ( $t['source'] ?? null ) : null;
			$target   = [
				'id'          => is_array( $t ) ? $int( $t['id'] ?? null ) : 0,
				'type'        => is_array( $t ) ? $str( $t['type'] ?? null ) : '',
				'statuses'    => $statuses,
				'language_id' => null === $language ? null : $int( $language ),
				'source'      => null === $source ? null : $int( $source ),
			];

			if ( 0 === $target['id'] || $target['id'] === $spec['id'] || '' === $target['type'] || [] === $statuses || 0 === $target['language_id'] || 0 === $target['source'] || ( null !== $target['source'] && null === $target['language_id'] ) ) {
				return null;
			}

			$spec['targets'][] = $target;
		}

		if ( [] === $spec['targets'] ) {
			return null;
		}

		foreach ( [ 'records', 'confirm' ] as $list ) {
			foreach ( is_array( $c[ $list ] ?? null ) ? $c[ $list ] : [] as $w ) {
				$write = is_array( $w ) ? self::write_spec( $w, 'confirm' === $list ) : null;

				if ( null === $write ) {
					return null;
				}

				$spec[ $list ][] = $write;
			}
		}

		return $spec;
	}

	/**
	 * One record write checked; null when malformed.
	 *
	 * @param array<mixed> $w       Input.
	 * @param bool         $confirm A confirm write (may name the row inserted by records).
	 * @return Write|null
	 */
	private static function write_spec( array $w, bool $confirm ): ?array {
		$op    = $w['op'] ?? null;
		$write = [
			'op'      => is_string( $op ) ? $op : '',
			'post_id' => is_int( $w['post_id'] ?? null ) ? $w['post_id'] : 0,
			'key'     => is_string( $w['key'] ?? null ) ? $w['key'] : '',
			'meta_id' => is_int( $w['meta_id'] ?? null ) ? $w['meta_id'] : 0,
			'old'     => is_string( $w['old'] ?? null ) ? $w['old'] : '',
			'new'     => is_string( $w['new'] ?? null ) ? $w['new'] : '',
		];

		if ( $write['post_id'] <= 0 || '' === $write['key'] || $write['meta_id'] < 0 || ! in_array( $write['op'], [ 'insert', 'replace', 'delete' ], true ) ) {
			return null;
		}

		$has_old = is_string( $w['old'] ?? null );
		$has_new = is_string( $w['new'] ?? null );

		switch ( $write['op'] ) {
			case 'insert':
				return $has_new ? $write : null;
			case 'replace':
				return $has_old && $has_new && ( $write['meta_id'] > 0 || $confirm ) ? $write : null;
			default:
				return $has_old && ( $write['meta_id'] > 0 || $confirm ) ? $write : null;
		}
	}

	/**
	 * An answer.
	 *
	 * @param string $outcome Outcome.
	 * @param string $cause   Cause.
	 * @return array{outcome: string, cause: string}
	 */
	private static function out( string $outcome, string $cause ): array {
		return [
			'outcome' => $outcome,
			'cause'   => $cause,
		];
	}
}
