<?php
/**
 * The title PerfLocale gave a translation it created empty.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A translation PerfLocale creates empty (a stub) starts with its source's title, recorded as stored in this
 * protected meta, so a machine fill can tell PerfLocale's copy from a typed title even after the source was retitled.
 * Removed at the first non-autosave save that gives content or another title; never copied to another translation.
 */
final class StubTitle {

	/** The post meta key. */
	public const KEY = '_perflocale_stub_title';

	/**
	 * Record the title of a translation just created, when it is empty and has a title.
	 *
	 * @param \WP_Post $post The new translation, as stored.
	 * @return bool Whether a record was added.
	 */
	public static function record( \WP_Post $post ): bool {
		$title = (string) $post->post_title;

		if ( '' !== (string) $post->post_content || '' === trim( $title ) ) {
			return false;
		}

		return false !== \PerfLocale\Database\MetaRows::add( (int) $post->ID, self::KEY, wp_slash( $title ) );
	}

	/**
	 * Whether an empty translation's title is a copy PerfLocale gave it: its source's title or its recorded stub title. An
	 * old title of the source proves nothing (a person may have typed it). Null when the read failed.
	 * Shared by the ReSync fill (Filler) and the machine translation keep check (TranslationService).
	 *
	 * @since 1.0.8.3
	 *
	 * @param int    $translation_id The translation.
	 * @param string $title          Its title.
	 * @param string $source_title   The source's title.
	 * @return bool|null
	 */
	public static function copied( int $translation_id, string $title, string $source_title ): ?bool {
		$title = trim( $title );

		if ( '' === $title || trim( $source_title ) === $title ) {
			return true;
		}

		$read = \PerfLocale\Database\MetaRows::read( $translation_id, self::KEY );

		return null === $read ? null : isset( $read['rows'][0] ) && self::carries( $title, maybe_unserialize( $read['rows'][0]['value'] ) );
	}

	/**
	 * Whether a recorded title is still the stub's: the record is the stub title's own md5 and the title carries it.
	 * The source's title proves nothing here: the record shows what PerfLocale wrote. Null when the read failed.
	 *
	 * @since 1.0.8.3
	 *
	 * @param int    $translation_id The translation.
	 * @param string $title          Its title.
	 * @param string $record         Its title's WrittenRecord md5.
	 * @return bool|null
	 */
	public static function carries_record( int $translation_id, string $title, string $record ): ?bool {
		$read = \PerfLocale\Database\MetaRows::read( $translation_id, self::KEY );

		if ( null === $read ) {
			return null;
		}

		$stub = isset( $read['rows'][0] ) ? maybe_unserialize( $read['rows'][0]['value'] ) : null;

		return is_string( $stub ) && hash_equals( $record, md5( $stub ) ) && self::carries( $title, $stub );
	}

	/**
	 * Whether an empty translation's excerpt (a WooCommerce short description) with no record is a copy: only while it is its
	 * source's. Shared like copied().
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $excerpt        Its excerpt.
	 * @param string $source_excerpt The source's excerpt.
	 * @return bool
	 */
	public static function excerpt_copied( string $excerpt, string $source_excerpt ): bool {
		return in_array( trim( $excerpt ), [ '', trim( $source_excerpt ) ], true );
	}

	/**
	 * Whether a title is still the recorded one, ignoring outer whitespace and entities vs characters, or equal to
	 * the record after the `title_save_pre` KSES a save without unfiltered_html applies (it strips `<span>`, `<br>`).
	 * KSES runs only when the plain compare fails.
	 *
	 * @param string $title    The title now.
	 * @param mixed  $recorded The record, as read.
	 * @return bool
	 */
	public static function carries( string $title, mixed $recorded ): bool {
		if ( ! is_string( $recorded ) || '' === trim( $recorded ) ) {
			return false;
		}

		$title = self::decoded( $title );

		if ( $title === self::decoded( $recorded ) ) {
			return true;
		}

		$saved = self::decoded( wp_kses( $recorded, 'title_save_pre' ) );

		return '' !== $saved && $title === $saved;
	}

	/**
	 * On a save: remove the record once the post has content or a title that no longer carries it.
	 * Called after save_post loaded the meta, so the read is a cache hit.
	 *
	 * @param \WP_Post $post The post as saved.
	 * @return void
	 */
	public static function forget_spent( \WP_Post $post ): void {
		$recorded = get_post_meta( (int) $post->ID, self::KEY, true );

		if ( '' === $recorded ) {
			return;
		}

		if ( '' === (string) $post->post_content && self::carries( (string) $post->post_title, $recorded ) ) {
			return;
		}

		\PerfLocale\Database\MetaRows::delete( (int) $post->ID, self::KEY );
	}

	/**
	 * A title with its HTML entities decoded, trimmed.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	private static function decoded( string $title ): string {
		return trim( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
