<?php
/**
 * XLIFF import: whether the post a unit id names is the post the file was exported from.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Xliff;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A post id alone is no identity: another site has other posts under the same ids. As core's importer (post_exists()),
 * the post's type, title, date and content decide, or this site's own mark of the post (stamp()). Cold: loaded through the
 * PSR-4 fallback.
 */
final class SamePost {

	/**
	 * Whether every `<file>` that holds units of this post was exported from it, by its texts or by this site's mark.
	 *
	 * @param \WP_Post                $post  The stored post the unit ids name.
	 * @param array<int, \DOMElement> $units Its units.
	 * @return bool
	 */
	public static function matches( \WP_Post $post, array $units ): bool {
		$files = [];
		$own   = [];

		foreach ( $units as $unit ) {
			$file = self::file_of( $unit );
			$key  = null === $file ? 0 : spl_object_id( $file );

			$files[ $key ] = $file;
			$own[ $key ][] = $unit;
		}

		foreach ( $files as $key => $file ) {
			if ( ! self::exported_from( $post, $file, $own[ $key ] ) && ! self::is_marked( $post, $file ) ) {
				return false;
			}
		}

		return [] !== $files;
	}

	/**
	 * This site's mark of a post: a keyed hash, so the file does not tell the address. Address and database are in it:
	 * sites made from one starter copy can share salts, ids and guids.
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $site Background\JobSite::stamp().
	 * @return string '' when the site's address could not be read.
	 */
	public static function stamp( \WP_Post $post, string $site ): string {
		$parts = explode( '.', $site );

		if ( 3 !== count( $parts ) || '' === $parts[0] ) {
			return '';
		}

		return substr( \PerfLocale\Util\StateHash::keyed( wp_salt( 'auth' ), 'perflocale-xliff-post', $parts[0], $parts[2], (string) get_current_blog_id(), (string) $post->ID, $post->post_type, $post->guid ), 0, 32 );
	}

	/**
	 * Whether a `<file>` carries this site's mark of the post and its type: its text may have been edited since the export.
	 *
	 * @param \WP_Post         $post Stored post.
	 * @param \DOMElement|null $file The `<file>`.
	 * @return bool
	 */
	private static function is_marked( \WP_Post $post, ?\DOMElement $file ): bool {
		if ( null === $file ) {
			return false;
		}

		$mark = trim( $file->getAttributeNS( XliffExporter::STAMP_NS, 'post' ) );

		return '' !== $mark && $post->post_type === trim( $file->getAttributeNS( XliffExporter::STAMP_NS, 'type' ) )
			&& hash_equals( self::stamp( $post, \PerfLocale\Background\JobSite::stamp() ), $mark );
	}

