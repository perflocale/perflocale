<?php
/**
 * Content ReSync: rule 1.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Repository\ResyncRepository;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A translation a person edited since the last automatic write is held, never overwritten. Hash only: a live hash
 * other than the last automatic write's, an `edited` row, a newer update undone, or no applied row at all means a
 * person's text (REST, XLIFF, WP-CLI and Abilities edits count too), unless the state proves the text a machine write's ({@see Proof::grants()}).
 * Fields are judged per key by the engine.
 */
final class HumanEdit {

	/**
	 * The pure rule.
	 *
	 * @param array<string, mixed>|null $newest      The target's newest applied row (newest_applied_or_undone()), null when none.
	 * @param string                    $live_hash   The translation's live hash.
	 * @param bool                      $has_content Whether the translation has content (an empty one is never a person's edit).
	 * @param bool                      $grants      Whether the state proves the live text a machine write's.
	 * @return bool True when a person edited the translation since the last automatic write.
	 */
	public static function judge( ?array $newest, string $live_hash, bool $has_content, bool $grants = false ): bool {
		if ( ! $has_content ) {
			return false;
		}

		if ( null === $newest ) {
			return ! $grants;
		}

		if ( 'edited' === Scalar::str( $newest['reason'] ?? '' ) ) {
			return true;
		}

		// An Undo puts back the text an older write left: its hash matches, but the text is the person's choice.
		return ( ! empty( $newest['undone'] ) || Scalar::str( $newest['result_hash'] ?? '' ) !== $live_hash ) && ! $grants;
	}

	/**
	 * Whether a person edited a translation since the last automatic write. The state is read only when the change rows
	 * say so; a failed read of it proves nothing (edited).
	 *
	 * @param int                  $translation_id Translation id.
	 * @param int                  $language_id    Language id.
	 * @param array<string, mixed> $live           The live read (PostTarget::read()): `hash` and `post`.
	 * @return bool
	 */
	public static function since_last_automatic_write( int $translation_id, int $language_id, array $live ): bool {
		$newest = ( new PendingChangeRepository() )->newest_applied_or_undone( 'post', $translation_id, $language_id );
		$post   = $live['post'] ?? null;

		if ( ! self::since( $newest, $live ) ) {
			return false;
		}

		if ( ! $post instanceof \WP_Post ) {
			return true;
		}

		$row = ( new ResyncRepository() )->state_read( $translation_id );

		return ! is_array( $row )
			|| self::since( $newest, $live, OwnershipProof::grants( $row[0], $language_id, [ 'hash' => Scalar::str( $live['hash'] ?? '' ) ] + OwnershipProof::live( $post ) ) );
	}

	/**
	 * `post_updated` with a changed text while ReSync is on: a save that is not ReSync's, machine translation's or a copy
	 * update's takes the state's proof away, so a text put back later is a person's too.
	 *
	 * @param int $id The post.
	 * @return void
	 */
	public static function text_saved( int $id ): void {
		if ( ( class_exists( \PerfLocale\Automation\ChangeService::class, false ) && \PerfLocale\Automation\ChangeService::is_writing_post( $id ) )
			|| ( class_exists( \PerfLocale\Translation\SaveScope::class, false ) && \PerfLocale\Translation\SaveScope::claimed( $id ) )
			|| ! Store::available() ) {
			return;
		}

		$repo = new ResyncRepository();
		$row  = $repo->state_read( $id );
		$map  = is_array( $row ) ? OwnershipProof::plain_map( $row[0] ) : null;

		if ( null !== $map ) {
			$repo->replace_map( $id, Scalar::str( $row[0]['block_map'] ?? '' ), $map );
		}
	}

	/**
	 * Whether a person edited a translation since the last automatic write, on a newest row already read.
	 *
	 * @param array<string, int|string>|null $newest The newest applied row, narrow; null for none.
	 * @param array<string, mixed>           $live   The live read (PostTarget::read()): `hash` and `post`.
	 * @param bool                           $grants Whether the state proves the live text a machine write's.
	 * @return bool
	 */
	public static function since( ?array $newest, array $live, bool $grants = false ): bool {
		$post    = $live['post'] ?? null;
		$content = $post instanceof \WP_Post ? $post->post_content : Scalar::str( $live['content'] ?? '' );

		return self::judge( $newest, Scalar::str( $live['hash'] ?? '' ), '' !== $content, $grants );
	}
}
