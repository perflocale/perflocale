<?php
/**
 * Admin bar language switcher.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Router\LanguageRouter;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a language switcher to the admin toolbar: view links on the front end, filters on lists, edit links in editors.
 */
final class AdminBarSwitcher {

	/**
	 * @var LanguageRouter
	 */
	private readonly LanguageRouter $router;

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * @var CacheManager
	 */
	private readonly CacheManager $cache;

	/**
	 * Active languages, read once per request so the stylesheet and the menu agree.
	 *
	 * @var array<int, object>|null
	 */
	private ?array $languages = null;

	/**
	 * Constructor.
	 *
	 * @param LanguageRouter $router Language router.
	 * @param Settings       $settings Plugin settings.
	 * @param CacheManager   $cache Cache manager.
	 */
	public function __construct( LanguageRouter $router, Settings $settings, CacheManager $cache ) {
		$this->router   = $router;
		$this->settings = $settings;
		$this->cache    = $cache;
	}

	/**
	 * `admin_bar_init` callback: attaches the service's hooks once core has set up a showing toolbar.
	 *
	 * @return void
	 */
	public static function on_admin_bar_init(): void {
		$switcher = Plugin::get_instance()->get( 'admin_bar_switcher' );

		if ( $switcher instanceof self ) {
			$switcher->register_hooks();
		}
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! (bool) $this->settings->get( 'admin_bar_switcher' ) ) {
			return;
		}

