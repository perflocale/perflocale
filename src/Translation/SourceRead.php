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
	 * The source row or its untrusted cached fallback.
	 *
	 * @var \WP_Post|null
	 */
	private ?\WP_Post $row = null;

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
	 * The title as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 */
	public function title( bool &$cleaned = false ): string {
		return $this->verdict()->title( $this->column( 'post_title' ), $cleaned );
	}

	/**
	 * The content as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 */
	public function content( bool &$cleaned = false ): string {
		return $this->verdict()->bytes( $this->column( 'post_content' ), null, $cleaned );
	}

	/**
	 * The excerpt as the verdict leaves it.
	 *
	 * @param bool $cleaned Set to true when cleaning changed more than entities.
	 * @return string
	 */
	public function excerpt( bool &$cleaned = false ): string {
		return $this->verdict()->bytes( $this->column( 'post_excerpt' ), null, $cleaned );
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
			$this->verdict = null === $row ? SourceVerdict::undecided() : SourceTrust::verdict( $this->source_id, $row );

			// Cache eviction between columns must not mix edits. Only the database row can establish trust.
			$post       = $row ?? ( $this->source_id > 0 ? get_post( $this->source_id ) : null );
			$this->row  = $post instanceof \WP_Post ? $post : null;
			$this->done = true;
		}

		return $this->row;
	}
}
