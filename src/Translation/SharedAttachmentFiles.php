<?php
/**
 * Files that several attachments share.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps a deleted attachment's files that another attachment still names (an import leaves one item per language on
 * one upload). Core deletes by the item's own metadata. Loads only while an attachment is being deleted.
 */
final class SharedAttachmentFiles {

	/** Metadata keys that name files of the item itself: core's, and `sources` (webp and avif plugins). */
	private const OWN_FILES = [ 'file', 'sizes', 'original_image', 'source_image', 'animated_video', 'animated_video_poster', 'thumb', 'sources' ];

	/**
	 * Deletions under way, the innermost last, by site and attachment ID. `named`: the file names other attachments hold,
	 * as stored text; null when unread, so every file stays. `depth`: hooks running when it began.
	 *
	 * @var array<string, array{file: string, named: string|null, done: int, depth: int, settled: bool}>
	 */
	private static array $open = [];

	/**
	 * Attachments deleted so far in this request.
	 *
	 * @var int
	 */
	private static int $done = 0;

	/**
	 * Read which files other attachments name, before any listener deletes one (delete_attachment, first).
	 *
	 * @param mixed $post_id Attachment ID.
	 * @return void
	 */
	public static function on_delete( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$key     = self::key( $post_id );
		$file    = get_post_meta( $post_id, '_wp_attached_file', true );
		$depth   = self::depth();

		// Not inside those deletions, so core stopped halfway through them.
		self::$open = array_filter( self::$open, static fn( array $one ): bool => $one['depth'] < $depth );

		unset( self::$open[ $key ] );

		// Core then takes the folder from the metadata, and with neither has no file to delete.
		if ( ! is_string( $file ) || '' === $file ) {
			$file = \PerfLocale\Util\Scalar::str( \PerfLocale\Admin\Typed::arr( wp_get_attachment_metadata( $post_id, true ) )['file'] ?? '' );
		}

		if ( '' === $file ) {
			return;
		}

		self::$open[ $key ] = [
			'file'    => $file,
			'named'   => self::names_beside( $file, $post_id ),
			'done'    => self::$done,
			'depth'   => $depth,
			'settled' => false,
		];

		// First, so a plugin that deletes a companion file inside this filter gets no path.
		add_filter( 'wp_delete_file', [ self::class, 'keep' ], PHP_INT_MIN );
		add_action( 'deleted_post', [ self::class, 'settle' ], PHP_INT_MAX );
		add_action( 'clean_post_cache', [ self::class, 'release' ], PHP_INT_MAX );
	}

	/**
	 * The item's row is gone and core deletes its files next: read again only when a listener deleted another
	 * attachment meanwhile.
	 *
	 * @param mixed $post_id Deleted post ID.
	 * @return void
	 */
	public static function settle( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$key     = self::key( $post_id );

		if ( ! isset( self::$open[ $key ] ) ) {
			return;
		}

		if ( self::$done !== self::$open[ $key ]['done'] ) {
			self::$open[ $key ]['named'] = self::names_beside( self::$open[ $key ]['file'], $post_id );
		}

		self::$open[ $key ]['settled'] = true;
		++self::$done;
	}

	/**
	 * Cancel the deletion of a file another attachment names.
	 *
	 * @param mixed $file Path about to be deleted.
	 * @return mixed '' to keep the file.
	 */
	public static function keep( $file ) {
		$id = array_key_last( self::$open );

		if ( null === $id || ! is_string( $file ) || '' === $file ) {
			return $file;
		}

		// Before the row is gone only the deletion's own listeners delete its files; core comes after.
		if ( ! self::$open[ $id ]['settled'] && self::depth() <= self::$open[ $id ]['depth'] ) {
			return $file;
		}

		// Never a file of another folder, should the rule outlive the deletion (cache invalidation suspended).
		$dir = trim( wp_normalize_path( dirname( self::$open[ $id ]['file'] ) ), '/' );

		if ( '.' !== $dir && ! str_contains( '/' . wp_normalize_path( $file ), '/' . $dir . '/' ) ) {
			return $file;
		}

		$named = self::$open[ $id ]['named'];

		return null === $named || self::has( $named, wp_basename( $file ) ) ? '' : $file;
	}

