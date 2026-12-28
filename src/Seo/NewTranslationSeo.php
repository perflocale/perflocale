<?php
/**
 * What a new translation takes of its source's SEO plugin settings.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Seo;

use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Translation\TermTranslationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The SEO add-ons' callbacks for a translation's creation; loaded on a creation only.
 *
 * A custom canonical or redirect names one address: copied, it would send visitors and search engines away from the
 * translation. A key listed in Sync Fields is copied, as each later save of the source does. A term's noindex is copied
 * once: a page kept out of search engines keeps its translation out until a person decides otherwise.
 */
final class NewTranslationSeo {

	/**
	 * Slim SEO canonicals this request copied from a source.
	 *
	 * @var array<int, mixed>
	 */
	private static array $slim_seo_copied = [];

	/**
	 * `perflocale/translation/excluded_meta_keys` for Yoast SEO.
	 *
	 * @param array<mixed> $keys Keys not copied.
	 * @return array<mixed>
	 */
	public static function exclude_yoast( array $keys ): array {
		return self::exclude( $keys, [ '_yoast_wpseo_canonical', '_yoast_wpseo_redirect' ] );
	}

	/**
	 * `perflocale/translation/excluded_meta_keys` for Rank Math.
	 *
	 * @param array<mixed> $keys Keys not copied.
	 * @return array<mixed>
	 */
	public static function exclude_rankmath( array $keys ): array {
		return self::exclude( $keys, [ 'rank_math_canonical_url' ] );
	}

	/**
	 * `perflocale/translation/excluded_meta_keys` for SEOPress.
	 *
	 * @param array<mixed> $keys Keys not copied.
	 * @return array<mixed>
	 */
	public static function exclude_seopress( array $keys ): array {
		return self::exclude(
			$keys,
			[
				'_seopress_robots_canonical',
				'_seopress_redirections_enabled',
				'_seopress_redirections_enabled_regex',
				'_seopress_redirections_logged_status',
				'_seopress_redirections_param',
				'_seopress_redirections_type',
				'_seopress_redirections_value',
			]
		);
	}

	/**
	 * `perflocale/translation/excluded_meta_keys` for The SEO Framework.
	 *
	 * @param array<mixed> $keys Keys not copied.
	 * @return array<mixed>
	 */
	public static function exclude_theseoframework( array $keys ): array {
		return self::exclude( $keys, [ '_genesis_canonical_uri', 'redirect' ] );
	}

	/**
	 * `perflocale/translation/excluded_meta_keys` for Slim SEO: excludes nothing (its fields share one array) and notes the
	 * canonical about to be copied.
	 *
	 * @param array<mixed> $keys      Keys not copied.
	 * @param mixed        $source_id Post the meta is copied from.
	 * @return array<mixed>
	 */
	public static function note_slim_seo_canonical( array $keys, $source_id = 0 ): array {
		$data = is_numeric( $source_id ) && [] !== self::exclude( [], [ 'slim_seo' ] ) ? get_post_meta( (int) $source_id, 'slim_seo', true ) : '';

		if ( is_array( $data ) && ! empty( $data['canonical'] ) ) {
			self::$slim_seo_copied[] = $data['canonical'];
		}

		return $keys;
	}

	/**
	 * `perflocale/translation/created` for Slim SEO: the copied canonical goes, every other field stays.
	 *
	 * @param mixed $new_id New object ID.
	 * @param mixed $type   'post' or 'term'.
	 * @return void
	 */
	public static function drop_slim_seo_canonical( $new_id, $type = '' ): void {
		if ( 'post' !== $type || ! is_numeric( $new_id ) || [] === self::$slim_seo_copied ) {
			return;
		}

		$data = get_post_meta( (int) $new_id, 'slim_seo', true );

		// Any other value is the translation's own: a stopped creation can be finished after a person edited it.
		if ( ! is_array( $data ) || ! in_array( $data['canonical'] ?? null, self::$slim_seo_copied, true ) ) {
			return;
		}

		unset( $data['canonical'] );

		if ( [] === $data ) {
			delete_post_meta( (int) $new_id, 'slim_seo' );
		} else {
			update_post_meta( (int) $new_id, 'slim_seo', Helper::deep_slash( $data ) );
		}
	}

