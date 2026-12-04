<?php
/**
 * Template reference records, format 2: decode, validate and build their stored arrays.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FALLBACK_META and REWRITTEN_META as data. Entries name blocks by their delimiter bytes (ref masked), never by position.
 * A value this version cannot read decodes to null (undecidable): kept, never granted, never deleted.
 *
 * Decoders take the stored value: null = no row, an array = the row, anything else = a row that is not a record.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-import-type Box from RefLegacy as LegacyBox
 * @phpstan-import-type Rewritten from RefLegacy as LegacyRewritten
 * @phpstan-type Entry array{fp: string, src: int, to: int}
 * @phpstan-type Pending array{pre: string, prior: array<mixed>|null}
 * @phpstan-type Box array{post: string|null, entries: list<Entry>, pending: Pending|null, legacy: LegacyBox|null, g: string|null}
 * @phpstan-type Fallback array{source: int, containers: array<int, Box>}
 * @phpstan-type Rewritten array{post: string|null, entries: list<Entry>, pending: Pending|null, legacy: LegacyRewritten|null}
 */
final class RefRecord {

	/** Format written. */
	public const VERSION = 2;

	/**
	 * A FALLBACK_META value; null when undecidable. A v1 record reads with its containers as legacy boxes.
	 *
	 * @since 1.0.8.1
	 * @param mixed $stored Stored value.
	 * @return Fallback|null
	 */
	public static function fallback( mixed $stored ): ?array {
		if ( null === $stored ) {
			return [
				'source'     => 0,
				'containers' => [],
			];
		}

		if ( ! is_array( $stored ) ) {
			return null;
		}

		if ( ! array_key_exists( 'v', $stored ) ) {
			$v1  = RefLegacy::fallback_v1( $stored );
			$out = [
				'source'     => $v1['source'],
				'containers' => [],
			];

			foreach ( $v1['containers'] as $container => $legacy ) {
				$out['containers'][ $container ] = self::legacy_box( $legacy );
			}

			return $out;
		}

		if ( self::VERSION !== $stored['v'] || ! self::keys( $stored, [ 'v', 'source', 'containers' ], [] ) || ! self::id( $stored['source'] ) || ! is_array( $stored['containers'] ) ) {
			return null;
		}

		$out = [
			'source'     => $stored['source'],
			'containers' => [],
		];

		foreach ( $stored['containers'] as $container => $value ) {
			$box = self::id( $container ) ? self::box( $value, true ) : null;

			if ( null === $box ) {
				return null;
			}

			$out['containers'][ (int) $container ] = $box;
		}

		return $out;
	}

	/**
	 * A REWRITTEN_META value; null when undecidable. A v1 record reads into 'legacy'.
	 *
	 * @since 1.0.8.1
	 * @param mixed $stored Stored value.
	 * @return Rewritten|null
	 */
	public static function rewritten( mixed $stored ): ?array {
		return self::rewritten_at( $stored, true );
	}

	/**
	 * A record as it applies to content with this md5: while it equals pending.pre the write never landed, so the
	 * record before it applies.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $record Decoded record.
	 * @param string               $md5    md5 of the content now.
	 * @return Rewritten|null
	 * @phpstan-param Rewritten $record
	 */
	public static function rewritten_now( array $record, string $md5 ): ?array {
		if ( null === $record['pending'] ) {
			return $record;
		}

		if ( $record['pending']['pre'] !== $md5 ) {
			$record['pending'] = null;

			return $record;
		}

		return self::rewritten_at( $record['pending']['prior'], false );
	}

	/**
	 * A container's box as it applies to content with this md5; null: nothing recorded. Only content at post proves the
	 * staged write landed: at pre or at any other bytes the prior applies, so an unknown landing never grants.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed>|null $box Decoded box.
	 * @param string                    $md5 md5 of the content now.
	 * @return Box|null
	 * @phpstan-param Box|null $box
	 */
	public static function box_now( ?array $box, string $md5 ): ?array {
		if ( null === $box || null === $box['pending'] ) {
			return $box;
		}

		if ( $box['post'] === $md5 ) {
			$box['pending'] = null;

			return $box;
		}

		return null === $box['pending']['prior'] ? null : self::box( $box['pending']['prior'], false );
	}