	/**
	 * End with this one deletion: core cleans the item's cache right after its files (and earlier, for its comments).
	 *
	 * @param mixed $post_id Post ID.
	 * @return void
	 */
	public static function release( $post_id ): void {
		$key = self::key( is_numeric( $post_id ) ? (int) $post_id : 0 );

		if ( empty( self::$open[ $key ]['settled'] ) ) {
			return;
		}

		unset( self::$open[ $key ] );

		if ( [] === self::$open ) {
			remove_filter( 'wp_delete_file', [ self::class, 'keep' ], PHP_INT_MIN );
		}
	}

	/**
	 * Whether stored text names a file, alone or at the end of a path.
	 *
	 * @param string $text Stored text.
	 * @param string $name Base name.
	 * @return bool
	 */
	private static function has( string $text, string $name ): bool {
		return str_contains( $text, '"' . $name . '"' ) || str_contains( $text, '/' . $name . '"' );
	}

	/**
	 * Key of an attachment of the current site.
	 *
	 * @param int $post_id Attachment ID.
	 * @return string
	 */
	private static function key( int $post_id ): string {
		return get_current_blog_id() . ':' . $post_id;
	}

	/**
	 * How many hooks are running, one inside the other.
	 *
	 * @return int
	 */
	private static function depth(): int {
		return count( (array) ( $GLOBALS['wp_current_filter'] ?? [] ) );
	}

	/**
	 * Stored file path, metadata and backup sizes of the attachments made from the same upload, as one text.
	 *
	 * @param string $file    Stored _wp_attached_file.
	 * @param int    $post_id The item being deleted.
	 * @return string|null '' when there is none; null when the read failed.
	 */
	private static function names_beside( string $file, int $post_id ): ?string {
		/** @var \wpdb $wpdb */
		global $wpdb;

		// Core's image editor and big-image scaling append these to the upload's name, so an edited copy is found too.
		$stem = (string) preg_replace( [ '/\.[^.\/]*$/', '/(?<=[^\/])(?:-(?:scaled|rotated|e\d+))+$/' ], '', $file );
		$like = $wpdb->esc_like( $stem );

		$rows = \PerfLocale\Database\Readback::select(
			$wpdb,
			$wpdb->prepare(
				"SELECT f.meta_value AS file, m.meta_key AS part, m.meta_value AS data FROM %i f INNER JOIN %i p ON p.ID = f.post_id AND p.post_type = 'attachment' LEFT JOIN %i m ON m.post_id = f.post_id AND m.meta_key IN ( '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attachment_backup_sources' ) WHERE f.meta_key = '_wp_attached_file' AND f.post_id <> %d AND ( f.meta_value LIKE %s OR f.meta_value LIKE %s OR f.meta_value LIKE %s OR f.meta_value LIKE %s OR f.meta_value = %s )",
				$wpdb->postmeta,
				$wpdb->posts,
				$wpdb->postmeta,
				$post_id,
				$like . '.%',
				$like . '-scaled%',
				$like . '-rotated%',
				$like . '-e%',
				$file
			)
		);

		if ( null === $rows ) {
			return null;
		}

		$named = '';

		foreach ( $rows as $row ) {
			$path = '"/' . ( is_string( $row['file'] ) ? $row['file'] : '' ) . '"';
			$data = is_string( $row['data'] ) ? $row['data'] : '';
			$meta = '_wp_attachment_metadata' === $row['part'] ? maybe_unserialize( $data ) : null;

			if ( is_array( $meta ) ) {
				$own = $path . maybe_serialize( array_intersect_key( $meta, array_flip( self::OWN_FILES ) ) );

				// An item on the same file protects all it names, a plugin's own keys too. For any other item only its own files
				// count: tags are the uploader's text, and a crop names the uploaded picture as its parent.
				$data = self::has( $own, wp_basename( $file ) ) ? $data : $own;
			}

			$named .= $path . $data;
		}

		return $named;
	}
}
