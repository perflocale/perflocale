<?php
/**
 * How long finished jobs are kept, and the Jobs page's paged lists of them.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

use PerfLocale\Database\Schema;
use PerfLocale\Util\FilterCount;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retention of finished job rows (the daily GC and the Jobs page text) and one page of them, newest first.
 * Loaded only by the GC and the Jobs page.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class JobHistory {

	/**
	 * Default rows per page, as core's list tables.
	 */
	public const PER_PAGE = 20;

	/**
	 * Seconds complete and canceled rows are kept: 1 hour to a year, or 0 (kept until deleted).
	 *
	 * @return int
	 */
	public static function history_ttl(): int {
		/**
		 * Seconds the daily GC keeps complete and canceled jobs. 0 keeps them until someone deletes them (an export's
		 * file still goes after a day); other values are clamped to 1 hour .. 1 year; a value that is not a whole
		 * number of 0 or more keeps the default.
		 *
		 * @hook perflocale/jobs/history_ttl
		 * @since 1.0.8.3
		 * @param int $seconds Default DAY_IN_SECONDS.
		 */
		return self::bounded( FilterCount::clamp( apply_filters( 'perflocale/jobs/history_ttl', JobState::HISTORY_TTL ), JobState::HISTORY_TTL, true ), HOUR_IN_SECONDS );
	}

	/**
	 * Seconds failed rows are kept: 1 day to a year, so a failure is never gone before anyone can see it; or 0 (kept
	 * until deleted).
	 *
	 * @return int
	 */
	public static function failed_ttl(): int {
		/**
		 * Seconds the daily GC keeps failed jobs. 0 keeps them until someone deletes them (an export or XLIFF file still
		 * goes after 7 days); other values are clamped to 1 day .. 1 year; a value that is not a whole number of 0 or
		 * more keeps the default.
		 *
		 * @hook perflocale/jobs/failed_ttl
		 * @since 1.0.8.3
		 * @param int $seconds Default 7 * DAY_IN_SECONDS.
		 */
		return self::bounded( FilterCount::clamp( apply_filters( 'perflocale/jobs/failed_ttl', JobState::FAILED_TTL ), JobState::FAILED_TTL, true ), DAY_IN_SECONDS );
	}

	/**
	 * A clamped retention within its floor and a year; 0 (kept until deleted) stays 0.
	 *
	 * @param int $seconds Clamped filter answer.
	 * @param int $floor   Shortest retention.
	 * @return int
	 */
	private static function bounded( int $seconds, int $floor ): int {
		return 0 === $seconds ? 0 : max( $floor, min( YEAR_IN_SECONDS, $seconds ) );
	}

	/**
	 * One page of jobs in the given statuses, newest first: a COUNT and a LIMIT/OFFSET range on `status_updated`, then
	 * the summary rows of that page. A user without the supervisor capability is limited to their own jobs in SQL;
	 * callers still pass the rows through JobAccess::visible().
	 *
	 * @param array<int, string> $statuses Terminal statuses.
	 * @param int                $paged    Requested page; out of range clamps to the first or last page.
	 * @param int                $per_page Rows per page (the Screen Options value); below 1 reads 1.
	 * @return array{rows: array<string, array<string, mixed>>, total: int, pages: int, paged: int}|null Null when a read fails.
	 */
	public static function page( array $statuses, int $paged, int $per_page = self::PER_PAGE ): ?array {
		global $wpdb;

		$per_page = max( 1, $per_page );
		$scope    = self::scope( array_values( array_intersect( $statuses, [ 'complete', 'canceled', 'failed' ] ) ), true );

		if ( null === $scope || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		[ $where, $args ] = $scope;
		$table            = Schema::table( 'jobs' );

		// $where holds only placeholders and fixed SQL; $table is bound via %i.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $table, ...$args ) );

		if ( JobState::last_read_failed() || ! is_numeric( $total ) ) {
			return null;
		}

		$total = (int) $total;
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$paged = min( max( 1, $paged ), $pages );

		if ( 0 === $total ) {
			return [
				'rows'  => [],
				'total' => 0,
				'pages' => 1,
				'paged' => 1,
			];
		}

		// phpcs:enable
		$rows = self::summaries( $statuses, $where, $args, $per_page, ( $paged - 1 ) * $per_page );

		return null === $rows ? null : [
			'rows'  => $rows,
			'total' => $total,
			'pages' => $pages,
			'paged' => $paged,
		];
	}

	/**
	 * The newest jobs in the given statuses, however many newer ones of another status there are.
	 *
	 * @param array<int, string> $statuses Statuses.
	 * @param int                $limit    Rows at most.
	 * @param bool               $own      Limit a user without the supervisor capability to their own jobs; false for a
	 *                                     value every user shares, which the reader filters.
	 * @return array<string, array<string, mixed>>|null Summary rows by id; null when a read fails.
	 */
	public static function newest( array $statuses, int $limit, bool $own = true ): ?array {
		$scope = self::scope( array_values( $statuses ), $own );

		return null === $scope ? null : self::summaries( $statuses, $scope[0], $scope[1], max( 1, $limit ), 0 );
	}

	/**
	 * The WHERE of a job list and its values.
	 *
	 * @param list<string> $statuses Statuses.
	 * @param bool         $own      As in newest().
	 * @return array{0: literal-string, 1: list<int|string>}|null Null without a status.
	 */
	private static function scope( array $statuses, bool $own ): ?array {
		if ( [] === $statuses ) {
			return null;
		}

		$where = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';

		return $own && ! current_user_can( JobAccess::SUPERVISOR_CAPABILITY )
			? [ $where . ' AND created_by = %d', [ ...$statuses, (int) get_current_user_id() ] ]
			: [ $where, $statuses ];
	}

	/**
	 * The summary rows of a scope(), newest first: the ids on the `status_updated` range, then their rows. A job that
	 * left those statuses between the two reads (Retry in another tab) is left out.
	 *
	 * @param array<int, string> $statuses The scope's statuses.
	 * @param literal-string     $where    scope() WHERE.
	 * @param list<int|string> $args   Its values.
	 * @param int              $limit  LIMIT.
	 * @param int              $offset OFFSET.
	 * @return array<string, array<string, mixed>>|null Null when a read fails.
	 */
	private static function summaries( array $statuses, string $where, array $args, int $limit, int $offset ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// $where holds only placeholders and fixed SQL; the table is bound via %i.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT uuid FROM %i WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",
				Schema::table( 'jobs' ),
				...array_merge( $args, [ $limit, $offset ] )
			)
		);
		// phpcs:enable

		if ( JobState::last_read_failed() ) {
			return null;
		}

		// The summary read caps at active_index_max() (10 or more), so a page is read in chunks of that size.
		$ids  = array_values( array_filter( $ids, 'is_string' ) );
		$read = [];

		foreach ( array_chunk( $ids, max( 1, JobState::active_index_max() ) ) as $chunk ) {
			$read += JobState::list_active_summary( $chunk );

			if ( JobState::last_read_failed() ) {
				return null;
			}
		}

		$rows = [];

		foreach ( $ids as $id ) {
			if ( isset( $read[ $id ] ) && in_array( $read[ $id ]['status'] ?? '', $statuses, true ) ) {
				$rows[ $id ] = $read[ $id ];
			}
		}

		return $rows;
	}
}
