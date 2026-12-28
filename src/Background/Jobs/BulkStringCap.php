<?php
/**
 * Bulk string machine translation: the per-dispatch cap.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The most strings one bulk string machine translation translates.
 *
 * Its own class so the Strings screen reads it without loading BulkStringTranslateJob.
 *
 * @internal Internal to PerfLocale; not a public API.
 */
final class BulkStringCap {

	/**
	 * 5000, through the `perflocale/mt/bulk_string_max_per_dispatch` filter; a value that is not a whole number of 1 or more
	 * keeps the default.
	 *
	 * @return int
	 */
	public static function max_per_dispatch(): int {
		/**
		 * Filter the most strings one bulk string translation dispatch touches. An Overwrite run with more is not started,
		 * except over a filter by status "Untranslated" or "Needs Update" and the only target language.
		 * A value that is not a whole number of 1 or more keeps the default.
		 *
		 * @hook perflocale/mt/bulk_string_max_per_dispatch
		 * @param int $max Default 5000.
		 */
		return \PerfLocale\Util\FilterCount::clamp( apply_filters( 'perflocale/mt/bulk_string_max_per_dispatch', 5000 ), 5000, false );
	}
}
