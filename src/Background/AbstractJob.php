<?php
/**
 * Base class for background jobs.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

use PerfLocale\Plugin;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base of every job that may run inline or in the background (imports, migrations, bulk translation).
 *
 * A job defines its type, required capability, Auto-mode threshold and a re-entrant execute(); its only state
 * between runs is its JobState row, as the instance is re-created between dispatch and execution.
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 */
abstract class AbstractJob {

	/**
	 * The args_size() of a dispatch a failed read could not count: refused on a web request, never counted as 0.
	 *
	 * @since 1.0.8.1
	 */
	public const SIZE_UNKNOWN = PHP_INT_MAX;

	/**
	 * Arg key: the dispatcher lacked `unfiltered_html`. Set by the server only; any value but false, or none, reads as true.
	 *
	 * @since 1.0.8.3
	 */
	public const PAYLOAD_LEAST = 'payload_least';

	/**
	 * Arg key: what the dispatcher might set through the file (payload_rights()). Set by the server only.
	 *
	 * @since 1.0.8.3
	 */
	public const PAYLOAD_RIGHTS = 'payload_rights';

	/**
	 * Type slug, `[a-z0-9_]{1,40}`: part of the worker hook `perflocale_job_run_<type>` and of option names.
	 *
	 * @return string
	 */
	abstract public function get_type(): string;

	/**
	 * Capability the dispatcher needs; the worker checks it again for the stored `created_by` user.
	 *
	 * @return string
	 */
	abstract public function get_required_capability(): string;

	/**
	 * Capability a dispatch with these args needs; the worker checks it again for the stored `created_by` user.
	 *
	 * @since 1.0.8
	 * @param array<mixed> $args Job args.
	 * @return string The type's own capability unless a job narrows it for some args.
	 */
	public function required_capability_for( array $args ): string {
		unset( $args );

		return $this->get_required_capability();
	}

	/**
	 * Capabilities every run needs besides required_capability_for(), as the job's own screen asks: JobAccess::ALSO_REQUIRES,
	 * so the job lists need no job class.
	 *
	 * @since 1.0.8
	 * @return list<string>
	 */
	public function also_requires(): array {
		return JobAccess::ALSO_REQUIRES[ $this->get_type() ] ?? [];
	}

