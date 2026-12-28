<?php
/**
 * Three-way merge of custom fields.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Util\TextTokens;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides every custom field of a pair from three value maps (vB base, vN source now, vT translation), the first rule
 * that applies winning: left alone, kept, filled, re-translated, unknown base, or changed outside ReSync. A key
 * holding the source's own text (two tokens or more) where the source added or changed it is a seeded text, proposed
 * as new. Pure.
 *
 * @phpstan-type Context array{owned?: array<string, string>, unknown?: list<string>, recorded?: list<string>, seed_cleared?: array<string, mixed>, threshold?: int, thresholds?: array<string, int>, texts?: array<string, string>, verbatim?: list<string>, base_known?: bool, absent?: list<string>, own?: array<string, mixed>|null}
 * @phpstan-type Result array{values: array<string, string>, status: array<string, string>, edited: list<string>, open: list<string>, flags: list<string>, counts: array<string, int>}
 */
final class FieldMerge {

	/** The key was seed-cleared on the translation; never touched. */
	public const STATUS_SEED_CLEARED = 'seed_cleared';
	/** The translation already holds the source's value. */
	public const STATUS_IN_SYNC = 'in_sync';
	/** The base value is unknown; the translation's value is kept. */
	public const STATUS_UNKNOWN_BASE = 'unknown_base';
	/** The source did not change the key; the translation's value is kept. */
	public const STATUS_KEPT = 'kept';
	/** A key new on the source. */
	public const STATUS_NEW = 'new';
	/** The source changed the key. */
	public const STATUS_CHANGED = 'changed';
	/** The source's change is a near match of the base; the translation's value is kept. */
	public const STATUS_FUZZY = 'fuzzy';

	/** The flag of a rejected machine output. */
	public const FLAG_MT_QUALITY = 'mt_quality';

	/** The fewest tokens of a seeded text (the same-as-source rule of blocks). */
	private const MIN_SEEDED_TOKENS = 2;

	/** The lowest threshold that keeps near matches (perflocale/resync/match_threshold's floor); outside 50..100 is exact only. */
	private const MIN_THRESHOLD = 50;