		add_action( 'admin_bar_menu', [ $this, 'add_menu' ], 90 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_style' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_style' ] );
	}

	/**
	 * Add language switcher items to the admin bar.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 * @return void
	 */
	public function add_menu( \WP_Admin_Bar $wp_admin_bar ): void {
		$languages = $this->languages();

		if ( count( $languages ) < 2 ) {
			return;
		}

		if ( is_admin() ) {
			$this->build_admin_menu( $wp_admin_bar, $languages );
		} else {
			$this->build_frontend_menu( $wp_admin_bar, $languages );
		}
	}

	/**
	 * Build the frontend admin bar menu.
	 *
	 * Shows the current page's language and links to translated versions.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param array<object> $languages Active languages.
	 * @return void
	 */
	private function build_frontend_menu( \WP_Admin_Bar $wp_admin_bar, array $languages ): void {
		$current = $this->router->get_current_language();

		if ( ! $current ) {
			return;
		}

		$this->add_parent_node( $wp_admin_bar, $current );

		$plugin = Plugin::get_instance();

		if ( ! $plugin->has( 'url_converter' ) ) {
			return;
		}

		$urls = $plugin->get( 'url_converter' )->get_translations_for_current_page();

		foreach ( $languages as $lang ) {
			if ( $lang->slug === $current->slug ) {
				continue;
			}

			$url = $urls[ $lang->slug ] ?? '';

			if ( empty( $url ) ) {
				continue;
			}

			$this->add_language_node(
				$wp_admin_bar,
				$lang,
				$url,
				sprintf(
				/* translators: %s: language name */
					__( 'View in %s', 'perflocale' ),
					$lang->native_name ?: $lang->name
				)
			);
		}
	}

	/**
	 * Build the admin area menu for list screens and post or term editors.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param array<object> $languages Active languages.
	 * @return void
	 */
	private function build_admin_menu( \WP_Admin_Bar $wp_admin_bar, array $languages ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// Post/page/CPT list screen - act as a language filter.
		if ( $screen && $screen->base === 'edit' ) {
			$this->build_list_filter_menu( $wp_admin_bar, $languages, 'post' );
			return;
		}

		// Term list screen - act as a language filter.
		if ( $screen && $screen->base === 'edit-tags' ) {
			$this->build_list_filter_menu( $wp_admin_bar, $languages, 'term' );
			return;
		}

		// Post editor - show translation edit links.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $screen && $screen->base === 'post' && ! empty( $_GET['post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id = absint( $_GET['post'] );
			$this->build_editor_menu( $wp_admin_bar, $languages, $post_id, 'post' );
			return;
		}

		// Term editor - show translation edit links.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $screen && $screen->base === 'term' && ! empty( $_GET['tag_ID'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$term_id = absint( $_GET['tag_ID'] );
			$this->build_editor_menu( $wp_admin_bar, $languages, $term_id, 'term' );
			return;
		}

		// PerfLocale list pages filter by the same perflocale_lang query arg as post and term lists.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$gp = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';

		if ( in_array( $gp, [ 'perflocale-strings', 'perflocale-translations' ], true ) ) {
			$this->build_list_filter_menu( $wp_admin_bar, $languages, 'perflocale' );
			return;
		}

		// Other admin pages have no translation context: no switcher.
	}

	/**
	 * Build the language filter menu for list screens; "All Languages" clears the filter.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param array<object> $languages Active languages.
	 * @param string        $context 'post' or 'term'.
	 * @return void
	 */
	private function build_list_filter_menu( \WP_Admin_Bar $wp_admin_bar, array $languages, string $context ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_filter = isset( $_GET['perflocale_lang'] ) ? sanitize_key( $_GET['perflocale_lang'] ) : '';
		$active_lang   = null;

		if ( $active_filter !== '' ) {
			foreach ( $languages as $lang ) {
				if ( $lang->slug === $active_filter ) {
					$active_lang = $lang;
					break;
				}
			}
		}

		// A post list of a translatable type: also the remembered language, and a click is remembered.
		$post_type = 'post' === $context ? (string) ( get_current_screen()->post_type ?? '' ) : '';
		$remember  = '' !== $post_type && in_array( $post_type, $this->settings->get_translatable_post_types(), true );

		if ( $remember ) {
			$active_lang = ListLanguage::shown( $post_type );
		}

		// Parent node: show filtered language or "All Languages".
		if ( $active_lang ) {
			$this->add_parent_node( $wp_admin_bar, $active_lang, 'perflocale-ab-active' );
		} else {
			$wp_admin_bar->add_node(
				[
					'id'    => 'perflocale-lang',
					'title' => '<span class="perflocale-ab-flag">🌐</span> ' . esc_html__( 'All Languages', 'perflocale' ),
					'href'  => false,
					'meta'  => [ 'title' => __( 'Filter by language', 'perflocale' ) ],
				]
			);
		}

		// Pagination is dropped so a language switch lands on page 1.
		$base_url = remove_query_arg( [ 'perflocale_lang', 'paged' ] );

		// "All Languages" option (clears the filter).
		if ( $active_filter !== '' || $active_lang ) {
			$wp_admin_bar->add_node(
				[
					'parent' => 'perflocale-lang',
					'id'     => 'perflocale-lang-all',
					'title'  => '<span class="perflocale-ab-flag">🌐</span> ' . esc_html__( 'All Languages', 'perflocale' ),
					'href'   => esc_url( $remember ? ListLanguage::url( null ) : $base_url ),
					'meta'   => [ 'title' => __( 'Show all languages', 'perflocale' ) ],
				]
			);
		}

		// Each language as a filter link.
		foreach ( $languages as $lang ) {
			if ( $active_lang && $lang->slug === $active_lang->slug ) {
				continue;
			}

			$filter_url = $remember ? ListLanguage::url( $lang ) : add_query_arg( 'perflocale_lang', $lang->slug, $base_url );

			$this->add_language_node(
				$wp_admin_bar,
				$lang,
				$filter_url,
				sprintf(
				/* translators: %s: language name */
					__( 'Show %s only', 'perflocale' ),
					$lang->native_name ?: $lang->name
				)
			);
		}
	}

	/**
	 * Build the editor menu showing translation edit links.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param array<object> $languages Active languages.
	 * @param int           $object_id Post or term ID.
	 * @param string        $type 'post' or 'term'.
	 * @return void
	 */
	private function build_editor_menu( \WP_Admin_Bar $wp_admin_bar, array $languages, int $object_id, string $type ): void {
		$repo        = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );
		$object_type = $type === 'post' ? ObjectType::Post : ObjectType::Term;
		$links       = $repo->get_translations( $object_id, $object_type );

		// Detect current object's language.
		$current_lang = null;

		foreach ( $links as $link ) {
			if ( (int) $link->object_id === $object_id && ! empty( $link->language_slug ) ) {
				foreach ( $languages as $lang ) {
					if ( $lang->slug === $link->language_slug ) {
						$current_lang = $lang;
						break 2;
					}
				}
			}
		}

		// Fall back to default language.
		if ( ! $current_lang ) {
			$current_lang = $this->router->get_default_language();
		}

		if ( $current_lang ) {
			$this->add_parent_node( $wp_admin_bar, $current_lang );
		}

		// Build edit URLs for translations.
		$edit_urls = [];

		foreach ( $links as $link ) {
			if ( ! empty( $link->language_slug ) && (int) $link->object_id !== $object_id ) {
				// Only show edit links for objects the user can actually edit.
				if ( $type === 'post' ) {
					if ( ! current_user_can( 'edit_post', (int) $link->object_id ) ) {
						continue;
					}

					$url = \PerfLocale\Admin\ObjectLinks::edit_url( (int) $link->object_id );
				} else {
					if ( ! current_user_can( 'edit_term', (int) $link->object_id ) ) {
						continue;
					}

					$term = get_term( (int) $link->object_id );
					$url  = ( $term instanceof \WP_Term ) ? get_edit_term_link( $term->term_id, $term->taxonomy ) : '';
				}

				if ( $url ) {
					$edit_urls[ $link->language_slug ] = $url;
				}
			}
		}

		// Only show languages that have an actual translation to link to.
		foreach ( $languages as $lang ) {
			if ( $current_lang && $lang->slug === $current_lang->slug ) {
				continue;
			}

			$url = $edit_urls[ $lang->slug ] ?? '';

			if ( empty( $url ) ) {
				continue;
			}

			$this->add_language_node(
				$wp_admin_bar,
				$lang,
				$url,
				sprintf(
				/* translators: %s: language name */
					__( 'Edit %s translation', 'perflocale' ),
					$lang->native_name ?: $lang->name
				)
			);
		}

		// If no translation links exist, don't show the parent node either.
		if ( empty( $edit_urls ) ) {
			$wp_admin_bar->remove_node( 'perflocale-lang' );
		}
	}

	/**
	 * Add the parent (top-level) language node.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param object        $lang Language object.
	 * @param string        $css_class Class of the item.
	 * @return void
	 */
	private function add_parent_node( \WP_Admin_Bar $wp_admin_bar, object $lang, string $css_class = '' ): void {
		$flag = Helper::get_flag_emoji( $lang );
		$name = $lang->native_name ?: $lang->name;

		$wp_admin_bar->add_node(
			[
				'id'    => 'perflocale-lang',
				'title' => '<span class="perflocale-ab-flag">' . esc_html( $flag ) . '</span> ' . esc_html( $name ),
				'href'  => '',
				'meta'  => [
					'title' => __( 'Current Language', 'perflocale' ),
					'class' => $css_class,
				],
			]
		);
	}

	/**
	 * Add a language child node with a link.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @param object        $lang Language object.
	 * @param string        $url Link URL.
	 * @param string        $tooltip Tooltip text.
	 * @return void
	 */
	private function add_language_node( \WP_Admin_Bar $wp_admin_bar, object $lang, string $url, string $tooltip ): void {
		$flag = Helper::get_flag_emoji( $lang );
		$name = $lang->native_name ?: $lang->name;

		$wp_admin_bar->add_node(
			[
				'parent' => 'perflocale-lang',
				'id'     => 'perflocale-lang-' . $lang->slug,
				'title'  => '<span class="perflocale-ab-flag">' . esc_html( $flag ) . '</span> ' . esc_html( $name ),
				'href'   => esc_url( $url ),
				'meta'   => [ 'title' => $tooltip ],
			]
		);
	}

	/**
	 * Enqueue the stylesheet of the admin bar language items, only where add_menu() renders them (two or more languages).
	 *
	 * @return void
	 */
	public function enqueue_style(): void {
		if ( ! is_admin_bar_showing() || count( $this->languages() ) < 2 ) {
			return;
		}

		wp_enqueue_style( 'perflocale-admin-bar', ( defined( 'PERFLOCALE_URL' ) && is_string( PERFLOCALE_URL ) ? PERFLOCALE_URL : '' ) . 'assets/css/admin-bar-switcher.css', [ 'admin-bar' ], defined( 'PERFLOCALE_VERSION' ) && is_string( PERFLOCALE_VERSION ) ? PERFLOCALE_VERSION : null );
		wp_style_add_data( 'perflocale-admin-bar', 'rtl', 'replace' );
	}

	/**
	 * The filtered active languages, one read per request.
	 *
	 * @return array<int, object>
	 */
	private function languages(): array {
		return $this->languages ??= $this->router->get_active_languages();
	}
}
