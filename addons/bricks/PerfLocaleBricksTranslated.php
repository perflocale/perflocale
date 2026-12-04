<?php
/**
 * PerfLocale Bricks addon: the REST base and IDs inside a copied tree, on translated requests.
 *
 * Loaded only on a Bricks request in a non-default language (or with the default prefix shown).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bricks' REST base and render-time ID mapping. See docs-ai/11-code-rationale.md, "PerfLocaleBricks: IDs at render, REST base".
 */
final class PerfLocaleBricksTranslated {

	/**
	 * Meta key of a menu item's mega-menu template (Bricks has no constant for it).
	 */
	private const MEGA_MENU_KEY = '_bricks_mega_menu_template_id';

	/**
	 * Meta key of a template's settings (display conditions among them).
	 */
	private const SETTINGS_KEY = '_bricks_template_settings';

	/**
	 * The one instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether the ID-mapping hooks are registered.
	 *
	 * @var bool
	 */
	private bool $mapping = false;

	/**
	 * Whether the mega-menu meta read is being mapped (re-entry guard).
	 *
	 * @var bool
	 */
	private bool $in_mega = false;

	/**
	 * Whether a template-settings read is being answered (re-entry guard).
	 *
	 * @var bool
	 */
	private bool $in_inherit = false;

	/**
	 * Whether the condition inheritance is registered.
	 *
	 * @var bool
	 */
	private bool $inheriting = false;

	/**
	 * Mapped ids by kind and id.
	 *
	 * @var array<string, int>
	 */
	private array $mapped = [];

	/**
	 * The post translation manager, made on first use.
	 *
	 * @var \PerfLocale\Translation\PostTranslationManager|null
	 */
	private ?\PerfLocale\Translation\PostTranslationManager $posts = null;

	/**
	 * The one instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * A front-end page request ('wp') in a translated language: the REST base and ID mapping.
	 *
	 * @return void
	 */
	public function on_page_request(): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( is_admin() || ! $plugin->has( 'router' ) || ! $plugin->has( 'settings' ) ) {
			return;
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
		$mode     = $settings->get_url_mode();

		// Query mode is left out: Bricks appends the endpoint to the base, after a ?lang= it would be lost.
		$prefixed = 'query' !== $mode && ( ! $router->is_default_language() || ( 'subdirectory' === $mode && ! $settings->hide_default_prefix() ) );

		if ( $prefixed && ! self::is_builder() ) {
			add_filter( 'rest_url', [ $this, 'localize_rest_url' ], 10, 3 );
		}

		// Not in the builder: its template-settings panel must show (and save) a translation's own conditions only.
		if ( ! self::is_builder() ) {
			$this->register_inheritance();
		}

		$this->register_mapping();
	}

	/**
	 * One of Bricks' own REST renders in a translated language: map IDs.
	 *
	 * @return void
	 */
	public function on_bricks_rest(): void {
		$this->register_inheritance();
		$this->register_mapping();
	}

	/**
	 * A Bricks form submission in a translated language: templates are found by their source's conditions.
	 *
	 * @return void
	 */
	public function on_form_request(): void {
		$this->register_inheritance();
	}

	/**
	 * A translated template's settings with its source's display conditions when it has none of its own.
	 *
	 * New translations get no copied conditions (PerfLocaleBricksWrites), so without PerfLocale only the source shows;
	 * with it, a translation is served where its source would be. Conditions a translator sets win.
	 *
	 * @param mixed $value     Short-circuit value.
	 * @param mixed $object_id Post id.
	 * @param mixed $meta_key  Meta key.
	 * @return mixed
	 */
	public function inherit_conditions( $value, $object_id, $meta_key ) {
		if ( self::SETTINGS_KEY !== $meta_key || null !== $value || $this->in_inherit || ! is_numeric( $object_id ) ) {
			return $value;
		}

		// Not memoised: a save in the same request changes the answer. Both reads come from WordPress' meta cache.
		$id               = (int) $object_id;
		$this->in_inherit = true;

		try {
			$own    = get_post_meta( $id, self::SETTINGS_KEY, true );
			$source = self::conditions_source( $id, $this->posts() );
			$from   = $source > 0 ? get_post_meta( $source, self::SETTINGS_KEY, true ) : null;
		} finally {
			$this->in_inherit = false;
		}

		$own_conditions = is_array( $own ) ? ( $own['templateConditions'] ?? null ) : null;
		$conditions     = is_array( $from ) ? ( $from['templateConditions'] ?? null ) : null;

		// Own conditions win; nothing to inherit: core reads the row as stored.
		if ( ( is_array( $own_conditions ) && [] !== $own_conditions ) || ! is_array( $conditions ) || [] === $conditions ) {
			return null;
		}

		$settings                       = is_array( $own ) ? $own : [];
		$settings['templateConditions'] = $conditions;

		// Core takes element 0 for a single read, the array otherwise.
		return [ $settings ];
	}

