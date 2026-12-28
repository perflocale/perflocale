<?php
/**
 * Keeps a long machine-translation run from leaving translations in a language deleted or deactivated while it ran.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Repository\TranslationGroupRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Plugin;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used by the per-pair loops of BulkTranslateJob (and SiteTranslateJob) and `wp perflocale translate`.
 *
 * Call checkpoint() before each pair, written() after each insert, settle() to remove what a deleted language left:
 * docs-ai/11-code-rationale.md, "TargetLanguageGuard: checkpoint and settle".
 */
final class TargetLanguageGuard {

	/**
	 * Pairs a long run handles between two settle() calls at most.
	 */
	public const SETTLE_EVERY = 500;

	/**
	 * Translations written since the last settle(): post id => [language id, the row's stamp as written ('' unread)].
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $pending = [];

	/**
	 * A change another process made was found outside checkpoint(); the next checkpoint() reports it.
	 *
	 * @var bool
	 */
	private bool $missed = false;

	/**
	 * Bring the process up to date before a pair; true when another process changed cached data (re-resolve the target).
	 *
	 * @return bool
	 */
	public function checkpoint(): bool {
		$changed = CacheManager::refresh_if_changed();

		if ( $this->missed ) {
			$this->missed = false;

			return true;
		}

		return $changed;
	}

	/**
	 * Note a change another process made, found while the run dropped its runtime caches: the next checkpoint() returns true.
	 *
	 * @return void
	 */
	public function changed_elsewhere(): void {
		$this->missed = true;
	}

	/**
	 * The language when it exists and is active, from the checkpointed language cache; null otherwise.
	 *
	 * @param int $language_id Language id.
	 * @return object|null
	 */
	public function live_target( int $language_id ): ?object {
		$repo = Plugin::get_instance()->get( 'lang_repo' );

		if ( ! $repo instanceof LanguageRepository ) {
			return null;
		}

		$language = $repo->find( $language_id );

		return null !== $language && ! empty( get_object_vars( $language )['is_active'] ) ? $language : null;
	}

	/**
	 * The targets an MT run sends to (it skips inactive languages): $ids less those read as inactive; null when unread.
	 * Only a row read as inactive removes one, so a lost row can never shrink an estimate.
	 *
	 * @param list<int> $ids Positive, unique language ids.
	 * @return list<int>|null
	 */
	public static function sent_targets( array $ids ): ?array {
		global $wpdb;

		if ( [] === $ids ) {
			return [];
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- %d list from array_fill; table through %i.
		$rows = \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( "SELECT id FROM %i WHERE id IN ({$ph}) AND is_active = 0", array_merge( [ Schema::table( 'languages' ) ], $ids ) ) );

		if ( null === $rows ) {
			return null;
		}

		$off = array_map( static fn( array $row ): int => \PerfLocale\Util\Scalar::int( $row['id'] ?? 0 ), $rows );

		return array_values( array_diff( $ids, $off ) );
	}

	/**
	 * A language's slug ('' when it has none).
	 *
	 * @param object|null $language Language row.
	 * @return string
	 */
	public static function slug_of( ?object $language ): string {
		$slug = null === $language ? null : ( get_object_vars( $language )['slug'] ?? null );

		return is_string( $slug ) ? $slug : '';
	}

	/**
	 * A language's id (0 when it has none).
	 *
	 * @param object|null $language Language row.
	 * @return int
	 */
	public static function id_of( ?object $language ): int {
		$id = null === $language ? null : ( get_object_vars( $language )['id'] ?? null );

		return is_numeric( $id ) ? (int) $id : 0;
	}

	/**
	 * Record a translation this run just inserted (an updated one existed before the run and is never removed).
	 *
	 * @param int $post_id     The translation's post id.
	 * @param int $language_id Its language id.
	 * @return void
	 */
	public function written( int $post_id, int $language_id ): void {
		global $wpdb;

		if ( $post_id > 0 && $language_id > 0 ) {
			$this->pending[ $post_id ] = [ $language_id, $wpdb instanceof \wpdb ? self::stamp( $wpdb, $post_id ) ?? '' : '' ];
		}
	}

