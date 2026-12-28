<?php
/**
 * Starting points taken at a source save while the switch-on run is still on its way.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Enum\ObjectType;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooked on `pre_post_update` only while RUNNING_OPTION is set: while that run is on its way, before a source's text
 * changes, its translations with no state row are recorded against the source as it still is (the record-only pair run,
 * its proof and rights), so the run that has not reached them yet loses nothing. Never fails the save.
 *
 * @since 1.0.8.3
 */
final class StartNet {

	/** Autoloaded: the job id of the switch-on run while it is on its way; its end deletes it, a failed() end keeps it (StartPoints::after_run()). */
	public const RUNNING_OPTION = 'perflocale_resync_start_running';

	/** Job statuses of a run still on its way. */
	public const ACTIVE = [ 'queued', 'running', 'paused' ];

	/**
	 * `pre_post_update`: the post row is still the one before this save.
	 *
	 * @param mixed $post_id The post (a core hook may pass a numeric string).
	 * @param mixed $data    The new row (unslashed).
	 * @return void
	 */
	public static function before_save( mixed $post_id, mixed $data ): void {
		$id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $id <= 0 ) {
			return;
		}
		try {
			self::record( $id, is_array( $data ) ? $data : [] );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * The pairs of a changed source that have no state row yet.
	 *
	 * @param int          $post_id The post.
	 * @param array<mixed> $data    The new row.
	 * @return void
	 */
	private static function record( int $post_id, array $data ): void {
		$post   = get_post( $post_id );
		$plugin = \PerfLocale\Plugin::get_instance();

		// The cheap checks first: most updates (menus, media, other types) stop here without a read.
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $plugin->settings()->get_translatable_post_types(), true ) || ! ResyncSwitch::on() ) {
			return;
		}

		// Only a change the detector flags (title, content, excerpt).
		$new = StateHash::post( Scalar::str( $data['post_title'] ?? $post->post_title ), Scalar::str( $data['post_content'] ?? $post->post_content ), Scalar::str( $data['post_excerpt'] ?? $post->post_excerpt ) );

		if ( StateHash::post( $post->post_title, $post->post_content, $post->post_excerpt ) === $new ) {
			return;
		}

		$job   = Scalar::str( get_option( self::RUNNING_OPTION, '' ) );
		$state = '' === $job ? null : \PerfLocale\Background\JobState::get( $job );

		// Only a run on its way is netted; a failed read nets nothing.
		if ( ! is_array( $state ) || ! in_array( $state['status'] ?? '', self::ACTIVE, true ) ) {
			return;
		}

		// This save may delete the revision a base of 1.0.8.2 stands on.
		SyncRecorder::fill_bases( $post );

		$default = Scalar::int( Scalar::prop( $plugin->lang_repo()->get_default(), 'id' ) );
		$pairs   = [];

		foreach ( $plugin->group_repo()->get_translations( $post_id, ObjectType::Post ) as $link ) {
			$object   = Scalar::int( Scalar::prop( $link, 'object_id' ) );
			$language = Scalar::int( Scalar::prop( $link, 'language_id' ) );

			if ( $object === $post_id && $language !== $default ) {
				return;
			}

			if ( $object !== $post_id && $language > 0 && 'needs_update' !== Scalar::prop( $link, 'status' ) ) {
				$pairs[ $object ] = $language;
			}
		}

		$with = [] === $pairs ? [] : ( new \PerfLocale\Database\Repository\ResyncRepository() )->state_hashes_of( array_keys( $pairs ) );

		// A failed read records nothing: the run (or a revision) still covers the pair.
		if ( null === $with ) {
			return;
		}

		foreach ( array_diff_key( $pairs, $with ) as $language ) {
			PairRunner::run( $post_id, $language, new RunOptions( query_mode: true, trigger: 'resync_bulk', record_only: true ) );
		}
	}
}
