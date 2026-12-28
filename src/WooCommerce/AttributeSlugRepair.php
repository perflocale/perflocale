<?php
/**
 * WooCommerce: variations copied before their attribute's non-Latin name was understood get their translated value.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Such a copy offers the translated terms while its variations hold the original's slug, so none can be chosen.
 * A shop without an attribute of a non-Latin name (AttributeTaxonomy) costs no query.
 */
final class AttributeSlugRepair {

	/** Span of meta ids one statement reads: a range of the primary key, whatever the table's size. */
	public const SPAN = 20000;

	/** Ids or products of one statement. */
	private const IDS      = 500;
	private const PRODUCTS = 20;

	/** Seconds of a daily run. */
	private const SECONDS = 10.0;

	/** Seconds of the update's run, as it can be in an admin page. */
	private const UPDATE_SECONDS = 5.0;

	/** The place of the first pass: products that also have a variation for any value. */
	private const START = 'any::0';

	/** At the end of a place: the second try. */
	private const AGAIN = ':again';

	/** One run at a time; longer than a run and its last product. */
	private const LOCK     = 'wc_attribute_slugs';
	private const LOCK_TTL = 120;

	/**
	 * Where a run that was stopped goes on: `<pass>:<attribute key>:<meta id>`; '' when it finished or could not work.
	 *
	 * @var string
	 */
	private static string $place = '';

	/**
	 * Where a read failed, as $place; '' for none.
	 *
	 * @var string
	 */
	private static string $failed = '';

	/**
	 * `perflocale_jobs_gc`, on the current site. Stopped by time or memory it queues itself with its place, so each run gets
	 * further and the last one ends it.
	 *
	 * @param string $place Where to start, with `:again` for a second try; '' from the start (the daily event).
	 * @return void
	 */
	public static function run( string $place = '' ): void {
		if ( ! self::sweep( self::SECONDS, $place ) ) {
			self::go_on( $place );
		}
	}

	/**
	 * Queue the event once more: at once with its place after a run that got further; once after the lock's time when the lock
	 * was held (a run was killed) or a read failed. A second try that fails too waits for the next day.
	 *
	 * @param string $from Where the run started.
	 * @return void
	 */
	private static function go_on( string $from ): void {
		$again = '' === self::$place;

		if ( $again && str_ends_with( $from, self::AGAIN ) ) {
			return;
		}

		$place = $again ? ( '' !== self::$failed ? self::$failed : ( '' !== $from ? $from : self::START ) ) . self::AGAIN : self::$place;
		$args  = [ get_current_blog_id(), $place ];

		if ( ! $again || ! \PerfLocale\Background\BackgroundEvents::is_scheduled( 'perflocale_jobs_gc', $args ) ) {
			\PerfLocale\Background\BackgroundEvents::enqueue( 'perflocale_jobs_gc', $args, $again ? self::LOCK_TTL : 0 );
		}
	}

