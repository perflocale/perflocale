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
	 */
	private function __construct( private int $source_id, private ?array $writers, private bool $stored ) {}

	/**
	 * The verdict on these writers of a source (SourceTrust::verdict()).
	 *
	 * @param int                  $source_id Source post.
	 * @param array{int, int}|null $writers   SourceTrust::writers() of it; null is untrusted.
	 * @return self
	 */
	public static function decide( int $source_id, ?array $writers ): self {
		return new self( $source_id, $writers, $source_id > 0 && SourceTrust::trusted_writers( $writers, 0 ) );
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
	 * Source bytes as written: unchanged when as_stored(), else wp_kses_post() over $narrow's result (outermost, so
	 * $narrow and its filters can only narrow).
	 *
	 * @param string                        $bytes   Source bytes.
	 * @param callable(string): string|null $narrow  Path's own cleaner (the MT allowlist), or null.
	 * @param bool                          $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 */
	public function bytes( string $bytes, ?callable $narrow = null, bool &$cleaned = false ): string {
		if ( $this->stored ) {
			return $bytes;
		}

		$clean   = wp_kses_post( null === $narrow ? $bytes : (string) $narrow( $bytes ) );
		$cleaned = $cleaned || self::removed( $bytes, $clean );

		return $clean;
	}

	/**
	 * A source title as written: unchanged when as_stored(), else core's title rule (wp_filter_kses on title_save_pre).
	 *
	 * @param string $title   Source title.
	 * @param bool   $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 */
	public function title( string $title, bool &$cleaned = false ): string {
		if ( $this->stored ) {
			return $title;
		}

		$clean   = wp_kses( $title, 'title_save_pre' );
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
