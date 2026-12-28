<?php
/**
 * Site Health test: published content without a published version in a language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\SiteHealth;

use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Plugin;
use PerfLocale\Settings;
use PerfLocale\Translation\UrlLanguageServe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts, per active language, the published translatable content a visitor reaches there only as a fallback. Loaded by
 * Site Health and the Settings screen only; the screen shows the stored result and never counts.
 *
 * @since 1.0.8
 */
final class FallbackPages {

	/**
	 * Admin-language names by counts key, for this request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $labels = null;

	/**
	 * Test ID.
	 */
	public const ID = 'perflocale_fallback_pages';

	/**
	 * Stored result {at, key, counts} (non-autoloaded option); a visibility change or a settings save deletes it.
	 */
	public const OPTION = 'perflocale_fallback_counts';

	/**
	 * The Translations screen's status filter value that lists these items.
	 */
	public const STATUS_FILTER = 'no_published';

	/**
	 * Seconds a stored result is used.
	 */
	private const TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Admin-ajax endpoint of the Status screen, with core's Site Health nonce and capability.
	 *
	 * @return void
	 */
	public static function ajax(): void {
		check_ajax_referer( 'health-check-site-status' );

		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}

		wp_send_json_success( self::test() );
	}

	/**
	 * Run the test.
	 *
	 * @return array<string, mixed>
	 */
	public static function test(): array {
		$result  = self::counts( true );
		$counts  = $result['counts'];
		$terms   = $result['terms'];
		$unknown = in_array( null, $counts, true ) || in_array( null, $terms, true );
		$total   = array_sum( array_map( 'intval', $counts ) ) + array_sum( array_map( 'intval', $terms ) );
		$action  = self::settings()?->get_missing_translation_action() ?? 'show_default';

		$slugs = self::slugs_by_name();
		$items = '';
		foreach ( $counts as $name => $n ) {
			$text   = esc_html( self::line( (string) $name, $n ) );
			$slug   = $slugs[ (string) $name ] ?? '';
			$items .= '<li>' . ( null !== $n && $n > 0 && '' !== $slug ? '<a href="' . esc_url( self::list_url( $slug ) ) . '">' . $text . '</a>' : $text ) . '</li>';
		}

		foreach ( $terms as $name => $n ) {
			$items .= '<li>' . esc_html( self::term_line( (string) $name, $n ) ) . '</li>';
		}

		$desc = '<p>' . esc_html__( 'Visitors and search engines reach this content in these languages only as a fallback (the original, or what the Missing Translation setting does).', 'perflocale' ) . '</p>'
			. ( $items !== '' ? '<ul>' . $items . '</ul>' : '' );

		if ( $total > 0 && $action === 'show_default' ) {
			$desc .= '<p>' . esc_html__( 'These addresses show the original and can be indexed. To keep them out of search results until they are translated, choose "not indexed (noindex)" under Missing Translation.', 'perflocale' ) . '</p>';
		}

		return [
			'label'       => $unknown
				? __( 'Untranslated content could not be counted', 'perflocale' )
				: ( $total > 0 ? __( 'Some content has no published translation in a language', 'perflocale' ) : __( 'All published content has a published version in every language', 'perflocale' ) ),
			'status'      => $unknown || $total > 0 ? 'recommended' : 'good',
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => $desc,
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=url-routing' ) ) . '">' . esc_html__( 'Missing Translation setting', 'perflocale' ) . '</a></p>',
			'test'        => self::ID,
		];
	}

	/**
	 * The line under the Missing Translation setting: the stored count, never a new one.
	 *
	 * @return void
	 */
	public static function setting_line(): void {
		$result = self::counts( false );

		if ( $result['at'] === 0 ) {
			echo '<p class="description">' . esc_html__( 'Published content without a published version in a language: counted on Tools > Site Health.', 'perflocale' ) . '</p>';

			return;
		}

		$parts = [];
		foreach ( $result['counts'] as $name => $n ) {
			$parts[] = self::line( (string) $name, $n );
		}

		foreach ( $result['terms'] as $name => $n ) {
			$parts[] = self::term_line( (string) $name, $n );
		}

		$date = get_option( 'date_format' );
		$time = get_option( 'time_format' );
		$when = wp_date( ( is_string( $date ) ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) ? $time : 'H:i' ), $result['at'] );

		/* translators: 1: list of "Published content without a published version in <language>: <n>" items, 2: date and time. */
		echo '<p class="description">' . esc_html( sprintf( __( '%1$s (counted %2$s on Tools > Site Health).', 'perflocale' ), implode( '; ', $parts ), is_string( $when ) ? $when : '' ) ) . '</p>';
	}

	/**
	 * One language's count as text.
	 *
	 * @param string   $name Language name.
	 * @param int|null $n    Count, null when it could not be read.
	 * @return string
	 */
	private static function line( string $name, ?int $n ): string {
		$name = self::shown_name( $name );

		return null === $n
			/* translators: %s: language name. */
			? sprintf( __( 'Published content without a published version in %s: unknown (the count failed)', 'perflocale' ), $name )
			/* translators: 1: language name, 2: number of items. */
			: sprintf( __( 'Published content without a published version in %1$s: %2$d', 'perflocale' ), $name, $n );
	}

	/**
	 * The Translations screen listing one language's items (the same query as its count).
	 *
	 * @param string $slug Language slug.
	 * @return string
	 */
	public static function list_url( string $slug ): string {
		return add_query_arg(
			[
				'page'            => 'perflocale-translations',
				'perflocale_lang' => $slug,
				'status_filter'   => self::STATUS_FILTER,
			],
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Active language slugs keyed by the name the counts use.
	 *
	 * @return array<string, string>
	 */
	private static function slugs_by_name(): array {
		if ( ! Schema::tables_exist() ) {
			return [];
		}

		$out = [];

		foreach ( ( new LanguageRepository( Plugin::get_instance()->cache() ) )->get_active() as $lang ) {
			$slug = isset( $lang->slug ) && is_string( $lang->slug ) ? $lang->slug : '';
			$out[ self::name_of( $lang ) ] = $slug;
		}

		return $out;
	}

	/**
	 * A counts key as the name in the admin's language; the key for a language no longer active. Keys stay the stored
	 * names: the counts are stored once and read by admins in other languages.
	 *
	 * @param string $key Counts key.
	 * @return string
	 */
	private static function shown_name( string $key ): string {
		if ( null === self::$labels ) {
			self::$labels = [];

			foreach ( Schema::tables_exist() ? ( new LanguageRepository( Plugin::get_instance()->cache() ) )->get_active() : [] as $lang ) {
				self::$labels[ self::name_of( $lang ) ] = \PerfLocale\Admin\LanguageLabel::get( $lang );
			}
		}

		return self::$labels[ $key ] ?? $key;
	}

	/**
	 * A language's name as the counts key it.
	 *
	 * @param object $lang Language row.
	 * @return string
	 */
	private static function name_of( object $lang ): string {
		$id = isset( $lang->id ) && is_numeric( $lang->id ) ? (int) $lang->id : 0;

		return isset( $lang->name ) && is_string( $lang->name ) && $lang->name !== '' ? $lang->name : ( isset( $lang->slug ) && is_string( $lang->slug ) ? $lang->slug : (string) $id );
	}

	/**
	 * One post ID per counted item of a language, for the Translations screen: the rows its count counts.
	 *
	 * @param int $language_id Language.
	 * @return list<int>|null Null when the language is not active, nothing is translatable or the query failed.
	 */
	public static function item_ids( int $language_id ): ?array {
		$query = self::query_for( $language_id );

		if ( null === $query ) {
			return null;
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by items_sql().
		$ids = $wpdb->get_col( $query );

		return '' !== $wpdb->last_error ? null : array_values( array_map( static fn ( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ) );
	}

	/**
	 * The prepared items query of one active language, or null.
	 *
	 * @param int $language_id Language.
	 * @return string|null
	 */
	private static function query_for( int $language_id ): ?string {
		$settings = self::settings();

		if ( ! $settings instanceof Settings || ! Schema::tables_exist() ) {
			return null;
		}

		$repo   = new LanguageRepository( Plugin::get_instance()->cache() );
		$active = array_map( static fn ( $l ): int => isset( $l->id ) && is_numeric( $l->id ) ? (int) $l->id : 0, $repo->get_active() );
		$types  = self::types( $settings );

		if ( $types === [] || ! in_array( $language_id, $active, true ) ) {
			return null;
		}

		$default    = $repo->get_default();
		$default_id = $default !== null && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		return self::items_sql( $language_id, $default_id, $types, self::wc_page_ids() );
	}

	/**
	 * Post types that count: a variation is translated with its product and never has a link of its own.
	 *
	 * @param Settings $settings Settings.
	 * @return list<string>
	 */
	private static function types( Settings $settings ): array {
		return array_values(
			array_filter(
				$settings->get_translatable_post_types(),
				static fn( mixed $type ): bool => '' !== \PerfLocale\Util\Scalar::str( $type ) && ! \PerfLocale\BootstrapWrites::inherits_parent_language( \PerfLocale\Util\Scalar::str( $type ) )
			)
		);
	}

	/**
	 * One language's term count as text.
	 *
	 * @param string   $name Language name.
	 * @param int|null $n    Count, null when it could not be read.
	 * @return string
	 */
	private static function term_line( string $name, ?int $n ): string {
		return null === $n
			/* translators: %s: language name. */
			? sprintf( __( 'Categories, tags and other terms without a version in %s: unknown (the count failed)', 'perflocale' ), $name )
			/* translators: 1: language name, 2: number of terms. */
			: sprintf( __( 'Categories, tags and other terms without a version in %1$s: %2$d', 'perflocale' ), $name, $n );
	}

	/**
	 * Counts by language name, from the stored result when it still matches the settings.
	 *
	 * @param bool $compute Count when nothing usable is stored (Site Health); false only reads.
	 * @return array{at: int, counts: array<string, int|null>, terms: array<string, int|null>}
	 */
	private static function counts( bool $compute ): array {
		$settings = self::settings();
		$none     = [
			'at'     => 0,
			'counts' => [],
			'terms'  => [],
		];

		if ( ! $settings instanceof Settings || ! Schema::tables_exist() ) {
			return $none;
		}

		$languages = ( new LanguageRepository( Plugin::get_instance()->cache() ) )->get_active();
		$types     = self::types( $settings );
		$taxes     = array_values( array_filter( $settings->get_translatable_taxonomies(), 'is_string' ) );
		$wc_ids    = self::wc_page_ids();
		$key       = md5( (string) wp_json_encode( [ $types, $wc_ids, wp_list_pluck( $languages, 'id' ), $taxes ] ) );
		$stored    = get_option( self::OPTION );

		$at = is_array( $stored ) && is_int( $stored['at'] ?? null ) ? $stored['at'] : 0;

		if ( is_array( $stored ) && ( $stored['key'] ?? '' ) === $key && is_array( $stored['counts'] ?? null ) && is_array( $stored['terms'] ?? null ) && $at > time() - self::TTL ) {
			$counts = [];
			$terms  = [];

			foreach ( $stored['counts'] as $name => $n ) {
				$counts[ (string) $name ] = is_int( $n ) ? $n : null;
			}

			foreach ( $stored['terms'] as $name => $n ) {
				$terms[ (string) $name ] = is_int( $n ) ? $n : null;
			}

			return [
				'at'     => $at,
				'counts' => $counts,
				'terms'  => $terms,
			];
		}

		if ( ! $compute || ( $types === [] && $taxes === [] ) || count( $languages ) < 2 ) {
			return $none;
		}

		$default = ( new LanguageRepository( Plugin::get_instance()->cache() ) )->get_default();
		$counts  = [];
		$terms   = [];

		$default_id = $default !== null && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		foreach ( $languages as $lang ) {
			$id   = isset( $lang->id ) && is_numeric( $lang->id ) ? (int) $lang->id : 0;
			$name = self::name_of( $lang );

			// A failed read is unknown, never 0: the setting must not look safe because a query failed.
			$counts[ $name ] = $types === [] ? 0 : self::count_items( self::items_sql( $id, $default_id, $types, $wc_ids ) );

			if ( $taxes !== [] ) {
				$terms[ $name ] = self::count_term_groups( $id, $taxes );
			}
		}

		$result = [
			'at'     => time(),
			'key'    => $key,
			'counts' => $counts,
			'terms'  => $terms,
		];

		// A failed count is not stored: the next run tries again.
		if ( ! in_array( null, $counts, true ) && ! in_array( null, $terms, true ) ) {
			update_option( self::OPTION, $result, false );
		}

		return [
			'at'     => $result['at'],
			'counts' => $counts,
			'terms'  => $terms,
		];
	}

	/**
	 * One post ID per item a visitor reaches in a language only as a fallback: each translation group with a published
	 * member of a translatable type and no published member in it (its default-language member when published, else its
	 * lowest), plus, for any language but the default, each published post of those types with no language.
	 *
	 * @param int          $language_id Language.
	 * @param int          $default_id  Default language (0 = none).
	 * @param list<string> $types       Translatable post types.
	 * @param list<int>    $wc_ids      WooCommerce system pages (served in the URL's language, never a fallback).
	 * @return string|null Prepared SQL, null without a database.
	 */
	private static function items_sql( int $language_id, int $default_id, array $types, array $wc_ids ): ?string {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$links  = Schema::table( 'translation_links' );
		$groups = Schema::table( 'translation_groups' );
		$in     = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$wc_in  = implode( ', ', array_fill( 0, count( $wc_ids ), '%d' ) );
		$wc_g   = $wc_ids === [] ? '' : " AND NOT EXISTS ( SELECT 1 FROM %i fbwc WHERE fbwc.group_id = s.group_id AND fbwc.object_id IN ( $wc_in ) )";
		$wc_p   = $wc_ids === [] ? '' : " AND p.ID NOT IN ( $wc_in )";
		$args   = array_merge( [ $default_id, $links, $groups, $wpdb->posts ], $types, [ $links, $wpdb->posts, $language_id ], $wc_ids === [] ? [] : array_merge( [ $links ], $wc_ids ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in, $wc_g and $wc_p hold only placeholders.
		$sql = "SELECT COALESCE( MIN( CASE WHEN s.language_id = %d THEN s.object_id END ), MIN( s.object_id ) ) AS id FROM %i s
			INNER JOIN %i g ON g.id = s.group_id AND g.type = 'post'
			INNER JOIN %i p ON p.ID = s.object_id
			WHERE s.type = 'post' AND p.post_status = 'publish' AND p.post_type IN ( $in )
			AND NOT EXISTS ( SELECT 1 FROM %i fbtgt INNER JOIN %i q ON q.ID = fbtgt.object_id
				WHERE fbtgt.group_id = s.group_id AND fbtgt.language_id = %d AND q.post_status = 'publish' )$wc_g
			GROUP BY s.group_id";

		if ( $language_id !== $default_id ) {
			$sql .= " UNION ALL SELECT p.ID AS id FROM %i p
				WHERE p.post_status = 'publish' AND p.post_type IN ( $in )
				AND NOT EXISTS ( SELECT 1 FROM %i fbtgt INNER JOIN %i g ON g.id = fbtgt.group_id AND g.type = 'post'
					WHERE fbtgt.type = 'post' AND fbtgt.object_id = p.ID )$wc_p";
			$args = array_merge( $args, [ $wpdb->posts ], $types, [ $links, $groups ], $wc_ids );
		}
		// phpcs:enable

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $sql is built above from literals and placeholders.
		$prepared = $wpdb->prepare( $sql, $args );

		return is_string( $prepared ) && '' !== $prepared ? $prepared : null;
	}

	/**
	 * Term groups of translatable taxonomies with no existing member in one language (unlinked terms are shared).
	 *
	 * @param int          $language_id Language.
	 * @param list<string> $taxonomies  Translatable taxonomies.
	 * @return int|null Null when the query failed.
	 */
	private static function count_term_groups( int $language_id, array $taxonomies ): ?int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$links = Schema::table( 'translation_links' );
		$in    = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		$args  = array_merge( [ $links, Schema::table( 'translation_groups' ), $wpdb->term_taxonomy ], $taxonomies, [ $links, $wpdb->term_taxonomy, $language_id ] );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only placeholders.
		$sql = "SELECT COUNT(DISTINCT s.group_id) FROM %i s
			INNER JOIN %i g ON g.id = s.group_id AND g.type = 'term'
			INNER JOIN %i tt ON tt.term_id = s.object_id
			WHERE s.type = 'term' AND tt.taxonomy IN ( $in )
			AND NOT EXISTS ( SELECT 1 FROM %i fbtgt INNER JOIN %i tq ON tq.term_id = fbtgt.object_id
				WHERE fbtgt.group_id = s.group_id AND fbtgt.language_id = %d )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built above from literals and placeholders.
		$n = $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
		// phpcs:enable

		return ( $wpdb->last_error !== '' || ! is_numeric( $n ) ) ? null : (int) $n;
	}

	/**
	 * How many rows an items query returns.
	 *
	 * @param string|null $items Prepared items_sql().
	 * @return int|null Null when the query failed.
	 */
	private static function count_items( ?string $items ): ?int {
		global $wpdb;

		if ( null === $items || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A prepared query wrapped in a count.
		$n = $wpdb->get_var( 'SELECT COUNT(*) FROM ( ' . $items . ' ) fbitems' );

		return ( $wpdb->last_error !== '' || ! is_numeric( $n ) ) ? null : (int) $n;
	}

	/**
	 * WooCommerce cart, checkout, account and terms page IDs, as stored.
	 *
	 * @return list<int>
	 */
	private static function wc_page_ids(): array {
		if ( ! function_exists( 'WC' ) ) {
			return [];
		}

		$ids = [];
		foreach ( UrlLanguageServe::WC_PAGES as $option ) {
			$value = get_option( $option );

			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$ids[] = (int) $value;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The settings service.
	 *
	 * @return Settings|null
	 */
	private static function settings(): ?Settings {
		$settings = Plugin::get_instance()->get( 'settings' );

		return $settings instanceof Settings ? $settings : null;
	}
}
