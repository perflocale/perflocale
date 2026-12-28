<?php
/**
 * Navigation block item labels in the visitor's language.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu item labels in the visitor's language: classic items with no stored label, and navigation-link and
 * navigation-submenu items whose saved label is their linked object's title.
 *
 * Block labels are always stored, so "not custom" means "equal to the linked object's title" (the editor's default,
 * and the rule core applies to classic items on save). Loaded by MenuManager and UrlConverter only when a menu links
 * siblings or may be relabelled.
 */
final class NavigationLabels {

	/**
	 * Submenu nesting walked; deeper items keep their labels.
	 */
	private const MAX_DEPTH = 16;

	/**
	 * Point classic items at their siblings; unlabelled ones show the sibling's title.
	 *
	 * @param list<array{\WP_Post|object, bool, int, int}> $linked Item, whether it links to a term, object ID, sibling ID.
	 * @param string                                       $lang   Current language slug.
	 * @return void
	 */
	public static function link_siblings( array $linked, string $lang ): void {
		$ids = [ [], [] ];

		foreach ( $linked as [ , $is_term, , $sibling_id ] ) {
			$ids[ (int) $is_term ][] = $sibling_id;
		}

		// Core loaded the saved objects only. A permalink reads a post's terms for %category% alone, and no meta.
		_prime_post_caches( $ids[0], str_contains( \PerfLocale\Util\Scalar::str( get_option( 'permalink_structure' ) ), '%category%' ), false );
		_prime_term_caches( $ids[1], false );

		foreach ( $linked as [ $item, $is_term, $object_id, $sibling_id ] ) {
			if ( $is_term ) {
				$term = get_term( $sibling_id );
				$url  = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			} else {
				if ( get_post_status( $sibling_id ) !== 'publish' ) {
					continue; // Draft sibling - keep the working saved URL.
				}
				$url = get_permalink( $sibling_id );
			}

			// Foreign objects without a url property get none: no dynamic property on a class that may forbid it.
			if ( is_string( $url ) && $url !== '' && property_exists( $item, 'url' ) ) {
				$item->url = $url;

				// Empty post_title = no custom label (core stores '' when a saved label equals the title).
				if ( $item instanceof \WP_Post && '' === $item->post_title ) {
					self::classic( $item, $is_term, $object_id, $sibling_id, $lang );
				}
			}
		}
	}

