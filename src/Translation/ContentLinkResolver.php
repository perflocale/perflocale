<?php
/**
 * Resolves links to this site's posts to their published translation, in one batched read.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Database\Schema;
use PerfLocale\Plugin;
use PerfLocale\Resync\MarkupRemoval;
use PerfLocale\Router\LanguageRouter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A link maps only when it equals get_permalink() of a published post in the source post's language whose translation
 * in the target language is published (same type). Cold: loaded by ContentLinks on a translation write only.
 *
 * @since 1.0.8.3
 * @internal
 */
final class ContentLinkResolver {

	/** Keys per resolution query. */
	private const CHUNK = 500;

	/** Keys one link may add (a long query string adds no unbounded IN list). */
	private const KEYS_PER_LINK = 24;

	/** Page tree levels primed. */
	private const MAX_LEVELS = 20;

	/**
	 * Source post ID.
	 *
	 * @var int
	 */
	private int $source_id;

	/**
	 * Target language ID (0: none).
	 *
	 * @var int
	 */
	private int $target_lang_id;

	/**
	 * Host => true for this site's language hosts.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $hosts = null;

	/**
	 * Query vars that name a post, see query_vars().
	 *
	 * @var array<string, true>|null
	 */
	private ?array $query_vars = null;

	/**
	 * The languages' front page paths, see roots().
	 *
	 * @var array<string, true>|null
	 */
	private ?array $roots = null;

	/**
	 * Whether a resolution read failed.
	 *
	 * @var bool
	 */
	public bool $failed = false;

	/**
	 * Resolver for one write.
	 *
	 * @param int    $source_id   Source post ID.
	 * @param string $target_lang Target language slug.
	 */
	public function __construct( int $source_id, string $target_lang ) {
		$this->source_id = $source_id;
		$lang            = Plugin::get_instance()->lang_repo()->find_by_slug( $target_lang );

		$this->target_lang_id = isset( $lang->id ) && is_numeric( $lang->id ) ? (int) $lang->id : 0;
	}

	/**
	 * The parts of a link to this site, else null. Decoded as a browser does (CODING-RULES E).
	 *
	 * @param string $raw Raw attribute or JSON value.
	 * @return array{url: string, host: string, path: string, query: list<string>, frag: string|null}|null Host '' = root-relative.
	 */
	public function parts( string $raw ): ?array {
		$url = MarkupRemoval::url_target( $raw );

		// A backslash is a slash to a browser in http URLs: never ours to read.
		if ( '' === $url || str_contains( $url, '\\' ) || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return null;
		}

		$relative = '/' === $url[0] && ! str_starts_with( $url, '//' );

		if ( ! $relative && ! str_starts_with( $url, '//' ) && 1 !== preg_match( '#^https?://#i', $url ) ) {
			return null;
		}

		$p = $relative ? wp_parse_url( $url ) : wp_parse_url( str_starts_with( $url, '//' ) ? 'http:' . $url : $url );

		if ( ! is_array( $p ) || isset( $p['user'] ) || isset( $p['pass'] ) || ( $relative ? isset( $p['host'] ) : ! isset( $p['host'] ) ) ) {
			return null;
		}

		$host = '';

		if ( ! $relative ) {
			$home_port = wp_parse_url( \PerfLocale\Util\Scalar::str( get_option( 'home' ) ), PHP_URL_PORT );

			if ( ( $p['port'] ?? null ) !== ( is_int( $home_port ) ? $home_port : null ) || str_contains( (string) $p['host'], '%' ) ) {
				return null;
			}

			$host = LanguageRouter::normalize_host( (string) $p['host'] );

			if ( ! isset( $this->hosts()[ $host ] ) ) {
				return null;
			}
		}

		$frag = null;
		$hash = strpos( $url, '#' );

		if ( false !== $hash ) {
			$frag = substr( $url, $hash + 1 );
		}

		$query = (string) ( $p['query'] ?? '' );

		return [
			'url'   => $url,
			'host'  => $host,
			'path'  => (string) ( $p['path'] ?? '/' ),
			'query' => '' === $query ? [] : explode( '&', $query ),
			'frag'  => $frag,
		];
	}

