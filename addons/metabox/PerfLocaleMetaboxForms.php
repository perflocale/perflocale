<?php
/**
 * PerfLocale Meta Box addon: the option lists of Meta Box forms.
 *
 * Loaded by PerfLocaleMetabox when the first field is drawn, or with a post list outside a form (search, revisions).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A stored value missing from its field's list is lost on the next save. Every stored post or term the drawn list lacks is
 * added to that one form; post lists without a limit show every active language, all others the page's.
 */
final class PerfLocaleMetaboxForms {

	/** Nesting read in a stored value. */
	private const MAX_DEPTH = 16;

	/**
	 * Attach once per request.
	 *
	 * @return void
	 */
	public static function serve(): void {
		if ( has_filter( 'rwmb_html', [ self::class, 'add_stored' ] ) ) {
			return;
		}

		self::separate_lists();
		add_filter( 'perflocale/query/include_all_languages', [ self::class, 'all_languages' ], 10, 2 );
		// First, so what the site changes in the HTML stays.
		add_filter( 'rwmb_html', [ self::class, 'add_stored' ], PHP_INT_MIN, 3 );
	}

	/**
	 * `perflocale/query/include_all_languages`: Meta Box's own post lists, which it marks with the field's id.
	 *
	 * Its list cache has neither the language nor the user in the key, so what is stored for one person never goes in here.
	 *
	 * @param mixed $all   Whether every language is included.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public static function all_languages( mixed $all, mixed $query = null ): mixed {
		if ( $all || ! $query instanceof \WP_Query || '' === $query->get( 'mb_field_id' ) ) {
			return $all;
		}

		self::separate_lists();

		// The field's own stored posts, asked for by id.
		if ( ! empty( $query->get( 'post__in' ) ) ) {
			return true;
		}

		// A limited list keeps the page's language, or other languages would fill it. The search is not a form's list.
		$limit = $query->get( 'showposts' ) ? $query->get( 'showposts' ) : $query->get( 'posts_per_page' );

		if ( -1 !== ( is_numeric( $limit ) ? (int) $limit : 0 ) && empty( $query->get( 'nopaging' ) ) && ! doing_action( 'wp_ajax_rwmb_get_posts' ) && ! doing_action( 'wp_ajax_nopriv_rwmb_get_posts' ) ) {
			return $all;
		}

		if ( [] === self::active_languages() ) {
			return $all;
		}

		$query->set( 'perflocale_active_languages', true );

		if ( ! has_filter( 'posts_clauses', [ self::class, 'active_only' ] ) ) {
			add_filter( 'posts_clauses', [ self::class, 'active_only' ], 10, 2 );
		}

		return true;
	}

	/**
	 * Keep the post lists of this request out of Meta Box's persistent cache: wp-admin's list has the same key and also
	 * holds the posts of switched-off languages.
	 *
	 * @return void
	 */
	private static function separate_lists(): void {
		if ( ! is_admin() || wp_doing_ajax() ) {
			wp_cache_add_non_persistent_groups( 'meta-box-post-field' );
		}
	}

	/**
	 * `posts_clauses` for all_languages(): no post of a language that is switched off.
	 *
	 * @param mixed $clauses SQL clauses.
	 * @param mixed $query   The query.
	 * @return mixed
	 */
	public static function active_only( mixed $clauses, mixed $query = null ): mixed {
		$active = self::active_languages();

		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Query || true !== $query->get( 'perflocale_active_languages' ) || [] === $active ) {
			return $clauses;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;

		$links             = \PerfLocale\Database\Schema::table( 'translation_links' );
		$where             = is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '';
		$clauses['where']  = $where . " AND NOT EXISTS ( SELECT 1 FROM {$links} AS pl_mb WHERE pl_mb.type = 'post' AND pl_mb.object_id = {$wpdb->posts}.ID";
		$clauses['where'] .= ' AND pl_mb.language_id NOT IN (' . implode( ',', $active ) . ') )';

		return $clauses;
	}

