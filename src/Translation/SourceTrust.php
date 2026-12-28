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

	/** Most levels of JSON read (PHP counts the values inside as one more); deeper JSON counts as unreadable. */
	private const JSON_DEPTH = 32;

	/** Most levels a JSON text may itself be nested at, in arrays or in strings of other JSON. */
	private const TEXT_DEPTH = 16;

	/** Most memory, in bytes, for the tree PHP before 8.3 must build to check JSON; it can take 100 times the size of the text. */
	private const TREE_BYTES = 48000000;

	/**
	 * Text that can hold a tag once decoded, however often: `<`, or an escape of `<` or of any character such an escape is
	 * written with, as JSON (`\u003c`) or PHP's serialized `S:` strings (`\3c`) write it: `\`, `u`, `0`, `3` to `7`, `c`, `C`.
	 */
	private const MAY_HOLD_TAG = '/<|\\\\(?:u00)?(?:3c|5c|75|3[03-7]|[46]3)/i';

	/** Data whose reader decodes what KSES cannot see: ASCII escapes of JSON, `S:` strings. */
	private const HIDES_TEXT = '/\\\\u00[0-7]|S:[0-9]+:\\\\*"/';

	/**
	 * The trust verdict on a source's writers, required by every path that writes its bytes into another post.
	 *
	 * @param int           $source_id Source post.
	 * @param \WP_Post|null $row       The post as read from its row (writers()); null: the cached post.
	 * @param bool          $unread    Set to true when the writers read did not run (writers()).
	 * @return SourceVerdict
	 */
	public static function verdict( int $source_id, ?\WP_Post $row = null, bool &$unread = false ): SourceVerdict {
		$writers = self::writers( $source_id, $row, $unread );

		return SourceVerdict::decide( $source_id, $writers, $unread );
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
	 * A post's author and last editor (0: no `_edit_last` row), the editor always from its rows, past every cache.
	 * Null when the post or the rows are unreadable, or there is no single row holding one user id: such a post is untrusted.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $row     The post as read from its row; null: the cached post.
	 * @param bool          $unread  Set to true when the `_edit_last` read failed (a malformed row is not unread).
	 * @return array{int, int}|null
	 */
	public static function writers( int $post_id, ?\WP_Post $row = null, bool &$unread = false ): ?array {
		global $wpdb;

		$unread = false;

		$post = $row ?? ( $post_id > 0 ? get_post( $post_id ) : null );

		if ( ! $post instanceof \WP_Post || ! $wpdb instanceof \wpdb ) {
			$unread = $post instanceof \WP_Post;

			return null;
		}

		$read = self::stored_rows( $wpdb->prepare( "SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key = '_edit_last'", $wpdb->postmeta, $post_id ) );
		$unread = null === $read;
		$rows = array_column( \PerfLocale\Database\MetaRows::only( $read ?? [], '_edit_last' ), 'meta_value' );

		// Unreadable (null), or rows but none of exactly this key: unknown, so untrusted.
		if ( [] === $rows && [] !== $read ) {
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
	 * @throws KsesFailed When kses gave no result: nothing is sent.
	 */
	public static function mt_source( string $value ): string {
		if ( ! str_contains( $value, '<' ) ) {
			return $value;
		}

		require_once __DIR__ . '/KsesFailed.php';
		$input = \PerfLocale\MachineTranslation\TranslationService::sanitize_mt_value( $value );
		$clean = KsesFailed::unless_cleaned( 'wp_kses_post', $input );

		return self::lone_amp( $value ) === $clean ? $value : $clean;
	}

	/**
	 * A meta row from an untrusted post as a user without `unfiltered_html` may store it: strings through KSES, arrays
	 * leaf by leaf, JSON text by text. Null when an object, serialized text, a key in JSON or JSON that cannot be read would
	 * change: the row is then not copied.
	 *
	 * Inside an array such a string leaf becomes '' and the rest of the array is kept ($cut set): a builder tree loses
	 * one setting, not the whole layout. Objects and over-deep arrays still refuse the row.
	 *
	 * @param mixed $value   Row as read (unslashed).
	 * @param int   $depth   Nesting depth.
	 * @param bool  $cut     Set to true when a leaf was emptied or a text in JSON cleaned.
	 * @param bool  $changed Set to true when KSES changed a string (kept cleaned, emptied or refused).
	 * @return mixed
	 * @throws KsesFailed Below depth 0 only: the depth-0 call refuses the row (null).
	 */
	public static function least_row( mixed $value, int $depth = 0, bool &$cut = false, bool &$changed = false ): mixed {
		require_once __DIR__ . '/KsesFailed.php';

		// A leaf kses fails on refuses the whole row, however deep it lies (array, object or JSON), never a leaf cut to ''.
		try {
			return self::least_value( $value, $depth, $cut, $changed );
		} catch ( KsesFailed $e ) {
			if ( $depth > 0 ) {
				throw $e;
			}

			$changed = true;

			return null;
		}
	}

	/**
	 * least_row() for one value of the row.
	 *
	 * @param mixed $value   Value.
	 * @param int   $depth   Nesting depth.
	 * @param bool  $cut     As least_row().
	 * @param bool  $changed As least_row().
	 * @return mixed
	 * @throws KsesFailed When kses failed on a text.
	 */
	private static function least_value( mixed $value, int $depth, bool &$cut, bool &$changed ): mixed {
		if ( is_array( $value ) ) {
			if ( $depth > 32 ) {
				return null;
			}

			foreach ( $value as $k => $leaf ) {
				$clean = self::least_value( $leaf, $depth + 1, $cut, $changed );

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
			$data = serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A read-only probe of a stored row.

			if ( ! self::holds_markup( $data ) ) {
				return $value;
			}

			// Another class is judged as a whole; so is an object that names one of its own again: the walk could never end.
			if ( \stdClass::class !== get_class( $value ) || $depth > 32 || 1 === preg_match( '/[;{]r:[0-9]+;/i', $data ) ) {
				return null;
			}

			foreach ( get_object_vars( $value ) as $name => $leaf ) {
				foreach ( [ (string) $name, $leaf ] as $part ) {
					$lost = false;
					$kept = self::least_value( $part, $depth + 1, $lost, $lost );

					// The object is kept as it is or not at all, so a leaf only written safer refuses it too. NAN is not itself.
					if ( $lost || ( $kept !== $part && serialize( $kept ) !== serialize( $part ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared only.
						return null;
					}
				}
			}

			return $value;
		}

		// A comparison sign on its own is a setting (a builder's condition); no tag can begin with one of these three.
		if ( ! is_string( $value ) || 1 !== preg_match( self::MAY_HOLD_TAG, $value ) || 1 === preg_match( '/^<(?:=>?|>)$/D', $value ) ) {
			return $value;
		}

		$lost = false;
		$data = self::structured( $value, $depth, $lost );

		// A widget or a theme can print JSON as HTML, where a backslash ends no attribute. In JSON `<` stands in texts alone and
		// means the same as an escape: JSON with a cleaned text, or that KSES would change as HTML, keeps none plain.
		if ( is_string( $data ) && str_contains( $data, '<' ) && ! is_serialized( $data ) && ( $lost || ! self::html_safe( $data ) ) ) {
			$data = str_replace( '<', '\\u003C', $data );
		}

		if ( null !== $data ) {
			$changed = $changed || false === $data || $lost;
			$cut     = $cut || ( false !== $data && $lost );

			return false === $data ? null : $data;
		}

		if ( ! str_contains( $value, '<' ) ) {
			return $value;
		}

		// A lone `<` (a builder's "less than"): 7.2's kses answers nothing for it, older ones escape it.
		$clean = '<' === $value ? '&lt;' : KsesFailed::unless_cleaned( 'wp_kses_post', $value );

		if ( self::lone_amp( $value ) === $clean ) {
			return $value;
		}

		$changed = true;

		// Text that only begins with a bracket is cleaned; a change up to its last closing one breaks a builder's shortcode or JSON.
		if ( in_array( ltrim( $value )[0] ?? '', [ '{', '[' ], true ) ) {
			$end = max( (int) strrpos( $value, ']' ), (int) strrpos( $value, '}' ) );

			// Shortcodes that hold no JSON: only their tags must stay, the text between them is text. `[true,` is JSON.
			$tags = static fn( string $text ): array => preg_match_all( '/\[[^\]]*\]/', $text, $found ) ? $found[0] : [];
			$text = 1 === preg_match( '/^\s*\[(?!(?:true|false|null)\s*[,\]])[a-z]/i', $value ) && ! str_contains( $value, '{' ) && $tags( $value ) === $tags( $clean );

			if ( ! $text && ! str_starts_with( $clean, substr( $value, 0, $end + 1 ) ) ) {
				return null;
			}
		}

		// A tag KSES took out may be all that kept the rest from being JSON or serialized.
		return in_array( self::structured( $clean, $depth ), [ null, $clean ], true ) ? $clean : null;
	}

	/**
	 * Whether a cleaned row (least_row()) lost text or markup, not only its spelling.
	 *
	 * @param mixed $was   Row as read.
	 * @param mixed $is    The cleaned row.
	 * @param int   $depth Nesting depth.
	 * @return bool
	 */
	public static function lost( mixed $was, mixed $is, int $depth = 0 ): bool {
		if ( is_string( $was ) && is_string( $is ) ) {
			return \PerfLocale\Resync\MarkupRemoval::found( $was, $is );
		}

		foreach ( is_array( $was ) && is_array( $is ) && $depth <= 32 ? $was : [] as $key => $leaf ) {
			/** @var array<array-key, mixed> $is */
			if ( self::lost( $leaf, $is[ $key ] ?? null, $depth + 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A JSON or serialized value as such a user may store it: itself, JSON with cleaned texts, or false to refuse it; null:
	 * neither, judge it as text. Serialized text is never unserialized here: KSES would leave wrong lengths in it.
	 *
	 * @param string $value Text.
	 * @param int    $depth Nesting depth.
	 * @param bool   $lost  Set to true when KSES changed a text in JSON; not for `<` written as an escape.
	 * @return string|false|null
	 */
	private static function structured( string $value, int $depth, bool &$lost = false ): string|false|null {
		if ( is_serialized( $value ) ) {
			return self::holds_markup( $value ) ? false : $value;
		}

		$mark = str_starts_with( $value, "\xEF\xBB\xBF" ) ? substr( $value, 0, 3 ) : '';
		$json = self::json_cleaned( substr( $value, strlen( $mark ) ), $depth, false, $lost );

		return is_string( $json ) ? $mark . $json : $json;
	}

	/**
	 * JSON with each text KSES changes replaced where it stands, all other bytes as they are; false: a key would change, or it
	 * cannot be read or cleaned safely; null: no JSON. The strings are read from the bytes, not from the decoded tree: of a
	 * repeated key the tree holds only the last.
	 *
	 * @param string $value Text.
	 * @param int    $depth Nesting depth.
	 * @param bool   $again Whether this is the second look at a cleaned value, which must find nothing.
	 * @param bool   $lost  As structured().
	 * @return string|false|null
	 */
	private static function json_cleaned( string $value, int $depth, bool $again = false, bool &$lost = false ): string|false|null {
		$start = ltrim( $value )[0] ?? '';

		// In quotes and without a backslash: a sentence, or JSON that reads the same. Cleaned JSON may have lost its last one.
		if ( '{' !== $start && '[' !== $start && ( '"' !== $start || ( ! $again && ! str_contains( $value, '\\' ) ) ) ) {
			return null;
		}

		// Not function_exists(): a polyfill of json_validate() builds the tree as well.
		$checks = PHP_VERSION_ID >= 80300;

		if ( ! $checks ) {
			// One pass over the bytes. An array or object takes up to 400 bytes, an entry with its key and text up to 160.
			$count = count_chars( $value, 1 ) + [ 44 => 0, 91 => 0, 123 => 0 ];

			if ( 400 * ( $count[91] + $count[123] ) + 160 * $count[44] > self::TREE_BYTES ) {
				return false;
			}
		}

		if ( $depth > self::TEXT_DEPTH || ! ( $checks ? json_validate( $value, self::JSON_DEPTH + 1 ) : null !== json_decode( $value, true, self::JSON_DEPTH + 1 ) ) ) {
			// Unreadable here, but another reader could decode what KSES cannot see. Only a text in quotes that is no JSON is text.
			return ( '"' !== $start || $depth > self::TEXT_DEPTH ) && 1 === preg_match( self::HIDES_TEXT, $value ) ? false : null;
		}

		// The document's own style; what it escapes to be safe inside HTML or an attribute stays escaped.
		$style = str_contains( $value, '\\/' ) ? 0 : JSON_UNESCAPED_SLASHES;

		foreach ( [ '3c' => JSON_HEX_TAG, '3e' => JSON_HEX_TAG, '26' => JSON_HEX_AMP, '27' => JSON_HEX_APOS, '22' => JSON_HEX_QUOT ] as $code => $flag ) {
			$style |= false !== stripos( $value, '\\u00' . $code ) ? $flag : 0;
		}

		$refuse = false;
		$clean  = preg_replace_callback(
			'/"(?:[^"\\\\]++|\\\\.)*+"(?=(\s*:)?)/s',
			static function ( array $token ) use ( $depth, $style, &$refuse, &$lost ): string {
				if ( $refuse || 1 !== preg_match( self::MAY_HOLD_TAG, $token[0] ) ) {
					return $token[0];
				}

				$text = json_decode( $token[0] );
				$new  = is_string( $text ) ? self::least_value( $text, $depth + 1, $lost, $lost ) : null;

				if ( null !== $new && $new === $text ) {
					return $token[0];
				}

				$raw    = 1 === preg_match( '/[\x80-\xFF]/', $token[0] ) && 1 !== preg_match( '/\\\\u(?!00[0-7])/', $token[0] ) ? JSON_UNESCAPED_UNICODE : 0; // An escaped emoji stays escaped: utf8mb3 tables refuse it raw.
				$json   = null === $new || isset( $token[1] ) ? false : json_encode( $new, $style | $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() would repair what must be refused.
				$refuse = false === $json;

				return (string) $json;
			},
			$value
		);

		if ( $refuse || ! is_string( $clean ) ) {
			return false;
		}

		return $clean === $value || ( ! $again && $clean === self::json_cleaned( $clean, $depth, true ) ) ? $clean : false;
	}

	/**
	 * Whether KSES would leave a text as it is; false when it could not be asked.
	 *
	 * @param string $value Text.
	 * @return bool
	 */
	private static function html_safe( string $value ): bool {
		try {
			return self::lone_amp( $value ) === KsesFailed::unless_cleaned( 'wp_kses_post', $value );
		} catch ( KsesFailed $e ) {
			return false;
		}
	}

	/**
	 * Whether serialized data holds a tag KSES would remove, or text its reader decodes further.
	 *
	 * @param string $data Data.
	 * @return bool
	 */
	private static function holds_markup( string $data ): bool {
		return 1 === preg_match( self::MAY_HOLD_TAG, $data ) && ( 1 === preg_match( self::HIDES_TEXT, $data ) || wp_kses_post( $data ) !== self::lone_amp( $data ) );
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