	/**
	 * `perflocale/translation/created` for every SEO add-on: a copied primary category becomes its translation, and goes
	 * when the new post does not have the term.
	 *
	 * @param mixed $new_id New object ID.
	 * @param mixed $type   'post' or 'term'.
	 * @param mixed $slug   Target language slug.
	 * @return void
	 */
	public static function map_primary_terms( $new_id, $type = '', $slug = '' ): void {
		if ( 'post' !== $type || ! is_numeric( $new_id ) || ! is_string( $slug ) ) {
			return;
		}

		$meta = get_post_meta( (int) $new_id );
		$keys = '/^(?:_yoast_wpseo_primary_|rank_math_primary_|_primary_term_|_slim_seo_primary_term_|_seopress_robots_primary_cat$)/';

		foreach ( is_array( $meta ) ? array_map( 'strval', array_keys( $meta ) ) : [] as $key ) {
			if ( 1 !== preg_match( $keys, $key ) ) {
				continue;
			}

			$value = get_post_meta( (int) $new_id, $key, true );
			$term  = is_numeric( $value ) && $value > 0 ? get_term( (int) $value ) : null;

			// A term of a taxonomy that is not translated is shared by every language.
			if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, Plugin::get_instance()->settings()->get_translatable_taxonomies(), true ) ) {
				continue;
			}

			$manager ??= new TermTranslationManager( Plugin::get_instance()->cache() );
			$mapped    = $manager->get_translation_id( $term->term_id, $slug );

