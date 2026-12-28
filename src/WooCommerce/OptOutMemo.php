<?php
/**
 * WooCommerce inventory sync: the opt-out flags a request that is not a GET keeps for its repeated stock checks.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each id's own opt-out meta flag and parent, per blog, for InventorySync::is_sync_opted_out() outside a GET, and the
 * last check of a stock or field write (match()); required on first use. Kept InventorySync::COPY_EPOCH_REREAD seconds, at most 256 ids, then read again.
 */
final class OptOutMemo {

	/**
	 * Blog id => when started, the own flag per id and the parent per id (0: not a variation).
	 *
	 * @var array<int, array{at: float, own: array<int, bool>, parent: array<int, int>}>
	 */
	private array $blogs = [];

	/**
	 * Whether the id or its variation parent carries the opt-out meta flag.
	 *
	 * @param int      $id        Product or variation ID.
	 * @param int|null $parent_id Its parent when the caller read it (0: not a variation); null: kept or read here.
	 * @return bool
	 */
	public function flagged( int $id, ?int $parent_id ): bool {
		$blog = get_current_blog_id();

		if ( isset( $this->blogs[ $blog ] ) && microtime( true ) - $this->blogs[ $blog ]['at'] > InventorySync::COPY_EPOCH_REREAD ) {
			unset( $this->blogs[ $blog ] );
		}

		if ( $this->own( $blog, $id ) ) {
			return true;
		}

		$parent_id ??= $this->blogs[ $blog ]['parent'][ $id ] ?? ( get_post_type( $id ) === 'product_variation' ? (int) wp_get_post_parent_id( $id ) : 0 );

		if ( isset( $this->blogs[ $blog ] ) ) {
			$this->blogs[ $blog ]['parent'][ $id ] = $parent_id;
		}

		return $parent_id > 0 && $this->own( $blog, $parent_id );
	}

	/**
	 * One id's own meta flag, kept or read (a full memo starts again).
	 *
	 * @param int $blog Blog id.
	 * @param int $id   Post id.
	 * @return bool
	 */
	private function own( int $blog, int $id ): bool {
		if ( isset( $this->blogs[ $blog ]['own'][ $id ] ) ) {
			return $this->blogs[ $blog ]['own'][ $id ];
		}

		$flag = get_post_meta( $id, InventorySync::SYNC_OPTOUT_META, true ) === 'yes';

		if ( ! isset( $this->blogs[ $blog ] ) || count( $this->blogs[ $blog ]['own'] ) >= 256 ) {
			$this->blogs[ $blog ] = [
				'at'     => microtime( true ),
				'own'    => [],
				'parent' => [],
			];
		}

		$this->blogs[ $blog ]['own'][ $id ] = $flag;

		return $flag;
	}

	/**
	 * Products read again since this process last saw a match change elsewhere, per blog; no entry before the first.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $fresh = [];

	/**
	 * Products found without a matching variation and read again since then, per blog: "no such size" is proved once.
	 *
	 * @var array<int, array<int, true>>
	 */
	private static array $proved = [];

	/**
	 * The order stock change (InventorySyncHooks::order_stock_change()) and its finished lines when same_order() was last
	 * asked, per blog.
	 *
	 * @var array<int, array{0: int, 1: int}>
	 */
	private static array $orders = [];

	/**
	 * Whether an earlier line of the order whose stock changes now was matched already; notes that this one is. Only
	 * after a line finished since: an order that never closed (its go-ahead filter only asked, a throw) vouches for nothing.
	 *
	 * @param int $blog Blog id.
	 * @return bool
	 */
	public static function same_order( int $blog ): bool {
		$now  = [ InventorySyncHooks::order_stock_change(), InventorySyncHooks::order_stock_step() ];
		$last = self::$orders[ $blog ] ?? [ 0, 0 ];

		self::$orders[ $blog ] = $now;

		return 0 !== $now[0] && $now[0] === $last[0] && $now[1] > $last[1];
	}

	/**
	 * After a match changed elsewhere, drop what this process keeps of these products once: its matches and its copies of
	 * their children lists, posts and meta (with a persistent object cache from there too), read again in one go. The
	 * same change can have touched a product met only later, so each is read again before its next match.
	 *
	 * @param InventorySync   $sync    The sync.
	 * @param array<int, int> $parents Variable products about to be matched.
	 * @param int             $keep    Variation whose cached meta stays for match() to compare; 0 for none.
	 * @param bool            $changed Whether a change was just seen.
	 * @return void
	 */
	public static function reread( InventorySync $sync, array $parents, int $keep, bool $changed = false ): void {
		$blog = get_current_blog_id();

		if ( $changed || count( self::$fresh[ $blog ] ?? [] ) > 5000 ) {
			self::$fresh[ $blog ] = [];
			unset( self::$proved[ $blog ] );
		}

		$parents = isset( self::$fresh[ $blog ] ) ? array_values( array_diff( $parents, array_keys( self::$fresh[ $blog ] ) ) ) : [];

		if ( [] === $parents ) {
			$changed && $sync->forget_matches();
		} elseif ( self::refresh( $sync, $parents, $keep ) ) {
			// Not after a failed read: asked again at the next match.
			self::$fresh[ $blog ] += array_fill_keys( $parents, true );
		}
	}