	/**
	 * The stored form of a REWRITTEN_META written ahead of its content: the new entries, and the record they replace.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $prior   The record as it applied before the write (no pending).
	 * @param string               $pre     md5 of the content before.
	 * @param string               $post    md5 of the content written.
	 * @param array<int, mixed>    $entries Entries after the write.
	 * @return array<string, mixed>
	 * @phpstan-param Rewritten $prior
	 * @phpstan-param list<Entry> $entries
	 */
	public static function stage_rewritten( array $prior, string $pre, string $post, array $entries ): array {
		if ( null !== $prior['legacy'] ) {
			$was = $prior['legacy'];
		} elseif ( null === $prior['post'] ) {
			$was = null;
		} else {
			$was = [
				'v'       => self::VERSION,
				'post'    => $prior['post'],
				'entries' => $prior['entries'],
			];
		}

		return [
			'v'       => self::VERSION,
			'post'    => $post,
			'entries' => $entries,
			'pending' => [
				'pre'   => $pre,
				'prior' => $was,
			],
		];
	}

	/**
	 * The stored form of a container box written ahead of its content.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed>|null $prior   The box as it applied before the write (no pending); null: none.
	 * @param string                    $pre     md5 of the content before.
	 * @param string                    $post    md5 of the content written.
	 * @param array<int, mixed>         $entries Entries after the write.
	 * @return array<string, mixed>
	 * @phpstan-param Box|null $prior
	 * @phpstan-param list<Entry> $entries
	 */
	public static function stage_box( ?array $prior, string $pre, string $post, array $entries ): array {
		return [
			'post'    => $post,
			'entries' => $entries,
			'g'       => self::generation(),
			'pending' => [
				'pre'   => $pre,
				'prior' => null === $prior ? null : self::box_stored( $prior ),
			],
		];
	}

	/**
	 * A staged REWRITTEN_META once its content landed: pending dropped.
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $stored Staged value.
	 * @return array<mixed>
	 */
	public static function confirm_rewritten( array $stored ): array {
		unset( $stored['pending'] );

		return $stored;
	}

	/**
	 * A FALLBACK_META with one container's box set: merged while the record names this source, else a new record.
	 * Null when the stored value or the box is undecidable.
	 *
	 * @since 1.0.8.1
	 * @param mixed        $stored    Stored value.
	 * @param int          $source    Source the record names.
	 * @param int          $container Container id.
	 * @param array<mixed> $box       Stored box (stage_box()).
	 * @return array<string, mixed>|null
	 */
	public static function fallback_with( mixed $stored, int $source, int $container, array $box ): ?array {
		$record = self::fallback( $stored );

		if ( null === $record || ! self::id( $source ) || ! self::id( $container ) || null === self::box( $box, true ) ) {
			return null;
		}

		$containers = [];

		foreach ( $record['source'] === $source ? $record['containers'] : [] as $id => $kept ) {
			$containers[ $id ] = self::box_stored( $kept );
		}

		$containers[ $container ] = $box;
		ksort( $containers );

		return [
			'v'          => self::VERSION,
			'source'     => $source,
			'containers' => $containers,
		];
	}

	/**
	 * A FALLBACK_META without one container: the new value, null when no container is left (delete the row), false
	 * when the stored value is undecidable or names no source (keep it).
	 *
	 * @since 1.0.8.1
	 * @param mixed $stored    Stored value.
	 * @param int   $container Container id.
	 * @return array<string, mixed>|false|null
	 */
	public static function fallback_without( mixed $stored, int $container ): array|false|null {
		$record = self::fallback( $stored );

		if ( null === $record ) {
			return false;
		}

		unset( $record['containers'][ $container ] );

		if ( [] === $record['containers'] ) {
			return null;
		}

		if ( ! self::id( $record['source'] ) ) {
			return false;
		}

		$containers = [];

		foreach ( $record['containers'] as $id => $kept ) {
			$containers[ $id ] = self::box_stored( $kept );
		}

		return [
			'v'          => self::VERSION,
			'source'     => $record['source'],
			'containers' => $containers,
		];
	}

