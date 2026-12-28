<?php
/**
 * Shared pieces of the redesigned admin pages.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Escaped HTML for the cards, pills, chips, action column, progress bar and notices (styles in admin-ui.css).
 */
final class Ui {

	/** Pill tones: blue review, yellow outdated, red stopped, grey missing, green done. */
	public const TONES = [ 'review', 'outdated', 'stopped', 'missing', 'done' ];

	/**
	 * The admin URL of a PerfLocale page.
	 *
	 * @param string               $page Page slug.
	 * @param array<string, mixed> $args More query args.
	 * @return string
	 */
	public static function page_url( string $page, array $args = [] ): string {
		return add_query_arg( [ 'page' => $page ] + $args, admin_url( 'admin.php' ) );
	}

	/** The capability of each PerfLocale page (AdminController::register_menu()). */
	private const PAGE_CAPS = [
		'perflocale'              => 'perflocale_translate',
		'perflocale-languages'    => 'perflocale_manage_languages',
		'perflocale-translations' => 'perflocale_translate',
		'perflocale-strings'      => 'perflocale_manage_translations',
		'perflocale-jobs'         => 'perflocale_translate',
		'perflocale-settings'     => 'manage_options',
	];

	/**
	 * page_url() for a user who may open the page, '' for anyone else: a link nobody can follow is text.
	 *
	 * @param string               $page Page slug.
	 * @param array<string, mixed> $args More query args.
	 * @return string
	 */
	public static function open_url( string $page, array $args = [] ): string {
		return current_user_can( self::PAGE_CAPS[ $page ] ?? 'manage_options' ) ? self::page_url( $page, $args ) : '';
	}

	/**
	 * A link, or its text alone without a URL.
	 *
	 * @param string $url     URL, or ''.
	 * @param string $html    Escaped content.
	 * @param string $classes Link classes, or ''.
	 * @return string
	 */
	public static function link( string $url, string $html, string $classes = '' ): string {
		$class = '' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '';

		return '' !== $url ? '<a' . $class . ' href="' . esc_url( $url ) . '">' . $html . '</a>' : ( '' !== $class ? '<span' . $class . '>' . $html . '</span>' : $html );
	}

	/**
	 * "N published but outdated", '' for none.
	 *
	 * @param int $count Published translations marked Outdated.
	 * @return string Plain text.
	 */
	public static function live_outdated( int $count ): string {
		/* translators: %s: number of published translations marked Outdated */
		return $count > 0 ? sprintf( _n( '%s published but outdated', '%s published but outdated', $count, 'perflocale' ), number_format_i18n( $count ) ) : '';
	}

	/**
	 * Whether every outdated translation is published: both numbers then count the same list, so one is shown.
	 *
	 * @param array<mixed> $counts Row with `needs_update` and `published_outdated`.
	 * @return bool
	 */
	public static function all_live( array $counts ): bool {
		$outdated = self::int_of( $counts, 'needs_update' );

		return $outdated > 0 && self::int_of( $counts, 'published_outdated' ) === $outdated;
	}

	/**
	 * The list of exactly the translations a number counts, '' for who may not open it.
	 *
	 * @param string $lang_slug Language slug.
	 * @param string $status    Status of TranslationLinkRepository::counted_sql().
	 * @param string $post_type Post type, or '' for all.
	 * @return string URL.
	 */
	public static function counted_url( string $lang_slug, string $status, string $post_type = '' ): string {
		return self::open_url(
			'perflocale-translations',
			( '' !== $post_type ? [ 'post_type_filter' => $post_type ] : [] ) + [
				'perflocale_lang' => $lang_slug,
				'status_filter'   => $status,
				'source_status'   => 'publish',
			]
		);
	}

	/**
	 * A number's text linked to its list; a zero is text.
	 *
	 * @param int    $count     The number.
	 * @param string $text      Plain text with the number.
	 * @param string $lang_slug Language slug.
	 * @param string $status    Status of counted_url().
	 * @return string Escaped markup.
	 */
	public static function counted_link( int $count, string $text, string $lang_slug, string $status ): string {
		return self::link( $count > 0 ? self::counted_url( $lang_slug, $status ) : '', esc_html( $text ) );
	}