	/**
	 * Whether the file's text of this post is not the stored text: edited since, or another site's post of the same title.
	 *
	 * @param \WP_Post                $post  Stored post.
	 * @param array<int, \DOMElement> $units Its units.
	 * @return bool
	 */
	public static function changed( \WP_Post $post, array $units ): bool {
		foreach ( [ 'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt ] as $field => $stored ) {
			$text = self::source( $units, $field );

			if ( '' !== $text && ! self::same_text( $text, $stored ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The `<file>` a unit is in, or null.
	 *
	 * @param \DOMElement $unit Unit.
	 * @return \DOMElement|null
	 */
	private static function file_of( \DOMElement $unit ): ?\DOMElement {
		$file = $unit->parentNode;

		while ( $file instanceof \DOMElement && 'file' !== $file->localName ) {
			$file = $file->parentNode;
		}

		return $file instanceof \DOMElement ? $file : null;
	}

	/**
	 * The title the file gives this post, or ''.
	 *
	 * @param array<int, \DOMElement> $units The post's units.
	 * @return string
	 */
	public static function file_title( array $units ): string {
		return self::source( $units, 'title' );
	}

	/**
	 * Whether one `<file>` was exported from this post: never with another type; else the title and, when the file gives
	 * one, the date, or the content if it has words. A date alone proves nothing: copies of one starter site share it.
	 * A type without a date (an undated draft, a scheduled post): the title, every text in the file and every text an
	 * export of the post holds, two sites share titles too. A builder's page has no content in any export.
	 *
	 * @param \WP_Post                $post  Stored post.
	 * @param \DOMElement|null        $file  The `<file>`, or null for units outside one.
	 * @param array<int, \DOMElement> $units The post's units in it.
	 * @return bool
	 */
	private static function exported_from( \WP_Post $post, ?\DOMElement $file, array $units ): bool {
		$type = '';
		$date = '';
		$name = 'post-' . $post->ID;

		$named = null === $file ? [] : [ $file->getAttribute( 'original' ), $file->getAttribute( 'id' ) ];

		// Not the stamps of a <file> that names another post; one a tool renamed keeps its own.
		if ( null !== $file && ( in_array( $name, $named, true ) || [] === preg_grep( '/^post-\d+$/', $named ) ) ) {
			$type = trim( $file->getAttributeNS( XliffExporter::STAMP_NS, 'type' ) );
			$date = trim( $file->getAttributeNS( XliffExporter::STAMP_NS, 'date' ) );
		}

		if ( '' !== $type && $type !== $post->post_type ) {
			return false;
		}

		$title   = self::source( $units, 'title' );
		$content = self::source( $units, 'content' );
		$same    = self::same_text( $title, $post->post_title );
		$proven  = $same && self::is_visible( $title );

		if ( '' !== $type && '' === $date ) {
			// An unread builder meta is no builder: its content must be in the file.
			$owned   = '' !== ( \PerfLocale\MachineTranslation\BuilderLayout::read_owner( $post->ID ) ?? '' );
			$exports = XliffExporter::texts( $post->post_type, $post->post_content, $post->post_excerpt, $owned );

			foreach ( [ 'content' => $post->post_content, 'excerpt' => $post->post_excerpt ] as $field => $stored ) {
				$text = self::source( $units, $field );

				// A shortcode or an image without words must be the same too, but proves nothing.
				if ( '' !== $text || self::has_words( $exports[ $field ] ?? '' ) ) {
					$proven = $proven || self::has_words( $text );
					$same   = $same && self::same_text( $text, $stored );
				}
			}

			return $same && $proven;
		}

		if ( $proven && ( '' === $date || $date === $post->post_date ) ) {
			return true;
		}

		return self::same_text( $content, $post->post_content ) && self::has_words( $content );
	}

	/**
	 * Whether a title shows anything.
	 *
	 * @param string $title Title.
	 * @return bool
	 */
	private static function is_visible( string $title ): bool {
		return 1 === preg_match( '/[^\p{Z}\p{Cc}\p{Cf}]/u', self::decoded( $title ) );
	}

	/**
	 * Whether a reader finds a letter, digit or symbol such as an emoji in a content, image texts included. Block
	 * settings, shortcode settings and punctuation are no words: two posts can share them.
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	private static function has_words( string $content ): bool {
		$content = preg_replace( '/<img\b[^<>]*?\salt\s*=\s*(?:"([^"<>]*)"|\'([^\'<>]*)\')/i', '$1$2<img ', $content ) ?? $content;
		// As core reads a shortcode: up to the first closing bracket.
		$content = (string) preg_replace( '/\[[^\]]*\]/', '', wp_strip_all_tags( $content ) );

		return 1 === preg_match( '/[\p{L}\p{N}\p{So}]/u', self::decoded( $content ) );
	}

	/**
	 * A text with its character references resolved.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function decoded( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The `<source>` text of the post's unit for a field, its segments joined; '' without one.
	 *
	 * @param array<int, \DOMElement> $units The post's units.
	 * @param string                  $field 'title', 'content' or 'excerpt'.
	 * @return string
	 */
	private static function source( array $units, string $field ): string {
		$text = '';

		foreach ( $units as $unit ) {
			if ( ! str_ends_with( $unit->getAttribute( 'id' ), '-' . $field ) ) {
				continue;
			}

			foreach ( $unit->childNodes as $child ) {
				if ( $child instanceof \DOMElement && in_array( $child->localName, [ 'segment', 'ignorable' ], true ) ) {
					$text .= $child->getElementsByTagName( 'source' )->item( 0 )->textContent ?? '';
				}
			}
		}

		return $text;
	}

	/**
	 * Whether a file's source text is the stored text, compared as the exporter writes it and with white space collapsed
	 * (translation tools re-wrap text).
	 *
	 * @param string $file   Text from the file.
	 * @param string $stored Text of the post.
	 * @return bool
	 */
	private static function same_text( string $file, string $stored ): bool {
		// The XML parser reads every line end as \n.
		$stored = str_replace( [ "\r\n", "\r" ], "\n", $stored );

		if ( $file !== $stored ) {
			$file   = self::collapsed( $file );
			$stored = self::collapsed( $stored );
		}

		return $file === $stored;
	}

	/**
	 * A text as exported, with white space collapsed; '' when it cannot be read.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function collapsed( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', XliffExporter::clean( $text ) ) );
	}
}
