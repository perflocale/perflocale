<?php
/**
 * PerfLocale Bricks addon: templates and popups per language.
 *
 * Loaded when Bricks looks up its templates (every Bricks request).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bricks' template lookups per language. Fallback rule and cache keys: docs-ai/11-code-rationale.md, "PerfLocaleBricks: templates per language".
 */
final class PerfLocaleBricksTemplates {

	/**
	 * Query var marking a Bricks template lookup: [ current language id, default language id ].
	 */
	public const QUERY_VAR = 'perflocale_bricks_templates';

	/**
	 * The one instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether this request is one of Bricks' own renders outside a page (REST load more, AJAX popups, query results, a
	 * form submission).
	 *
	 * @var bool
	 */
	private bool $bricks_rest = false;

	/**
	 * The one instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Narrow Bricks' list of all templates (headers, footers, bodies, popups) to the current language.
	 *
	 * Bricks runs it with suppress_filters (no WP_Query clause filter); unsuppressed as with Bricks' WPML integration.
	 *
	 * @param mixed $args get_posts() arguments.
	 * @return mixed
	 */
	public function all_templates_args( $args ) {
		$scope = $this->scope();

		if ( ! is_array( $args ) || null === $scope ) {
			return $args;
		}

		$args['suppress_filters'] = false;

		return $this->mark( $args, $scope );
	}

	/**
	 * Narrow a get_templates_query() lookup of published templates (WooCommerce templates, element lookups).
	 *
	 * @param mixed $args WP_Query arguments.
	 * @return mixed
	 */
	public function templates_query_vars( $args ) {
		$scope = $this->scope();

		if ( ! is_array( $args ) || null === $scope || 'publish' !== ( $args['post_status'] ?? '' ) ) {
			return $args;
		}

		return $this->mark( $args, $scope );
	}

	/**
	 * Language in the object-cache key of the all-templates list (Bricks keeps it for a day).
	 *
	 * @param mixed $key Bricks' key.
	 * @return mixed
	 */
	public function all_templates_cache_key( $key ) {
		return is_string( $key ) && null !== $this->scope() ? $key . $this->key_suffix() : $key;
	}

	/**
	 * Language in the object-cache key of a query loop (Bricks' "Cache query loops"): a copied loop keeps its element ID.
	 *
	 * @param mixed $key Bricks' key.
	 * @return mixed
	 */
	public function query_cache_key( $key ) {
		$id = $this->router_language_id();

		return is_string( $key ) && $id > 0 ? $key . '_pfl' . $id . self::all_mark() : $key;
	}

	/**
	 * Language in the object-cache key of a template query: any lookup PerfLocale scopes, including its own scoping.
	 *
	 * @param mixed $key Bricks' key.
	 * @return mixed
	 */
	public function templates_query_cache_key( $key ) {
		return is_string( $key ) && $this->router_language_id() > 0 ? $key . $this->key_suffix() : $key;
	}

	/**
	 * The language clause of a marked template lookup: current-language member, else the default-language member
	 * when the group has no published current-language one, else (no link) the template itself.
	 *
	 * @param mixed $clauses Query clauses.
	 * @param mixed $query   Query.
	 * @return mixed
	 */
	public function template_clauses( $clauses, $query ) {
		$scope = $query instanceof \WP_Query ? $query->get( self::QUERY_VAR ) : null;

		if ( ! is_array( $clauses ) || ! is_array( $scope ) || ! is_numeric( $scope[0] ?? null ) || ! is_numeric( $scope[1] ?? null ) ) {
			return $clauses;
		}

		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$links  = \PerfLocale\Database\Schema::table( 'translation_links' );
		$groups = \PerfLocale\Database\Schema::table( 'translation_groups' );
		$posts  = $wpdb->posts;

		[ $current, $default ] = [ (int) $scope[0], (int) $scope[1] ];

		// One link per post (object_lang is unique); the INNER JOIN on a post group keeps a term link with the same id out.
		$join = " LEFT JOIN ( {$links} AS plbt INNER JOIN {$groups} AS plbt_g ON plbt_g.id = plbt.group_id AND plbt_g.type = 'post' ) ON plbt.object_id = {$posts}.ID";

		if ( $current === $default ) {
			$where = $wpdb->prepare( ' AND ( plbt_g.id IS NULL OR plbt.language_id = %d )', $current );
		} else {
			$where = $wpdb->prepare(
				" AND ( plbt_g.id IS NULL OR plbt.language_id = %d OR ( plbt.language_id = %d AND NOT EXISTS ( SELECT 1 FROM %i AS plbt_s INNER JOIN %i AS plbt_p ON plbt_p.ID = plbt_s.object_id WHERE plbt_s.group_id = plbt.group_id AND plbt_s.language_id = %d AND plbt_p.post_type = %s AND plbt_p.post_status = 'publish' ) ) )",
				$current,
				$default,
				$links,
				$posts,
				$current,
				self::template_type()
			);
		}

		$clauses['join']  = ( is_string( $clauses['join'] ?? null ) ? $clauses['join'] : '' ) . $join;
		$clauses['where'] = ( is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '' ) . (string) $where;

		return $clauses;
	}

