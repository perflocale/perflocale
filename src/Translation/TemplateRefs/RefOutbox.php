<?php
/**
 * Template reference tasks that did not finish, kept until a fan-out job finishes them.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\TemplateRefs;

use PerfLocale\Database\OptionRead;
use PerfLocale\Database\OptionWriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One option per blog (autoload off), entries by task hash; every write is a compare-and-set on the row, so two requests
 * never lose each other's entry and a write run twice leaves one entry. Read only on admin_init (sweep()), when the
 * autoloaded NEXT marker ("<unix time>|<WordPress version>": no task is due before that time on that version, at most a
 * day ahead) says due.
 *
 * @since 1.0.8.1
 * @internal
 *
 * @phpstan-type Entry array{task: array<string, mixed>, cause: string, container: int, core: string, at: int, tries: int}
 */
final class RefOutbox {

	/**
	 * The option. BootstrapMaintenance keeps a copy (a test keeps them equal).
	 */
	public const OPTION = 'perflocale_template_refs_outbox';

	/**
	 * The autoloaded due marker. BootstrapMaintenance keeps a copy (a test keeps them equal).
	 */
	public const NEXT = 'perflocale_template_refs_outbox_next';

	/**
	 * Causes only a new WordPress version can change: due on a core change alone.
	 */
	private const WAITS = [ 'grammar', 'parser', 'record' ];

	/**
	 * Jobs one sweep enqueues at most.
	 */
	private const SWEEP_LIMIT = 10;

	/**
	 * Compare-and-set attempts per write.
	 */
	private const ATTEMPTS = 3;

	/**
	 * Store a task that did not finish; fires `perflocale/template_refs/deferred` when it enters. A task already in keeps
	 * its time and tries and takes the new cause.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $task      The fan-out task.
	 * @param string               $cause     Why it did not finish.
	 * @param int                  $container The container it stopped at (0: none).
	 * @return bool Whether the outbox holds it now.
	 */
	public static function put( array $task, string $cause, int $container ): bool {
		$key = self::key( $task );

		if ( null === $key ) {
			return false;
		}

		$entered = false;
		$core    = self::core();
		$written = self::mutate(
			static function ( array $entries ) use ( $key, $task, $cause, $container, $core, &$entered ): ?array {
				$old     = is_array( $entries[ $key ] ?? null ) ? $entries[ $key ] : null;
				$entered = null === $old;

				$entries[ $key ] = [
					'task'      => null !== $old && is_array( $old['task'] ?? null ) ? $old['task'] : $task,
					'cause'     => $cause,
					'container' => $container,
					'core'      => $core,
					'at'        => null !== $old && is_int( $old['at'] ?? null ) ? $old['at'] : time(),
					'tries'     => null !== $old && is_int( $old['tries'] ?? null ) ? $old['tries'] : 0,
				];

				return $entries[ $key ] === $old ? null : $entries;
			}
		);

		// Raised after the entry, also when the write's outcome is unknown or it found the entry there (it may have
		// landed on an earlier try). A sweep lowers the marker only by compare-and-set from the bytes it read.
		self::raise();

		if ( null === $written ) {
			return false;
		}

		if ( $written && $entered ) {
			/**
			 * Fires when a template reference task enters the outbox: it is retried from admin_init and on a core update.
			 *
			 * @hook perflocale/template_refs/deferred
			 * @since 1.0.8.1
			 * @param array<string, mixed> $task         The task.
			 * @param string               $cause        Why it did not finish.
			 * @param int                  $container_id The container it stopped at (0: none).
			 */
			do_action( 'perflocale/template_refs/deferred', $task, $cause, $container );
		}

		return true;
	}

	/**
	 * Remove a finished task.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $task The fan-out task.
	 * @return bool|null True removed or not there; null when the outbox could not be read or written.
	 */
	public static function done( array $task ): ?bool {
		$key = self::key( $task );

		if ( null === $key ) {
			return true;
		}

		$written = self::mutate(
			static function ( array $entries ) use ( $key ): ?array {
				if ( ! array_key_exists( $key, $entries ) ) {
					return null;
				}

				unset( $entries[ $key ] );

				return $entries;
			}
		);

		return null === $written ? null : true;
	}

