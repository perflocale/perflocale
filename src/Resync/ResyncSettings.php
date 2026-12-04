<?php
/**
 * Typed reads of the Content ReSync settings.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Helper;
use PerfLocale\Settings;
use PerfLocale\Util\FilterReturn;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The resync_* settings as their callers read them; kept out of Settings, which every request loads.
 *
 * @since 1.0.8
 */
final class ResyncSettings {

	/** `resync_person_blocks`: hold updates of a person's edits on every run, once, or never (the source wins). */
	public const PERSON_BLOCKS_ALWAYS = 'always';
	public const PERSON_BLOCKS_ONCE   = 'once';
	public const PERSON_BLOCKS_NEVER  = 'never';

	/**
	 * The match threshold (a RunOptions::THRESHOLDS value, else 100).
	 *
	 * @param Settings $settings Settings.
	 * @return int
	 */
	public static function match_threshold( Settings $settings ): int {
		return self::match_threshold_choice( $settings->get( 'resync_match_threshold', 100 ) );
	}

	/**
	 * A stored or posted threshold as a RunOptions::THRESHOLDS value, else 100.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function match_threshold_choice( mixed $value ): int {
		$value = is_int( $value ) || ( is_string( $value ) && Helper::is_ascii_digits( $value ) ) ? (int) $value : 100;

		return in_array( $value, RunOptions::THRESHOLDS, true ) ? $value : 100;
	}

	/**
	 * A pair's thresholds after `perflocale/resync/match_threshold`; `meta` is per custom-field key, empty without a filter.
	 *
	 * @param int      $threshold       The run's threshold.
	 * @param int      $setting         The stored setting.
	 * @param \WP_Post $source          The source post.
	 * @param string   $source_language Source language slug.
	 * @param string   $target_language Target language slug.
	 * @param string[] $keys            The pair's custom-field keys.
	 * @return array{content: int, title: int, excerpt: int, meta: array<string, int>}
	 * @phpstan-param list<string> $keys
	 */
	public static function pair_thresholds( int $threshold, int $setting, \WP_Post $source, string $source_language, string $target_language, array $keys ): array {
		$out = [
			'content' => $threshold,
			'title'   => $threshold,
			'excerpt' => $threshold,
			'meta'    => [],
		];

		if ( ! has_filter( 'perflocale/resync/match_threshold' ) ) {
			return $out;
		}

		$context = [
			'post_id'         => $source->ID,
			'post_type'       => $source->post_type,
			'source_language' => $source_language,
			'target_language' => $target_language,
			'field'           => '',
			'kind'            => 'post_field',
			'setting'         => $setting,
		];

		foreach ( [ 'content', 'title', 'excerpt' ] as $field ) {
			$context['field'] = $field;
			$out[ $field ]    = self::filtered_threshold( $threshold, $context );
		}

		$context['kind'] = 'meta';

		foreach ( $keys as $key ) {
			$context['field']    = $key;
			$out['meta'][ $key ] = self::filtered_threshold( $threshold, $context );
		}

		return $out;
	}

	/**
	 * One field's threshold: the filter's int in 50..100, else $threshold (reported).
	 *
	 * @param int                  $threshold The run's threshold.
	 * @param array<string, mixed> $context   See pair_thresholds().
	 * @return int
	 */
	private static function filtered_threshold( int $threshold, array $context ): int {
		/**
		 * Filters the near-match threshold of one field in a Content ReSync run; 100 = exact matches only.
		 *
		 * @hook perflocale/resync/match_threshold
		 * @since 1.0.8.1
		 *
		 * @param int                  $threshold The run's threshold (the setting: 100, 95, 90, 85 or 80); return 50 to 100.
		 * @param array<string, mixed> $context   post_id (source), post_type, source_language, target_language (slugs),
		 *                                        field (`content`, `title`, `excerpt` or a custom-field key),
		 *                                        kind (`post_field` for those three, `meta` for a custom field), setting.
		 */
		/**
		 * A callback may return anything; only an int in 50..100 is taken.
		 *
		 * @var mixed $filtered
		 */
		$filtered = apply_filters( 'perflocale/resync/match_threshold', $threshold, $context );

		return is_int( $filtered ) && $filtered >= 50 && $filtered <= 100 ? $filtered : FilterReturn::rejected( 'perflocale/resync/match_threshold', $filtered, $threshold );
	}

	/**
	 * Whether a run keeps the translation's own exceptions (on unless set false).
	 *
	 * @param Settings $settings Settings.
	 * @return bool
	 */
	public static function keep_exceptions( Settings $settings ): bool {
		return false !== $settings->get( 'resync_keep_exceptions', true );
	}

	/**
	 * What fills changed parts: 'source' or 'machine'.
	 *
	 * @param Settings $settings Settings.
	 * @return string
	 */
	public static function changed_parts( Settings $settings ): string {
		return self::changed_parts_choice( $settings->get( 'resync_changed_parts', 'source' ), true );
	}

	/**
	 * A stored or posted changed-parts value; 'machine' only where machine translation is offered.
	 *
	 * @param mixed $value      Value.
	 * @param bool  $mt_offered Whether machine translation is offered.
	 * @return string
	 */
	public static function changed_parts_choice( mixed $value, bool $mt_offered ): string {
		return $mt_offered && 'machine' === $value ? 'machine' : 'source';
	}

	/**
	 * When updates of a person's edits are held: PERSON_BLOCKS_ALWAYS, PERSON_BLOCKS_ONCE or PERSON_BLOCKS_NEVER.
	 *
	 * @param Settings $settings Settings.
	 * @return string
	 */
	public static function person_blocks( Settings $settings ): string {
		return self::person_blocks_choice( $settings->get( 'resync_person_blocks', self::PERSON_BLOCKS_ALWAYS ) );
	}

	/**
	 * A stored or posted person-blocks value; anything else is PERSON_BLOCKS_ALWAYS.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function person_blocks_choice( mixed $value ): string {
		return in_array( $value, [ self::PERSON_BLOCKS_ONCE, self::PERSON_BLOCKS_NEVER ], true ) ? (string) $value : self::PERSON_BLOCKS_ALWAYS;
	}
}