			if ( null !== $mapped && $mapped !== $term->term_id ) {
				update_post_meta( (int) $new_id, $key, (string) $mapped );
			} elseif ( null === $mapped && true !== is_object_in_term( (int) $new_id, $term->taxonomy, $term->term_id ) ) {
				delete_post_meta( (int) $new_id, $key );
			}
		}
	}

	/**
	 * `perflocale/translation/created` for SEOPress: the source term's noindex.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $type        'post' or 'term'.
	 * @param mixed $slug        Target language slug. Unused.
	 * @param mixed $source_id   Object the translation was created from.
	 * @param mixed $copied_from Object its content came from.
	 * @return void
	 */
	public static function term_noindex_seopress( $new_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		self::copy_term_noindex( $new_id, $type, $copied_from ?: $source_id, '_seopress_robots_index', 'yes' );
	}

	/**
	 * The same for Rank Math, which stores a list of robots values.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $type        'post' or 'term'.
	 * @param mixed $slug        Target language slug. Unused.
	 * @param mixed $source_id   Object the translation was created from.
	 * @param mixed $copied_from Object its content came from.
	 * @return void
	 */
	public static function term_noindex_rankmath( $new_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		self::copy_term_noindex( $new_id, $type, $copied_from ?: $source_id, 'rank_math_robots', [ 'noindex' ] );
	}

	/**
	 * The same for The SEO Framework, which stores all term fields in one array.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $type        'post' or 'term'.
	 * @param mixed $slug        Target language slug. Unused.
	 * @param mixed $source_id   Object the translation was created from.
	 * @param mixed $copied_from Object its content came from.
	 * @return void
	 */
	public static function term_noindex_theseoframework( $new_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		self::copy_term_noindex( $new_id, $type, $copied_from ?: $source_id, 'autodescription-term-settings', [ 'noindex' => 1 ] );
	}

	/**
	 * The same for Slim SEO, which stores all term fields in one array.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $type        'post' or 'term'.
	 * @param mixed $slug        Target language slug. Unused.
	 * @param mixed $source_id   Object the translation was created from.
	 * @param mixed $copied_from Object its content came from.
	 * @return void
	 */
	public static function term_noindex_slimseo( $new_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		self::copy_term_noindex( $new_id, $type, $copied_from ?: $source_id, 'slim_seo', [ 'noindex' => 1 ] );
	}

	/**
	 * The same for Yoast SEO, through its own API: one option holds every term, and pages read the robots of an index row.
	 *
	 * @param mixed $new_id      New object ID.
	 * @param mixed $type        'post' or 'term'.
	 * @param mixed $slug        Target language slug. Unused.
	 * @param mixed $source_id   Object the translation was created from.
	 * @param mixed $copied_from Object its content came from.
	 * @return void
	 */
	public static function term_noindex_yoast( $new_id, $type = '', $slug = '', $source_id = 0, $copied_from = 0 ): void {
		$source_id = $copied_from ?: $source_id;
		$term      = 'term' === $type && is_numeric( $new_id ) && is_numeric( $source_id ) ? get_term( (int) $new_id ) : null;

		if ( ! $term instanceof \WP_Term || 'noindex' !== self::host( [ 'WPSEO_Taxonomy_Meta', 'get_term_meta' ], (int) $source_id, $term->taxonomy, 'noindex' ) ) {
			return;
		}

		$own = self::host( [ 'WPSEO_Taxonomy_Meta', 'get_term_meta' ], $term->term_id, $term->taxonomy );

		if ( ! is_array( $own ) || 'default' !== ( $own['wpseo_noindex'] ?? 'default' ) ) {
			return;
		}

		self::host( [ 'WPSEO_Taxonomy_Meta', 'set_values' ], $term->term_id, $term->taxonomy, [ 'wpseo_noindex' => 'noindex' ] + $own );

		// Yoast built the index row when the term was inserted, before this value.
		$yoast   = self::host( 'YoastSEO' );
		$classes = is_object( $yoast ) && isset( $yoast->classes ) ? $yoast->classes : null;

		self::host( [ self::host( [ $classes, 'get' ], 'Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher' ), 'build_indexable' ], $term->term_id );
	}

	/**
	 * Call an SEO plugin's function or method when it exists; null when it does not.
	 *
	 * @param string|array{0: mixed, 1: string} $callable Function, or class or object and method.
	 * @param mixed                             ...$args  Arguments.
	 * @return mixed
	 */
	private static function host( string|array $callable, mixed ...$args ): mixed {
		return is_callable( $callable ) ? call_user_func_array( $callable, $args ) : null;
	}

	/**
	 * Store the noindex on a new term translation that has no value of its own, when its source term has it.
	 *
	 * @param mixed                                $new_id    New object ID.
	 * @param mixed                                $type      'post' or 'term'.
	 * @param mixed                                $source_id Source object ID.
	 * @param string                               $key       Term meta key of the SEO plugin.
	 * @param string|array<int|string, int|string> $noindex   What the plugin stores for noindex alone.
	 * @return void
	 */
	private static function copy_term_noindex( mixed $new_id, mixed $type, mixed $source_id, string $key, string|array $noindex ): void {
		if ( 'term' !== $type || ! is_numeric( $new_id ) || ! is_numeric( $source_id ) || ! empty( get_term_meta( (int) $new_id, $key, true ) ) ) {
			return;
		}

		$source = get_term_meta( (int) $source_id, $key, true );

		// Rank Math lists the values; in an array of named fields the word may be a title.
		if ( [ 'noindex' ] === $noindex ) {
			$is_set = is_array( $source ) && in_array( 'noindex', $source, true );
		} else {
			$is_set = is_array( $source ) ? is_scalar( $source['noindex'] ?? null ) && 1 === (int) $source['noindex'] : $source === $noindex;
		}

		if ( $is_set ) {
			update_term_meta( (int) $new_id, $key, $noindex );
		}
	}

	/**
	 * Add keys to the excluded ones, except those Sync Fields lists.
	 *
	 * @param array<mixed>       $excluded Keys not copied.
	 * @param array<int, string> $keys     Keys to add.
	 * @return array<mixed>
	 */
	private static function exclude( array $excluded, array $keys ): array {
		return array_merge( $excluded, array_diff( $keys, \PerfLocale\Util\Scalar::strings( Plugin::get_instance()->settings()->get( 'sync_fields', [] ) ) ) );
	}
}
