<?php
/**
 * Whose HTML rules a copied or kept source value follows.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SourceVerdict.php';
require_once __DIR__ . '/SourceRead.php';

/**
 * Least trust: a post's markup is kept as written only when the acting user, the post's author and its last editor all
 * have `unfiltered_html`; else it gets the HTML rules of a user without it. Core never KSES-filters meta, so a
 * Contributor's custom field could otherwise reach a page under an administrator's rules. Loaded by require_once.
 */
final class SourceTrust {

	/**
	 * The trust verdict on a source's writers, required by every path that writes its bytes into another post.
	 *
	 * @param int           $source_id Source post.
	 * @param \WP_Post|null $row       The post as read from its row (writers()); null: the cached post.
	 * @return SourceVerdict
	 */
	public static function verdict( int $source_id, ?\WP_Post $row = null ): SourceVerdict {
		return SourceVerdict::decide( $source_id, self::writers( $source_id, $row ) );
	}

	/**
	 * The one read of a source's row for writing its bytes into another post (SourceRead: decided bytes only).
	 *
	 * @param int $source_id Source post.
	 * @return SourceRead
	 */
	public static function read( int $source_id ): SourceRead {
		return new SourceRead( $source_id );
	}

	/**
	 * Whether a post's stored markup may be kept as written.
	 *
	 * @param int           $post_id The post the value comes from.
	 * @param int|null      $actor   The acting user (null: the current one; 0: nobody, so only the post's writers count).
	 * @param \WP_Post|null $row     The post as read from its row (writers()); null: the cached post.
	 * @return bool
	 */
	public static function trusted( int $post_id, ?int $actor = null, ?\WP_Post $row = null ): bool {
		return self::trusted_writers( self::writers( $post_id, $row ), $actor ?? get_current_user_id() );
	}

