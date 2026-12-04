<?php
/**
 * What a machine-translation send belongs to (SendGate::open()).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The declared source of a send: stored post content, text typed in this request, or site text. No origin admits
 * everything; an unknown trigger or kind refuses (SendGate::POLICY, SendGate::SITE_KINDS).
 */
final class SendOrigin {

	/**
	 * Origin.
	 *
	 * @param string $kind    post, typed or site.
	 * @param int    $post_id Post whose stored row is checked (0: none).
	 * @param string $trigger Policy row (post, typed) or site kind.
	 * @param bool   $quiet   A protected post is withheld with '' (a job counts it skipped), not the skip message.
	 * @param bool   $granted Text-only: a scheduled publish's grant; SendGate sends only translate_post()'s checked text.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly int $post_id,
		public readonly string $trigger,
		public readonly bool $quiet = false,
		public readonly bool $granted = false
	) {}

	/**
	 * Stored post content sent on a trigger's policy.
	 *
	 * @param int    $post_id Post.
	 * @param string $trigger A SendGate::POLICY key.
	 * @return self
	 */
	public static function post( int $post_id, string $trigger ): self {
		return new self( 'post', $post_id, $trigger );
	}

	/**
	 * Text typed in this request; with $post_id that post's row is checked on the trigger's policy too.
	 *
	 * @param string $trigger A SendGate::POLICY key.
	 * @param int    $post_id Post the text is typed into (0: none).
	 * @return self
	 */
	public static function typed( string $trigger, int $post_id = 0 ): self {
		return new self( 'typed', max( 0, $post_id ), $trigger );
	}

	/**
	 * Site text with no post writer (strings, terms, the connection test).
	 *
	 * @param string $kind A SendGate::SITE_KINDS value.
	 * @return self
	 */
	public static function site( string $kind ): self {
		return new self( 'site', 0, $kind );
	}

	/**
	 * The same origin, a protected post withheld silently; it changes the message only, never what is sent.
	 *
	 * @return self
	 */
	public function silent(): self {
		return new self( $this->kind, $this->post_id, $this->trigger, true, $this->granted );
	}

	/**
	 * The same origin under a scheduled publish's grant: only translate_post()'s checked title, content and excerpt
	 * are sent inside it (SendGate::covered()), never a listener's or a nested scope's text.
	 *
	 * @return self
	 */
	public function granted(): self {
		return new self( $this->kind, $this->post_id, $this->trigger, $this->quiet, true );
	}

	/**
	 * Hook argument: no text.
	 *
	 * @param int $blog_id Blog the scope was opened on.
	 * @return array{kind: string, post_id: int, trigger: string, blog_id: int}
	 */
	public function to_array( int $blog_id ): array {
		return [
			'kind'    => $this->kind,
			'post_id' => $this->post_id,
			'trigger' => $this->trigger,
			'blog_id' => $blog_id,
		];
	}
}