	/**
	 * Enqueue the due tasks as fan-out jobs from the start (after 0), for a user who may run them, then set the NEXT
	 * marker from the rows read (BootstrapMaintenance calls this only while the marker says due).
	 *
	 * @since 1.0.8.1
	 * @param (callable(\PerfLocale\Background\AbstractJob, array<string, mixed>): array<string, mixed>)|null $enqueue Dispatcher::enqueue() (a test passes its own).
	 * @return int Jobs enqueued.
	 */
	public static function sweep( ?callable $enqueue = null ): int {
		$core = self::core();
		$now  = time();
		$job  = new \PerfLocale\Background\Jobs\TemplateRefsFanoutJob();

		if ( ! current_user_can( $job->get_required_capability() ) ) {
			return 0;
		}

		// The marker before the outbox: a put() after this read that raises it makes the compare-and-set below fail.
		$marker = OptionRead::of( self::NEXT );
		$read   = $marker->failed ? $marker : OptionRead::of( self::OPTION );

		if ( $read->failed ) {
			return 0;
		}

		$entries = null === $read->bytes ? [] : RefRecordStore::decode( $read->bytes );

		if ( null === $entries ) {
			return 0;
		}

		$queued = [];

		foreach ( $entries as $key => $entry ) {
			if ( count( $queued ) >= self::SWEEP_LIMIT ) {
				break;
			}

			if ( ! self::runnable( $key, $entry, $core, $now ) ) {
				continue;
			}

			$args   = [
				'task'  => $entry['task'],
				'after' => 0,
			];
			$result = null !== $enqueue ? $enqueue( $job, $args ) : \PerfLocale\Background\Dispatcher::enqueue( $job, $args, unattended: true );

			if ( '' !== ( $result['job_id'] ?? '' ) ) {
				$queued[ $key ] = $entry;
			}
		}

		// Only entries no other request changed since this read: a second sweep never counts a try twice.
		$counted = [] === $queued ? true : self::mutate(
			static function ( array $entries ) use ( $queued, $core, $now ): ?array {
				$changed = false;

				foreach ( $queued as $key => $seen ) {
					if ( ( $entries[ $key ] ?? null ) !== $seen ) {
						continue;
					}

					$entries[ $key ]['tries'] = ( is_int( $seen['tries'] ?? null ) ? $seen['tries'] : 0 ) + 1;
					$entries[ $key ]['at']    = $now;
					$entries[ $key ]['core']  = $core;
					$changed                  = true;
				}

				return $changed ? $entries : null;
			}
		);

		// A try not counted leaves its task due: the marker stays as read.
		if ( true === $counted ) {
			foreach ( $queued as $key => $seen ) {
				$entries[ $key ] = [
					'tries' => ( is_int( $seen['tries'] ?? null ) ? $seen['tries'] : 0 ) + 1,
					'at'    => $now,
					'core'  => $core,
				] + $seen;
			}

			// At most a day ahead, as core re-checks update_core after 12 hours: a stale cached marker skips no longer.
			self::mark( min( self::next( $entries, $core ), $now + DAY_IN_SECONDS ) . '|' . $core, $marker->bytes );
		}

		return count( $queued );
	}

	/**
	 * The earliest time a readable entry is due on $core (PHP_INT_MAX: none before core changes).
	 *
	 * @param array<mixed> $entries Outbox.
	 * @param string       $core    WordPress version now.
	 * @return int
	 */
	private static function next( array $entries, string $core ): int {
		$next = PHP_INT_MAX;

		foreach ( $entries as $key => $entry ) {
			$at   = is_string( $key ) && is_array( $entry ) && is_array( $entry['task'] ?? null ) ? self::due_at( $entry, $core ) : null;
			$next = null === $at ? $next : min( $next, $at );
		}

		return $next;
	}

	/**
	 * Mark the outbox due now on this WordPress version; a write that may not have landed drops the cached marker.
	 *
	 * @return void
	 */
	private static function raise(): void {
		$due = '0|' . self::core();

		for ( $try = 0; $try < self::ATTEMPTS; $try++ ) {
			$read = OptionRead::of( self::NEXT );

			// A failed read is tried again (rule 23: it never ends the raise as if the marker were set).
			if ( ! $read->failed && ( $due === $read->bytes || null !== self::mark( $due, $read->bytes ) ) ) {
				return;
			}
		}

		OptionWriter::forget( self::NEXT );
	}

	/**
	 * Compare-and-set the NEXT marker (autoloaded) from the bytes read; null when the row changed or the outcome is unknown.
	 *
	 * @param string      $value    New marker.
	 * @param string|null $expected The row's bytes as read; null for no row.
	 * @return bool|null
	 */
	private static function mark( string $value, ?string $expected ): ?bool {
		if ( $value === $expected ) {
			return false;
		}

		$done = null === $expected
			? OptionWriter::compare_and_set( self::NEXT, $value, false, null, true, true )
			: OptionWriter::compare_and_set( self::NEXT, $value, $expected, $expected, true, true );

		if ( null === $done ) {
			OptionWriter::forget( self::NEXT );
		}

		return $done;
	}