	/**
	 * The published default-language source of a translated Bricks template, or 0.
	 *
	 * @param int                                                 $id    Template id.
	 * @param \PerfLocale\Translation\PostTranslationManager|null $posts Translation manager.
	 * @return int
	 */
	private static function conditions_source( int $id, ?\PerfLocale\Translation\PostTranslationManager $posts ): int {
		$type = PerfLocaleBricks::key( 'BRICKS_DB_TEMPLATE_SLUG', 'bricks_template' );

		if ( null === $posts || $type !== get_post_type( $id ) ) {
			return 0;
		}

		$plugin = \PerfLocale\Plugin::get_instance();
		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router  = $plugin->get( 'router' );
		$default = $router->get_default_language();
		$slug    = is_object( $default ) && isset( $default->slug ) && is_string( $default->slug ) ? $default->slug : '';
		$source  = '' !== $slug ? (int) ( $posts->get_translations( $id )[ $slug ] ?? 0 ) : 0;

		return $source > 0 && $source !== $id && $type === get_post_type( $source ) && 'publish' === get_post_status( $source ) ? $source : 0;
	}

	/**
	 * Register the condition inheritance once, on a request in a non-default language.
	 *
	 * @return void
	 */
	private function register_inheritance(): void {
		if ( $this->inheriting || '' === $this->translated_slug() ) {
			return;
		}

		$this->inheriting = true;
		add_filter( 'get_post_metadata', [ $this, 'inherit_conditions' ], 10, 3 );
	}

	/**
	 * The post translation manager, made on first use.
	 *
	 * @return \PerfLocale\Translation\PostTranslationManager|null
	 */
	private function posts(): ?\PerfLocale\Translation\PostTranslationManager {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( null === $this->posts && $plugin->has( 'cache' ) && $plugin->has( 'settings' ) ) {
			/**
			 * The cache service.
			 *
			 * @var \PerfLocale\Cache\CacheManager $cache
			 */
			$cache = $plugin->get( 'cache' );
			/**
			 * The settings service.
			 *
			 * @var \PerfLocale\Settings $settings
			 */
			$settings    = $plugin->get( 'settings' );
			$this->posts = new \PerfLocale\Translation\PostTranslationManager( $cache, $settings );
		}

		return $this->posts;
	}

	/**
	 * Bricks' REST base (bricksData.restApiUrl) on the language's own URL, so load more, AJAX filters and AJAX
	 * popups answer in the page's language.
	 *
	 * @param mixed $url     REST URL.
	 * @param mixed $path    REST route.
	 * @param mixed $blog_id Blog the URL is for (null: current).
	 * @return mixed
	 */
	public function localize_rest_url( $url, $path = '', $blog_id = null ) {
		if ( ! is_string( $url ) || ! is_string( $path ) || ! str_starts_with( ltrim( $path, '/' ), 'bricks/v1' ) ) {
			return $url;
		}

		if ( is_numeric( $blog_id ) && (int) $blog_id > 0 && (int) $blog_id !== get_current_blog_id() ) {
			return $url;
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return $url;
		}

		/**
		 * The URL converter service.
		 *
		 * @var \PerfLocale\Router\UrlConverter $converter
		 */
		$converter = $plugin->get( 'url_converter' );

		return $converter->add_language_prefix( $url );
	}

	/**
	 * Popup IDs of an element's interactions, before Bricks writes them into data-interactions (its priority 10).
	 *
	 * Root attributes are set before `bricks/element/settings` runs, so the element's own settings are updated here.
	 *
	 * @param mixed $attributes Root attributes (unchanged).
	 * @param mixed $element    Bricks element.
	 * @return mixed
	 */
	public function map_interactions( $attributes, $element = null ) {
		if ( ! is_object( $element ) || ! isset( $element->settings ) || ! is_array( $element->settings ) ) {
			return $attributes;
		}

		$settings     = $element->settings;
		$interactions = $settings['_interactions'] ?? null;

		if ( ! is_array( $interactions ) ) {
			return $attributes;
		}

		foreach ( $interactions as $i => $interaction ) {
			if ( is_array( $interaction ) && 'popup' === ( $interaction['target'] ?? '' ) && isset( $interaction['templateId'] ) && is_numeric( $interaction['templateId'] ) ) {
				$interaction['templateId'] = self::same_type( $interaction['templateId'], $this->post_in_language( (int) $interaction['templateId'], true ) );
				$interactions[ $i ]        = $interaction;
			}
		}

		$settings['_interactions'] = $interactions;
		$element->settings         = $settings;

		return $attributes;
	}