	/**
	 * Move to the trash every translation recorded since the last call whose language does not exist.
	 *
	 * Each follows proof re-read for that post: the row as this run wrote it, its link still to the gone language or
	 * absent, the language still gone; checked again right before the trash call. A failed step keeps the entry.
	 *
	 * @return array<int, int> The removed translations: post id => language id.
	 */
	public function settle(): array {
		if ( [] === $this->pending ) {
			return [];
		}

		global $wpdb;

		$group = Plugin::get_instance()->get( 'group_repo' );

		if ( ! $wpdb instanceof \wpdb || ! $group instanceof TranslationGroupRepository ) {
			return [];
		}

		$ids = array_values( array_unique( array_column( $this->pending, 0 ) ) );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The language rows as committed; one %d placeholder per id.
		$live = self::read_rows( $wpdb, $wpdb->prepare( "SELECT id FROM %i WHERE id IN ({$in})", Schema::table( 'languages' ), ...$ids ) );

		if ( null === $live ) {
			return [];
		}

		$live = array_map( static fn( array $row ): int => is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0, $live );

		$removed = [];

		foreach ( $this->pending as $post_id => [ $language_id, $stamp ] ) {
			$seen  = '';
			$proof = in_array( $language_id, $live, true ) ? 'keep' : self::proof( $wpdb, $post_id, $language_id, $stamp, $seen );

			if ( null === $proof ) {
				continue;
			}

			if ( 'keep' !== $proof ) {
				// The row as the proof read it (text included: an edit in the same second keeps the time), now unlinked.
				$again = null;
				$check = null;
				$still = static function () use ( $wpdb, $post_id, $language_id, $stamp, $seen, &$again, &$check ): bool {
					$check = self::proof( $wpdb, $post_id, $language_id, $stamp, $again );

					return 'unlinked' === $check && $again === $seen;
				};

				if ( self::trash( $post_id, 'linked' === $proof, $still ) ) {
					$removed[ $post_id ] = $language_id;
				} elseif ( null === $check || ( 'unlinked' === $check && $again === $seen ) ) {
					// A failed read, unlink or trash call is tried again; a re-check that read a change keeps the post.
					continue;
				}
			}

			unset( $this->pending[ $post_id ] );
		}

		return $removed;
	}

	/**
	 * Move a translation a run inserted to the trash (core deletes it at once when EMPTY_TRASH_DAYS is 0): unlinked first,
	 * so a later run can create it again, and only while $still holds right before the call.
	 *
	 * @param int              $post_id Post id.
	 * @param bool             $linked  Unlink it first.
	 * @param callable(): bool $still   The re-check.
	 * @return bool
	 */
	public static function trash( int $post_id, bool $linked, callable $still ): bool {
		$group = $linked ? Plugin::get_instance()->get( 'group_repo' ) : null;

		if ( $linked && ( ! $group instanceof TranslationGroupRepository || ! $group->unlink_by_object_id( $post_id ) ) ) {
			return false;
		}

		return $still() && wp_trash_post( $post_id ) instanceof \WP_Post;
	}