	/**
	 * Whether the update from this version must wait for another request: the shop has such attributes, and this is a visitor's
	 * REST or AJAX request, which must not take the seconds. Cron, WP-CLI or a user's admin page takes it, so it stays due.
	 *
	 * @param string $stored The stored (old) plugin version.
	 * @return bool
	 */
	public static function waits( string $stored ): bool {
		if ( version_compare( $stored, '1.0.8.3', '>=' ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( is_admin() && ! wp_doing_ajax() && is_user_logged_in() ) ) {
			return false;
		}

		try {
			return [] !== self::attributes() && \PerfLocale\Plugin::get_instance()->addon_registry()->is_booted( 'woocommerce' );
		} catch ( \Throwable $e ) {
			self::log( $e );

			return false;
		}
	}

	/**
	 * The update's run. What is left, and another site of the network, gets the daily event once more at once. It never fails
	 * the update.
	 *
	 * @return void
	 */
	public static function after_update(): void {
		try {
			$away = is_multisite() && ms_is_switched();

			// Away the attributes are not known, only whether there is a shop.
			if ( $away ? false === get_option( 'woocommerce_version' ) : self::sweep( self::UPDATE_SECONDS ) ) {
				return;
			}

			// Another site's Action Scheduler may not run from here.
			if ( $away ) {
				wp_schedule_single_event( time(), 'perflocale_jobs_gc', [ get_current_blog_id() ] );
			} else {
				self::go_on( '' );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Correct what is found, first where a wrong price is possible: beside a variation for "any" value, which is chosen
	 * instead. The time is looked at after each window and each written value, so every run gets further, also when one read
	 * took all of it.
	 *
	 * @param float  $seconds Most seconds.
	 * @param string $place   Where to start; '' from the start.
	 * @return bool Whether everything was looked at; false also when another run is under way or a read failed.
	 */
	private static function sweep( float $seconds, string $place = '' ): bool {
		self::$place  = '';
		self::$failed = '';

		// Another site's request has not this site's attributes: its own daily event does it.
		if ( is_multisite() && ms_is_switched() ) {
			return false;
		}

		$attributes = self::attributes();

		if ( [] === $attributes || ! \PerfLocale\Plugin::get_instance()->addon_registry()->is_booted( 'woocommerce' ) ) {
			return true;
		}

		return true === \PerfLocale\Concurrency\Lock::with(
			self::LOCK,
			self::LOCK_TTL,
			static function () use ( $attributes, $seconds, $place ): bool {
				$until                   = microtime( true ) + $seconds;
				[ $pass, $from, $after ] = explode( ':', $place . '::' );

				foreach ( 'all' === $pass ? [ 'all' ] : [ 'any', 'all' ] as $now ) {
					foreach ( $attributes as $key => $taxonomy ) {
						// An attribute that is gone meanwhile: from the start of the pass.
						if ( $now === $pass && isset( $attributes[ $from ] ) && $key !== $from ) {
							continue;
						}

						if ( ! self::attribute( $now, $key, $taxonomy, $key === $from ? (int) $after : 0, $until ) ) {
							return false;
						}

						$pass = '';
						$from = '';
					}
				}

				return true;
			}
		);
	}

	/**
	 * One pass over one attribute's values, in windows.
	 *
	 * @param string $pass     'any' or 'all'.
	 * @param string $key      Attribute key.
	 * @param string $taxonomy Its taxonomy.
	 * @param int    $after    Meta id to start after.
	 * @param float  $until    Time to stop at.
	 * @return bool False when it stopped (self::$place says where to go on) or a read failed (self::$failed).
	 */
	private static function attribute( string $pass, string $key, string $taxonomy, int $after, float $until ): bool {
		$terms = self::terms( $taxonomy );
		$ends  = null === $terms ? null : self::ends( $key );

		if ( null === $terms || null === $ends ) {
			self::$failed = "$pass:$key:$after";

			return false;
		}

		$last  = $ends[1];
		$after = max( $after, $ends[0] );

		while ( $after < $last ) {
			$done = self::window( $pass, $key, $terms, $after, $until );

			if ( null === $done ) {
				self::$failed = "$pass:$key:$after";

				return false;
			}

			$after      += $done ? self::SPAN : 0;
			$stop        = ! $done || microtime( true ) >= $until || ! self::memory_left();
			self::$place = $stop && $after < $last ? "$pass:$key:$after" : '';

			if ( '' !== self::$place ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The values of one span of meta ids.
	 *
	 * @param string                                                                                 $pass  'any' or 'all'.
	 * @param string                                                                                 $key   Attribute key.
	 * @param array{array<string, array{int, int, int}>, array<int, array<int, array{string, int}>>} $terms terms().
	 * @param int                                                                                    $after Meta id to start after.
	 * @param float                                                                                  $until Time to stop at.
	 * @return bool|null Whether the window is finished; null when a read failed.
	 */
	private static function window( string $pass, string $key, array $terms, int $after, float $until ): ?bool {
		$rows = self::rows( 'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND meta_id > %d AND meta_id <= %d', [ self::db()->postmeta, 'attribute_' . $key, $after, $after + self::SPAN ] );

		if ( null === $rows ) {
			return null;
		}

		$values = [];

		foreach ( $rows as $row ) {
			$value = Scalar::str( $row['meta_value'] ?? '' );

			// 'any': the variations for any value; 'all': those that hold a term with a translation.
			if ( 'any' === $pass ? '' === $value : isset( $terms[0][ $value ] ) ) {
				$values[ Scalar::int( $row['post_id'] ?? 0 ) ] = $value;
			}
		}

		foreach ( array_chunk( $values, self::IDS, true ) as $chunk ) {
			$products = self::products( 'v.ID', array_keys( $chunk ) );

			if ( null === $products ) {
				return null;
			}

			$check = [];

			foreach ( $products as $product => [ $language, , $variations ] ) {
				foreach ( $variations as $id ) {
					// A term of the product's own language is right.
					if ( 'any' === $pass || $language !== $terms[0][ $chunk[ $id ] ][2] ) {
						$check[ $product ] = $products[ $product ];
					}
				}
			}

			$done = self::correct( $key, $terms, $check, $until );

			if ( true !== $done ) {
				return $done;
			}
		}

		return true;
	}

	/**
	 * Correct the variations of these products where the value is proven to be left over: it is a term of the attribute in the
	 * language of another product of the same translation group, the product offers that term's translation and not the term
	 * itself. Never "any", a value the product offers, or a term of its own language (the original, in whatever language).
	 *
	 * @param string                                                                                 $key      Attribute key.
	 * @param array{array<string, array{int, int, int}>, array<int, array<int, array{string, int}>>} $terms    terms().
	 * @param array<int, array{int, int, list<int>}>                                                 $products products().
	 * @param float                                                                                  $until    Time to stop at.
	 * @return bool|null Whether all were looked at; null when a read failed.
	 */
	private static function correct( string $key, array $terms, array $products, float $until ): ?bool {
		foreach ( array_chunk( $products, self::PRODUCTS, true ) as $chunk ) {
			$in         = self::in( $chunk );
			$variations = self::variations( array_keys( $chunk ) );
			$offers     = self::pairs( "SELECT object_id AS one, term_taxonomy_id AS other FROM %i WHERE object_id IN ({$in})", self::db()->term_relationships, array_keys( $chunk ) );
			$languages  = self::pairs( "SELECT group_id AS one, language_id AS other FROM %i WHERE type = 'post' AND group_id IN ({$in})", Schema::table( 'translation_links' ), array_column( $chunk, 1 ) );

			if ( null === $variations || null === $offers || null === $languages ) {
				return null;
			}

			foreach ( $chunk as $product => [ $language, $group ] ) {
				$values = [];

				foreach ( $variations[0][ $product ] ?? [] as $id => $set ) {
					$held   = $terms[0][ $set[ 'attribute_' . $key ] ?? '' ] ?? null;
					$wanted = null === $held ? null : ( $terms[1][ $held[1] ][ $language ] ?? null );

					if ( null !== $held && null !== $wanted && $held[2] !== $language && isset( $languages[ $group ][ $held[2] ], $offers[ $product ][ $wanted[1] ] ) && ! isset( $offers[ $product ][ $held[0] ] ) ) {
						$values[ $id ] = $wanted[0];
					}
				}

				if ( ! self::write( $key, $product, $values, $variations, $until ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Before WooCommerce loads a product's variations into the editor (`wp_ajax_woocommerce_load_variations`): its form
	 * has no option for such a value, and a save would store "Any" for it. WooCommerce's own checks, made first; an error here
	 * never keeps its panel closed.
	 *
	 * @return void
	 */
	public static function before_panel(): void {
		check_ajax_referer( 'load-variations', 'security' );

		$id = Scalar::int( wp_unslash( $_POST['product_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- An int.

		if ( $id <= 0 || ! current_user_can( 'edit_product', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's, as its handler asks.
			return;
		}

		try {
			$until      = microtime( true ) + self::SECONDS;
			$attributes = self::attributes();
			$product    = [] === $attributes ? null : self::products( 'p.ID', [ $id ] );

			if ( null === $product ) {
				return;
			}

			foreach ( $attributes as $key => $taxonomy ) {
				$terms = self::terms( $taxonomy );

				if ( null !== $terms ) {
					self::correct( $key, $terms, $product, $until );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Note an error that was caught, in debug mode.
	 *
	 * @param \Throwable $e The error.
	 * @return void
	 */
	private static function log( \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'PerfLocale WC: attribute values: ' . \PerfLocale\Database\UpgradeRunner::describe( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * The attributes WooCommerce writes under another key than their taxonomy's name.
	 *
	 * @return array<string, string> Key => taxonomy.
	 */
	public static function attributes(): array {
		$out = [];

		foreach ( function_exists( 'wc_get_attribute_taxonomy_names' ) ? (array) wc_get_attribute_taxonomy_names() : [] as $taxonomy ) {
			$taxonomy = Scalar::str( $taxonomy );
			$key      = sanitize_title( $taxonomy );

			if ( $key !== $taxonomy && AttributeTaxonomy::name( $key ) === $taxonomy ) {
				$out[ $key ] = $taxonomy;
			}
		}

		return $out;
	}

	/**
	 * Whether a fifth of PHP's memory limit is free.
	 *
	 * @return bool
	 */
	private static function memory_left(): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit <= 0 || memory_get_usage( true ) < 0.8 * $limit;
	}

	/**
	 * The database.
	 *
	 * @return \wpdb
	 * @throws \RuntimeException When there is none.
	 */
	public static function db(): \wpdb {
		global $wpdb;

		return $wpdb instanceof \wpdb ? $wpdb : throw new \RuntimeException( 'no database' );
	}

	/**
	 * Rows of one read.
	 *
	 * @param literal-string    $sql  SELECT with placeholders.
	 * @param array<int, mixed> $args Their values.
	 * @return list<array<string, mixed>>|null Null when it failed.
	 */
	public static function rows( string $sql, array $args ): ?array {
		$sql = self::db()->prepare( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Literals of this class.

		return Readback::select( self::db(), is_string( $sql ) ? $sql : null );
	}

	/**
	 * The meta ids between which an attribute's values are: the one before the first, and the last.
	 *
	 * @param string $key Attribute key.
	 * @return array{int, int}|null Null when the read failed.
	 */
	public static function ends( string $key ): ?array {
		$rows = self::rows( 'SELECT MIN(meta_id) AS first_id, MAX(meta_id) AS last_id FROM %i WHERE meta_key = %s', [ self::db()->postmeta, 'attribute_' . $key ] );

		return null === $rows ? null : [ max( 0, Scalar::int( $rows[0]['first_id'] ?? 0 ) - 1 ), Scalar::int( $rows[0]['last_id'] ?? 0 ) ];
	}

	/**
	 * The placeholders of a list of ids.
	 *
	 * @param array<int, mixed> $ids Ids, or an array with one entry for each.
	 * @return literal-string
	 */
	public static function in( array $ids ): string {
		return implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	}

	/**
	 * Pairs of ids as a set.
	 *
	 * @param literal-string  $sql   SELECT of `one` and `other` from a table, for some ids.
	 * @param string          $table Table.
	 * @param array<int, int> $ids   Ids.
	 * @return array<int, array<int, true>>|null Null when it failed.
	 */
	private static function pairs( string $sql, string $table, array $ids ): ?array {
		$rows = self::rows( $sql, [ $table, ...array_values( $ids ) ] );
		$out  = [];

		foreach ( $rows ?? [] as $row ) {
			$out[ Scalar::int( $row['one'] ?? 0 ) ][ Scalar::int( $row['other'] ?? 0 ) ] = true;
		}

		return null === $rows ? null : $out;
	}

	/**
	 * The attribute's terms that have a language.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array{array<string, array{int, int, int}>, array<int, array<int, array{string, int}>>}|null Slug => term taxonomy
	 *     id, group and language; group => language => slug and term taxonomy id. Null when the read failed.
	 */
	private static function terms( string $taxonomy ): ?array {
		$rows   = self::rows(
			"SELECT t.slug, x.term_taxonomy_id, l.group_id, l.language_id FROM %i x
			INNER JOIN %i t ON t.term_id = x.term_id
			INNER JOIN %i l ON l.type = 'term' AND l.object_id = x.term_id
			WHERE x.taxonomy = %s",
			[ self::db()->term_taxonomy, self::db()->terms, Schema::table( 'translation_links' ), $taxonomy ]
		);
		$slugs  = [];
		$groups = [];

		foreach ( $rows ?? [] as $row ) {
			$slug  = Scalar::str( $row['slug'] ?? '' );
			$id    = Scalar::int( $row['term_taxonomy_id'] ?? 0 );
			$group = Scalar::int( $row['group_id'] ?? 0 );
			$lang  = Scalar::int( $row['language_id'] ?? 0 );

			$slugs[ $slug ]            = [ $id, $group, $lang ];
			$groups[ $group ][ $lang ] = [ $slug, $id ];
		}

		return null === $rows ? null : [ $slugs, $groups ];
	}

	/**
	 * The products of these variations (`v.ID`), or these products (`p.ID`), that have a language; nothing in the trash.
	 *
	 * @param string          $by  'v.ID' or 'p.ID'.
	 * @param array<int, int> $ids Ids.
	 * @phpstan-param 'v.ID'|'p.ID' $by
	 * @return array<int, array{int, int, list<int>}>|null Product => language, group and the variations; null when it failed.
	 */
	private static function products( string $by, array $ids ): ?array {
		$in   = self::in( $ids );
		$rows = self::rows(
			"SELECT v.ID AS id, p.ID AS product_id, l.language_id, l.group_id FROM %i v
			INNER JOIN %i p ON p.ID = v.post_parent AND p.post_type = 'product' AND p.post_status <> 'trash'
			INNER JOIN %i l ON l.type = 'post' AND l.object_id = p.ID
			WHERE v.post_type = 'product_variation' AND v.post_status <> 'trash' AND {$by} IN ({$in})",
			[ self::db()->posts, self::db()->posts, Schema::table( 'translation_links' ), ...array_values( $ids ) ]
		);
		$out  = [];

		foreach ( $rows ?? [] as $row ) {
			$product = Scalar::int( $row['product_id'] ?? 0 );

			$out[ $product ]    ??= [ Scalar::int( $row['language_id'] ?? 0 ), Scalar::int( $row['group_id'] ?? 0 ), [] ];
			$out[ $product ][2][] = Scalar::int( $row['id'] ?? 0 );
		}

		return null === $rows ? null : $out;
	}

	/**
	 * Write the values of a product, each unless another published variation already has the attributes it would get (one added
	 * by hand).
	 *
	 * As post meta with the stored value as condition, so a change made meanwhile stays. Not as a product save: that would
	 * copy the shared fields between the languages.
	 *
	 * @param string                                                                             $key        Attribute key.
	 * @param int                                                                                $product    Product.
	 * @param array<int, string>                                                                 $values     Variation id => wanted value.
	 * @param array{array<int, array<int, array<string, string>>>, array<int, array<int, true>>} $variations variations().
	 * @param float                                                                              $until      Time to stop at.
	 * @return bool False when it stopped; at least one value is written before.
	 */
	private static function write( string $key, int $product, array $values, array $variations, float $until ): bool {
		$others  = array_intersect_key( $variations[0][ $product ] ?? [], $variations[1][ $product ] ?? [] );
		$written = [];
		$stop    = false;

		foreach ( $values as $id => $wanted ) {
			$set    = $variations[0][ $product ][ $id ] ?? [];
			$stored = $set[ 'attribute_' . $key ] ?? '';

			$set[ 'attribute_' . $key ] = $wanted;

			if ( '' === $wanted || '' === $stored || in_array( $set, $others, true ) || true !== update_post_meta( $id, 'attribute_' . $key, wp_slash( $wanted ), $stored ) ) {
				continue;
			}

			$written[] = $id;
			$stop      = microtime( true ) >= $until || ! self::memory_left();

			if ( $stop ) {
				break;
			}
		}

		self::renew( $product, $written );

		return ! $stop;
	}

	/**
	 * The attribute values of these products' variations as stored, one read.
	 *
	 * @param array<int, int> $products Products.
	 * @return array{array<int, array<int, array<string, string>>>, array<int, array<int, true>>}|null Product => variation id
	 *     => meta key => value, and product => published variation id => true; null when the read failed.
	 */
	public static function variations( array $products ): ?array {
		$in   = self::in( $products );
		$rows = [] === $products ? [] : self::rows(
			"SELECT v.ID AS id, v.post_parent AS product_id, v.post_status AS status, m.meta_key AS name, m.meta_value AS value FROM %i v
			INNER JOIN %i m ON m.post_id = v.ID AND SUBSTR( m.meta_key, 1, 10 ) = 'attribute_'
			WHERE v.post_parent IN ({$in}) AND v.post_type = 'product_variation' AND v.post_status <> 'trash' ORDER BY m.meta_key",
			[ self::db()->posts, self::db()->postmeta, ...array_values( $products ) ]
		);

		if ( null === $rows ) {
			return null;
		}

		$sets      = [];
		$published = [];

		foreach ( $rows as $row ) {
			$product = Scalar::int( $row['product_id'] ?? 0 );
			$id      = Scalar::int( $row['id'] ?? 0 );

			$sets[ $product ][ $id ][ Scalar::str( $row['name'] ?? '' ) ] = Scalar::str( $row['value'] ?? '' );

			if ( 'publish' === ( $row['status'] ?? '' ) ) {
				$published[ $product ][ $id ] = true;
			}
		}

		return [ $sets, $published ];
	}

	/**
	 * After a product's values were written: its caches, and those a page cache drops the product's page by.
	 *
	 * @param int             $product Product.
	 * @param array<int, int> $written Its variations that were written.
	 * @return void
	 */
	private static function renew( int $product, array $written ): void {
		if ( [] === $written ) {
			return;
		}

		foreach ( $written as $id ) {
			clean_post_cache( $id );
		}

		clean_post_cache( $product );

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product );
		}

		// The choices the product offers: a persistent object cache keeps them without an end.
		if ( class_exists( \WC_Cache_Helper::class ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product );
		}

		// WooCommerce puts the value into a variation's title when it reads it: here, not in a visitor's request.
		foreach ( $written as $id ) {
			if ( function_exists( 'wc_get_product' ) ) {
				wc_get_product( $id );
			}

			clean_post_cache( $id );
		}
	}
}
