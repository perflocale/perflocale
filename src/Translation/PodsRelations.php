<?php
/**
 * Pods relationship and file fields of a post, for the copy to a new translation and for Sync Fields.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pods keeps relations in its own table, and saving one side of a two-way field also writes the other side: with a
 * limited reverse field the related item leaves the original. Such a field is never written; the rest are written for
 * the translation alone. Runs with the Pods add-on off too. Cold: PSR-4 fallback, copy and sync writes only.
 */
final class PodsRelations {

	/** Copy step of a two-way field whose reverse field is limited. */
	public const LIMITED = 'limited_relations';

	/** Copy step of a field that could not be read or written for sure. */
	public const UNREAD = 'unread_relations';

	/** Pods field types that store relations as meta (its other relation types are core's own columns). */
	private const TYPES = [ 'pick', 'file', 'avatar' ];

	/**
	 * The post's relation fields by name: 'step' is '' for a field that may be written, else why it never is.
	 *
	 * @param int               $post_id Post.
	 * @param array<int, mixed> $keys    Meta keys the post holds: `_pods_<name>` names a field when Pods answers no settings.
	 * @return array<string, array{step: string, two_way: bool, pod: object|null, field: object|null}>
	 */
	public static function of( int $post_id, array $keys ): array {
		if ( ! defined( 'PODS_VERSION' ) && ! function_exists( 'pods' ) ) {
			return [];
		}

		try {
			$pod    = self::config( $post_id );
			$fields = null !== $pod && is_callable( [ $pod, 'get_fields' ] ) ? $pod->get_fields() : null;
		} catch ( \Throwable $e ) {
			unset( $e );
			$pod    = null;
			$fields = null;
		}

		$out = [];

		if ( null === $pod || ! is_array( $fields ) ) {
			foreach ( $keys as $key ) {
				if ( is_string( $key ) && str_starts_with( $key, '_pods_' ) && '_pods_' !== $key ) {
					$out[ substr( $key, 6 ) ] = [
						'step'    => self::UNREAD,
						'two_way' => false,
						'pod'     => null,
						'field'   => null,
					];
				}
			}

			return $out;
		}

		foreach ( $fields as $field ) {
			if ( ! is_object( $field ) || ! is_callable( [ $field, 'get_arg' ] ) ) {
				continue;
			}

			$name = $field->get_arg( 'name' );

			if ( ! is_string( $name ) || '' === $name || ! in_array( $field->get_arg( 'type' ), self::TYPES, true ) ) {
				continue;
			}

			try {
				// A list of fixed choices is a plain value, not a relation.
				if ( is_callable( [ $field, 'is_simple_relationship' ] ) && true === $field->is_simple_relationship() ) {
					continue;
				}

				$step = self::step( $field );
			} catch ( \Throwable $e ) {
				unset( $e );
				$step = self::UNREAD;
			}

			$out[ $name ] = [
				'step'    => $step,
				'two_way' => self::two_way( $field ),
				'pod'     => $pod,
				'field'   => $field,
			];
		}

		return $out;
	}

	/**
	 * Give a new translation the original's related items of one field, without touching any other post.
	 *
	 * @param int                                                                        $source_id Post copied from.
	 * @param int                                                                        $target_id New translation.
	 * @param string                                                                     $name      Field name.
	 * @param array{step: string, two_way: bool, pod: object|null, field: object|null} $relation  The field, from of().
	 * @param array<int, mixed>                                                          $rows      The original's stored meta values of the field.
	 * @return string '' when nothing is missing, else the copy step to report.
	 */
	public static function copy( int $source_id, int $target_id, string $name, array $relation, array $rows ): string {
		$stored = self::ids( $rows );
		$pod    = $relation['pod'];
		$field  = $relation['field'];

		// pods_error() may end a REST or debug request: here it throws.
		$throws = static fn(): string => 'exception';
		add_filter( 'pods_error_mode', $throws, PHP_INT_MAX );

		try {
			// Pods shows what its table holds; a translation made before 1.0.8.3 may hold the meta rows alone.
			$ids = null === $pod || null === $field ? $stored : ( self::related( $source_id, $pod, $field ) ?: $stored );

			if ( [] === $ids || '' !== $relation['step'] ) {
				return [] === $ids ? '' : $relation['step'];
			}

			if ( null === $pod || null === $field ) {
				return self::UNREAD;
			}

			require_once __DIR__ . '/MirrorRows.php';

			// A repeated copy keeps what the translation holds.
			$held = self::related( $target_id, $pod, $field );

			if ( [] !== $held || [] !== MirrorRows::rows( $target_id, $name ) ) {
				return $held === $ids ? '' : self::UNREAD;
			}

			pods_api()->save_relationships( $target_id, $ids, $pod, $field );

			return self::related( $target_id, $pod, $field ) === $ids ? '' : self::UNREAD;
		} catch ( \Throwable $e ) {
			unset( $e );

			return '' !== $relation['step'] ? $relation['step'] : self::UNREAD;
		} finally {
			remove_filter( 'pods_error_mode', $throws, PHP_INT_MAX );
		}
	}

	/**
	 * The relation fields among a pair's meta keys, for Sync Fields; a field's `_pods_` row is written with the field alone.
	 *
	 * @param int $source_id Saved post.
	 * @param int $target_id Sibling.
	 * @return array<string, array{step: string, two_way: bool, pod: object|null, field: object|null}>
	 */
	public static function for_sync( int $source_id, int $target_id ): array {
		$out = self::of( $source_id, array_keys( (array) get_post_meta( $source_id ) + (array) get_post_meta( $target_id ) ) );

		foreach ( array_keys( $out ) as $name ) {
			$out[ '_pods_' . $name ] = [
				'step'    => self::UNREAD,
				'two_way' => false,
				'pod'     => null,
				'field'   => null,
			];
		}

		return $out;
	}

