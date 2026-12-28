<?php
/**
 * Content ReSync runs started by code or other plugins.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Admin\ResyncEntry;
use PerfLocale\Admin\ResyncLinks;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\JobState;
use PerfLocale\Background\Jobs\ContentResyncJob;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Estimate and start a Content ReSync run as the current user, with the checks and the estimate of "Resync from
 * source" and the Update translations screen. A started run is a background job.
 *
 * A request is per post: `post_id` (any post of the group) and `language` (`all` or a slug); or as the Update
 * translations screen: `post_types`, `languages` (slugs), `outdated`, `missing`, `record_in_sync` and `fill`
 * (`machine`, `empty` or ''). Optional `max_chars`: the most characters the run may send; an estimate that is larger,
 * approximate, or stopped by a limit or an error is refused. An "at least" one, also one whose time ran out, starts:
 * the run ends at `max_chars`, maybe part-done.
 *
 * @api  Stable addon-facing API surface - semver-bound; safe for 3rd-party addons to depend on.
 * @since 1.0.8.1
 * @phpstan-import-type Args from ContentResyncJob
 */
final class Runs {

	/**
	 * Estimate a run; nothing is written or sent.
	 *
	 * @api
	 * @since 1.0.8.1
	 * @param array<string, mixed> $request The request (see the class).
	 * @return array<string, mixed>|\WP_Error The estimate (`pairs`, `proposals`, `chars`, `bound`, `complete`, ...) plus
	 *                                        `kind` (`post` or `dialog`), `starts_at_once` and `refusal` (why Start is
	 *                                        refused, or '').
	 */
	public static function estimate( array $request ): array|\WP_Error {
		$prepared = self::prepare( $request );

		if ( $prepared instanceof \WP_Error ) {
			return $prepared;
		}

		return $prepared['estimate'] + [
			'kind'           => $prepared['kind'],
			'starts_at_once' => self::starts_at_once( $prepared ),
			'refusal'        => self::refusal( $prepared, $request ),
		];
	}

	/**
	 * Estimate a run, then start it as a background job unless Start would be refused.
	 *
	 * @api
	 * @since 1.0.8.1
	 * @param array<string, mixed> $request The request (see the class).
	 * @return string|\WP_Error The job id; an identical run already queued for the user is joined and its id returned, with
	 *                          `max_chars` only one held to that many characters or fewer.
	 */
	public static function start( array $request ): string|\WP_Error {
		$prepared = self::prepare( $request );

		if ( $prepared instanceof \WP_Error ) {
			return $prepared;
		}

		$screen  = self::screen_refusal( $prepared );
		$refusal = self::refusal( $prepared, $request );

		if ( '' !== $refusal ) {
			return new \WP_Error( '' !== $screen ? 'perflocale_resync_refused' : 'perflocale_resync_over_budget', $refusal );
		}

		$args              = $prepared['args'];
		$args['dry_run']   = false;
		$args['mt_budget'] = isset( $request['max_chars'] ) ? max( 0, Scalar::int( $request['max_chars'] ) ) : Estimator::ceiling( $prepared['estimate'] );
		$args              = ContentResyncJob::normalize_args( $args );
		$job               = new ContentResyncJob();

		// The veto Dispatcher::dispatch() asks; enqueue() does not ask it.
		$proceed = apply_filters( 'perflocale/jobs/should_dispatch', true, $job, $args );

		if ( false === $proceed || is_string( $proceed ) ) {
			return new \WP_Error( 'perflocale_resync_not_started', is_string( $proceed ) && '' !== $proceed ? $proceed : __( 'Job dispatch vetoed by filter.', 'perflocale' ) );
		}

		$queued = Dispatcher::enqueue( $job, $args );

		// A joined run keeps its own ceiling: one that may send more is not named as this request's.
		if ( isset( $request['max_chars'] ) && ! empty( $queued['duplicate'] ) && ! self::held_to( $queued['job_id'], (int) $args['mt_budget'] ) ) {
			unset( $queued['job_id'] );
		}

		return self::job_id( $queued );
	}

	/**
	 * Whether a queued run may send at most $max characters; false when its row cannot be read.
	 *
	 * @param string $job_id Job id.
	 * @param int    $max    Characters.
	 * @return bool
	 */
	private static function held_to( string $job_id, int $max ): bool {
		$state = JobState::read( $job_id );
		$args  = is_array( $state ) && is_array( $state['args'] ?? null ) ? $state['args'] : [];

		return isset( $args['mt_budget'] ) && Scalar::int( $args['mt_budget'] ) <= $max;
	}