	/**
	 * Merge the fields of a pair.
	 *
	 * @param array<string, mixed> $base        Base values per key (vB).
	 * @param array<string, mixed> $source      The source's values now (vN).
	 * @param array<string, mixed> $translation The translation's values (vT).
	 * @param array<string, mixed> $context     `owned` (key => sha256 of the value automation wrote), `unknown` (keys whose base is unknown), `recorded` (those of `unknown` whose own text a recording took as up to date with the base), `seed_cleared` (keyed by key), `threshold` (`resync_match_threshold`, default 100), `thresholds` (per key, else `threshold`), `texts` (machine outputs per key), `verbatim` (machine mode: keys whose source value has nothing to translate; they take it, counted `same_as_source`), `base_known` (false for a revision bootstrap: every base value is unknown), `absent` (keys a checked read found no source row for, the translation holding a text or proven to have no row either; a null value alone may be several rows or a failed read), `own` (the pair's own recorded values where another base merges: only `open` compares with them).
	 * @return array{values: array<string, string>, status: array<string, string>, edited: list<string>, open: list<string>, flags: list<string>, counts: array<string, int>}
	 * @phpstan-param Context $context
	 * @phpstan-return Result
	 */
	public static function merge( array $base, array $source, array $translation, array $context = [] ): array {
		$owned      = $context['owned'] ?? [];
		$unknown    = array_fill_keys( $context['unknown'] ?? [], true );
		$recorded   = array_fill_keys( $context['recorded'] ?? [], true );
		$seed       = $context['seed_cleared'] ?? [];
		$threshold  = $context['threshold'] ?? 100;
		$thresholds = $context['thresholds'] ?? [];
		$texts      = $context['texts'] ?? [];
		$verbatim   = array_fill_keys( $context['verbatim'] ?? [], true );
		$base_known = $context['base_known'] ?? true;
		$absent     = array_fill_keys( $context['absent'] ?? [], true );

		$values = [];
		$status = [];
		$edited = [];
		$flags  = [];
		$counts = [
			'new'                => 0,
			'changed'            => 0,
			'fuzzy'              => 0,
			'left_source'        => 0,
			'machine_translated' => 0,
			'unknown_base'       => 0,
			'same_as_source'     => 0,
		];

		$keys = array_keys( $source + $translation );

		foreach ( $keys as $key ) {
			$key = (string) $key;
			$vb  = self::value( $base, $key );
			$vn  = self::value( $source, $key );
			$vt  = self::value( $translation, $key );

			if ( isset( $seed[ $key ] ) ) {
				$status[ $key ] = self::STATUS_SEED_CLEARED;
				continue;
			}

			// The source provably has no row: nothing to decide, so never an unknown base (it would keep the write incomplete).
			if ( isset( $absent[ $key ] ) && ! isset( $source[ $key ] ) && ( ! isset( $translation[ $key ] ) || ( $base_known && null !== $vt ) ) ) {
				$status[ $key ] = null === $vt ? self::STATUS_IN_SYNC : self::STATUS_KEPT;
				continue;
			}

			if ( $vt !== null && $vt === $vn ) {
				// A seeded text: the source's own text on the translation, where the source added the key or changed it, is
				// proposed as new.
				if ( $base_known && ! isset( $unknown[ $key ] ) && $vb !== $vn && ! self::opaque( $base, $key ) && count( TextTokens::tokens( $vn ) ) >= self::MIN_SEEDED_TOKENS ) {
					// As below: a value ReSync's record does not match was changed outside ReSync (by a person or by a
					// machine translation): held for review.
					if ( isset( $owned[ $key ] ) && $owned[ $key ] !== hash( 'sha256', $vt ) ) {
						$edited[] = $key;
					}

					$status[ $key ] = self::STATUS_NEW;
					++$counts['new'];
					self::seeded_output( $key, $texts, $verbatim, $values, $counts, $flags );
					continue;
				}

				$status[ $key ] = self::STATUS_IN_SYNC;
				continue;
			}

			// A text recorded as up to date with the base follows the rules below. An emptied one, or no source value, proves nothing.
			$own = isset( $recorded[ $key ] ) && null !== $vn && null !== $vt && '' !== $vt;

			if ( ! $base_known || ( isset( $unknown[ $key ] ) && ! $own ) || self::opaque( $base, $key ) || self::opaque( $source, $key ) || self::opaque( $translation, $key ) ) {
				$status[ $key ] = self::STATUS_UNKNOWN_BASE;
				++$counts['unknown_base'];
				continue;
			}

			if ( $vb !== null && $vn === $vb ) {
				$status[ $key ] = self::STATUS_KEPT;
				continue;
			}

			if ( $vb === null && $vt !== null ) {
				$status[ $key ] = self::STATUS_UNKNOWN_BASE;
				++$counts['unknown_base'];
				continue;
			}

			// Emptied like removed: a filled field is never emptied.
			if ( $vn === null || ( '' === $vn && null !== $vt ) ) {
				$status[ $key ] = self::STATUS_KEPT;
				continue;
			}

			if ( $vb === null ) {
				$status[ $key ] = self::STATUS_NEW;
				++$counts['new'];
				$values[ $key ] = self::output( $key, $vn, $texts, $verbatim, $counts, $flags );
				continue;
			}

			if ( $vt === null || $vt === '' || $vt === $vb ) {
				// A copy of the base ReSync's record does not match, or put over a recorded text, was changed outside ReSync: held for review.
				if ( $vt !== null && $vt !== '' && ( $own || ( isset( $owned[ $key ] ) && $owned[ $key ] !== hash( 'sha256', $vt ) ) ) ) {
					$edited[] = $key;
				}

				$status[ $key ] = self::STATUS_CHANGED;
				++$counts['changed'];
				$values[ $key ] = self::output( $key, $vn, $texts, $verbatim, $counts, $flags );
				continue;
			}

			if ( ! isset( $owned[ $key ] ) || $owned[ $key ] !== hash( 'sha256', $vt ) ) {
				$edited[] = $key;
			}

			$t = $thresholds[ $key ] ?? $threshold;

			if ( $t < 100 && $t >= self::MIN_THRESHOLD && TextTokens::similarity( $vn, $vb ) >= $t ) {
				$status[ $key ] = self::STATUS_FUZZY;
				++$counts['fuzzy'];
				continue;
			}

			$status[ $key ] = self::STATUS_CHANGED;
			++$counts['changed'];
			$values[ $key ] = self::output( $key, $vn, $texts, $verbatim, $counts, $flags );
		}

		return [
			'values' => $values,
			'status' => $status,
			'edited' => $edited,
			'open'   => self::open( $context['own'] ?? $base, $source, $translation, $status, $verbatim, $absent, $base_known || isset( $context['own'] ) ),
			'flags'  => $flags,
			'counts' => $counts,
		];
	}