	/**
	 * Point element settings at the current language's copies: internal links, the Template element, the mega menu.
	 *
	 * @param mixed $settings Element settings.
	 * @param mixed $element  Bricks element.
	 * @return mixed
	 */
	public function map_element_settings( $settings, $element = null ) {
		if ( ! is_array( $settings ) || [] === $settings ) {
			return $settings;
		}

		$name = is_object( $element ) && isset( $element->name ) && is_string( $element->name ) ? $element->name : '';

		if ( 'template' === $name && isset( $settings['template'] ) && is_numeric( $settings['template'] ) ) {
			$settings['template'] = self::same_type( $settings['template'], $this->post_in_language( (int) $settings['template'], true ) );
		}

		if ( 'nav-menu' === $name && ! empty( $settings['megaMenu'] ) && ! has_filter( 'get_post_metadata', [ $this, 'mega_menu_template' ] ) ) {
			add_filter( 'get_post_metadata', [ $this, 'mega_menu_template' ], 10, 3 );
		}

		return $this->map_links( $settings, 0 );
	}

	/**
	 * Term IDs of a posts query loop's taxonomy filters, in the current language.
	 *
	 * @param mixed $query_vars WP_Query vars Bricks built from the loop's settings.
	 * @return mixed
	 */
	public function map_query_terms( $query_vars ) {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars['tax_query'] ) || ! is_array( $query_vars['tax_query'] ) ) {
			return $query_vars;
		}

		$query_vars['tax_query'] = $this->map_tax_query( $query_vars['tax_query'], 0 ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Maps Bricks' own tax_query IDs, adds no clause.

		return $query_vars;
	}

	/**
	 * A menu item's mega-menu template, in the current language.
	 *
	 * @param mixed $value     Short-circuit value.
	 * @param mixed $object_id Menu item id.
	 * @param mixed $meta_key  Meta key.
	 * @return mixed
	 */
	public function mega_menu_template( $value, $object_id, $meta_key ) {
		if ( self::MEGA_MENU_KEY !== $meta_key || null !== $value || $this->in_mega || ! is_numeric( $object_id ) ) {
			return $value;
		}

		$this->in_mega = true;

		try {
			$stored = get_post_meta( (int) $object_id, self::MEGA_MENU_KEY, true );
		} finally {
			$this->in_mega = false;
		}

		if ( ! is_numeric( $stored ) || (int) $stored <= 0 ) {
			return $value;
		}

		// Core takes element 0 for a single read, the array otherwise.
		return [ self::same_type( $stored, $this->post_in_language( (int) $stored, true ) ) ];
	}

	/**
	 * Register the ID-mapping filters once, on a request in a non-default language (opt-out filter).
	 *
	 * @return void
	 */
	private function register_mapping(): void {
		if ( $this->mapping || '' === $this->translated_slug() ) {
			return;
		}

		/**
		 * Whether IDs inside a Bricks tree (internal links, Template element, popups, mega menu, loop terms) point at
		 * the current language's translation when one is published.
		 *
		 * @hook  perflocale/bricks/map_ids
		 * @since 1.0.8.1
		 *
		 * @param bool $map Map IDs (default true). False keeps every ID as stored.
		 */
		if ( ! (bool) apply_filters( 'perflocale/bricks/map_ids', true ) ) {
			return;
		}

		$this->mapping = true;
		add_filter( 'bricks/element/set_root_attributes', [ $this, 'map_interactions' ], 9, 2 );
		add_filter( 'bricks/element/settings', [ $this, 'map_element_settings' ], 10, 2 );
		add_filter( 'bricks/posts/query_vars', [ $this, 'map_query_terms' ], 10, 1 );
	}

	/**
	 * Links of type internal anywhere in the settings (repeater items too), depth-limited.
	 *
	 * @param array<mixed> $node  Settings or a part of them.
	 * @param int          $depth Depth.
	 * @return array<mixed>
	 */
	private function map_links( array $node, int $depth ): array {
		if ( isset( $node['postId'] ) && 'internal' === ( $node['type'] ?? '' ) && is_numeric( $node['postId'] ) ) {
			$node['postId'] = self::same_type( $node['postId'], $this->post_in_language( (int) $node['postId'], false ) );
		}

		if ( $depth >= 6 ) {
			return $node;
		}

		foreach ( $node as $k => $child ) {
			if ( is_array( $child ) && [] !== $child ) {
				$node[ $k ] = $this->map_links( $child, $depth + 1 );
			}
		}

		return $node;
	}

	/**
	 * Term IDs of tax_query clauses (field term_id), depth-limited for nested relations.
	 *
	 * @param array<mixed> $tax_query Clauses.
	 * @param int          $depth     Depth.
	 * @return array<mixed>
	 */
	private function map_tax_query( array $tax_query, int $depth ): array {
		$slug = $this->translated_slug();

		foreach ( $tax_query as $k => $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}

			if ( isset( $clause['taxonomy'], $clause['terms'] ) && is_string( $clause['taxonomy'] ) && is_array( $clause['terms'] ) && 'term_id' === ( $clause['field'] ?? 'term_id' ) ) {
				foreach ( $clause['terms'] as $t => $term_id ) {
					if ( is_numeric( $term_id ) && (int) $term_id > 0 ) {
						$clause['terms'][ $t ] = self::same_type( $term_id, $this->term_in_language( (int) $term_id, $slug ) );
					}
				}

				$tax_query[ $k ] = $clause;
			} elseif ( $depth < 4 ) {
				$tax_query[ $k ] = $this->map_tax_query( $clause, $depth + 1 );
			}
		}

		return $tax_query;
	}

	/**
	 * A post's published translation in the current language, else the post itself.
	 *
	 * @param int  $id       Post id.
	 * @param bool $template A Bricks template (published); else any publicly viewable post.
	 * @return int
	 */
	private function post_in_language( int $id, bool $template ): int {
		$slug = $this->translated_slug();
		$memo = $slug . ':' . ( $template ? 't' : 'p' ) . $id;

		if ( '' === $slug || $id <= 0 ) {
			return $id;
		}

		if ( isset( $this->mapped[ $memo ] ) ) {
			return $this->mapped[ $memo ];
		}

		$posts  = $this->posts();
		$target = null !== $posts ? $posts->get_translation_id( $id, $slug ) : null;
		$ok     = null !== $target && $target !== $id && ( $template
			? 'publish' === get_post_status( $target ) && PerfLocaleBricks::key( 'BRICKS_DB_TEMPLATE_SLUG', 'bricks_template' ) === get_post_type( $target )
			: is_post_publicly_viewable( $target ) );

		$this->mapped[ $memo ] = $ok ? (int) $target : $id;

		return $this->mapped[ $memo ];
	}

	/**
	 * A term's translation in a language, else the term itself.
	 *
	 * @param int    $id   Term id.
	 * @param string $slug Language slug.
	 * @return int
	 */
	private function term_in_language( int $id, string $slug ): int {
		$memo = $slug . ':term' . $id;

		if ( '' === $slug ) {
			return $id;
		}

		if ( ! isset( $this->mapped[ $memo ] ) ) {
			$plugin = \PerfLocale\Plugin::get_instance();
			/**
			 * The cache service.
			 *
			 * @var \PerfLocale\Cache\CacheManager|null $cache
			 */
			$cache  = $plugin->has( 'cache' ) ? $plugin->get( 'cache' ) : null;
			$target = null !== $cache ? ( new \PerfLocale\Translation\TermTranslationManager( $cache ) )->get_translation_id( $id, $slug ) : null;

			$this->mapped[ $memo ] = null !== $target && $target > 0 ? $target : $id;
		}

		return $this->mapped[ $memo ];
	}

	/**
	 * The current language's slug when it is not the default language, else ''.
	 *
	 * @return string
	 */
	private function translated_slug(): string {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'router' ) ) {
			return '';
		}

		/**
		 * The language router service.
		 *
		 * @var \PerfLocale\Router\LanguageRouter $router
		 */
		$router = $plugin->get( 'router' );

		return $router->is_default_language() ? '' : $router->get_current_slug();
	}

	/**
	 * Whether this is the Bricks builder (its window or canvas), which keeps its own REST base.
	 *
	 * @return bool
	 */
	private static function is_builder(): bool {
		return ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) || ( function_exists( 'bricks_is_builder_iframe' ) && bricks_is_builder_iframe() );
	}

	/**
	 * The mapped id in the stored id's type (Bricks stores some as strings).
	 *
	 * @param mixed $stored Stored id.
	 * @param int   $mapped Mapped id.
	 * @return int|string
	 */
	private static function same_type( $stored, int $mapped ) {
		return is_string( $stored ) ? (string) $mapped : $mapped;
	}
}
