<?php
/**
 * Admin notices kept per user and site until the next screen shows them.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queue a notice before a redirect, add args() to the redirect, render() on the screen it lands on.
 *
 * The text stays server-side, one read-once transient per user and save (checked against the blog): a crafted link
 * shows nothing, and two saves never share a record (no lost notice between a read and its delete, or two writers).
 */
final class UserNotice {

	/**
	 * Query argument the redirect carries: this save's record id, 32 hex characters.
	 */
	public const FLAG = 'perflocale_user_notice';

	/**
	 * Transient prefix, `perflocale_user_notice_{user}_{md5}` in DataRegistry.
	 */
	private const PREFIX = 'perflocale_user_notice_';

	/**
	 * This request's record id ('' until first used).
	 *
	 * @var string
	 */
	private static string $token = '';

	/**
	 * How long a record waits for its screen.
	 */
	private const TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Most notices one record keeps.
	 */
	private const MAX = 5;

	/**
	 * Notice types; anything else is shown as info.
	 */
	private const TYPES = [ 'success', 'info', 'warning', 'error' ];

	/**
	 * Keep a notice for the current user on this site; the same notice twice is kept once.
	 *
	 * @param string            $type 'success', 'info', 'warning' or 'error'.
	 * @param string            $text Translated plain text; printf placeholders when $args is given.
	 * @param array<int, mixed> $args Placeholder values (scalars), shown as plain text.
	 * @return bool False without a user or text, or when the write fails.
	 */
	public static function queue( string $type, string $text, array $args = [] ): bool {
		$user = get_current_user_id();

		if ( $user <= 0 || '' === trim( $text ) ) {
			return false;
		}

		$item = [
			'type' => in_array( $type, self::TYPES, true ) ? $type : 'info',
			'text' => $text,
			'args' => array_map( static fn( $a ): string => is_scalar( $a ) ? (string) $a : '', array_values( $args ) ),
		];

		$token = self::token();

		if ( '' === $token ) {
			return false;
		}

		$items = self::items( get_transient( self::PREFIX . $user . '_' . $token ) ) ?? [];

		if ( ! in_array( $item, $items, true ) ) {
			$items[] = $item;
		}

		return set_transient(
			self::PREFIX . $user . '_' . $token,
			[
				'blog'  => get_current_blog_id(),
				'items' => array_slice( $items, -self::MAX ),
			],
			self::TTL
		);
	}

	/**
	 * This request's record id, made on first use; '' when no random bytes are available.
	 *
	 * @return string
	 */
	public static function token(): string {
		if ( '' === self::$token ) {
			try {
				self::$token = bin2hex( random_bytes( 16 ) );
			} catch ( \Exception $e ) {
				self::$token = '';
			}
		}

		return self::$token;
	}

	/**
	 * The redirect argument for what this request kept; [] when it kept nothing.
	 *
	 * @return array<string, string>
	 */
	public static function args(): array {
		return '' !== self::$token ? [ self::FLAG => self::$token ] : [];
	}

	/**
	 * The record id the landing request's link names, when it has the id shape; '' otherwise.
	 *
	 * @return string
	 */
	public static function landed(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A record id of the user's own records, kept only when all hex (below).
		$id = isset( $_GET[ self::FLAG ] ) && is_string( $_GET[ self::FLAG ] ) ? $_GET[ self::FLAG ] : '';

		return 1 === preg_match( '/^[0-9a-f]{32}$/D', $id ) ? $id : '';
	}

	/**
	 * Print the current user's notices of the record the link names, for this site, and delete them.
	 *
	 * @return void
	 */
	public static function render(): void {
		$token = self::landed();

		if ( '' === $token ) {
			return;
		}

		$user  = get_current_user_id();
		$items = $user > 0 ? self::items( get_transient( self::PREFIX . $user . '_' . $token ) ) : null;

		if ( null === $items ) {
			return;
		}

		delete_transient( self::PREFIX . $user . '_' . $token );

		foreach ( $items as $item ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $item['type'] ), esc_html( self::text( $item ) ) );
		}
	}

	/**
	 * The record's notices when it belongs to this site, else null.
	 *
	 * @param mixed $record Stored record.
	 * @return list<array{type:string,text:string,args:list<string>}>|null
	 */
	private static function items( $record ): ?array {
		if ( ! is_array( $record ) || get_current_blog_id() !== ( $record['blog'] ?? null ) || ! is_array( $record['items'] ?? null ) ) {
			return null;
		}

		$out = [];

		foreach ( $record['items'] as $item ) {
			if ( is_array( $item ) && in_array( $item['type'] ?? null, self::TYPES, true ) && is_string( $item['text'] ?? null ) && is_array( $item['args'] ?? null ) ) {
				$out[] = [
					'type' => $item['type'],
					'text' => $item['text'],
					'args' => array_values( array_map( 'strval', array_filter( $item['args'], 'is_scalar' ) ) ),
				];
			}
		}

		return $out;
	}

	/**
	 * The text with its placeholders filled; the bare text when a translation's placeholders do not match.
	 *
	 * @param array{type:string,text:string,args:list<string>} $item Notice.
	 * @return string
	 */
	private static function text( array $item ): string {
		if ( [] === $item['args'] ) {
			return $item['text'];
		}

		try {
			return vsprintf( $item['text'], $item['args'] );
		} catch ( \ValueError | \ArgumentCountError $e ) {
			return $item['text'];
		}
	}
}