	/**
	 * Give a sibling exactly the original's related items of a one-way or file field: gone items leave first, since
	 * save_relationships() keeps their table rows. A two-way field is not mirrored: an exact copy would write the related posts.
	 *
	 * @param int                                                                        $source_id The original.
	 * @param int                                                                        $target_id Sibling.
	 * @param string                                                                     $name      Field name.
	 * @param array{step: string, two_way: bool, pod: object|null, field: object|null} $relation  The field, from for_sync().
	 * @param bool                                                                       $dry_run   Decide only.
	 * @return bool Whether the sibling changed and reads back exact; with $dry_run, whether it would change or cannot be read.
	 */
	public static function mirror( int $source_id, int $target_id, string $name, array $relation, bool $dry_run = false ): bool {
		$pod   = $relation['pod'];
		$field = $relation['field'];

		if ( null === $pod || null === $field || '' !== $relation['step'] || $relation['two_way'] ) {
			return false;
		}

		require_once __DIR__ . '/MirrorRows.php';

		$throws = static fn(): string => 'exception';
		add_filter( 'pods_error_mode', $throws, PHP_INT_MAX );

		try {
			$rows = MirrorRows::rows( $source_id, $name );

			// Not read is not equal.
			if ( null === $rows ) {
				return $dry_run;
			}

			$ids   = self::related( $source_id, $pod, $field ) ?: self::ids( $rows );
			$held  = self::related( $target_id, $pod, $field );
			$exact = static function () use ( $target_id, $name, $pod, $field, $ids ): bool {
				$rows = pods_relationship_meta_storage_enabled( $field, $pod ) ? MirrorRows::rows( $target_id, $name ) : $ids;

				return null !== $rows && self::ids( $rows ) === $ids && self::related( $target_id, $pod, $field ) === $ids;
			};

			if ( $exact() ) {
				return false;
			}

			if ( $dry_run ) {
				return true;
			}

			$gone = array_values( array_diff( $held, $ids ) );

			if ( [] !== $gone ) {
				pods_api()->delete_relationships( $target_id, $gone, $pod, $field );
			}

			pods_api()->save_relationships( $target_id, $ids, $pod, $field );

			return $exact();
		} catch ( \Throwable $e ) {
			unset( $e );

			return $dry_run;
		} finally {
			remove_filter( 'pods_error_mode', $throws, PHP_INT_MAX );
		}
	}

	/**
	 * Turn Pods' own meta filters off for a write of plain rows: they replace the whole field on every added row.
	 *
	 * @return bool Whether this call turned them off (then rows_end() follows).
	 */
	public static function rows_begin(): bool {
		return ! pods_no_conflict_check( 'post' ) && pods_no_conflict_on( 'post' );
	}

	/**
	 * Turn them on again, in a finally, when rows_begin() answered true.
	 *
	 * @param int $post_id Post written.
	 * @return void
	 */
	public static function rows_end( int $post_id ): void {
		pods_no_conflict_off( 'post' );
		// Pods' own copy of the post's meta, which its saves drop.
		wp_cache_delete( $post_id, 'pods_post_meta' );
	}

	/**
	 * Whether a relation may be written: '' or the step that names why not.
	 *
	 * @param object $field Pods field.
	 * @return string
	 */
	private static function step( object $field ): string {
		if ( ! self::two_way( $field ) ) {
			return '';
		}

		$reverse = is_callable( [ $field, 'get_bidirectional_field' ] ) ? $field->get_bidirectional_field() : null;
		$limit   = is_object( $reverse ) && is_callable( [ $reverse, 'get_limit' ] ) ? $reverse->get_limit() : null;

		if ( ! is_numeric( $limit ) ) {
			return self::UNREAD;
		}

		return (int) $limit > 0 ? self::LIMITED : '';
	}

	/**
	 * Whether the field names a reverse field.
	 *
	 * @param object $field Pods field.
	 * @return bool
	 */
	private static function two_way( object $field ): bool {
		return is_callable( [ $field, 'get_arg' ] ) && ( $field->get_arg( 'sister_id' ) || $field->get_arg( 'sister_field' ) );
	}

	/**
	 * The Pods settings of the post's type, null when Pods has none or did not answer.
	 *
	 * @param int $post_id Post.
	 * @return object|null
	 */
	private static function config( int $post_id ): ?object {
		$type = get_post_type( $post_id );
		$pod  = is_string( $type ) && function_exists( 'pods_api' ) ? pods_api()->load_pod( [ 'name' => $type ] ) : null;

		return is_object( $pod ) && ! is_wp_error( $pod ) ? $pod : null;
	}

	/**
	 * The related items as Pods reads them.
	 *
	 * @param int    $post_id Post.
	 * @param object $pod     Pods settings.
	 * @param object $field   Pods field.
	 * @return array<int, int>
	 */
	private static function related( int $post_id, object $pod, object $field ): array {
		$id = static fn( object $of ): int => is_callable( [ $of, 'get_arg' ] ) ? \PerfLocale\Util\Scalar::int( $of->get_arg( 'id' ) ) : 0;

		return self::ids( (array) pods_api()->lookup_related_items( $id( $field ), $id( $pod ), $post_id, $field, $pod ) );
	}

	/**
	 * The item ids in a list, each once, in order.
	 *
	 * @param array<mixed> $values Values.
	 * @return array<int, int>
	 */
	private static function ids( array $values ): array {
		return array_values( array_unique( array_filter( array_map( static fn( mixed $value ): int => is_numeric( $value ) ? (int) $value : 0, $values ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