	/**
	 * The keys the source changed since the base, or whose base value is not known, that the translation has not caught up
	 * with. A key the source removed or emptied is none (the merge never empties a field); one it holds unreadably is.
	 *
	 * @param array<string, mixed>  $base        Base values.
	 * @param array<string, mixed>  $source      Source values.
	 * @param array<string, mixed>  $translation Translation values.
	 * @param array<string, string> $status      The decision per key.
	 * @param array<string, true>   $verbatim    Keys with nothing to translate: a copy of the source is up to date.
	 * @param array<string, true>   $absent      Keys the source provably has no row for.
	 * @param bool                  $base_known  Whether the base's fields are known.
	 * @return list<string>
	 */
	private static function open( array $base, array $source, array $translation, array $status, array $verbatim, array $absent, bool $base_known ): array {
		$out = [];

		foreach ( $status as $key => $decision ) {
			$key = (string) $key;
			$now = $source[ $key ] ?? null;

			if ( self::STATUS_SEED_CLEARED === $decision || '' === $now || ( null === $now && isset( $absent[ $key ] ) ) || ( $base_known && ( $base[ $key ] ?? null ) === $now ) ) {
				continue;
			}

			// The source's own text is no translation, unless it has nothing to translate.
			if ( null === $now || ( $translation[ $key ] ?? null ) !== $now || ( ! isset( $verbatim[ $key ] ) && count( TextTokens::tokens( self::value( $source, $key ) ?? '' ) ) >= self::MIN_SEEDED_TOKENS ) ) {
				$out[] = $key;
			}
		}

		return $out;
	}

	/**
	 * A key's value as a string, null when absent or not a string.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param string               $key    Key.
	 * @return string|null
	 */
	private static function value( array $values, string $key ): ?string {
		if ( ! array_key_exists( $key, $values ) ) {
			return null;
		}

		$value = $values[ $key ];

		return is_string( $value ) ? $value : ( is_scalar( $value ) ? (string) $value : null );
	}

	/**
	 * Whether a key holds a value the merge cannot read (an array or object: serialized or structured meta); such a key
	 * is an unknown base, never written.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param string               $key    Key.
	 * @return bool
	 */
	private static function opaque( array $values, string $key ): bool {
		return isset( $values[ $key ] ) && ! is_scalar( $values[ $key ] );
	}

	/**
	 * The value a seeded key gets: an accepted machine output; else nothing is written (it holds the source's text) and
	 * it counts `same_as_source` when it has nothing to translate, else `left_source`.
	 *
	 * @param string                $key      Key.
	 * @param array<string, string> $texts    Machine outputs per key.
	 * @param array<string, true>   $verbatim Keys with nothing to translate.
	 * @param array<string, string> $values   Values to write, updated.
	 * @param array<string, int>    $counts   Counts, updated.
	 * @param array<int, string>    $flags    Flags, updated.
	 * @return void
	 * @phpstan-param list<string> $flags
	 */
	private static function seeded_output( string $key, array $texts, array $verbatim, array &$values, array &$counts, array &$flags ): void {
		if ( isset( $verbatim[ $key ] ) ) {
			++$counts['same_as_source'];

			return;
		}

		if ( isset( $texts[ $key ] ) && Verifier::accepts_text( $texts[ $key ] ) ) {
			++$counts['machine_translated'];
			$values[ $key ] = $texts[ $key ];

			return;
		}

		if ( isset( $texts[ $key ] ) && ! in_array( self::FLAG_MT_QUALITY, $flags, true ) ) {
			$flags[] = self::FLAG_MT_QUALITY;
		}

		++$counts['left_source'];
	}

	/**
	 * The value a changed or new key gets: the source's value (`same_as_source`) when it has nothing to translate, else an
	 * accepted machine output, else the source's text (`left_source`).
	 *
	 * @param string                $key      Key.
	 * @param string                $source   The source's value.
	 * @param array<string, string> $texts    Machine outputs per key.
	 * @param array<string, true>   $verbatim Keys with nothing to translate.
	 * @param array<string, int>    $counts   Counts, updated.
	 * @param array<int, string>    $flags    Flags, updated.
	 * @return string
	 * @phpstan-param list<string> $flags
	 */
	private static function output( string $key, string $source, array $texts, array $verbatim, array &$counts, array &$flags ): string {
		if ( isset( $verbatim[ $key ] ) ) {
			++$counts['same_as_source'];

			return $source;
		}

		if ( isset( $texts[ $key ] ) ) {
			if ( Verifier::accepts_text( $texts[ $key ] ) ) {
				++$counts['machine_translated'];

				return $texts[ $key ];
			}

			if ( ! in_array( self::FLAG_MT_QUALITY, $flags, true ) ) {
				$flags[] = self::FLAG_MT_QUALITY;
			}
		}

		++$counts['left_source'];

		return $source;
	}
}