	/**
	 * [ current language id, default language id ] when Bricks' template lookups are narrowed, else null.
	 *
	 * Front-end pages and Bricks' own REST renders, with bricks_template translatable and translation groups present.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private function scope(): ?array {
		if ( ( is_admin() && ! $this->bricks_rest ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! $this->bricks_rest && ! self::is_bricks_rest_route() ) ) {
			return null;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) || ! $plugin->has( 'settings' ) || ! $plugin->has( 'group_repo' ) ) {
			return null;
		}

		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router = $plugin->get( 'router' );
		/**
		 * The settings service.
		 *
		 * @var \PerfLocale\Settings $settings
		 */
		$settings = $plugin->get( 'settings' );
		/**
		 * The translation group repository.
		 *
		 * @var \PerfLocale\Database\Repository\TranslationGroupRepository $groups
		 */
		$groups  = $plugin->get( 'group_repo' );
		$current = $router->get_current_language_id();
		$default = $router->get_default_language();
		$default = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		if ( $current <= 0 || $default <= 0 || ! in_array( self::template_type(), $settings->get_translatable_post_types(), true ) ) {
			return null;
		}

		return $groups->has_any_groups() ? [ $current, $default ] : null;
	}

	/**
	 * Mark a template lookup for template_clauses(); PerfLocale's own language scoping stays out of it.
	 *
	 * @param array<mixed>          $args  Query arguments.
	 * @param array{0: int, 1: int} $scope Language ids.
	 * @return array<mixed>
	 */
	private function mark( array $args, array $scope ): array {
		$args['perflocale_all_languages'] = true;
		$args[ self::QUERY_VAR ]          = $scope;

		if ( ! has_filter( 'posts_clauses', [ $this, 'template_clauses' ] ) ) {
			add_filter( 'posts_clauses', [ $this, 'template_clauses' ], 10, 2 );
		}

		return $args;
	}

	/**
	 * Cache-key suffix: the language and the generation every post link write bumps (link changes show at once).
	 *
	 * @return string
	 */
	private function key_suffix(): string {
		return '_pfl' . $this->router_language_id() . self::all_mark() . 'g' . \PerfLocale\Cache\CacheManager::l2_generation( 'perflocale_found_rows' );
	}

	/**
	 * Marks the key of a request whose lists hold every language (LanguageRouter::list_mark()).
	 *
	 * @return string
	 */
	private static function all_mark(): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		return $plugin->has( 'router' ) ? $plugin->router()->list_mark() : '';
	}

	/**
	 * The router's current language id (0: none).
	 *
	 * @return int
	 */
	private function router_language_id(): int {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return 0;
		}

		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router = $plugin->get( 'router' );

		return $router->get_current_language_id();
	}

	/**
	 * Whether the REST route is one of Bricks' (bricks/v1).
	 *
	 * @return bool
	 */
	private static function is_bricks_rest_route(): bool {
		$check = [ '\Bricks\Api', 'is_bricks_rest_request' ];

		return is_callable( $check ) && (bool) $check();
	}

	/**
	 * Bricks' template post type.
	 *
	 * @return string
	 */
	private static function template_type(): string {
		return PerfLocaleBricks::key( 'BRICKS_DB_TEMPLATE_SLUG', 'bricks_template' );
	}

	/**
	 * Mark this request as one of Bricks' own REST renders (load more, AJAX popups, query results).
	 *
	 * @return void
	 */
	public function bricks_rest(): void {
		$this->bricks_rest = true;
	}

	/**
	 * Whether this request needs PerfLocaleBricksTranslated: a non-default language, or a shown default prefix.
	 *
	 * @return bool
	 */
	public function translated(): bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) || ! $plugin->has( 'settings' ) ) {
			return false;
		}

		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router = $plugin->get( 'router' );
		/**
		 * The settings service.
		 *
		 * @var \PerfLocale\Settings $settings
		 */
		$settings = $plugin->get( 'settings' );

		return ! $router->is_default_language() || ( 'subdirectory' === $settings->get_url_mode() && ! $settings->hide_default_prefix() );
	}
}