	/**
	 * Each internal link's target, and why the others stay: link key => hit.
	 *
	 * @param array<string, array{parts: array{url: string, host: string, path: string, query: list<string>, frag: string|null}, id?: int, join?: bool}> $links Key => parts (+ nav `id`, `join` false: no joiner allowed).
	 * @return array<string, array{linked: int, target: int, url: string}|array{linked: int, reason: string}> A hit with `reason` stays unmapped.
	 */
	public function resolve( array $links ): array {
		if ( 0 === $this->target_lang_id || [] === $links ) {
			return [];
		}

		$ids   = [];
		$slugs = [];
		$keys  = [];

		foreach ( $links as $k => $link ) {
			[ $l_ids, $l_slugs ] = $this->keys( $link['parts'], $link['id'] ?? 0 );
			$keys[ $k ]          = [ $l_ids, $l_slugs ];
			$ids                += array_fill_keys( $l_ids, true );
			$slugs              += array_fill_keys( $l_slugs, true );
		}

		$found = $this->lookup( array_keys( $ids ), array_map( 'strval', array_keys( $slugs ) ) );

		if ( null === $found || [] === $found['rows'] ) {
			return [];
		}

		$this->prime( $found );

		$out = [];

		foreach ( $links as $k => $link ) {
			[ $l_ids, $l_slugs ] = $keys[ $k ];
			$cands               = $l_ids;

			foreach ( $l_slugs as $slug ) {
				foreach ( $found['by_slug'][ $slug ] ?? [] as $sid ) {
					$cands[] = $sid;
				}
			}

			foreach ( array_unique( $cands ) as $sid ) {
				$row = $found['rows'][ $sid ] ?? null;

				if ( null === $row || ( isset( $link['id'] ) && $link['id'] > 0 && $link['id'] !== $sid ) ) {
					continue;
				}

				$kept = $this->kept( $link['parts'], $sid );

				if ( null === $kept ) {
					continue;
				}

				// A link to a translation already, or to a post in a third language, is not this write's to map.
				if ( $row['lang'] !== $found['source_lang'] ) {
					if ( $row['lang'] !== $this->target_lang_id ) {
						$out[ $k ] = [
							'linked' => $sid,
							'reason' => 'other_language',
						];
					}

					break;
				}

				if ( 0 === $row['target'] || ! $row['same_type'] ) {
					$out[ $k ] = [
						'linked' => $sid,
						'reason' => 'no_translation',
					];
					break;
				}

				$target = 'publish' === $row['status'] ? get_permalink( $row['target'] ) : '';

				if ( ! is_string( $target ) || '' === $target || null === $this->parts( $target ) ) {
					$out[ $k ] = [
						'linked' => $sid,
						'reason' => 'not_published',
					];
					break;
				}

				if ( [] !== $kept && str_contains( $target, '?' ) && false === ( $link['join'] ?? true ) ) {
					break;
				}

				$out[ $k ] = [
					'linked' => $sid,
					'target' => $row['target'],
					'url'    => $target . ( [] !== $kept ? ( str_contains( $target, '?' ) ? '&' : '?' ) . implode( '&', $kept ) : '' ) . ( null !== $link['parts']['frag'] ? '#' . $link['parts']['frag'] : '' ),
				];
				break;
			}
		}

		return $out;
	}