	/**
	 * A staged FALLBACK_META once the container's content landed: its pending dropped.
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $stored    Staged value (fallback_with()).
	 * @param int          $container Container id.
	 * @return array<mixed>
	 */
	public static function confirm_fallback( array $stored, int $container ): array {
		if ( is_array( $stored['containers'] ?? null ) && is_array( $stored['containers'][ $container ] ?? null ) ) {
			unset( $stored['containers'][ $container ]['pending'] );
		}

		return $stored;
	}

	/**
	 * The stored form of a decoded box (pending kept).
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $box Box.
	 * @return array<string, mixed>
	 * @phpstan-param Box $box
	 */
	public static function box_stored( array $box ): array {
		if ( null !== $box['legacy'] ) {
			$legacy = [ 'at' => $box['legacy']['at'] ];

			if ( null !== $box['legacy']['blocks'] ) {
				$legacy['blocks'] = $box['legacy']['blocks'];
			}

			return [ 'legacy' => $legacy ];
		}

		$out = [
			'post'    => $box['post'],
			'entries' => $box['entries'],
		];

		if ( null !== $box['g'] ) {
			$out['g'] = $box['g'];
		}

		if ( null !== $box['pending'] ) {
			$out['pending'] = $box['pending'];
		}

		return $out;
	}

	/**
	 * A REWRITTEN_META value, with or without pending.
	 *
	 * @param mixed $stored          Stored value.
	 * @param bool  $pending_allowed Whether it may hold pending (a prior never does).
	 * @return Rewritten|null
	 */
	private static function rewritten_at( mixed $stored, bool $pending_allowed ): ?array {
		$out = [
			'post'    => null,
			'entries' => [],
			'pending' => null,
			'legacy'  => null,
		];

		if ( null === $stored ) {
			return $out;
		}

		if ( ! is_array( $stored ) ) {
			return null;
		}

		if ( ! array_key_exists( 'v', $stored ) ) {
			$out['legacy'] = RefLegacy::rewritten_v1( $stored );

			return $out;
		}

		if ( self::VERSION !== $stored['v'] || ! self::keys( $stored, [ 'v', 'post', 'entries' ], $pending_allowed ? [ 'pending' ] : [] ) || ! self::hex( $stored['post'] ) ) {
			return null;
		}

		$entries = self::entries( $stored['entries'] );

		if ( null === $entries ) {
			return null;
		}

		$pending = null;

		if ( array_key_exists( 'pending', $stored ) ) {
			$pending = self::pending( $stored['pending'] );

			if ( null === $pending || null === self::rewritten_at( $pending['prior'], false ) ) {
				return null;
			}
		}

		$out['post']    = $stored['post'];
		$out['entries'] = $entries;
		$out['pending'] = $pending;

		return $out;
	}

	/**
	 * A stored container box; null when undecidable.
	 *
	 * @param mixed $value           Stored box.
	 * @param bool  $pending_allowed Whether it may hold pending.
	 * @return Box|null
	 */
	private static function box( mixed $value, bool $pending_allowed ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		if ( array_key_exists( 'legacy', $value ) ) {
			$legacy = $value['legacy'];

			if ( 1 !== count( $value ) || ! is_array( $legacy ) || ! self::keys( $legacy, [ 'at' ], [ 'blocks' ] ) || ! is_array( $legacy['at'] ) || ! self::is_list( $legacy['at'] ) ) {
				return null;
			}

			$at = [];

			foreach ( $legacy['at'] as $occurrence ) {
				if ( ! is_int( $occurrence ) || $occurrence < 0 ) {
					return null;
				}

				$at[] = $occurrence;
			}

			$identity = array_key_exists( 'blocks', $legacy ) ? RefLegacy::identity( $legacy['blocks'], true ) : null;

			if ( array_key_exists( 'blocks', $legacy ) && null === $identity ) {
				return null;
			}

			return self::legacy_box(
				[
					'at'     => $at,
					'blocks' => $identity,
				]
			);
		}

		if ( ! self::keys( $value, [ 'post', 'entries' ], $pending_allowed ? [ 'pending', 'g' ] : [ 'g' ] ) || ! self::hex( $value['post'] ) || ( array_key_exists( 'g', $value ) && ! self::hex( $value['g'] ) ) ) {
			return null;
		}

		$entries = self::entries( $value['entries'] );

		if ( null === $entries ) {
			return null;
		}

		$pending = null;

		if ( array_key_exists( 'pending', $value ) ) {
			$pending = self::pending( $value['pending'] );

			if ( null === $pending || ( null !== $pending['prior'] && null === self::box( $pending['prior'], false ) ) ) {
				return null;
			}
		}

		return [
			'post'    => $value['post'],
			'entries' => $entries,
			'pending' => $pending,
			'legacy'  => null,
			'g'       => is_string( $value['g'] ?? null ) ? $value['g'] : null,
		];
	}