	/**
	 * "N published but outdated" linked to those translations, '' for none.
	 *
	 * @param int    $count     Published translations marked Outdated.
	 * @param string $lang_slug Language slug.
	 * @return string Escaped markup.
	 */
	public static function live_outdated_link( int $count, string $lang_slug ): string {
		return $count > 0 ? self::counted_link( $count, self::live_outdated( $count ), $lang_slug, 'published_outdated' ) : '';
	}

	/**
	 * The title of the "Needs attention" card on every screen that has one.
	 *
	 * @return string
	 */
	public static function needs_title(): string {
		return __( 'Needs attention', 'perflocale' );
	}

	/**
	 * Page title, summary line and the header end marker core moves notices after.
	 *
	 * @param string $title   Title.
	 * @param string $summary Summary line, or ''.
	 * @return string
	 */
	public static function header( string $title, string $summary = '' ): string {
		$html = '<div class="perflocale-ui-head"><h1>' . esc_html( $title ) . '</h1>';

		if ( '' !== $summary ) {
			$html .= '<p class="perflocale-ui-summary">' . esc_html( $summary ) . '</p>';
		}

		return $html . '</div><hr class="wp-header-end">';
	}

	/**
	 * Opens a card section; close with card_close().
	 *
	 * @param string $title Heading, or '' for none.
	 * @param string $id    Heading id for aria-labelledby, or ''.
	 * @param string $extra Extra classes.
	 * @return string
	 */
	public static function card_open( string $title, string $id = '', string $extra = '' ): string {
		$classes = trim( 'perflocale-ui-card ' . $extra );

		if ( '' === $title ) {
			return '<section class="' . esc_attr( $classes ) . '">';
		}

		$labelled = '' !== $id ? ' aria-labelledby="' . esc_attr( $id ) . '"' : '';
		$h_id     = '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '';

		return '<section class="' . esc_attr( $classes ) . '"' . $labelled . '><h2 class="perflocale-ui-card__title"' . $h_id . '>' . esc_html( $title ) . '</h2>';
	}

	/**
	 * Closes a card.
	 *
	 * @return string
	 */
	public static function card_close(): string {
		return '</section>';
	}

