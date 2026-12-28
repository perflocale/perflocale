<?php
/**
 * The language a post list shows, and the user's remembered choice.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Database\Schema;
use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on the post list screens (edit.php) only: the language row, the remembered choice and the numbers per status.
 *
 * @since 1.0.8.3
 */
final class ListLanguage {

	/**
	 * User meta prefix, "<prefix><blog id>" => language id. No row = all languages.
	 */
	public const META_PREFIX = 'perflocale_list_language_';

	/**
	 * The menu's own nonce field: core's nonce of the list form also belongs to its other buttons.
	 */
	private const MENU_NONCE = 'perflocale_list_nonce';

	/**
	 * The most languages that get links; with more the menu in the filter row stays.
	 */
	private const MAX_LINKS = 6;

	/**
	 * The number of a status link.
	 */
	private const COUNT = '/\s*<span class="count">[^<]*<\/span>/';

	/**
	 * Numbers of the shown language by post type; null = the read failed.
	 *
	 * @var array<string, array{status: array<string, int>, all: int, mine: int, sticky: int}|null>
	 */
	private static array $numbers = [];

	/**
	 * `load-edit.php`: save a click on a language, then hook the row and the numbers.
	 *
	 * @param string $post_type The list's post type, translatable.
	 * @return void
	 */
	public static function on_load( string $post_type ): void {
		if ( self::save( $post_type ) || self::has_menu_nonce() ) {
			// Without the nonce, with the language (empty = all): the address can be shared.
			wp_safe_redirect( remove_query_arg( [ '_wpnonce', '_wp_http_referer', self::MENU_NONCE ] ) );
			exit;
		}

		// Last, so that the row stands below the links of other plugins.
		add_filter( "views_edit-{$post_type}", [ self::class, 'filter_views' ], PHP_INT_MAX );

		$language = self::shown( $post_type );

		if ( null === $language ) {
			return;
		}

		add_filter( 'wp_count_posts', [ self::class, 'filter_counts' ], 10, 3 );

		$type = get_post_type_object( $post_type );

		if ( null !== $type ) {
			// Core prints this label as HTML, only in an empty list.
			$type->labels->not_found = self::nothing_found( $language );
		}
	}

	/**
	 * The hidden field of the menu's nonce.
	 *
	 * @return void
	 */
	public static function menu_nonce_field(): void {
		echo '<input type="hidden" name="' . esc_attr( self::MENU_NONCE ) . '" value="' . esc_attr( PostGate::nonce( 'list_language_menu' ) ) . '">';
	}