	/**
	 * The job id of an enqueue result, or why there is none.
	 *
	 * @param array<string, mixed> $r Dispatcher::enqueue()'s result.
	 * @return string|\WP_Error
	 */
	private static function job_id( array $r ): string|\WP_Error {
		$id    = Scalar::str( $r['job_id'] ?? '' );
		$error = Scalar::str( $r['error'] ?? '' );

		if ( 'denied' === ( $r['mode'] ?? '' ) ) {
			return new \WP_Error( 'perflocale_resync_forbidden', $error );
		}

		if ( 'async' !== ( $r['mode'] ?? '' ) || '' === $id ) {
			return new \WP_Error( 'perflocale_resync_not_started', '' !== $error ? $error : __( 'An identical run is already queued or running.', 'perflocale' ) );
		}

		return $id;
	}

	/**
	 * The request checked and estimated: its kind, normalised run arguments and estimate.
	 *
	 * @internal For the editor's inline estimate.
	 * @param array<string, mixed> $request The request.
	 * @return array{kind: string, args: array<string, mixed>, estimate: array<string, mixed>}|\WP_Error
	 * @phpstan-return array{kind: string, args: Args, estimate: array<string, mixed>}|\WP_Error
	 */
	public static function prepare( array $request ): array|\WP_Error {
		if ( ! ResyncSwitch::on() ) {
			return new \WP_Error( 'perflocale_resync_off', __( 'Content ReSync is off.', 'perflocale' ) );
		}

		if ( ! Store::available() ) {
			return new \WP_Error( 'perflocale_resync_unavailable', Store::unavailable_text() );
		}

		$kind = array_key_exists( 'post_id', $request ) ? RunRequest::KIND_POST : RunRequest::KIND_DIALOG;

		if ( ! current_user_can( RunRequest::capability( $kind ) ) ) {
			return new \WP_Error( 'perflocale_resync_forbidden', __( 'You do not have permission to do this.', 'perflocale' ) );
		}

		$args = RunRequest::KIND_POST === $kind ? self::post_args( $request ) : self::screen_args( $request );

		if ( $args instanceof \WP_Error ) {
			return $args;
		}

		$estimate = Estimator::estimate( $args );
		$error    = Scalar::str( $estimate['first_error'] ?? '' );

		if ( '' !== $error ) {
			return new \WP_Error( 'perflocale_resync_not_estimated', $error );
		}

		// A run that creates translations warns while another plugin's translations are not imported.
		if ( '' !== $args['fill'] ) {
			$estimate['migration_warning'] = ResyncEntry::migration_warning();
		}

		return [
			'kind'     => $kind,
			'args'     => $args,
			'estimate' => $estimate,
		];
	}

	/**
	 * Whether a prepared per-post run starts without the estimate step, as the button decides it.
	 *
	 * @internal
	 * @param array<string, mixed> $prepared What prepare() returned.
	 * @phpstan-param array{kind: string, args: Args, estimate: array<string, mixed>} $prepared
	 * @return bool
	 */
	public static function starts_at_once( array $prepared ): bool {
		return '' === ResyncEntry::machine_refusal( $prepared['args'] ) && RunRequest::starts_at_once( $prepared['kind'], $prepared['estimate'] );
	}

	/**
	 * Why Start is refused: the screens' refusals, then `max_chars`; '' when it is not.
	 *
	 * @param array<string, mixed> $prepared What prepare() returned.
	 * @param array<string, mixed> $request  The request.
	 * @phpstan-param array{kind: string, args: Args, estimate: array<string, mixed>} $prepared
	 * @return string
	 */
	private static function refusal( array $prepared, array $request ): string {
		$refusal = self::screen_refusal( $prepared );

		return '' !== $refusal || ! isset( $request['max_chars'] ) ? $refusal : self::budget_refusal( $prepared['estimate'], max( 0, Scalar::int( $request['max_chars'] ) ) );
	}

	/**
	 * Why an estimate does not fit `max_chars`: approximate, stopped by a limit or an error, or more characters; '' when it fits.
	 *
	 * @param array<string, mixed> $e   The estimate.
	 * @param int                  $max The most characters allowed.
	 * @return string
	 */
	private static function budget_refusal( array $e, int $max ): string {
		// An "at least" size will do: the run is held to $max itself.
		$known = true === ( $e['complete'] ?? false ) || Estimator::BOUND_AT_LEAST === ( $e['bound'] ?? '' );

		if ( ! $known || '' !== Scalar::str( $e['stopped'] ?? '' ) || Scalar::int( $e['chars'] ?? 0 ) > $max ) {
			return sprintf(
				/* translators: 1: estimated characters, 2: the most characters the caller allows. */
				__( 'This run needs about %1$s characters, more than the %2$s allowed, or its estimate is not complete.', 'perflocale' ),
				number_format_i18n( Scalar::int( $e['chars'] ?? 0 ) ),
				number_format_i18n( $max )
			);
		}

		return '';
	}

