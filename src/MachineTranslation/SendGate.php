<?php
/**
 * The one gate in front of every machine-translation send.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Translation\SourceTrust;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SendOrigin.php';
require_once __DIR__ . '/../Translation/SourceTrust.php';

/**
 * Closed by default: a send is refused unless a caller opened a scope (open()) whose origin its policy admits now.
 * Scopes stack and are ANDed. Read-only: the last row read is right before each provider attempt.
 */
final class SendGate {

	/**
	 * Per trigger: a protected post sent by default, only a published post sent, protected refusal named. An unlisted
	 * trigger refuses. Default true only where a person chose that post.
	 *
	 * @var array<string, array{0: bool, 1: bool, 2: bool}>
	 */
	public const POLICY = [
		'auto_publish'   => [ false, true, true ],
		'auto_create'    => [ false, false, true ],
		'site_translate' => [ false, true, false ],
		'bulk'           => [ true, false, false ],
		'cli_ids'        => [ true, false, true ],
		'cli_all'        => [ false, true, true ],
		'rest'           => [ true, false, true ],
		'ability'        => [ true, false, true ],
		'editor'         => [ true, false, true ],
		'resync'         => [ true, false, true ],
		'resync_fill'    => [ true, false, true ],
		'tool'           => [ false, false, true ],
	];

	/** Site text kinds: no post writer, sent as stored (core filters term fields at save). */
	public const SITE_KINDS = [ 'string', 'term', 'connection' ];

	/**
	 * Open scopes, innermost last.
	 *
	 * @var list<array{id: int, origin: SendOrigin, blog: int, raw: bool, why: ?string, told: bool, covered: bool}>
	 */
	private static array $scopes = [];

	/**
	 * Last scope id handed out.
	 *
	 * @var int
	 */
	private static int $last = 0;

	/**
	 * Open a scope; the closure closes it (and any scope left open inside it). Raw (sent uncleaned) is decided here.
	 *
	 * @param SendOrigin $origin Declared source.
	 * @return \Closure(): void
	 */
	public static function open( SendOrigin $origin ): \Closure {
		$id             = ++self::$last;
		self::$scopes[] = [
			'id'      => $id,
			'origin'  => $origin,
			'blog'    => get_current_blog_id(),
			'raw'     => self::raw_at_open( $origin ),
			'why'     => null,
			'told'    => false,
			'covered' => false,
		];

		return static function () use ( $id ): void {
			foreach ( self::$scopes as $i => $scope ) {
				if ( $id === $scope['id'] ) {
					$why = $scope['why'];

					array_splice( self::$scopes, $i );

					// A refusal nobody took yet stays for the enclosing scope's caller.
					if ( null !== $why && $i > 0 ) {
						self::$scopes[ $i - 1 ]['why'] ??= $why;
					}

					return;
				}
			}
		};
	}

	/**
	 * Run $fn inside a scope.
	 *
	 * @template T
	 * @param SendOrigin    $origin Declared source.
	 * @param callable(): T $work   Work that may send.
	 * @return T
	 */
	public static function within( SendOrigin $origin, callable $work ): mixed {
		$close = self::open( $origin );

		try {
			return $work();
		} finally {
			$close();
		}
	}