	/**
	 * Whether an entry holds a task and is due.
	 *
	 * @param mixed  $key   Entry key.
	 * @param mixed  $entry Entry.
	 * @param string $core  WordPress version now.
	 * @param int    $now   Unix time.
	 * @return bool
	 * @phpstan-assert-if-true string $key
	 * @phpstan-assert-if-true array<mixed> $entry
	 */
	private static function runnable( mixed $key, mixed $entry, string $core, int $now ): bool {
		return is_string( $key ) && is_array( $entry ) && is_array( $entry['task'] ?? null ) && self::due( $entry, $core, $now );
	}

	/**
	 * Whether an entry is due: core changed since it was stored, or (a cause core cannot change) its backoff passed.
	 *
	 * @since 1.0.8.1
	 * @param array<mixed> $entry Entry.
	 * @param string       $core  WordPress version now.
	 * @param int          $now   Unix time.
	 * @return bool
	 */
	public static function due( array $entry, string $core, int $now ): bool {
		$at = self::due_at( $entry, $core );

		return null !== $at && $now >= $at;
	}

	/**
	 * When an entry is due on $core: 0 after a core change, PHP_INT_MAX for a cause only core can change, else its
	 * backoff's end; null for an entry it cannot read (never due).
	 *
	 * @param array<mixed> $entry Entry.
	 * @param string       $core  WordPress version now.
	 * @return int|null
	 */
	private static function due_at( array $entry, string $core ): ?int {
		if ( ! is_string( $entry['core'] ?? null ) || ! is_int( $entry['at'] ?? null ) || ! is_int( $entry['tries'] ?? null ) || ! is_string( $entry['cause'] ?? null ) ) {
			return null;
		}

		if ( $entry['core'] !== $core ) {
			return 0;
		}

		if ( in_array( $entry['cause'], self::WAITS, true ) ) {
			return PHP_INT_MAX;
		}

		// A time no write of this class makes (it would overflow below): due, as an unreadable marker is.
		if ( $entry['at'] > PHP_INT_MAX - DAY_IN_SECONDS ) {
			return 0;
		}

		return $entry['at'] + min( DAY_IN_SECONDS, HOUR_IN_SECONDS * ( 2 ** min( 5, max( 0, $entry['tries'] ) ) ) );
	}

	/**
	 * The entry key: md5 of the task's canonical JSON (keys sorted); null for a task that holds more than scalars.
	 *
	 * @since 1.0.8.1
	 * @param array<string, mixed> $task Task.
	 * @return string|null
	 */
	public static function key( array $task ): ?string {
		if ( [] === $task ) {
			return null;
		}

		foreach ( $task as $value ) {
			if ( ! is_scalar( $value ) ) {
				return null;
			}
		}

		ksort( $task );
		$json = wp_json_encode( $task );

		return is_string( $json ) ? md5( $json ) : null;
	}

	/**
	 * Read, change and compare-and-set the option, a few times when another request wrote between.
	 *
	 * @param callable $change The new entries, or null for nothing to write.
	 * @phpstan-param callable(array<mixed>): ?array<mixed> $change
	 * @return bool|null True written; false nothing to write; null when the row could not be read, decoded or written.
	 */
	private static function mutate( callable $change ): ?bool {
		for ( $try = 0; $try < self::ATTEMPTS; $try++ ) {
			$read = OptionRead::of( self::OPTION );

			if ( $read->failed ) {
				return null;
			}

			$entries = null === $read->bytes ? [] : RefRecordStore::decode( $read->bytes );

			// Bytes that are not an outbox are never overwritten (a failed read never grants).
			if ( null === $entries ) {
				return null;
			}

			$next = $change( $entries );

			if ( null === $next ) {
				return false;
			}

			if ( null === $read->bytes ) {
				$done = OptionWriter::compare_and_set( self::OPTION, $next, false, null, false, true );
			} elseif ( [] === $next ) {
				$done = OptionWriter::compare_and_delete( self::OPTION, $read->bytes, true );
			} else {
				$done = OptionWriter::compare_and_set( self::OPTION, $next, $entries, $read->bytes, false, true );
			}

			if ( null !== $done ) {
				return $done;
			}

			// Outcome unknown or lost to another writer: core's cached copy may not match the row. All its forms: core's
			// wp_load_alloptions() falls back to every option when its autoload SELECT fails (wp-includes/option.php:630).
			OptionWriter::forget( self::OPTION );
		}

		return null;
	}

	/**
	 * WordPress version now.
	 *
	 * @return string
	 */
	private static function core(): string {
		global $wp_version;

		return is_string( $wp_version ) ? $wp_version : '';
	}
}