	/**
	 * The refusal the estimate step shows (machine translation unavailable, monthly limit), or ''.
	 *
	 * @param array<string, mixed> $prepared What prepare() returned.
	 * @phpstan-param array{kind: string, args: Args, estimate: array<string, mixed>} $prepared
	 * @return string
	 */
	private static function screen_refusal( array $prepared ): string {
		$refusal = ResyncEntry::machine_refusal( $prepared['args'] );

		return '' !== $refusal ? $refusal : ResyncEntry::limit_refusal( $prepared['estimate'] );
	}

	/**
	 * The arguments of a per-post run, as ResyncEntry::handle_resync() builds them.
	 *
	 * @param array<string, mixed> $request The request.
	 * @return array<string, mixed>|\WP_Error
	 * @phpstan-return Args|\WP_Error
	 */
	private static function post_args( array $request ): array|\WP_Error {
		$post_id  = max( 0, Scalar::int( $request['post_id'] ?? 0 ) );
		$lang     = sanitize_key( Scalar::str( $request['language'] ?? 'all' ) );
		$resolved = ResyncEntry::resolve_post( $post_id, '' === $lang ? 'all' : $lang );

		if ( '' !== $resolved['error'] ) {
			return new \WP_Error( 'perflocale_resync_forbidden', $resolved['error'] );
		}

		if ( [] === $resolved['language_ids'] ) {
			return new \WP_Error(
				'perflocale_resync_nothing',
				$resolved['skipped'] > 0
					? __( 'Nothing was resynced: you may not edit any translation of this post.', 'perflocale' )
					: __( 'There is no translation to resync yet. Create the translation first.', 'perflocale' )
			);
		}

		return ContentResyncJob::normalize_args(
			[
				'mode'         => ContentResyncJob::MODE_SOURCES,
				'source_ids'   => [ $resolved['source_id'] ],
				'language_ids' => $resolved['language_ids'],
				'fill'         => '',
				'machine'      => ResyncEntry::machine(),
				'trigger'      => 'resync',
				'own_post'     => $post_id,
			]
		);
	}

	/**
	 * The arguments of an Update translations run, as ResyncEntry::translations_dialog() builds them.
	 *
	 * @param array<string, mixed> $request The request.
	 * @return array<string, mixed>|\WP_Error
	 * @phpstan-return Args|\WP_Error
	 */
	private static function screen_args( array $request ): array|\WP_Error {
		$ids = [];

		foreach ( \PerfLocale\Plugin::get_instance()->lang_repo()->get_active() as $language ) {
			$ids[ Scalar::str( Scalar::prop( $language, 'slug' ) ) ] = Scalar::int( Scalar::prop( $language, 'id' ) );
		}

		$langs = [];

		foreach ( Scalar::strings( is_array( $request['languages'] ?? null ) ? $request['languages'] : [] ) as $slug ) {
			$langs[] = $ids[ sanitize_key( $slug ) ] ?? 0;
		}

		$types    = array_map( static fn ( string $type ): string => sanitize_key( $type ), Scalar::strings( is_array( $request['post_types'] ?? null ) ? $request['post_types'] : [] ) );
		$langs    = ResyncEntry::target_languages( $langs );
		$types    = array_values( array_intersect( array_unique( $types ), ResyncLinks::scope_types() ) );
		$outdated = ! empty( $request['outdated'] );
		$missing  = ! empty( $request['missing'] );
		$record   = ! empty( $request['record_in_sync'] );
		$fill     = $missing ? ResyncEntry::fill_choice( Scalar::str( $request['fill'] ?? '' ) ) : '';
		$missing  = $missing && '' !== $fill;

		if ( [] === $langs || [] === $types || ( ! $outdated && ! $missing && ! $record ) ) {
			return new \WP_Error( 'perflocale_resync_invalid', __( 'Nothing to estimate: pick at least one language, one content type and what to update.', 'perflocale' ) );
		}

		return ContentResyncJob::normalize_args(
			[
				'mode'         => ContentResyncJob::MODE_QUERY,
				'language_ids' => $langs,
				'query'        => [
					'post_types'     => $types,
					'outdated'       => $outdated,
					'missing'        => $missing,
					'record_in_sync' => $record,
				],
				'fill'         => $fill,
				'machine'      => ResyncEntry::machine(),
				'trigger'      => 'resync_bulk',
			]
		);
	}
}