	/**
	 * Refuse a send the open scopes do not admit now.
	 *
	 * @param string        $provider_id Provider about to be called ('' unknown).
	 * @param \WP_Post|null $row         The innermost post's row just read (its text is sent); null: read now.
	 * @return void
	 * @throws \RuntimeException When withheld (code TranslationService::WITHHELD); NotSentException::UNREAD when a read did not run.
	 */
	public static function ask( string $provider_id = '', ?\WP_Post $row = null ): void {
		$verdict        = self::verdict( $provider_id, $row );
		[ $code, $why ] = $verdict;

		if ( null === $why ) {
			return;
		}

		// A check whose read did not run is busy (retried), never withheld.
		if ( ! empty( $verdict[2] ) ) {
			throw new NotSentException( esc_html( $why ), NotSentException::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here; the code is an int.
		}

		$at = array_key_last( self::$scopes );

		if ( null !== $at ) {
			self::$scopes[ $at ]['why'] ??= $why;
		}

		if ( null === $at || ! self::$scopes[ $at ]['told'] ) {
			if ( null !== $at ) {
				self::$scopes[ $at ]['told'] = true;
			}

			/**
			 * A send was withheld; once per scope. No text.
			 *
			 * @hook  perflocale/mt/send_withheld
			 * @since 1.0.8.1
			 *
			 * @param array  $origin  {kind, post_id, trigger, blog_id}; empty without a scope.
			 * @param string $code    no_scope, blog, grant, unlisted, unread, status, protected, writers, filter or markup.
			 * @param string $message Why ('' for a silently skipped protected post).
			 */
			do_action( 'perflocale/mt/send_withheld', null === $at ? [] : self::$scopes[ $at ]['origin']->to_array( self::$scopes[ $at ]['blog'] ), $code, $why );
		}

		throw new \RuntimeException( esc_html( $why ), TranslationService::WITHHELD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here.
	}

	/**
	 * Why a send would be withheld now (null: admitted), without recording it.
	 *
	 * @param string        $provider_id Provider ('' unknown).
	 * @param \WP_Post|null $row         Innermost post's row just read; null: read now.
	 * @return string|null
	 */
	public static function why( string $provider_id = '', ?\WP_Post $row = null ): ?string {
		return self::verdict( $provider_id, $row )[1];
	}

	/**
	 * Verdict of every open scope, then the site's narrowing filter.
	 *
	 * @param string        $provider_id Provider.
	 * @param \WP_Post|null $row         Innermost post's row.
	 * @return array{0: string, 1: ?string, 2?: bool} 2: true when the check's read did not run (busy).
	 */
	private static function verdict( string $provider_id, ?\WP_Post $row ): array {
		if ( [] === self::$scopes ) {
			return [ 'no_scope', __( 'Machine translation refused: this request did not declare which content it sends.', 'perflocale' ) ];
		}

		$last = count( self::$scopes ) - 1;

		foreach ( self::$scopes as $i => $scope ) {
			$verdict = self::scope_verdict( $scope, $i === $last ? $row : null, $i === $last );

			if ( null !== $verdict[1] ) {
				return $verdict;
			}
		}

		$scope = self::$scopes[ $last ];

		try {
			/**
			 * Whether an admitted send goes ahead; only true sends. Runs after the built-in policy, so it can only withhold.
			 *
			 * @hook  perflocale/mt/send_allowed
			 * @since 1.0.8.1
			 *
			 * @param bool   $send        True.
			 * @param array  $origin      {kind, post_id, trigger, blog_id}; no text.
			 * @param string $provider_id Provider slug ('' when not known yet).
			 */
			$send = apply_filters( 'perflocale/mt/send_allowed', true, $scope['origin']->to_array( $scope['blog'] ), $provider_id );
		} catch ( \Throwable $e ) {
			$send = false;
		}

		return true === $send ? [ '', null ] : [ 'filter', __( 'Machine translation of this content was withheld by a filter on this site.', 'perflocale' ) ];
	}

	/**
	 * One scope's verdict.
	 *
	 * @param array{id: int, origin: SendOrigin, blog: int, raw: bool, why: ?string, told: bool, covered: bool} $scope     Scope.
	 * @param \WP_Post|null                                                                                     $row       Its post's row just read.
	 * @param bool                                                                                              $innermost No scope is open inside it.
	 * @return array{0: string, 1: ?string, 2?: bool} 2: true when the check's read did not run (busy).
	 */
	private static function scope_verdict( array $scope, ?\WP_Post $row, bool $innermost ): array {
		$origin = $scope['origin'];

		if ( get_current_blog_id() !== $scope['blog'] ) {
			return [ 'blog', __( 'Machine translation refused: the site changed during the request.', 'perflocale' ) ];
		}

		// A grant names one post's title, content and excerpt: a listener's text or a nested scope is never sent under it.
		if ( $origin->granted && ! ( $innermost && $scope['covered'] ) ) {
			return [ 'grant', __( 'Not sent: a scheduled publish machine-translates only the title, content and excerpt that were scheduled. Other text of this post is left for a person to translate.', 'perflocale' ) ];
		}

		if ( 'site' === $origin->kind ) {
			return in_array( $origin->trigger, self::SITE_KINDS, true ) ? [ '', null ] : [ 'unlisted', self::unlisted() ];
		}

		$policy = self::POLICY[ $origin->trigger ] ?? null;

		if ( null === $policy || ( 'post' === $origin->kind && $origin->post_id <= 0 ) ) {
			return [ 'unlisted', self::unlisted() ];
		}

		// Typed text decided raw at open() stays raw only while its actor may still save unfiltered markup.
		if ( 'typed' === $origin->kind && $scope['raw'] && ! current_user_can( 'unfiltered_html' ) ) {
			return [ 'writers', __( 'Machine translation refused: your permission to keep markup as written changed during the request.', 'perflocale' ) ];
		}

		if ( 0 === $origin->post_id ) {
			return [ '', null ];
		}

		$unread = false;
		$post   = null !== $row && $row->ID === $origin->post_id ? $row : self::post_row( $origin->post_id, $unread );

		if ( null === $post && $unread ) {
			return [ 'unread', __( 'The source text could not be read. Try again in a minute.', 'perflocale' ), true ];
		}

		if ( null === $post ) {
			/* translators: %d: post id. */
			return [ 'unread', sprintf( __( 'Post %d could not be checked before translating, so it was not translated. Try again later.', 'perflocale' ), $origin->post_id ) ];
		}

		if ( $policy[1] && 'publish' !== $post->post_status ) {
			/* translators: %d: post id. */
			return [ 'status', sprintf( __( 'Post %d is no longer published, so it was not translated.', 'perflocale' ), $origin->post_id ) ];
		}

		if ( ! self::may_send_post( $post, $origin->trigger ) ) {
			return [ 'protected', $policy[2] && ! $origin->quiet ? TranslationService::password_protected_skip_message() : '' ];
		}

		if ( 'post' === $origin->kind && $scope['raw'] ) {
			$unread = false;

			if ( ! SourceTrust::verdict( $origin->post_id, $post, $unread )->with_actor() ) {
				/* translators: %d: post id. */
				return [ 'writers', sprintf( __( 'Post %d was not translated: its author or last editor changed or could not be checked. Try again.', 'perflocale' ), $origin->post_id ), $unread ];
			}
		}

		return [ '', null ];
	}

	/**
	 * Refusal text of an unknown trigger or kind.
	 *
	 * @return string
	 */
	private static function unlisted(): string {
		return __( 'Machine translation refused: this path has no send policy.', 'perflocale' );
	}

	/**
	 * Whether a trigger sends this post's text: always without a password, else only when its default and the filter
	 * both say so. The only place the filter is applied.
	 *
	 * @param \WP_Post $post    The post whose text would be sent.
	 * @param string   $trigger A POLICY key.
	 * @return bool
	 */
	public static function may_send_post( \WP_Post $post, string $trigger ): bool {
		if ( '' === (string) $post->post_password ) {
			return true;
		}

		$default = self::POLICY[ $trigger ][0] ?? false;

		try {
			/**
			 * Whether a machine-translation path sends a password-protected post's text; it may only withhold (narrow-only
			 * since 1.0.8.1): only true sends, and only where the default is true. Triggers (default): auto_publish (false),
			 * auto_create (false), site_translate (false), bulk (true), cli_ids (true), cli_all incl. --async (false), rest
			 * (true), ability (true), editor (true), resync and resync_fill (true; @since 1.0.8), tool (false; the
			 * WooCommerce page tool, @since 1.0.8.1).
			 *
			 * @hook  perflocale/mt/send_password_protected
			 * @since 1.0.7
			 *
			 * @param bool     $send    Whether to send the post: the trigger's default.
			 * @param \WP_Post $post    The password-protected post.
			 * @param string   $trigger One of the triggers above.
			 */
			$send = apply_filters( 'perflocale/mt/send_password_protected', $default, $post, $trigger );
		} catch ( \Throwable $e ) {
			return false;
		}

		// Asked on every trigger, but it can only withhold.
		return $default && true === $send;
	}

	/**
	 * Texts as sent: cleaned to what an untrusted writer may store (TranslationService::least_text()) unless every open
	 * scope is raw. Keys are kept.
	 *
	 * @template K of array-key
	 * @template V
	 * @param array<K, V> $texts Texts (after pre_translate filters, before shortcode placeholders).
	 * @return array<K, V>
	 */
	public static function outbound( array $texts ): array {
		if ( ! self::raw() ) {
			foreach ( $texts as $key => $text ) {
				// least_text() keeps the type: a string stays a string, anything else passes.
				// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Inline type hint for static analysis.
				/** @var V $clean */
				$clean         = TranslationService::least_text( $text );
				$texts[ $key ] = $clean;
			}
		}

		return $texts;
	}

	/**
	 * One text as sent (outbound()).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function outbound_text( string $text ): string {
		return self::raw() ? $text : TranslationService::least_text( $text );
	}

	/**
	 * On a cleaned send, refuse what text_before_send changed when the change adds a tag cleaning would alter.
	 *
	 * @param mixed $before Text before the filter.
	 * @param mixed $after  Text the filter returned.
	 * @return void
	 * @throws \RuntimeException When refused (code TranslationService::WITHHELD).
	 */
	public static function check_before_send( mixed $before, mixed $after ): void {
		if ( $before === $after || ! is_string( $after ) || self::raw() ) {
			return;
		}

		$had = self::tags( Scalar::str( $before ) );

		foreach ( self::tags( $after ) as $tag ) {
			$at = array_search( $tag, $had, true );

			if ( false !== $at ) {
				unset( $had[ $at ] );
				continue;
			}

			if ( TranslationService::least_text( $tag ) !== $tag ) {
				throw new \RuntimeException( esc_html__( 'Machine translation refused: a perflocale/machine_translation/text_before_send filter added markup to text from an untrusted source.', 'perflocale' ), TranslationService::WITHHELD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here.
			}
		}
	}

	/**
	 * Tags in a text, in order.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	private static function tags( string $text ): array {
		return false === preg_match_all( '/<\/?[a-zA-Z][^>]*+>?/', $text, $m ) ? [ $text ] : $m[0];
	}

	/**
	 * Whether the open scopes send text uncleaned: all raw; none open is not.
	 *
	 * @return bool
	 */
	public static function raw(): bool {
		if ( [] === self::$scopes ) {
			return false;
		}

		foreach ( self::$scopes as $scope ) {
			if ( ! $scope['raw'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the innermost scope declares this post's stored content.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function declares_post( int $post_id ): bool {
		$scope = end( self::$scopes );

		return false !== $scope && 'post' === $scope['origin']->kind && $post_id > 0 && $post_id === $scope['origin']->post_id;
	}

	/**
	 * Trigger of the innermost post or typed scope ('' none): a nested scope inherits it and so cannot widen it.
	 *
	 * @return string
	 */
	public static function trigger(): string {
		$scope = end( self::$scopes );

		return false !== $scope && 'site' !== $scope['origin']->kind ? $scope['origin']->trigger : '';
	}

	/**
	 * Run translate_post()'s send of a post's checked text, the only send a granted scope admits (innermost only).
	 *
	 * @template T
	 * @param int           $post_id Post the innermost scope declares.
	 * @param callable(): T $send    The send.
	 * @return T
	 */
	public static function covered( int $post_id, callable $send ): mixed {
		$at = array_key_last( self::$scopes );

		if ( null === $at || ! self::declares_post( $post_id ) ) {
			return $send();
		}

		$id                             = self::$scopes[ $at ]['id'];
		$was                            = self::$scopes[ $at ]['covered'];
		self::$scopes[ $at ]['covered'] = true;

		try {
			return $send();
		} finally {
			foreach ( self::$scopes as $i => $scope ) {
				if ( $id === $scope['id'] ) {
					self::$scopes[ $i ]['covered'] = $was;
				}
			}
		}
	}

	/**
	 * Why the innermost scope withheld a send since the last call (null: it did not); clears it.
	 *
	 * @return string|null
	 */
	public static function take_withheld(): ?string {
		$at = array_key_last( self::$scopes );

		if ( null === $at ) {
			return null;
		}

		$why                        = self::$scopes[ $at ]['why'];
		self::$scopes[ $at ]['why'] = null;

		return $why;
	}

	/**
	 * Raw at open: a post's writers trusted (from its row), a typed text's actor has unfiltered_html, site text.
	 *
	 * @param SendOrigin $origin Origin.
	 * @return bool
	 */
	private static function raw_at_open( SendOrigin $origin ): bool {
		if ( 'site' === $origin->kind ) {
			return true;
		}

		if ( 'typed' === $origin->kind ) {
			return current_user_can( 'unfiltered_html' );
		}

		$row = $origin->post_id > 0 ? self::post_row( $origin->post_id ) : null;

		return null !== $row && SourceTrust::verdict( $origin->post_id, $row )->with_actor();
	}

	/**
	 * A post read from its row, past every cache; null when it is gone or the read failed.
	 *
	 * @param int  $post_id Post.
	 * @param bool $unread  Set to true when the read did not run (false: it ran).
	 * @return \WP_Post|null
	 */
	public static function post_row( int $post_id, bool &$unread = false ): ?\WP_Post {
		global $wpdb;

		$unread = false;

		if ( ! $wpdb instanceof \wpdb || $post_id <= 0 ) {
			return null;
		}

		$rows   = SourceTrust::stored_rows( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		$unread = null === $rows;
		$row    = $rows[0] ?? null;

		if ( null === $row ) {
			return null;
		}

		$row['ID'] = Scalar::int( $row['ID'] ?? 0 );

		return new \WP_Post( (object) $row );
	}
}
