<?php
/**
 * The entries of an SEO plugin's sitemap page, loaded in groups.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Readback;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the links and the terms (with meta) or posts of a group of entries and their translations with a few statements,
 * and releases the group before the next. It only fills caches: an entry it does not know is read on its own. Of a post's
 * meta, which can be a page builder's whole layout, it reads the host's noindex row alone. Sitemap requests only.
 */
final class SitemapPage {

	/** Most entries of a group, and objects one statement reads: each can carry a large text. */
	public const ENTRIES = 100;

	/** Most posts of a group, translations included. */
	private const POSTS = 500;

	/**
	 * Object ID => place on the page.
	 *
	 * @var array<int, int>
	 */
	private readonly array $places;

	/**
	 * Entries of a group: their link lists, one per object and translation, fit in the request's memory cache.
	 *
	 * @var int
	 */
	private readonly int $size;

	/**
	 * Site the page is on.
	 *
	 * @var int
	 */
	private readonly int $blog;

	/**
	 * The group's objects, translations included.
	 *
	 * @var array<int, int>
	 */
	private array $group = [];

	/**
	 * First entry of the loaded group; -1 before the first.
	 *
	 * @var int
	 */
	private int $start = -1;

	/**
	 * What the group added to core's cache, by cache group.
	 *
	 * @var array<string, array<int>>
	 */
	private array $added = [];

	/**
	 * The host's noindex rows of posts, by post ID; a post not in it was not read.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $noindex = [];

	/**
	 * Site and state of the posts those rows were read in.
	 *
	 * @var string
	 */
	private string $stamp = '';

	/**
	 * Constructor.
	 *
	 * @param TranslationGroupRepository $repo      Translation links.
	 * @param ObjectType                 $type      Post or term.
	 * @param array<int, int>            $ids       Object IDs in the order the page lists them.
	 * @param int                        $languages Languages an object can have, switched-off ones too: they are in the link lists.
	 * @param string                     $key       Post meta key of the host's noindex; '' when it has none.
	 * @param bool                       $term_meta Whether the host's rules read term meta.
	 */
	public function __construct( private readonly TranslationGroupRepository $repo, private readonly ObjectType $type, array $ids, int $languages, private readonly string $key = '', private readonly bool $term_meta = true ) {
		$this->places = array_flip( array_values( array_unique( $ids ) ) );
		$this->size   = max( 1, min( self::ENTRIES, intdiv( ObjectType::Post === $type ? self::POSTS : CacheManager::STATIC_BATCH, max( 1, $languages ) ) ) );
		$this->blog   = get_current_blog_id();
	}

	/**
	 * Load the group of an entry, unless the loaded one holds it.
	 *
	 * @param ObjectType $type Post or term.
	 * @param int        $id   The entry's object.
	 * @return bool Whether a group was loaded now.
	 */
	public function reach( ObjectType $type, int $id ): bool {
		$place = $type === $this->type ? $this->places[ $id ] ?? null : null;

		if ( null === $place || get_current_blog_id() !== $this->blog ) {
			return false;
		}

		// At a multiple of the size: entries in another order do not start a group each.
		$start = $place - $place % $this->size;

		if ( $start === $this->start ) {
			return false;
		}

		$this->release();

		$this->start = $start;
		$group       = array_keys( array_slice( $this->places, $start, $this->size, true ) );
		$all         = array_combine( $group, $group );

		$this->repo->prime_translations( $type, $group );

		$opted_out = ObjectType::Post === $type ? Helper::seo_excluded_post_ids() : [];

		foreach ( $group as $entry ) {
			// An entry opted out of SEO names no alternates.
			if ( isset( $opted_out[ $entry ] ) ) {
				continue;
			}

			foreach ( $this->repo->get_translations( $entry, $type ) as $link ) {
				$sibling = Scalar::int( Scalar::prop( $link, 'object_id' ) );

				if ( $sibling > 0 ) {
					$all[ $sibling ] = $sibling;
				}
			}
		}

		// The entries' lists may still be in memory and those of their translations dropped.
		$this->repo->prime_translations( $type, $all );
		$this->group = $all;
		$this->stamp = self::stamp();

		if ( ObjectType::Post === $type ) {
			$this->added['posts'] = _get_non_cached_ids( array_values( $all ), 'posts' );
			_prime_post_caches( array_values( $all ), false, false );
			$this->read_noindex( array_values( $all ) );

			return true;
		}

		$this->added['terms'] = _get_non_cached_ids( array_values( $all ), 'terms' );
		_prime_term_caches( array_values( $all ), false );
		$this->added['term_meta'] = $this->term_meta ? self::load_meta( $all ) : [];

		return true;
	}