	/**
	 * The query pieces kept when the link equals get_permalink( $sid ), else null.
	 *
	 * @param array{url: string, host: string, path: string, query: list<string>, frag: string|null} $link Link parts.
	 * @param int                                                                                    $sid  Linked post ID.
	 * @return list<string>|null
	 */
	private function kept( array $link, int $sid ): ?array {
		$own = get_permalink( $sid );
		$own = is_string( $own ) ? $this->parts( $own ) : null;

		if ( null === $own || ( '' !== $link['host'] && $link['host'] !== $own['host'] ) ) {
			return null;
		}

		$args = self::args( $link['query'] );

		if ( null === $args ) {
			return null;
		}

		$own_args = self::args( $own['query'] );
		$lang_var = \PerfLocale\Router\UrlConverter::query_var();

		// Query mode: `?lang=` names the link's language, which the target's address names itself. The default language's
		// permalink has none; a link that names another language is not a link to this post.
		if ( isset( $args[ $lang_var ] ) && ! isset( $own_args[ $lang_var ] ) && 'query' === Plugin::get_instance()->settings()->get_url_mode() ) {
			$default = Plugin::get_instance()->lang_repo()->get_default();

			if ( null === $default || strtolower( Plugin::get_instance()->settings()->get_url_prefix( $default ) ) !== strtolower( $args[ $lang_var ][0] ) ) {
				return null;
			}

			unset( $args[ $lang_var ] );
			$link['query'] = self::without( $link['query'], [ $lang_var ] );
		}

		$path = self::path( $link['path'] );

		// `?p=N` / `?page_id=N` at the home path is the same post by core's query vars.
		if ( $path === self::path( \PerfLocale\Util\Scalar::str( wp_parse_url( \PerfLocale\Util\Scalar::str( get_option( 'home' ) ), PHP_URL_PATH ) ) ) && ! isset( $args[ \PerfLocale\Router\UrlConverter::DEFAULT_QUERY_VAR ] ) ) {
			foreach ( [ 'p', 'page_id' ] as $var ) {
				if ( isset( $args[ $var ] ) && (string) $sid === $args[ $var ][0] && ( 'p' === $var || 'page' === get_post_type( $sid ) ) ) {
					return $this->names_other( $args, [ $var => true ] ) ? null : self::without( $link['query'], [ $var ] );
				}
			}
		}

		if ( $path !== self::path( $own['path'] ) ) {
			return null;
		}

		// A post-naming query var the permalink lacks wins over the path in core's query (url_to_postid, WP_Query).
		if ( null === $own_args || $this->names_other( $args, $own_args ) ) {
			return null;
		}

		foreach ( $own_args as $name => [ $value ] ) {
			if ( ! isset( $args[ $name ] ) || $args[ $name ][0] !== $value ) {
				return null;
			}
		}

		return self::without( $link['query'], array_map( 'strval', array_keys( $own_args ) ) );
	}