	/**
	 * reread() without its bookkeeping.
	 *
	 * @param InventorySync   $sync    The sync.
	 * @param array<int, int> $parents Variable products, at least one.
	 * @param int             $keep    Variation whose cached meta stays; 0 for none.
	 * @return bool Whether their variations could be listed.
	 */
	private static function refresh( InventorySync $sync, array $parents, int $keep ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$sync->forget_matches();

		$names = array_map( static fn( int $id ): string => 'wc_product_children_' . $id, $parents );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_get_multiple( $names, 'transient', true );
		} else {
			$names = array_merge( ...array_map( static fn( string $name ): array => [ '_transient_' . $name, '_transient_timeout_' . $name ], $names ) );

			wp_cache_delete_multiple( $names, 'options' );
			\PerfLocale\Database\NotOptions::unlist( $names );
		}

		self::on_writer( $wpdb );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Past the cache on purpose; one %d per id.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'product_variation' AND post_parent IN (" . implode( ',', array_fill( 0, count( $parents ), '%d' ) ) . ')', $wpdb->posts, ...$parents ) );

		$read = '' === $wpdb->last_error;
		$ids  = array_values( array_diff( array_merge( $parents, array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ) ), [ $keep, 0 ] ) );

		wp_cache_delete_multiple( $ids, 'posts' );
		wp_cache_delete_multiple( $ids, 'post_meta' );

		self::forget_objects( $ids );
		_prime_post_caches( $ids, false, true );

