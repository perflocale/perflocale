<?php
/**
 * PerfLocale Bricks Builder addon.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bricks Builder integration: hook registrations only; the work is in lazily loaded classes.
 *
 * Bricks is a theme, not a plugin: detection uses BRICKS_VERSION or the Bricks\Theme class.
 */
final class PerfLocaleBricks implements \PerfLocale\Addon\AddonInterface {

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'bricks';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'Bricks Builder';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_version(): string {
		return '1.0.0';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_required_plugins(): array {
		// Bricks is a theme, not a plugin - no plugin file to require.
		return [];
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		return defined( 'BRICKS_VERSION' ) || class_exists( 'Bricks\\Theme' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( \PerfLocale\Plugin $plugin ): void {
		// Seeded into a new translation, then owned by it. No Bricks key mirrors: page settings hold SEO texts.
		add_filter( 'perflocale/translatable_meta_keys', [ self::class, 'add_meta_keys' ] );
		// Machine translation reports this layout as not translated (BuilderLayout).
		add_filter( 'perflocale/mt/builder_documents', static fn( array $b ): array => [ ...$b, [ 'name' => 'Bricks', 'keys' => [ '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_bricks_page_content' ], 'mode' => [ '_bricks_editor_mode', '!wordpress' ] ] ] );
		// A new translated template keeps no copy of its source's display conditions (it inherits them).
		add_action( 'perflocale/translation/created', [ self::class, 'on_translation_created' ], 10, 2 );
		// A key a site mirrors leaves the sibling's generated CSS built from its old rows.
		add_action( 'perflocale/sync/after_mirror', static fn( int $source_id, int $target_id, array $keys ) => self::writes()->rebuild_css( $target_id, array_values( array_filter( $keys, 'is_string' ) ) ), 10, 3 );

		// Templates and popups per language: Bricks' template lookups and their object-cache keys.
		add_filter( 'bricks/database/bricks_get_all_templates_by_type_args', static fn( $args ) => self::templates()->all_templates_args( $args ) );
		add_filter( 'bricks/database/get_all_templates_cache_key', static fn( $key ) => self::templates()->all_templates_cache_key( $key ) );
		add_filter( 'bricks/get_templates/query_vars', static fn( $args ) => self::templates()->templates_query_vars( $args ) );
		add_filter( 'bricks/get_templates_query/cache_key', static fn( $key ) => self::templates()->templates_query_cache_key( $key ) );
		add_filter( 'bricks/query/cache_key', static fn( $key ) => self::templates()->query_cache_key( $key ) );

		// The REST base, inherited conditions and IDs in a copied tree, on translated requests only; before Bricks picks
		// its templates on 'wp'.
		add_action( 'wp', [ self::class, 'on_page_request' ], 1 );
		add_action( 'bricks/render_query_page/start', [ self::class, 'on_bricks_rest' ] );
		add_action( 'bricks/render_query_result/start', [ self::class, 'on_bricks_rest' ] );
		add_action( 'bricks/render_popup_content/start', [ self::class, 'on_bricks_rest' ] );

		// The one-time removal of copied conditions: queued by the upgrade, run by background events, re-armed daily.
		add_action( 'perflocale/updated', [ self::class, 'on_updated' ] );
		add_action( 'perflocale_bricks_conditions_cleanup', [ self::class, 'on_cleanup_event' ] );
		add_action( 'perflocale_jobs_gc', [ self::class, 'on_jobs_gc' ] );

		if ( is_admin() ) {
			add_action( 'wp_ajax_bricks_form_submit', [ self::class, 'on_form_submit' ], 1 );
			add_action( 'wp_ajax_nopriv_bricks_form_submit', [ self::class, 'on_form_submit' ], 1 );
			add_filter( 'debug_information', static fn( $info ) => self::admin()::debug_information( $info ) );
			add_filter( 'site_status_tests', static fn( $tests ) => self::admin()::site_status_tests( $tests ) );
		}

		add_action( 'init', [ self::class, 'register_elements' ], 11 );
	}

	/**
	 * A Bricks form submission: the language of the page it came from (a form inside a template).
	 *
	 * @return void
	 */
	public static function on_form_submit(): void {
		if ( self::admin()->form_submission() ) {
			self::translated()->on_form_request();
		}
	}

	/**
	 * A translation was created: a Bricks template's copied conditions go.
	 *
	 * @param mixed $id   New translation id.
	 * @param mixed $type Object type.
	 * @return void
	 */
	public static function on_translation_created( $id, $type ): void {
		if ( 'post' === $type && is_numeric( $id ) ) {
			self::writes()->drop_copied_conditions( (int) $id );
		}
	}

	/**
	 * `perflocale/updated`: queue the one-time removal of copied conditions (a refusal throws for UpgradeRunner).
	 *
	 * @param mixed $old_version Previous plugin version.
	 * @return void
	 */
	public static function on_updated( $old_version ): void {
		self::admin()->upgraded( $old_version );
	}

	/**
	 * The background event of the removal: one page, then the next event.
	 *
	 * @param mixed $blog_id Blog id.
	 * @return void
	 */
	public static function on_cleanup_event( $blog_id = 0 ): void {
		self::admin()->on_event( $blog_id );
	}

	/**
	 * The daily jobs GC: a removal that is not done and has no pending event is queued again (autoloaded state first).
	 *
	 * @return void
	 */
	public static function on_jobs_gc(): void {
		$state = get_option( 'perflocale_bricks_conditions_cleanup', '' );

		if ( is_string( $state ) && ( str_starts_with( $state, 'next:' ) || str_starts_with( $state, 'failed:' ) ) ) {
			self::admin()->requeue();
		}
	}

	/**
	 * Work outside a page view (conditions removal, Site Health, form submission language), loaded on first use.
	 *
	 * @return \PerfLocaleBricksAdmin
	 */
	public static function admin(): \PerfLocaleBricksAdmin {
		require_once __DIR__ . '/PerfLocaleBricksAdmin.php';

		return new \PerfLocaleBricksAdmin();
	}

	/**
	 * A Bricks meta key: its constant when Bricks defines it, else the known name.
	 *
	 * @param string $constant Bricks constant name.
	 * @param string $fallback Meta key when the constant is not defined.
	 * @return string
	 */
	public static function key( string $constant, string $fallback ): string {
		$value = defined( $constant ) ? constant( $constant ) : null;

		return is_string( $value ) && '' !== $value ? $value : $fallback;
	}

	/**
	 * Template lookups per language (every Bricks request), loaded on first use.
	 *
	 * @return \PerfLocaleBricksTemplates
	 */
	public static function templates(): \PerfLocaleBricksTemplates {
		require_once __DIR__ . '/PerfLocaleBricksTemplates.php';

		return \PerfLocaleBricksTemplates::instance();
	}

	/**
	 * REST base and ID mapping (translated requests only), loaded on first use.
	 *
	 * @return \PerfLocaleBricksTranslated
	 */
	public static function translated(): \PerfLocaleBricksTranslated {
		require_once __DIR__ . '/PerfLocaleBricksTranslated.php';

		return \PerfLocaleBricksTranslated::instance();
	}

	/**
	 * A front-end page request ('wp'): the translated-request work, when the language needs it.
	 *
	 * @return void
	 */
	public static function on_page_request(): void {
		if ( self::templates()->translated() ) {
			self::translated()->on_page_request();
		}
	}

	/**
	 * One of Bricks' REST renders: its template lookups are narrowed, and IDs mapped when the language needs it.
	 *
	 * @return void
	 */
	public static function on_bricks_rest(): void {
		self::templates()->bricks_rest();

		if ( self::templates()->translated() ) {
			self::translated()->on_bricks_rest();
		}
	}

	/**
	 * The write-path class (generated CSS), loaded on first use.
	 *
	 * @return \PerfLocaleBricksWrites
	 */
	public static function writes(): \PerfLocaleBricksWrites {
		require_once __DIR__ . '/PerfLocaleBricksWrites.php';

		return new \PerfLocaleBricksWrites();
	}

	/**
	 * Register the language switcher element with its name and class, so Bricks neither guesses the class nor builds one.
	 *
	 * @return void
	 */
	public static function register_elements(): void {
		if ( class_exists( 'Bricks\\Elements' ) ) {
			\Bricks\Elements::register_element( __DIR__ . '/elements/language-switcher.php', 'perflocale-language-switcher', 'PerfLocale_Bricks_Language_Switcher' );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_fields(): array {
		return [];
	}

	/**
	 * Bricks' element trees and page settings as translatable keys: seeded into a new translation, never mirrored.
	 *
	 * Not `_bricks_template_settings` (display conditions). See docs-ai/11-code-rationale.md, "PerfLocaleBricks: seed-only keys".
	 *
	 * @param array<int, string> $keys Meta keys.
	 * @return array<int, string>
	 */
	public static function add_meta_keys( array $keys ): array {
		$keys[] = '_bricks_page_content';
		$keys[] = self::key( 'BRICKS_DB_PAGE_CONTENT', '_bricks_page_content_2' );
		$keys[] = self::key( 'BRICKS_DB_PAGE_SETTINGS', '_bricks_page_settings' );
		$keys[] = self::key( 'BRICKS_DB_PAGE_HEADER', '_bricks_page_header_2' );
		$keys[] = self::key( 'BRICKS_DB_PAGE_FOOTER', '_bricks_page_footer_2' );

		return $keys;
	}
}