	/**
	 * `rwmb_html`: add the stored posts or terms the drawn list lacks, to this person's form only.
	 *
	 * Meta Box reads them itself, by id: its rules for type, status, reading right and label apply.
	 *
	 * @param mixed $html  The field as drawn.
	 * @param mixed $field Field settings with the options drawn.
	 * @param mixed $meta  Stored value.
	 * @return mixed
	 */
	public static function add_stored( mixed $html, mixed $field = null, mixed $meta = null ): mixed {
		$call = [ 'RWMB_Field', 'call' ];

		if ( ! is_string( $html ) || ! is_array( $field ) || ! in_array( $field['type'] ?? '', [ 'post', 'taxonomy', 'taxonomy_advanced' ], true ) || ! is_array( $field['options'] ?? null ) || ! is_callable( $call ) ) {
			return $html;
		}

		$stored  = self::ids( $meta );
		$missing = array_values( array_diff( $stored, array_keys( $field['options'] ) ) );
		$options = $field['options'];

		if ( [] !== $missing ) {
			// Asked for by id: the site's limit and page do not count.
			$by_id               = $field;
			$by_id['ajax']       = true;
			$by_id['query_args'] = array_diff_key( (array) ( $field['query_args'] ?? [] ), array_flip( [ 'showposts', 'paged', 'offset' ] ) );
			$found               = $call( $by_id, 'query', $missing );
			$options            += is_array( $found ) ? $found : [];
		}

		if ( 'select_tree' === ( $field['field_type'] ?? '' ) ) {
			$options = self::reachable( $options, $stored );
			// One select a level, and a browser sends its last selected option: the page's own items stay last and win.
			$options = array_filter( $options, static fn( mixed $option, int|string $id ): bool => ( $field['options'][ $id ] ?? null ) !== $option, ARRAY_FILTER_USE_BOTH ) + $options;
		}

		if ( $options === $field['options'] ) {
			return $html;
		}

		$field['options'] = $options;
		$drawn            = $call( $field, 'html', $meta );

		if ( ! is_string( $drawn ) ) {
			return $html;
		}

		// Meta Box marks only the first tree of a request as required.
		if ( str_contains( $html, ' required=' ) && ! str_contains( $drawn, ' required=' ) ) {
			$drawn = (string) preg_replace( '/<select(?=[\s>])/', '<select required="1"', $drawn, 1 );
		}

		// A clone's HTML starts with its wrapper and sort icon (RWMB_Clone::html()).
		return ( preg_match( "#^<div class='rwmb-clone [^']*'>(?:<a [^>]*></a>)?#", $html, $wrapper ) ? $wrapper[0] : '' ) . $drawn;
	}

	/**
	 * Options for Meta Box's select tree, which draws from the top level down: a stored item under a parent that is not
	 * listed starts at the top.
	 *
	 * @param array<mixed>      $options Options by id.
	 * @param array<int|string> $stored  Stored ids.
	 * @return array<mixed>
	 */
	private static function reachable( array $options, array $stored ): array {
		foreach ( $stored as $id ) {
			// As many steps as options: a parent loop ends.
			for ( $i = count( $options ); $i > 0 && is_array( $options[ $id ] ?? null ); $i-- ) {
				$parent = $options[ $id ]['parent'] ?? 0;

				if ( ! is_numeric( $parent ) || (int) $parent <= 0 ) {
					break;
				}

				if ( ! isset( $options[ (int) $parent ] ) ) {
					$options[ $id ]['parent'] = 0;
					break;
				}

				$id = (int) $parent;
			}
		}

		return $options;
	}

	/**
	 * The active languages' ids; empty when they could not be read.
	 *
	 * @return array<int, int>
	 */
	private static function active_languages(): array {
		/** @var \PerfLocale\Database\Repository\LanguageRepository $repo */
		$repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$ids  = [];

		foreach ( $repo->get_active() as $language ) {
			if ( is_numeric( $language->id ?? null ) ) {
				$ids[] = (int) $language->id;
			}
		}

		return $ids;
	}

	/**
	 * The ids in a stored value.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting so far.
	 * @return array<int|string>
	 */
	private static function ids( mixed $value, int $depth = 0 ): array {
		if ( is_array( $value ) ) {
			return $depth < self::MAX_DEPTH ? array_merge( ...array_map( static fn( mixed $v ): array => self::ids( $v, $depth + 1 ), array_values( $value ) ) ) : [];
		}

		return is_scalar( $value ) ? array_filter( explode( ',', str_replace( ' ', '', (string) $value ) ), 'is_numeric' ) : [];
	}
}
