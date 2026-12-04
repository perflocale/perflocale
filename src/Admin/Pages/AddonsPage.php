<?php
/**
 * Addons management page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Integrations page (the add-on list) with categories and status detection.
 */
final class AddonsPage {

	/**
	 * Get the full addon registry with compatibility checks.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_addon_registry(): array {
		$addons = [
			'machine-translation' => [
				'name'         => 'Machine Translation',
				'description'  => __( 'Translate content using DeepL, Google Translate, Microsoft Translator, or LibreTranslate. Includes auto-translate on publish/create, bulk translation and monthly usage limits. Disabled by default.', 'perflocale' ),
				'category'     => 'feature',
				'icon'         => 'dashicons-translation',
				'requires'     => __( 'Enable and configure in Settings > Integrations > Machine Translation', 'perflocale' ),
				'settings_tab' => 'machine-translation',
				'check'        => fn() => (bool) \PerfLocale\Plugin::get_instance()->get( 'settings' )->mt_enabled(),
			],
			'blocksy'             => [
				'name'        => 'Blocksy Theme',
				'description' => __( 'Adds a Language Switcher element to Blocksy\'s header and footer builder.', 'perflocale' ),
				'category'    => 'theme',
				'icon'        => 'dashicons-layout',
				'requires'    => __( 'Blocksy theme', 'perflocale' ),
				'theme_slug'  => 'blocksy',
				'check'       => fn() => 'blocksy' === get_template(),
			],
			'kadence'             => [
				'name'        => 'Kadence Theme',
				'description' => __( 'Injects the Language Switcher into Kadence\'s header and primary navigation.', 'perflocale' ),
				'category'    => 'theme',
				'icon'        => 'dashicons-layout',
				'requires'    => __( 'Kadence theme', 'perflocale' ),
				'theme_slug'  => 'kadence',
				'check'       => fn() => 'kadence' === get_template(),
			],
			'neve'                => [
				'name'        => 'Neve Theme',
				'description' => __( 'Adds a Language Switcher element to Neve\'s header builder. Drag it into any header row via the Customizer.', 'perflocale' ),
				'category'    => 'theme',
				'icon'        => 'dashicons-layout',
				'requires'    => __( 'Neve theme', 'perflocale' ),
				'theme_slug'  => 'neve',
				'check'       => fn() => 'neve' === get_template(),
			],
			'yoast'               => [
				'name'        => 'Yoast SEO',
				'description' => __( 'Translate Yoast SEO titles, meta descriptions, and Open Graph tags.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-area',
				'requires'    => __( 'Yoast SEO plugin', 'perflocale' ),
				'plugin_file' => 'wordpress-seo/wp-seo.php',
				'check'       => fn() => defined( 'WPSEO_VERSION' ),
			],
			'rankmath'            => [
				'name'        => 'Rank Math',
				'description' => __( 'Translate Rank Math titles, meta descriptions, and focus keywords.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-line',
				'requires'    => __( 'Rank Math plugin', 'perflocale' ),
				'plugin_file' => 'seo-by-rank-math/rank-math.php',
				'check'       => fn() => class_exists( 'RankMath' ),
			],
			'seopress'            => [
				'name'        => 'SEOPress',
				'description' => __( 'Translate SEOPress titles, meta descriptions, and social tags.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-area',
				'requires'    => __( 'SEOPress plugin', 'perflocale' ),
				'plugin_file' => 'wp-seopress/seopress.php',
				'check'       => fn() => function_exists( 'seopress_get_service' ) || class_exists( 'SEOPRESS_Functions' ),
			],
			'aioseo'              => [
				'name'        => 'All in One SEO',
				'description' => __( 'Translate AIOSEO titles, descriptions, OG tags, and sitemap integration.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-area',
				'requires'    => __( 'All in One SEO plugin', 'perflocale' ),
				'plugin_file' => 'all-in-one-seo-pack/all_in_one_seo_pack.php',
				'check'       => fn() => defined( 'AIOSEO_FILE' ),
			],
			'theseoframework'     => [
				'name'        => 'The SEO Framework',
				'description' => __( 'Translate SEO titles, descriptions, and schema language properties.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-area',
				'requires'    => __( 'The SEO Framework plugin', 'perflocale' ),
				'plugin_file' => 'autodescription/autodescription.php',
				'check'       => fn() => function_exists( 'the_seo_framework' ) || function_exists( 'tsf' ),
			],
			'slimseo'             => [
				'name'        => 'Slim SEO',
				'description' => __( 'Set correct OG locale and schema language for Slim SEO.', 'perflocale' ),
				'category'    => 'seo',
				'icon'        => 'dashicons-chart-area',
				'requires'    => __( 'Slim SEO plugin', 'perflocale' ),
				'plugin_file' => 'slim-seo/slim-seo.php',
				// Must match AddonRegistry::bundled_manifest()['slimseo']['compat'] and
				// PerfLocaleSlimSeo::is_compatible(): Slim SEO 4 names its class SlimSEO\Core.
				'check'       => fn() => class_exists( 'SlimSEO\\Core' ) || class_exists( 'SlimSEO\\Plugin' ),
			],
			'woocommerce'         => [
				'name'         => 'WooCommerce',
				'description'  => __( 'Translate products, categories, attributes. Multi-currency and email translation.', 'perflocale' ),
				'category'     => 'ecommerce',
				'icon'         => 'dashicons-cart',
				'requires'     => __( 'WooCommerce plugin', 'perflocale' ),
				'settings_tab' => 'woocommerce',
				'plugin_file'  => 'woocommerce/woocommerce.php',
				'check'        => fn() => class_exists( 'WooCommerce' ),
			],
			'elementor'           => [
				'name'        => 'Elementor',
				'description' => __( 'Language switcher Elementor widget and translatable widget content.', 'perflocale' ),
				'category'    => 'builder',
				'icon'        => 'dashicons-editor-expand',
				'requires'    => __( 'Elementor plugin', 'perflocale' ),
				'plugin_file' => 'elementor/elementor.php',
				'check'       => fn() => defined( 'ELEMENTOR_VERSION' ),
			],
			'beaver-builder'      => [
				'name'        => 'Beaver Builder',
				'description' => __( 'Language switcher Beaver Builder module.', 'perflocale' ),
				'category'    => 'builder',
				'icon'        => 'dashicons-admin-multisite',
				'requires'    => __( 'Beaver Builder plugin', 'perflocale' ),
				'plugin_file' => 'bb-plugin/fl-builder.php',
				'check'       => fn() => class_exists( 'FLBuilder' ),
			],
			'oxygen'              => [
				'name'        => 'Oxygen Builder',
				'description' => __( 'Translate Oxygen Classic builder content, shortcodes, and page settings. Registers ct_template post type as translatable.', 'perflocale' ),
				'category'    => 'builder',
				'icon'        => 'dashicons-editor-code',
				'requires'    => __( 'Oxygen Builder plugin', 'perflocale' ),
				'plugin_file' => 'oxygen/ct-oxygen-plugin.php',
				'check'       => fn() => defined( 'CT_VERSION' ),
			],
			'oxygen6'             => [
				'name'        => 'Oxygen 6.0',
				'description' => __( 'Translate Oxygen 6.0 (Breakdance in Oxygen mode) content tree and template settings with dynamic meta prefix support.', 'perflocale' ),
				'category'    => 'builder',
				'icon'        => 'dashicons-editor-code',
				'requires'    => __( 'Oxygen 6.0 plugin', 'perflocale' ),
				'plugin_file' => 'oxygen-6.0/plugin.php',
				'check'       => fn() => defined( '__BREAKDANCE_VERSION' ),
			],
			'bricks'              => [
				'name'        => 'Bricks Builder',
				'description' => __( 'Translate Bricks Builder page content and settings. Includes a Language Switcher element.', 'perflocale' ),
				'category'    => 'builder',
				'icon'        => 'dashicons-screenoptions',
				'requires'    => __( 'Bricks Builder theme', 'perflocale' ),
				'theme_slug'  => 'bricks',
				'check'       => fn() => defined( 'BRICKS_VERSION' ),
			],
			'acf'                 => [
				'name'        => 'Advanced Custom Fields',
				'description' => __( 'Translate ACF text, textarea, WYSIWYG, URL, and email fields.', 'perflocale' ),
				'category'    => 'fields',
				'icon'        => 'dashicons-admin-settings',
				'requires'    => __( 'ACF or ACF Pro', 'perflocale' ),
				'plugin_file' => 'advanced-custom-fields/acf.php',
				'check'       => fn() => class_exists( 'ACF' ),
			],
			'metabox'             => [
				'name'        => 'MetaBox',
				'description' => __( 'Translate MetaBox text, textarea, WYSIWYG, URL, email fields. Supports groups, cloneables, and reference field translation.', 'perflocale' ),
				'category'    => 'fields',
				'icon'        => 'dashicons-admin-settings',
				'requires'    => __( 'MetaBox or MetaBox AIO plugin', 'perflocale' ),
				'plugin_file' => 'meta-box-aio/meta-box-aio.php',
				'check'       => fn() => defined( 'RWMB_VER' ) || class_exists( 'RWMB_Loader' ),
			],
			'pods'                => [
				'name'        => 'Pods',
				'description' => __( 'Translate Pods text, paragraph, WYSIWYG, email, phone, URL fields. Translates pick field relationships on the frontend.', 'perflocale' ),
				'category'    => 'fields',
				'icon'        => 'dashicons-admin-settings',
				'requires'    => __( 'Pods plugin', 'perflocale' ),
				'plugin_file' => 'pods/init.php',
				'check'       => fn() => defined( 'PODS_VERSION' ),
			],
			'gravity-forms'       => [
				'name'        => 'Gravity Forms',
				// Worded unlike the CF7 and WPForms cards on purpose: GF forms are not posts, so there is
				// no translation to edit; translations come from the
				// `perflocale/gravity_forms/form_translations` filter or save_translations().
				'description' => __( 'Apply translated labels, choices, and confirmations at render time. Supplied by filter or API - Gravity Forms keeps forms in its own tables, so there is no per-language form editor.', 'perflocale' ),
				'category'    => 'forms',
				'icon'        => 'dashicons-feedback',
				'requires'    => __( 'Gravity Forms plugin', 'perflocale' ),
				'plugin_file' => 'gravityforms/gravityforms.php',
				'check'       => fn() => class_exists( 'GFAPI' ),
			],
			'contact-form-7'      => [
				'name'        => 'Contact Form 7',
				'description' => __( 'Serve translated form content and email templates per language.', 'perflocale' ),
				'category'    => 'forms',
				'icon'        => 'dashicons-email',
				'requires'    => __( 'Contact Form 7 plugin', 'perflocale' ),
				'plugin_file' => 'contact-form-7/wp-contact-form-7.php',
				'check'       => fn() => defined( 'WPCF7_VERSION' ),
			],
			'wpforms'             => [
				'name'        => 'WPForms',
				'description' => __( 'Translate form fields, descriptions, placeholders, and submit buttons.', 'perflocale' ),
				'category'    => 'forms',
				'icon'        => 'dashicons-forms',
				'requires'    => __( 'WPForms plugin', 'perflocale' ),
				'plugin_file' => 'wpforms-lite/wpforms.php',
				'check'       => fn() => function_exists( 'wpforms' ),
			],
		];

		/**
		 * Filter the addon registry so external plugins can add their card.
		 *
		 * Each entry must have: name, description, category, icon, requires, check (callable returning bool).
		 * Optional: settings_tab (slug for Settings > Integrations subtab), plugin_file, theme_slug.
		 *
		 * @param array<string, array<string, mixed>> $addons Addon definitions.
		 */
		return apply_filters( 'perflocale/addons/registry', $addons );
	}

	/**
	 * Category labels.
	 *
	 * @return array<string, string>
	 */
	private function get_categories(): array {
		return [
			'all'       => __( 'All', 'perflocale' ),
			'feature'   => __( 'Features', 'perflocale' ),
			'theme'     => __( 'Themes', 'perflocale' ),
			'seo'       => __( 'SEO', 'perflocale' ),
			'ecommerce' => __( 'E-Commerce', 'perflocale' ),
			'builder'   => __( 'Page Builders', 'perflocale' ),
			'fields'    => __( 'Custom Fields', 'perflocale' ),
			'forms'     => __( 'Forms', 'perflocale' ),
		];
	}

	/**
	 * The notice of an add-on settings save that stored nothing, by AddonSettings::last_failure(); also the Settings
	 * screen's add-on subtabs.
	 *
	 * @since 1.0.7.5
	 *
	 * @param string $reason 'busy', 'too_large', 'database', 'unchanged', or '' when unknown.
	 * @param string $name   Add-on name.
	 * @return string
	 */
	public static function save_failed_text( string $reason, string $name ): string {
		switch ( $reason ) {
			case 'busy':
				/* translators: %s: add-on name */
				return sprintf( __( 'Settings for %s not saved: another settings save was running at the same moment. Save again.', 'perflocale' ), $name );
			case 'too_large':
				/* translators: 1: add-on name, 2: a size, for example "16 KB" */
				return sprintf( __( 'Settings for %1$s not saved: together they are larger than the %2$s one add-on may store. Shorten the longest values, then save again.', 'perflocale' ), $name, size_format( \PerfLocale\Addon\AddonSettings::MAX_ADDON_BYTES ) );
			case 'database':
				/* translators: %s: add-on name */
				return sprintf( __( 'Settings for %s not saved: the database refused to store the option perflocale_addon_settings, so a value may hold characters it cannot store. Check the values you changed, then save again.', 'perflocale' ), $name ) . ' ' . self::debug_log_hint();
			case 'unchanged':
				/* translators: %s: add-on name */
				return sprintf( __( 'Settings for %s not saved: a filter on the option perflocale_addon_settings kept the stored values. Check the plugins that filter it, then save again.', 'perflocale' ), $name );
			case 'unreadable':
				/* translators: %s: add-on name */
				return sprintf( __( 'Settings for %s not saved: the stored add-on settings could not be read, so nothing was saved. Reload the page, then save again.', 'perflocale' ), $name );
			case 'changed':
				/* translators: %s: add-on name */
				return sprintf( __( 'Settings for %s not saved: they were changed after this page was opened. This page now shows the current values. Check them, then save again.', 'perflocale' ), $name );
		}

		/* translators: %s: add-on name */
		return sprintf( __( 'Settings for %s not saved; the stored values are unchanged. Save again.', 'perflocale' ), $name );
	}

	/**
	 * Where the database's own error is: the debug log, which only WP_DEBUG_LOG writes.
	 *
	 * @since 1.0.7.5
	 */
	public static function debug_log_hint(): string {
		return defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG
			? __( 'The database error is in the debug log.', 'perflocale' )
			: __( 'To log the database error, turn on WP_DEBUG_LOG and save again.', 'perflocale' );
	}

	/**
	 * Search folding, the same as fold() in addons-search.js: lowercase per code point, every sigma as σ, space, tab and
	 * line-break runs as one space, trimmed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function search_fold( string $text ): string {
		return trim( (string) preg_replace( '/[\t\n\r ]+/', ' ', strtr( \PerfLocale\Util\Utf8::lower( $text ), [ "\u{3C2}" => "\u{3C3}" ] ) ), ' ' );
	}

	/**
	 * Whether the folded term is a plain substring of one of the folded texts (a term never spans two texts).
	 *
	 * @param string       $search Term; '' matches everything.
	 * @param list<string> $texts  Name, description and category.
	 * @return bool
	 */
	public static function search_matches( string $search, array $texts ): bool {
		$search = self::search_fold( $search );

		if ( '' === $search ) {
			return true;
		}

		foreach ( $texts as $text ) {
			if ( str_contains( self::search_fold( $text ), $search ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * "3 integrations shown", for the search's live line.
	 *
	 * @param int $count Cards shown.
	 * @return string
	 */
	public static function shown_text( int $count ): string {
		/* translators: %d: number of integrations shown */
		return sprintf( _n( '%d integration shown', '%d integrations shown', $count, 'perflocale' ), $count );
	}

	/**
	 * Render the Integrations page.
	 *
	 * @return void
	 */
	public function render(): void {
		$addons     = $this->get_addon_registry();
		$categories = $this->get_categories();

		// Registered add-ons without a card from the registry filter get one from get_card_info().
		$plugin   = \PerfLocale\Plugin::get_instance();
		$registry = $plugin->has( 'addon_registry' ) ? $plugin->get( 'addon_registry' ) : null;

		// Registered add-on instances by ID, for each card's settings fields.
		$addon_instances = [];

		if ( $registry !== null ) {
			$addon_instances = $registry->get_addons();

			foreach ( $addon_instances as $id => $addon ) {
				if ( isset( $addons[ $id ] ) ) {
					continue;
				}

				$card = $addon instanceof \PerfLocale\Addon\HasCardInfo
					? (array) $addon->get_card_info()
					: [];

				$addons[ $id ] = [
					'name'         => $card['name'] ?? $addon->get_name(),
					'description'  => $card['description'] ?? '',
					'category'     => $card['category'] ?? 'feature',
					'icon'         => $card['icon'] ?? 'dashicons-admin-plugins',
					'requires'     => $card['requires'] ?? $addon->get_name() . ' v' . $addon->get_version(),
					'settings_tab' => sanitize_key( $card['settings_tab'] ?? '' ),
					'check'        => fn() => $registry->is_booted( $id ),
				];
			}
		}

		$version_mismatches = $registry !== null ? $registry->get_version_mismatches() : [];
		$disabled_ids       = \PerfLocale\Addon\AddonRegistry::get_disabled();
		$quarantined_ids    = $registry !== null ? $registry->get_quarantined_ids() : [];
		// Addons whose own is_compatible() returned false; method_exists guards an older registry.
		$incompatible_ids   = ( $registry !== null && method_exists( $registry, 'get_incompatible_ids' ) )
			? $registry->get_incompatible_ids()
			: [];
		// Addons a `perflocale/addon/enabled` callback turned off for this request.
		$filter_off_ids = $registry instanceof \PerfLocale\Addon\AddonRegistry ? $registry->get_disabled_by_filter_ids() : [];

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$active_cat    = isset( $_GET['category'] ) ? sanitize_key( $_GET['category'] ) : 'all';
		$status_filter = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all';
		// The no-JS search; the page's own capability, as the menu checks it.
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) && current_user_can( 'perflocale_manage_addons' )
			? mb_substr( trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ), 0, 100 )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! isset( $categories[ $active_cat ] ) ) {
			$active_cat = 'all';
		}

		if ( ! in_array( $status_filter, [ 'all', 'active', 'inactive' ], true ) ) {
			$status_filter = 'all';
		}

		// Built-in feature cards: their on/off state is a Settings flag, not the disabled-addons option.
		$builtin_feature_ids = [ 'machine-translation' ];

		// Status per addon: active, disabled (operator off), blocked (host present, registry did not
		// boot it), installed (host on disk, not booted) or not_installed. Disabled wins over a loaded
		// host; only a filter-booted addon reads active despite the list.
		$addon_statuses = [];

		foreach ( $addons as $addon_id => $addon ) {
			// The operator's Disable beats host detection.
			$is_disabled = in_array( $addon_id, $disabled_ids, true );

			// Built-in features are always installed: an off flag reads Disabled, not Not installed.
			$is_builtin = in_array( $addon_id, $builtin_feature_ids, true );

			// A `perflocale/addon/enabled` callback can boot an addon the list
			// turns off; the card then reads Active, like any running addon,
			// while its switch still shows the stored choice.
			if ( $is_disabled && $registry instanceof \PerfLocale\Addon\AddonRegistry && $registry->is_booted( $addon_id ) ) {
				$addon_statuses[ $addon_id ] = 'active';
				continue;
			}

			if ( $is_disabled ) {
				$addon_statuses[ $addon_id ] = 'disabled';
				continue;
			}

			$check     = $addon['check'] ?? null;
			$is_active = is_callable( $check ) ? (bool) $check() : false;

			// `check()` only finds the host plugin: a quarantined, version-gated, incompatible or
			// filtered-off addon never badges Active.
			if (
				in_array( $addon_id, (array) $quarantined_ids, true )
				|| isset( $version_mismatches[ $addon_id ] )
				|| isset( $incompatible_ids[ $addon_id ] )
				|| isset( $filter_off_ids[ $addon_id ] )
			) {
				$addon_statuses[ $addon_id ] = 'blocked';
				continue;
			}

			if ( $is_active ) {
				$addon_statuses[ $addon_id ] = 'active';
				continue;
			}

			// Built-in feature with its flag off.
			if ( $is_builtin ) {
				$addon_statuses[ $addon_id ] = 'disabled';
				continue;
			}

			$is_installed = false;

			if ( ! empty( $addon['theme_slug'] ) ) {
				$is_installed = is_dir( get_theme_root() . '/' . $addon['theme_slug'] );
			} elseif ( ! empty( $addon['theme_slugs'] ) ) {
				foreach ( $addon['theme_slugs'] as $slug ) {
					if ( is_dir( get_theme_root() . '/' . $slug ) ) {
						$is_installed = true;
						break;
					}
				}
			} elseif ( ! empty( $addon['plugin_file'] ) ) {
				$is_installed = file_exists( trailingslashit( WP_PLUGIN_DIR ) . $addon['plugin_file'] );
			}

			if ( $is_installed ) {
				$addon_statuses[ $addon_id ] = 'installed';
			} else {
				$addon_statuses[ $addon_id ] = 'not_installed';
			}
		}

		?>
		<div class="wrap perflocale-dashboard">
			<h1 class="wp-heading-inline"><?php echo esc_html__( 'Integrations', 'perflocale' ); ?></h1>
			<hr class="wp-header-end">

			<?php
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			$flash_msg   = isset( $_GET['perflocale_msg'] ) ? sanitize_key( $_GET['perflocale_msg'] ) : '';
			$flash_addon = isset( $_GET['perflocale_addon'] ) ? sanitize_key( $_GET['perflocale_addon'] ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			$flash_text = '';
			$flash_kind = 'updated';

			if ( $flash_msg === 'addon_saved' && $flash_addon !== '' ) {
				$flash_name = $addons[ $flash_addon ]['name'] ?? $flash_addon;
				/* translators: %s: addon display name */
				$flash_text = sprintf( __( 'Settings for %s saved.', 'perflocale' ), $flash_name );
			} elseif ( $flash_msg === 'addon_save_failed' && $flash_addon !== '' ) {
				$flash_name = $addons[ $flash_addon ]['name'] ?? $flash_addon;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash param on a redirect.
				$flash_text = self::save_failed_text( isset( $_GET['perflocale_reason'] ) ? sanitize_key( $_GET['perflocale_reason'] ) : '', (string) $flash_name );
				$flash_kind = 'notice-error';
			} elseif ( $flash_msg === 'addon_disabled' && $flash_addon !== '' ) {
				$flash_name = $addons[ $flash_addon ]['name'] ?? $flash_addon;
				/* translators: %s: addon display name */
				$flash_text = sprintf( __( '%s disabled. Refresh the page to confirm the addon no longer boots.', 'perflocale' ), $flash_name );
				$flash_kind = 'notice-warning';
			} elseif ( $flash_msg === 'addon_enabled' && $flash_addon !== '' ) {
				$flash_name = $addons[ $flash_addon ]['name'] ?? $flash_addon;
				/* translators: %s: addon display name */
				$flash_text = sprintf( __( '%s re-enabled.', 'perflocale' ), $flash_name );
			} elseif ( $flash_msg === 'addon_toggle_failed' && $flash_addon !== '' ) {
				$flash_name = $addons[ $flash_addon ]['name'] ?? $flash_addon;
				/* translators: %s: addon display name */
				$flash_text = sprintf( __( 'Could not toggle %s. The disabled-addons list may be at its size cap, or the addon id is malformed. Check the PHP error log under WP_DEBUG.', 'perflocale' ), $flash_name );
				$flash_kind = 'notice-error';
			}

			if ( $flash_text !== '' ) :
				?>
				<div class="notice <?php echo esc_attr( $flash_kind ); ?> is-dismissible" style="margin-top:20px;">
					<p><?php echo esc_html( $flash_text ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $version_mismatches ) ) : ?>
				<div class="notice notice-error" style="margin-top:20px;">
					<p>
						<strong><?php echo esc_html__( 'Some addons require a newer version of PerfLocale and were not booted:', 'perflocale' ); ?></strong>
					</p>
					<ul style="list-style:disc;margin-left:20px;">
						<?php
						foreach ( $version_mismatches as $vm_id => $vm_required ) :
							$vm_label = $addons[ $vm_id ]['name'] ?? $vm_id;
							?>
							<li>
								<?php
								printf(
									/* translators: 1: addon name, 2: required PerfLocale version, 3: running PerfLocale version */
									esc_html__( '%1$s requires PerfLocale %2$s (running %3$s).', 'perflocale' ),
									'<strong>' . esc_html( $vm_label ) . '</strong>',
									esc_html( $vm_required ),
									esc_html( (string) ( defined( 'PERFLOCALE_VERSION' ) ? PERFLOCALE_VERSION : '?' ) )
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $quarantined_ids ) ) : ?>
				<div class="notice notice-warning" style="margin-top:20px;">
					<p>
						<strong><?php echo esc_html__( 'Quarantined addons', 'perflocale' ); ?></strong>
						-
						<?php echo esc_html__( 'these addons threw a fatal exception during boot 3 times in a row, so PerfLocale has stopped trying to load them. The rest of the plugin keeps working normally. After fixing the underlying issue (check the PHP error log under WP_DEBUG), clear the failure counter with:', 'perflocale' ); ?>
					</p>
					<ul style="list-style:disc;margin-left:20px;">
						<?php
						foreach ( $quarantined_ids as $qid ) :
							$qlabel = $addons[ $qid ]['name'] ?? $qid;
							?>
							<li>
								<strong><?php echo esc_html( $qlabel ); ?></strong>
								-
								<code>wp perflocale addon reset-quarantine <?php echo esc_html( $qid ); ?></code>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php \PerfLocale\Admin\PluginNav::render(); ?>

			<p class="description" style="margin-bottom: 6px;">
				<?php echo esc_html__( 'Integrations activate automatically when their required plugin or theme is detected. No manual installation needed.', 'perflocale' ); ?>
			</p>

			<?php
			// Status links and search above the category tabs, as on the Plugins screen; both filters combine, and the
			// status counts follow the category as the category counts follow the status.
			$cat_total    = 0;
			$cat_active   = 0;

			foreach ( $addons as $count_id => $addon ) {
				if ( 'all' === $active_cat || $addon['category'] === $active_cat ) {
					++$cat_total;
					$cat_active += 'active' === ( $addon_statuses[ $count_id ] ?? '' ) ? 1 : 0;
				}
			}

			$status_links = [
				'all'      => [ __( 'All', 'perflocale' ), $cat_total ],
				'active'   => [ __( 'Active', 'perflocale' ), $cat_active ],
				'inactive' => [ __( 'Inactive', 'perflocale' ), $cat_total - $cat_active ],
			];
			$keep_args    = static function ( array $args ) use ( $search ): array {
				$args = array_filter( $args, static fn( $v ) => 'all' !== $v );
				return [ 'page' => 'perflocale-integrations' ] + $args + ( '' !== $search ? [ 's' => $search ] : [] );
			};
			$shows_status = static fn( string $status ): bool => 'all' === $status_filter || ( 'active' === $status_filter ) === ( 'active' === $status );
			?>
			<form method="get" class="perflocale-addons-filters">
				<input type="hidden" name="page" value="perflocale-integrations">
				<?php if ( 'all' !== $status_filter ) : ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $status_filter ); ?>">
				<?php endif; ?>
				<?php if ( 'all' !== $active_cat ) : ?>
					<input type="hidden" name="category" value="<?php echo esc_attr( $active_cat ); ?>">
				<?php endif; ?>
				<ul class="subsubsub">
					<?php
					$last = array_key_last( $status_links );
					foreach ( $status_links as $status_key => [ $status_text, $status_count ] ) :
						$is_current = $status_key === $status_filter;
						?>
						<li class="<?php echo esc_attr( $status_key ); ?>"><a href="<?php echo esc_url( add_query_arg( $keep_args( [ 'status' => $status_key, 'category' => $active_cat ] ), admin_url( 'admin.php' ) ) ); ?>"<?php echo $is_current ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $status_text ); ?> <span class="count">(<?php echo esc_html( (string) $status_count ); ?>)</span></a><?php echo $status_key !== $last ? ' |' : ''; ?></li>
					<?php endforeach; ?>
				</ul>
				<p class="search-box">
					<label class="screen-reader-text" for="perflocale-addons-search-input"><?php echo esc_html__( 'Search integrations', 'perflocale' ); ?></label>
					<input type="search" id="perflocale-addons-search-input" name="s" maxlength="100" value="<?php echo esc_attr( $search ); ?>">
					<input type="submit" id="search-submit" class="button" value="<?php echo esc_attr__( 'Search Integrations', 'perflocale' ); ?>">
				</p>
			</form>

			<!--
				Category tabs. The OUTER div is the horizontal scroller; the INNER div is the tab strip and carries the
				2px baseline the selected tab's underline merges into, so the scrollbar sits below that baseline.
			-->
			<div class="perflocale-addons-tabs-wrap">
			<div class="perflocale-addons-tabs-scroll">
			<div class="perflocale-addons-tabs">
				<?php
				// Category tabs keep the status; their counts follow it.
				foreach ( $categories as $cat_key => $cat_label ) :
					$url        = add_query_arg( $keep_args( [ 'status' => $status_filter, 'category' => $cat_key ] ), admin_url( 'admin.php' ) );
					$is_current = $cat_key === $active_cat;

					$count = 0;

					foreach ( $addons as $count_id => $addon ) {
						if ( ( 'all' === $cat_key || $addon['category'] === $cat_key ) && $shows_status( $addon_statuses[ $count_id ] ?? 'not_installed' ) ) {
							++$count;
						}
					}
					?>
					<a href="<?php echo esc_url( $url ); ?>" class="perflocale-addons-tab<?php echo $is_current ? ' perflocale-addons-tab--active' : ''; ?>"<?php echo $is_current ? ' aria-current="page"' : ''; ?>>
						<?php echo esc_html( $cat_label ); ?>
						<span class="perflocale-addons-tab__count"><?php echo esc_html( (string) $count ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>
			</div>
				<?php
				// Own scroll indicator: mobile scrollbars are transient overlays and iOS ignores
				// ::-webkit-scrollbar. Decorative, and hidden until JS measures an overflow.
				?>
				<div class="perflocale-addons-tabs-bar" aria-hidden="true"><span></span></div>
			</div>

			<?php
			// Cards of the status and category; a search miss is rendered hidden so the browser search can show it again.
			$card_matches = [];

			foreach ( $addons as $addon_id => $addon ) {
				if ( $shows_status( $addon_statuses[ $addon_id ] ?? 'not_installed' ) && ( 'all' === $active_cat || $addon['category'] === $active_cat ) ) {
					$card_matches[ $addon_id ] = self::search_matches( $search, [ \PerfLocale\Util\Scalar::str( $addon['name'] ), \PerfLocale\Util\Scalar::str( $addon['description'] ), $categories[ \PerfLocale\Util\Scalar::str( $addon['category'] ) ] ?? '' ] );
				}
			}

			$match_count = count( array_filter( $card_matches ) );
			?>
			<p id="perflocale-addons-search-count" class="perflocale-addons-search-count" aria-live="polite"><?php echo '' !== $search ? esc_html( self::shown_text( $match_count ) ) : ''; ?></p>
			<p id="perflocale-addons-search-empty" class="perflocale-addons-search-empty"<?php echo '' === $search || $match_count > 0 ? ' hidden' : ''; ?>><?php echo esc_html__( 'No integrations match your search.', 'perflocale' ); ?></p>

			<!-- Addon Cards -->
			<div class="perflocale-addons-grid">
				<?php
				foreach ( $addons as $addon_id => $addon ) :
					if ( ! isset( $card_matches[ $addon_id ] ) ) {
						continue;
					}

					$addon_status = $addon_statuses[ $addon_id ] ?? 'not_installed';

					// Card flags from the precomputed status, where disabled wins over a loaded host.
					$is_active    = ( $addon_status === 'active' );
					$is_disabled  = ( $addon_status === 'disabled' );
					$is_installed = ( $addon_status === 'installed' );
					// The switch follows the stored disabled list, which also
					// holds an addon a filter booted anyway.
					$is_switched_off = $is_disabled || in_array( $addon_id, $disabled_ids, true );

					if ( $addon_status === 'blocked' ) {
						// Host present, but the registry did not boot it.
						$status_class = 'perflocale-addon-card__status--inactive';
						$status_label = __( 'Not running', 'perflocale' );
					} elseif ( $is_disabled ) {
						$status_class = 'perflocale-addon-card__status--inactive';
						$status_label = __( 'Disabled', 'perflocale' );
					} elseif ( $is_active ) {
						$status_class = 'perflocale-addon-card__status--active';
						$status_label = __( 'Active', 'perflocale' );
					} elseif ( $is_installed ) {
						$status_class = 'perflocale-addon-card__status--installed';
						$status_label = __( 'Not active', 'perflocale' );
					} else {
						$status_class = 'perflocale-addon-card__status--inactive';
						$status_label = __( 'Not installed', 'perflocale' );
					}

					// Registered instance, for the settings fields.
					$addon_instance  = $addon_instances[ $addon_id ] ?? null;
					$settings_fields = [];

					if ( $addon_instance !== null ) {
						try {
							$settings_fields = (array) $addon_instance->get_settings_fields();
						} catch ( \Throwable $e ) {
							$settings_fields = [];
						}
					}

					// Non-editable fields (e.g. 'hidden') are add-on managed; the save path keeps them.
					$editable_fields = [];
					foreach ( $settings_fields as $field_key => $field_def ) {
						if ( is_string( $field_key ) && is_array( $field_def ) && \PerfLocale\Addon\AddonSettings::is_user_editable_field( $field_def ) ) {
							$editable_fields[ $field_key ] = $field_def;
						}
					}

					$current_values = ! empty( $editable_fields ) ? \PerfLocale\Addon\AddonSettings::get_addon( $addon_id ) : [];
					?>
					<?php
					// Last boot, migration or uninstall error, shown on the card.
					$last_error     = \PerfLocale\Addon\AddonMigrationErrors::last_for_addon( $addon_id );
					$is_quarantined = in_array( $addon_id, $quarantined_ids, true );
					?>
					<div class="perflocale-addon-card<?php echo $is_active ? ' perflocale-addon-card--active' : ''; ?>" data-perflocale-addon-card<?php echo $card_matches[ $addon_id ] ? '' : ' hidden'; ?>>
						<div class="perflocale-addon-card__header">
							<span class="dashicons <?php echo esc_attr( $addon['icon'] ); ?> perflocale-addon-card__icon"></span>
							<div class="perflocale-addon-card__title">
								<h3 data-perflocale-search-text><?php echo esc_html( $addon['name'] ); ?></h3>
								<span class="perflocale-addon-card__cat" data-perflocale-search-text><?php echo esc_html( $categories[ $addon['category'] ] ?? '' ); ?></span>
							</div>
							<span class="perflocale-addon-card__status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_label ); ?></span>
						</div>
						<div class="perflocale-addon-card__body">
							<p data-perflocale-search-text><?php echo esc_html( $addon['description'] ); ?></p>
							<?php
							if ( $last_error !== null ) :
								// Truncated; `wp perflocale addon errors <id>` prints the full text.
								$msg     = (string) ( $last_error['message'] ?? '' );
								$display = mb_strlen( $msg ) > 200 ? mb_substr( $msg, 0, 200 ) . '…' : $msg;
								$stage   = (string) ( $last_error['stage'] ?? '' );
								$at      = (string) ( $last_error['recorded'] ?? '' );
								$icon    = $is_quarantined ? '⚠' : 'ℹ';
								?>
								<div class="perflocale-addon-card__error" style="margin-top:8px;padding:8px 10px;border:1px solid #d63638;background:#fcf0f1;border-radius:3px;font-size:12px;line-height:1.4;">
									<strong style="color:#d63638;">
										<?php
										printf(
											/* translators: 1: warning icon, 2: error stage (boot, migrate, etc.) */
											esc_html__( '%1$s Last error (%2$s):', 'perflocale' ),
											esc_html( $icon ),
											esc_html( $stage )
										);
										?>
									</strong>
									<code style="display:block;margin-top:4px;background:transparent;color:#1d2327;font-size:11px;word-break:break-word;">
										<?php echo esc_html( $display ); ?>
									</code>
									<?php if ( $at !== '' ) : ?>
										<span class="description" style="display:block;margin-top:2px;font-size:10px;color:#646970;">
											<?php
											printf(
												/* translators: 1: ISO 8601 datetime, 2: addon id */
												esc_html__( 'Recorded %1$s · full text: wp perflocale addon errors %2$s', 'perflocale' ),
												esc_html( $at ),
												esc_html( $addon_id )
											);
											?>
										</span>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</div>
						<?php
						// Built-in features have no registry instance but still toggle:
						// AdminForms' BUILTIN_FEATURE_TOGGLES maps the card to its Settings flag.
						$perflocale_card_toggleable = ( $addon_instance !== null || in_array( $addon_id, $builtin_feature_ids, true ) );
						?>
						<?php if ( $perflocale_card_toggleable && current_user_can( 'perflocale_manage_addons' ) ) : ?>
							<div class="perflocale-addon-card__toggle" style="padding:6px 12px;border-top:1px solid #f0f0f1;">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;align-items:center;gap:8px;margin:0;">
									<input type="hidden" name="action" value="perflocale_toggle_addon">
									<input type="hidden" name="addon_id" value="<?php echo esc_attr( $addon_id ); ?>">
									<input type="hidden" name="disable" value="<?php echo $is_switched_off ? '0' : '1'; ?>">
									<?php wp_nonce_field( 'perflocale_toggle_addon_' . $addon_id ); ?>
									<button type="submit" class="button button-small">
										<?php echo $is_switched_off ? esc_html__( 'Enable', 'perflocale' ) : esc_html__( 'Disable', 'perflocale' ); ?>
									</button>
									<?php if ( $is_disabled && $addon_instance !== null ) : ?>
										<span class="description" style="font-size:11px;color:var(--perflocale-gray-text);">
											<?php echo esc_html__( 'Skipped at boot until re-enabled.', 'perflocale' ); ?>
										</span>
									<?php elseif ( $is_active && $is_switched_off && $addon_instance !== null ) : ?>
										<span class="description" style="font-size:11px;color:var(--perflocale-gray-text);">
											<?php echo esc_html__( 'Turned on by a site filter; the stored setting is Off.', 'perflocale' ); ?>
										</span>
									<?php endif; ?>
								</form>
							</div>
						<?php endif; ?>

						<div class="perflocale-addon-card__footer">
							<?php
							// Manage URL: the declared settings_tab, else the per-addon subtab that every add-on
							// with editable settings fields gets (SettingsPage::get_addon_subtabs).
							$settings_tab = sanitize_key( $addon['settings_tab'] ?? '' );

							if ( $settings_tab === '' && ! empty( $editable_fields ) ) {
								$settings_tab = $addon_id;
							}

							$settings_url = $settings_tab !== '' ? admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=' . $settings_tab ) : '';

							if ( $is_active && $settings_url !== '' ) :
								?>
								<a href="<?php echo esc_url( $settings_url ); ?>" class="perflocale-addon-card__link">
									<?php echo esc_html__( 'Manage', 'perflocale' ); ?> &rarr;
								</a>
								<span class="perflocale-addon-card__auto perflocale-btn-icon perflocale-btn-icon--sm" style="color: var(--perflocale-green-text);">
									<span class="dashicons dashicons-yes-alt"></span>
									<?php echo esc_html__( 'Detected', 'perflocale' ); ?>
								</span>
							<?php elseif ( ! $is_active && $settings_url !== '' ) : ?>
								<a href="<?php echo esc_url( $settings_url ); ?>" class="perflocale-addon-card__link">
									<?php echo esc_html( $addon['requires'] ); ?>
								</a>
								<span class="perflocale-addon-card__auto" style="color: var(--perflocale-gray-text);">
									<?php
									// The resolved status, so a switched-off built-in feature matches its header.
									echo esc_html( $status_label );
									?>
								</span>
							<?php else : ?>
								<span class="perflocale-addon-card__requires">
									<?php echo esc_html( $addon['requires'] ); ?>
								</span>
								<?php if ( $is_active ) : ?>
									<span class="perflocale-addon-card__auto" style="color: var(--perflocale-green-text);">
										<span class="dashicons dashicons-yes-alt" style="font-size: 14px; width: 14px; height: 14px; vertical-align: text-bottom;"></span>
										<?php echo esc_html__( 'Detected', 'perflocale' ); ?>
									</span>
								<?php elseif ( $is_installed ) : ?>
									<span class="perflocale-addon-card__auto perflocale-btn-icon perflocale-btn-icon--sm" style="color: var(--perflocale-amber-text, #b45309);">
										<span class="dashicons dashicons-marker"></span>
										<?php echo esc_html__( 'Installed', 'perflocale' ); ?>
									</span>
								<?php else : ?>
									<span class="perflocale-addon-card__auto" style="color: var(--perflocale-gray-text);">
										<?php echo esc_html__( 'Not installed', 'perflocale' ); ?>
									</span>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