	/**
	 * Whether the user (null: the current one) holds every capability of also_requires().
	 *
	 * @since 1.0.8
	 * @param int|null $user_id User; null for the current user.
	 * @return bool
	 */
	final public function holds_also_required( ?int $user_id = null ): bool {
		foreach ( $this->also_requires() as $capability ) {
			if ( ! ( null === $user_id ? current_user_can( $capability ) : \PerfLocale\Util\StoredUser::can( $user_id, $capability ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Auto mode runs the job in the background when args_size() reaches this.
	 *
	 * @return int
	 */
	abstract public function get_default_threshold(): int;

	/**
	 * Do the work, inline or from the worker hook: re-entrant (a re-run after a crash gives the same outcome), resumable
	 * or idempotent, and chunked so memory stays bounded.
	 *
	 * $progress is `function(int $processed, int $total, array $detail = []): void`; $detail may carry `stage`,
	 * `label` and `percent`. Call it about every second or every 50 items; the sync path may pass a no-op.
	 *
	 * @param array<string, mixed> $args     Worker args.
	 * @param callable             $progress `function(int, int, array): void`. Use
	 *                                       this to report `(processed, total)`
	 *                                       and an optional detail array. The
	 *                                       sync path may pass a no-op.
	 * @return array<string, mixed> Result payload (small structured data; large
	 *                              outputs are truncated by JobState).
	 *
	 * @throws \Throwable On any error; the worker hook catches + marks failed.
	 */
	abstract public function execute( array $args, callable $progress ): array;

	/**
	 * Whether this dispatch runs in the background: Never = inline, Always = background, Auto = args_size() reaches
	 * effective_threshold().
	 *
	 * @param array<string, mixed> $args     Worker args.
	 * @param Settings             $settings Plugin settings.
	 * @return bool
	 */
	public function should_run_async( array $args, Settings $settings ): bool {
		$mode = (string) $settings->get( 'background_processing', 'auto' );

		if ( $mode === 'always' ) {
			return true;
		}

		if ( $mode === 'never' ) {
			return false;
		}

		// Auto.
		return $this->args_size( $args ) >= $this->effective_threshold( $args );
	}

	/**
	 * Size of this args set in the job's cost unit (items, bytes, posts) for the Auto threshold; 0 by default.
	 *
	 * @param array<string, mixed> $args
	 * @return int
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Base default; subclasses override to read $args.
	protected function args_size( array $args ): int {
		return 0;
	}

	/**
	 * This dispatch's size in the job's own unit ({@see args_size()}), for the web-request guard.
	 *
	 * @since 1.0.7.4
	 * @param array<string, mixed> $args     Dispatch args.
	 * @param int                  $count_to A count that stops early counts at least this far.
	 * @return int
	 */
	public function estimated_size( array $args, int $count_to = 0 ): int {
		return $this->args_size( $args );
	}

	/**
	 * Seconds the job lock lives without a progress tick (JobLock::DEFAULT_TTL by default). A job that blocks for
	 * minutes without a tick overrides this to its worst case, or calls JobLock::refresh() itself.
	 *
	 * @return int Seconds.
	 */
	public function get_lock_ttl(): int {
		return JobLock::DEFAULT_TTL;
	}

	/**
	 * Whether the worker may run this job in slices.
	 *
	 * Then the worker passes `__perflocale_slice` = `[ 'resume' => <stored result or []> ]`; execute() may return early
	 * with `__perflocale_continue => true` and the same job is scheduled again from that result. The row stays
	 * `running` and the completion hook fires once; an inline or nested run never gets the key.
	 *
	 * @return bool
	 */
	public function supports_continuation(): bool {
		return false;
	}

	/**
	 * Whether a killed worker's job resumes from its last checkpoint instead of failing.
	 *
	 * Only for a continuation job reporting a per-unit `checkpoint` whose units are safe to redo: it gets a short lock,
	 * a dead-man event, and Retry resumes from the checkpoint.
	 *
	 * @since 1.0.7.4
	 * @return bool
	 */
	public function resumes_after_kill(): bool {
		return false;
	}

	/**
	 * Whether a run that ends starts the oldest queued job of its type at once instead of after the busy backoff
	 * (only while the type runs one job at a time).
	 *
	 * @since 1.0.7.4
	 * @return bool
	 */
	public function starts_next_when_done(): bool {
		return false;
	}

	/**
	 * Whether an identical twin the caller may not handle counts as this dispatch queued (it does the same work)
	 * instead of a refusal; the twin's id, state and log stay its own.
	 *
	 * @since 1.0.8
	 * @return bool
	 */
	public function joins_hidden_twin(): bool {
		return false;
	}

	/**
	 * The args an in-flight twin must share for a dispatch to join it: all of them, unless the job leaves out one that
	 * only limits the same work (a ReSync run's approved ceiling: two approvals of one run are one run).
	 *
	 * @since 1.0.8.3
	 * @param array<mixed> $args Job args.
	 * @return array<mixed>
	 */
	public function admission_args( array $args ): array {
		return $args;
	}

	/**
	 * Called once when Dispatcher::enqueue() created the job row, before its worker is scheduled: false fails the job
	 * (nothing runs). A job that holds an approval makes its state here, never in its worker.
	 *
	 * @since 1.0.8.3
	 * @param string       $job_id Job id.
	 * @param array<mixed> $args   Job args.
	 * @return bool
	 */
	public function admitted( string $job_id, array $args ): bool {
		unset( $job_id, $args );

		return true;
	}

	/**
	 * Whether a row with no user (created_by 0) runs as no user instead of failing; needs a capability every user has
	 * (`exist`).
	 *
	 * @since 1.0.7.4
	 * @return bool
	 */
	public function runs_without_user(): bool {
		return false;
	}

	/**
	 * Whether the args carry a user's file, stored at most at its dispatcher's trust (payload_least()).
	 *
	 * @since 1.0.8.3
	 * @return bool
	 */
	public function carries_payload(): bool {
		return false;
	}

	/**
	 * What the current user may set through the file beyond its content, by name; the run needs the dispatcher's too.
	 *
	 * @since 1.0.8.3
	 * @return array<string, bool>
	 */
	protected function payload_rights(): array {
		return [];
	}

	/**
	 * The args with the current user's trust recorded as the dispatcher's, for a carries_payload() job.
	 *
	 * @since 1.0.8.3
	 * @param array<string, mixed> $args Worker args.
	 * @return array<string, mixed>
	 */
	final public function stamp_payload( array $args ): array {
		if ( $this->carries_payload() ) {
			$rights                      = $this->payload_rights();
			$args[ self::PAYLOAD_LEAST ] = ! current_user_can( 'unfiltered_html' );
			unset( $args[ self::PAYLOAD_RIGHTS ] );

			if ( [] !== $rights ) {
				$args[ self::PAYLOAD_RIGHTS ] = $rights;
			}
		}

		return $args;
	}

	/**
	 * Whether the run stores the payload untrusted: the least of its dispatcher and the user it runs as (a Retry by
	 * another user changes only the second).
	 *
	 * @since 1.0.8.3
	 * @param array<string, mixed> $args Worker args.
	 * @return bool
	 */
	final protected static function payload_least( array $args ): bool {
		return false !== ( $args[ self::PAYLOAD_LEAST ] ?? true ) || ! current_user_can( 'unfiltered_html' );
	}

	/**
	 * Whether the dispatcher held a payload right; a row without the record: only on a single site, where Retry gains none.
	 *
	 * @since 1.0.8.3
	 * @param array<string, mixed> $args  Worker args.
	 * @param string               $right Name in payload_rights().
	 * @return bool
	 */
	final protected static function payload_right( array $args, string $right ): bool {
		$rights = $args[ self::PAYLOAD_RIGHTS ] ?? null;

		return null === $rights ? ! is_multisite() : is_array( $rights ) && true === ( $rights[ $right ] ?? null );
	}

	/**
	 * The threshold: the `background_thresholds` setting for this type, else get_default_threshold(), then the filter.
	 *
	 * @param array<string, mixed> $args
	 * @return int
	 */
	protected function effective_threshold( array $args ): int {
		try {
			$settings   = Plugin::get_instance()->get( 'settings' );
			$thresholds = (array) ( $settings instanceof Settings ? $settings->get( 'background_thresholds', [] ) : [] );
		} catch ( \Throwable $e ) {
			$thresholds = [];
		}

		$type = $this->get_type();
		$base = isset( $thresholds[ $type ] ) ? (int) $thresholds[ $type ] : $this->get_default_threshold();

		/**
		 * Filter the Auto-mode threshold of a job type for this dispatch.
		 *
		 * @hook perflocale/jobs/threshold/<type>
		 * @param int                  $base Threshold from settings (or default).
		 * @param array<string, mixed> $args Current dispatch args.
		 */
		return (int) apply_filters( "perflocale/jobs/threshold/{$type}", $base, $args );
	}
}
