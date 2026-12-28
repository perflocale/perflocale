<?php
/**
 * Options and meta an export carries next to the tables.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Database\OptionRead;
use PerfLocale\Database\Readback;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports and imports the options and meta outside PerfLocale's tables, as row lists inside `data` (webhooks without secrets).
 *
 * Every imported row is checked (declared section, object type and fingerprint, stored shape); meta is never unserialized.
 * See docs-ai/11-code-rationale.md, "ExportItems: row lists and import rules".
 */
final class ExportItems {

	/**
	 * Regular expression per name placeholder.
	 */
	private const PLACEHOLDERS = [
		'{lang}' => '[a-z]{2,3}(?:-[a-z]{2,3})?',
		'{id}'   => '[0-9]+',
	];

	/**
	 * Meta rows read per query on export.
	 */
	private const EXPORT_BATCH = 1000;

	/**
	 * Values an import names in its errors; the rest are counted in one line.
	 */
	private const ERRORS_NAMED = 20;

	/**
	 * Classic menus an export lists by id and slug.
	 */
	private const MENUS_MAX = 5000;

	/**
	 * An option helper's answer for a value the database did not save.
	 */
	private const NOT_SAVED = 'not_saved';

	/** Exception code of stored(): this site's row could not be read. */
	private const READ_FAILED = 7101;

	/**
	 * An option helper's answer when it already reported why the value was not imported.
	 */
	private const REPORTED = 'reported';

	/**
	 * A machine translation's pending mark (TranslationService::PENDING_META_KEY): "<time>", "<time>:c" while created, "<time>:o" while a
	 * finished one is overwritten or "<time>:a" in a job until the after action returned, each with or without ":<row fingerprint>".
	 */
	private const PENDING_KEY = '_perflocale_mt_pending';

	/**
	 * The shape of a pending mark.
	 */
	private const PENDING_SHAPE = '/^[1-9][0-9]{0,18}(?::[co])?(?::[0-9a-f]{32})?$/D';

	/**
	 * The rows of one row list, for the exporter.
	 *
	 * @param string                                                                                                $pseudo Row list (`options`, `post_meta`, `term_meta`, `order_meta`).
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}> $items  The items the exported sections carry in it (DataExporter::row_list_items()).
	 * @return \Generator<int, array<string, mixed>>
	 * @throws \RuntimeException When a read fails (a partial export must never be written).
	 */
	public static function export_rows( string $pseudo, array $items ): \Generator {
		if ( [] === $items ) {
			return;
		}

		if ( 'options' === $pseudo ) {
			yield from self::export_options( $items );

			return;
		}

		yield from self::export_meta( $pseudo, $items );
	}

	/**
	 * Option rows.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}> $items Option items.
	 * @return \Generator<int, array<string, mixed>>
	 */
	private static function export_options( array $items ): \Generator {
		$wpdb = Typed::wpdb();

		foreach ( $items as $item ) {
			$names = [ $item[1] ];

			if ( self::has_placeholder( $item[1] ) ) {
				$found = self::confirmed( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name ASC', $wpdb->options, $wpdb->esc_like( self::like_prefix( $item[1] ) ) . '%' ), 'options' );
				$names = array_values( array_filter( Typed::strs( array_column( $found, 'option_name' ) ), static fn( string $n ): bool => 1 === preg_match( self::item_regex( $item ), $n ) ) );
			}

			foreach ( $names as $name ) {
				$missing = new \stdClass();
				$value   = self::option( $name, $missing );

				// An empty redirect map is the row every site keeps, not data: a replace import must not clear the target's.
				if ( $value === $missing || ( [] === $value && 'perflocale_slug_redirects' === $name ) ) {
					continue;
				}

				if ( 'perflocale_webhooks' === $name ) {
					// Only a user who may register webhooks exports them; an import without the row keeps the target's own.
					if ( ! self::may_carry_webhooks() ) {
						continue;
					}

					$value = self::without_webhook_secrets( $value );

					// The row every site keeps, not data: a replace import must not clear the target's.
					if ( [] === $value ) {
						continue;
					}
				}

				yield [
					'name'  => $name,
					'value' => $value,
				];
			}
		}
	}

	/**
	 * Whether the current user may export or import the webhooks: one who may register them, or WP-CLI without a user.
	 *
	 * @return bool
	 */
	private static function may_carry_webhooks(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI && 0 === get_current_user_id() ) {
			return true;
		}

		return \PerfLocale\Api\WebhookController::user_can_register();
	}

	/**
	 * Whether an export of the Settings section by the current user holds a webhook, for the export screen's note.
	 *
	 * @param mixed $stored Stored webhooks.
	 * @return bool
	 */
	public static function exports_webhooks( $stored ): bool {
		return [] !== self::without_webhook_secrets( $stored ) && self::may_carry_webhooks();
	}

	/**
	 * The webhook list as exported: every entry without its secret.
	 *
	 * @param mixed $value Stored webhooks.
	 * @return array<array-key, mixed>
	 */
	private static function without_webhook_secrets( $value ): array {
		$out = [];

		foreach ( is_array( $value ) ? $value : [] as $id => $hook ) {
			if ( is_array( $hook ) ) {
				unset( $hook['secret'] );
				$out[ $id ] = $hook;
			}
		}

		return $out;
	}

