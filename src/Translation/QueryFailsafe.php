<?php
/**
 * Unfiltered rerun of a post query whose language filter failed on a missing PerfLocale table or column.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Schema;
use PerfLocale\Util\DbErrorCode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cold path of PostQueryFilter::set_found_posts(), loaded only when a query came back empty after a logged error.
 *
 * @internal
 */
final class QueryFailsafe {

	/**
	 * Blogs whose shutdown bump is registered this request.
	 *
	 * @var array<int, true>
	 */
	private static array $shutdown_blogs = [];

	/**
	 * Run the query once more without the language filter when its own SQL failed on a missing PerfLocale table or
	 * column. Later queries keep the filter; any other error, a strict (picker) query or a rerun keeps the failed result.
	 *
	 * @param \WP_Query           $query The query whose result is empty.
	 * @param array<int|\WP_Post> $posts Its (empty) result.
	 * @return array<int|\WP_Post>
	 */
	public static function retry( \WP_Query $query, array $posts ): array {
		if ( $query->get( 'perflocale_strict_language' ) || isset( $query->query_vars['perflocale_failsafe'] ) || ! str_contains( (string) $query->request, PostQueryFilter::LANGUAGE_ALIAS ) || ! self::failed( (string) $query->request ) ) {
			return $posts;
		}

		// Core cached the failed empty answer under the filtered SQL: a new posts generation retires it.
		wp_cache_set_posts_last_changed();
		self::retire_at_shutdown();

		// An object: no request argument can set it.
		$query->query_vars['perflocale_failsafe'] = new self();

		try {
			return $query->get_posts();
		} finally {
			unset( $query->query_vars['perflocale_failsafe'] );
		}
	}

	/**
	 * Bump this blog's posts generation again at shutdown: fields=ids / id=>parent queries return before the_posts, so
	 * their failed empty answers, cached during this request, are only retired then.
	 *
	 * @return void
	 */
	private static function retire_at_shutdown(): void {
		$blog = get_current_blog_id();

		if ( isset( self::$shutdown_blogs[ $blog ] ) ) {
			return;
		}

		self::$shutdown_blogs[ $blog ] = true;

		add_action(
			'shutdown',
			static function () use ( $blog ): void {
				$switch = get_current_blog_id() !== $blog;

				if ( $switch ) {
					switch_to_blog( $blog );
				}

				wp_cache_set_posts_last_changed();

				if ( $switch ) {
					restore_current_blog();
				}
			}
		);
	}

	/**
	 * Whether this SQL fails now on a missing PerfLocale table or column. The log only picks candidates (a later query
	 * clears $wpdb->last_error); its entry may be an earlier run's, repaired since, so the SQL runs once more as proof.
	 *
	 * @param string $request The query's SQL, as WP_Query holds it.
	 * @return bool
	 */
	private static function failed( string $request ): bool {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$log = $GLOBALS['EZSQL_ERROR'] ?? [];

		if ( ! is_array( $log ) ) {
			return false;
		}

		// A prepared request keeps wpdb's placeholder escape; wpdb runs and logs it with % restored.
		$sql = (string) $wpdb->remove_placeholder_escape( $request );

		for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
			$entry = $log[ $i ] ?? null;

			if ( is_array( $entry ) && ( $entry['query'] ?? null ) === $sql ) {
				if ( ! self::names_ours( is_string( $entry['error_str'] ?? null ) ? $entry['error_str'] : '' ) ) {
					return false;
				}

				// Through query(), so the same filters (and escape removal) apply as to the failed run.
				$quiet = $wpdb->suppress_errors();
				$wpdb->query( $request ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WP_Query's own prepared SQL, rerun as is.
				$wpdb->suppress_errors( $quiet );

				return self::names_ours( (string) $wpdb->last_error );
			}
		}

		return false;
	}

	/**
	 * Whether a missing-table or missing-column error names a table or alias of the language filter, in the driver's
	 * own message (the SQLite integration's HTML also quotes the query, which always names them).
	 *
	 * @param string $error The database error.
	 * @return bool
	 */
	private static function names_ours( string $error ): bool {
		if ( ! in_array( DbErrorCode::of( $error ), [ 'missing_table', 'missing_column' ], true ) ) {
			return false;
		}

		$names = preg_quote( Schema::table( 'translation_links' ), '~' ) . '|' . preg_quote( Schema::table( 'translation_groups' ), '~' );
		$alias = preg_quote( PostQueryFilter::LANGUAGE_ALIAS, '~' );

		return 1 === preg_match( "~(?<![\\w\$])(?:(?:{$names})(?![\\w\$])|{$alias}(?:_g)?\\.)~", DbErrorCode::message( $error ) );
	}
}
