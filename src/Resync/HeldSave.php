<?php
/**
 * The proof that a person saved a translation while an update of it was held.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Automation\ChangeService;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Translation\ContentSync;
use PerfLocale\Translation\SaveScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stored at the save, the only moment that knows the person: the saved text's hash in the held row's summary. A bulk Keep
 * needs it to equal the live text's, so a later write by code ends the proof. Loaded only by a person's save and by a Keep.
 *
 * @since 1.0.8.3
 */
final class HeldSave {

	/** Summary key of a held post update: the hash of the translation text a person last saved. */
	public const KEY = 'person_saved';

	/**
	 * `post_updated` of a post ContentSync::is_person_editing(): note the save in its held update, when the request sent the
	 * content. Not an autosave, nor a save ReSync, machine translation or a copy update makes. Not noted = left for review.
	 *
	 * @param \WP_Post $post The post after the save.
	 * @return void
	 */
	public static function note( \WP_Post $post ): void {
		$id = (int) $post->ID;

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ( class_exists( ChangeService::class, false ) && ChangeService::is_writing_post( $id ) )
			|| ( class_exists( SaveScope::class, false ) && SaveScope::claimed( $id ) )
			|| ! Store::available()
			|| ! ContentSync::take_person_content( $id ) ) {
			return;
		}

		$repo = new PendingChangeRepository();
		$hash = Store::content_hash( $post->post_title, $post->post_content, $post->post_excerpt );

		foreach ( $repo->pending_post_summaries( $id ) as $row => $stored ) {
			$summary = PendingChangeRepository::decode_strict( $stored );

			if ( null === $summary || [] === $summary || $hash === ( $summary[ self::KEY ] ?? null ) ) {
				continue;
			}

			$summary[ self::KEY ] = $hash;
			$repo->replace_pending_summary( $row, $stored, $summary );
		}
	}

	/**
	 * Whether a held row's summary proves that a person saved this text.
	 *
	 * @param array<mixed> $summary The decoded summary.
	 * @param string       $live    The translation's text hash now.
	 * @return bool
	 */
	public static function proves( array $summary, string $live ): bool {
		return '' !== $live && $live === ( $summary[ self::KEY ] ?? null );
	}
}