	/**
	 * Meta rows of one meta kind, read by meta id in batches.
	 *
	 * @param string                                                                                                $pseudo `post_meta`, `term_meta` or `order_meta`.
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}> $items  Items of that kind.
	 * @return \Generator<int, array<string, mixed>>
	 * @throws \RuntimeException When a page or fingerprint read does not run (an unread page is not the list's end).
	 */
	private static function export_meta( string $pseudo, array $items ): \Generator {
		$wpdb = Typed::wpdb();

		[ $table, $id_col, $object_col, $join ] = self::meta_storage( $pseudo );

		foreach ( $items as $item ) {
			$placeholder = self::has_placeholder( $item[1] );
			$last        = 0;

			do {
				// LIKE on the literal prefix uses the meta_key index; the pattern below matches exactly.
				$key_arg = $placeholder ? $wpdb->esc_like( self::like_prefix( $item[1] ) ) . '%' : $item[1];
				$rows    = self::meta_page( $wpdb, $table, $id_col, $object_col, $join, $placeholder, $key_arg, $last );

				// An unread page is not the end of the list.
				if ( null === $rows ) {
					self::read_failed( $pseudo );
				}

				$count = count( $rows );

				if ( 0 === $count ) {
					break;
				}

				$last = Typed::int( $rows[ $count - 1 ]['mid'] ?? 0 );
				$keep = [];

				foreach ( $rows as $row ) {
					$key = Typed::str( $row['meta_key'] ?? '' );

					if ( 1 === preg_match( self::item_regex( $item ), $key ) && ( self::PENDING_KEY !== $key || self::stopped_mark( Typed::str( $row['meta_value'] ?? '' ) ) ) ) {
						$keep[] = $row;
					}
				}

				$unread = '';
				$fps    = ObjectFingerprint::for_ids( self::object_kind( $pseudo ), array_map( static fn( array $r ): int => Typed::int( $r['object_id'] ?? 0 ), $keep ), $unread );

				if ( '' !== $unread ) {
					self::read_failed( $unread );
				}

				foreach ( $keep as $row ) {
					$object_id = Typed::int( $row['object_id'] ?? 0 );
					$out       = [
						'object_id'  => $object_id,
						'meta_key'   => Typed::str( $row['meta_key'] ?? '' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Array key in an export row, not a query argument.
						'meta_value' => Typed::str( $row['meta_value'] ?? '' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Array key in an export row, not a query argument.
					];

					if ( isset( $fps[ $object_id ] ) ) {
						$out[ ObjectFingerprint::FIELD ] = $fps[ $object_id ];
					}

					yield $out;
				}
			} while ( self::EXPORT_BATCH === $count );
		}
	}

	/**
	 * The envelope's `object_max_ids`: the highest ids, the write time and the classic menus (id => slug) when the file
	 * was written. No import reads it: it tells content the file knew from later content (ids can be reused).
	 *
	 * @return array{post: int, term: int, order: int, at: string, at_local: string, menus: array<int, string>|null}
	 * @throws \RuntimeException When a read fails.
	 */
	public static function object_max_ids(): array {
		$wpdb = Typed::wpdb();

		$max   = static fn( string $sql, string $what ): int => Typed::int( array_values( self::confirmed( $sql, $what )[0] ?? [] )[0] ?? null );
		$post  = $max( (string) $wpdb->prepare( 'SELECT MAX(ID) FROM %i', $wpdb->posts ), 'the highest post id' );
		$term  = $max( (string) $wpdb->prepare( 'SELECT MAX(term_id) FROM %i', $wpdb->terms ), 'the highest term id' );
		$order = self::hpos() ? $max( (string) $wpdb->prepare( 'SELECT MAX(id) FROM %i', $wpdb->prefix . 'wc_orders' ), 'the highest order id' ) : $post;
		$menus = self::confirmed( $wpdb->prepare( 'SELECT t.term_id, t.slug FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id AND tt.taxonomy = %s LIMIT %d', $wpdb->terms, $wpdb->term_taxonomy, 'nav_menu', self::MENUS_MAX + 1 ), 'the classic menus' );

		return [
			'post'     => $post,
			'term'     => $term,
			'order'    => $order,
			'at'       => gmdate( 'Y-m-d H:i:s' ),
			'at_local' => current_time( 'mysql' ),
			// Past MENUS_MAX menus none is listed, and no menu loses a value.
			'menus'    => count( $menus ) > self::MENUS_MAX ? null : array_column( array_map( static fn( array $r ): array => [ Typed::int( $r['term_id'] ?? 0 ), Typed::str( $r['slug'] ?? '' ) ], $menus ), 1, 0 ),
		];
	}

	/**
	 * Whether a pending mark is a stopped worker's: older than a lease (younger: a live call writes the translation).
	 *
	 * @param string $value Mark.
	 * @return bool
	 */
	private static function stopped_mark( string $value ): bool {
		return 1 === preg_match( self::PENDING_SHAPE, $value ) && time() - (int) $value >= \PerfLocale\Background\JobResume::LEASE;
	}

	/**
	 * One page of meta rows after a meta id, by exact key or LIKE prefix, joined to the order table for orders.
	 *
	 * Four literal statements, so every identifier is bound with %i.
	 *
	 * @param \wpdb                                       $wpdb       Database.
	 * @param string                                      $table      Meta table.
	 * @param string                                      $id_col     Meta row id column.
	 * @param string                                      $object_col Object id column.
	 * @param array{0: string, 1: string, 2: string}|null $join       Order table, its id and type columns (orders only).
	 * @param bool                                        $prefix     Match the key by LIKE prefix (true) or exactly.
	 * @param string                                      $key_arg    The LIKE pattern or the exact key.
	 * @param int                                         $last       Last meta id read.
	 * @return list<array<string, mixed>>|null The page's rows; null when the read did not run (Readback).
	 */
	private static function meta_page( \wpdb $wpdb, string $table, string $id_col, string $object_col, ?array $join, bool $prefix, string $key_arg, int $last ): ?array {
		if ( null === $join ) {
			$sql = $prefix
				? $wpdb->prepare( 'SELECT m.%i AS mid, m.%i AS object_id, m.meta_key, m.meta_value FROM %i m WHERE m.meta_key LIKE %s AND m.%i > %d ORDER BY m.%i ASC LIMIT %d', $id_col, $object_col, $table, $key_arg, $id_col, $last, $id_col, self::EXPORT_BATCH )
				: $wpdb->prepare( 'SELECT m.%i AS mid, m.%i AS object_id, m.meta_key, m.meta_value FROM %i m WHERE m.meta_key = %s AND m.%i > %d ORDER BY m.%i ASC LIMIT %d', $id_col, $object_col, $table, $key_arg, $id_col, $last, $id_col, self::EXPORT_BATCH );
		} else {
			[ $orders, $order_id, $order_type ] = $join;

			$sql = $prefix
				? $wpdb->prepare( 'SELECT m.%i AS mid, m.%i AS object_id, m.meta_key, m.meta_value FROM %i m INNER JOIN %i o ON o.%i = m.%i AND o.%i = %s WHERE m.meta_key LIKE %s AND m.%i > %d ORDER BY m.%i ASC LIMIT %d', $id_col, $object_col, $table, $orders, $order_id, $object_col, $order_type, 'shop_order', $key_arg, $id_col, $last, $id_col, self::EXPORT_BATCH )
				: $wpdb->prepare( 'SELECT m.%i AS mid, m.%i AS object_id, m.meta_key, m.meta_value FROM %i m INNER JOIN %i o ON o.%i = m.%i AND o.%i = %s WHERE m.meta_key = %s AND m.%i > %d ORDER BY m.%i ASC LIMIT %d', $id_col, $object_col, $table, $orders, $order_id, $object_col, $order_type, 'shop_order', $key_arg, $id_col, $last, $id_col, self::EXPORT_BATCH );
		}

		return Readback::select( $wpdb, is_string( $sql ) ? $sql : null );
	}

	/**
	 * Where one meta kind is stored: [ meta table, meta id column, object id column, order table join or null ].
	 *
	 * @param string $pseudo `post_meta`, `term_meta` or `order_meta`.
	 * @return array{0: string, 1: string, 2: string, 3: array{0: string, 1: string, 2: string}|null}
	 * @throws \RuntimeException When WooCommerce's order storage option could not be read.
	 */
	private static function meta_storage( string $pseudo ): array {
		$wpdb = Typed::wpdb();

		if ( 'term_meta' === $pseudo ) {
			return [ $wpdb->termmeta, 'meta_id', 'term_id', null ];
		}

		if ( 'order_meta' === $pseudo ) {
			if ( self::hpos() ) {
				return [ $wpdb->prefix . 'wc_orders_meta', 'id', 'order_id', [ $wpdb->prefix . 'wc_orders', 'id', 'type' ] ];
			}

			return [ $wpdb->postmeta, 'meta_id', 'post_id', [ $wpdb->posts, 'ID', 'post_type' ] ];
		}

		return [ $wpdb->postmeta, 'meta_id', 'post_id', null ];
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS).
	 *
	 * @return bool
	 * @throws \RuntimeException When its option could not be read.
	 */
	public static function hpos(): bool {
		// A blog switch changes the tables and options without loading that blog's WooCommerce classes.
		return 'yes' === self::option( 'woocommerce_custom_orders_table_enabled' );
	}

	/**
	 * The fingerprint kind of a meta kind's objects.
	 *
	 * @param string $pseudo `post_meta`, `term_meta` or `order_meta`.
	 * @return string
	 */
	private static function object_kind( string $pseudo ): string {
		return 'term_meta' === $pseudo ? 'term' : ( 'order_meta' === $pseudo ? 'order' : 'post' );
	}

	/**
	 * The rows of an export read that ran as sent (Readback); a backup is never written from any other answer.
	 *
	 * @internal Also DataExporter's.
	 *
	 * @param string|null $sql  Prepared SELECT.
	 * @param string      $what What is read, for the error.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException When the read did not run, was changed or failed.
	 */
	public static function confirmed( ?string $sql, string $what ): array {
		return Readback::select( Typed::wpdb(), $sql ) ?? self::read_failed( $what );
	}

	/**
	 * Stop an export at a read that did not run as sent.
	 *
	 * @internal Also DataExporter's.
	 *
	 * @param string $what What was read.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	public static function read_failed( string $what ): never {
		$error = (string) Typed::wpdb()->last_error;

		throw new \RuntimeException( esc_html( sprintf( 'PerfLocale export: reading %1$s failed (%2$s) - refusing to emit a partial export.', $what, '' !== $error ? $error : 'the database did not run the read as sent' ) ) );
	}

	/**
	 * As get_option() for an export: core's filters in core's order (option.php); a value not in alloptions from its row.
	 *
	 * A backup holds proven data, so a not-autoloaded option is a checked row read, never a cached value or "absent".
	 *
	 * @internal Also DataExporter's, ObjectFingerprint's and network-export's.
	 *
	 * @param string $option        Option name.
	 * @param mixed  $default_value As get_option().
	 * @return mixed
	 * @throws \RuntimeException When the row read did not run as sent.
	 */
	public static function option( string $option, mixed $default_value = false ): mixed {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hooks.
		/** This filter is documented in wp-includes/option.php */
		$pre = apply_filters( "pre_option_{$option}", false, $option, $default_value );
		/** This filter is documented in wp-includes/option.php */
		$pre = apply_filters( 'pre_option', $pre, $option, $default_value );

		if ( false !== $pre ) {
			return $pre;
		}

		// A cold load that does not run must give core an empty list, not the previous statement's rows.
		if ( ! wp_cache_get( 'alloptions', 'options' ) ) {
			Typed::wpdb()->flush();
		}

		$all = wp_load_alloptions();

		if ( isset( $all[ $option ] ) ) {
			$value = $all[ $option ];
		} else {
			// Neither the options cache nor notoptions is trusted: an earlier cancelled read can leave either wrong.
			$row = OptionRead::of( $option );

			if ( $row->failed ) {
				self::read_failed( 'option ' . $option );
			}

			if ( null === $row->bytes ) {
				/** This filter is documented in wp-includes/option.php */
				return apply_filters( "default_option_{$option}", $default_value, $option, func_num_args() > 1 );
			}

			$value = $row->bytes;
		}

		if ( 'home' === $option && '' === $value ) {
			return self::option( 'siteurl' );
		}

		if ( is_string( $value ) && in_array( $option, [ 'siteurl', 'home', 'category_base', 'tag_base', 'wp_random_base' ], true ) ) {
			$value = untrailingslashit( $value );
		}

		/** This filter is documented in wp-includes/option.php */
		return apply_filters( "option_{$option}", is_string( $value ) ? maybe_unserialize( $value ) : $value, $option );
		// phpcs:enable
	}

	/* ------------------------------------------------------------------ import */

	/**
	 * Import the items of the declared sections from their row lists.
	 *
	 * Runs after the table import commits; each item is written on its own, so a failure here is safe to run again.
	 *
	 * @param ImportReader                                                                                                         $reader  Indexed reader.
	 * @param array<string, array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}>> $lists   `data` member => the items it may carry: a row list and the items of the declared sections (DataExporter::row_list_items()), or an add-on part's row list and that part's items (DataExporter::part_items()).
	 * @param bool                                                                                                                 $replace Replace mode.
	 * @param int                                                                                                                  $max_row Largest row read, in bytes.
	 * @param int                                                                                                                  $size    Rows per piece.
	 * @param bool                                                                                                                 $same_site The file matched this site or the user confirmed a copy: only then is this site's redirect history replaced.
	 * @param bool                                                                                                                 $webhooks The file's uploader might register webhooks; the current user must too.
	 * @return array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>}
	 */
	public static function import( ImportReader $reader, array $lists, bool $replace, int $max_row, int $size, bool $same_site = false, bool $webhooks = false ): array {
		$out = [
			'imported' => 0,
			'skipped'  => 0,
			'reasons'  => [],
			'notes'    => [],
			'matched'  => [],
			'errors'   => [],
		];

		foreach ( $lists as $member => $items ) {
			$member = (string) $member;

			if ( ! $reader->is_row_list( $member ) || 0 === $reader->count( $member ) ) {
				continue;
			}

			// An add-on part's member (`addon_data/<part>/<row list>`) holds rows of the list its name ends with.
			$slash  = strrpos( $member, '/' );
			$pseudo = false === $slash ? $member : substr( $member, $slash + 1 );
			$piece  = [];

			foreach ( $reader->rows( $member, $max_row ) as $row ) {
				$piece[] = $row;

				if ( count( $piece ) >= $size ) {
					ImportLock::heartbeat();
					self::import_piece( $pseudo, $items, $piece, $replace, $out, $same_site, $webhooks );
					$piece = [];
				}
			}

			if ( [] !== $piece ) {
				self::import_piece( $pseudo, $items, $piece, $replace, $out, $same_site, $webhooks );
			}
		}

		$failed = count( $out['errors'] );

		if ( $failed > self::ERRORS_NAMED ) {
			$out['errors']   = array_slice( $out['errors'], 0, self::ERRORS_NAMED );
			$out['errors'][] = sprintf(
				/* translators: %d: number of further values */
				_n( 'And %d more value could not be saved or confirmed. Run the import again.', 'And %d more values could not be saved or confirmed. Run the import again.', $failed - self::ERRORS_NAMED, 'perflocale' ),
				$failed - self::ERRORS_NAMED
			);
		}

		if ( ( $out['reasons']['webhook_secret_new'] ?? 0 ) > 0 ) {
			$count          = $out['reasons']['webhook_secret_new'];
			$out['notes'][] = sprintf(
				/* translators: %d: number of webhooks */
				_n(
					'%d webhook was imported with a new secret: an export never carries webhook secrets. Register it again with the secret its receiver expects.',
					'%d webhooks were imported with a new secret: an export never carries webhook secrets. Register them again with the secret their receivers expect.',
					$count,
					'perflocale'
				),
				$count
			);
			unset( $out['reasons']['webhook_secret_new'] );
		}

		return $out;
	}

	/**
	 * Import one piece of a row list.
	 *
	 * @param string                                                                                                                                                            $pseudo Row list.
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}>                                                             $items  Items the declared sections carry in it.
	 * @param array<int, mixed>                                                                                                                                                 $piece  Decoded rows.
	 * @param bool                                                                                                                                                              $replace Replace mode.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out Result (updated).
	 * @param bool                                                                                                                                                              $same_site The file matched this site or a copy was confirmed.
	 * @param bool $webhooks The file's uploader might register webhooks.
	 * @return void
	 */
	private static function import_piece( string $pseudo, array $items, array $piece, bool $replace, array &$out, bool $same_site, bool $webhooks ): void {
		if ( 'options' === $pseudo ) {
			foreach ( $piece as $row ) {
				self::import_option( $row, $items, $replace, $out, $same_site, $webhooks );
			}

			return;
		}

		// Rows whose key belongs to a declared section: [ object id, meta key, row, item ].
		$rows = [];

		foreach ( $piece as $row ) {
			$row  = Typed::map( $row );
			$key  = $row['meta_key'] ?? null;
			$item = is_string( $key ) ? self::item_for( $items, $key ) : null;
			$id   = Typed::int( $row['object_id'] ?? null );

			if ( null === $item || $id <= 0 ) {
				self::skip( $out, 'not_restorable' );
				continue;
			}

			$rows[] = [ $id, $key, $row, $item ];
		}

		if ( [] === $rows ) {
			return;
		}

		$kind    = self::object_kind( $pseudo );
		$ids     = array_column( $rows, 0 );
		$objects = self::object_types( $kind, $ids );
		$unread  = '';
		$fps     = null === $objects ? [] : ObjectFingerprint::for_ids( $kind, $ids, $unread );

		// Which objects exist is unknown: nothing is written, and the rows are not "object changed".
		if ( null === $objects || '' !== $unread ) {
			foreach ( $rows as [ $id, $key ] ) {
				/* translators: 1: meta key, 2: post, term or order, 3: its ID */
				$out['errors'][] = sprintf( __( 'Not imported: %1$s of %2$s %3$d. The database could not be read. Run the import again.', 'perflocale' ), $key, $kind, $id );
			}

			return;
		}

		foreach ( $rows as [ $id, $key, $row, $item ] ) {
			if ( ! self::object_fits( $item[2], $objects[ $id ] ?? null ) ) {
				self::skip( $out, 'object_changed' );
				continue;
			}

			$cmp = isset( $row[ ObjectFingerprint::FIELD ] ) ? ObjectFingerprint::compare( $row[ ObjectFingerprint::FIELD ], $fps[ $id ] ?? null ) : null;

			if ( null !== $cmp && ! $cmp['match'] ) {
				self::skip( $out, 'object_changed' );
				continue;
			}

			if ( null !== $cmp && $cmp['changed'] ) {
				foreach ( $cmp['parts'] as $part ) {
					$out['matched'][ $part ] = ( $out['matched'][ $part ] ?? 0 ) + 1;
				}

				$out['matched']['_rows'] = ( $out['matched']['_rows'] ?? 0 ) + 1;
			}

			$value = self::meta_value( $key, $row['meta_value'] ?? null, $item[4] ?? null );

			if ( null === $value ) {
				self::skip( $out, 'bad_value' );
				continue;
			}

			$written = self::write_meta( $pseudo, $id, $key, $value, $replace );

			if ( 1 === $written ) {
				++$out['imported'];
			} elseif ( 0 === $written ) {
				++$out['skipped'];
			} elseif ( -2 === $written ) {
				/* translators: 1: meta key, 2: post, term or order, 3: its ID */
				$out['errors'][] = sprintf( __( 'Could not confirm %1$s of %2$s %3$d: the database could not be read after the save. Run the import again.', 'perflocale' ), $key, self::object_kind( $pseudo ), $id );
			} else {
				$out['errors'][] = self::not_saved( $pseudo, $id, $key );
			}
		}

		\PerfLocale\Cache\CacheManager::flush_runtime();
	}

	/**
	 * The error for one meta value the database did not save.
	 *
	 * @param string $pseudo Row list.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @return string
	 */
	private static function not_saved( string $pseudo, int $id, string $key ): string {
		/* translators: 1: meta key, 2: post, term or order, 3: its ID */
		return sprintf( __( 'Not imported: %1$s of %2$s %3$d. The database did not save it. Run the import again.', 'perflocale' ), $key, self::object_kind( $pseudo ), $id );
	}

	/**
	 * The stored values of one meta key of one object, read from its table (no cache); null when the read fails.
	 *
	 * @param string $pseudo Meta kind.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @return array<int, string>|null
	 */
	private static function stored_values( string $pseudo, int $id, string $key ): ?array {
		$wpdb = Typed::wpdb();

		try {
			[ $table, , $object_col ] = self::meta_storage( $pseudo );
		} catch ( \RuntimeException $e ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE %i = %d AND meta_key = %s', $table, $object_col, $id, $key );
		$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		return null === $rows ? null : array_map( static fn( array $r ): string => is_scalar( $r['meta_value'] ?? null ) ? (string) $r['meta_value'] : '', \PerfLocale\Database\MetaRows::only( $rows, $key ) );
	}

	/**
	 * Import one option row.
	 *
	 * @param mixed                                                                                                                                                             $row     Decoded row.
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}>                                                             $items   Option items of the declared sections.
	 * @param bool                                                                                                                                                              $replace Replace mode.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out Result (updated).
	 * @param bool $webhooks The file's uploader might register webhooks.
	 * @return void
	 */
	private static function import_option( $row, array $items, bool $replace, array &$out, bool $same_site = false, bool $webhooks = false ): void {
		$row  = Typed::map( $row );
		$name = Typed::str( $row['name'] ?? null );
		$item = '' !== $name ? self::item_for( $items, $name ) : null;

		if ( null === $item || ! array_key_exists( 'value', $row ) ) {
			self::skip( $out, 'not_restorable' );
			return;
		}

		// Merge rule `never` (configuration): a merge never changes it; the merge notice covers its sections.
		if ( ! $replace && 'never' === ( $item[3] ?? null ) ) {
			++$out['skipped'];
			return;
		}

		$value = $row['value'];

		// An unread stored value is never "none": a merge would drop this site's keys, a replace its webhook secrets.
		try {
			$written = self::write_option( $name, $value, $item, $replace, $out, $same_site, $webhooks );
		} catch ( \RuntimeException $e ) {
			$out['errors'][] = self::READ_FAILED === $e->getCode()
				/* translators: %s: option name */
				? sprintf( __( 'Not imported: option %s. The database could not be read. Run the import again.', 'perflocale' ), $name )
				/* translators: %s: option name */
				: sprintf( __( 'Not imported: option %s. It could not be saved. Check its value in the file, then run the import again.', 'perflocale' ), $name );

			return;
		}

		if ( true === $written ) {
			++$out['imported'];
		} elseif ( false === $written ) {
			++$out['skipped'];
		} elseif ( self::REPORTED === $written ) {
			return;
		} elseif ( self::NOT_SAVED === $written ) {
			$out['errors'][] = \PerfLocale\Router\UrlBases\Values::OPTION === $name
				/* translators: %s: option name */
				? sprintf( __( 'Not imported: option %s. Another save of the URL bases was running, or the database did not save them. Run the import again.', 'perflocale' ), $name )
				/* translators: %s: option name */
				: sprintf( __( 'Not imported: option %s. The database did not save it. Run the import again.', 'perflocale' ), $name );
		} else {
			self::skip( $out, 'bad_value' );
		}
	}


	/**
	 * Write one option row by its item's rule.
	 *
	 * @param string                                                                                                                                              $name      Option name.
	 * @param mixed                                                                                                                                               $value     File value.
	 * @param array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}                                                           $item      Registry item.
	 * @param bool                                                                                                                                                $replace   Replace mode.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out       Result (updated).
	 * @param bool                                                                                                                                                $same_site The file matched this site.
	 * @param bool $webhooks The file's uploader might register webhooks.
	 * @return bool|string|null As save_option(); null when the value is refused.
	 * @throws \RuntimeException When this site's stored value could not be read.
	 */
	private static function write_option( string $name, $value, array $item, bool $replace, array &$out, bool $same_site, bool $webhooks ) {
		switch ( true ) {
			case 'perflocale_slug_redirects' === $name:
				// Another site's old language codes are not this site's: its own redirects stay.
				return $same_site ? self::import_slug_redirects( $value, $replace, $out ) : false;
			case 'perflocale_webhooks' === $name:
				return self::import_webhooks( $value, $out, $webhooks );
			case \PerfLocale\Router\UrlBases\Values::OPTION === $name:
				return self::urlbases_import_option( $value, $out, $same_site );
			case 'perflocale_translator_caps' === $name:
				return self::import_translator_ledger( $value );
			case 'perflocale_shop_manager_caps' === $name:
				return self::import_shop_manager_record( $value );
			case 'gf_form' === $item[2]:
				$form_id = (int) substr( $name, strlen( self::like_prefix( $item[1] ) ) );

				// Only the add-on's own spelling is form N's row (`_07` is another row): any other is refused.
				return self::like_prefix( $item[1] ) . $form_id === $name ? self::import_gf_translations( $name, $form_id, $value, $replace, $out ) : null;
			case is_callable( $item[4] ?? null ):
				return self::import_extension_option( $name, $value, $item[4], $item, $replace );
			default:
				return null;
		}
	}

	/**
	 * This site's stored value of an option for an import write: as option(), an unread row thrown with READ_FAILED so
	 * the report names the cause.
	 *
	 * @param string $name          Option name.
	 * @param mixed  $default_value Default.
	 * @return mixed
	 * @throws \RuntimeException With code READ_FAILED when the row could not be read.
	 */
	private static function stored( string $name, mixed $default_value ): mixed {
		try {
			return self::option( $name, $default_value );
		} catch ( \RuntimeException $e ) {
			throw new \RuntimeException( esc_html( $e->getMessage() ), self::READ_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped.
		}
	}

	/**
	 * Store one imported option: false from update_option() is also core's answer for the value already stored, so a
	 * read of its row tells an unchanged value (false) from one the database did not save (NOT_SAVED).
	 *
	 * @param string    $name     Option name.
	 * @param mixed     $value    Value.
	 * @param bool|null $autoload Autoload.
	 * @return bool|string
	 */
	private static function save_option( string $name, $value, ?bool $autoload ) {
		if ( update_option( $name, $value, $autoload ) ) {
			return true;
		}

		$raw = OptionRead::of( $name )->bytes;

		return null !== $raw && ( maybe_serialize( $value ) === $raw || maybe_unserialize( $raw ) === $value ) ? false : self::NOT_SAVED;
	}

	/**
	 * An add-on's registry option, stored only after the entry's own import sanitizer passed the value.
	 *
	 * Merge: insert_if_absent writes only when this site has none, union_keys adds the keys it lacks; replace writes.
	 *
	 * @param string                                                                                    $name      Option name.
	 * @param mixed                                                                                     $value     File value (decoded JSON: arrays and scalars only).
	 * @param callable                                                                                  $sanitizer The entry's import sanitizer (the item's fifth member).
	 * @param array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string} $item      Registry item.
	 * @param bool                                                                                      $replace   Replace mode.
	 * @return bool|string|null True when written, false when nothing changed, null when the sanitizer refused the value. NOT_SAVED when the database did not save it.
	 * @throws \RuntimeException When the stored value could not be read.
	 */
	private static function import_extension_option( string $name, $value, callable $sanitizer, array $item, bool $replace ) {
		$clean = call_user_func( $sanitizer, $value, $name );

		if ( null === $clean || is_object( $clean ) ) {
			return null;
		}

		$missing = new \stdClass();
		$current = self::stored( $name, $missing );

		if ( ! $replace ) {
			if ( 'union_keys' === $item[3] && is_array( $clean ) ) {
				$clean = ( is_array( $current ) ? $current : [] ) + $clean;
			} elseif ( $current !== $missing ) {
				return false;
			}
		}

		if ( $current === $clean ) {
			return false;
		}

		return self::save_option( $name, $clean, false );
	}

	/**
	 * The language-code redirect map (old code => new code): a merge adds the codes this site lacks, a replace writes the file's.
	 *
	 * @param mixed                                                                                                                                               $value   File value.
	 * @param bool                                                                                                                                                $replace Replace mode.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out     Result (updated).
	 * @return bool|string|null True when written, false when nothing changed, null when the value is not a map. NOT_SAVED when the database did not save it.
	 * @throws \RuntimeException When the stored value could not be read.
	 */
	private static function import_slug_redirects( $value, bool $replace, array &$out ) {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$pattern = \PerfLocale\Database\Repository\LanguageRepository::SLUG_PATTERN;
		$clean   = [];

		foreach ( $value as $old => $new ) {
			$old = sanitize_key( (string) $old );
			$new = is_string( $new ) ? sanitize_key( $new ) : '';

			if ( 1 === preg_match( $pattern, $old ) && 1 === preg_match( $pattern, $new ) && $old !== $new ) {
				$clean[ $old ] = $new;
			}
		}

		$current = (array) self::stored( \PerfLocale\Database\Repository\LanguageRepository::REDIRECTS_OPTION, [] );

		// Read on every front-end request: at most 50 codes, newest last, as LanguageRepository keeps it.
		if ( $replace ) {
			$next = array_slice( $clean, -50, null, true );
		} else {
			// A merge never evicts this site's codes: the file's newest new codes fill the room left.
			$new     = array_diff_key( $clean, $current );
			$room    = max( 0, 50 - count( $current ) );
			$keep    = $room > 0 ? array_slice( $new, -$room, null, true ) : [];
			$next    = $current + $keep;
			$dropped = count( $new ) - count( $keep );

			if ( $dropped > 0 ) {
				$out['notes'][] = sprintf(
					/* translators: %d: number of redirects */
					_n( '%d language-code redirect was not imported: this site already has the maximum of 50.', '%d language-code redirects were not imported: this site already has the maximum of 50.', $dropped, 'perflocale' ),
					$dropped
				);
			}
		}

		if ( $next === $current ) {
			return false;
		}

		return self::save_option( \PerfLocale\Database\Repository\LanguageRepository::REDIRECTS_OPTION, $next, true );
	}

	/**
	 * The URL bases values: a replace writes the file's and forgets this site's old bases (a merge never gets here: the
	 * registry's merge rule is `never`). Syntax only here; the compile that ends the import runs every other rule.
	 *
	 * @param mixed                                                                                                                                                             $value File value.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out   Result (updated).
	 * @return bool|string|null True when written, false when nothing changed, null when the value is not a value set. NOT_SAVED when the database did not save it.
	 */
	private static function urlbases_import_option( $value, array &$out, bool $same_site = false ) {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$incoming = \PerfLocale\Router\UrlBases\Values::shape( $value );
		$dropped  = self::urlbases_invalid( $value );

		foreach ( $incoming['keys'] as $key => $entry ) {
			foreach ( $entry['tr'] ?? [] as $lang => $segs ) {
				if ( '' !== \PerfLocale\Router\UrlBases\Validator::syntax( $segs ) ) {
					unset( $incoming['keys'][ $key ]['tr'][ $lang ] );
					++$dropped;
				}
			}

			foreach ( $entry['hist'] ?? [] as $lang => $list ) {
				$keep     = array_values( array_filter( $list, static fn( string $segs ): bool => '' === \PerfLocale\Router\UrlBases\Validator::syntax( $segs ) ) );
				$dropped += count( $list ) - count( $keep );

				if ( [] === $keep ) {
					unset( $incoming['keys'][ $key ]['hist'][ $lang ] );
				} else {
					$incoming['keys'][ $key ]['hist'][ $lang ] = $keep;
				}
			}

			$reg      = $entry['reg'] ?? [];
			$keep     = array_values( array_filter( $reg, static fn( string $segs ): bool => '' === \PerfLocale\Router\UrlBases\Validator::syntax( $segs ) ) );
			$dropped += count( $reg ) - count( $keep );

			if ( [] === $keep ) {
				unset( $incoming['keys'][ $key ]['reg'] );
			} else {
				$incoming['keys'][ $key ]['reg'] = $keep;
			}
		}

		if ( $dropped > 0 ) {
			$out['notes'][] = sprintf(
				/* translators: %d: number of URL base values */
				_n( '%d URL base value was not imported: it is not a valid URL base.', '%d URL base values were not imported: they are not valid URL bases.', $dropped, 'perflocale' ),
				$dropped
			);
		}

		// The file's old bases and record only; the next compile carries none of this site's stored map forward. Another
		// site's file: its old bases are not this site's, so this site's history and record stay. Only languages this site
		// has, locked in the write's transaction: data under any other slug would bind to a language added later.
		$absent = 0;
		$stored = \PerfLocale\Router\UrlBases\Values::update(
			static function ( array $current, array $live ) use ( $incoming, $same_site, &$absent ): array {
				[ $file, $absent ] = self::urlbases_live_only( $incoming, $live );

				return $same_site ? [ 'forget' => [ '*' ] ] + $file : self::urlbases_keep_history( $file, $current, \PerfLocale\Router\UrlBases\Values::published(), $live );
			}
		);

		if ( null !== $stored && $absent > 0 ) {
			$out['notes'][] = sprintf(
				/* translators: %d: number of URL base values */
				_n( '%d URL base value was not imported: this site has no language with its code.', '%d URL base values were not imported: this site has no language with their codes.', $absent, 'perflocale' ),
				$absent
			);
		}

		return null === $stored ? self::NOT_SAVED : $stored;
	}

	/**
	 * A file's value set without the values, history and recorded addresses of slugs that are no language here, and how
	 * many values and history entries that dropped.
	 *
	 * @param array<string, mixed> $incoming The file's value set, shaped.
	 * @param list<string>         $live     Language slugs of this site.
	 * @return array{0: array<string, mixed>, 1: int}
	 */
	private static function urlbases_live_only( array $incoming, array $live ): array {
		$dropped = 0;
		$keys    = is_array( $incoming['keys'] ?? null ) ? $incoming['keys'] : [];

		foreach ( $keys as $key => $entry ) {
			$entry = is_array( $entry ) ? $entry : [];

			foreach ( [ 'tr', 'hist' ] as $field ) {
				$by_lang = is_array( $entry[ $field ] ?? null ) ? $entry[ $field ] : [];

				foreach ( $by_lang as $lang => $value ) {
					if ( ! in_array( (string) $lang, $live, true ) ) {
						$dropped += 'tr' === $field ? 1 : count( Typed::arr( $value ) );
						unset( $by_lang[ $lang ] );
					}
				}

				if ( isset( $entry[ $field ] ) ) {
					$entry[ $field ] = $by_lang;
				}
			}

			$keys[ $key ] = $entry;
		}

		$incoming['keys'] = $keys;
		$pub              = is_array( $incoming['pub'] ?? null ) ? $incoming['pub'] : [];

		// Recorded addresses are no values (no count), but under a slug that is no language they would refuse its later rename.
		foreach ( $pub as $key => $by_lang ) {
			$pub[ $key ] = array_intersect_key( Typed::arr( $by_lang ), array_flip( $live ) );
		}

		$incoming['pub'] = $pub;

		return [ \PerfLocale\Router\UrlBases\Values::shape( $incoming ), $dropped ];
	}

	/**
	 * $incoming with this site's history, registered bases, published record and pending forget instead of the file's
	 * (another site's are no evidence here): a value of this site that was live and that the file replaces joins the
	 * history. Runs in the values write's transaction (Values::update()).
	 *
	 * @param array<string, mixed>                            $incoming The file's value set, shaped.
	 * @param array<string, mixed>                            $current  This site's stored value set, shaped.
	 * @param array<string, array<string, list<string>>>|null $served   What this site's map serves; null when unread.
	 * @param list<string>                                    $slugs    Language slugs of this site, locked in the transaction.
	 * @return array<string, mixed>
	 */
	private static function urlbases_keep_history( array $incoming, array $current, ?array $served, array $slugs ): array {
		$mine = \PerfLocale\Router\UrlBases\Values::shape( $current );
		$out  = \PerfLocale\Router\UrlBases\Values::shape( $incoming );

		foreach ( array_keys( $out['keys'] ) as $key ) {
			unset( $out['keys'][ $key ]['hist'], $out['keys'][ $key ]['reg'] );
		}

		foreach ( $mine['keys'] as $key => $entry ) {
			// History only for languages this site has: a removed slug's data never waits for a language added later.
			if ( isset( $entry['hist'] ) ) {
				$entry['hist'] = array_intersect_key( $entry['hist'], array_flip( $slugs ) );
			}

			$own = array_filter( array_intersect_key( $entry, [ 'hist' => 0, 'reg' => 0 ] ), static fn( $part ): bool => [] !== $part );

			if ( [] !== $own ) {
				$out['keys'][ $key ] = $own + ( $out['keys'][ $key ] ?? [] );
			}
		}

		$out['v']      = $mine['v'];
		$out['pub']    = array_map( static fn( array $by_lang ): array => array_intersect_key( $by_lang, array_flip( $slugs ) ), $mine['pub'] );
		$out['forget'] = $mine['forget'] ?? [];
		$live          = \PerfLocale\Router\UrlBases\Values::witnesses( $mine, $served );

		foreach ( $mine['keys'] as $key => $entry ) {
			foreach ( array_intersect_key( $entry['tr'] ?? [], array_flip( $slugs ) ) as $lang => $old ) {
				$new = $out['keys'][ $key ]['tr'][ $lang ] ?? '';

				if ( $new !== $old ) {
					$out['keys'][ $key ]['tr'][ $lang ] = $old;
					$out = \PerfLocale\Router\UrlBases\Values::with_value( $out, $key, $lang, $new, $out['keys'][ $key ]['grp'] ?? $entry['grp'] ?? 'core', \PerfLocale\Router\UrlBases\Values::was_live( $live, $key, $lang, $old, $slugs ) );
				}
			}
		}

		return $out;
	}

	/**
	 * Values and history entries of a raw URL bases value set that are not in the stored form.
	 *
	 * @param mixed $value Value set.
	 * @return int
	 */
	private static function urlbases_invalid( $value ): int {
		$n     = 0;
		$valid = static fn( $segs ): bool => is_string( $segs ) && null !== \PerfLocale\Router\UrlBases\Values::clean_segments( $segs );

		foreach ( is_array( $value ) ? (array) ( $value['keys'] ?? [] ) : [] as $key => $entry ) {
			$key_ok = is_string( $key ) && 1 === preg_match( \PerfLocale\Router\UrlBases\Registry::KEY_PATTERN, $key ) && is_array( $entry );

			foreach ( is_array( $entry ) ? (array) ( $entry['tr'] ?? [] ) : [] as $lang => $segs ) {
				$n += ( $key_ok && is_string( $lang ) && \PerfLocale\Router\UrlBases\Values::is_lang( $lang ) && $valid( $segs ) ) ? 0 : 1;
			}

			foreach ( is_array( $entry ) ? (array) ( $entry['hist'] ?? [] ) : [] as $lang => $list ) {
				foreach ( (array) $list as $segs ) {
					$n += ( $key_ok && is_string( $lang ) && \PerfLocale\Router\UrlBases\Values::is_lang( $lang ) && $valid( $segs ) ) ? 0 : 1;
				}
			}

			foreach ( is_array( $entry ) ? (array) ( $entry['reg'] ?? [] ) : [] as $segs ) {
				$n += ( $key_ok && $valid( $segs ) ) ? 0 : 1;
			}
		}

		return $n;
	}

	/**
	 * The webhooks (replace only), for a user who may register them.
	 *
	 * Adds and updates the file's webhooks and keeps the others: an empty list is no data. A refusal adds its own line and
	 * answers REPORTED.
	 *
	 * @param mixed                                                                                                                                                             $value File value.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out   Result (updated).
	 * @param bool $allowed The file's uploader might register webhooks.
	 * @return bool|string|null
	 */
	private static function import_webhooks( $value, array &$out, bool $allowed ) {
		if ( ! is_array( $value ) ) {
			return null;
		}

		if ( [] === $value ) {
			return false;
		}

		if ( ! $allowed || ! self::may_carry_webhooks() ) {
			$out['notes'][] = \PerfLocale\Api\WebhookController::register_denied_message();

			return false;
		}

		// Under the REST writers' lock, written only over the list read: a registration since the read is never lost.
		$written = \PerfLocale\Concurrency\Lock::with(
			'webhooks_write',
			10,
			static function () use ( $value, &$out ) {
				return self::replace_webhooks( $value, $out );
			}
		);

		// Lock::with() answers null when busy.
		if ( ! is_bool( $written ) && ! is_string( $written ) ) {
			/* translators: %s: option name */
			$out['errors'][] = sprintf( __( 'Not imported: option %s. A webhook was being registered or deleted at the same time. Run the import again.', 'perflocale' ), 'perflocale_webhooks' );

			return self::REPORTED;
		}

		return $written;
	}

	/**
	 * The webhooks replace, run under the `webhooks_write` lock.
	 *
	 * The file carries no secrets: a stored webhook it updates keeps its id and secret, an added one gets a new secret.
	 *
	 * @param array<mixed>                                                                                                                                        $value File value.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out   Result (updated).
	 * @return bool|string
	 */
	private static function replace_webhooks( array $value, array &$out ) {
		// Unread or damaged is not empty: the import would replace every secret (rule A).
		$stored = \PerfLocale\Api\WebhookController::stored_for_write();

		if ( 'list_damaged' === $stored ) {
			$out['errors'][] = \PerfLocale\Api\WebhookController::damaged_message();

			return self::REPORTED;
		}

		if ( is_string( $stored ) ) {
			/* translators: %s: option name */
			$out['errors'][] = sprintf( __( 'Not imported: option %s. The saved webhook list could not be read. Run the import again.', 'perflocale' ), 'perflocale_webhooks' );

			return self::REPORTED;
		}

		$current = $stored[0];
		$events  = \PerfLocale\Api\WebhookController::valid_events();
		$file    = [];

		foreach ( $value as $hook ) {
			if ( ! is_array( $hook ) || ! is_string( $hook['url'] ?? null ) ) {
				continue;
			}

			$url   = esc_url_raw( $hook['url'] );
			$parts = wp_parse_url( $url );

			if ( '' === $url || ! \PerfLocale\Helper::is_valid_url( $url ) || ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				continue;
			}

			$hook_events = array_values( array_intersect( Typed::strs( $hook['events'] ?? [] ), $events ) );

			if ( [] === $hook_events ) {
				continue;
			}

			$id = is_string( $hook['id'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9-]{1,64}\z/', $hook['id'] ) ? $hook['id'] : wp_generate_uuid4();

			$file[ $id ] = [
				'url'        => $url,
				'events'     => $hook_events,
				'created_at' => is_string( $hook['created_at'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $hook['created_at'] ) ? $hook['created_at'] : gmdate( 'Y-m-d H:i:s' ),
			];
		}

		$next   = $current;
		$claims = self::claim_webhooks( $file, $current );

		foreach ( $file as $id => $hook ) {
			$key = $claims[ $id ] ?? null;
			$own = null === $key ? null : $current[ $key ];

			// Another address under a stored id is another webhook.
			$key ??= array_key_exists( $id, $next ) ? wp_generate_uuid4() : $id;

			$entry           = is_array( $own ) ? $own : $hook;
			$entry['id']     = (string) $key;
			$entry['events'] = $hook['events'];

			if ( ! is_string( $entry['secret'] ?? null ) || '' === $entry['secret'] ) {
				$entry['secret'] = wp_generate_password( 48, true, true );
				self::skip( $out, 'webhook_secret_new', false );
			}

			$next[ $key ] = $entry;
		}

		if ( $next === $current ) {
			return false;
		}

		// As WebhookController stores it: autoloaded only while empty, so the secrets stay out of alloptions.
		$written = \PerfLocale\Api\WebhookController::store_list( $next, $current, $stored[1], [] === $next );

		// The file's list differs, so 'unchanged' is a pre_update_option filter that kept the stored list.
		if ( false === $written ) {
			/* translators: %s: option name */
			$out['errors'][] = sprintf( __( 'Not imported: option %s. A plugin on this site kept the saved webhook list.', 'perflocale' ), 'perflocale_webhooks' );

			return self::REPORTED;
		}

		return null === $written ? self::NOT_SAVED : $written;
	}

	/**
	 * The stored webhook each file webhook updates: same id and address first, then same address, each claimed once.
	 *
	 * @param array<array-key, array{url: string, events: array<int, string>, created_at: string}> $file   File webhooks by id.
	 * @param array<mixed>                                                                         $stored Stored list.
	 * @return array<array-key, array-key> File id => stored key.
	 */
	private static function claim_webhooks( array $file, array $stored ): array {
		$claims = [];
		$free   = [];

		foreach ( $stored as $key => $hook ) {
			if ( ! is_array( $hook ) || ! is_string( $hook['url'] ?? null ) ) {
				continue;
			}

			if ( isset( $file[ $key ] ) && $file[ $key ]['url'] === $hook['url'] ) {
				$claims[ $key ] = $key;
			} else {
				$free[ $hook['url'] ][] = $key;
			}
		}

		foreach ( $file as $id => $hook ) {
			if ( ! isset( $claims[ $id ] ) && [] !== ( $free[ $hook['url'] ] ?? [] ) ) {
				$claims[ $id ] = array_shift( $free[ $hook['url'] ] );
			}
		}

		return $claims;
	}

	/**
	 * The Translator capability ledger (replace only), limited to the capabilities a roles restore may grant.
	 *
	 * @param mixed $value File value.
	 * @return bool|string|null
	 */
	private static function import_translator_ledger( $value ) {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$next = [
			'granted' => self::cap_map( $value['granted'] ?? [] ),
			'removed' => self::cap_list( $value['removed'] ?? [] ),
			'denied'  => self::cap_list( $value['denied'] ?? [] ),
		];

		if ( get_option( 'perflocale_translator_caps' ) === $next ) {
			return false;
		}

		return self::save_option( 'perflocale_translator_caps', $next, false );
	}

	/**
	 * The Shop Manager grant record (replace only).
	 *
	 * @param mixed $value File value.
	 * @return bool|string|null
	 */
	private static function import_shop_manager_record( $value ) {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$next = [ 'granted' => self::cap_map( $value['granted'] ?? [] ) ];

		if ( isset( $value['removed'] ) ) {
			$next['removed'] = self::cap_list( $value['removed'] );
		}

		if ( get_option( 'perflocale_shop_manager_caps' ) === $next ) {
			return false;
		}

		// Autoloaded, as TranslatorRole stores it: read on every admin_init of a WooCommerce site.
		return self::save_option( 'perflocale_shop_manager_caps', $next, true );
	}

	/**
	 * Capability => grant, only PerfLocale capabilities and the editing capabilities the Translator role needs.
	 *
	 * @param mixed $map Raw map.
	 * @return array<string, bool>
	 */
	private static function cap_map( $map ): array {
		$out = [];

		foreach ( is_array( $map ) ? $map : [] as $cap => $grant ) {
			$cap = sanitize_key( (string) $cap );

			if ( self::restorable_cap( $cap ) ) {
				$out[ $cap ] = (bool) $grant;
			}
		}

		return $out;
	}

	/**
	 * A list of capability names, restricted as cap_map().
	 *
	 * @param mixed $caps Raw list.
	 * @return array<int, string>
	 */
	private static function cap_list( $caps ): array {
		$out = [];

		foreach ( is_array( $caps ) ? $caps : [] as $cap ) {
			$cap = is_string( $cap ) ? sanitize_key( $cap ) : '';

			if ( self::restorable_cap( $cap ) ) {
				$out[] = $cap;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether an import may record this capability.
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	private static function restorable_cap( string $cap ): bool {
		return str_starts_with( $cap, 'perflocale_' )
			|| in_array( $cap, [ 'read', 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'upload_files' ], true );
	}

	/**
	 * One form's Gravity Forms translations: the whole map written once from one confirmed read, each language through
	 * the add-on's sanitizer (its own save is a get_option() read-modify-write that takes an unread row for none).
	 *
	 * @param string                                                                                                                                              $name    Option name.
	 * @param int                                                                                                                                                 $form_id Form ID.
	 * @param mixed                                                                                                                                               $value   Language code => translations.
	 * @param bool                                                                                                                                                $replace Replace mode.
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out     Result (updated).
	 * @return bool|string|null True when written, false when nothing changed, null when the value is not a map. NOT_SAVED when the database did not save it.
	 * @throws \RuntimeException When the stored value could not be read.
	 */
	private static function import_gf_translations( string $name, int $form_id, $value, bool $replace, array &$out ) {
		if ( ! is_array( $value ) || $form_id <= 0 ) {
			return null;
		}

		$plugin   = \PerfLocale\Plugin::get_instance();
		$registry = $plugin->has( 'addon_registry' ) ? $plugin->get( 'addon_registry' ) : null;
		$addon    = $registry instanceof \PerfLocale\Addon\AddonRegistry ? ( $registry->get_addons()['gravity-forms'] ?? null ) : null;

		if ( ! is_object( $addon ) || ! method_exists( $addon, 'sanitize_translations' ) || ! method_exists( $addon, 'delete_translations' ) || ! class_exists( 'GFAPI' ) ) {
			self::skip( $out, 'addon_inactive', false );
			return false;
		}

		if ( ! \GFAPI::form_id_exists( $form_id ) ) {
			self::skip( $out, 'object_changed', false );
			return false;
		}

		$raw    = self::stored( $name, [] );
		$stored = is_array( $raw ) ? $raw : [];
		$map    = $replace ? [] : $stored;

		foreach ( $value as $slug => $translations ) {
			$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';

			if ( '' === $slug || ! is_array( $translations ) ) {
				continue;
			}

			// Merge: a language this form already has stays this site's.
			if ( ! $replace && is_array( $stored[ $slug ] ?? null ) && [] !== $stored[ $slug ] ) {
				continue;
			}

			$clean = $addon->sanitize_translations( $translations );

			if ( is_array( $clean ) && [] !== $clean ) {
				$map[ $slug ] = $clean;
			}
		}

		if ( $map === $raw ) {
			return false;
		}

		// The add-on deletes its own row (one statement).
		if ( [] === $map ) {
			return $addon->delete_translations( $form_id ) ? true : self::NOT_SAVED;
		}

		return self::save_option( $name, $map, false );
	}

	/**
	 * The value to store for a meta row, or null when the plugin stores no such value under that key.
	 *
	 * Never unserialized: a serialized value is refused.
	 *
	 * @param string        $key       Meta key.
	 * @param mixed         $value     File value.
	 * @param callable|null $sanitizer The registry entry's import sanitizer (add-on entries only).
	 * @return string|null
	 */
	private static function meta_value( string $key, $value, ?callable $sanitizer = null ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = (string) $value;

		if ( is_serialized( $value ) ) {
			return null;
		}

		// An add-on's registry meta: its import sanitizer decides, and only a scalar result is stored.
		if ( null !== $sanitizer ) {
			$clean = call_user_func( $sanitizer, $value, $key );

			return is_scalar( $clean ) && ! is_serialized( (string) $clean ) ? (string) $clean : null;
		}

		if ( str_starts_with( $key, '_perflocale_alt_' ) || str_starts_with( $key, '_perflocale_caption_' ) ) {
			return sanitize_text_field( $value );
		}

		if ( str_starts_with( $key, '_perflocale_description_' ) ) {
			return sanitize_textarea_field( $value );
		}

		if ( str_starts_with( $key, '_perflocale_thumbnail_' ) ) {
			$id = absint( $value );

			return $id > 0 && 'attachment' === get_post_type( $id ) ? (string) $id : null;
		}

		if ( '_perflocale_sync_optout' === $key || '_perflocale_seo_exclude' === $key ) {
			return 'yes' === $value ? 'yes' : null;
		}

		if ( self::PENDING_KEY === $key ) {
			return 1 === preg_match( self::PENDING_SHAPE, $value ) ? $value : null;
		}

		if ( str_starts_with( $key, '_perflocale_menu_' ) ) {
			$id   = absint( $value );
			$term = $id > 0 ? get_term( $id, 'nav_menu' ) : null;

			return $term instanceof \WP_Term ? (string) $id : null;
		}

		if ( '_perflocale_language' === $key ) {
			$slug = sanitize_key( $value );

			return 1 === preg_match( \PerfLocale\Database\Repository\LanguageRepository::SLUG_PATTERN, $slug ) ? $slug : null;
		}

		return null;
	}

	/**
	 * Write one meta value: a merge adds it when the object has none; a replace writes the file's non-empty value over this site's.
	 *
	 * @param string $pseudo  Meta kind.
	 * @param int    $id      Object ID.
	 * @param string $key     Meta key.
	 * @param string $value   Value.
	 * @param bool   $replace Replace mode.
	 * @return int 1 written, 0 nothing to write (same value, merge conflict, no WooCommerce), -1 not saved, -2 unknown (the check could not read).
	 */
	private static function write_meta( string $pseudo, int $id, string $key, string $value, bool $replace ): int {
		if ( 'order_meta' === $pseudo ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : false;

			// WC_Order's meta API, checked by method, so the check needs no WooCommerce class here.
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'update_meta_data' ) || ! method_exists( $order, 'save_meta_data' ) ) {
				return 0;
			}

			$current = Typed::str( $order->get_meta( $key, true ) );

			if ( $current === $value || ( '' !== $current && ( ! $replace || '' === $value ) ) ) {
				return 0;
			}

			// save_meta_data(), not save(): one meta row, no order resave (as EmailTranslation does). It returns nothing.
			$order->update_meta_data( $key, $value );
			$order->save_meta_data();

			$saved = self::saved( $pseudo, $id, $key, $value );

			return null === $saved ? -2 : ( $saved ? 1 : -1 );
		}

		$type = 'term_meta' === $pseudo ? 'term' : 'post';

		if ( metadata_exists( $type, $id, $key ) ) {
			$current = Typed::str( get_metadata( $type, $id, $key, true ) );

			// An empty value is no value (the attachment screen stores '' for every language it shows): Merge fills one, and
			// a file's empty value never erases this site's.
			if ( $current === $value || ( '' !== $current && ( ! $replace || '' === $value ) ) ) {
				return 0;
			}

			$done = false !== update_metadata( $type, $id, $key, wp_slash( $value ) );
		} else {
			$done = false !== add_metadata( $type, $id, $key, wp_slash( $value ), true );
		}

		// False is also core's answer for a value already stored: only a value not stored is a failure.
		if ( $done ) {
			return 1;
		}

		$saved = self::saved( $pseudo, $id, $key, $value );

		return null === $saved ? -2 : ( $saved ? 0 : -1 );
	}

	/**
	 * Whether every stored row of one meta key of one object holds $value (and one does); null when the read failed.
	 *
	 * @param string $pseudo Meta kind.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @param string $value  Value.
	 * @return bool|null
	 */
	private static function saved( string $pseudo, int $id, string $key, string $value ): ?bool {
		$stored = self::stored_values( $pseudo, $id, $key );

		return null === $stored ? null : [ $value ] === array_values( array_unique( $stored ) );
	}

	/**
	 * The type of each object that exists: post type, taxonomy, or order type.
	 *
	 * @param string          $kind `post`, `term` or `order`.
	 * @param array<int, int> $ids  Object IDs.
	 * @return array<int, string>|null Null when a read did not run (unknown, never "gone").
	 */
	private static function object_types( string $kind, array $ids ): ?array {
		$wpdb = Typed::wpdb();

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = [];

		try {
			$hpos = 'order' === $kind && self::hpos();
		} catch ( \RuntimeException $e ) {
			return null;
		}

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			if ( 'term' === $kind ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Core table bound with %i; ids bound one %d each.
				$sql = $wpdb->prepare( "SELECT term_id AS id, taxonomy AS type FROM %i WHERE term_id IN ({$placeholders})", $wpdb->term_taxonomy, ...$chunk );
			} elseif ( 'order' === $kind && $hpos ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WooCommerce table bound with %i; ids bound one %d each.
				$sql = $wpdb->prepare( "SELECT id, type FROM %i WHERE id IN ({$placeholders})", $wpdb->prefix . 'wc_orders', ...$chunk );
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Core table bound with %i; ids bound one %d each.
				$sql = $wpdb->prepare( "SELECT ID AS id, post_type AS type FROM %i WHERE ID IN ({$placeholders})", $wpdb->posts, ...$chunk );
			}

			$rows = Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

			if ( null === $rows ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$out[ Typed::int( $row['id'] ?? 0 ) ] ??= Typed::str( $row['type'] ?? '' );
			}
		}

		return $out;
	}

	/**
	 * Whether an object of this type may carry an item for that object kind; no kind (add-on meta) fits any existing object.
	 *
	 * @param string|null $kind Item object kind (attachment, nav_menu, ...), or null.
	 * @param string|null $type The object's type here, null when it does not exist.
	 * @return bool
	 */
	private static function object_fits( ?string $kind, ?string $type ): bool {
		if ( null === $type ) {
			return false;
		}

		if ( null === $kind ) {
			return true;
		}

		switch ( $kind ) {
			case 'attachment':
				return 'attachment' === $type;
			case 'nav_menu':
				return 'nav_menu' === $type;
			case 'shop_order':
				return 'shop_order' === $type;
			case 'translatable_post':
				return ! in_array( $type, [ 'attachment', 'revision', 'nav_menu_item', 'shop_order' ], true );
			case 'product':
				return 'product' === $type;
			case 'gf_form':
				return true;
			default:
				return false;
		}
	}

	/**
	 * The item a stored name belongs to, among the given items.
	 *
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}> $items Items.
	 * @param string                                                                                                $name  Option name or meta key.
	 * @return array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string}|null
	 */
	private static function item_for( array $items, string $name ): ?array {
		foreach ( $items as $item ) {
			if ( 1 === preg_match( self::item_regex( $item ), $name ) ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Count a row left out, by reason.
	 *
	 * @param array{imported: int, skipped: int, reasons: array<string, int>, notes: array<int, string>, matched: array<string, int>, errors: array<int, string>} $out     Result (updated).
	 * @param string                                                                                                                                                            $reason  Reason key.
	 * @param bool                                                                                                                                                              $skipped Also count it as skipped.
	 * @return void
	 */
	private static function skip( array &$out, string $reason, bool $skipped = true ): void {
		if ( $skipped ) {
			++$out['skipped'];
		}

		$out['reasons'][ $reason ] = ( $out['reasons'][ $reason ] ?? 0 ) + 1;
	}

	/**
	 * Whether a name has a placeholder.
	 *
	 * @param string $pattern Name.
	 * @return bool
	 */
	private static function has_placeholder( string $pattern ): bool {
		return str_contains( $pattern, '{' );
	}

	/**
	 * The literal part of a name before its first placeholder.
	 *
	 * @param string $pattern Name.
	 * @return string
	 */
	private static function like_prefix( string $pattern ): string {
		$at = strpos( $pattern, '{' );

		return false === $at ? $pattern : substr( $pattern, 0, $at );
	}

	/**
	 * The regular expression an item's name stands for: the registry's own, or this class's for {lang} and {id}.
	 *
	 * @param array{0: string, 1: string, 2: string|null, 3: string|null, 4: callable|null, 5?: string} $item Item.
	 * @return string
	 */
	private static function item_regex( array $item ): string {
		return isset( $item[5] ) && '' !== $item[5] ? $item[5] : self::to_regex( $item[1] );
	}

	/**
	 * Anchored regular expression for a name.
	 *
	 * @param string $pattern Name.
	 * @return string
	 */
	private static function to_regex( string $pattern ): string {
		$parts = preg_split( '/(\{[a-z0-9]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE );
		$re    = '';

		foreach ( (array) $parts as $part ) {
			$re .= self::PLACEHOLDERS[ $part ] ?? preg_quote( (string) $part, '/' );
		}

		// \z, not $: a name with a trailing newline is another name.
		return '/^' . $re . '\z/';
	}
}
