<?php
/**
 * The stored webhook list's row check.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Webhook;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded by a literal require where rows are queued, delivered or validated (REST, import); outside the classmap.
 *
 * @internal
 */
final class StoredRows {

	/**
	 * The event names a webhook may subscribe to.
	 */
	public const EVENTS = [ 'translation.created', 'translation.updated', 'content.changed' ];

	/**
	 * Whether $key is a webhook id: the REST route's alphabet.
	 *
	 * @param string $key List key as a string.
	 * @return bool
	 */
	public static function is_id( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9-]{1,64}\z/', $key );
	}

	/**
	 * The well-formed rows of a stored list in canonical form; a malformed row is skipped.
	 *
	 * Id = key as a string in the REST route's alphabet. No secret or an unsupported event is malformed: never sent unsigned.
	 *
	 * @param array<mixed> $stored Stored list.
	 * @return array<string, array{id: string, url: string, events: array<int, string>, secret: string, created_at: string}>
	 */
	public static function valid( array $stored ): array {
		$rows = [];

		foreach ( $stored as $key => $row ) {
			$key = (string) $key;

			if ( ! is_array( $row ) || ! self::is_id( $key ) || ( $row['id'] ?? null ) !== $key ) {
				continue;
			}

			$url    = $row['url'] ?? null;
			$events = $row['events'] ?? null;
			$secret = $row['secret'] ?? null;
			$at     = $row['created_at'] ?? '';

			if ( ! is_string( $url ) || '' === $url || ! is_array( $events ) || [] === $events || ! is_string( $secret ) || '' === $secret || ! is_string( $at ) ) {
				continue;
			}

			$names = [];

			foreach ( $events as $name ) {
				if ( ! in_array( $name, self::EVENTS, true ) ) {
					continue 2;
				}

				$names[] = $name;
			}

			$rows[ $key ] = [
				'id'         => $key,
				'url'        => $url,
				'events'     => $names,
				'secret'     => $secret,
				'created_at' => $at,
			];
		}

		return $rows;
	}
}
