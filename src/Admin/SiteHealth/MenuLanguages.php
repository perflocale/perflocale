<?php
/**
 * Site Health check of menus that link to content in another language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\SiteHealth;

use PerfLocale\Admin\LanguageLabel;
use PerfLocale\Admin\Typed;
use PerfLocale\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists items of a menu with a language (classic menu or navigation block) that link to content in another language
 * which has a published translation in the menu's language. Block items only with a custom label: the rest are
 * localized at render (UrlConverter, NavigationLabels). Read-only; required by SiteHealthHooks when it runs.
 *
 * @internal
 * @since 1.0.8.3
 *
 * @phpstan-type Item array{menu: string, edit: string, lang: string, type: 'post'|'term', id: int, text: string, label?: string}
 * @phpstan-type Nav array{menu: string, edit: string, lang: string}
 * @phpstan-type Found array{menu: string, edit: string, lang: string, type: 'post'|'term', id: int, text: string, label?: string, own: string}
 */
final class MenuLanguages {

	/**
	 * Test id.
	 */
	public const ID = 'perflocale_menu_languages';

	/**
	 * Admin-ajax action suffix (health-check-<action>).
	 */
	public const ACTION = 'perflocale-menu-languages';

	/**
	 * Menu items one run reads, classic and block together.
	 */
	private const CAP = 2000;

	/**
	 * Object ids per language read; navigation posts per page.
	 */
	private const CHUNK = 200;

	private const NAV_PAGE = 20;

	/**
	 * Items listed in the result.
	 */
	private const SHOWN = 20;

	/**
	 * Submenu nesting walked.
	 */
	private const MAX_DEPTH = 16;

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
	 * The test result.
	 *
	 * @return array<string, mixed>
	 */
	public static function test(): array {
		$result = [
			'label'       => __( 'Menus link to content in their language', 'perflocale' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'Every menu with a language links to content in that language wherever a translation exists.', 'perflocale' ) . '</p>',
			'actions'     => '',
			'test'        => self::ACTION,
		];

		if ( ! Schema::tables_exist() ) {
			return $result;
		}

		$wpdb  = Typed::wpdb();
		$items = [];
		$full  = false;
		$found = null;
		$langs = self::languages( $wpdb );

		if ( null !== $langs && self::classic( $wpdb, $items, $full ) && self::blocks( $wpdb, $items, $full ) ) {
			$found = self::mixed( $wpdb, $items );
		}

		// A failed read never reports "good" (CODING-RULES: a failed read never grants).
		if ( null === $langs || null === $found ) {
			$result['label']       = __( 'Menus could not be checked', 'perflocale' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'A database read failed. Reload this screen to check again.', 'perflocale' ) . '</p>';

			return $result;
		}

		$capped = $full ? '<p>' . esc_html( sprintf( /* translators: %s: number of menu items checked. */ __( 'Only the first %s menu items were checked.', 'perflocale' ), number_format_i18n( self::CAP ) ) ) . '</p>' : '';

		if ( [] === $found ) {
			$result['description'] .= $capped;

			return $result;
		}

		$list = '';

		foreach ( array_slice( $found, 0, self::SHOWN ) as $it ) {
			$menu  = esc_html( $it['menu'] );
			$list .= '<li>' . sprintf(
				/* translators: 1: menu name, 2: menu language, 3: menu item, 4: language of the linked content. */
				esc_html__( '%1$s (%2$s): %3$s links to the %4$s version', 'perflocale' ),
				'' !== $it['edit'] ? '<a href="' . esc_url( $it['edit'] ) . '">' . $menu . '</a>' : $menu,
				esc_html( self::label( $langs, $it['lang'] ) ),
				'<strong>' . esc_html( self::title( $it ) ) . '</strong>',
				esc_html( self::label( $langs, $it['own'] ) )
			) . '</li>';
		}

		$more = count( $found ) - self::SHOWN;

		$result['label']       = __( 'Some menus link to content in another language', 'perflocale' );
		$result['status']      = 'recommended';
		$result['description'] = '<p>' . esc_html__( 'These menus have a language, but some items link to content in another language that has a translation in the menu\'s language. Open each menu and link the translation instead. Nothing is changed automatically.', 'perflocale' ) . '</p>'
			. '<ul>' . $list . '</ul>'
			/* translators: %d: number of further menu items. */
			. ( $more > 0 ? '<p>' . esc_html( sprintf( _n( 'And %d more item.', 'And %d more items.', $more, 'perflocale' ), $more ) ) . '</p>' : '' )
			. $capped;

		return $result;
	}

