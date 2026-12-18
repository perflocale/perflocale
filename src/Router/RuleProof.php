<?php
/**
 * Whether the stored rewrite rules carry the random content base of the current blog (WordPress 7.2+).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Database\OptionRead;
use PerfLocale\Database\OptionWriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A content-addressed proof per blog: the md5 of rule bytes a proven generation produced, and their base. Nothing is
 * cleared: "proven" is derived from the stored bytes each time. Loaded only when rules are stored or verified.
 */
final class RuleProof {

	/**
	 * The proof row { v: 2, md5, base, why, attempt } (not autoloaded; DataRegistry row).
	 */
	public const STATE = 'perflocale_rules_repair';

	/**
	 * The verify event, one per blog (args: [ blog ID ]).
	 */
	public const HOOK = 'perflocale_rules_repair';

	/**
	 * Per blog, the md5 of rules this request's flush settled: proven and read back, or empty / not needing a base.
	 *
	 * @var array<int, string>
	 */
	private static array $passed = [];

	/**
	 * Per blog, the generation's own array decide() let through: proven only once core's write landed and reads back.
	 *
	 * @var array<int, array{md5: string, base: string}>
	 */
	private static array $pending = [];

	/**
	 * `pre_update_option` at PHP_INT_MAX (gate() registers it): the last filter, so what it returns is what core compares.
	 *
	 * @param mixed $value  Value to store.
	 * @param mixed $option Option name.
	 * @param mixed $old    Stored value as the caller read it.
	 * @return mixed
	 */
	public static function decide( $value, $option, $old ) {
		global $wp_rewrite;

		if ( 'rewrite_rules' !== $option ) {
			return $value;
		}

		$blog = get_current_blog_id();
		unset( self::$passed[ $blog ], self::$pending[ $blog ] );

		// As derive(): the string '0' is not empty.
		if ( in_array( OptionWriter::bytes( $value ), [ '', OptionWriter::bytes( [] ) ], true ) ) {
			return self::pass( $blog, $value );
		}

		$base = SiteBase::resolve();

		if ( 'not_needed' === $base['kind'] ) {
			return self::pass( $blog, $value );
		}

		// A blog PerfLocale never ran on (7.2's wp_initialize_site() flush) gets no proof data; a failed read writes nothing.
		// A generation on an unresolved base is still refused there: its word is the 'random' fallback.
		$set_up = OptionRead::of( 'perflocale_db_version' );

		if ( $set_up->failed || null === $set_up->bytes ) {
			if ( null !== RuleGeneration::refused( $blog ) || 'failed' === $base['kind'] ) {
				return $old;
			}

			return $set_up->failed ? $value : self::pass( $blog, $value );
		}

		$why  = RuleGeneration::refused( $blog ) ?? ( 'failed' === $base['kind'] ? $base['value'] : null );
		$rw   = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite : null;
		$prop = null !== $rw && property_exists( $rw, 'random_base' ) ? $rw->random_base : null;

		if ( null !== $rw && null === $why && $base['value'] === $prop ) {
			// Only the generation's own array with its random rules is proven; anything a filter made is stored unproven.
			if ( ! is_array( $value ) || $value !== $rw->rules || ! self::carries( $value, RuleGeneration::random_rules( $blog ) ) ) {
				self::unprove( '' );

				return $value;
			}

			$proof = [
				'md5'  => md5( OptionWriter::bytes( $value ) ),
				'base' => $base['kind'] . ':' . $base['value'],
			];

			// Core writes nothing for unchanged bytes: the row read back is the proof. Else the old proof is voided first (a
			// failed UPDATE leaves the old rules unproven) and landed() proves the write.
			if ( OptionWriter::bytes( $value ) === OptionWriter::bytes( $old ) ) {
				if ( ! self::confirm( $blog, $proof ) || ! self::proved( $proof ) ) {
					self::ensure();
				}
			} else {
				self::unprove( '' );
				self::$pending[ $blog ] = $proof;
			}

			return $value;
		}

		// No read failed (the property differs from the base): nothing for Site Health to name.
		$why ??= '';

		// Owed before any foreign filter runs: a stale confirm() cannot end it, a blog switch in one cannot redirect it.
		$recorded = self::unprove( $why, true );

		// Provisional only over an empty row, by one statement, once the need is stored; else the old (or empty) row stays.
		if ( $recorded && get_current_blog_id() === $blog && null !== RuleGeneration::refused( $blog ) && 'random' === $prop && is_array( $value ) && true === OptionWriter::store_if_empty( 'rewrite_rules', $value ) ) {
			self::write( md5( OptionWriter::bytes( $value ) ), '', $why, self::attempt() );
		}

		return $old;
	}