	/**
	 * Whether these writers (writers()) and the actor (0: none) all have `unfiltered_html`; null never is. An id that is no
	 * user is untrusted: core's user_can() would check an empty user, which on multisite borrows the current super admin.
	 *
	 * @param array{int, int}|null $writers Author and last editor.
	 * @param int                  $actor   Acting user.
	 * @return bool
	 */
	public static function trusted_writers( ?array $writers, int $actor ): bool {
		if ( null === $writers ) {
			return false;
		}

		$users = [ $writers[0] ];

		foreach ( [ $writers[1], $actor ] as $user ) {
			if ( $user > 0 ) {
				$users[] = $user;
			}
		}

		// The user read is the one asked: a second lookup by id could miss a user deleted meanwhile and borrow.
		foreach ( array_unique( $users ) as $user ) {
			$data = $user > 0 ? get_userdata( $user ) : false;

			if ( ! $data || ! user_can( $data, 'unfiltered_html' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A post's author and last editor (0: no `_edit_last` row), read after a meta load checked for a database error.
	 * Null when the post, the load or the row is unreadable, or the row is not one user id: such a post is untrusted.
	 * With $row (the post read from its row) `_edit_last` is read from its rows too: no cache takes part.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $row     The post as read from its row; null: the cached post.
	 * @return array{int, int}|null
	 */
	public static function writers( int $post_id, ?\WP_Post $row = null ): ?array {
		global $wpdb;

		$post = $row ?? ( $post_id > 0 ? get_post( $post_id ) : null );

		if ( ! $post instanceof \WP_Post || ! is_object( $wpdb ) ) {
			return null;
		}

		if ( null !== $row ) {
			if ( ! $wpdb instanceof \wpdb ) {
				return null;
			}

			$read = self::stored_rows( $wpdb->prepare( "SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = '_edit_last'", $wpdb->postmeta, $post_id ) );
			$rows = null === $read ? null : array_column( $read, 'meta_value' );
		} else {
			wp_cache_delete( $post_id, 'post_meta' );
			$rows = get_post_meta( $post_id, '_edit_last', false );
		}

		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			wp_cache_delete( $post_id, 'post_meta' );

			return null;
		}

		if ( [] === $rows ) {
			return [ (int) $post->post_author, 0 ];
		}

		$last = 1 === count( $rows ) ? $rows[0] : null;

		return is_string( $last ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $last ) ? [ (int) $post->post_author, (int) $last ] : null;
	}

	/**
	 * The rows of a read past every cache, or null when it failed: through query(), whose int return is the only proof
	 * it ran (a `query` filter answering '' leaves the previous rows in last_result, which get_row() and get_col() return).
	 *
	 * @param string|null $sql The prepare() result.
	 * @return list<array<string, mixed>>|null
	 */
	public static function stored_rows( ?string $sql ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() result; the rows as stored now.
		$read = $wpdb->query( $sql );

		if ( ! is_int( $read ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$rows = [];

		foreach ( (array) $wpdb->last_result as $row ) {
			$rows[] = array_combine( array_map( 'strval', array_keys( (array) $row ) ), array_values( (array) $row ) );
		}

		return $rows;
	}

	/**
	 * A source text for machine translation from an untrusted post: the MT allowlist, then KSES (what such a user
	 * could save).
	 *
	 * @param string $value Source text.
	 * @return string
	 */
	public static function mt_source( string $value ): string {
		if ( ! str_contains( $value, '<' ) ) {
			return $value;
		}

		$clean = wp_kses_post( \PerfLocale\MachineTranslation\TranslationService::sanitize_mt_value( $value ) );

		return self::lone_amp( $value ) === $clean ? $value : $clean;
	}

	/**
	 * A meta row from an untrusted post as a user without `unfiltered_html` may store it: strings through KSES, arrays
	 * leaf by leaf. Null when a structured string (JSON) or an object would change: the row is then not copied.
	 *
	 * Inside an array such a string leaf becomes '' and the rest of the array is kept ($cut set): a builder tree loses
	 * one setting, not the whole layout. Objects and over-deep arrays still refuse the row.
	 *
	 * @param mixed $value   Row as read (unslashed).
	 * @param int   $depth   Nesting depth.
	 * @param bool  $cut     Set to true when a leaf was emptied.
	 * @param bool  $changed Set to true when KSES changed a string (kept cleaned, emptied or refused).
	 * @return mixed
	 */
	public static function least_row( mixed $value, int $depth = 0, bool &$cut = false, bool &$changed = false ): mixed {
		if ( is_array( $value ) ) {
			if ( $depth > 32 ) {
				return null;
			}

			foreach ( $value as $k => $leaf ) {
				$clean = self::least_row( $leaf, $depth + 1, $cut, $changed );

				if ( null === $clean && null !== $leaf ) {
					if ( ! is_string( $leaf ) ) {
						return null;
					}

					$clean = '';
					$cut   = true;
				}

				$value[ $k ] = $clean;
			}

			return $value;
		}

		if ( is_object( $value ) ) {
			return self::holds_markup( serialize( $value ) ) ? null : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A read-only probe of a stored row.
		}

		if ( ! is_string( $value ) || ! str_contains( $value, '<' ) ) {
			return $value;
		}

		$clean = wp_kses_post( $value );

		if ( self::lone_amp( $value ) === $clean ) {
			return $value;
		}

		$changed = true;

		// KSES would rewrite the escaping of JSON or builder data: not copied rather than corrupted.
		$start = ltrim( $value )[0] ?? '';

		return '{' === $start || '[' === $start ? null : $clean;
	}

	/**
	 * Whether serialized data holds a tag KSES would remove.
	 *
	 * @param string $data Data.
	 * @return bool
	 */
	private static function holds_markup( string $data ): bool {
		return str_contains( $data, '<' ) && wp_kses_post( $data ) !== self::lone_amp( $data );
	}

	/**
	 * A text with each `&` that cannot begin a character reference written as `&amp;`.
	 *
	 * @param string $value Text.
	 * @return string
	 */
	private static function lone_amp( string $value ): string {
		return (string) preg_replace( '/&(?![A-Za-z0-9#])/', '&amp;', $value );
	}
}
