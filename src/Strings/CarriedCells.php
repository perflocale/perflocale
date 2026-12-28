<?php
/**
 * The cells a source-text change carries from one string to another.
 *
 * @package PerfLocale
 */

declare(strict_types=1);

namespace PerfLocale\Strings;

use PerfLocale\Database\Readback;
use PerfLocale\Database\Schema;
use PerfLocale\Util\Scalar;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the cells a moved or copied string carries (L-9268). Write-only: loaded by a carry, never by a
 * string lookup (rule 13).
 *
 * @since 1.0.8.2
 */
final class CarriedCells {

	/**
	 * A string's cells as stored; null when the read failed or did not run as sent (never "none").
	 *
	 * @param \wpdb                $db        Database.
	 * @param int                  $from      Source string.
	 * @param array<int, int>|null $languages Non-empty values of these languages only; null: every cell.
	 * @return list<array{0: int, 1: string, 2: string|null}>|null Language, value and extra_forms ('' kept apart from NULL).
	 */
	public static function read( \wpdb $db, int $from, ?array $languages ): ?array {
		$only = null === $languages ? '' : ' AND LENGTH( translation ) > 0 AND language_id IN (' . implode( ',', array_fill( 0, count( $languages ), '%d' ) ) . ')';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- A placeholder list only.
		$sql  = $db->prepare( "SELECT language_id, translation, extra_forms FROM %i WHERE string_id = %d{$only}", array_merge( [ Schema::table( 'string_translations' ), $from ], $languages ?? [] ) );
		$rows = Readback::select( $db, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return null;
		}

		$cells = [];

		foreach ( $rows as $row ) {
			$forms   = $row['extra_forms'] ?? null;
			$cells[] = [ Scalar::int( $row['language_id'] ?? 0 ), Scalar::str( $row['translation'] ?? '' ), null === $forms ? null : Scalar::str( $forms ) ];
		}

		return $cells;
	}

	/**
	 * The cells as UntrustedTranslation::carried() stores them under $original, before any write. A cell Placeholders
	 * refuses for $original is left out: not written, and in a move kept on its source.
	 *
	 * @param list<array{0: int, 1: string, 2: string|null}> $cells    As read().
	 * @param string                                         $original The destination's stored original.
	 * @param string                                         $domain   The destination's domain.
	 * @param string                                         $context  The destination's context.
	 * @param int                                            $to_id    The destination's id (0: not inserted yet).
	 * @return list<array{0: int, 1: string, 2: string|null, 3: string, 4: string|null}>|null Plus value and forms to store; null: forms cannot be encoded.
	 */
	public static function carry( array $cells, string $original, string $domain = '', string $context = '', int $to_id = 0 ): ?array {
		$trusted = UntrustedTranslation::trusted();
		$out     = [];
		require_once dirname( __DIR__ ) . '/Strings/Placeholders.php';

		foreach ( $cells as [ $lang, $value, $json ] ) {
			[ $new, $form ] = UntrustedTranslation::carried( $value, $json, $original, $trusted, $lang );

			if ( false === $form ) {
				return null;
			}

			// Not carried when the destination's sprintf() would throw on it (L-8970).
			$forms = null === $form ? null : json_decode( $form, true );

			if ( '' !== Placeholders::row_refusal( $domain, $context, $original, array_merge( [ $new ], Scalar::strings( $forms ) ), $lang, $to_id ) ) {
				continue;
			}

			$out[] = [ $lang, $value, $json, $new, $form ];
		}

		return $out;
	}

	/**
	 * Write the cells under $to as carry() gave them, one INSERT IGNORE each (an occupied
	 * destination cell wins); with $move each source cell is then deleted while it still holds the bytes read. No cell
	 * is ever rewritten, so no raw byte is written at any step.
	 *
	 * @param \wpdb                                                                     $db      Database.
	 * @param int                                                                       $from    Source string.
	 * @param int                                                                       $to      Destination string.
	 * @param list<array{0: int, 1: string, 2: string|null, 3: string, 4: string|null}> $cells   As carry().
	 * @param bool                                                                      $move    Delete each carried source cell (compare-and-set).
	 * @param string                                                                    $guarded ' AND <marker>' in the caller's own transaction, else ''.
	 * @return int Cells inserted, or -1 when a write failed or a source cell changed since the read.
	 */
	public static function write( \wpdb $db, int $from, int $to, array $cells, bool $move, string $guarded ): int {
		$table    = Schema::table( 'string_translations' );
		$inserted = 0;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Fixed fragments only.
		foreach ( $cells as [ $lang, $value, $json, $new, $form ] ) {
			// The marker needs a WHERE: in the own transaction the row is selected under it (a resend writes nothing).
			$row  = '%d, %d, %s, ' . ( null === $form ? 'NULL' : '%s' );
			$cell = '' === $guarded ? "VALUES ({$row})" : "SELECT {$row} FROM DUAL WHERE 1 = 1";
			$done = self::run( $db, $db->prepare( "INSERT IGNORE INTO %i (string_id, language_id, translation, extra_forms) {$cell}", array_merge( [ $table, $to, $lang, $new ], null === $form ? [] : [ $form ] ) ), $guarded );

			if ( false === $done ) {
				return -1;
			}

			$inserted += $done;

			if ( ! $move ) {
				continue;
			}

			// 0: the cell changed since the read (a newer save stays), or this statement was resent after it ran.
			$forms = null === $json ? 'extra_forms IS NULL' : 'CAST(extra_forms AS BINARY) = CAST(%s AS BINARY)';

			if ( 1 !== self::run( $db, $db->prepare( "DELETE FROM %i WHERE string_id = %d AND language_id = %d AND CAST(translation AS BINARY) = CAST(%s AS BINARY) AND {$forms}", array_merge( [ $table, $from, $lang, $value ], null === $json ? [] : [ $json ] ) ), $guarded ) ) {
				return -1;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return $inserted;
	}

	/**
	 * Run a prepared statement with the marker; one prepare() could not build is a failed query.
	 *
	 * @param \wpdb  $db      Database.
	 * @param mixed  $sql     The prepare() result.
	 * @param string $guarded The marker condition or ''.
	 * @return int|false Rows affected, or false.
	 */
	private static function run( \wpdb $db, mixed $sql, string $guarded ): int|false {
		if ( ! is_string( $sql ) || '' === $sql ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() result; $guarded a fixed text.
		$result = $db->query( $sql . $guarded );

		return is_int( $result ) ? $result : ( true === $result ? 0 : false );
	}
}
