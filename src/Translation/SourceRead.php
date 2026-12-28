<?php
/**
 * One read of a source post's row for writing its bytes into another post, with the verdict taken on that read.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hands out the row's title, content, excerpt and protected units only as its SourceVerdict leaves them, never the raw
 * row. Read once, on first use; an unreadable row is undecided (bytes of the cached post, cleaned). Built by
 * SourceTrust::read(); loaded by SourceTrust.php.
 */
final class SourceRead {

	/**
	 * Whether the row was read.
	 *
	 * @var bool
	 */
	private bool $done = false;

	/**
	 * Whether the row came from the database (not the cached fallback).
	 *
	 * @var bool
	 */
	private bool $from_row = false;

	/**
	 * The source row or its untrusted cached fallback.
	 *
	 * @var \WP_Post|null
	 */
	private ?\WP_Post $row = null;

	/**
	 * Whether $row is the stored row, not the cached fallback.
	 *
	 * @var bool
	 */
	private bool $stored = false;

	/**
	 * The verdict on that read.
	 *
	 * @var SourceVerdict
	 */
	private SourceVerdict $verdict;

	/**
	 * Constructor.
	 *
	 * @param int $source_id Source post.
	 */
	public function __construct( private int $source_id ) {}

	/**
	 * The verdict on the read (holds(), as_stored(), with_actor()).
	 *
	 * @return SourceVerdict
	 */
	public function verdict(): SourceVerdict {
		$this->row();

		return $this->verdict;
	}

	/**
	 * Whether a copy of this post must be private: its stored status is private, or could not be read.
	 *
	 * @return bool
	 */
	public function needs_private_copy(): bool {
		$row = $this->row();

		return null === $row || ! $this->stored || self::is_private_status( $row->post_status );
	}

	/**
	 * Whether a status hides a post as core's `private` does (custom private statuses included).
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function is_private_status( string $status ): bool {
		return 'private' === $status || ! empty( get_post_status_object( $status )->private );
	}

	/**
	 * The title as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result: the caller refuses.
	 */
	public function title( bool &$cleaned = false ): string {
		return $this->verdict()->title( $this->column( 'post_title' ), $cleaned );
	}

	/**
	 * The content as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result: the caller refuses.
	 */
	public function content( bool &$cleaned = false ): string {
		return $this->verdict()->bytes( $this->column( 'post_content' ), null, $cleaned );
	}

	/**
	 * The excerpt as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 * @throws KsesFailed When kses gave no result: the caller refuses.
	 */
	public function excerpt( bool &$cleaned = false ): string {
		return $this->verdict()->excerpt( $this->column( 'post_excerpt' ), $cleaned );
	}

	/**
	 * Whether the row was read and its content is exactly $content: bytes a caller holds are the ones the verdict was
	 * taken on (a ReSync fill prepares from its own post object).
	 *
	 * @param string $content Content the caller holds.
	 * @return bool
	 */
	public function holds( string $content ): bool {
		$row = $this->row();

		return $this->from_row && null !== $row && $row->post_content === $content;
	}

	/**
	 * The row's protected units (ProtectedUnits::of_source()); none when unreadable or untrusted.
	 *
	 * @return array<int, array{bytes: string, chain: string, context: string}>
	 */
	public function units(): array {
		$row = $this->row();

		return null === $row ? [] : ProtectedUnits::of_source( (string) $row->post_content, $this->verdict );
	}

	/**
	 * A column of the row, else of the cached post (then undecided).
	 *
	 * @param string $column Column.
	 * @return string
	 */
	private function column( string $column ): string {
		$post = $this->row();

		if ( null === $post ) {
			return '';
		}

		return match ( $column ) {
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			default        => $post->post_excerpt,
		};
	}

	/**
	 * The row, read on first use, and the verdict from it.
	 *
	 * @return \WP_Post|null
	 */
	private function row(): ?\WP_Post {
		if ( ! $this->done ) {
			$row           = \PerfLocale\MachineTranslation\SendGate::post_row( $this->source_id );
			$this->verdict  = null === $row ? SourceVerdict::undecided() : SourceTrust::verdict( $this->source_id, $row );
			$this->from_row = null !== $row;

			// Cache eviction between columns must not mix edits. Only the database row can establish trust.
			$post         = $row ?? ( $this->source_id > 0 ? get_post( $this->source_id ) : null );
			$this->row    = $post instanceof \WP_Post ? $post : null;
			$this->stored = null !== $row;
			$this->done   = true;
		}

		return $this->row;
	}
}