	/**
	 * `update_option_rewrite_rules` / `add_option_rewrite_rules`: the pending proof once its bytes read back (decide()
	 * ensured the event before the write).
	 *
	 * @return void
	 */
	public static function landed(): void {
		$blog = get_current_blog_id();

		if ( isset( self::$pending[ $blog ] ) ) {
			$proof = self::$pending[ $blog ];
			unset( self::$pending[ $blog ] );
			self::confirm( $blog, $proof );
		}
	}

	/**
	 * The verify event of the current blog, read past the caches; scheduled when absent (twice at most). Only an event that
	 * reads back counts: a pre_schedule_event filter can report true and store nothing.
	 *
	 * @param int  $delay Seconds from now.
	 * @param bool $owed  The event that flushes even over proven rules (argument: minus the blog ID).
	 * @return bool Whether an event is scheduled.
	 */
	public static function ensure( int $delay = 5 * MINUTE_IN_SECONDS, bool $owed = false ): bool {
		$args = [ $owed ? -get_current_blog_id() : get_current_blog_id() ];

		for ( $try = 0; $try < 3; $try++ ) {
			OptionWriter::forget( 'cron' );

			if ( false !== wp_next_scheduled( self::HOOK, $args ) ) {
				return true;
			}

			if ( $try < 2 ) {
				wp_schedule_single_event( time() + $delay, self::HOOK, $args, true );
			}
		}

		return false;
	}

	/**
	 * Cron: unproven rules (or any, for an owed flush) are flushed once every read succeeds; the successor is scheduled
	 * before the flush and again after it, even when it throws.
	 *
	 * @param mixed $blog Blog the event was scheduled for; minus the blog ID for an owed flush.
	 * @return void
	 */
	public static function verify( $blog = 0 ): void {
		$arg  = self::num( $blog );
		$id   = abs( $arg );
		$owed = $arg < 0;

		if ( $id !== get_current_blog_id() ) {
			return;
		}

		try {
			$d = self::derive();
		} catch ( \Throwable $e ) {
			$d = [
				'state' => 'unknown',
				'proof' => null,
				'bytes' => null,
				'read'  => false,
				'base'  => [
					'kind'  => 'failed',
					'value' => 'error',
				],
			];
		}

		if ( in_array( $d['state'], [ 'empty', 'not_needed' ], true ) || ( 'proven' === $d['state'] && ! $owed ) ) {
			return;
		}

		$attempt = min( 100, self::num( $d['proof']['attempt'] ?? 0 ) + 1 );
		$delay   = min( 60, 5 * ( 2 ** min( $attempt, 4 ) ) ) * MINUTE_IN_SECONDS;

		// An owed flush whose proof may still bless the rules (proven, or unknown) voids it first.
		$void = $owed && 'unproven' !== $d['state'];

		if ( $d['read'] ) {
			// On the bytes read: a lost compare-and-set leaves another writer's proof.
			$proof = ( $d['proof'] ?? [] ) + self::proof( '', '', '', 0 );
			$why   = 'failed' === $d['base']['kind'] ? $d['base']['value'] : ( is_string( $proof['why'] ) ? $proof['why'] : '' );
			$next  = array_merge(
				$proof,
				[
					'attempt' => $attempt,
					'why'     => $why,
				],
				$void ? [
					'md5'  => '',
					'base' => '',
				] : []
			);
			OptionWriter::compare_and_set( self::STATE, $next, $d['proof'] ?? false, $d['bytes'], false, true );
		}

		$scheduled = self::ensure( $delay );
		self::forget( $id );

		try {
			// A failed read is unknown: it never authorizes a flush.
			if ( 'unknown' !== $d['state'] ) {
				UrlConverter::$generation_seen = true;
				flush_rewrite_rules( false );
			}
		} finally {
			if ( ! $scheduled ) {
				self::ensure( $delay );
			}

			// Owed until this run's own store reads back: a void can be filtered away or re-proven, a write can fail.
			if ( $owed && ! self::stored( $id ) ) {
				self::ensure( $delay, true );
			}
		}
	}