	/**
	 * Whether the link's query names a post through a var not in $own.
	 *
	 * @param array<string, mixed> $args Link query args.
	 * @param array<string, mixed> $own  Names already accounted for.
	 * @return bool
	 */
	private function names_other( array $args, array $own ): bool {
		foreach ( array_keys( $this->query_vars() + [ 'attachment_id' => true ] ) as $name ) {
			if ( isset( $args[ $name ] ) && ! isset( $own[ $name ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Name => [ decoded value ] of query pieces; null when a name repeats.
	 *
	 * @param array<int, string> $pieces Pieces.
	 * @return array<string, array{0: string}>|null
	 * @phpstan-param list<string> $pieces
	 */
	private static function args( array $pieces ): ?array {
		$out = [];

		foreach ( $pieces as $piece ) {
			if ( '' === $piece ) {
				continue;
			}

			$pair = explode( '=', $piece, 2 );
			$name = urldecode( $pair[0] );

			if ( isset( $out[ $name ] ) ) {
				return null;
			}

			$out[ $name ] = [ urldecode( $pair[1] ?? '' ) ];
		}

		return $out;
	}

	/**
	 * The pieces whose name is not listed, in their order and bytes.
	 *
	 * @param array<int, string> $pieces Pieces.
	 * @param array<int, string> $names  Names left out.
	 * @return list<string>
	 * @phpstan-param list<string> $pieces
	 * @phpstan-param list<string> $names
	 */
	private static function without( array $pieces, array $names ): array {
		return array_values( array_filter( $pieces, static fn( string $piece ): bool => '' !== $piece && ! in_array( urldecode( explode( '=', $piece, 2 )[0] ), $names, true ) ) );
	}

	/**
	 * A path as compared: decoded, ASCII lower case, no trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function path( string $path ): string {
		return strtolower( rtrim( rawurldecode( $path ), '/' ) );
	}

	/**
	 * ID and slug keys of one link.
	 *
	 * @param array{url: string, host: string, path: string, query: list<string>, frag: string|null} $link Link parts.
	 * @param int                                                                                    $id   Navigation `id`, or 0.
	 * @return array{0: list<int>, 1: list<string>}
	 */
	private function keys( array $link, int $id ): array {
		$ids   = $id > 0 ? [ $id ] : [];
		$slugs = [];
		$home  = self::path( \PerfLocale\Util\Scalar::str( wp_parse_url( \PerfLocale\Util\Scalar::str( get_option( 'home' ) ), PHP_URL_PATH ) ) );
		$path  = self::path( $link['path'] );

		$front = \PerfLocale\Util\Scalar::int( get_option( 'page_on_front' ) );

		// The home address, or a language's (`/fr/`): the front page or its translation, by its permalink in kept().
		if ( $front > 0 && 'page' === get_option( 'show_on_front' ) && ( $path === $home || isset( $this->roots( $home )[ $path ] ) ) ) {
			$ids[] = $front;

			foreach ( Plugin::get_instance()->group_repo()->get_translations( $front, \PerfLocale\Enum\ObjectType::Post ) as $row ) {
				$ids[] = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'object_id' ) );
			}
		}

		$values = array_filter( explode( '/', rawurldecode( $link['path'] ) ), static fn( string $v ): bool => '' !== $v );
		$vars   = $this->query_vars();

		// Only the query vars core names a post by: other query values would add keys per link, not per post.
		foreach ( $link['query'] as $piece ) {
			$pair = explode( '=', $piece, 2 );

			if ( isset( $vars[ urldecode( $pair[0] ) ] ) ) {
				array_push( $values, ...array_filter( explode( '/', urldecode( $pair[1] ?? '' ) ), static fn( string $v ): bool => '' !== $v ) );
			}
		}

		foreach ( $values as $value ) {
			if ( \PerfLocale\Helper::is_ascii_digits( $value ) ) {
				$ids[] = (int) $value;
				continue;
			}

			$slugs[] = sanitize_title( $value );
			$dot     = strrpos( $value, '.' );

			if ( false !== $dot && $dot > 0 ) {
				$slugs[] = sanitize_title( substr( $value, 0, $dot ) );
			}
		}

		$ids   = array_slice( array_values( array_unique( array_filter( $ids, static fn( int $i ): bool => $i > 0 ) ) ), 0, self::KEYS_PER_LINK );
		$slugs = array_slice( array_values( array_unique( array_filter( $slugs, static fn( string $v ): bool => '' !== $v ) ) ), 0, self::KEYS_PER_LINK );

		return [ $ids, $slugs ];
	}

	/**
	 * Path => true for each language's front page in subdirectory mode (`<home>/<prefix>`), as path() gives them.
	 *
	 * @param string $home The home path.
	 * @return array<string, true>
	 */
	private function roots( string $home ): array {
		$settings = Plugin::get_instance()->settings();

		if ( null === $this->roots ) {
			$this->roots = [];

			foreach ( 'subdirectory' === $settings->get_url_mode() ? Plugin::get_instance()->lang_repo()->get_slug_map() : [] as $language ) {
				$this->roots[ $home . '/' . self::path( $settings->get_url_prefix( $language ) ) ] = true;
			}
		}

		return $this->roots;
	}

	/**
	 * Name => true for the query vars a plain permalink names a post by: `p`, `page_id`, `name`, `pagename` and each
	 * translatable type's own query var.
	 *
	 * @return array<string, true>
	 */
	private function query_vars(): array {
		if ( null !== $this->query_vars ) {
			return $this->query_vars;
		}

		$vars = [
			'p'        => true,
			'page_id'  => true,
			'name'     => true,
			'pagename' => true,
		];

		foreach ( Plugin::get_instance()->settings()->get_translatable_post_types() as $type ) {
			$object = get_post_type_object( (string) $type );

			if ( null !== $object && is_string( $object->query_var ) && '' !== $object->query_var ) {
				$vars[ $object->query_var ] = true;
			}
		}

		$this->query_vars = $vars;

		return $vars;
	}

	/**
	 * Published posts with a language for these keys, each with its translation in the target language; null when a read
	 * failed.
	 *
	 * @param array<int, int>    $ids   ID keys.
	 * @param array<int, string> $slugs Slug keys.
	 * @return array{rows: array<int, array{lang: int, target: int, status: string, same_type: bool}>, by_slug: array<string, list<int>>, authors: list<int>, source_lang: int}|null
	 * @phpstan-param list<int> $ids
	 * @phpstan-param list<string> $slugs
	 */
	private function lookup( array $ids, array $slugs ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			$this->failed = true;

			return null;
		}

		$types = array_values( array_filter( Plugin::get_instance()->settings()->get_translatable_post_types(), static fn( string $t ): bool => 'attachment' !== $t && is_post_type_viewable( $t ) ) );
		$out   = [
			'rows'        => [],
			'by_slug'     => [],
			'authors'     => [],
			'source_lang' => 0,
		];

		if ( [] === $types || ( [] === $ids && [] === $slugs ) ) {
			return $out;
		}

		$links = Schema::table( 'translation_links' );
		$in_t  = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// The source post's language from its own link row; link joins on the unique (type, object, language) and (group, language) keys.
		$base = "SELECT s.ID AS sid, s.post_name AS slug, s.post_author AS author, ls.language_id AS lang,
			( SELECT l0.language_id FROM %i l0 WHERE l0.type = 'post' AND l0.object_id = %d ) AS source_lang,
			t.ID AS tid, t.post_status AS tstatus, t.post_type AS ttype, s.post_type AS stype
			FROM %i s
			INNER JOIN %i ls ON ls.type = 'post' AND ls.object_id = s.ID
			LEFT JOIN %i lt ON lt.group_id = ls.group_id AND lt.language_id = %d AND lt.type = 'post'
			LEFT JOIN %i t ON t.ID = lt.object_id
			WHERE s.post_status = 'publish' AND s.post_type IN ($in_t)";
		$head = array_merge( [ $links, $this->source_id, $wpdb->posts, $links, $links, $this->target_lang_id, $wpdb->posts ], $types );
		$keys = array_merge( array_map( static fn( int $i ): array => [ 'ID', $i ], $ids ), array_map( static fn( string $s ): array => [ 'post_name', $s ], $slugs ) );

		foreach ( array_chunk( $keys, self::CHUNK ) as $chunk ) {
			$c_ids   = array_values( array_map( static fn( array $k ): int => (int) $k[1], array_filter( $chunk, static fn( array $k ): bool => 'ID' === $k[0] ) ) );
			$c_slugs = array_values( array_map( static fn( array $k ): string => (string) $k[1], array_filter( $chunk, static fn( array $k ): bool => 'post_name' === $k[0] ) ) );
			$parts   = [];
			$args    = [];

			if ( [] !== $c_ids ) {
				$parts[] = $base . ' AND s.ID IN (' . implode( ',', array_fill( 0, count( $c_ids ), '%d' ) ) . ')';
				$args    = array_merge( $args, $head, $c_ids );
			}

			if ( [] !== $c_slugs ) {
				$parts[] = $base . ' AND s.post_name IN (' . implode( ',', array_fill( 0, count( $c_slugs ), '%s' ) ) . ')';
				$args    = array_merge( $args, $head, $c_slugs );
			}

			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above; a write-time read, no cache layer fits.
			$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $parts ), $args ) );

			if ( '' !== self::db_error( $wpdb ) || ! is_array( $rows ) ) {
				$this->failed = true;

				return null;
			}

			foreach ( $rows as $row ) {
				$sid                       = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'sid' ) );
				$out['source_lang']        = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'source_lang' ) );
				$out['authors'][]          = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'author' ) );
				$out['rows'][ $sid ]       = [
					'lang'      => \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'lang' ) ),
					'target'    => \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'tid' ) ),
					'status'    => \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'tstatus' ) ),
					'same_type' => \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'ttype' ) ) === \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'stype' ) ),
				];
				$slug                      = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'slug' ) );
				$out['by_slug'][ $slug ] ??= [];

				if ( ! in_array( $sid, $out['by_slug'][ $slug ], true ) ) {
					$out['by_slug'][ $slug ][] = $sid;
				}
			}
		}

		return 0 === $out['source_lang'] ? array_merge( $out, [ 'rows' => [] ] ) : $out;
	}

	/**
	 * The connection's last error (read through a call: the reset before the query must not narrow it).
	 *
	 * @param \wpdb $db Connection.
	 * @return string
	 */
	private static function db_error( \wpdb $db ): string {
		return (string) $db->last_error;
	}

	/**
	 * Fills the caches get_permalink() reads, so it reads no row per link.
	 *
	 * @param array{rows: array<int, array{lang: int, target: int, status: string, same_type: bool}>, by_slug: array<string, list<int>>, authors: list<int>, source_lang: int} $found Lookup result.
	 * @return void
	 */
	private function prime( array $found ): void {
		$ids = array_values( array_unique( array_filter( array_merge( array_keys( $found['rows'] ), array_column( $found['rows'], 'target' ) ) ) ) );

		_prime_post_caches( $ids, false, false );
		// Languages and translated slugs of every linked post and target: get_permalink() then reads no row per link.
		if ( Plugin::get_instance()->has( 'url_converter' ) ) {
			Plugin::get_instance()->url_converter()->prime_menu_post_ids( $ids );
		} else {
			Plugin::get_instance()->group_repo()->prime_translations( \PerfLocale\Enum\ObjectType::Post, $ids );
		}

		$structure = \PerfLocale\Util\Scalar::str( get_option( 'permalink_structure' ) );

		if ( str_contains( $structure, '%author%' ) ) {
			cache_users( array_values( array_unique( $found['authors'] ) ) );
		}

		if ( str_contains( $structure, '%category%' ) ) {
			update_object_term_cache( $ids, 'post' );
		}

		// Page ancestors, one level per read.
		$level = $ids;

		for ( $i = 0; $i < self::MAX_LEVELS && [] !== $level; ++$i ) {
			$parents = [];

			foreach ( $level as $id ) {
				$post = get_post( $id );

				if ( $post instanceof \WP_Post && $post->post_parent > 0 ) {
					$parents[] = (int) $post->post_parent;
				}
			}

			$parents = array_values( array_unique( $parents ) );

			if ( [] !== $parents ) {
				_prime_post_caches( $parents, false, false );
			}

			$level = $parents;
		}
	}

	/**
	 * Host => true: the home host, every language host, and each language's subdomain in subdomain mode.
	 *
	 * @return array<string, true>
	 */
	private function hosts(): array {
		if ( null !== $this->hosts ) {
			return $this->hosts;
		}

		$home  = LanguageRouter::normalize_host( \PerfLocale\Util\Scalar::str( wp_parse_url( \PerfLocale\Util\Scalar::str( get_option( 'home' ) ), PHP_URL_HOST ) ) );
		$hosts = [ $home => true ];

		foreach ( array_keys( \PerfLocale\Router\HostMap::hosts() ) as $host ) {
			$hosts[ (string) $host ] = true;
		}

		if ( 'subdomain' === Plugin::get_instance()->settings()->get_url_mode() && '' !== $home ) {
			foreach ( array_keys( Plugin::get_instance()->lang_repo()->get_slug_map() ) as $slug ) {
				$hosts[ strtolower( (string) $slug ) . '.' . $home ] = true;
			}
		}

		unset( $hosts[''] );

		$this->hosts = $hosts;

		return $hosts;
	}
}
