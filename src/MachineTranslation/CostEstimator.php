<?php
/**
 * Machine-translation cost estimate before dispatch.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The characters a bulk machine translation will send, before any spend, for the confirm dialogs and the budget
 * gate: SQL length sums, never a get_post() loop. Approximate (masking, provider tag wrapping, unsent placeholder-only
 * values, a skip-existing count that reserves nothing); the monthly usage counter is what enforces.
 */
final class CostEstimator {

	/**
	 * Longest meta value (characters) read whole when it may be serialized.
	 */
	private const META_WHOLE_MAX = 1024;

	/**
	 * Characters read from each end of a longer value that may be serialized.
	 */
	private const META_EDGE = 64;

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings    Plugin settings.
	 * @param string   $provider_id Provider requested for this run, empty for the configured provider.
	 */
	public function __construct( Settings $settings, public readonly string $provider_id = '' ) {
		$this->settings = $settings;
	}

	/**
	 * Estimate a posts bulk translation (BulkTranslateJob): pairs that already have a translation are skipped by the
	 * job, so their characters are subtracted.
	 *
	 * @param int[] $post_ids        Source post IDs.
	 * @param int[] $target_lang_ids Target language IDs.
	 * @param bool  $include_meta    Include MT-able meta characters (keys from
	 *                               the perflocale/mt/translatable_meta_keys
	 *                               registry, resolved per post type).
	 * @param bool  $as_user         For the current user: a translation it may not view counts as missing, not skipped.
	 * @return array<string, mixed> See summarize() for the envelope shape; `unknown` true when a read failed.
	 */
	public function estimate_posts( array $post_ids, array $target_lang_ids, bool $include_meta = false, bool $as_user = false ): array {
		global $wpdb;

		$post_ids        = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $i ): bool => $i > 0 ) ) );
		$target_lang_ids = array_values( array_unique( array_filter( array_map( 'intval', $target_lang_ids ), static fn( int $i ): bool => $i > 0 ) ) );

		if ( $post_ids === [] || $target_lang_ids === [] ) {
			return $this->summarize( 0, 0, 0 ) + self::builder_fields( 0 );
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return $this->unread() + self::builder_fields( 0 );
		}

		$types         = [];
		$chars_by_post = $this->chars_by_post( $post_ids, $include_meta, [], $types );
		$ph            = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// Pairs that exist (the job skips them): one join over each source group's sibling languages.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$links_table  = Schema::table( 'translation_links' );
		$groups_table = Schema::table( 'translation_groups' );
		$pairs        = null === $chars_by_post ? null : self::rows(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Replacements are assembled with array_merge()/unpacking, which WPCS cannot count; the %i table names lead, then the values in placeholder order.
			$wpdb->prepare(
				"SELECT l1.object_id AS source_id, l2.language_id, l2.object_id AS translation_id
				 FROM %i l1
				 INNER JOIN %i g ON g.id = l1.group_id AND g.type = 'post'
				 INNER JOIN %i l2 ON l2.group_id = l1.group_id
				 WHERE l1.object_id IN ({$ph})",
				array_merge( [ $links_table, $groups_table, $links_table ], $post_ids )
			)
		);
		// phpcs:enable

		if ( null === $chars_by_post || null === $pairs ) {
			return $this->unread() + self::builder_fields( 0 );
		}

		$existing = [];
		$hidden   = $as_user ? self::hidden_translations( $pairs ) : [];
		foreach ( $pairs as $p ) {
			if ( ! isset( $hidden[ self::to_int( $p['translation_id'] ?? 0 ) ] ) ) {
				$existing[ self::to_int( $p['source_id'] ?? 0 ) ][ self::to_int( $p['language_id'] ?? 0 ) ] = true;
			}
		}

		$chars    = 0;
		$items    = 0;
		$skipped  = 0;
		$layouts  = 0;
		$builders = BuilderLayout::names_by_post( array_keys( $chars_by_post ) );

		$missing  = [];

		foreach ( $chars_by_post as $pid => $post_chars ) {
			foreach ( $target_lang_ids as $lang_id ) {
				if ( isset( $existing[ $pid ][ $lang_id ] ) ) {
					++$skipped;
					continue;
				}
				$chars += $post_chars;
				++$items;
				$layouts        += isset( $builders[ $pid ] ) ? 1 : 0;
				$missing[ $pid ] = ( $missing[ $pid ] ?? 0 ) + 1;
			}
		}

		// The add-ons' texts, counted only for posts with a missing pair.
		$extra = [] === $missing ? [] : $this->extra_by_post( array_intersect_key( $types, $missing ) );

		if ( null === $extra ) {
			return $this->unread() + self::builder_fields( 0 );
		}

		foreach ( $extra as $pid => $n ) {
			$chars += $n * ( $missing[ $pid ] ?? 0 );
		}

		return $this->summarize( $chars, $items, $skipped ) + self::builder_fields( $layouts );
	}

	/**
	 * The linked translations of $pairs the current user may not view, as id => true (the sources are viewable).
	 *
	 * @param array<int, array<mixed>> $pairs Rows with source_id and translation_id.
	 * @return array<int, true>
	 */
	private static function hidden_translations( array $pairs ): array {
		$ids = [];

		foreach ( $pairs as $row ) {
			$id = \PerfLocale\Util\Scalar::int( $row['translation_id'] ?? 0 );

			if ( $id > 0 && $id !== \PerfLocale\Util\Scalar::int( $row['source_id'] ?? 0 ) ) {
				$ids[ $id ] = $id;
			}
		}

		$out = [];

		foreach ( array_chunk( array_values( $ids ), 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );

			foreach ( $chunk as $id ) {
				if ( ! \PerfLocale\Helper::user_can_view_object( $id ) ) {
					$out[ $id ] = true;
				}
			}

			\PerfLocale\Cache\CacheManager::release_runtime_posts( $chunk );
		}

		return $out;
	}

	/**
	 * The characters machine translation sends per post: title, content (not a page builder's copy) and excerpt, plus
	 * with $include_meta the values MetaTranslator sends for the registry's keys; a missing post counts nothing.
	 *
	 * @since 1.0.8
	 *
	 * @param int[]              $post_ids      Post IDs (positive, unique).
	 * @param bool               $include_meta  Include MT-able meta characters.
	 * @param int[]              $copy_not_sent Posts whose content is not sent either (their translation's builder holds the layout).
	 * @param array<int, string> $types         Set to the post type by post ID (for extra_by_post()).
	 * @return array<int, int>|null Characters by post ID; null when a read failed or did not run (unknown, never 0).
	 */
	public function chars_by_post( array $post_ids, bool $include_meta = false, array $copy_not_sent = [], array &$types = [] ): ?array {
		global $wpdb;

		if ( $post_ids === [] ) {
			return [];
		}

		$ph = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// One aggregate query over title, content and excerpt, the fields translate_post() sends.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql  = $wpdb->prepare(
			"SELECT ID, post_type,
			        ( CHAR_LENGTH(post_title) + CHAR_LENGTH(post_content) + CHAR_LENGTH(post_excerpt) ) AS chars,
			        CHAR_LENGTH(post_content) AS content_chars
			 FROM {$wpdb->posts}
			 WHERE ID IN ({$ph})",
			$post_ids
		);
		$rows = $wpdb instanceof \wpdb ? Readback::select( $wpdb, is_string( $sql ) ? $sql : null ) : null;

		if ( null === $rows ) {
			return null;
		}

		$chars_by_post = [];
		$type_by_post  = [];
		foreach ( $rows as $r ) {
			$chars_by_post[ (int) $r['ID'] ] = (int) $r['chars'];
			$type_by_post[ (int) $r['ID'] ]  = (string) $r['post_type'];
		}
		$types = $type_by_post;

		// A page builder's copy in post_content is not sent (translate_post()).
		$content = [] === $chars_by_post ? [] : array_column( $rows, 'content_chars', 'ID' );

		$owners = [] === $content ? [] : BuilderLayout::read_owners( array_values( $post_ids ) );

		// Unread ownership is unknown, never "owned": subtracting the content would count it as 0.
		if ( null === $owners ) {
			return null;
		}

		foreach ( $owners + array_fill_keys( $copy_not_sent, '' ) as $post_id => $builder ) {
			if ( isset( $chars_by_post[ $post_id ] ) ) {
				$chars_by_post[ $post_id ] -= \PerfLocale\Util\Scalar::int( $content[ $post_id ] ?? 0 );
			}
		}

		// Meta as MetaTranslator sends it: its own key resolution, once per post type (per-post registry expansions are
		// ignored); the first row per (post, key), non-blank strings only.
		$meta_translator = $include_meta && $chars_by_post !== [] ? $this->meta_translator() : null;

		if ( $meta_translator !== null ) {
			$keys_by_type = [];
			foreach ( array_unique( $type_by_post ) as $ptype ) {
				$keys = $meta_translator->get_mt_meta_keys( $ptype );
				if ( $keys !== [] ) {
					$keys_by_type[ $ptype ] = $keys;
				}
			}

			foreach ( $keys_by_type as $ptype => $keys ) {
				$ids_of_type = array_keys( array_filter( $type_by_post, static fn( string $t ): bool => $t === $ptype ) );
				if ( $ids_of_type === [] ) {
					continue;
				}
				$meta = self::meta_chars( $ids_of_type, $keys );

				if ( null === $meta ) {
					return null;
				}

				foreach ( $meta as $post_id => $chars ) {
					$chars_by_post[ $post_id ] = ( $chars_by_post[ $post_id ] ?? 0 ) + $chars;
				}
			}
		}

		// phpcs:enable

		return $chars_by_post;
	}

	/**
	 * Count only sent slots from a single row, keeping the post allowance separate from meta.
	 *
	 * @param int  $id           Source.
	 * @param bool $fields       Include custom fields.
	 * @param bool $owned        A builder holds the content.
	 * @param bool $keep_title   Leave the title alone.
	 * @param bool $keep_excerpt Leave the excerpt alone.
	 * @return array{post:int,extra:int,total:int}|null Null on an unread estimate; total includes extra.
	 */
	public function fill_chars( int $id, bool $fields, bool $owned, bool $keep_title, bool $keep_excerpt ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT post_type, CHAR_LENGTH(post_title) AS title_chars, CHAR_LENGTH(post_content) AS content_chars, CHAR_LENGTH(post_excerpt) AS excerpt_chars FROM %i WHERE ID = %d', $wpdb->posts, $id );
		$rows = Readback::select( $wpdb, $sql );
		if ( null === $rows || 1 !== count( $rows ) ) {
			return null;
		}

		$row  = $rows[0];
		$post = ( $keep_title ? 0 : self::to_int( $row['title_chars'] ) )
			+ ( $owned ? 0 : self::to_int( $row['content_chars'] ) )
			+ ( $keep_excerpt ? 0 : self::to_int( $row['excerpt_chars'] ) );
		$keys = $fields ? $this->meta_translator()?->get_mt_meta_keys( self::to_string( $row['post_type'] ) ) : [];

		if ( null === $keys ) {
			return null;
		}

		$meta  = [] === $keys ? [] : self::meta_chars( [ $id ], $keys );
		$extra = null === $meta ? null : $this->extra_by_post( [ $id => self::to_string( $row['post_type'] ) ] );

		return null === $meta || null === $extra ? null : [
			'post'  => $post,
			'extra' => $extra[ $id ],
			'total' => $post + ( $meta[ $id ] ?? 0 ) + $extra[ $id ],
		];
	}

	/**
	 * Characters sent with each post's own text by a `perflocale/machine_translation/after` listener (an add-on's).
	 *
	 * @since 1.0.8.2
	 *
	 * @param array<int, string> $types Post type by source post ID.
	 * @return array<int, int>|null Characters by post ID (0 when none); null when a listener could not read its texts.
	 */
	public function extra_by_post( array $types ): ?array {
		if ( [] === $types ) {
			return [];
		}

		$extra  = array_fill_keys( array_keys( $types ), 0 );
		$unread = false;
		$add    = static function ( $post_id, $chars ) use ( &$extra, &$unread ): void {
			$post_id = self::to_int( $post_id );

			if ( ! isset( $extra[ $post_id ] ) ) {
				return;
			}

			if ( null === $chars ) {
				$unread = true;
				return;
			}

			$extra[ $post_id ] += max( 0, self::to_int( $chars ) );
		};

		/**
		 * Fires to count the characters a machine translation of each post sends beyond its own text and meta (an
		 * add-on's texts sent after it), for estimates and a run's character limit. Callbacks only add: a money limit.
		 *
		 * @hook perflocale/mt/estimate_extra_chars
		 * @since 1.0.8.2
		 *
		 * @param array<int, string> $types Post type by source post ID (one page of posts).
		 * @param callable           $add   add( int $post_id, ?int $chars ): adds the characters (below 0 adds 0);
		 *                                  null means the texts could not be read, so the estimate is unknown.
		 */
		do_action( 'perflocale/mt/estimate_extra_chars', $types, $add );

		return $unread ? null : $extra;
	}

	/**
	 * The estimate's page builder fields: items whose builder layout is not sent, and the sentence for them.
	 *
	 * @param int $items Items.
	 * @return array{builder_layouts: int, builder_note: string}
	 */
	public static function builder_fields( int $items ): array {
		return [
			'builder_layouts' => max( 0, $items ),
			'builder_note'    => self::builder_note( $items ),
		];
	}

	/**
	 * The sentence for items whose page builder layout is not sent, or '' for none.
	 *
	 * @param int $items Items.
	 * @return string
	 */
	public static function builder_note( int $items ): string {
		if ( $items <= 0 ) {
			return '';
		}

		return sprintf(
			/* translators: %d: number of items (post and language pairs). */
			_n( 'The page builder layout of %d item is not included: machine translation does not send it.', 'The page builder layouts of %d items are not included: machine translation does not send them.', $items, 'perflocale' ),
			$items
		);
	}

	/**
	 * Meta characters MetaTranslator sends, per post, for one post type's keys.
	 *
	 * One SELECT; a long maybe-serialized value returns only its edges. First row per (post, key) counts.
	 *
	 * @param array<int, int> $ids_of_type Post IDs of the type.
	 * @param array<string>   $keys        The type's MT meta keys.
	 * @return array<int, int>|null Post ID => characters (posts with 0 left out); null when the read failed or did not run.
	 */
	private static function meta_chars( array $ids_of_type, array $keys ): ?array {
		global $wpdb;

		$idph  = implode( ',', array_fill( 0, count( $ids_of_type ), '%d' ) );
		$keyph = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// The blank test mirrors PHP's trim() character set. Replacements: the five bounds, then the IDs, then the keys.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = $wpdb->prepare(
			"SELECT post_id, meta_key, CHAR_LENGTH(meta_value) AS chars,
			        TRIM( REPLACE( REPLACE( REPLACE( REPLACE( REPLACE( meta_value, CHAR(9), '' ), CHAR(10), '' ), CHAR(13), '' ), CHAR(11), '' ), CHAR(0), '' ) ) = '' AS blank,
			        CASE WHEN LEFT( meta_value, 2 ) IN ( 'a:', 'O:', 'C:', 'b:', 'i:', 'd:', 's:', 'S:', 'E:', 'N;' ) AND CHAR_LENGTH(meta_value) <= %d THEN meta_value ELSE NULL END AS raw,
			        CASE WHEN LEFT( meta_value, 2 ) IN ( 'a:', 'O:', 'C:', 'b:', 'i:', 'd:', 's:', 'S:', 'E:', 'N;' ) AND CHAR_LENGTH(meta_value) > %d THEN LEFT( meta_value, %d ) ELSE NULL END AS head,
			        CASE WHEN LEFT( meta_value, 2 ) IN ( 'a:', 'O:', 'C:', 'b:', 'i:', 'd:', 's:', 'S:', 'E:', 'N;' ) AND CHAR_LENGTH(meta_value) > %d THEN SUBSTR( meta_value, -%d ) ELSE NULL END AS tail
			 FROM {$wpdb->postmeta}
			 WHERE post_id IN ({$idph}) AND meta_key IN ({$keyph})
			 ORDER BY meta_id ASC",
			array_merge( [ self::META_WHOLE_MAX, self::META_WHOLE_MAX, self::META_EDGE, self::META_WHOLE_MAX, self::META_EDGE ], $ids_of_type, $keys )
		);
		// phpcs:enable

		$meta_rows = $wpdb instanceof \wpdb ? Readback::select( $wpdb, is_string( $sql ) ? $sql : null ) : null;

		if ( null === $meta_rows ) {
			return null;
		}

		$out  = [];
		$seen = [];
		foreach ( $meta_rows as $mr ) {
			$post_id = self::to_int( $mr['post_id'] ?? 0 );
			$pk      = $post_id . '|' . self::to_string( $mr['meta_key'] ?? '' );
			if ( isset( $seen[ $pk ] ) ) {
				continue;
			}
			$seen[ $pk ] = true;

			$raw   = $mr['raw'] ?? null;
			$head  = $mr['head'] ?? null;
			$tail  = $mr['tail'] ?? null;
			$chars = self::to_int( $mr['chars'] ?? 0 );

			$blank = self::to_int( $mr['blank'] ?? 0 ) === 1;

			if ( ! $blank && is_string( $head ) && is_string( $tail ) ) {
				$chars = self::long_meta_chars( $chars, $head, $tail );
			} else {
				$chars = self::sent_meta_chars( $chars, $blank, is_string( $raw ) ? $raw : null );
			}

			if ( $chars > 0 ) {
				$out[ $post_id ] = ( $out[ $post_id ] ?? 0 ) + $chars;
			}
		}

		return $out;
	}

	/**
	 * Characters sent for a long maybe-serialized value, decided from its edges as is_serialized_string() would;
	 * an upper bound when the edges cannot settle it (wrong length, blank string, long number).
	 *
	 * @param int    $chars CHAR_LENGTH of the stored value.
	 * @param string $head  Its first META_EDGE characters.
	 * @param string $tail  Its last META_EDGE characters.
	 * @return int
	 */
	private static function long_meta_chars( int $chars, string $head, string $tail ): int {
		$end      = rtrim( $tail, " \t\n\r\0\x0B" );
		$trailing = strlen( $tail ) - strlen( $end );

		if ( strlen( $end ) < 2 || strlen( $head ) < 4 || ':' !== $head[1] ) {
			return $chars;
		}

		$last = substr( $end, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return $chars;
		}

		$token = $head[0];

		if ( 'a' === $token || 'O' === $token || 'E' === $token ) {
			return preg_match( '/^' . $token . ':[0-9]+:/', $head ) ? 0 : $chars;
		}

		if ( 's' !== $token || '"' !== substr( $end, -2, 1 ) || ! preg_match( '/^s:[0-9]+:/', $head ) ) {
			return $chars;
		}

		// Serialized: only a string whose header opens a quote unserializes to text.
		if ( ';' !== $last || ! preg_match( '/^s:([0-9]+):"/', $head, $m ) ) {
			return 0;
		}

		$text  = $chars - strlen( $m[0] ) - 2 - $trailing;
		$bytes = (int) $m[1];

		// UTF-8 text of $text characters takes $text to 4 x $text bytes.
		return $text > 0 && $bytes >= $text && $bytes <= 4 * $text ? $text : 0;
	}

	/**
	 * Characters MetaTranslator sends for one meta row.
	 *
	 * @param int         $chars CHAR_LENGTH of the stored value.
	 * @param bool        $blank The stored value is whitespace only.
	 * @param string|null $raw   The stored value when it may be serialized.
	 * @return int 0 when the value is not sent.
	 */
	private static function sent_meta_chars( int $chars, bool $blank, ?string $raw ): int {
		if ( $blank ) {
			return 0;
		}

		if ( $raw === null || ! is_serialized( $raw ) ) {
			return $chars;
		}

		// A serialized string unserializes to text and is sent; arrays, objects, numbers and bools are skipped.
		if ( ! is_serialized_string( $raw ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a serialized scalar string, classes refused.
		$value = unserialize( $raw, [ 'allowed_classes' => false ] );

		return is_string( $value ) && trim( $value ) !== '' ? \PerfLocale\Util\Utf8::length( $value ) : 0;
	}

	/**
	 * MetaTranslator for its key resolution, or null without the cache service (then no meta is counted).
	 *
	 * @return MetaTranslator|null
	 */
	private function meta_translator(): ?MetaTranslator {
		$cache = \PerfLocale\Plugin::get_instance()->get( 'cache' );

		if ( ! $cache instanceof \PerfLocale\Cache\CacheManager ) {
			return null;
		}

		return new MetaTranslator( $this->settings, new TranslationService( $this->settings, $cache ) );
	}

	/**
	 * A database value as an int (0 when it is not numeric).
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function to_int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * A database value as a string ('' when it is not scalar).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function to_string( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Estimate a strings bulk translation (BulkStringTranslateJob): with skip_existing, strings already translated for
	 * a language are subtracted; a plural row counts every form sent for a language with three or more forms.
	 *
	 * @param int[]|null $string_ids      String row IDs resolved by the caller; null when that read failed (unknown).
	 * @param int[]      $target_lang_ids Target language IDs.
	 * @param bool       $overwrite       Overwrite run (skip_existing=false).
	 * @return array<string, mixed> As estimate_posts().
	 */
	public function estimate_strings( ?array $string_ids, array $target_lang_ids, bool $overwrite = false ): array {
		global $wpdb;

		if ( null === $string_ids ) {
			return $this->unread();
		}

		$string_ids      = array_values( array_unique( array_filter( array_map( 'intval', $string_ids ), static fn( int $i ): bool => $i > 0 ) ) );
		$target_lang_ids = array_values( array_unique( array_filter( array_map( 'intval', $target_lang_ids ), static fn( int $i ): bool => $i > 0 ) ) );

		if ( $string_ids === [] || $target_lang_ids === [] ) {
			return $this->summarize( 0, 0, 0 );
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return $this->unread();
		}

		$strings_table = Schema::table( 'strings' );
		$st_table      = Schema::table( 'string_translations' );
		$sph           = implode( ',', array_fill( 0, count( $string_ids ), '%d' ) );
		$lph           = implode( ',', array_fill( 0, count( $target_lang_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Replacements are assembled with array_merge()/unpacking, which WPCS cannot count; the %i table names lead, then the values in placeholder order.
		$totals = self::rows(
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt, COALESCE( SUM( CHAR_LENGTH(original) ), 0 ) AS chars
				 FROM %i WHERE id IN ({$sph})",
				array_merge( [ $strings_table ], $string_ids )
			)
		);

		// Volume already translated per target language (skip_existing).
		$done = $overwrite ? [] : self::rows(
			$wpdb->prepare(
				"SELECT st.language_id, COUNT(*) AS cnt, COALESCE( SUM( CHAR_LENGTH(s.original) ), 0 ) AS chars
				 FROM %i st
				 INNER JOIN %i s ON s.id = st.string_id
				 WHERE st.string_id IN ({$sph}) AND st.language_id IN ({$lph}) AND st.translation <> ''
				 GROUP BY st.language_id",
				array_merge( [ $st_table, $strings_table ], $string_ids, $target_lang_ids )
			)
		);

		// Plural rows: one text per form 1..N-1 in a language with three or more forms. ' (plural)' has no LIKE wildcard.
		$plural_found = self::rows(
			$wpdb->prepare(
				"SELECT id, context, original FROM %i
				 WHERE id IN ({$sph}) AND ( context = 'plural' OR context LIKE %s )",
				array_merge( [ $strings_table ], $string_ids, [ '% (plural)' ] )
			)
		);

		if ( null === $totals || null === $done || null === $plural_found ) {
			return $this->unread();
		}

		$plural_rows = [];
		foreach ( $plural_found as $pr ) {
			$plural_rows[] = [
				'id'       => self::to_int( $pr['id'] ?? 0 ),
				'context'  => self::to_string( $pr['context'] ?? '' ),
				'original' => self::to_string( $pr['original'] ?? '' ),
			];
		}

		$plural_done = [];
		if ( ! $overwrite && $plural_rows !== [] ) {
			$pids = array_column( $plural_rows, 'id' );
			$pph  = implode( ',', array_fill( 0, count( $pids ), '%d' ) );

			$pairs_done = self::rows(
				$wpdb->prepare(
					"SELECT string_id, language_id FROM %i
					 WHERE string_id IN ({$pph}) AND language_id IN ({$lph}) AND translation <> ''",
					array_merge( [ $st_table ], $pids, $target_lang_ids )
				)
			);

			if ( null === $pairs_done ) {
				return $this->unread();
			}

			foreach ( $pairs_done as $pd ) {
				$plural_done[ self::to_int( $pd['language_id'] ?? 0 ) ][ self::to_int( $pd['string_id'] ?? 0 ) ] = true;
			}
		}
		// phpcs:enable

		$total_cnt   = self::to_int( $totals[0]['cnt'] ?? 0 );
		$total_chars = self::to_int( $totals[0]['chars'] ?? 0 );

		$chars   = 0;
		$items   = 0;
		$skipped = 0;

		$done_by_lang = [];
		foreach ( $done as $d ) {
			$done_by_lang[ self::to_int( $d['language_id'] ?? 0 ) ] = [
				'cnt'   => self::to_int( $d['cnt'] ?? 0 ),
				'chars' => self::to_int( $d['chars'] ?? 0 ),
			];
		}

		// Checked, not through the language cache: an unread language is unknown, a missing one sends no extra forms.
		$locales = [];

		if ( $plural_rows !== [] ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built above.
			$languages = self::rows( $wpdb->prepare( "SELECT id, locale, slug FROM %i WHERE id IN ({$lph})", array_merge( [ Schema::table( 'languages' ) ], $target_lang_ids ) ) );

			if ( null === $languages ) {
				return $this->unread();
			}

			foreach ( $languages as $language ) {
				$locale = self::to_string( $language['locale'] ?? '' );

				$locales[ self::to_int( $language['id'] ?? 0 ) ] = $locale !== '' ? $locale : self::to_string( $language['slug'] ?? '' );
			}
		}

		foreach ( $target_lang_ids as $lang_id ) {
			$d        = $done_by_lang[ $lang_id ] ?? [
				'cnt'   => 0,
				'chars' => 0,
			];
			$chars   += max( 0, $total_chars - $d['chars'] );
			$items   += max( 0, $total_cnt - $d['cnt'] );
			$skipped += $d['cnt'];

			$locale = $locales[ $lang_id ] ?? '';

			if ( $locale === '' ) {
				continue;
			}

			foreach ( $plural_rows as $row ) {
				if ( isset( $plural_done[ $lang_id ][ $row['id'] ] ) ) {
					continue;
				}

				$forms = \PerfLocale\Background\Jobs\BulkStringTranslateJob::plural_form_texts( $row['original'], $row['context'], $locale );

				if ( $forms === null ) {
					continue;
				}

				$sent = 0;
				foreach ( $forms as $form ) {
					$sent += \PerfLocale\Util\Utf8::length( $form['text'] );
				}

				$chars += $sent - \PerfLocale\Util\Utf8::length( $row['original'] );
			}
		}

		return $this->summarize( $chars, $items, $skipped );
	}

	/**
	 * What an estimate screen shows for an estimate with `unknown` set.
	 *
	 * @since 1.0.8.2
	 *
	 * @return string
	 */
	public static function unread_text(): string {
		return __( 'The size of the selection could not be read. Try again.', 'perflocale' );
	}

	/**
	 * The bulk dispatch veto for a size not read; the REST routes key their 503 on it.
	 *
	 * @since 1.0.8.2
	 *
	 * @return string
	 */
	public static function chars_unread_text(): string {
		return __( 'The size of this translation could not be read, so it was not started. Try again.', 'perflocale' );
	}

	/**
	 * The envelope of an estimate a read failed for: `unknown` true, nothing counted; the dispatch gate refuses it.
	 *
	 * @return array<string, mixed>
	 */
	private function unread(): array {
		return [ 'unknown' => true ] + $this->summarize( 0, 0, 0 );
	}

	/**
	 * The rows of exactly this SELECT, or null when it failed or did not run as sent.
	 *
	 * @param string|null $sql The prepare() result.
	 * @return list<array<string, mixed>>|null
	 */
	private static function rows( ?string $sql ): ?array {
		global $wpdb;

		return $wpdb instanceof \wpdb ? Readback::select( $wpdb, $sql ) : null;
	}

	/**
	 * A character count with the monthly budget context the confirm dialogs and the dispatch gate need.
	 *
	 * @param int $chars   Characters about to be sent.
	 * @param int $items   Translatable (source, language) work items.
	 * @param int $skipped Items skipped by the skip-existing rules.
	 * @return array{chars:int, items:int, skipped_existing:int, monthly_used:int, monthly_limit:int, monthly_remaining:int, would_exceed:bool, unknown?: true, usage_unread?: true}
	 */
	public function summarize( int $chars, int $items, int $skipped ): array {
		$budget = MtBudget::of( $this->settings, $this->provider_id );
		$limit  = $budget->limit;
		$read   = $budget->used();
		$used   = $read ?? $limit;

		// An unread counter is unknown, never a count: the gate refuses it and the screens show no usage.
		$unread = [
			'unknown'      => true,
			'usage_unread' => true,
		];

		return ( null === $read ? $unread : [] ) + [
			'chars'             => $chars,
			'items'             => $items,
			'skipped_existing'  => $skipped,
			'monthly_used'      => $used,
			'monthly_limit'     => $limit,
			'monthly_remaining' => $limit === 0 ? -1 : max( 0, $limit - $used ),
			// As TranslationService::would_exceed_limit(), including its used >= limit answer at chars 0.
			'would_exceed'      => $limit !== 0 && ( $used >= $limit || ( $used + $chars ) > $limit ),
		];
	}
}