	/**
	 * A box holding a v1 container.
	 *
	 * @param array<string, mixed> $legacy V1 container.
	 * @return Box
	 * @phpstan-param LegacyBox $legacy
	 */
	private static function legacy_box( array $legacy ): array {
		return [
			'post'    => null,
			'entries' => [],
			'pending' => null,
			'legacy'  => $legacy,
			'g'       => null,
		];
	}

	/**
	 * A new box generation: a restore's cleanup drops only the box it read, never a later back's.
	 *
	 * @return string 32 hex.
	 */
	private static function generation(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return md5( uniqid( '', true ) . wp_rand() );
		}
	}

	/**
	 * A stored pending: {pre, prior}; null when not one.
	 *
	 * @param mixed $value Stored pending.
	 * @return Pending|null
	 */
	private static function pending( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! self::keys( $value, [ 'pre', 'prior' ], [] ) || ! self::hex( $value['pre'] ) || ( null !== $value['prior'] && ! is_array( $value['prior'] ) ) ) {
			return null;
		}

		return [
			'pre'   => $value['pre'],
			'prior' => $value['prior'],
		];
	}

	/**
	 * A stored entry list; null when any entry is not {fp, src, to}.
	 *
	 * @param mixed $value Stored list.
	 * @return list<Entry>|null
	 */
	private static function entries( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) {
			return null;
		}

		$out = [];

		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) || ! self::keys( $entry, [ 'fp', 'src', 'to' ], [] ) || ! self::hex( $entry['fp'] ) || ! self::id( $entry['src'] ) || ! self::id( $entry['to'] ) ) {
				return null;
			}

			$out[] = [
				'fp'  => $entry['fp'],
				'src' => $entry['src'],
				'to'  => $entry['to'],
			];
		}

		return $out;
	}

	/**
	 * Whether an array holds every required key and no key outside required and optional.
	 *
	 * @param array<mixed>      $value    Array.
	 * @param array<int, mixed> $required Keys it must hold.
	 * @param array<int, mixed> $optional Keys it may hold.
	 * @return bool
	 * @phpstan-param list<string> $required
	 * @phpstan-param list<string> $optional
	 */
	private static function keys( array $value, array $required, array $optional ): bool {
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}

		return [] === array_diff( array_keys( $value ), $required, $optional );
	}

	/**
	 * Whether a value is an md5 in hex.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 * @phpstan-assert-if-true string $value
	 */
	private static function hex( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $value );
	}

	/**
	 * Whether a value is a post id.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 * @phpstan-assert-if-true positive-int $value
	 */
	private static function id( mixed $value ): bool {
		return is_int( $value ) && $value > 0;
	}

	/**
	 * Whether keys are 0..n-1 in order, as array_is_list() (Plugin Check maps that to WordPress 6.5); copies nothing.
	 *
	 * @param array<mixed> $map An array.
	 * @return bool
	 * @phpstan-assert-if-true list<mixed> $map
	 */
	private static function is_list( array $map ): bool {
		$i = 0;

		foreach ( $map as $key => $_ ) {
			if ( $key !== $i++ ) {
				return false;
			}
		}

		return true;
	}
}