	/**
	 * Languages by slug.
	 *
	 * @param \wpdb $wpdb Database.
	 * @return array<string, object>|null Null when the read failed.
	 */
	private static function languages( \wpdb $wpdb ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT slug, locale, name FROM %i', Schema::table( 'languages' ) ), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$out = [];

		foreach ( Typed::rows( $rows ) as $r ) {
			$out[ Typed::str( $r['slug'] ?? '' ) ] = (object) [
				'slug'   => Typed::str( $r['slug'] ?? '' ),
				'locale' => Typed::str( $r['locale'] ?? '' ),
				'name'   => Typed::str( $r['name'] ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * Post and term items of classic menus with a language (_perflocale_language). Menus without one are mapped to the
	 * visitor's language when they render (MenuManager), so only labelled menus can show another language.
	 *
	 * @param \wpdb       $wpdb  Database.
	 * @param list<Item> $items Items so far; appended.
	 * @param bool        $full  Set when the cap was reached.
	 * @return bool False when the read failed.
	 */
	private static function classic( \wpdb $wpdb, array &$items, bool &$full ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id AS menu_id, t.name AS menu, lm.meta_value AS lang, p.post_title AS title, ty.meta_value AS kind, ob.meta_value AS object_id
				FROM %i tt
				INNER JOIN %i t ON t.term_id = tt.term_id
				INNER JOIN %i lm ON lm.term_id = tt.term_id AND lm.meta_key = '_perflocale_language'
				INNER JOIN %i r ON r.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN %i p ON p.ID = r.object_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish'
				INNER JOIN %i ty ON ty.post_id = p.ID AND ty.meta_key = '_menu_item_type'
				INNER JOIN %i ob ON ob.post_id = p.ID AND ob.meta_key = '_menu_item_object_id'
				WHERE tt.taxonomy = 'nav_menu' AND lm.meta_value <> '' AND ty.meta_value IN ('post_type','taxonomy')
				ORDER BY tt.term_id, p.menu_order, p.ID
				LIMIT %d",
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$wpdb->termmeta,
				$wpdb->term_relationships,
				$wpdb->posts,
				$wpdb->postmeta,
				$wpdb->postmeta,
				self::CAP + 1
			),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error ) {
			return false;
		}

		foreach ( Typed::rows( $rows ) as $r ) {
			if ( count( $items ) >= self::CAP ) {
				$full = true;
				break;
			}

			$items[] = [
				'menu' => Typed::str( $r['menu'] ?? '' ),
				'edit' => admin_url( 'nav-menus.php?action=edit&menu=' . Typed::int( $r['menu_id'] ?? 0 ) ),
				'lang' => Typed::str( $r['lang'] ?? '' ),
				'type' => 'taxonomy' === ( $r['kind'] ?? '' ) ? 'term' : 'post',
				'id'   => Typed::int( $r['object_id'] ?? 0 ),
				'text' => Typed::str( $r['title'] ?? '' ),
			];
		}

		return true;
	}

	/**
	 * Post and term items of published navigation posts (wp_navigation) with a language, read in pages until the cap.
	 *
	 * @param \wpdb       $wpdb  Database.
	 * @param list<Item> $items Items so far; appended.
	 * @param bool        $full  Set when the cap was reached.
	 * @return bool False when a read failed.
	 */
	private static function blocks( \wpdb $wpdb, array &$items, bool &$full ): bool {
		$after = 0;

		while ( ! $full ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$navs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title, p.post_content, g.slug AS lang
					FROM %i p
					INNER JOIN %i l ON l.type = 'post' AND l.object_id = p.ID
					INNER JOIN %i g ON g.id = l.language_id
					WHERE p.post_type = 'wp_navigation' AND p.post_status = 'publish' AND p.ID > %d
					ORDER BY p.ID
					LIMIT %d",
					$wpdb->posts,
					Schema::table( 'translation_links' ),
					Schema::table( 'languages' ),
					$after,
					self::NAV_PAGE
				),
				ARRAY_A
			);

			if ( '' !== $wpdb->last_error ) {
				return false;
			}

			$navs = Typed::rows( $navs );

			foreach ( $navs as $n ) {
				$id    = Typed::int( $n['ID'] ?? 0 );
				$after = $id;
				$edit  = get_edit_post_link( $id, 'raw' );
				$nav   = [
					'menu' => '' !== Typed::str( $n['post_title'] ?? '' ) ? Typed::str( $n['post_title'] ?? '' ) : '#' . $id,
					'edit' => is_string( $edit ) ? $edit : '',
					'lang' => Typed::str( $n['lang'] ?? '' ),
				];

				self::walk( parse_blocks( Typed::str( $n['post_content'] ?? '' ) ), $nav, $items, $full, 0 );

				if ( $full ) {
					break;
				}
			}

			if ( count( $navs ) < self::NAV_PAGE ) {
				break;
			}
		}

		return true;
	}

