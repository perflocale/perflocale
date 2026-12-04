<?php
/**
 * Missing-translation action on a term archive.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Router\LanguageRouter;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cold: loaded only on a term archive when the action is not show_default or the action filter is hooked.
 *
 * @since 1.0.8.1
 */
final class TermFallback {

	/**
	 * A linked term of a translatable taxonomy with no member in the URL's language gets the action.
	 *
	 * @param LanguageRouter  $router   Router.
	 * @param Settings        $settings Settings.
	 * @param PostQueryFilter $filter   Request URL helpers and the group links.
	 * @return void
	 */
	public static function handle( LanguageRouter $router, Settings $settings, PostQueryFilter $filter ): void {
		$term        = get_queried_object();
		$language_id = $router->get_current_language_id();

		if ( ! $term instanceof \WP_Term || $language_id === 0 || ! in_array( $term->taxonomy, $settings->get_translatable_taxonomies(), true ) ) {
			return;
		}

		// Same cache key the switcher, hreflang and term link read later in this request.
		$links = $filter->get_groups_repo()->get_translations( (int) $term->term_id, \PerfLocale\Enum\ObjectType::Term );

		if ( self::needs_action( $links, $language_id ) ) {
			self::apply( $term, $links, $router->get_current_slug(), $settings, $filter );
		}
	}

	/**
	 * Whether a term's group links lack the language. Unlinked terms ([]) are shared by every language: no action.
	 *
	 * @param array<mixed> $links       Group links.
	 * @param int          $language_id The URL's language.
	 * @return bool
	 */
	public static function needs_action( array $links, int $language_id ): bool {
		foreach ( $links as $link ) {
			if ( is_object( $link ) && isset( $link->language_id ) && is_numeric( $link->language_id ) && (int) $link->language_id === $language_id ) {
				return false;
			}
		}

		return $links !== [];
	}

	/**
	 * Apply the action: noindex, 404 or a hop to the term's own archive; show_default changes nothing.
	 *
	 * @param \WP_Term        $term   Queried term.
	 * @param array<mixed>    $links  Its group's links (language_id, language_slug, object_id).
	 * @param string          $slug   The URL's language.
	 * @param Settings        $settings Settings.
	 * @param PostQueryFilter $filter Request URL helpers.
	 * @return void
	 */
	public static function apply( \WP_Term $term, array $links, string $slug, Settings $settings, PostQueryFilter $filter ): void {
		$action = self::action( $term, $slug, $settings->get_missing_translation_action() );

		if ( $action === 'show_default_noindex' ) {
			require_once __DIR__ . '/../Frontend/FallbackResponse.php';
			\PerfLocale\Frontend\FallbackResponse::noindex();
		} elseif ( $action === 'show_404' ) {
			global $wp_query;

			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->set_404();
				status_header( 404 );
			}
		} elseif ( $action === 'redirect_default' ) {
			self::redirect( $term, $links, $slug, $filter );
		}
	}

	/**
	 * The action after `perflocale/fallback/action`, run with the term only when every callback can take one.
	 *
	 * @param \WP_Term $term    Queried term.
	 * @param string   $slug    The URL's language.
	 * @param string   $setting The setting.
	 * @return string
	 */
	public static function action( \WP_Term $term, string $slug, string $setting ): string {
		if ( ! has_filter( 'perflocale/fallback/action' ) || ! self::callbacks_take_term() ) {
			return $setting;
		}

		require_once __DIR__ . '/../Frontend/FallbackResponse.php';

		return \PerfLocale\Frontend\FallbackResponse::action( $term, $slug, $setting );
	}

	/**
	 * 302 to the term's own-language archive (its feed on a feed); pagination is dropped, as on singular pages.
	 *
	 * @param \WP_Term        $term   Queried term.
	 * @param array<mixed>    $links  Its group's links.
	 * @param string          $slug   The URL's language.
	 * @param PostQueryFilter $filter Request URL helpers.
	 * @return void
	 */
	private static function redirect( \WP_Term $term, array $links, string $slug, PostQueryFilter $filter ): void {
		$feed = get_query_var( 'feed' );
		$link = is_feed() ? get_term_feed_link( $term, $term->taxonomy, is_string( $feed ) && $feed !== 'feed' ? $feed : '' ) : get_term_link( $term );

		// Already there (a link into a language the router does not serve): no hop, the archive is shown.
		if ( ! is_string( $link ) || $link === '' || $filter->is_current_url( $link ) ) {
			return;
		}

		$to = '';

		foreach ( $links as $row ) {
			if ( is_object( $row ) && isset( $row->object_id, $row->language_slug ) && is_numeric( $row->object_id ) && (int) $row->object_id === (int) $term->term_id && is_string( $row->language_slug ) ) {
				$to = $row->language_slug;
			}
		}

		// Post ids 0: the status filter's ids name posts.
		\PerfLocale\Router\Redirect\Sender::to( $filter->with_passthrough_query( $link ), 302, 'missing_redirect_default', [ 'fb' => [ $slug, $to, 0, 0 ] ] );
	}

	/**
	 * Whether every `perflocale/fallback/action` callback with 2+ arguments types its second one to take a WP_Term.
	 * A callback typed for a WP_Post would fatal; an unreadable hook or callback keeps the setting.
	 *
	 * @return bool
	 */
	private static function callbacks_take_term(): bool {
		$filters = $GLOBALS['wp_filter'] ?? null;
		$hook    = is_array( $filters ) ? ( $filters['perflocale/fallback/action'] ?? null ) : null;

		if ( ! $hook instanceof \WP_Hook ) {
			return false;
		}

		foreach ( $hook->callbacks as $by_priority ) {
			foreach ( (array) $by_priority as $callback ) {
				$accepted = is_array( $callback ) ? ( $callback['accepted_args'] ?? 1 ) : 1;

				if ( ! is_array( $callback ) || ( is_numeric( $accepted ) && (int) $accepted < 2 ) ) {
					continue;
				}

				if ( ! is_callable( $callback['function'] ?? null ) ) {
					return false;
				}

				try {
					$params = ( new \ReflectionFunction( \Closure::fromCallable( $callback['function'] ) ) )->getParameters();
				} catch ( \ReflectionException $e ) {
					unset( $e );

					return false;
				}

				$param = $params[1] ?? ( isset( $params[0] ) && $params[0]->isVariadic() ? $params[0] : null );
				$type  = $param?->getType();

				if ( $type !== null && ! self::type_takes_term( $type ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Whether a declared type accepts a WP_Term.
	 *
	 * @param \ReflectionType $type Declared type.
	 * @return bool
	 */
	private static function type_takes_term( \ReflectionType $type ): bool {
		if ( $type instanceof \ReflectionNamedType ) {
			return in_array( $type->getName(), [ 'mixed', 'object' ], true ) || is_a( \WP_Term::class, $type->getName(), true );
		}

		if ( $type instanceof \ReflectionUnionType ) {
			foreach ( $type->getTypes() as $member ) {
				if ( self::type_takes_term( $member ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