	/**
	 * What one recorded translation's rows prove now: 'keep' (not ours, gone, relinked or language back), 'linked' or
	 * 'unlinked' (remove it, unlinking first when linked), null when a read failed.
	 *
	 * @param \wpdb       $wpdb        Database.
	 * @param int         $post_id     Post id.
	 * @param int         $language_id The gone language's id.
	 * @param string      $stamp       The row's stamp as written ('' unread).
	 * @param string|null $seen        Set to the row's stamp with its text hash as read now.
	 * @return 'keep'|'linked'|'unlinked'|null
	 */
	private static function proof( \wpdb $wpdb, int $post_id, int $language_id, string $stamp, ?string &$seen = null ): ?string {
		if ( '' === $stamp ) {
			return 'keep';
		}

		$now = self::stamp( $wpdb, $post_id, true );

		if ( null === $now ) {
			return null;
		}

		$seen = $now;

		// The hash is 64 characters after a "|".
		if ( '' === $now || substr( $now, 0, -65 ) !== $stamp ) {
			return 'keep';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The links as committed.
		$links = self::read_rows( $wpdb, $wpdb->prepare( "SELECT object_id, language_id FROM %i WHERE type = 'post' AND object_id = %d", Schema::table( 'translation_links' ), $post_id ) );

		if ( null === $links ) {
			return null;
		}

		foreach ( $links as $link ) {
			if ( ! is_numeric( $link['language_id'] ?? null ) || (int) $link['language_id'] !== $language_id ) {
				return 'keep';
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The language row as committed.
		$language = self::read_rows( $wpdb, $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', Schema::table( 'languages' ), $language_id ) );

		if ( null === $language ) {
			return null;
		}

		if ( [] !== $language ) {
			return 'keep';
		}

		return [] === $links ? 'unlinked' : 'linked';
	}

	/**
	 * A post row's stamp past the object cache (modified time, status, type; with $text a hash of title, content and
	 * excerpt, read only on the delete path); '' when the post does not exist, null when the read failed.
	 *
	 * @param \wpdb $wpdb    Database.
	 * @param int   $post_id Post id.
	 * @param bool  $text    Add the text hash.
	 * @return string|null
	 */
	private static function stamp( \wpdb $wpdb, int $post_id, bool $text = false ): ?string {
		$rows = self::read_rows(
			$wpdb,
			$text
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row as committed, not the cached post.
				? $wpdb->prepare( 'SELECT ID, post_modified_gmt, post_status, post_type, post_title, post_content, post_excerpt FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row as committed, not the cached post.
				: $wpdb->prepare( 'SELECT ID, post_modified_gmt, post_status, post_type FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
		);

		if ( null === $rows ) {
			return null;
		}

		$row = $rows[0] ?? null;

		if ( null === $row ) {
			return '';
		}

		$str  = static fn( $v ): string => is_scalar( $v ) ? (string) $v : '';
		$base = implode( '|', array_map( $str, [ $row['post_modified_gmt'] ?? '', $row['post_status'] ?? '', $row['post_type'] ?? '' ] ) );

		return $text ? $base . '|' . StateHash::plain( $str( $row['post_title'] ?? '' ), $str( $row['post_content'] ?? '' ), $str( $row['post_excerpt'] ?? '' ) ) : $base;
	}

	/**
	 * The rows of a read through query(), or null when it failed: get_results() answers [] or a `query` filter's stale
	 * rows for a failed read; query() returns an int only on success.
	 *
	 * @param \wpdb       $wpdb Database.
	 * @param string|null $sql  The prepare() result.
	 * @return list<array<string, mixed>>|null
	 */
	private static function read_rows( \wpdb $wpdb, ?string $sql ): ?array {
		if ( ! is_string( $sql ) || '' === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() result.
		if ( ! is_int( $wpdb->query( $sql ) ) ) {
			return null;
		}

		$rows = [];

		foreach ( (array) $wpdb->last_result as $row ) {
			$fields = [];

			foreach ( (array) $row as $key => $value ) {
				$fields[ (string) $key ] = $value;
			}

			$rows[] = $fields;
		}

		return $rows;
	}

	/**
	 * The reason a pair failed when its language went away after its translation was written.
	 *
	 * @return string
	 */
	public static function reason(): string {
		return __( 'The target language was deleted while the translation ran; the translation made for it was removed.', 'perflocale' );
	}

	/**
	 * The reason a pair failed when its language had gone before the pair was translated.
	 *
	 * @return string
	 */
	public static function gone_reason(): string {
		return __( 'The target language was deleted or deactivated while the run went on; this pair was not translated.', 'perflocale' );
	}
}