	/**
	 * Collect navigation-link and navigation-submenu items that link to a post or term.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @param Nav          $nav    Navigation menu, edit link and language.
	 * @param list<Item>   $items  Items so far; appended.
	 * @param bool         $full   Set when the cap was reached.
	 * @param int          $depth  Nesting level.
	 * @return void
	 */
	private static function walk( array $blocks, array $nav, array &$items, bool &$full, int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		foreach ( $blocks as $b ) {
			if ( ! is_array( $b ) || $full ) {
				return;
			}

			$name  = $b['blockName'] ?? '';
			$attrs = is_array( $b['attrs'] ?? null ) ? $b['attrs'] : [];
			$kind  = $attrs['kind'] ?? 'post-type';

			// As UrlConverter::localize_navigation_link_block(): a numeric id with kind post-type (the default) or taxonomy.
			if ( ( 'core/navigation-link' === $name || 'core/navigation-submenu' === $name ) && is_numeric( $attrs['id'] ?? null ) && (int) $attrs['id'] > 0 && ( 'post-type' === $kind || 'taxonomy' === $kind ) ) {
				if ( count( $items ) >= self::CAP ) {
					$full = true;

					return;
				}

				$items[] = $nav + [
					'type'  => 'taxonomy' === $kind ? 'term' : 'post',
					'id'    => (int) $attrs['id'],
					'text'  => wp_strip_all_tags( Typed::str( $attrs['label'] ?? '' ) ),
					'label' => Typed::str( $attrs['label'] ?? '' ),
				];
			}

			if ( is_array( $b['innerBlocks'] ?? null ) && [] !== $b['innerBlocks'] ) {
				self::walk( $b['innerBlocks'], $nav, $items, $full, $depth + 1 );
			}
		}
	}