	/**
	 * Daily backstop (jobs GC): unproven or unknown rules with a proof row get their event; rules from before any proof stay.
	 *
	 * @return void
	 */
	public static function sweep(): void {
		if ( ! SiteBase::needed() ) {
			return;
		}

		try {
			self::health();
		} catch ( \Throwable $e ) {
			// A read that throws is unknown: the next run, a landed write or Site Health tries again.
			return;
		}
	}

	/**
	 * The state of the current blog's rules, from three reads past the caches and SiteBase::resolve(); never stored.
	 *
	 * @return array{state: 'not_needed'|'unknown'|'empty'|'proven'|'unproven', proof: array<mixed>|null, bytes: string|null, read: bool, base: array{kind: string, value: string}}
	 */
	public static function derive(): array {
		$base = SiteBase::resolve();
		$out  = [
			'state' => 'not_needed',
			'proof' => null,
			'bytes' => null,
			'read'  => false,
			'base'  => $base,
		];

		if ( 'not_needed' === $base['kind'] ) {
			return $out;
		}

		$rules = OptionRead::of( 'rewrite_rules' );
		$row   = OptionRead::of( self::STATE );
		$proof = null === $row->bytes ? null : maybe_unserialize( $row->bytes );

		$out['proof'] = is_array( $proof ) ? $proof : null;
		$out['bytes'] = $row->bytes;
		$out['read']  = ! $row->failed;

		if ( $rules->failed || $row->failed || 'failed' === $base['kind'] ) {
			$out['state'] = 'unknown';
		} elseif ( null === $rules->bytes || in_array( $rules->bytes, [ '', OptionWriter::bytes( [] ) ], true ) ) {
			$out['state'] = 'empty';
		} elseif ( self::blesses( $proof ) && md5( $rules->bytes ) === $proof['md5'] && $base['kind'] . ':' . $base['value'] === $proof['base'] ) {
			$out['state'] = 'proven';
		} else {
			$out['state'] = 'unproven';
		}

		return $out;
	}

	/**
	 * Site Health: for unproven or unknown rules with a proof row, ensure the event; the failed read to report, if any.
	 *
	 * @return array{reason: string, provisional: bool}|null Null when there is nothing to report.
	 */
	public static function health(): ?array {
		$d = self::derive();

		if ( ! in_array( $d['state'], [ 'unproven', 'unknown' ], true ) || null === $d['proof'] ) {
			return null;
		}

		self::ensure();
		$why = $d['proof']['why'] ?? '';
		$why = is_string( $why ) ? $why : '';

		return '' === $why ? null : [
			'reason'      => $why,
			'provisional' => '' !== ( $d['proof']['md5'] ?? '' ) && '' === ( $d['proof']['base'] ?? '' ),
		];
	}

	/**
	 * Before a flush of $blog: nothing settled yet.
	 *
	 * @param int $blog Blog ID.
	 * @return void
	 */
	public static function forget( int $blog ): void {
		unset( self::$passed[ $blog ], self::$pending[ $blog ] );
	}

	/**
	 * Whether $blog's flush is settled: the rules it proved are the stored row now, or verify owns the repair (unproven,
	 * every read fine, event scheduled). A failed read or proven rules this flush did not store are not settled.
	 *
	 * @param int $blog Blog ID.
	 * @return bool
	 */
	public static function settled( int $blog ): bool {
		if ( self::stored( $blog ) ) {
			return true;
		}

		try {
			$d = self::derive();
		} catch ( \Throwable $e ) {
			return false;
		}

		return 'unproven' === $d['state'] && self::ensure();
	}

	/**
	 * Whether the rules this request's flush of $blog settled are the stored row now (read past the caches).
	 *
	 * @param int $blog Blog ID.
	 * @return bool
	 */
	private static function stored( int $blog ): bool {
		if ( ! isset( self::$passed[ $blog ] ) ) {
			return false;
		}

		$read = OptionRead::of( 'rewrite_rules' );

		return ! $read->failed && null !== $read->bytes && self::$passed[ $blog ] === md5( $read->bytes );
	}

	/**
	 * Rules let through without a proof (empty, or no base needed): remember their bytes.
	 *
	 * @param int   $blog  Blog ID.
	 * @param mixed $value Rules.
	 * @return mixed
	 */
	private static function pass( int $blog, $value ) {
		self::$passed[ $blog ] = md5( OptionWriter::bytes( $value ) );

		return $value;
	}

