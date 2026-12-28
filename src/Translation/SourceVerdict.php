<?php
/**
 * The one trust decision every path that writes a source's bytes into another post takes.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A source's bytes as stored only when its author and last editor have `unfiltered_html`, else wp_kses_post() (core's
 * rule for its least trusted writer). Built by SourceTrust::verdict() or undecided(); loaded by SourceTrust.php.
 */
final class SourceVerdict {

	/**
	 * Constructor.
	 *
	 * @param int                  $source_id Source post (0: undecided).
	 * @param array{int, int}|null $writers   Author and last editor checked (SourceTrust::writers()).
	 * @param bool                 $stored    Whether those writers may have their bytes kept as stored.
	 * @param bool                 $unread    Whether reading the writers failed.
	 */
	private function __construct( private int $source_id, private ?array $writers, private bool $stored, private bool $unread = false ) {}

	/**
	 * The verdict on these writers of a source (SourceTrust::verdict()).
	 *
	 * @param int                  $source_id Source post.
	 * @param array{int, int}|null $writers   SourceTrust::writers() of it; null is untrusted.
	 * @param bool                 $unread    Whether that read failed (SourceTrust::writers()'s $unread).
	 * @return self
	 */
	public static function decide( int $source_id, ?array $writers, bool $unread = false ): self {
		return new self( $source_id, $writers, $source_id > 0 && SourceTrust::trusted_writers( $writers, 0 ), null === $writers && $unread );
	}

	/**
	 * No decision taken: untrusted.
	 *
	 * @return self
	 */
	public static function undecided(): self {
		return new self( 0, null, false );
	}

	/**
	 * Whether the source's bytes may be written unchanged (the actor aside: it keeps identical trusted bytes).
	 *
	 * @return bool
	 */
	public function as_stored(): bool {
		return $this->stored;
	}

	/**
	 * Whether the writers could not be read: untrusted for bytes, but no proof of untrusted writers, so a caller that
	 * would close or drop something on untrusted keeps it and retries (busy).
	 *
	 * @return bool
	 */
	public function unread(): bool {
		return $this->unread;
	}

	/**
	 * Whether provider output may keep the source's markup: as_stored() and the actor (null: current; 0: none) has
	 * `unfiltered_html`.
	 *
	 * @param int|null $actor Acting user.
	 * @return bool
	 */
	public function with_actor( ?int $actor = null ): bool {
		$actor ??= get_current_user_id();

		return $this->stored && ( $actor <= 0 || SourceTrust::trusted_writers( [ $actor, 0 ], 0 ) );
	}

	/**
	 * Source content as written: unchanged when as_stored(), else core's content rules for a user without
	 * `unfiltered_html` over $narrow's result (outermost, so $narrow and its filters can only narrow).
	 *
	 * @param string                        $bytes   Source bytes.
	 * @param callable(string): string|null $narrow  Path's own cleaner (the MT allowlist), or null.
	 * @param bool                          $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result, or '' for text: the caller refuses.
	 */
	public function bytes( string $bytes, ?callable $narrow = null, bool &$cleaned = false ): string {
		if ( $this->stored ) {
			return $bytes;
		}

		require_once __DIR__ . '/KsesFailed.php';
		$input   = self::without_block_css( null === $narrow ? $bytes : (string) $narrow( $bytes ) );
		$clean   = KsesFailed::unless_cleaned( 'wp_kses_post', $input );
		$cleaned = $cleaned || self::removed( $bytes, $clean );

		return $clean;
	}

	/**
	 * A source excerpt as written: unchanged when as_stored(), else wp_kses_post() (core removes block CSS from content only).
	 *
	 * @param string $excerpt Source excerpt.
	 * @param bool   $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result, or '' for text: the caller refuses.
	 */
	public function excerpt( string $excerpt, bool &$cleaned = false ): string {
		if ( $this->stored ) {
			return $excerpt;
		}

		require_once __DIR__ . '/KsesFailed.php';
		$clean   = KsesFailed::unless_cleaned( 'wp_kses_post', $excerpt );
		$cleaned = $cleaned || self::removed( $excerpt, $clean );

		return $clean;
	}

	/**
	 * Content without what core removes before kses for a user without `edit_css`: block custom CSS (7.0+, priority 8) and
	 * unsafe global styles JSON (9). Core's own callbacks, which take slashed data.
	 *
	 * @param string $content Content.
	 * @return string
	 * @throws KsesFailed When the block parser hit a PCRE limit: core's callback would return the rest unread.
	 */
	public static function without_block_css( string $content ): string {
		if ( str_contains( $content, '<!-- wp:' ) && function_exists( 'wp_strip_custom_css_from_blocks' ) ) {
			// Clears an older error, so the check below is this call's.
			preg_match( '/^/', '' );
			$content = stripslashes( \PerfLocale\Util\Scalar::str( wp_strip_custom_css_from_blocks( addslashes( $content ) ) ) );

			if ( PREG_NO_ERROR !== preg_last_error() ) {
				require_once __DIR__ . '/KsesFailed.php';

				throw KsesFailed::limit();
			}
		}

		return str_starts_with( ltrim( $content ), '{' ) ? (string) wp_unslash( wp_filter_global_styles_post( wp_slash( $content ) ) ) : $content;
	}

	/**
	 * A source title as written: unchanged when as_stored(), else core's title rule (wp_filter_kses on title_save_pre).
	 *
	 * @param string $title   Source title.
	 * @param bool   $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result, or '' for text: the caller refuses.
	 */
	public function title( string $title, bool &$cleaned = false ): string {
		if ( $this->stored ) {
			return $title;
		}

		require_once __DIR__ . '/KsesFailed.php';
		$clean   = KsesFailed::unless_cleaned( static fn( string $t ): mixed => wp_kses( $t, 'title_save_pre' ), $title );
		$cleaned = $cleaned || self::removed( $title, $clean );

		return $clean;
	}

	/**
	 * Whether cleaning changed more than kses' entity normalisation (`Q&A` -> `Q&amp;A` removes no markup).
	 *
	 * @param string $input Bytes given.
	 * @param string $clean Bytes cleaned.
	 * @return bool
	 */
	private static function removed( string $input, string $clean ): bool {
		// A failed normalisation (PCRE limit) counts as removed: the copy warning errs towards naming it.
		return $clean !== $input && $clean !== wp_kses_normalize_entities( $input );
	}

	/**
	 * SQL condition binding a write of stored bytes to the writers checked; '' when untrusted (cleaned bytes need none).
	 * Writer ids only: a role change between check and write is not caught.
	 *
	 * @return string
	 */
	public function holds(): string {
		return $this->stored && null !== $this->writers ? SourceBoundWrite::writers_hold( $this->source_id, $this->writers[0], $this->writers[1] ) : '';
	}
}
