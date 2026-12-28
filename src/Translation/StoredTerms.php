<?php
/**
 * Term lists of form fields.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A form field's term list: the page's language plus the terms the field stores; a stored term left out is lost on save.
 *
 * Not in the classmap: the ACF add-on requires it when such a field is drawn.
 */
final class StoredTerms {

	/**
	 * Term query arguments that also list the stored terms.
	 *
	 * @param array<mixed> $args   get_terms() arguments.
	 * @param array<mixed> $stored Stored term ids; anything else is dropped.
	 * @return array<mixed>
	 */
	public static function keep( array $args, array $stored ): array {
		$ids = self::ids( $stored );

		if ( [] === $ids || ! empty( $args['perflocale_all_languages'] ) ) {
			return $args;
		}

		// TermQueryFilter leaves the query alone; own_language_or_stored() narrows it instead.
		$args['perflocale_all_languages'] = true;
		$args['perflocale_stored_terms']  = $ids;

		if ( ! has_filter( 'terms_clauses', [ self::class, 'own_language_or_stored' ] ) ) {
			add_filter( 'terms_clauses', [ self::class, 'own_language_or_stored' ], 10, 3 );
		}

		return $args;
	}

	/**
	 * `terms_clauses` for keep(): TermQueryFilter's own condition, or a stored term.
	 *
	 * @param mixed $clauses    SQL clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 * @return mixed
	 */
	public static function own_language_or_stored( mixed $clauses, mixed $taxonomies = [], mixed $args = [] ): mixed {
		$stored = is_array( $args ) && is_array( $args['perflocale_stored_terms'] ?? null ) ? self::ids( $args['perflocale_stored_terms'] ) : [];

		if ( ! is_array( $clauses ) || ! is_array( $args ) || [] === $stored ) {
			return $clauses;
		}

		unset( $args['perflocale_all_languages'] );

		/** @var \PerfLocale\Router\LanguageRouter $router */
		$router = \PerfLocale\Plugin::get_instance()->get( 'router' );
		/** @var \PerfLocale\Settings $settings */
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );

		/** @var array<string, string> $clauses */
		/** @var array<string, mixed> $args */
		$own = ( new TermQueryFilter( $router, $settings ) )->filter_terms_by_language(
			[
				'join'  => '',
				'where' => '',
			],
			array_values( array_filter( (array) $taxonomies, 'is_string' ) ),
			$args
		);

		if ( '' === $own['where'] ) {
			return $clauses;
		}

		$clauses['join']  = ( $clauses['join'] ?? '' ) . $own['join'];
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ( t.term_id IN (' . implode( ',', $stored ) . ') OR ( 1 = 1' . $own['where'] . ' ) )';

		return $clauses;
	}

	/**
	 * The whole numbers above 0 in a list, once each.
	 *
	 * @param array<mixed> $values Values.
	 * @return list<int>
	 */
	private static function ids( array $values ): array {
		$ids = [];

		foreach ( $values as $value ) {
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$ids[ (int) $value ] = (int) $value;
			}
		}

		return array_values( $ids );
	}
}