	/**
	 * Items whose content is in another language and has a published translation in the menu's language.
	 *
	 * @param \wpdb       $wpdb  Database.
	 * @param list<Item> $items Menu items.
	 * @return list<Found>|null Items with 'own' (the content's language); null when a read failed.
	 */
	private static function mixed( \wpdb $wpdb, array $items ): ?array {
		$own   = [];
		$has   = [];
		$title = [];

		foreach ( [ 'post', 'term' ] as $type ) {
			$ids = [];

			foreach ( $items as $it ) {
				if ( $type === $it['type'] ) {
					$ids[ $it['id'] ] = true;
				}
			}

			// A post translation counts only when published (UrlConverter keeps the saved URL for a draft); a term when it exists.
			// Also the item's own title, for the block custom-label test.
			$target = 'post' === $type
				? [ 'INNER JOIN %i o ON o.ID = s.object_id AND o.post_status = \'publish\' LEFT JOIN %i t ON t.ID = l.object_id', $wpdb->posts, 't.post_title' ]
				: [ 'INNER JOIN %i o ON o.term_id = s.object_id LEFT JOIN %i t ON t.term_id = l.object_id', $wpdb->terms, 't.name' ];

			foreach ( array_chunk( array_keys( $ids ), self::CHUNK ) as $chunk ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- $target holds fixed SQL; tables bound with %i, ids one %d each.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT l.object_id, g.slug AS own, sg.slug AS sib, ' . $target[2] . ' AS title
						FROM %i l
						INNER JOIN %i g ON g.id = l.language_id
						INNER JOIN %i s ON s.group_id = l.group_id AND s.type = l.type AND s.language_id <> l.language_id
						INNER JOIN %i sg ON sg.id = s.language_id
						' . $target[0] . '
						WHERE l.type = %s AND l.object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
						array_merge( [ Schema::table( 'translation_links' ), Schema::table( 'languages' ), Schema::table( 'translation_links' ), Schema::table( 'languages' ), $target[1], $target[1], $type ], $chunk )
					),
					ARRAY_A
				);
				// phpcs:enable

				if ( '' !== $wpdb->last_error ) {
					return null;
				}

				foreach ( Typed::rows( $rows ) as $r ) {
					$oid                                       = Typed::int( $r['object_id'] ?? 0 );
					$own[ $type ][ $oid ]                      = Typed::str( $r['own'] ?? '' );
					$has[ $type ][ $oid ][ Typed::str( $r['sib'] ?? '' ) ] = true;
					$title[ $type ][ $oid ]                    = Typed::str( $r['title'] ?? '' );
				}
			}
		}

		$found = [];

		foreach ( $items as $it ) {
			$lang = $it['lang'];
			$mine = $own[ $it['type'] ][ $it['id'] ] ?? '';

			if ( '' !== $mine && $mine !== $lang && isset( $has[ $it['type'] ][ $it['id'] ][ $lang ] ) && ( ! isset( $it['label'] ) || self::custom( $it['label'], $title[ $it['type'] ][ $it['id'] ] ?? '', $it ) ) ) {
				$found[] = $it + [ 'own' => $mine ];
			}
		}

		return $found;
	}

	/**
	 * Whether a block item's label is its own: not empty and not its content's title, as NavigationLabels::same() compares.
	 *
	 * @param string $label Saved label.
	 * @param string $title The linked post's title or term's name.
	 * @param Item   $it    Menu item.
	 * @return bool
	 */
	private static function custom( string $label, string $title, array $it ): bool {
		$norm = static fn( string $t ): string => trim( html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$a    = $norm( $label );

		if ( '' === $a || $a === $norm( $title ) ) {
			return false;
		}

		// A post label may be its title as shown (the editor stores the_title output).
		$shown = 'post' === $it['type'] ? apply_filters( 'the_title', $title, $it['id'] ) : $title; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return ! is_string( $shown ) || $a !== $norm( $shown );
	}

	/**
	 * A language as the admin's language names it; the slug for an unknown one.
	 *
	 * @param array<string, object> $langs Languages by slug.
	 * @param string                $slug  Language slug.
	 * @return string
	 */
	private static function label( array $langs, string $slug ): string {
		return isset( $langs[ $slug ] ) ? LanguageLabel::get( $langs[ $slug ] ) : $slug;
	}

	/**
	 * An item's label: its own text, else its content's title.
	 *
	 * @param Item $it Menu item.
	 * @return string
	 */
	private static function title( array $it ): string {
		if ( '' !== $it['text'] ) {
			return $it['text'];
		}

		if ( 'term' === $it['type'] ) {
			$term = get_term( $it['id'] );

			return $term instanceof \WP_Term ? $term->name : '#' . $it['id'];
		}

		$title = get_the_title( $it['id'] );

		return '' !== $title ? wp_strip_all_tags( $title ) : '#' . $it['id'];
	}
}