	/**
	 * A classic item with no stored label shows its sibling's title (the_title) or term name.
	 *
	 * @param \WP_Post $item       Menu item (wp_setup_nav_menu_item() output).
	 * @param bool     $is_term    Whether it links to a term.
	 * @param int      $object_id  Linked object ID.
	 * @param int      $sibling_id Sibling ID in $lang.
	 * @param string   $lang       Current language slug.
	 * @return void
	 */
	private static function classic( \WP_Post $item, bool $is_term, int $object_id, int $sibling_id, string $lang ): void {
		$sibling = $is_term ? get_term( $sibling_id ) : get_post( $sibling_id );
		$label   = $sibling instanceof \WP_Term ? $sibling->name : ( $sibling instanceof \WP_Post ? apply_filters( 'the_title', $sibling->post_title, $sibling_id ) : '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		// wp_setup_nav_menu_item() sets title; the check also leaves other objects alone.
		if ( ! is_string( $label ) || $label === '' || ! property_exists( $item, 'title' ) || ! is_string( $item->title ) ) {
			return;
		}

		if ( ! self::keeps_typed( $item, $item->title, $is_term ? 'term' : 'post', $object_id, $lang ) ) {
			$item->title = $label;
		}
	}

	/**
	 * Swap default labels for the sibling's title in $lang; items without a (published) sibling keep theirs.
	 *
	 * @param \WP_Block_List $blocks Navigation items.
	 * @param string         $lang   Current language slug.
	 * @return void
	 */
	public static function apply( \WP_Block_List $blocks, string $lang ): void {
		$items = [];
		self::collect( $blocks, $items, 0 );

		if ( $items === [] ) {
			return;
		}

		$ids = [];

		foreach ( $items as [ , $id, $kind ] ) {
			$ids[ $kind ][] = $id;
		}

		$repo = Plugin::get_instance()->get( 'group_repo' );

		if ( ! $repo instanceof TranslationGroupRepository ) {
			return;
		}

		// One batch per type: the URL filter's per-item reads then hit the warmed caches.
		$siblings = [];
		$prime    = [
			'post' => [],
			'term' => [],
		];

		$types = [
			'post' => ObjectType::Post,
			'term' => ObjectType::Term,
		];

		foreach ( $types as $kind => $type ) {
			$list = $ids[ $kind ] ?? [];

			if ( $list === [] ) {
				continue;
			}

			$repo->prime_translations( $type, $list );
			$prime[ $kind ] = $list;

			foreach ( array_unique( $list ) as $id ) {
				foreach ( $repo->get_translations( $id, $type ) as $link ) {
					$row = is_object( $link ) ? get_object_vars( $link ) : [];
					$sid = is_numeric( $row['object_id'] ?? null ) ? (int) $row['object_id'] : 0;

					if ( ( $row['language_slug'] ?? '' ) === $lang && $sid > 0 && $sid !== $id ) {
						$siblings[ $kind ][ $id ] = $sid;
						$prime[ $kind ][]         = $sid;
						break;
					}
				}
			}
		}

		if ( $siblings === [] ) {
			return;
		}

		if ( $prime['post'] !== [] ) {
			_prime_post_caches( array_values( array_unique( $prime['post'] ) ), false, false );
		}

		if ( $prime['term'] !== [] ) {
			_prime_term_caches( array_values( array_unique( $prime['term'] ) ), false );
		}

		foreach ( $items as [ $block, $id, $kind ] ) {
			$sibling = $siblings[ $kind ][ $id ] ?? 0;

			if ( $sibling <= 0 ) {
				continue;
			}

			$attrs = $block->attributes;
			$label = is_string( $attrs['label'] ?? null ) ? $attrs['label'] : '';
			$new   = $kind === 'term' ? self::term_label( $label, $id, $sibling ) : self::post_label( $label, $id, $sibling );

			if ( $new === '' ) {
				continue;
			}

			if ( self::keeps_typed( $block, $label, $kind, $id, $lang ) ) {
				continue;
			}

			$attrs['label']    = $new;
			$block->attributes = $attrs;
		}
	}

	/**
	 * Whether a perflocale/menu/label_follows_language callback keeps this item's label; false when none is hooked.
	 *
	 * @param \WP_Post|\WP_Block $item  Classic menu item or Navigation block item.
	 * @param string             $label The label it shows without the rule.
	 * @param string             $kind  'post' or 'term'.
	 * @param int                $id    Linked object ID.
	 * @param string             $lang  Current language slug.
	 * @return bool
	 */
	private static function keeps_typed( \WP_Post|\WP_Block $item, string $label, string $kind, int $id, string $lang ): bool {
		if ( ! has_filter( 'perflocale/menu/label_follows_language' ) ) {
			return false;
		}

		$object = 'term' === $kind ? get_term( $id ) : get_post( $id );

		if ( ! $object instanceof \WP_Post && ! $object instanceof \WP_Term ) {
			return false;
		}

		/**
		 * Whether a menu item whose label is its linked object's title shows the sibling's title in the visitor's
		 * language. Return false to keep labels as typed. Asked only for items this rule would relabel.
		 *
		 * @hook perflocale/menu/label_follows_language
		 * @since 1.0.8.1
		 * @param bool                $follow   Default true.
		 * @param \WP_Post|\WP_Block  $item     Classic menu item (nav_menu_item post) or Navigation block item.
		 * @param string              $label    The label it shows without this rule.
		 * @param \WP_Post|\WP_Term   $object   The object the item links to.
		 * @param string              $language The visitor's language slug.
		 */
		return ! apply_filters( 'perflocale/menu/label_follows_language', true, $item, $label, $object, $lang );
	}

	/**
	 * Collect [block, object id, 'post'|'term'] for linked items, submenus included.
	 *
	 * @param iterable<mixed>                                    $blocks Block list.
	 * @param array<int, array{0: \WP_Block, 1: int, 2: string}> $items  Collector (by reference).
	 * @param int                                                $depth  Nesting depth.
	 * @return void
	 */
	private static function collect( iterable $blocks, array &$items, int $depth ): void {
		if ( $depth >= self::MAX_DEPTH ) {
			return;
		}

		foreach ( $blocks as $block ) {
			if ( ! $block instanceof \WP_Block ) {
				continue;
			}

			if ( $block->name === 'core/navigation-link' || $block->name === 'core/navigation-submenu' ) {
				$attrs = $block->attributes;
				$id    = isset( $attrs['id'] ) && is_numeric( $attrs['id'] ) ? (int) $attrs['id'] : 0;
				$kind  = isset( $attrs['kind'] ) && is_string( $attrs['kind'] ) ? $attrs['kind'] : 'post-type';

				if ( $id > 0 && ( $kind === 'post-type' || $kind === 'taxonomy' ) ) {
					$items[] = [ $block, $id, $kind === 'taxonomy' ? 'term' : 'post' ];
				}
			}

			// Core's default is array(): iterable either way.
			self::collect( $block->inner_blocks, $items, $depth + 1 );
		}
	}

	/**
	 * The published sibling post's title when $label is the saved post's title, else ''.
	 *
	 * @param string $label   Saved label.
	 * @param int    $id      Saved post ID.
	 * @param int    $sibling Sibling post ID.
	 * @return string
	 */
	private static function post_label( string $label, int $id, int $sibling ): string {
		$post = get_post( $id );
		$sib  = get_post( $sibling );

		if ( ! $post instanceof \WP_Post || ! $sib instanceof \WP_Post || $sib->post_status !== 'publish' ) {
			return '';
		}

		// Raw or as shown: the editor stores the title it displayed (the_title, then decoded).
		if ( ! self::same( $label, $post->post_title ) && ! self::same( $label, self::shown( $post ) ) ) {
			return '';
		}

		return self::shown( $sib );
	}

	/**
	 * A post's title as the_title shows it.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	private static function shown( \WP_Post $post ): string {
		$title = apply_filters( 'the_title', $post->post_title, $post->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return is_string( $title ) ? $title : '';
	}

	/**
	 * The sibling term's name when $label is the saved term's name, else ''.
	 *
	 * @param string $label   Saved label.
	 * @param int    $id      Saved term ID.
	 * @param int    $sibling Sibling term ID.
	 * @return string
	 */
	private static function term_label( string $label, int $id, int $sibling ): string {
		$term = get_term( $id );
		$sib  = get_term( $sibling );

		if ( ! $term instanceof \WP_Term || ! $sib instanceof \WP_Term || ! self::same( $label, $term->name ) ) {
			return '';
		}

		return $sib->name;
	}

	/**
	 * Equal once entities are decoded and outer space trimmed (labels are stored HTML-escaped).
	 *
	 * @param string $label Saved label.
	 * @param string $title Object title.
	 * @return bool
	 */
	private static function same( string $label, string $title ): bool {
		$a = trim( html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return $a !== '' && $a === trim( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