	/**
	 * Status pill.
	 *
	 * @param string $tone  One of TONES; anything else renders grey.
	 * @param string $label Text.
	 * @return string
	 */
	public static function pill( string $tone, string $label ): string {
		$tone = in_array( $tone, self::TONES, true ) ? $tone : 'missing';

		return '<span class="perflocale-ui-pill perflocale-ui-pill--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * A "Needs attention" card: one row per item, or "All clear" when there is none. Everything is escaped here but `html`.
	 *
	 * Row keys: tone (TONES), count (int, shown in the pill) or pill (pill text), text (the sentence), url and link
	 * (optional link), extra (optional muted text), html (optional markup the caller built and escaped, such as the Jobs
	 * page's own buttons; never text from a request or the database).
	 *
	 * @param string                           $title Card heading.
	 * @param array<int, array<string, mixed>> $rows  Rows.
	 * @param string                           $id    Heading id, or ''.
	 * @param string                           $extra Extra card classes.
	 * @param string                           $foot  Escaped markup after the rows, such as page links.
	 * @return string
	 */
	public static function needs_list( string $title, array $rows, string $id = '', string $extra = '', string $foot = '' ): string {
		$html = self::card_open( $title, $id, $extra );

		if ( [] === $rows ) {
			$html .= '<div class="perflocale-ui-row">' . self::pill( 'done', __( 'All clear', 'perflocale' ) ) . '<div class="perflocale-ui-row__text">' . esc_html__( 'Nothing needs you right now.', 'perflocale' ) . '</div></div>';
		}

		return $html . implode( '', array_map( self::needs_row( ... ), $rows ) ) . $foot . self::card_close();
	}

	/**
	 * One row of needs_list().
	 *
	 * @param array<string, mixed> $row Row, with the keys needs_list() names.
	 * @return string
	 */
	public static function needs_row( array $row ): string {
		$pill  = isset( $row['count'] ) ? number_format_i18n( self::int_of( $row, 'count' ) ) : self::str_of( $row, 'pill' );
		$meta  = self::str_of( $row, 'extra_html' );
		$meta  = '' !== $meta ? $meta : esc_html( self::str_of( $row, 'extra' ) );
		$when  = self::int_of( $row, 'when' );
		$meta .= $when > 0 ? ( '' !== $meta ? ' · ' : '' ) . self::timed( self::ago( $when ), $when ) : '';
		$url   = self::str_of( $row, 'url' );

		return '<div class="perflocale-ui-row">' . self::pill( self::str_of( $row, 'tone' ), $pill )
			. '<div class="perflocale-ui-row__text">' . esc_html( self::str_of( $row, 'text' ) )
			. ( '' !== $meta ? ' <span class="perflocale-ui-row__meta">' . $meta . '</span>' : '' ) . '</div>'
			. ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( self::str_of( $row, 'link' ) ) . '</a>' : '' )
			. self::str_of( $row, 'html' ) . '</div>';
	}

	/**
	 * Core's list-table page links (WP_List_Table::pagination(), bottom variant): item count, first, previous, page x of
	 * y, next, last; '' for a single page.
	 *
	 * @param int    $total Items.
	 * @param int    $paged Current page.
	 * @param int    $pages Pages.
	 * @param string $arg   Query arg of the page number.
	 * @param string $base  URL the page links start from.
	 * @return string
	 */
	public static function pagination( int $total, int $paged, int $pages, string $arg, string $base ): string {
		if ( $pages < 2 ) {
			return '';
		}

		$link = static function ( int $page, string $class, string $label, string $glyph, bool $off ) use ( $arg, $base ): string {
			return $off ? '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">' . $glyph . '</span>'
				: '<a class="' . esc_attr( $class ) . ' button" href="' . esc_url( add_query_arg( $arg, $page, $base ) ) . '"><span class="screen-reader-text">' . esc_html( $label ) . '</span><span aria-hidden="true">' . $glyph . '</span></a>';
		};

		/* translators: %s: number of items */
		return '<div class="tablenav bottom perflocale-ui-tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html( sprintf( _n( '%s item', '%s items', $total, 'perflocale' ), number_format_i18n( $total ) ) ) . '</span>'
			. '<span class="pagination-links">' . $link( 1, 'first-page', __( 'First page', 'perflocale' ), '&laquo;', 1 === $paged ) . ' '
			. $link( $paged - 1, 'prev-page', __( 'Previous page', 'perflocale' ), '&lsaquo;', 1 === $paged ) . ' '
			. '<span class="screen-reader-text">' . esc_html__( 'Current Page', 'perflocale' ) . '</span><span class="paging-input"><span class="tablenav-paging-text">'
			/* translators: 1: current page, 2: total pages */
			. sprintf( esc_html_x( '%1$s of %2$s', 'paging', 'perflocale' ), esc_html( number_format_i18n( $paged ) ), '<span class="total-pages">' . esc_html( number_format_i18n( $pages ) ) . '</span>' ) . '</span></span> '
			. $link( $paged + 1, 'next-page', __( 'Next page', 'perflocale' ), '&rsaquo;', $pages === $paged ) . ' '
			. $link( $pages, 'last-page', __( 'Last page', 'perflocale' ), '&raquo;', $pages === $paged ) . '</span></div></div>';
	}

	/**
	 * A help icon whose text shows on hover and keyboard focus; the control it explains points at $id with aria-describedby.
	 *
	 * @param string $id   Tooltip element id.
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function help_tip( string $id, string $text ): string {
		return '<span class="perflocale-ui-help" data-perflocale-help><button type="button" class="perflocale-ui-help__toggle" aria-describedby="' . esc_attr( $id ) . '">'
			. '<span class="dashicons dashicons-editor-help" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Help', 'perflocale' ) . '</span></button>'
			. '<span class="perflocale-ui-help__tip" id="' . esc_attr( $id ) . '" role="tooltip">' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * Progress bar with its visible caption and quiet detail under it; the bar itself is decorative.
	 *
	 * @param int    $percent 0-100.
	 * @param string $caption Caption, or ''.
	 * @param string $detail  Secondary facts shown muted under the bar, or ''.
	 * @param string $after   Escaped markup after the detail text, such as live_outdated_link(), or ''.
	 * @param string $url     Link of the caption, or ''.
	 * @return string
	 */
	public static function progress( int $percent, string $caption = '', string $detail = '', string $after = '', string $url = '' ): string {
		$percent = max( 0, min( 100, $percent ) );
		$html    = '<div class="perflocale-ui-progress">';

		if ( '' !== $caption ) {
			$html .= '<span class="perflocale-ui-progress__caption">' . self::link( $url, esc_html( $caption ) ) . '</span>';
		}

		// Native <progress> (no style attribute), as core's ProgressBar component.
		return $html . '<progress class="perflocale-ui-progress__bar" max="100" value="' . esc_attr( (string) $percent ) . '" aria-hidden="true"></progress>'
			. ( '' !== $detail . $after ? '<span class="perflocale-ui-progress__detail">' . esc_html( $detail ) . $after . '</span>' : '' ) . '</div>';
	}

	/**
	 * A row's field (array key or object property) as an int; 0 when missing or not numeric.
	 *
	 * @param mixed  $row Array or object.
	 * @param string $key Field.
	 * @return int
	 */
	public static function int_of( mixed $row, string $key ): int {
		return Scalar::int( is_array( $row ) ? ( $row[ $key ] ?? null ) : Scalar::prop( $row, $key ) );
	}

	/**
	 * A row's field (array key or object property) as a string; '' when missing or not scalar.
	 *
	 * @param mixed  $row Array or object.
	 * @param string $key Field.
	 * @return string
	 */
	public static function str_of( mixed $row, string $key ): string {
		return Scalar::str( is_array( $row ) ? ( $row[ $key ] ?? null ) : Scalar::prop( $row, $key ) );
	}

	/**
	 * One language's status counts over its post types (count_status_matrix() rows).
	 *
	 * 'published' includes the live Outdated ones ('published_outdated'); 'links' counts each translation once. A type
	 * whose statuses the user may not see (DashboardPage::may_see_status()) adds its published count only.
	 *
	 * @param array<mixed>           $by_type post_type => status counts.
	 * @param callable(string): bool $may_see Whether the user may see a type's drafts, pending and outdated.
	 * @return array{published: int, draft: int, pending: int, needs_update: int, published_outdated: int, links: int}
	 */
	public static function sums( array $by_type, callable $may_see ): array {
		$out = [
			'published'          => 0,
			'draft'              => 0,
			'pending'            => 0,
			'needs_update'       => 0,
			'published_outdated' => 0,
			'links'              => 0,
		];

		foreach ( $by_type as $type => $c ) {
			$published         = self::int_of( $c, 'published' );
			$out['published'] += $published;

			if ( ! $may_see( (string) $type ) ) {
				$out['links'] += $published;
				continue;
			}

			foreach ( [ 'draft', 'pending', 'needs_update', 'published_outdated' ] as $k ) {
				$out[ $k ] += self::int_of( $c, $k );
			}

			$out['links'] += $published + self::int_of( $c, 'draft' ) + self::int_of( $c, 'pending' ) + self::int_of( $c, 'needs_update' ) - self::int_of( $c, 'published_outdated' );
		}

		return $out;
	}

	/**
	 * Whether the user may see a type's drafts, pending and outdated, as a callable for sums().
	 *
	 * @return callable(string): bool
	 */
	public static function status_gate(): callable {
		return [ \PerfLocale\Admin\Pages\DashboardPage::class, 'may_see_status' ];
	}

	/**
	 * A time in the site's date and time formats and timezone, for a title tooltip; '' for no time.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function full_time( int $time ): string {
		if ( $time <= 0 ) {
			return '';
		}

		return (string) wp_date( Scalar::str( get_option( 'date_format' ) ) . ' ' . Scalar::str( get_option( 'time_format' ) ), $time );
	}

	/**
	 * Escaped text in a span whose title is the full date and time of $time.
	 *
	 * @param string $text  Visible text.
	 * @param int    $time  Unix time.
	 * @param string $attrs Escaped attributes before the title (' class="x"').
	 * @return string
	 */
	public static function timed( string $text, int $time, string $attrs = '' ): string {
		$full = self::full_time( $time );

		return '<span' . $attrs . ( '' !== $full ? ' title="' . esc_attr( $full ) . '"' : '' ) . '>' . esc_html( $text ) . '</span>';
	}

	/**
	 * "N ago" for a Unix time, or '' for none.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function ago( int $time ): string {
		if ( $time <= 0 ) {
			return '';
		}

		/* translators: %s: human-readable time span, e.g. "3 hours". */
		return sprintf( __( '%s ago', 'perflocale' ), human_time_diff( $time ) );
	}
}