	/**
	 * The loaded group's objects, translations included.
	 *
	 * @return array<int, int>
	 */
	public function group(): array {
		return $this->group;
	}

	/**
	 * The current site and its last change of a post or post meta: core sets that time on each.
	 *
	 * @return string
	 */
	private static function stamp(): string {
		return get_current_blog_id() . ':' . wp_cache_get_last_changed( 'posts' );
	}

	/**
	 * Whether what was read with the group still holds: the same site, and no post or post meta was written since.
	 *
	 * @return bool
	 */
	public function current(): bool {
		return self::stamp() === $this->stamp;
	}

	/**
	 * Whether the page lists an object.
	 *
	 * @param int $id Object ID.
	 * @return bool
	 */
	public function lists( int $id ): bool {
		return isset( $this->places[ $id ] );
	}

	/**
	 * How many languages the link lists can hold: every one of the site, switched-off ones too.
	 *
	 * @return int
	 */
	public static function languages(): int {
		return count( ( new LanguageRepository( Plugin::get_instance()->cache() ) )->find_all() );
	}

	/**
	 * Whether a core filter runs for the host's own query, which hands over a page's entries nowhere else. Called by the
	 * filter's callback.
	 *
	 * @param string $provider The host's class.
	 * @param string $core     Core's function with the filter.
	 * @param string $method   The host's method that calls it.
	 * @return bool
	 */
	public static function loads_page_of( string $provider, string $core = 'update_meta_cache', string $method = 'get_posts' ): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- This method, the callback, WP_Hook, apply_filters(), core's function, its caller.
		$calls = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 6 );

		return ( $calls[4]['function'] ?? '' ) === $core && ( $calls[5]['function'] ?? '' ) === $method && ( $calls[5]['class'] ?? '' ) === $provider;
	}

	/**
	 * Load the link lists of a page's entries, for a host that lists them all before it renders one: in one call, or the
	 * lists of their translations would push the first ones out of the request's memory cache.
	 *
	 * @param TranslationGroupRepository $repo Translation links.
	 * @param ObjectType                 $type Post or term.
	 * @param array<int, int>            $ids  Object IDs; those past the cache's size are read at their entry.
	 * @return void
	 */
	public static function prime_links( TranslationGroupRepository $repo, ObjectType $type, array $ids ): void {
		$repo->prime_translations( $type, array_slice( $ids, 0, CacheManager::STATIC_BATCH ) );
	}

	/**
	 * Read the host's noindex rows of posts. After a failed read they stay unknown.
	 *
	 * @param array<int, int> $ids Post IDs.
	 * @return void
	 */
	private function read_noindex( array $ids ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( '' === $this->key ) {
			return;
		}

		$rows = Readback::select( $wpdb, $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE meta_key = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY meta_id ASC', $wpdb->postmeta, $this->key, ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Placeholders built from the list.

		if ( null === $rows ) {
			return;
		}

		$this->noindex = array_fill_keys( $ids, [] ) + $this->noindex;

		foreach ( $rows as $row ) {
			// The column's collation also finds the key in other letter case.
			if ( $row['meta_key'] === $this->key ) {
				$this->noindex[ Scalar::int( $row['post_id'] ) ][] = $row['meta_value'];
			}
		}
	}

	/**
	 * The translations a post sitemap leaves out (IndexableSibling::sitemap_skips()), and those whose noindex rows could not
	 * be read. The host's rule gets the rows read here from get_post_meta(), so the rest of a post's meta stays in the
	 * database; the answer of any other callback on that filter wins.
	 *
	 * @param object[]            $links   Translation links.
	 * @param callable(int): bool $noindex Host rule.
	 * @param bool                $whole   Whether the rule asks for all of a post's meta to find its key.
	 * @return array<int, true>
	 */
	public function skips( array $links, callable $noindex, bool $whole = false ): array {
		$ids = array_map( static fn( mixed $link ): int => Scalar::int( Scalar::prop( $link, 'object_id' ) ), array_values( $links ) );

		if ( ! $this->current() ) {
			$this->noindex = [];
			$this->stamp   = self::stamp();
			$this->read_noindex( get_current_blog_id() === $this->blog ? array_values( array_unique( [ ...$ids, ...$this->group ] ) ) : $ids );
		} elseif ( [] !== array_diff( $ids, array_keys( $this->noindex ) ) ) {
			$this->read_noindex( $ids );
		}

		$answer = function ( mixed $check, mixed $id, mixed $key, mixed $single ) use ( $whole ): mixed {
			$id   = Scalar::int( $id );
			$rows = null === $check && ( $key === $this->key || ( $whole && '' === $key ) ) && $this->current() ? $this->noindex[ $id ] ?? null : null;

			if ( null === $rows || '' === $key ) {
				return null === $rows || [] === $rows ? $rows ?? $check : [ $this->key => $rows ];
			}

			if ( [] === $rows && $single ) {
				// '' and not [ '' ]: metadata_exists() asks the same filter and must hear no. A registered default is core's to give.
				return '' === get_metadata_default( 'post', $id, $this->key, true ) ? '' : $check;
			}

			/** @var array<int, string> $stored */
			$stored = $rows;
			$rows   = array_map( 'maybe_unserialize', $stored );

			return $single ? [ $rows[0] ] : $rows;
		};

		add_filter( 'get_post_metadata', $answer, PHP_INT_MAX, 4 );

		try {
			return array_fill_keys( array_diff( $ids, array_keys( $this->noindex ) ), true ) + IndexableSibling::sitemap_skips( $links, fn( int $id ): bool => isset( $this->noindex[ $id ] ) && $noindex( $id ) );
		} finally {
			remove_filter( 'get_post_metadata', $answer, PHP_INT_MAX );
		}
	}

	/**
	 * Load the meta of terms into core's cache, a hundred at a time, as update_meta_cache() does. That one stores "no meta"
	 * for every term of a failed read, so noindex ones would be listed; here they stay unread.
	 *
	 * @param array<int, int>  $ids    Term IDs.
	 * @param array<int, true> $unread Set to the terms whose meta could not be read.
	 * @return array<int, int> The terms whose meta this added.
	 */
	public static function load_meta( array $ids, array &$unread = [] ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$added = [];

		foreach ( array_chunk( _get_non_cached_ids( array_values( $ids ), 'term_meta' ), self::ENTRIES ) as $part ) {
			// Another plugin loads term meta itself.
			if ( null !== apply_filters( 'update_term_metadata_cache', null, $part ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
				continue;
			}

			$rows = Readback::select( $wpdb, $wpdb->prepare( 'SELECT term_id, meta_key, meta_value FROM %i WHERE term_id IN (' . implode( ',', array_fill( 0, count( $part ), '%d' ) ) . ') ORDER BY meta_id ASC', $wpdb->termmeta, ...$part ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Placeholders built from the list.

			if ( null === $rows ) {
				$unread += array_fill_keys( $part, true );
				continue;
			}

			$meta = array_fill_keys( $part, [] );

			foreach ( $rows as $row ) {
				$meta[ Scalar::int( $row['term_id'] ) ][ Scalar::str( $row['meta_key'] ) ][] = $row['meta_value'];
			}

			wp_cache_add_multiple( $meta, 'term_meta', DAY_IN_SECONDS );
			array_push( $added, ...$part );
		}

		return $added;
	}

	/**
	 * Forget what the last group added; also when the page ends. Not with a persistent cache: it would lose the entries for
	 * every request.
	 *
	 * @return void
	 */
	public function release(): void {
		foreach ( wp_using_ext_object_cache() ? [] : $this->added as $group => $ids ) {
			wp_cache_delete_multiple( $ids, $group );
		}

		$this->added   = [];
		$this->noindex = [];
	}

	/**
	 * `get_terms` on an SEO plugin's sitemap: load the links of a long page of terms at once. UrlConverter's preload leaves
	 * out lists of more than 500.
	 *
	 * @param mixed $terms      Terms found.
	 * @param mixed $taxonomies Taxonomies (unused).
	 * @param mixed $args       Term query arguments.
	 * @return mixed Unchanged.
	 */
	public static function prime_term_links( $terms, $taxonomies = null, $args = [] ) {
		if ( is_array( $terms ) && count( $terms ) > 500 && is_array( $args ) && Scalar::int( $args['number'] ?? 0 ) > 0 ) {
			self::prime_links( Plugin::get_instance()->group_repo(), ObjectType::Term, self::term_ids( $terms ) );
		}

		return $terms;
	}

	/**
	 * The IDs in a list of terms; anything else is skipped.
	 *
	 * @param mixed $terms Terms.
	 * @return array<int, int>
	 */
	public static function term_ids( mixed $terms ): array {
		$ids = [];

		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( $term instanceof \WP_Term && $term->term_id > 0 ) {
				$ids[] = $term->term_id;
			}
		}

		return $ids;
	}
}