	/**
	 * Write $proof only when the rules row reads back as its bytes.
	 *
	 * @param int                              $blog  Blog ID.
	 * @param array{md5: string, base: string} $proof The generation's md5 and base.
	 * @return bool Whether the rules read back (the proof write was sent).
	 */
	private static function confirm( int $blog, array $proof ): bool {
		$read = OptionRead::of( 'rewrite_rules' );

		if ( $read->failed || null === $read->bytes || md5( $read->bytes ) !== $proof['md5'] ) {
			return false;
		}

		self::$passed[ $blog ] = $proof['md5'];
		self::write( $proof['md5'], $proof['base'], '', 0 );

		return true;
	}

	/**
	 * Whether the stored proof row reads back as $proof.
	 *
	 * @param array{md5: string, base: string} $proof The generation's md5 and base.
	 * @return bool
	 */
	private static function proved( array $proof ): bool {
		$row    = OptionRead::of( self::STATE );
		$stored = $row->failed || null === $row->bytes ? null : maybe_unserialize( $row->bytes );

		return self::blesses( $stored ) && $proof['md5'] === $stored['md5'] && $proof['base'] === $stored['base'];
	}

	/**
	 * Void the proof (the store it covered is not this one); the event owes a flush when asked or when the void does not read back.
	 *
	 * @param string $why  The read that failed, or ''.
	 * @param bool   $owed The store was refused: a flush is owed whatever proves the old rules later.
	 * @return bool Whether the need is stored: an event, or a void row the daily sweep finds.
	 */
	private static function unprove( string $why, bool $owed = false ): bool {
		self::write( '', '', $why, self::attempt() );
		$row   = OptionRead::of( self::STATE );
		$proof = $row->failed || null === $row->bytes ? null : maybe_unserialize( $row->bytes );
		$event = self::ensure( 5 * MINUTE_IN_SECONDS, $owed || $row->failed || self::blesses( $proof ) );

		return $event || ( is_array( $proof ) && ! self::blesses( $proof ) );
	}

	/**
	 * Whether a stored proof row can prove rules (v2, an md5 and a base).
	 *
	 * @param mixed $proof Unserialized row.
	 * @return bool
	 * @phpstan-assert-if-true array{md5: string, base: string} $proof
	 */
	private static function blesses( $proof ): bool {
		return is_array( $proof ) && 2 === ( $proof['v'] ?? null ) && is_string( $proof['md5'] ?? null ) && '' !== $proof['md5']
			&& is_string( $proof['base'] ?? null ) && '' !== $proof['base'];
	}

	/**
	 * Whether the generation's random content rules (from RuleGeneration) are all in $rules with their values: a copy built
	 * for another base lacks them. None recorded (core's filter removed them): no base route to check, the map is proven.
	 *
	 * @param array<mixed>      $rules  Rules.
	 * @param array<mixed>|null $random Random rules of this request's generation; null when none ran.
	 * @return bool
	 */
	private static function carries( array $rules, ?array $random ): bool {
		if ( null === $random ) {
			return false;
		}

		foreach ( $random as $key => $query ) {
			if ( ! array_key_exists( $key, $rules ) || $rules[ $key ] !== $query ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Write the proof row; $md5 '' voids it.
	 *
	 * @param string $md5     md5 of the rule bytes the proof is for, or ''.
	 * @param string $base    'kind:value'; '' unproven.
	 * @param string $why     The read that failed.
	 * @param int    $attempt Verify runs so far.
	 * @return void
	 */
	private static function write( string $md5, string $base, string $why, int $attempt ): void {
		update_option( self::STATE, self::proof( $md5, $base, $why, $attempt ), false );
	}

	/**
	 * A proof row.
	 *
	 * @param string $md5     md5, or ''.
	 * @param string $base    Base.
	 * @param string $why     Why.
	 * @param int    $attempt Attempt.
	 * @return array{v: int, md5: string, base: string, why: string, attempt: int}
	 */
	private static function proof( string $md5, string $base, string $why, int $attempt ): array {
		return [
			'v'       => 2,
			'md5'     => $md5,
			'base'    => $base,
			'why'     => $why,
			'attempt' => $attempt,
		];
	}

	/**
	 * The stored proof's attempt count (0 when none or unreadable).
	 *
	 * @return int
	 */
	private static function attempt(): int {
		$proof = get_option( self::STATE );

		return is_array( $proof ) ? self::num( $proof['attempt'] ?? 0 ) : 0;
	}

	/**
	 * A stored count as an int (0 when not numeric).
	 *
	 * @param mixed $v Value.
	 * @return int
	 */
	private static function num( $v ): int {
		return is_numeric( $v ) ? (int) $v : 0;
	}
}