		return $read;
	}

	/**
	 * Drop the product objects WooCommerce 10.5+ keeps for the request (it does so on its own hooks only). It hands out
	 * clones, so an object in use keeps its changes.
	 *
	 * @param array<int, int> $ids Product and variation ids.
	 * @return void
	 */
	public static function forget_objects( array $ids ): void {
		// Looked up until found: a WooCommerce below 10.5 keeps none, and asking again costs a microsecond.
		static $kept = null;

		if ( null === $kept ) {
			$class     = '\\Automattic\\WooCommerce\\Internal\\Caches\\ProductCache';
			$container = function_exists( 'wc_get_container' ) && class_exists( $class ) ? wc_get_container() : null;
			$kept      = is_object( $container ) && method_exists( $container, 'get' ) ? $container->get( $class ) : null;
		}

		if ( ! is_object( $kept ) || ! method_exists( $kept, 'remove' ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			$kept->remove( $id );
		}
	}

	/**
	 * How often match() matches again when another process changes the attributes in between.
	 */
	private const TRIES = 3;

	/**
	 * Each copy parent's matched variation, and the flags of the source, the parents and those variations as stored now.
	 * An opted-out parent (kept flag) is not matched; one opted in as stored at any read is matched then, its stale flag
	 * dropped, and every flag read again: the flags returned are read after the last match.
	 *
	 * That read also returns the stored attributes of the source and the matches. When they are not the ones this process
	 * matched by, another process changed them (a size swap during an import): everything kept is dropped and matched again.
	 * "No match" is checked once per product against its variations as stored (prove_none()).
	 * Still moving after TRIES: no match for those copies, never a guess, and they are flagged for Check stock.
	 *
	 * @param InventorySync         $sync    The sync.
	 * @param array<int, int>       $parents Copy parent ids.
	 * @param array<string, string> $attrs   Normalised source variation attributes.
	 * @param array<int, int>       $held    Matches this request holds, by parent ([] matches).
	 * @param int                   $source  Source variation.
	 * @param int                   $parent  Its product.
	 * @return array{0: array<int, bool>|null, 1: array<int, int>, 2: array<string, string>, 3: list<int>} Flags (null: a
	 *         read failed), matches, the source's attributes as matched, and the variations left out as still moving.
	 */
	public static function match( InventorySync $sync, array $parents, array $attrs, array $held, int $source, int $parent ): array {
		for ( $try = 1; ; ++$try ) {
			[ $rows, $matched ] = self::match_once( $sync, $parents, $attrs, $held, [ $source, $parent ] );

			$moved = null === $rows ? [] : self::moved( $sync, $rows, array_filter( $matched ), [] === $held ? $attrs : null, $source, $parent );
			$flags = null === $rows ? null : self::flags( $rows );

			if ( null !== $flags && [] === $moved && self::prove_none( $sync, array_keys( array_filter( $matched, static fn( int $id, int $of ): bool => 0 === $id && ! $flags[ $of ], ARRAY_FILTER_USE_BOTH ) ) ) ) {
				continue;
			}

			if ( null === $flags || [] === $moved ) {
				return [ $flags, $matched, $attrs, [] ];
			}

			if ( $try >= self::TRIES ) {
				$unsure = array_values( array_filter( in_array( $source, $moved, true ) ? $matched : array_intersect( $matched, $moved ) ) );

				require_once __DIR__ . '/StockDriftFlag.php';
				StockDriftFlag::note( $unsure );

				return [ $flags, array_map( static fn( int $id ): int => in_array( $id, $unsure, true ) ? 0 : $id, $matched ), $attrs, $unsure ];
			}

			self::reread( $sync, [ $parent, ...$parents ], 0, true );

			if ( [] !== $held || in_array( $source, $moved, true ) ) {
				$attrs = [];
				$held  = [];

				foreach ( (array) json_decode( (string) $sync->variation_signature( $source, $parent ), true ) as $key => $value ) {
					$attrs[ (string) $key ] = \PerfLocale\Util\Scalar::str( $value );
				}
			}
		}
	}

	/**
	 * Read these products' variations again, once per product: this process may have cached them before the size came.
	 *
	 * @param InventorySync   $sync    The sync.
	 * @param array<int, int> $parents Copy parents without a match.
	 * @return bool Whether they were read again, so that they are to be matched again.
	 */
	private static function prove_none( InventorySync $sync, array $parents ): bool {
		$blog    = get_current_blog_id();
		$parents = array_values( array_diff( $parents, array_keys( ( self::$fresh[ $blog ] ?? [] ) + ( self::$proved[ $blog ] ?? [] ) ) ) );

		if ( [] === $parents || ! self::refresh( $sync, $parents, 0 ) ) {
			return false;
		}

		self::$proved[ $blog ] = ( count( self::$proved[ $blog ] ?? [] ) > 5000 ? [] : self::$proved[ $blog ] ?? [] ) + array_fill_keys( $parents, true );

		return true;
	}

	/**
	 * One pass of match().
	 *
	 * @param InventorySync         $sync    The sync.
	 * @param array<int, int>       $parents Copy parent ids.
	 * @param array<string, string> $attrs   Normalised source variation attributes.
	 * @param array<int, int>       $held    Matches this request holds, by parent ([] matches).
	 * @param array<int, int>       $ids     Further ids to read.
	 * @return array{0: array<int, array<string, list<string|null>>>|null, 1: array<int, int>} rows() (null: a read failed) and matches.
	 */
	private static function match_once( InventorySync $sync, array $parents, array $attrs, array $held, array $ids ): array {
		$matched = [];
		$skipped = [];

		foreach ( $parents as $parent ) {
			if ( [] !== $held ) {
				$matched[ $parent ] = $held[ $parent ];
			} elseif ( $sync->is_sync_opted_out( $parent, 0 ) ) {
				$matched[ $parent ] = 0;
				$skipped[]          = $parent;
			} else {
				$matched[ $parent ] = $sync->match_sibling_variation( $parent, $attrs );
			}
		}

		$rows = self::rows( array_merge( $ids, array_keys( $matched ), $matched ) );

		// Each read decides: a skipped parent opted in as stored is matched once, then every flag is read again.
		while ( null !== $rows ) {
			$stored = self::flags( $rows );
			$late   = array_filter( $skipped, static fn( int $parent ): bool => ! $sync->is_sync_opted_out( $parent, 0, $stored ) );

			if ( [] === $late ) {
				break;
			}

			$skipped = array_diff( $skipped, $late );

			foreach ( $late as $parent ) {
				wp_cache_delete( $parent, 'post_meta' );
				$matched[ $parent ] = $sync->match_sibling_variation( $parent, $attrs );
			}

			$sync->forget_opt_outs();
			$rows = self::rows( array_merge( $ids, array_keys( $matched ), $matched ) );
		}

		return [ $rows, $matched ];
	}

	/**
	 * The source and matches whose stored attribute rows are not the ones this process holds of the same variation (it
	 * was changed elsewhere; a write of this process renews its copy), or whose attributes are not the ones matched by
	 * (the caller's object can be older than the rows).
	 *
	 * @param InventorySync                                  $sync    The sync.
	 * @param array<int, array<string, list<string|null>>>   $rows    rows().
	 * @param array<int, int>                                $matched Matches by parent, none left out.
	 * @param array<string, string>|null                     $attrs   Normalised source attributes; null for held matches.
	 * @param int                                            $source  Source variation.
	 * @param int                                            $parent  Its product.
	 * @return list<int>
	 */
	private static function moved( InventorySync $sync, array $rows, array $matched, ?array $attrs, int $source, int $parent ): array {
		$moved = [];
		$own   = static fn( int|string $key ): bool => str_starts_with( (string) $key, 'attribute_' );

		// With a callback on the attributes the signature below is read from an object, which can be older than the rows.
		self::forget_objects( [ $source, ...array_values( $matched ) ] );

		foreach ( [ $source, ...array_values( $matched ) ] as $id ) {
			$had = wp_cache_get( $id, 'post_meta' );
			$had = is_array( $had ) ? array_filter( $had, $own, ARRAY_FILTER_USE_KEY ) : null;
			$now = array_filter( $rows[ $id ] ?? [], $own, ARRAY_FILTER_USE_KEY );

			null !== $had && ksort( $had );
			ksort( $now );

			if ( ( null !== $had && $had !== $now ) || ( null !== $attrs && $sync->variation_signature( $id, $id === $source ? $parent : (int) array_search( $id, $matched, true ) ) !== (string) wp_json_encode( $attrs ) ) ) {
				$moved[] = $id;
			}
		}

		return $moved;
	}

	/**
	 * The opt-out flags in rows().
	 *
	 * @param array<int, array<string, list<string|null>>> $rows rows().
	 * @return array<int, bool>
	 */
	private static function flags( array $rows ): array {
		return array_map( static fn( array $meta ): bool => in_array( 'yes', $meta[ InventorySync::SYNC_OPTOUT_META ] ?? [], true ), $rows );
	}

	/**
	 * As read(), with the variation attribute rows of these ids in the same statement: meta key => values in stored order.
	 *
	 * @param array<int, int> $ids Post ids, 0 for none.
	 * @return array<int, array<string, list<string|null>>>|null By id; null when the read failed (the ids are flagged for Check stock).
	 */
	private static function rows( array $ids ): ?array {
		$ids  = array_values( array_unique( array_filter( $ids ) ) );
		$wpdb = $GLOBALS['wpdb'] ?? null;
		$out  = null;

		if ( $wpdb instanceof \wpdb ) {
			self::on_writer( $wpdb );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Past the cache on purpose; one %d per id.
			$read = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE ( meta_key = %s OR meta_key LIKE %s ) AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY meta_id', $wpdb->postmeta, InventorySync::SYNC_OPTOUT_META, 'attribute\\_%', ...$ids ), ARRAY_N );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			if ( is_array( $read ) && '' === $wpdb->last_error ) {
				$out = array_fill_keys( $ids, [] );

				foreach ( $read as [ $id, $key, $value ] ) {
					$out[ \PerfLocale\Util\Scalar::int( $id ) ][ \PerfLocale\Util\Scalar::str( $key ) ][] = null === $value ? null : \PerfLocale\Util\Scalar::str( $value );
				}
			}
		}

		if ( null === $out ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( $ids );
		}

		return $out;
	}

	/**
	 * HyperDB/LudicrousDB: read from the writer, not from a replica that may lag behind the last write.
	 *
	 * @param \wpdb $wpdb Database.
	 * @return void
	 */
	private static function on_writer( \wpdb $wpdb ): void {
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
	}

	/**
	 * These ids' own flags as the database holds them now, past the object cache: a write's own checks, read right
	 * before the writes (no lock orders an opt-out write against them). Null (refuse) when the read failed; the ids
	 * are then flagged for Check stock.
	 *
	 * @param array<mixed> $ids Post ids.
	 * @return array<int, bool>|null
	 */
	public static function read( array $ids ): ?array {
		$ids    = array_values( array_unique( array_filter( array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids ) ) ) );
		$stored = self::stored( $ids );

		if ( null === $stored ) {
			require_once __DIR__ . '/StockDriftFlag.php';
			StockDriftFlag::note( $ids );
		}

		return $stored;
	}

	/**
	 * The flags read() reads, without its Check stock mark; null when the read failed.
	 *
	 * @param array<int, int> $ids Post ids.
	 * @return array<int, bool>|null
	 */
	public static function stored( array $ids ): ?array {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( [] === $ids ) {
			return [];
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		self::on_writer( $wpdb );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Past the cache on purpose; one %d per id.
		$on = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $wpdb->postmeta, InventorySync::SYNC_OPTOUT_META, 'yes', ...$ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$on = array_map( static fn( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $on );

		return array_combine( $ids, array_map( static fn( int $id ): bool => in_array( $id, $on, true ), $ids ) );
	}

	/**
	 * Drop this blog's flags.
	 *
	 * @return void
	 */
	public function forget(): void {
		unset( $this->blogs[ get_current_blog_id() ] );
	}
}