	/**
	 * Whether the address holds the menu's nonce and is no bulk action (core needs that request whole).
	 *
	 * @return bool
	 */
	private static function has_menu_nonce(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only leads to the address without the nonce.
		$bulk = isset( $_GET['delete_all'] ) || isset( $_GET['delete_all2'] );

		foreach ( [ 'action', 'action2' ] as $name ) {
			$bulk = $bulk || ( empty( $_GET['filter_action'] ) && ! in_array( $_GET[ $name ] ?? '-1', [ '', '-1' ], true ) );
		}

		return isset( $_GET[ self::MENU_NONCE ] ) && ! $bulk;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The language the list shows; null = all languages.
	 *
	 * @param string $post_type The list's post type.
	 * @return object|null
	 */
	public static function shown( string $post_type ): ?object {
		// "Empty Trash" deletes every language.
		if ( self::is_trash() ) {
			return null;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display filter; nothing is stored here.
		if ( isset( $_GET['perflocale_lang'] ) ) {
			$slug = sanitize_key( Scalar::str( $_GET['perflocale_lang'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is the sanitiser and keeps no slash.

			return '' === $slug ? null : Plugin::get_instance()->lang_repo()->find_by_slug( $slug );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::remembered( $post_type );
	}

	/**
	 * Whether the languages are links in a row of their own; false = the menu in the filter row.
	 *
	 * @param string $post_type The list's post type.
	 * @return bool
	 */
	public static function has_links( string $post_type ): bool {
		$count = count( self::languages() );

		if ( $count < 2 || $count > self::MAX_LINKS ) {
			return false;
		}

		/**
		 * Filters whether a post list shows its languages as links (2 to 6 languages); false shows the menu in the filter
		 * row instead, for example for a post type with many views of its own.
		 *
		 * @hook perflocale/admin/list_language_links
		 * @since 1.0.8.3
		 *
		 * @param bool   $show      Whether to show the links. Default true.
		 * @param string $post_type The list's post type.
		 */
		return (bool) apply_filters( 'perflocale/admin/list_language_links', true, $post_type );
	}

	/**
	 * The list's address in a language, from its first page; the other filters stay.
	 *
	 * @param object|null $language Language row, null = all languages.
	 * @param bool        $remember Whether a click is remembered (a nonce in the address).
	 * @return string Unescaped URL.
	 */
	public static function url( ?object $language, bool $remember = true ): string {
		$drop = array_merge( [ 'perflocale_lang', 'perflocale_lang_was', 'paged', '_wpnonce', self::MENU_NONCE, '_wp_http_referer', 'filter_action', 'action', 'action2' ], wp_removable_query_args() );

		if ( self::is_trash() ) {
			$drop[] = 'post_status';
		}

		$url = add_query_arg( 'perflocale_lang', self::slug_of( $language ), remove_query_arg( $drop ) );
		$id  = self::id_of( $language );

		return $remember ? add_query_arg( [ '_wpnonce' => PostGate::nonce( 'list_language', $id ) ], $url ) : $url;
	}

	/**
	 * Whether the list is the Trash.
	 *
	 * @return bool
	 */
	public static function is_trash(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Core's own view argument, only compared with a literal.
		return 'trash' === ( $_REQUEST['post_status'] ?? '' );
	}

	/**
	 * `views_edit-<type>`: the numbers of "Mine" and "Sticky", which core counts itself, and the language row.
	 *
	 * @param array<string, string> $views Status links.
	 * @return array<string, string>
	 */
	public static function filter_views( array $views ): array {
		$post_type = (string) ( get_current_screen()->post_type ?? '' );
		$language  = self::shown( $post_type );

		if ( null !== $language ) {
			$views = self::views_in_language( $views, $post_type );
		}

		if ( ! self::has_links( $post_type ) ) {
			return $views;
		}

		// Core has no place for a second row: the last link closes its list and opens the next one, which core closes.
		$last = array_key_last( $views );

		if ( null === $last ) {
			return [ 'perflocale_language' => self::row( $language ) ];
		}

		$views[ $last ] .= '</li></ul><ul class="subsubsub perflocale-list-languages"><li>' . self::row( $language );

		return $views;
	}

	/**
	 * `wp_count_posts`: the numbers of the shown language, never above those another plugin left. Trash keeps its number,
	 * as it shows all languages.
	 *
	 * @param mixed $counts    Counts by status.
	 * @param mixed $post_type Post type.
	 * @param mixed $perm      'readable' = the list's own call.
	 * @return mixed
	 */
	public static function filter_counts( mixed $counts, mixed $post_type, mixed $perm = '' ): mixed {
		// Other callers on this screen (menu bubbles) ask without 'readable' and get every language.
		if ( 'readable' !== $perm || ! is_object( $counts ) || ! is_string( $post_type ) || $post_type !== ( get_current_screen()->post_type ?? null ) ) {
			return $counts;
		}

		$numbers = self::numbers( $post_type );

		if ( null === $numbers ) {
			return $counts;
		}

		$own = clone $counts;

		foreach ( array_keys( get_object_vars( $counts ) ) as $status ) {
			if ( 'trash' !== $status ) {
				$own->{$status} = min( Scalar::int( $counts->{$status} ), $numbers['status'][ $status ] ?? 0 );
			}
		}

		return $own;
	}

	/**
	 * Save the language of a clicked link, or of the menu's Filter button.
	 *
	 * @param string $post_type The list's post type.
	 * @return bool True when a link's choice is stored: the caller redirects to the address without the nonce.
	 */
	private static function save( string $post_type ): bool {
		if ( ! isset( $_GET['perflocale_lang'] ) || self::is_trash() ) {
			return false;
		}

		$slug     = sanitize_key( Scalar::str( $_GET['perflocale_lang'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonces are verified below, before the save; sanitize_key() is the sanitiser and keeps no slash.
		$language = array_values( array_filter( self::languages(), static fn( object $l ): bool => self::slug_of( $l ) === $slug ) )[0] ?? null;
		$type     = get_post_type_object( $post_type );

		if ( ( '' !== $slug && null === $language ) || null === $type || ! current_user_can( Scalar::str( $type->cap->edit_posts ) ) ) {
			return false;
		}

		$id     = self::id_of( $language );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is the sanitiser and keeps no slash.
		$linked = false !== wp_verify_nonce( sanitize_key( Scalar::str( $_GET['_wpnonce'] ?? '' ) ), PostGate::action( 'list_language', $id ) );
		$menu   = false !== wp_verify_nonce( sanitize_key( Scalar::str( $_GET[ self::MENU_NONCE ] ?? '' ) ), PostGate::action( 'list_language_menu' ) );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// Only a changed menu is a choice: the same button also filters by date.
		$changed = isset( $_GET['filter_action'], $_GET['perflocale_lang_was'] ) && sanitize_key( Scalar::str( $_GET['perflocale_lang_was'] ) ) !== $slug; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is the sanitiser and keeps no slash.

		if ( ! $linked && ( ! $changed || self::has_links( $post_type ) || ! $menu ) ) {
			return false;
		}

		$user = get_current_user_id();
		$key  = self::META_PREFIX . get_current_blog_id();

		if ( 0 === $id ) {
			delete_user_meta( $user, $key );
		} else {
			update_user_meta( $user, $key, $id );
		}

		// Not stored: this address still filters once.
		return $linked && Scalar::int( get_user_meta( $user, $key, true ) ) === $id;
	}

	/**
	 * The user's remembered language, while it is active; null = none.
	 *
	 * @param string $post_type The list's post type.
	 * @return object|null
	 */
	private static function remembered( string $post_type ): ?object {
		$id = Scalar::int( get_user_meta( get_current_user_id(), self::META_PREFIX . get_current_blog_id(), true ) );

		if ( $id < 1 || count( self::languages() ) < 2 ) {
			return null;
		}

		// A phone hides the menu: without the links and the admin bar item there is no way back to all languages.
		if ( wp_is_mobile() && ! self::has_links( $post_type ) && ! (bool) Plugin::get_instance()->settings()->get( 'admin_bar_switcher' ) ) {
			return null;
		}

		foreach ( self::languages() as $language ) {
			if ( self::id_of( $language ) === $id ) {
				return $language;
			}
		}

		return null;
	}

	/**
	 * A language's id; 0 = all languages.
	 *
	 * @param object|null $language Language row.
	 * @return int
	 */
	private static function id_of( ?object $language ): int {
		return Scalar::int( Scalar::prop( $language, 'id' ) );
	}

	/**
	 * A language's slug; '' = all languages.
	 *
	 * @param object|null $language Language row.
	 * @return string
	 */
	private static function slug_of( ?object $language ): string {
		return Scalar::str( Scalar::prop( $language, 'slug' ) );
	}

	/**
	 * The active languages.
	 *
	 * @return array<int, object>
	 */
	private static function languages(): array {
		return Plugin::get_instance()->lang_repo()->get_active();
	}

	/**
	 * The language row: "Language: All | English | German"; in the Trash only "All".
	 *
	 * @param object|null $shown The shown language.
	 * @return string HTML without the first <li> and the last </li>.
	 */
	private static function row( ?object $shown ): string {
		$label = esc_html__( 'Language:', 'perflocale' ) . ' ';
		$all   = esc_html_x( 'All', 'languages', 'perflocale' );

		if ( self::is_trash() ) {
			return $label . '<strong>' . $all . '</strong>';
		}

		$link  = static fn( ?object $language, string $text, bool $current ): string => '<a href="' . esc_url( self::url( $language ) ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . $text . '</a>';
		$links = [ $link( null, $all, null === $shown ) ];

		foreach ( self::languages() as $language ) {
			$links[] = $link( $language, LanguageLabel::name_html( $language ), null !== $shown && self::id_of( $shown ) === self::id_of( $language ) );
		}

		return $label . implode( " |</li>\n<li>", $links );
	}

	/**
	 * The text of an empty list, with a link that shows all languages once.
	 *
	 * @param object $language The shown language.
	 * @return string HTML.
	 */
	private static function nothing_found( object $language ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Core's own search argument, only compared with ''.
		$text = '' !== ( $_REQUEST['s'] ?? '' )
			/* translators: 1: language name, 2: URL */
			? __( 'Nothing found in %1$s. You can <a href="%2$s">search in all languages</a>.', 'perflocale' )
			/* translators: 1: language name, 2: URL */
			: __( 'Nothing found in %1$s. You can <a href="%2$s">show all languages</a>.', 'perflocale' );

		return sprintf( wp_kses( $text, [ 'a' => [ 'href' => true ] ] ), LanguageLabel::name_html( $language ), esc_url( self::url( null, false ) ) );
	}

	/**
	 * Core's links with the numbers of the shown language in "Mine" and "Sticky"; without numbers when the read failed.
	 *
	 * @param array<string, string> $views     Status links.
	 * @param string                $post_type The list's post type.
	 * @return array<string, string>
	 */
	private static function views_in_language( array $views, string $post_type ): array {
		$numbers = self::numbers( $post_type );

		if ( null === $numbers ) {
			return array_map( static fn( string $view ): string => (string) preg_replace( self::COUNT, '', $view ), $views );
		}

		foreach ( [ 'mine', 'sticky' ] as $key ) {
			if ( ! isset( $views[ $key ] ) ) {
				continue;
			}

			// Never above the number in the link; one written in other digits cannot be compared and is left out.
			$digits = 1 === preg_match( '/<span class="count">\(([^)<]*)/', $views[ $key ], $m ) ? (string) preg_replace( '/[^0-9]/', '', $m[1] ) : '';
			$number = '' === $digits ? $numbers[ $key ] : min( (int) $digits, $numbers[ $key ] );

			// As core: no link to nothing, and no "Mine" when every post is.
			if ( ( 0 === $number || ( 'mine' === $key && $numbers['mine'] === $numbers['all'] ) ) && ! str_contains( $views[ $key ], 'aria-current' ) ) {
				unset( $views[ $key ] );
				continue;
			}

			$views[ $key ] = '' === $digits
				? (string) preg_replace( self::COUNT, '', $views[ $key ] )
				: (string) preg_replace( '/(<span class="count">\()[^)<]*/', '${1}' . number_format_i18n( $number ), $views[ $key ] );
		}

		// Core leaves "Mine" out when its number of all languages equals this language's total; "All" then needs the
		// argument that opens it for a user whose list starts with the own posts.
		if ( isset( $views['all'] ) && ! str_contains( $views['all'], 'all_posts' ) ) {
			$views['all'] = (string) preg_replace_callback( '/href="([^"]*)"/', static fn( array $m ): string => 'href="' . esc_url( add_query_arg( 'all_posts', 1, html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) ) ) . '"', $views['all'], 1 );
		}

		return $views;
	}

	/**
	 * One grouped query for the shown language: posts by status as core counts them, the user's own and the sticky ones.
	 *
	 * @param string $post_type The list's post type.
	 * @return array{status: array<string, int>, all: int, mine: int, sticky: int}|null Null when the read failed.
	 */
	private static function numbers( string $post_type ): ?array {
		if ( array_key_exists( $post_type, self::$numbers ) ) {
			return self::$numbers[ $post_type ];
		}

		global $wpdb;

		$language = self::shown( $post_type );
		$type     = get_post_type_object( $post_type );

		if ( null === $language || null === $type || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$user   = get_current_user_id();
		$sticky = 'post' === $post_type ? array_values( array_filter( array_map( static fn( $id ): int => absint( Scalar::int( $id ) ), (array) get_option( 'sticky_posts' ) ) ) ) : [];
		$sticky = [] === $sticky ? [ 0 ] : $sticky;
		$args   = array_merge( [ $user ], $sticky, [ $wpdb->posts, Schema::table( 'translation_links' ), Schema::table( 'translation_groups' ), $post_type, self::id_of( $language ) ] );
		$hidden = '';

		// As wp_count_posts( $type, 'readable' ).
		if ( ! current_user_can( Scalar::str( $type->cap->read_private_posts ) ) ) {
			$hidden = " AND ( p.post_status <> 'private' OR p.post_author = %d )";
			$args[] = $user;
		}

		$in = implode( ',', array_fill( 0, count( $sticky ), '%d' ) );

		// The joins of PostListColumns::filter_posts_by_language(), so the numbers are those of the list.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in and $hidden hold placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_status AS status, COUNT(*) AS num,
					SUM( CASE WHEN p.post_author = %d THEN 1 ELSE 0 END ) AS mine,
					SUM( CASE WHEN p.ID IN ( {$in} ) THEN 1 ELSE 0 END ) AS sticky
				FROM %i AS p
				INNER JOIN %i AS l ON l.object_id = p.ID
				INNER JOIN %i AS g ON g.id = l.group_id AND g.type = 'post'
				WHERE p.post_type = %s AND l.language_id = %d{$hidden}
				GROUP BY p.post_status",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::$numbers[ $post_type ] = null;
		}

		$out     = [
			'status' => [],
			'all'    => 0,
			'mine'   => 0,
			'sticky' => 0,
		];
		$outside = get_post_stati( [ 'show_in_admin_all_list' => false ] );

		foreach ( $rows as $row ) {
			$status                   = Scalar::str( $row['status'] ?? '' );
			$out['status'][ $status ] = Scalar::int( $row['num'] ?? 0 );
			$out['all']              += in_array( $status, $outside, true ) ? 0 : Scalar::int( $row['num'] ?? 0 );
			$out['mine']             += in_array( $status, $outside, true ) ? 0 : Scalar::int( $row['mine'] ?? 0 );
			$out['sticky']           += in_array( $status, [ 'trash', 'auto-draft' ], true ) ? 0 : Scalar::int( $row['sticky'] ?? 0 );
		}

		return self::$numbers[ $post_type ] = $out;
	}
}
