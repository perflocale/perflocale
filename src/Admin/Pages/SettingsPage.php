<?php
/**
 * Settings admin page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Database\DataRegistry;
use PerfLocale\MachineTranslation\Provider\ExternalAgencyProvider;
use PerfLocale\Settings;
use PerfLocale\Util\OutboundUrl;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the PerfLocale settings page with a tabbed interface.
 */
final class SettingsPage {

	/**
	 * Machine-translation key settings rendered as password inputs: never
	 * printed into the form, and kept when the input is submitted empty.
	 */
	private const MT_SECRET_KEYS = [ 'mt_deepl_api_key', 'mt_google_api_key', 'mt_microsoft_api_key', 'mt_libre_api_key', 'mt_agency_api_key' ];

	/** Integer fields read with absint(), checked first on the posted text => whether 0 is valid (an empty field saves it, else the default). */
	private const ABSINT_FIELDS = [
		'cookie_lifetime'               => false,
		'geo_cache_hours'               => true,
		'mt_monthly_char_limit'         => true,
		'mt_deepl_chars_per_minute'     => true,
		'mt_google_chars_per_minute'    => true,
		'mt_microsoft_chars_per_minute' => true,
		'mt_libre_chars_per_minute'     => true,
		'mt_agency_chars_per_minute'    => true,
		'mt_context_neighbours'         => false,
		'mt_context_max_chars'          => false,
	];

	/** Each built-in provider's characters-per-minute setting => its name on screen. */
	private const PACE_FIELDS = [
		'mt_deepl_chars_per_minute'     => 'DeepL',
		'mt_google_chars_per_minute'    => 'Google',
		'mt_microsoft_chars_per_minute' => 'Microsoft',
		'mt_libre_chars_per_minute'     => 'LibreTranslate',
		'mt_agency_chars_per_minute'    => 'External Agency',
	];

	/** Main tab keys, in order. */
	private const TABS = [ 'url-routing', 'translation', 'seo', 'performance', 'language-switcher', 'integrations', 'export-import', 'advanced' ];

	/** Subtabs of a main tab, in order; the first is the tab's own address. */
	public const SUBTABS = [
		'url-routing' => [ 'general', 'redirects', 'url-bases' ],
		'translation' => [ 'general', 'content-resync', 'bulk' ],
	];

	/** Settings keys each subtab form stores; every other key keeps its stored value. */
	private const SUBTAB_FIELDS = [
		'url-routing' => [
			'general'   => [ 'url_mode', 'url_prefix_type', 'hide_default_prefix', 'language_domains', 'missing_translation_action', 'language_fallbacks', 'excluded_paths' ],
			'redirects' => [ 'redirect_browser_lang', 'redirect_geo_enabled', 'redirect_edge_hint_enabled', 'redirect_priority_order', 'geo_provider', 'geo_cache_hours', 'geo_database_path', 'geo_country_map', 'cookie_lifetime', 'disable_language_cookie' ],
		],
		'translation' => [
			'general'        => [ 'translatable_post_types', 'translatable_taxonomies', 'default_translation_status', 'auto_create_stubs', 'sync_fields', 'translate_slugs', 'sync_term_hierarchy', 'content_link_mapping' ],
			'content-resync' => [ 'resync_enabled', 'resync_excluded', 'resync_changed_parts', 'resync_match_threshold', 'resync_keep_exceptions', 'resync_person_blocks' ],
		],
	];

	/** History rows from which a Replace import's delete of them is said to take minutes (LB-09: 100 000 rows 13-33 s). */
	private const REPLACE_SLOW_ROWS = 100000;

	/** History data size from which the same is said: 100 MB. */
	private const REPLACE_SLOW_BYTES = 104857600;

	/** History data size from which some clusters refuse the transaction (Group Replication 150 MB, Galera 2 GB): 1 GB. */
	private const REPLACE_HUGE_BYTES = 1073741824;

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Available tabs and their labels.
	 *
	 * @var array<string, string>
	 */
	private array $tabs = [];

	/**
	 * Whether render() read the settings row; false: no save form is printed.
	 *
	 * @var bool
	 */
	private bool $row_read = true;

	/**
	 * Sync Fields entries the last {@see merge_sync_fields()} left out
	 * because they are the plugin's own meta keys.
	 *
	 * @var array<int, string>
	 */
	private static array $refused_sync_fields = [];

	/**
	 * ABSINT_FIELDS keys the last save refused as not a whole number.
	 *
	 * @var array<int, string>
	 */
	private static array $refused_numbers = [];

	/**
	 * Whether the last {@see extract_tab_values()} refused a new agency URL that is not https.
	 *
	 * @var bool
	 */
	private static bool $refused_agency_url = false;

	/**
	 * Fields the WooCommerce tab prints with their original value (PerfLocaleWooCommerceSettingsView, print_orig()).
	 */
	private const WOOCOMMERCE_FIELDS = [ 'wc_sync_stock', 'wc_sync_prices', 'wc_sync_catalog_terms', 'wc_email_translation', 'wc_currency_per_lang', 'wc_exchange_rate_auto', 'wc_exchange_rate_provider', 'wc_exchange_rate_interval' ];

	/**
	 * The WooCommerce tab's refusal of the last save ('form-cut', or PerfLocaleWooCommerceAdmin::form_refusal()), '' for none.
	 *
	 * @var string
	 */
	private static string $currency_refusal = '';

	/**
	 * Whether the last save left per-language currency off over stored rows its form did not show (currency_switch()).
	 *
	 * @var bool
	 */
	private static bool $switch_kept_off = false;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings instance.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;

		$this->tabs = [
			'url-routing'       => __( 'URL & Routing', 'perflocale' ),
			'translation'       => __( 'Translation', 'perflocale' ),
			'seo'               => __( 'SEO', 'perflocale' ),
			'performance'       => __( 'Performance', 'perflocale' ),
			'language-switcher' => __( 'Language Switcher', 'perflocale' ),
			'integrations'      => __( 'Integrations', 'perflocale' ),
			'export-import'     => __( 'Export & Import', 'perflocale' ),
			'advanced'          => __( 'Advanced', 'perflocale' ),
		];
	}

	/**
	 * Registers and attaches the fallback-chain editor CSS and JS.
	 *
	 * Enqueued on every settings tab: cheaper than tracking the tab at admin_enqueue_scripts time.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( $hook !== 'perflocale_page_perflocale-settings' ) {
			return;
		}

		wp_enqueue_style(
			'perflocale-fallback-editor',
			PERFLOCALE_URL . 'assets/css/fallback-editor.css',
			[],
			PERFLOCALE_VERSION
		);

		wp_enqueue_script(
			'perflocale-fallback-editor',
			PERFLOCALE_URL . 'assets/js/fallback-editor.js',
			[],
			PERFLOCALE_VERSION,
			true
		);
		wp_localize_script(
			'perflocale-fallback-editor',
			'perflocaleFallbackEditor',
			[
				'labels' => [
					'removePrefix' => __( 'Remove', 'perflocale' ),
					'removeSuffix' => __( 'fallback', 'perflocale' ),
					'dragHint'     => __( 'Draggable fallback', 'perflocale' ),
					/* translators: 1: ordinal position, 2: language name or redirect method name */
					'positionTpl'  => __( 'Position %1$d: %2$s', 'perflocale' ),
					// Touch has no drag-and-drop or arrow keys: these label the move buttons for phones.
					'moveUp'       => __( 'Move earlier', 'perflocale' ),
					'moveDown'     => __( 'Move later', 'perflocale' ),
				],
			]
		);

		// The redirect-priority editor reuses the .pl-fb-chip CSS; its JS is a separate, sortable-only file.
		wp_enqueue_script(
			'perflocale-redirect-priority-editor',
			PERFLOCALE_URL . 'assets/js/redirect-priority-editor.js',
			[],
			PERFLOCALE_VERSION,
			true
		);

		// Conditional fields of the auto-generated addon subtab; a no-op without an addon form.
		wp_enqueue_script(
			'perflocale-addon-settings-conditional',
			PERFLOCALE_URL . 'assets/js/addon-settings-conditional.js',
			[],
			PERFLOCALE_VERSION,
			true
		);
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render(): void {
		// Form processing is handled by AdminController on admin_init.
		$row            = $this->read_row_for_print();
		$this->row_read = false !== $row;
		// get_option() answers this render from the stored row it checked, through core's option_ filter
		// (option.php get_option()): no second lookup can serve defaults. An absent row is left to core.
		$pin = static fn(): mixed => apply_filters( 'option_perflocale_settings', $row, 'perflocale_settings' );

		if ( is_array( $row ) ) {
			add_filter( 'pre_option_perflocale_settings', $pin );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Tab routing only.
		[ $active_tab, $active_subtab ] = self::route(
			isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '',
			isset( $_GET['subtab'] ) && is_string( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : ''
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$message = isset( $_GET['settings-updated'] ) ? sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$save_failed = isset( $_GET['save-failed'] ) ? sanitize_key( wp_unslash( $_GET['save-failed'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$address_refused = isset( $_GET['mt-address-refused'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$agency_url_refused = isset( $_GET['mt-agency-http'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$ms_endpoint_refused = isset( $_GET['mt-ms-endpoint'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$libre_url_refused = isset( $_GET['mt-libre-http'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$geo_path_refused = isset( $_GET['geo-path-refused'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display; its text is the queued UserNotice.
		$currency_refused = isset( $_GET['currency-refused'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$slug_clash = isset( $_GET['slug-clash'] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only message display; sanitize_key() is the sanitiser, then two literals.
		$resync_start = isset( $_GET['resync-start'] ) ? sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_GET['resync-start'] ) ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$number_refused = isset( $_GET['number-refused'] ) && is_string( $_GET['number-refused'] ) ? self::refused_number_labels( sanitize_text_field( wp_unslash( $_GET['number-refused'] ) ) ) : [];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$sync_refused = isset( $_GET['sync-refused'] ) && is_string( $_GET['sync-refused'] ) ? self::refused_sync_keys( sanitize_text_field( wp_unslash( $_GET['sync-refused'] ) ) ) : [];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message display.
		$domain_shared = isset( $_GET['domain-shared'] ) && is_string( $_GET['domain-shared'] ) ? sanitize_key( $_GET['domain-shared'] ) : '';

		if ( '' !== $domain_shared ) {
			require_once __DIR__ . '/../DomainRows.php';
			$domain_shared = \PerfLocale\Admin\DomainRows::notice( $domain_shared );
		}

		// Read from the parsed lists, so a redirect argument that prints no refusal notice keeps the plain line.
		$any_refused = [] !== $number_refused || $currency_refused || [] !== $sync_refused || $agency_url_refused || $ms_endpoint_refused || $libre_url_refused || $address_refused || $geo_path_refused || '' !== $domain_shared;

		?>
		<div class="wrap perflocale-settings">
			<h1><?php echo esc_html__( 'PerfLocale Settings', 'perflocale' ); ?></h1>
			<hr class="wp-header-end">

			<?php if ( $message === 'true' ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo $any_refused ? esc_html__( 'Other settings saved.', 'perflocale' ) : esc_html__( 'Settings saved successfully.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $message === 'false' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::save_failed_text( $save_failed ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( [] !== $number_refused ) : ?>
				<div class="notice notice-error is-dismissible">
					<p>
						<?php
						/* translators: %s: comma-separated field labels, such as Cookie Lifetime. */
						echo esc_html( sprintf( __( 'Not saved: %s. Enter a whole number (digits only); the stored value is kept.', 'perflocale' ), implode( ', ', $number_refused ) ) );
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( [] !== $sync_refused ) : ?>
				<?php // Sync Fields entries merge_sync_fields() left out: the plugin's own meta keys and other plugins' state keys. ?>
				<div class="notice notice-warning is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %s: comma-separated list of meta keys. */
							esc_html__( 'Not added to Sync Fields: %s. PerfLocale keeps these fields per post and never syncs them between translations.', 'perflocale' ),
							wp_kses( implode( ', ', array_map( static fn( string $key ): string => '<code>' . esc_html( $key ) . '</code>', $sync_refused ) ), [ 'code' => [] ] )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( in_array( $resync_start, [ 'queued', 'failed', 'skipped' ], true ) ) : ?>
				<div class="notice notice-<?php echo 'failed' === $resync_start ? 'warning' : 'info'; ?> is-dismissible">
					<p><?php echo esc_html( \PerfLocale\Resync\StartPoints::text( $resync_start ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			if ( $slug_clash ) {
				require_once dirname( __DIR__ ) . '/SlugClashNotice.php';
				\PerfLocale\Admin\SlugClashNotice::box( \PerfLocale\Admin\SlugClashNotice::lines( $this->settings ) );
			}
			?>

			<?php if ( $agency_url_refused ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( sprintf( /* translators: %s: filter name */ __( 'Agency Endpoint URL not saved: it must start with https:// (http:// only for a host added to the %s filter). Enter an https:// address and save again; the stored URL and API key are unchanged.', 'perflocale' ), 'perflocale/mt/trusted_hosts' ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $ms_endpoint_refused ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'Microsoft Endpoint not saved: it must be https://api.cognitive.microsofttranslator.com, a regional api-nam, api-apc or api-eur host, or https://<resource>.cognitiveservices.azure.com. The stored endpoint and API key are unchanged.', 'perflocale' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $libre_url_refused ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( sprintf( /* translators: %s: filter name */ __( 'LibreTranslate URL not saved: it must start with https:// (http:// only for a host added to the %s filter). Enter an https:// address and save again; the stored URL and API key are unchanged.', 'perflocale' ), 'perflocale/mt/trusted_hosts' ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php \PerfLocale\Admin\UserNotice::render(); // What this user's save left out, each notice once. ?>

			<?php if ( '' !== $domain_shared ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( $domain_shared ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $address_refused ) : ?>
				<?php // A provider address change Settings::update() refused (multisite, key supplied from outside the database). ?>
				<div class="notice notice-warning is-dismissible">
					<p><?php echo esc_html__( "This provider's key is set by the network administrator; ask them to change the address.", 'perflocale' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// On multisite, ms-settings.php resolves the host against the site list before any plugin loads,
			// so unregistered language hostnames get "site does not exist". Checked on the tab that sets the
			// mode; SiteHealth::language_host_report() costs no query outside multisite host modes.
			if ( $active_tab === 'url-routing' && 'general' === $active_subtab ) :
				$perflocale_hostless = \PerfLocale\Admin\SiteHealth::hostless_text();

				if ( is_string( $perflocale_hostless ) && '' !== $perflocale_hostless ) :
					?>
					<div class="notice notice-warning">
						<p><?php echo esc_html( $perflocale_hostless ); ?></p>
					</div>
					<?php
				endif;

				$perflocale_host_report = \PerfLocale\Admin\SiteHealth::language_host_report();

				if ( $perflocale_host_report['applies'] && ( $perflocale_host_report['unresolved'] !== [] || $perflocale_host_report['conflicts'] !== [] ) ) :
					?>
					<div class="notice notice-error">
						<p><strong>
							<?php
							printf(
								/* translators: %s: URL mode label, e.g. "subdomain". */
								esc_html__( '%s URL mode generates hostnames that do not reach this site.', 'perflocale' ),
								'<code>' . esc_html( (string) $perflocale_host_report['mode'] ) . '</code>'
							);
							?>
						</strong></p>
						<?php echo wp_kses_post( \PerfLocale\Admin\SiteHealth::host_problems( $perflocale_host_report ) ); ?>
						<p>
							<a href="<?php echo esc_url( network_admin_url( 'sites.php' ) ); ?>"><?php echo esc_html__( 'Review the network\'s site list', 'perflocale' ); ?></a>
							<span style="color:#c3c4c7;"> &middot; </span>
							<a href="https://perflocale.com/docs/multisite/#url-modes" target="_blank" rel="noopener"><?php echo esc_html__( 'URL modes on a network', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
						</p>
					</div>
					<?php
				endif;
			endif;
			?>

			<?php
			// Addon-settings saves redirect back here with perflocale_msg; the Integrations page's flash
			// renderer does not run on this screen.
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flash params on a redirect.
			$perflocale_flash_msg  = isset( $_GET['perflocale_msg'] ) ? sanitize_key( $_GET['perflocale_msg'] ) : '';
			$perflocale_flash_slug = isset( $_GET['perflocale_addon'] ) ? sanitize_key( $_GET['perflocale_addon'] ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			if ( $perflocale_flash_slug !== '' && in_array( $perflocale_flash_msg, [ 'addon_saved', 'addon_save_failed' ], true ) ) {
				$perflocale_subtab_labels = $this->get_addon_subtabs();
				$perflocale_flash_name    = $perflocale_subtab_labels[ $perflocale_flash_slug ] ?? $perflocale_flash_slug;
				if ( $perflocale_flash_msg === 'addon_saved' ) {
					?>
					<div class="notice notice-success is-dismissible">
						<p>
						<?php
						/* translators: %s: addon display name */
						echo esc_html( sprintf( __( 'Settings for %s saved.', 'perflocale' ), $perflocale_flash_name ) );
						?>
						</p>
					</div>
					<?php
				} else {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash param on a redirect.
					$perflocale_flash_reason = isset( $_GET['perflocale_reason'] ) ? sanitize_key( $_GET['perflocale_reason'] ) : '';
					?>
					<div class="notice notice-error is-dismissible">
						<p><?php echo esc_html( AddonsPage::save_failed_text( $perflocale_flash_reason, (string) $perflocale_flash_name ) ); ?></p>
					</div>
					<?php
				}
			}
			?>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$files_generated = isset( $_GET['files_generated'] ) ? absint( $_GET['files_generated'] ) : -1;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$repaired = isset( $_GET['repaired'] ) ? absint( $_GET['repaired'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$files_read_failed = isset( $_GET['files_read_failed'] ) ? absint( $_GET['files_read_failed'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$files_skipped = isset( $_GET['files_skipped'] ) && is_numeric( $_GET['files_skipped'] ) ? max( 0, (int) $_GET['files_skipped'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$files_queued = ! empty( $_GET['files_queued'] );

			if ( $files_generated >= 0 ) :
				?>
				<div class="notice <?php echo esc_attr( $files_read_failed > 0 ? 'notice-error' : ( $files_queued ? 'notice-info' : 'notice-success' ) ); ?> is-dismissible">
					<p>
						<?php
						if ( $files_queued ) {
							esc_html_e( 'Another regeneration of the translation files is running. This one runs in the background after it.', 'perflocale' );
						} elseif ( $files_read_failed > 0 ) {
							printf(
								/* translators: 1: number of files generated, 2: number of languages whose translations could not be read */
								esc_html__( 'Translation files were not fully regenerated. %1$d file(s) generated. The translations of %2$d language(s) could not be read from the database, so their existing translation files were kept. Try again, and check the database if this repeats.', 'perflocale' ),
								absint( $files_generated ),
								absint( $files_read_failed )
							);
						} else {
							printf(
								/* translators: %d: number of files generated */
								esc_html__( 'Translation files regenerated successfully. %d file(s) generated.', 'perflocale' ),
								absint( $files_generated )
							);
						}

						if ( $repaired > 0 ) {
							echo ' ';
							printf(
								/* translators: %d: number of stranded translations reconnected */
								esc_html__( '%d previously-stranded translation(s) were reconnected during this run.', 'perflocale' ),
								absint( $repaired )
							);
						}

						// The locales come from the run's own record, not from the URL.
						$skipped_record = $files_skipped > 0 ? get_option( \PerfLocale\Strings\TranslationFileGenerator::TOO_LARGE_OPTION, [] ) : [];

						if ( is_array( $skipped_record ) && is_array( $skipped_record['too_large'] ?? null ) && [] !== $skipped_record['too_large'] ) {
							echo ' ';
							printf(
								/* translators: %s: comma-separated locales */
								esc_html__( 'Skipped: %s (too large for the PHP memory limit, see Tools > Site Health).', 'perflocale' ),
								esc_html( implode( ', ', array_map( 'strval', array_keys( $skipped_record['too_large'] ) ) ) )
							);
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// Export & Import outcomes, and the exchange rate sync's (Integrations, WooCommerce).
			if ( in_array( $active_tab, [ 'export-import', 'integrations' ], true ) ) {
				$this->render_import_notices();
			}
			?>

			<nav class="nav-tab-wrapper perflocale-settings-tabs" aria-label="<?php echo esc_attr__( 'Settings sections', 'perflocale' ); ?>" data-more-label="<?php echo esc_attr__( 'More', 'perflocale' ); ?>">
				<div class="perflocale-settings-tabs__items">
					<?php foreach ( $this->tabs as $tab_key => $tab_label ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=' . $tab_key ) ); ?>"
							class="nav-tab <?php echo esc_attr( $active_tab === $tab_key ? 'nav-tab-active' : '' ); ?>"<?php echo $active_tab === $tab_key ? ' aria-current="page"' : ''; ?>>
							<?php echo esc_html( $tab_label ); ?>
						</a>
					<?php endforeach; ?>
				</div>
				<?php $this->render_tab_help_link( $active_tab, $active_subtab ); ?>
			</nav>

			<form class="perflocale-settings-tabs-mobile" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="perflocale-settings" />
				<label class="perflocale-settings-tabs-mobile__label" for="perflocale-settings-tab-select">
					<?php echo esc_html__( 'Settings section:', 'perflocale' ); ?>
				</label>
				<select
					id="perflocale-settings-tab-select"
					name="tab"
					class="perflocale-settings-tabs-mobile__select"
				>
					<?php foreach ( $this->tabs as $tab_key => $tab_label ) : ?>
						<?php if ( isset( self::SUBTABS[ $tab_key ] ) ) : ?>
							<optgroup label="<?php echo esc_attr( $tab_label ); ?>">
								<?php foreach ( $this->subtab_labels( $tab_key ) as $sub_key => $sub_label ) : ?>
									<?php // "tab__subtab": a GET form sends one value; route() splits it. ?>
									<option value="<?php echo esc_attr( 'general' === $sub_key ? $tab_key : $tab_key . '__' . $sub_key ); ?>" <?php selected( $active_tab === $tab_key && $active_subtab === $sub_key ); ?>>
										<?php echo esc_html( $sub_label ); ?>
									</option>
								<?php endforeach; ?>
							</optgroup>
						<?php else : ?>
							<option
								value="<?php echo esc_attr( $tab_key ); ?>"
								<?php selected( $active_tab, $tab_key ); ?>
							>
								<?php echo esc_html( $tab_label ); ?>
							</option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button perflocale-settings-tabs-mobile__go"><?php echo esc_html__( 'Go', 'perflocale' ); ?></button>
			</form>

			<?php
			if ( isset( self::SUBTABS[ $active_tab ] ) ) {
				self::render_subtabs( $active_tab, $this->tabs[ $active_tab ], $this->subtab_labels( $active_tab ), $active_subtab );
			}
			?>

			<?php if ( $active_tab === 'export-import' ) : ?>
				<?php $this->render_export_import_tab(); ?>
			<?php elseif ( $active_tab === 'integrations' ) : ?>
				<?php $this->render_addons_tab(); ?>
			<?php elseif ( 'url-bases' === $active_subtab ) : ?>
				<?php ( new \PerfLocale\Admin\UrlBases\Tab() )->render(); ?>
			<?php elseif ( 'bulk' === $active_subtab ) : ?>
				<?php // Buttons only: nothing to save, so no form and no Save button. ?>
				<table class="form-table" role="presentation">
					<?php $this->render_translation_tab( 'bulk' ); ?>
				</table>
			<?php elseif ( ! $this->row_read ) : ?>
				<?php self::render_unread_notice(); ?>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( self::tab_url( $active_tab, $active_subtab ) ); ?>">
				<?php wp_nonce_field( 'perflocale_save_settings' ); ?>
				<input type="hidden" name="perflocale_settings_tab" value="<?php echo esc_attr( $active_tab ); ?>">
				<?php if ( '' !== $active_subtab ) : ?>
					<input type="hidden" name="perflocale_settings_subtab" value="<?php echo esc_attr( $active_subtab ); ?>">
				<?php endif; ?>

				<?php if ( 'performance' === $active_tab ) : ?>
					<?php // Headed sections, each with its own table. ?>
					<?php $this->render_performance_tab(); ?>
				<?php else : ?>
				<table class="form-table" role="presentation">
					<?php
					match ( $active_tab ) {
						'url-routing' => $this->render_url_routing_tab( $active_subtab ),
						'translation' => $this->render_translation_tab( $active_subtab ),
						'seo' => $this->render_seo_tab(),
						'language-switcher' => $this->render_language_switcher_tab(),
						'advanced' => $this->render_advanced_tab(),
						default => $this->render_url_routing_tab( 'general' ),
					};
	?>
				</table>
				<?php endif; ?>

				<?php self::print_form_end(); ?>
				<?php submit_button(); ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
		remove_filter( 'pre_option_perflocale_settings', $pin );
	}

	/**
	 * The tab and subtab a request opens, old addresses included (tab=url-bases, tab=addons, the small-screen "tab__subtab").
	 *
	 * @param string $tab    Requested tab key.
	 * @param string $subtab Requested subtab key.
	 * @return array{0: string, 1: string} Tab, then subtab ('' for a tab without subtabs).
	 */
	public static function route( string $tab, string $subtab ): array {
		if ( 'url-bases' === $tab ) {
			[ $tab, $subtab ] = [ 'url-routing', 'url-bases' ];
		} elseif ( str_contains( $tab, '__' ) ) {
			[ $tab, $subtab ] = explode( '__', $tab, 2 );
		}

		if ( 'addons' === $tab ) {
			$tab = 'integrations';
		} elseif ( ! in_array( $tab, self::TABS, true ) ) {
			$tab = 'url-routing';
		}

		$subs = self::SUBTABS[ $tab ] ?? [];

		if ( [] === $subs ) {
			return [ $tab, '' ];
		}

		return [ $tab, in_array( $subtab, $subs, true ) ? $subtab : $subs[0] ];
	}

	/**
	 * The address of a tab or subtab.
	 *
	 * @param string $tab    Tab key.
	 * @param string $subtab Subtab key; '' or the first subtab gives the tab's own address.
	 * @return string
	 */
	public static function tab_url( string $tab, string $subtab = '' ): string {
		$url = 'admin.php?page=perflocale-settings&tab=' . $tab;

		if ( '' !== $subtab && $subtab !== ( self::SUBTABS[ $tab ][0] ?? '' ) ) {
			$url .= '&subtab=' . $subtab;
		}

		return admin_url( $url );
	}

	/**
	 * Subtab labels of a tab, in order.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, string>
	 */
	private function subtab_labels( string $tab ): array {
		$labels = [
			'general'        => __( 'General', 'perflocale' ),
			'redirects'      => __( 'Visitor Redirects', 'perflocale' ),
			'url-bases'      => __( 'URL Bases', 'perflocale' ),
			'content-resync' => __( 'Content ReSync', 'perflocale' ),
			'bulk'           => __( 'Bulk Translation', 'perflocale' ),
		];

		$out = [];

		foreach ( self::SUBTABS[ $tab ] ?? [] as $key ) {
			$out[ $key ] = $labels[ $key ];
		}

		return $out;
	}

	/**
	 * The subtab row under a tab (the `perflocale-subtabs` component).
	 *
	 * @param string                $tab       Tab key.
	 * @param string                $tab_label Tab label, for the row's accessible name.
	 * @param array<string, string> $items     Subtab key => label.
	 * @param string                $active    Active subtab key.
	 * @return void
	 */
	private static function render_subtabs( string $tab, string $tab_label, array $items, string $active ): void {
		?>
		<nav class="perflocale-subtabs" aria-label="<?php echo esc_attr( $tab_label ); ?>">
			<?php foreach ( $items as $key => $label ) : ?>
				<?php // The old #perflocale-content-resync links land here; admin-settings.js opens the subtab. ?>
				<a class="perflocale-subtabs__item<?php echo $key === $active ? ' is-active' : ''; ?>" href="<?php echo esc_url( self::tab_url( $tab, $key ) ); ?>"<?php echo $key === $active ? ' aria-current="page"' : ''; ?><?php echo 'content-resync' === $key ? ' id="perflocale-content-resync"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Sanitizes the GeoIP country-mapping input into `[ slug => "AA,BB" ]`.
	 *
	 * The default language (a mapping for it over-redirects), inactive slugs and non-`[A-Z]{2}` codes
	 * are dropped; a row left as printed, or not printed, keeps the stored one (merge_language_map(), at write).
	 *
	 * @param mixed $input Raw POSTed value (expected: assoc array).
	 * @return \Closure(): array<string, string>
	 */
	private function sanitize_geo_country_map( $input ): \Closure {
		if ( ! is_array( $input ) ) {
			$input = [];
		}

		$cache        = \PerfLocale\Plugin::get_instance()->get( 'cache' );
		$repo         = new \PerfLocale\Database\Repository\LanguageRepository( $cache );
		$default      = $repo->get_default();
		$default_slug = is_object( $default ) && ! empty( $default->slug ) ? (string) $default->slug : '';

		$active_slugs = [];
		foreach ( $repo->get_active() as $l ) {
			if ( ! empty( $l->slug ) ) {
				$active_slugs[ (string) $l->slug ] = true;
			}
		}

		$out     = [];
		$changed = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by extract_tab_values(); compared only.
		$orig = isset( $_POST['geo_country_map_orig'] ) ? (array) wp_unslash( $_POST['geo_country_map_orig'] ) : [];

		foreach ( wp_unslash( $input ) as $slug => $raw ) {
			if ( isset( $orig[ $slug ] ) && $raw === $orig[ $slug ] ) {
				continue;
			}

			$slug = (string) $slug;

			// Never store the default language's mapping, whatever was posted: the UI only hides its row.
			if ( $default_slug !== '' && $slug === $default_slug ) {
				continue;
			}

			// Only active languages can have a mapping.
			if ( ! isset( $active_slugs[ $slug ] ) ) {
				continue;
			}

			$changed[] = $slug;
			$raw       = is_scalar( $raw ) ? (string) $raw : '';
			$codes     = [];

			foreach ( explode( ',', $raw ) as $token ) {
				$token = strtoupper( trim( $token ) );

				if ( preg_match( '/^[A-Z]{2}$/', $token ) ) {
					$codes[ $token ] = true; // de-dupe
				}
			}

			if ( $codes !== [] ) {
				$out[ $slug ] = implode( ',', array_keys( $codes ) );
			}
		}

		return fn(): array => self::merge_language_map( array_filter( (array) $this->settings->get( 'geo_country_map', [] ), 'is_string' ), $out, $changed );
	}

	/**
	 * The fallback chains to store: a chain left as printed keeps the stored one, a changed one the stored targets that had no chip.
	 *
	 * @return \Closure(): array<string, array<int, string>>
	 */
	private function posted_language_fallbacks(): \Closure {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by extract_tab_values(); slugs and targets pass sanitize_key() below.
		$rows = isset( $_POST['language_fallbacks'] ) && is_array( $_POST['language_fallbacks'] ) ? wp_unslash( $_POST['language_fallbacks'] ) : [];
		$orig = isset( $_POST['language_fallbacks_orig'] ) && is_array( $_POST['language_fallbacks_orig'] ) ? wp_unslash( $_POST['language_fallbacks_orig'] ) : [];
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$posted  = [];
		$changed = [];

		// A form without any printed value: every active language counts as a printed row and chip (the editor needs two).
		$active = [] === $orig && null === self::rendered( 'language_fallbacks' ) ? array_filter( array_column( \PerfLocale\Plugin::get_instance()->lang_repo()->get_active(), 'slug' ), 'is_string' ) : [];
		$active = count( $active ) > 1 ? array_fill_keys( $active, true ) : [];

		// A chain with no chip left posts nothing but the value it was printed with.
		foreach ( array_keys( $rows + $orig + $active ) as $slug ) {
			$row = \PerfLocale\Util\Scalar::strings( $rows[ $slug ] ?? [] );

			if ( isset( $orig[ $slug ] ) && implode( ',', $row ) === $orig[ $slug ] ) {
				continue;
			}

			$slug = sanitize_key( (string) $slug );
			$row  = array_values( array_filter( array_map( 'sanitize_key', $row ) ) );

			if ( '' === $slug ) {
				continue;
			}

			$changed[] = $slug;

			if ( [] !== $row ) {
				$posted[ $slug ] = $row;
			}
		}

		// Every printed row is an active language, and those are the chips a row could show.
		$chips = array_map( 'strval', array_keys( $orig + $active ) );

		return function () use ( $posted, $changed, $chips ): array {
			/** @var array<int|string, array<int, string>> $stored */
			$stored = array_filter( (array) $this->settings->get( 'language_fallbacks', [] ), 'is_array' );

			return self::merge_language_map( $stored, self::keep_unrendered_fallback_targets( $posted, $stored, $changed, $chips ), $changed );
		};
	}

	/**
	 * The auto-translate targets to store, judged on the stored ones and the languages active when the save writes.
	 *
	 * @param array<int, string> $ticked Entries posted ticked.
	 * @return array<int, string>|null
	 */
	private function merge_mt_targets( array $ticked ): ?array {
		/** @var \PerfLocale\Router\LanguageRouter $router */
		$router  = \PerfLocale\Plugin::get_instance()->get( 'router' );
		/** @var object{slug: string}|null $default */
		$default = $router->get_default_language();
		$active  = array_diff( array_filter( array_column( $router->get_active_languages(), 'slug' ), 'is_string' ), [ $default->slug ?? '' ] );

		return self::mt_targets_to_store(
			(array) $this->settings->get( 'mt_auto_translate_languages', [] ),
			$active,
			self::rendered( 'mt_auto_translate_languages' ) ?? [],
			self::rendered( 'mt_auto_translate_languages_ticked' ),
			$ticked
		);
	}

	/**
	 * The stored targets with this person's ticks applied: [] = every language, also later ones; MT_SCOPE_NONE = none.
	 *
	 * Every added target costs money, so only a tick made on this form adds one.
	 *
	 * @param array<int|string, mixed> $stored Stored targets.
	 * @param array<int, string>       $active Active languages without the default.
	 * @param array<int, string>       $boxes  Boxes the form printed.
	 * @param array<int, string>|null  $was    Boxes printed ticked; null without the marker.
	 * @param array<int, string>       $now    Boxes posted ticked.
	 * @return array<int, string>|null Null: do not write.
	 */
	private static function mt_targets_to_store( array $stored, array $active, array $boxes, ?array $was, array $now ): ?array {
		$none    = [ \PerfLocale\Settings::MT_SCOPE_NONE ];
		$every   = [] === $stored;
		$targets = $every ? $active : array_diff( array_filter( $stored, 'is_string' ), $none );
		$added   = array_diff( $now, $was ?? $now );
		$removed = array_diff( $was ?? [], $now );

		if ( null === $was ) {
			// What the form showed is unknown: it only narrows, and with no language to choose it says nothing.
			if ( [] === $active ) {
				return null;
			}

			$targets = array_intersect( $targets, $now );
		} elseif ( [] === $added && [] === $removed ) {
			return null;
		} elseif ( [] === $now ) {
			return $none;
		} else {
			$targets = array_unique( array_merge( array_diff( $targets, $removed ), array_intersect( $added, $active ) ) );
		}

		if ( [] === $targets ) {
			return $none;
		}

		// "Every language" stays while nobody unticked one, and is new only when this person ticked every box of a complete form.
		$all_ticked = null !== $was && [] === array_diff( $boxes, $now ) && [] === array_diff( $active, $boxes );

		return [] === array_diff( $active, $targets ) && ( ( $every && [] === $removed ) || $all_ticked ) ? [] : array_values( $targets );
	}

	/**
	 * Merge a posted per-language map onto the stored one.
	 *
	 * Changed rows come from the post (blank removes), others stay as stored, and the stored key order is kept so an
	 * unchanged save writes the same array.
	 *
	 * @template T
	 * @param array<int|string, T> $stored  Stored map.
	 * @param array<int|string, T> $posted  Changed rows, sanitized, without blank ones.
	 * @param array<int, string>   $changed Slugs whose row was changed.
	 * @return array<string, T>
	 */
	private static function merge_language_map( array $stored, array $posted, array $changed ): array {
		$out = [];

		foreach ( $stored as $slug => $value ) {
			$slug = (string) $slug;

			if ( isset( $posted[ $slug ] ) ) {
				$out[ $slug ] = $posted[ $slug ];
			} elseif ( ! in_array( $slug, $changed, true ) ) {
				$out[ $slug ] = $value;
			}
		}

		foreach ( $posted as $slug => $value ) {
			if ( ! array_key_exists( (string) $slug, $out ) ) {
				$out[ (string) $slug ] = $value;
			}
		}

		return $out;
	}

	/**
	 * A value Settings::update() builds when it writes: $build( $posted ), with get() answering from the row it read.
	 *
	 * @template TPosted
	 * @template TValue
	 * @param mixed    $posted The posted part, read now.
	 * @param \Closure $build  Builds the value to store from $posted and the stored settings.
	 * @phpstan-param TPosted $posted
	 * @phpstan-param \Closure(TPosted): TValue $build
	 * @return \Closure(): TValue
	 */
	private static function at_write( mixed $posted, \Closure $build ): \Closure {
		return static fn(): mixed => $build( $posted );
	}

	/**
	 * The settings row for this page, read past every cache; null when absent. False for a failed or undecodable read:
	 * the page then prints no save form, as saving the defaults it would show replaces the stored settings.
	 *
	 * @return array<mixed>|false|null
	 */
	private function read_row_for_print(): array|false|null {
		$read = \PerfLocale\Database\OptionRead::of( 'perflocale_settings' );
		$this->settings->reset_cache();

		if ( $read->failed ) {
			return false;
		}

		if ( null === $read->bytes ) {
			return null;
		}

		$row = maybe_unserialize( $read->bytes );

		return is_array( $row ) ? $row : false;
	}

	/**
	 * The notice printed in place of a settings form when the stored settings could not be read.
	 *
	 * @return void
	 */
	private static function render_unread_notice(): void {
		?>
		<div class="notice notice-error inline">
			<p><?php echo esc_html__( 'Settings could not be read, so this page cannot be saved. Reload the page.', 'perflocale' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Print the marker of a control the tab prints only in some states; the save reads it with rendered().
	 *
	 * @param string             $field Marker name.
	 * @param array<int, string> $rows  Rows the control printed (of a tick list: the ticked ones); none for a single control.
	 * @return void
	 */
	private static function print_rendered( string $field, array $rows = [] ): void {
		foreach ( [] === $rows ? [ '' ] : $rows as $row ) {
			echo '<input type="hidden" name="perflocale_rendered[' . esc_attr( $field ) . ']' . ( '' === $row ? '' : '[]' ) . '" value="' . esc_attr( '' === $row ? '1' : $row ) . '">';
		}
	}

	/**
	 * Print the last field of a settings form: PHP drops input past max_input_vars in order, so a save without it was cut
	 * short (extract_tab_values()).
	 *
	 * @return void
	 */
	private static function print_form_end(): void {
		echo '<input type="hidden" name="perflocale_form_end" value="1">';
	}

	/**
	 * What the posted form printed of a conditional control: its rows, [] for a single control, null when not printed.
	 * The form's fact, not the stored state: that may have changed since the form was printed.
	 *
	 * @param string $field Marker name.
	 * @return array<int, string>|null
	 */
	private static function rendered( string $field ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by extract_tab_values(); rows pass sanitize_text_field() below.
		$all = isset( $_POST['perflocale_rendered'] ) ? wp_unslash( $_POST['perflocale_rendered'] ) : null;

		if ( ! is_array( $all ) || ! isset( $all[ $field ] ) ) {
			return null;
		}

		return is_array( $all[ $field ] ) ? array_values( array_filter( array_map( 'sanitize_text_field', \PerfLocale\Util\Scalar::strings( $all[ $field ] ) ), static fn( string $row ): bool => '' !== $row ) ) : [];
	}

	/**
	 * Print what a field was printed with; the save compares it (unchanged()).
	 *
	 * @internal
	 *
	 * @param string $field Field name.
	 * @param string $value Value the field shows.
	 * @param string $row   Language slug of a per-language field.
	 * @return void
	 */
	public static function print_orig( string $field, string $value, string $row = '' ): void {
		echo '<input type="hidden" name="' . esc_attr( $field . '_orig' . ( '' === $row ? '' : '[' . $row . ']' ) ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Whether the form posted a field back as it printed it (print_orig()): no edit, so the value stored now stays.
	 *
	 * @internal
	 *
	 * @param string $field Field name.
	 * @return bool
	 */
	public static function unchanged( string $field ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nonce checked by the callers; compared only.
		return isset( $_POST[ $field ], $_POST[ $field . '_orig' ] ) && $_POST[ $field ] === $_POST[ $field . '_orig' ];
	}

	/**
	 * The addresses this form approves for a network-supplied key (MtAddressMark::on_save()): typed over the printed one,
	 * or the box beside it ticked.
	 *
	 * @return array<string, bool|string>|null Provider id => true (typed) or the box value; null for none.
	 */
	private static function posted_address_allow(): ?array {
		$allow = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by extract_tab_values(); each value is only compared with hash_equals().
		$boxes = isset( $_POST['mt_address_allow'] ) ? wp_unslash( $_POST['mt_address_allow'] ) : [];

		foreach ( \PerfLocale\MachineTranslation\MtAddressMark::PROVIDERS as $provider => [ $url_key ] ) {
			// Without the printed value nothing says the address was typed.
			if ( isset( $_POST[ $url_key ], $_POST[ $url_key . '_orig' ] ) && ! self::unchanged( $url_key ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
				$allow[ $provider ] = true;
			} elseif ( is_array( $boxes ) && is_string( $boxes[ $provider ] ?? null ) ) {
				$allow[ $provider ] = $boxes[ $provider ];
			}
		}

		return [] === $allow ? null : $allow;
	}

	/**
	 * Print the box that lets a super admin approve the stored address for a network-supplied key; only while one is held back.
	 *
	 * @param string $provider Provider id.
	 * @return void
	 */
	private function render_address_box( string $provider ): void {
		$box = is_multisite() ? \PerfLocale\MachineTranslation\MtAddressMark::box( $this->settings, $provider ) : '';

		if ( '' !== $box ) {
			/* translators: %s: host name, for example translate.example.com */
			$label = sprintf( __( 'Send the network\'s API key to %s.', 'perflocale' ), \PerfLocale\MachineTranslation\MtAddressMark::box_host( $this->stored_string( \PerfLocale\MachineTranslation\MtAddressMark::PROVIDERS[ $provider ][0], '' ) ) );
			?>
			<p><label><input type="checkbox" name="mt_address_allow[<?php echo esc_attr( $provider ); ?>]" value="<?php echo esc_attr( $box ); ?>"> <?php echo esc_html( $label ); ?></label></p>
			<?php
		}
	}

	/**
	 * The value of an on/off box to store: null (keep the stored one) while it is as printed (print_orig(): '1' or '').
	 *
	 * @internal
	 *
	 * @param string $field Field name.
	 * @return bool|null
	 */
	public static function box( string $field ): ?bool {
		$ticked = isset( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by extract_tab_values().

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nonce checked by extract_tab_values(); compared only.
		return isset( $_POST[ $field . '_orig' ] ) && ( $ticked ? '1' : '' ) === $_POST[ $field . '_orig' ] ? null : $ticked;
	}

	/**
	 * The per-language currency box: ticked on a form without the table (no language to show, or none read) it does not
	 * switch on over rows stored now, whose rates the form never showed. Off always saves.
	 *
	 * @param string $tab Settings tab posted.
	 * @return bool|\Closure|null
	 */
	private function currency_switch( string $tab ): bool|\Closure|null {
		$box = self::box( 'wc_currency_per_lang' );

		return true === $box && ! self::currency_table_edit( $tab )
			? function (): ?bool {
				$rows                  = ! empty( $this->settings->get( 'wc_currencies' ) );
				self::$switch_kept_off = $rows && empty( $this->settings->get( 'wc_currency_per_lang' ) );

				return $rows ? null : true;
			}
			: $box;
	}

	/**
	 * A stored string setting, for a field the tab does not always render.
	 *
	 * @param string $key      Settings key.
	 * @param string $fallback Value when nothing usable is stored.
	 * @return string
	 */
	private function stored_string( string $key, string $fallback ): string {
		$value = $this->settings->get( $key, $fallback );

		return is_scalar( $value ) ? (string) $value : $fallback;
	}

	/**
	 * The redirect priority order to store from a URL & Routing save.
	 *
	 * The form renders chips only for enabled methods; a reordered post is written into the positions
	 * its methods hold, so a method without a chip keeps its place.
	 *
	 * @param array<int, string> $posted Sanitized posted order.
	 * @return array<int, string>
	 */
	private function merge_redirect_priority_order( array $posted ): array {
		$stored    = array_values( array_filter( (array) $this->settings->get( 'redirect_priority_order' ), 'is_string' ) );
		$effective = array_values( array_filter( (array) $this->settings->get_redirect_priority_order(), 'is_string' ) );
		$posted    = array_values( array_intersect( array_unique( $posted ), $effective ) );
		$rendered  = array_values( array_intersect( $effective, $posted ) );

		if ( $posted === $rendered ) {
			return $stored;
		}

		$queue = $posted;
		$out   = [];

		foreach ( $effective as $method ) {
			$out[] = in_array( $method, $posted, true ) ? (string) array_shift( $queue ) : $method;
		}

		return $out;
	}

	/**
	 * A tick list to store: the stored one with the boxes this person ticked or unticked applied, in stored order.
	 *
	 * A box left as printed changes nothing, so a tick saved elsewhere, an entry without a box and one only an add-on
	 * filter ticks all stay as they are.
	 *
	 * @param array<int, string>       $ticked  Entries posted ticked.
	 * @param array<int, string>       $printed Entries the form printed ticked (print_rendered()).
	 * @param array<int|string, mixed> $stored  Stored list.
	 * @return array<int, string>
	 */
	private static function merge_ticks( array $ticked, array $printed, array $stored ): array {
		$stored = array_filter( $stored, static fn( $name ): bool => is_string( $name ) && $name !== '' );

		return array_values( array_unique( array_merge( array_diff( $stored, array_diff( $printed, $ticked ) ), array_diff( $ticked, $printed ) ) ) );
	}

	/**
	 * The entries a tick list was printed with ticked: its marker, else what the site offers now, judged on the stored list.
	 *
	 * @param string                    $field     Field name.
	 * @param array<int|string, mixed>  $stored    Stored list.
	 * @param array<int, string>        $offered   Entries that have a box now.
	 * @param array<int|string, string> $effective The filtered list: an entry only a filter ticks is no new tick.
	 * @return array<int, string>
	 */
	private static function printed_ticks( string $field, array $stored, array $offered, array $effective = [] ): array {
		$stored = array_filter( $stored, 'is_string' );

		return self::rendered( $field ) ?? array_values( array_merge( array_intersect( $offered, $stored ), array_diff( array_filter( $effective, 'is_string' ), $stored ) ) );
	}

	/**
	 * The posted entries of a tick list.
	 *
	 * @param string $field Field name.
	 * @return array<int, string>
	 */
	private static function ticked( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by extract_tab_values(); sanitized here.
		return array_values( array_filter( array_map( 'sanitize_text_field', \PerfLocale\Util\Scalar::strings( wp_unslash( $_POST[ $field ] ?? [] ) ) ), static fn( string $entry ): bool => '' !== $entry ) );
	}

	/**
	 * Keep a changed fallback chain's targets that had no chip on the form.
	 *
	 * The editor shows chips for active targets only; a stored inactive target returns to its position.
	 *
	 * @param array<string, array<int, string>> $posted  Changed rows without empty ones.
	 * @param array<int|string, mixed>          $stored  Stored fallback map.
	 * @param array<int, string>                $changed Slugs whose row was changed.
	 * @param array<int, string>                $chips   Targets the form could show a chip for.
	 * @return array<string, array<int, string>>
	 */
	private static function keep_unrendered_fallback_targets( array $posted, array $stored, array $changed, array $chips ): array {
		foreach ( $changed as $slug ) {
			$row = $posted[ $slug ] ?? [];

			foreach ( array_values( (array) ( $stored[ $slug ] ?? [] ) ) as $position => $target ) {
				if ( ! is_string( $target ) || $target === '' || in_array( $target, $chips, true ) || in_array( $target, $row, true ) ) {
					continue;
				}

				array_splice( $row, min( $position, count( $row ) ), 0, [ $target ] );
			}

			if ( $row !== [] ) {
				$posted[ $slug ] = $row;
			}
		}

		return $posted;
	}

	/**
	 * Render a right-aligned "Help" nav-tab inside the settings tab bar.
	 *
	 * Opens the docs page of the active tab or subtab in a new tab; unknown tabs get the docs index.
	 *
	 * @param string $active_tab    Active settings tab key.
	 * @param string $active_subtab Active subtab key, '' for none.
	 * @return void
	 */
	private function render_tab_help_link( string $active_tab, string $active_subtab = '' ): void {
		$map = [
			'url-routing'       => 'https://perflocale.com/docs/url-routing/',
			'redirects'         => 'https://perflocale.com/docs/url-routing/#detection-order',
			'url-bases'         => 'https://perflocale.com/docs/url-bases/',
			'translation'       => 'https://perflocale.com/docs/content-translation/',
			'seo'               => 'https://perflocale.com/docs/seo/',
			'performance'       => 'https://perflocale.com/docs/production-tuning/',
			'language-switcher' => 'https://perflocale.com/docs/language-switcher/',
			'integrations'      => 'https://perflocale.com/docs/addons/',
			'export-import'     => 'https://perflocale.com/docs/export-import/',
			'advanced'          => 'https://perflocale.com/docs/hooks/',
		];

		$url = $map[ $active_subtab ] ?? $map[ $active_tab ] ?? 'https://perflocale.com/docs/';

		?>
		<a href="<?php echo esc_url( $url ); ?>"
			target="_blank"
			rel="noopener"
			class="nav-tab perflocale-help-tab perflocale-btn-icon perflocale-btn-icon--md"
			title="<?php echo esc_attr__( 'Open documentation for this tab in a new window', 'perflocale' ); ?>">
			<span class="dashicons dashicons-editor-help"></span>
			<?php echo esc_html__( 'Help', 'perflocale' ); ?>
		</a>
		<?php
	}

	/**
	 * The geo_database_path to save; the admin class loads only for a changed path.
	 *
	 * @param string|null $typed Posted path, unslashed, not sanitized; null when the form has no such field.
	 * @return string|null Null for no field, an unchanged or a refused path: the stored path stays.
	 */
	private function geo_database_path( ?string $typed ): ?string {
		if ( null === $typed ) {
			return null;
		}

		$stored = $this->stored_string( 'geo_database_path', '' );

		// Over 1,024 bytes as typed skips the unchanged shortcuts: to_store() refuses it.
		if ( '' !== $stored && strlen( $typed ) <= 1024 ) {
			$posted = trim( sanitize_text_field( $typed ) );

			require_once __DIR__ . '/../../Util/FilePath.php';

			// The field shows full( stored ); posted back unchanged (on Windows in either separator), nothing is written.
			if ( $posted === $stored || \PerfLocale\Util\FilePath::local( $posted ) === \PerfLocale\Util\FilePath::local( \PerfLocale\Router\GeoDatabaseSource::full( $stored ) ) ) {
				return null;
			}
		}

		require_once __DIR__ . '/../SiteHealth/GeoDatabase.php';

		return \PerfLocale\Admin\SiteHealth\GeoDatabase::to_store( $typed );
	}

	/**
	 * Per-language domain table: used in domain mode only, but printed hidden in every mode (admin-settings.js toggles it).
	 * Each row posts its value and the value it was printed with, signed as one set; no inputs when a read failed.
	 *
	 * @param string $url_mode Stored URL mode.
	 * @return void
	 */
	private function render_domain_table( string $url_mode ): void {
		require_once __DIR__ . '/../DomainRows.php';
		$form      = \PerfLocale\Admin\DomainRows::form();
		$base_host = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'example.com';
		$printed   = [];
		$heading   = __( 'Domain', 'perflocale' );
		?>
		<div id="perflocale-domain-config" style="margin-top:12px;"<?php echo 'domain' !== $url_mode ? ' hidden' : ''; ?>>
			<p class="description" style="margin-bottom:8px;">
				<?php echo esc_html__( 'Configure the domain for each language. DNS must be pointed to this server.', 'perflocale' ); ?>
			</p>
			<?php if ( null === $form ) : ?>
				<p class="notice notice-error inline"><?php echo esc_html__( 'The languages or their stored domains could not be read, so the domains are not shown. Saving keeps the stored domains. Reload this page to edit them.', 'perflocale' ); ?></p>
			<?php else : ?>
				<table class="widefat fixed perflocale-stack" style="max-width:500px;">
					<caption class="screen-reader-text"><?php echo esc_html__( 'Per-language domain mapping.', 'perflocale' ); ?></caption>
					<thead>
						<tr>
							<th scope="col" style="padding-left:8px;"><?php echo esc_html__( 'Language', 'perflocale' ); ?></th>
							<th scope="col"><?php echo esc_html( $heading ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $form[0] as $lang ) :
							$slug = is_string( $lang->slug ?? null ) ? $lang->slug : '';

							if ( '' === $slug ) {
								continue;
							}

							$printed[ $slug ] = $form[1][ $slug ] ?? '';
							?>
							<tr>
								<td style="padding-left:8px;"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::flagged( $lang ) ); ?></td>
								<td data-colname="<?php echo esc_attr( $heading ); ?>">
									<input type="text" name="language_domains[<?php echo esc_attr( $slug ); ?>]" aria-label="<?php echo esc_attr( \PerfLocale\Admin\LanguageLabel::get( $lang ) . ': ' . $heading ); ?>" value="<?php echo esc_attr( $printed[ $slug ] ); ?>" placeholder="<?php echo esc_attr( $base_host ); ?>" class="regular-text" style="width:100%;">
									<input type="hidden" name="language_domains_orig[<?php echo esc_attr( $slug ); ?>]" value="<?php echo esc_attr( $printed[ $slug ] ); ?>">
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<input type="hidden" name="language_domains_token" value="<?php echo esc_attr( \PerfLocale\Admin\DomainRows::token( $printed ) ); ?>">
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Extract and sanitize settings values from POST data for a specific tab.
	 *
	 * @param string $tab Active tab key.
	 * @return array<string, mixed> Sanitized values.
	 */
	public function extract_tab_values( string $tab ): array {
		// AdminController::on_admin_init() verifies the nonce first; this repeat puts a nonce check next
		// to the $_POST reads for Plugin Check.
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'perflocale_save_settings' ) ) {
			return [];
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		self::$currency_refusal = '';
		self::$switch_kept_off  = false;

		// A form cut short reads as fields left empty: the whole save is refused before any of them is read.
		$max = (int) ini_get( 'max_input_vars' );

		if ( ! isset( $_POST['perflocale_form_end'] ) && $max > 0 && count( $_POST, COUNT_RECURSIVE ) >= $max ) {
			self::$currency_refusal = 'form-cut';
			return [];
		}
		// The edge hint ticked on a form without its marker: printed by an older version, the tick would be lost unseen.
		if ( 'url-routing' === $tab && isset( $_POST['redirect_edge_hint_enabled'] ) && null === self::rendered( 'redirect_edge_hint_enabled' ) ) {
			self::$currency_refusal = 'store-currency';
			return [];
		}

		// A value built from the stored settings is a \Closure that Settings::update() runs on the row its write read:
		// get() here may have served the defaults. A null value (a field the form did not print) keeps the stored one.
		$values = [];

		// Include entries the ReSync fields printed; null when they were not printed.
		$resync_offered = 'translation' === $tab ? self::rendered( 'resync_included' ) : null;

		match ( $tab ) {
			'url-routing' => $values = [
				// Null (dropped below) when absent or unknown: a truncated form keeps the stored mode.
				'url_mode'                   => isset( $_POST['url_mode'] ) && in_array( $_POST['url_mode'], [ 'subdirectory', 'subdomain', 'domain', 'query' ], true ) ? sanitize_key( wp_unslash( $_POST['url_mode'] ) ) : null,
				'url_prefix_type'            => isset( $_POST['url_prefix_type'] ) && in_array( $_POST['url_prefix_type'], [ 'slug', 'locale' ], true ) ? sanitize_key( wp_unslash( $_POST['url_prefix_type'] ) ) : 'slug',
				'hide_default_prefix'        => isset( $_POST['hide_default_prefix'] ),
				'redirect_browser_lang'      => isset( $_POST['redirect_browser_lang'] ),
				'redirect_geo_enabled'       => isset( $_POST['redirect_geo_enabled'] ),
				'geo_provider'               => isset( $_POST['geo_provider'] ) ? sanitize_key( wp_unslash( $_POST['geo_provider'] ) ) : null,
				'geo_cache_hours'            => isset( $_POST['geo_cache_hours'] ) ? absint( $_POST['geo_cache_hours'] ) : 24,
				'geo_database_path'          => $this->geo_database_path( isset( $_POST['geo_database_path'] ) && is_string( $_POST['geo_database_path'] ) ? wp_unslash( $_POST['geo_database_path'] ) : null ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized after the length check (geo_database_path(), to_store()).
				'geo_country_map'            => $this->sanitize_geo_country_map( $_POST['geo_country_map'] ?? [] ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitize_geo_country_map handles unslash + per-key sanitisation.
				'missing_translation_action' => isset( $_POST['missing_translation_action'] ) && in_array( $_POST['missing_translation_action'], \PerfLocale\Settings::MISSING_ACTIONS, true ) ? sanitize_key( wp_unslash( $_POST['missing_translation_action'] ) ) : 'show_default',
				'language_fallbacks'         => $this->posted_language_fallbacks(),
				'cookie_lifetime'            => isset( $_POST['cookie_lifetime'] ) ? absint( $_POST['cookie_lifetime'] ) : 365,
				'disable_language_cookie'    => isset( $_POST['disable_language_cookie'] ),
				'excluded_paths'             => isset( $_POST['excluded_paths'] ) ? array_map( 'sanitize_text_field', array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['excluded_paths'] ) ) ) ) ) ) : [],
				// Never taken from here: DomainRows::judge() keeps the changed rows for the locked write.
				'language_domains'           => [],
				// Printed only while edge integration is on: without its marker an absent box is not an untick.
				'redirect_edge_hint_enabled' => null === self::rendered( 'redirect_edge_hint_enabled' ) ? null : isset( $_POST['redirect_edge_hint_enabled'] ),
				// Chip order; Settings::get_redirect_priority_order() also drops unknowns, dedupes and backfills.
				'redirect_priority_order'    => isset( $_POST['redirect_priority_order'] )
					? self::at_write( array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['redirect_priority_order'] ) ) ) ), $this->merge_redirect_priority_order( ... ) )
					: null,
			],
			'translation' => $values = array_merge(
				[
					// `attachment` counts as printed ticked: the tab never offers it and a stored one is not kept.
					'translatable_post_types'    => self::at_write(
						self::pair_block_template_types( self::ticked( 'translatable_post_types' ) ),
						function ( $ticked ): array {
							$stored  = (array) $this->settings->get( 'translatable_post_types', [] );
							$offered = array_map( 'strval', array_merge( ...array_map( 'array_keys', $this->translation_tab_post_types() ) ) );
							$printed = self::printed_ticks( 'translatable_post_types', $stored, $offered, $this->settings->get_translatable_post_types() );

							return self::pair_block_template_types( self::merge_ticks( $ticked, array_merge( [ 'attachment' ], self::pair_block_template_types( $printed ) ), $stored ) );
						}
					),
					'translatable_taxonomies'    => self::at_write(
						self::ticked( 'translatable_taxonomies' ),
						function ( $ticked ): array {
							$stored  = (array) $this->settings->get( 'translatable_taxonomies', [] );
							$offered = array_map( 'strval', array_keys( get_taxonomies( [ 'public' => true ] ) ) );

							return self::merge_ticks( $ticked, self::printed_ticks( 'translatable_taxonomies', $stored, $offered, $this->settings->get_translatable_taxonomies() ), $stored );
						}
					),
					'default_translation_status' => isset( $_POST['default_translation_status'] ) && 'pending' === sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['default_translation_status'] ) ) ) ? 'pending' : 'draft', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() on the string, compared with 'pending' only.
					'auto_create_stubs'          => isset( $_POST['auto_create_stubs'] ),
					'sync_fields'                => $this->merge_sync_fields(),
					'translate_slugs'            => isset( $_POST['translate_slugs'] ),
					'sync_term_hierarchy'        => isset( $_POST['sync_term_hierarchy'] ),
					'content_link_mapping'       => isset( $_POST['content_link_mapping'] ),
					'resync_enabled'             => isset( $_POST['resync_enabled'] ),
				],
				// While Content ReSync is off its fields are not printed (no resync_included marker): the stored values are kept.
				null !== $resync_offered ? [
					// Stored as exclusions, so a type translated later is included; an exclusion the form did not offer is kept.
					'resync_excluded'        => self::at_write(
						isset( $_POST['resync_included'] ) ? array_values( array_filter( array_map( static fn ( string $entry ): string => sanitize_key( $entry ), \PerfLocale\Util\Scalar::strings( wp_unslash( $_POST['resync_included'] ) ) ) ) ) : [], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each entry passes sanitize_key(), and only entries the form offers are kept.
						fn( $included ): array => \PerfLocale\Resync\Scope::exclusions(
							$included,
							array_values( array_filter( (array) $this->settings->get( 'resync_excluded', [] ), 'is_string' ) ),
							array_values( array_intersect( $resync_offered, array_map( 'strval', array_keys( $this->resync_include_entries() ) ) ) )
						)
					),
					// "Machine translated" needs machine translation on, or is stored already; an unoffered value saves the default; no field keeps the stored one.
					'resync_changed_parts'   => isset( $_POST['resync_changed_parts'] ) ? self::at_write( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['resync_changed_parts'] ) ) ), fn( string $choice ): string => \PerfLocale\Resync\ResyncSettings::changed_parts_choice( $choice, $this->settings->mt_enabled() || 'machine' === $this->settings->get( 'resync_changed_parts' ) ) ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() on the string, then only the offered values are kept.
					'resync_match_threshold' => isset( $_POST['resync_match_threshold'] ) ? \PerfLocale\Resync\ResyncSettings::match_threshold_choice( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['resync_match_threshold'] ) ) ) ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() on the string, then only the offered values are kept.
					'resync_keep_exceptions' => isset( $_POST['resync_keep_exceptions'] ),
					// A value the form does not offer saves the default; a save without the field keeps the stored choice.
					'resync_person_blocks'   => isset( $_POST['resync_person_blocks'] ) ? \PerfLocale\Resync\ResyncSettings::person_blocks_choice( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['resync_person_blocks'] ) ) ) ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() on the string, then only the offered values are kept.
				] : []
			),
			// With MT off the tab prints only mt_enabled: the other fields are read only with their marker, or
			// unprinted fields would save as cleared and mt_auto_translate_languages as the no-language scope.
			'machine-translation' => $values = null !== self::rendered( 'mt_fields' ) ? [
				'mt_enabled'                   => self::box( 'mt_enabled' ),
				// The provider, addresses and limits: absent or posted back as printed keeps the stored value, which another save may have changed.
				'mt_provider'                  => isset( $_POST['mt_provider'] ) && ! self::unchanged( 'mt_provider' ) ? sanitize_text_field( wp_unslash( $_POST['mt_provider'] ) ) : null,
				'mt_deepl_api_key'             => isset( $_POST['mt_deepl_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_deepl_api_key'] ) ) : '',
				'mt_deepl_formality'           => isset( $_POST['mt_deepl_formality'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_deepl_formality'] ) ) : 'default',
				'mt_google_api_key'            => isset( $_POST['mt_google_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_google_api_key'] ) ) : '',
				'mt_microsoft_api_key'         => isset( $_POST['mt_microsoft_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_microsoft_api_key'] ) ) : '',
				'mt_microsoft_region'          => isset( $_POST['mt_microsoft_region'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_microsoft_region'] ) ) : 'global',
				// Keep malformed input distinct from an explicit clear until MicrosoftEndpoint::canonical() checks it.
				...array_map( static fn( mixed $v ): ?string => is_string( $v ) ? trim( wp_unslash( $v ) ) : null, array_intersect_key( $_POST, [ 'mt_microsoft_endpoint' => true ] ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by MicrosoftEndpoint::canonical() under the lock.
				'mt_libre_url'                 => isset( $_POST['mt_libre_url'] ) ? esc_url_raw( wp_unslash( $_POST['mt_libre_url'] ) ) : null,
				'mt_libre_api_key'             => isset( $_POST['mt_libre_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_libre_api_key'] ) ) : '',
				'mt_agency_url'                => isset( $_POST['mt_agency_url'] ) ? esc_url_raw( wp_unslash( $_POST['mt_agency_url'] ) ) : null,
				'mt_agency_api_key'            => isset( $_POST['mt_agency_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mt_agency_api_key'] ) ) : '',
				'mt_agency_batch'              => isset( $_POST['mt_agency_batch'] ),
				'mt_agency_max_chars'          => isset( $_POST['mt_agency_max_chars'] ) && ! self::unchanged( 'mt_agency_max_chars' ) ? ExternalAgencyProvider::max_chars_value( wp_unslash( $_POST['mt_agency_max_chars'] ) ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to an int in bounds by max_chars_value().
				'mt_auto_translate_on_publish' => self::box( 'mt_auto_translate_on_publish' ),
				'mt_auto_translate_languages'  => self::at_write( self::ticked( 'mt_auto_translate_languages' ), $this->merge_mt_targets( ... ) ),
				'mt_auto_translate_on_create'  => self::box( 'mt_auto_translate_on_create' ),
				'mt_monthly_char_limit'        => isset( $_POST['mt_monthly_char_limit'] ) && ! self::unchanged( 'mt_monthly_char_limit' ) ? absint( $_POST['mt_monthly_char_limit'] ) : null,
				'mt_bulk_strings_enabled'      => isset( $_POST['mt_bulk_strings_enabled'] ),
				'mt_meta_seo'                  => isset( $_POST['mt_meta_seo'] ),
				'mt_meta_seo_keywords'         => isset( $_POST['mt_meta_seo_keywords'] ),
				'mt_meta_custom_fields'        => isset( $_POST['mt_meta_custom_fields'] ),
				'mt_context_mode'              => isset( $_POST['mt_context_mode'] ) && in_array( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['mt_context_mode'] ) ) ), \PerfLocale\MachineTranslation\ContextSettings::MODES, true ) ? sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['mt_context_mode'] ) ) ) : 'off', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- One of ContextSettings::MODES after sanitize_key().
				'mt_context_neighbours'        => isset( $_POST['mt_context_neighbours'] ) ? max( \PerfLocale\MachineTranslation\ContextSettings::NEIGHBOURS_MIN, min( \PerfLocale\MachineTranslation\ContextSettings::NEIGHBOURS_MAX, absint( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['mt_context_neighbours'] ) ) ) ) ) : 2, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() and clamped.
				'mt_context_previous'          => isset( $_POST['mt_context_previous'] ),
				'mt_context_max_chars'         => isset( $_POST['mt_context_max_chars'] ) ? max( \PerfLocale\MachineTranslation\ContextSettings::MAX_CHARS_MIN, min( \PerfLocale\MachineTranslation\ContextSettings::MAX_CHARS_MAX, absint( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['mt_context_max_chars'] ) ) ) ) ) : 1500, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() and clamped.
			] : [
				'mt_enabled' => self::box( 'mt_enabled' ),
			],
			'seo' => $values                 = [
				'seo_hreflang_enabled'           => isset( $_POST['seo_hreflang_enabled'] ),
				'seo_hreflang_placement'         => isset( $_POST['seo_hreflang_placement'] ) ? sanitize_text_field( wp_unslash( $_POST['seo_hreflang_placement'] ) ) : 'head',
				'seo_x_default'                  => isset( $_POST['seo_x_default'] ),
				'seo_hreflang_include_fallbacks' => isset( $_POST['seo_hreflang_include_fallbacks'] ),
				'seo_sitemap_enabled'            => isset( $_POST['seo_sitemap_enabled'] ),
				'seo_og_locale'                  => isset( $_POST['seo_og_locale'] ),
				'seo_schema_enrichment_enabled'  => isset( $_POST['seo_schema_enrichment_enabled'] ),

				// Modern SEO & UX.
				'content_language_header'        => isset( $_POST['content_language_header'] ),
				'fallback_nosnippet'             => isset( $_POST['fallback_nosnippet'] ),
				'prerender_on_hover'             => isset( $_POST['prerender_on_hover'] ),
				'view_transitions_enabled'       => isset( $_POST['view_transitions_enabled'] ),
			],
			'language-switcher' => $values = [
				'switcher_template'          => isset( $_POST['switcher_template'] ) ? sanitize_text_field( wp_unslash( $_POST['switcher_template'] ) ) : 'flags_names',
				'switcher_display'           => isset( $_POST['switcher_display'] ) && in_array( $_POST['switcher_display'], [ 'inline', 'simple', 'dropdown' ], true ) ? sanitize_key( wp_unslash( $_POST['switcher_display'] ) ) : 'dropdown',
				'switcher_layout'            => isset( $_POST['switcher_layout'] ) && in_array( $_POST['switcher_layout'], [ 'horizontal', 'vertical' ], true ) ? sanitize_key( wp_unslash( $_POST['switcher_layout'] ) ) : 'horizontal',
				'switcher_name_format'       => isset( $_POST['switcher_name_format'] ) && in_array( $_POST['switcher_name_format'], [ 'native', 'english', 'both', 'slug' ], true ) ? sanitize_key( wp_unslash( $_POST['switcher_name_format'] ) ) : 'native',
				'switcher_class'             => isset( $_POST['switcher_class'] ) ? sanitize_text_field( wp_unslash( $_POST['switcher_class'] ) ) : '',
				// No control on this tab: keep the stored value unless one is posted.
				'switcher_flag_style'        => isset( $_POST['switcher_flag_style'] ) ? sanitize_text_field( wp_unslash( $_POST['switcher_flag_style'] ) ) : null,
				'switcher_show_untranslated' => isset( $_POST['switcher_show_untranslated'] ),
				'switcher_hide_current'      => isset( $_POST['switcher_hide_current'] ),
				// 'hide' is kept only where the locked row stores it (the tab offers it there alone), so an unchanged save keeps the pair.
				'switcher_untranslated_link' => self::at_write(
					\PerfLocale\Util\Scalar::str( wp_unslash( $_POST['switcher_untranslated_link'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only an offered literal is stored (below).
					fn( string $link ): string => in_array( $link, 'hide' === $this->stored_string( 'switcher_untranslated_link', 'homepage' ) ? [ 'homepage', 'no_link', 'hide' ] : [ 'homepage', 'no_link' ], true ) ? $link : 'homepage'
				),
				'switcher_arrow_style'       => isset( $_POST['switcher_arrow_style'] ) && in_array( $_POST['switcher_arrow_style'], [ 'single', 'double', 'none' ], true ) ? sanitize_key( wp_unslash( $_POST['switcher_arrow_style'] ) ) : 'single',
				'switcher_trigger_format'    => isset( $_POST['switcher_trigger_format'] ) && in_array( $_POST['switcher_trigger_format'], [ 'inherit', 'native', 'english', 'both', 'slug' ], true ) ? sanitize_key( wp_unslash( $_POST['switcher_trigger_format'] ) ) : 'inherit',
				'switcher_auto_insert'       => isset( $_POST['switcher_auto_insert'] ),
				// A new tick must be a location of this theme: core slugs are case-sensitive (`headerMenu`), so no
				// sanitize_key(); the intersect is the security check.
				'switcher_menu_locations'    => self::at_write(
					self::ticked( 'switcher_menu_locations' ),
					function ( array $ticked ): array {
						$stored  = (array) $this->settings->get( 'switcher_menu_locations', [] );
						$offered = array_map( 'strval', array_keys( get_registered_nav_menus() ) );
						$printed = self::printed_ticks( 'switcher_menu_locations', $stored, $offered );

						return self::merge_ticks( array_intersect( $ticked, array_merge( $printed, $offered ) ), $printed, $stored );
					}
				),
			],
			'performance' => $values       = [
				'string_translation_mode' => isset( $_POST['string_translation_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['string_translation_mode'] ) ) : 'files',
				// Whitelisted values: the string default alone would let any posted string through sanitising.
				'background_processing'   => isset( $_POST['background_processing'] ) && in_array( $_POST['background_processing'], [ 'auto', 'always', 'never' ], true )
					? sanitize_key( wp_unslash( $_POST['background_processing'] ) )
					: 'auto',
				// Printed only while Action Scheduler is loaded: absent or as printed keeps the stored choice.
				'background_engine'       => isset( $_POST['background_engine'] ) && in_array( $_POST['background_engine'], [ 'auto', 'force_wp_cron' ], true ) && ! self::unchanged( 'background_engine' )
					? sanitize_key( wp_unslash( $_POST['background_engine'] ) )
					: null,
				// Per-job overrides, keys whitelisted against background_job_types(); zero or missing uses the
				// job default (a stored zero would force every dispatch async).
				'background_thresholds'   => $this->extract_background_thresholds(),
				'background_paused'       => isset( $_POST['background_paused'] ),
			],
			'advanced' => $values    = [
				'edge_integration_enabled' => isset( $_POST['edge_integration_enabled'] ),
				'cdn_cache_tags_enabled'   => isset( $_POST['cdn_cache_tags_enabled'] ),
				'delete_data_on_uninstall' => isset( $_POST['delete_data_on_uninstall'] ),
				// A page printed before the box was on this tab: kept as stored.
				'admin_bar_switcher'       => null === self::rendered( 'admin_bar_switcher' ) ? null : isset( $_POST['admin_bar_switcher'] ),
				'dashboard_widget_enabled' => isset( $_POST['dashboard_widget_enabled'] ),
				'abilities_enabled'        => isset( $_POST['abilities_enabled'] ),
				'abilities_write_enabled'  => isset( $_POST['abilities_write_enabled'] ),
			],
			// Left as printed keeps the stored value, which another save may have changed.
			'woocommerce' => $values = [
				'wc_email_translation'  => self::box( 'wc_email_translation' ),
				'wc_sync_stock'         => self::box( 'wc_sync_stock' ),
				'wc_sync_prices'        => self::box( 'wc_sync_prices' ),
				'wc_sync_catalog_terms' => self::box( 'wc_sync_catalog_terms' ),
			]
			// The currency group the add-on printed; kept as stored when the add-on was turned off since the form rendered.
			+ ( class_exists( 'PerfLocaleWooCommerce' ) ? [
				'wc_currency_per_lang'      => $this->currency_switch( $tab ),
				'wc_exchange_rate_provider' => isset( $_POST['wc_exchange_rate_provider'] ) && ! self::unchanged( 'wc_exchange_rate_provider' ) ? sanitize_key( wp_unslash( $_POST['wc_exchange_rate_provider'] ) ) : null,
				'wc_exchange_rate_interval' => self::unchanged( 'wc_exchange_rate_interval' ) ? null : ( isset( $_POST['wc_exchange_rate_interval'] ) ? sanitize_key( wp_unslash( $_POST['wc_exchange_rate_interval'] ) ) : 'daily' ),
			] : [] )
			// Only the visible table edits the map, with auto-sync inside the edit (CurrencyRows); a hidden table leaves
			// both out, so the locked merge keeps them.
			+ ( self::currency_table_edit( $tab ) ? array_filter( [ 'wc_currencies' => \PerfLocaleWooCommerceAdmin::currencies_post() ] ) : [] ),
			'export-import' => $values = [], // Export/import handled separately via admin_init.
			default => $values         = [],
		};

		// A currency table rendered for another store currency is refused with the whole save, as an expired page.
		if ( self::currency_table_edit( $tab ) ) {
			self::$currency_refusal = \PerfLocaleWooCommerceAdmin::form_refusal();
		}

		// A page printed before an update: without what it was printed with, its old values would pass for changes.
		foreach ( 'woocommerce' === $tab && '' === self::$currency_refusal ? self::WOOCOMMERCE_FIELDS : [] as $field ) {
			if ( ! is_string( $_POST[ $field . '_orig' ] ?? null ) ) {
				self::$currency_refusal = 'store-currency';
			}
		}

		// Provider fields without their marker: a full form of an older version, whose edits would be lost unseen.
		if ( 'machine-translation' === $tab && isset( $_POST['mt_provider'] ) && null === self::rendered( 'mt_fields' ) ) {
			self::$currency_refusal = 'store-currency';
		}

		// Content ReSync's fields without their marker: the same.
		if ( 'translation' === $tab && isset( $_POST['resync_match_threshold'] ) && null === $resync_offered ) {
			self::$currency_refusal = 'store-currency';
		}

		if ( '' !== self::$currency_refusal ) {
			return [];
		}

		// Provider fields are printed only while machine translation is on.
		if ( 'machine-translation' === $tab && array_key_exists( 'mt_provider', $values ) ) {
			$addresses = [
				'mt_libre_url'  => 'mt_libre_api_key',
				'mt_agency_url' => 'mt_agency_api_key',
			];

			foreach ( $addresses as $url_key => $secret ) {
				if ( ( null === $values[ $url_key ] ) !== $this->settings->is_overridden( $url_key ) ) {
					// The server supplies the address now but did not at the print, or the reverse: a key typed for the one must not go to the other.
					$values[ $secret ] = '';
				} elseif ( '' === $values[ $secret ] && self::unchanged( $url_key ) ) {
					// Left alone: the stored one stays. With a typed key it is saved as shown.
					$values[ $url_key ] = null;
				}
			}

			$values['_mt_address_allow'] = self::posted_address_allow();

			// A blank password and an untouched endpoint never restore that address over a newer one.
			if ( '' === $values['mt_microsoft_api_key'] && isset( $values['mt_microsoft_endpoint'], $_POST['mt_microsoft_endpoint_orig'] )
				&& $values['mt_microsoft_endpoint'] === wp_unslash( $_POST['mt_microsoft_endpoint_orig'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
				$values['_mt_microsoft_unchanged'] = true;

				if ( isset( $_POST['mt_microsoft_region_orig'] ) && $values['mt_microsoft_region'] === wp_unslash( $_POST['mt_microsoft_region_orig'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
					unset( $values['mt_microsoft_region'] );
				}
			}

			require_once __DIR__ . '/../../MachineTranslation/ProviderPace.php';

			foreach ( array_keys( self::PACE_FIELDS ) as $pace_key ) {
				$values[ $pace_key ] = isset( $_POST[ $pace_key ] ) && ! self::unchanged( $pace_key ) ? \PerfLocale\MachineTranslation\ProviderPace::value( wp_unslash( $_POST[ $pace_key ] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to an int in bounds by value().
			}
		}

		// A subtab form stores only its own keys; an unknown subtab stores nothing. A post without one is the whole tab.
		if ( isset( self::SUBTAB_FIELDS[ $tab ], $_POST['perflocale_settings_subtab'] ) ) {
			$subtab = is_string( $_POST['perflocale_settings_subtab'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_settings_subtab'] ) ) : '';
			$values = array_intersect_key( $values, array_flip( self::SUBTAB_FIELDS[ $tab ][ $subtab ] ?? [] ) );
		}

		// Judged by the writer's rule on the posted text: a refused key is unset, so the stored value stays.
		$defaults              = $this->settings->get_defaults();
		self::$refused_numbers = [];

		foreach ( self::ABSINT_FIELDS as $field => $zero_valid ) {
			if ( ! isset( $values[ $field ], $_POST[ $field ] ) ) {
				continue;
			}

			$raw = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared and shape-checked.

			if ( '' === $raw ) {
				$values[ $field ] = $zero_valid ? 0 : ( $defaults[ $field ] ?? 0 );
			} elseif ( ! \PerfLocale\Util\SettingsWriter::fits_shape( $field, $raw, $defaults[ $field ] ?? 0 ) ) {
				unset( $values[ $field ] );
				self::$refused_numbers[] = $field;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// The key inputs render empty, so an empty one keeps the stored key.
		// A changed provider address clears its stored key unless a new key is
		// typed: Settings::update() applies that rule for every writer.
		if ( $tab === 'machine-translation' ) {
			foreach ( self::MT_SECRET_KEYS as $secret ) {
				if ( isset( $values[ $secret ] ) && $values[ $secret ] === '' ) {
					unset( $values[ $secret ] );
				}
			}
		}

		// External add-on subtabs give their sanitized values; a core tab's post never reaches them.
		if ( empty( $values ) && ! isset( self::SUBTAB_FIELDS[ $tab ] ) ) {
			/**
			 * Filter settings values for external addon subtabs.
			 *
			 * Return an associative array of sanitized key => value pairs.
			 * Keys must be registered in Settings::DEFAULTS or they will be ignored.
			 *
			 * @param array<string, mixed> $values Empty array.
			 * @param string $tab The subtab slug.
			 */
			$values = (array) apply_filters( 'perflocale/settings/extract_addon_values', $values, $tab );
		}

		// Null: an unprinted field keeps the stored value. A malformed Microsoft endpoint is also null and must reach
		// the writer, which refuses it with the typed key.
		$values = array_filter( $values, static fn( mixed $value, int|string $key ): bool => null !== $value || 'mt_microsoft_endpoint' === $key, ARRAY_FILTER_USE_BOTH );

		// A new agency URL must be https; a stored http URL stays. A key typed with a refused URL is dropped
		// too, or it would go to the stored address.
		self::$refused_agency_url = is_string( $values['mt_agency_url'] ?? null ) && OutboundUrl::refuses_new_plain_http( $values['mt_agency_url'], $this->settings->get( 'mt_agency_url' ) );

		if ( self::$refused_agency_url ) {
			unset( $values['mt_agency_url'], $values['mt_agency_api_key'] );
		}

		// The domain rows and the URL mode are judged as one unit (a switch to domain mode without its domains would
		// hide languages); a refusal keeps both stored, the rest of the tab saves.
		if ( array_key_exists( 'language_domains', $values ) ) {
			require_once __DIR__ . '/../DomainRows.php';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- DomainRows checks each shape, unslashes and sanitizes.
			$values = \PerfLocale\Admin\DomainRows::judge( $values, $_POST['language_domains'] ?? null, $_POST['language_domains_orig'] ?? null, $_POST['language_domains_token'] ?? null );
		}

		return $values;
	}

	/**
	 * The notice of a settings save that stored nothing, by the cause AdminForms passed.
	 *
	 * @param string $reason 'busy', 'database', 'changed', 'unchanged', 'store-currency', 'form-cut', or '' when unknown.
	 * @return string
	 */
	private static function save_failed_text( string $reason ): string {
		switch ( $reason ) {
			case 'busy':
				return __( 'Settings not saved: another settings save was running at the same moment. Save again.', 'perflocale' );
			case 'database':
				return __( 'Settings not saved: the database refused to store the option perflocale_settings, so a value may be too long or hold characters it cannot store. Check the values you changed, then save again.', 'perflocale' ) . ' ' . AddonsPage::debug_log_hint();
			case 'changed':
				return __( 'Settings not saved: another plugin or request kept changing the stored settings during this save. Save again.', 'perflocale' );
			case 'unchanged':
				return __( 'Settings not saved: a filter on the option perflocale_settings kept the stored values. Check the plugins that filter it, then save again.', 'perflocale' );
			case 'store-currency':
				return __( 'Settings not saved: the store currency changed or this page is out of date. Reload the page and save again.', 'perflocale' );
			case 'form-cut':
				return __( 'Settings not saved: your server cut the form short, so nothing was changed. Reload the page and click Save changes again. If it happens again, ask your host to allow larger forms.', 'perflocale' );
		}

		return __( 'Settings not saved; your previous settings are unchanged. Save again.', 'perflocale' );
	}

	/**
	 * Get the addon subtab definitions.
	 *
	 * @return array<string, string> Subtab slug => label.
	 */
	private function get_addon_subtabs(): array {
		$subtabs = [];

		// Machine Translation is always listed: its enable checkbox is inside this subtab.
		$subtabs['machine-translation'] = __( 'Machine Translation', 'perflocale' );

		// WooCommerce subtab: needs WooCommerce and the add-on not disabled.
		if ( class_exists( 'WooCommerce' ) && ! \PerfLocale\Addon\AddonRegistry::is_disabled( 'woocommerce' ) ) {
			$subtabs['woocommerce'] = __( 'WooCommerce', 'perflocale' );
		}

		// One subtab per registered addon with editable fields, except those with a built-in subtab.
		foreach ( $this->get_auto_addon_subtab_ids() as $id => $label ) {
			if ( ! isset( $subtabs[ $id ] ) ) {
				$subtabs[ $id ] = $label;
			}
		}

		/**
		 * Filter addon subtabs shown in the Integrations settings tab.
		 *
		 * @param array<string, string> $subtabs Subtab slug => label.
		 */
		return (array) apply_filters( 'perflocale/settings/addon_subtabs', $subtabs );
	}

	/**
	 * Auto-generated subtab IDs: one per registered addon with user-editable fields.
	 *
	 * Used by get_addon_subtabs() and to route render_addons_tab() to the generated form.
	 *
	 * @return array<string, string> addon_id => display name
	 */
	private function get_auto_addon_subtab_ids(): array {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'addon_registry' ) ) {
			return [];
		}

		try {
			$registry = $plugin->get( 'addon_registry' );
			$addons   = (array) $registry->get_addons();
		} catch ( \Throwable $e ) {
			return [];
		}

		// Operator-disabled addons get no subtab; it returns when re-enabled.
		$disabled = \PerfLocale\Addon\AddonRegistry::get_disabled();

		$out = [];

		foreach ( $addons as $id => $addon ) {
			// Skip addons covered by an explicit built-in subtab.
			if ( in_array( $id, [ 'machine-translation', 'woocommerce' ], true ) ) {
				continue;
			}

			if ( in_array( $id, $disabled, true ) ) {
				continue;
			}

			try {
				$fields = (array) $addon->get_settings_fields();
			} catch ( \Throwable $e ) {
				continue;
			}

			$has_editable = false;
			foreach ( $fields as $f ) {
				if ( is_array( $f ) && \PerfLocale\Addon\AddonSettings::is_user_editable_field( $f ) ) {
					$has_editable = true;
					break;
				}
			}

			if ( ! $has_editable ) {
				continue;
			}

			$out[ (string) $id ] = method_exists( $addon, 'get_name' ) ? (string) $addon->get_name() : (string) $id;
		}

		return $out;
	}

	/**
	 * Render the Integrations tab with sidebar sub-navigation.
	 *
	 * @return void
	 */
	private function render_addons_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subtab    = isset( $_GET['subtab'] ) ? sanitize_key( $_GET['subtab'] ) : '';
		$subtabs   = $this->get_addon_subtabs();
		$requested = $subtab;

		if ( $subtab === '' || ! isset( $subtabs[ $subtab ] ) ) {
			$subtab = array_key_first( $subtabs );
		}

		// Reachable only when the public addon_subtabs filter empties the list (admin-render.php drives
		// this path): explain instead of rendering an empty form.
		if ( $subtab === null ) {
			$addons_url = admin_url( 'admin.php?page=perflocale-integrations' );
			?>
			<div class="perflocale-addons-wrap perflocale-addons-wrap--empty">
				<p><strong><?php echo esc_html__( 'No addon settings to show yet.', 'perflocale' ); ?></strong></p>
				<p>
					<?php
					if ( $requested !== '' ) {
						printf(
							/* translators: %s: the addon subtab slug the URL asked for, e.g. machine-translation */
							esc_html__( 'This page has no settings for %s. That addon is either turned off or not installed on this site.', 'perflocale' ),
							'<code>' . esc_html( $requested ) . '</code>'
						);
					} else {
						echo esc_html__( 'Settings appear here once an addon that has options is switched on.', 'perflocale' );
					}
					?>
				</p>
				<p>
					<?php echo esc_html__( 'Machine Translation, WooCommerce and any third-party addons are switched on from the PerfLocale > Integrations page. Come back here afterwards to configure them.', 'perflocale' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $addons_url ); ?>">
						<?php echo esc_html__( 'Go to the Integrations page', 'perflocale' ); ?>
					</a>
				</p>
			</div>
			<?php
			return;
		}

		// A subtab was named in the URL but is not available - say so instead of
		// silently showing a different one, which reads as "my settings vanished".
		if ( $requested !== '' && $requested !== $subtab ) {
			?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						/* translators: 1: requested addon subtab slug, 2: label of the subtab shown instead */
						esc_html__( 'There are no settings for %1$s on this site - it is turned off or not installed. Showing %2$s instead.', 'perflocale' ),
						'<code>' . esc_html( $requested ) . '</code>',
						'<strong>' . esc_html( (string) ( $subtabs[ $subtab ] ?? $subtab ) ) . '</strong>'
					);
					?>
				</p>
			</div>
			<?php
		}

		// Status indicators for built-in features.
		$statuses = [
			'machine-translation' => (bool) $this->settings->get( 'mt_enabled', false ),
			'woocommerce'         => class_exists( 'WooCommerce' ),
		];

		$auto_addon_subtabs = $this->get_auto_addon_subtab_ids();
		$is_auto_addon      = isset( $auto_addon_subtabs[ $subtab ] );
		?>
		<div class="perflocale-addons-wrap">
			<nav class="perflocale-addons-nav">
				<ul>
					<?php
					foreach ( $subtabs as $key => $label ) :
						$is_active = ( $key === $subtab );
						$url       = admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=' . $key );
						// Auto-addon subtabs reflect registry-booted state; built-ins use the $statuses map.
						$enabled = isset( $auto_addon_subtabs[ $key ] )
							? $this->is_auto_addon_active( $key )
							: ( $statuses[ $key ] ?? false );
						?>
						<li class="perflocale-addons-nav__item<?php echo esc_attr( $is_active ? ' perflocale-addons-nav__item--active' : '' ); ?>">
							<a href="<?php echo esc_url( $url ); ?>">
								<?php echo esc_html( $label ); ?>
								<?php if ( $enabled ) : ?>
									<span class="perflocale-addons-nav__status perflocale-addons-nav__status--on"><?php echo esc_html__( 'Active', 'perflocale' ); ?></span>
								<?php else : ?>
									<span class="perflocale-addons-nav__status"><?php echo esc_html__( 'Inactive', 'perflocale' ); ?></span>
								<?php endif; ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<div class="perflocale-addons-content">
				<?php
				if ( $is_auto_addon ) :
					// Auto-generated addon subtab: its own form to handle_save_addon_settings, since addon
					// settings live in their own option.
					$this->render_auto_addon_subtab( $subtab );
				elseif ( ! $this->row_read ) :
					self::render_unread_notice();
				else :
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=' . $subtab ) ); ?>">
						<?php wp_nonce_field( 'perflocale_save_settings' ); ?>
						<input type="hidden" name="perflocale_settings_tab" value="<?php echo esc_attr( $subtab ); ?>">

						<table class="form-table" role="presentation">
							<?php
							$builtin_subtabs = [ 'machine-translation', 'woocommerce' ];
							$has_fields      = true;

							match ( $subtab ) {
								'machine-translation' => $this->render_machine_translation_tab(),
								'woocommerce' => $has_fields = $this->delegate_to_wc_addon(),
								default => null,
							};

							// Allow external addons to render their settings UI.
					if ( ! in_array( $subtab, $builtin_subtabs, true ) ) {
						/** @hook perflocale/settings/render_addon_subtab Fires for non-built-in addon subtabs. */
						do_action( 'perflocale/settings/render_addon_subtab', $subtab, $this->settings );
					}
					?>
						</table>

						<?php
						/** @hook perflocale/settings/addon_subtab_after Fires after the form-table, before submit. */
						do_action( 'perflocale/settings/addon_subtab_after', $subtab, $this->settings );

						// A notice-only subtab has no fields: a Save there would store every unposted switch as off.
						if ( $has_fields ) {
							self::print_form_end();
							submit_button();
						}
						?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the WooCommerce subtab through the WC addon class, which owns that UI.
	 *
	 * It uses the main settings form: its data lives in the `perflocale_settings.wc_*` keys.
	 *
	 * @return bool Whether the add-on printed its fields (false: only the "not active" notice).
	 */
	private function delegate_to_wc_addon(): bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( $plugin->has( 'addon_registry' ) ) {
			$registry = $plugin->get( 'addon_registry' );
			$addons   = $registry->get_addons();
			$wc       = $addons['woocommerce'] ?? null;

			if ( $wc && method_exists( $wc, 'render_settings_subtab' ) ) {
				$wc->render_settings_subtab( $this->settings );
				return true;
			}
		}

		// WC addon isn't registered (WooCommerce plugin not active) -
		// render a "not active" notice in the subtab body.
		?>
		<tr>
			<td colspan="2">
				<div class="notice notice-warning inline" style="margin:8px 0;">
					<p><?php echo esc_html__( 'WooCommerce is not active. Install and activate WooCommerce to use these settings.', 'perflocale' ); ?></p>
				</div>
			</td>
		</tr>
		<?php
		return false;
	}

	/**
	 * True if an auto-addon subtab's addon is booted, for the subtab nav's Active pill.
	 *
	 * @param string $addon_id
	 * @return bool
	 */
	private function is_auto_addon_active( string $addon_id ): bool {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'addon_registry' ) ) {
			return false;
		}

		try {
			return (bool) $plugin->get( 'addon_registry' )->is_booted( $addon_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Render the auto-generated settings form for one addon.
	 *
	 * Posts to handle_save_addon_settings (AddonSettings::set_addon(): size cap, lock, save hooks),
	 * outside the perflocale_save_settings form, since addon settings live in their own option.
	 *
	 * @param string $addon_id
	 * @return void
	 */
	private function render_auto_addon_subtab( string $addon_id ): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'addon_registry' ) ) {
			echo '<p>' . esc_html__( 'Addon registry unavailable.', 'perflocale' ) . '</p>';
			return;
		}

		$registry = $plugin->get( 'addon_registry' );
		$addons   = $registry->get_addons();

		if ( ! isset( $addons[ $addon_id ] ) ) {
			echo '<p>' . esc_html__( 'Unknown addon.', 'perflocale' ) . '</p>';
			return;
		}

		$addon = $addons[ $addon_id ];

		try {
			$fields = (array) $addon->get_settings_fields();
		} catch ( \Throwable $e ) {
			$fields = [];
		}

		// Editable fields only; the storage layer keeps addon-managed state on save.
		$editable = [];
		foreach ( $fields as $key => $field ) {
			if ( is_string( $key ) && $key !== '' && is_array( $field )
				&& \PerfLocale\Addon\AddonSettings::is_user_editable_field( $field )
			) {
				$editable[ $key ] = $field;
			}
		}

		$values = \PerfLocale\Addon\AddonSettings::get_addon( $addon_id );

		if ( empty( $editable ) ) {
			echo '<p>' . esc_html__( 'This addon has no user-configurable settings.', 'perflocale' ) . '</p>';
			return;
		}

		// A failed read or a malformed entry shows defaults; saving them would overwrite the stored values.
		if ( \PerfLocale\Addon\AddonSettings::read_failed( $addon_id ) ) {
			/* translators: %s: add-on name */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'The stored settings for %s could not be read, so the form is not shown. Reload the page to try again.', 'perflocale' ), $addon instanceof \PerfLocale\Addon\AddonInterface ? $addon->get_name() : $addon_id ) ) . '</p></div>';
			return;
		}

		\PerfLocale\Addon\AddonSettings::render_form(
			$addon_id,
			$editable,
			$values,
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Render a URL & Routing subtab's fields.
	 *
	 * @param string $subtab 'general' or 'redirects'.
	 * @return void
	 */
	private function render_url_routing_tab( string $subtab = 'general' ): void {
		if ( 'redirects' === $subtab ) {
			$this->render_visitor_redirects_tab();
			return;
		}

		$url_mode       = $this->settings->get_url_mode();
		$hide_default   = $this->settings->hide_default_prefix();
		$missing_action = $this->settings->get_missing_translation_action();
		$excluded_paths = $this->settings->get_excluded_paths();

		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'URL Mode', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<label>
						<input type="radio" name="url_mode" value="subdirectory" <?php checked( $url_mode, 'subdirectory' ); ?>>
						<?php echo esc_html__( 'Subdirectory', 'perflocale' ); ?>
						<span class="description">(example.com/en/page)</span>
					</label><br>
					<label>
						<input type="radio" name="url_mode" value="subdomain" <?php checked( $url_mode, 'subdomain' ); ?>>
						<?php echo esc_html__( 'Subdomain', 'perflocale' ); ?>
						<span class="description">(en.example.com/page)</span>
					</label><br>
					<label>
						<input type="radio" name="url_mode" value="domain" <?php checked( $url_mode, 'domain' ); ?>>
						<?php echo esc_html__( 'Per-language domain', 'perflocale' ); ?>
						<span class="description">(example.fr/page)</span>
					</label><br>
					<label>
						<input type="radio" name="url_mode" value="query" <?php checked( $url_mode, 'query' ); ?>>
						<?php echo esc_html__( 'Query parameter', 'perflocale' ); ?>
						<span class="description">(example.com/page?lang=en)</span>
					</label>
					<p class="description">
						<?php echo esc_html__( 'Query parameter mode works with every permalink structure - including Plain - and every server. The default language always uses clean URLs without the parameter.', 'perflocale' ); ?>
					</p>
					<p class="description" style="margin-top:6px;">
						<?php echo esc_html__( 'Subdirectory needs no DNS work and concentrates SEO value on one hostname; subdomains and per-language domains require DNS, a TLS certificate, and - on multisite - every language hostname registered as a site.', 'perflocale' ); ?>
						<a href="https://perflocale.com/docs/url-routing/#url-structure" target="_blank" rel="noopener"><?php echo esc_html__( 'Compare the four URL modes', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
					</p>
				</fieldset>

				<?php $this->render_domain_table( $url_mode ); ?>

			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'URL Prefix Format', 'perflocale' ); ?></th>
			<td>
				<?php $prefix_type = (string) $this->settings->get( 'url_prefix_type', 'slug' ); ?>
				<fieldset>
					<label>
						<input type="radio" name="url_prefix_type" value="slug" <?php checked( $prefix_type, 'slug' ); ?>>
						<?php echo esc_html__( 'Language slug', 'perflocale' ); ?>
						<span class="description">(example.com/<strong>en</strong>/page, example.com/<strong>de</strong>/page)</span>
					</label><br>
					<label>
						<input type="radio" name="url_prefix_type" value="locale" <?php checked( $prefix_type, 'locale' ); ?>>
						<?php echo esc_html__( 'Full locale', 'perflocale' ); ?>
						<span class="description">(example.com/<strong>en-us</strong>/page, example.com/<strong>de-at</strong>/page)</span>
					</label>
				</fieldset>
				<p class="description"><?php echo esc_html__( 'Choose what appears in the URL as the language identifier. "Slug" uses the short code (en, bg), "Locale" uses the full locale (en-us, de-de).', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Default Language URL', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="hide_default_prefix" value="1" <?php checked( $hide_default ); ?>>
					<?php echo esc_html__( 'Hide the language prefix for the default language.', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'When enabled, the default language uses clean URLs without a language prefix.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-missing-action"><?php echo esc_html__( 'Missing Translation', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-missing-action" name="missing_translation_action">
					<option value="show_default" <?php selected( $missing_action, 'show_default' ); ?>><?php echo esc_html__( 'Show content in default language', 'perflocale' ); ?></option>
					<option value="show_default_noindex" <?php selected( $missing_action, 'show_default_noindex' ); ?>><?php echo esc_html__( 'Show content in default language, not indexed (noindex)', 'perflocale' ); ?></option>
					<option value="show_404" <?php selected( $missing_action, 'show_404' ); ?>><?php echo esc_html__( 'Show 404 error', 'perflocale' ); ?></option>
					<option value="redirect_default" <?php selected( $missing_action, 'redirect_default' ); ?>><?php echo esc_html__( 'Redirect to the original version', 'perflocale' ); ?></option>
				</select>
				<p class="description"><?php echo esc_html__( 'Applies to single posts, pages and products reached in a language they have no published translation in, and to category, tag and other term archives with no version in that language.', 'perflocale' ); ?></p>
				<?php
				require_once __DIR__ . '/../SiteHealth/FallbackPages.php';
				\PerfLocale\Admin\SiteHealth\FallbackPages::setting_line();
				?>
				<p class="description" style="margin-top:4px;">
					<a href="https://perflocale.com/docs/language-fallbacks/#seo" target="_blank" rel="noopener"><?php echo esc_html__( 'Compare the three modes (SEO + UX tradeoffs)', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>
		<?php
		// Fallback chains: each list is the exact order tried, with no walk through other chains.
		$all_langs = ( new \PerfLocale\Database\Repository\LanguageRepository( \PerfLocale\Plugin::get_instance()->get( 'cache' ) ) )->get_active();
		$fallbacks = $this->settings->get_language_fallbacks();

		// At most 4 fallbacks, and never more than the other active languages.
		$max_fb = min( 4, max( 1, count( $all_langs ) - 1 ) );

		// Build a quick slug→lang map for pretty labels on prefilled chips.
		$lang_by_slug = [];
		foreach ( $all_langs as $l ) {
			$lang_by_slug[ $l->slug ] = $l;
		}

		if ( count( $all_langs ) > 1 ) :
			?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Language Fallbacks', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-bottom:10px;">
					<?php echo esc_html__( 'When a translation is missing, fall back to these languages in order. The first one that has a published translation wins - a single redirect is issued, never a chain of hops. If every slot is empty or unresolved, the "Missing Translation Action" above applies.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/language-fallbacks/#seo" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'Fallback chain docs', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>

<div class="pl-fb-editor" data-max="<?php echo esc_attr( (string) $max_fb ); ?>">
					<?php
					foreach ( $all_langs as $lang ) :
						/** @var object{slug: string} $lang */
						// Chips are for active targets only, so only those count
						// toward the cap. A stored target that is not active stays
						// stored (keep_unrendered_fallback_targets()).
						$flag        = \PerfLocale\Helper::get_flag_emoji( $lang );
						$current_row = array_values( array_filter( (array) ( $fallbacks[ $lang->slug ] ?? [] ), static fn( $s ) => $s !== '' && $s !== $lang->slug && isset( $lang_by_slug[ $s ] ) ) );
						$current_row = array_slice( $current_row, 0, $max_fb );
						?>
						<div class="pl-fb-row" data-slug="<?php echo esc_attr( $lang->slug ); ?>">
							<div class="pl-fb-row__label">
								<span class="pl-fb-flag"><?php echo esc_html( $flag ); ?></span>
								<span class="pl-fb-row__name"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::get( $lang ) ); ?></span>
							</div>

							<div class="pl-fb-row__body <?php echo count( $current_row ) >= $max_fb ? 'pl-fb-row__body--full' : ''; ?>"
								role="group"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: language name */ __( 'Fallback chain for %s', 'perflocale' ), \PerfLocale\Admin\LanguageLabel::get( $lang ) ) ); ?>">

								<span class="pl-fb-empty"><?php echo esc_html__( 'No fallbacks - uses Missing Translation Action.', 'perflocale' ); ?></span>

								<?php
								foreach ( $current_row as $idx => $fb_slug ) :
									$fb_lang = $lang_by_slug[ $fb_slug ] ?? null;
									if ( ! $fb_lang ) {
										continue; }
									$fb_flag = \PerfLocale\Helper::get_flag_emoji( $fb_lang );
									$fb_name = \PerfLocale\Admin\LanguageLabel::get( $fb_lang );
									?>
									<div class="pl-fb-chip" data-slug="<?php echo esc_attr( $fb_slug ); ?>"
										draggable="true"
										tabindex="0"
										aria-roledescription="<?php echo esc_attr__( 'Draggable fallback', 'perflocale' ); ?>"
										aria-label="<?php echo esc_attr( sprintf( /* translators: 1: ordinal position, 2: language name or redirect method name */ __( 'Position %1$d: %2$s', 'perflocale' ), $idx + 1, $fb_name ) ); ?>">
										<span class="pl-fb-chip__grip" aria-hidden="true">⋮⋮</span>
										<span class="pl-fb-chip__move" aria-hidden="false"><button type="button" class="pl-fb-chip__up" aria-label="<?php echo esc_attr__( 'Move earlier', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Move earlier', 'perflocale' ); ?>">&#9650;</button><button type="button" class="pl-fb-chip__down" aria-label="<?php echo esc_attr__( 'Move later', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Move later', 'perflocale' ); ?>">&#9660;</button></span>
										<span class="pl-fb-chip__pos"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></span>
										<span class="pl-fb-chip__name"><?php echo esc_html( $fb_flag . ' ' . $fb_name ); ?></span>
										<button type="button" class="pl-fb-chip__remove" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: language name */ __( 'Remove %s fallback', 'perflocale' ), $fb_name ) ); ?>" title="<?php echo esc_attr__( 'Remove fallback', 'perflocale' ); ?>">&times;</button>
										<input type="hidden" name="language_fallbacks[<?php echo esc_attr( $lang->slug ); ?>][]" value="<?php echo esc_attr( $fb_slug ); ?>">
									</div>
								<?php endforeach; ?>

								<select class="pl-fb-row__picker" aria-label="<?php echo esc_attr__( 'Add fallback language', 'perflocale' ); ?>">
									<option value="">&#43; <?php echo esc_html__( 'Add fallback', 'perflocale' ); ?></option>
									<?php
									foreach ( $all_langs as $opt_lang ) :
										if ( $opt_lang->slug === $lang->slug ) {
											continue; }
										$opt_flag = \PerfLocale\Helper::get_flag_emoji( $opt_lang );
										$opt_name = \PerfLocale\Admin\LanguageLabel::get( $opt_lang );
										$already  = in_array( $opt_lang->slug, $current_row, true );
										?>
										<option
											value="<?php echo esc_attr( $opt_lang->slug ); ?>"
											data-flag="<?php echo esc_attr( $opt_flag ); ?>"
											data-name="<?php echo esc_attr( $opt_name ); ?>"
											<?php echo $already ? 'disabled hidden' : ''; ?>
										>
											<?php echo esc_html( $opt_flag . ' ' . $opt_name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<?php self::print_orig( 'language_fallbacks', implode( ',', $current_row ), (string) $lang->slug ); ?>
						</div>
					<?php endforeach; ?>
				</div>

			</td>
		</tr>
		<?php endif; ?>
		<tr>
			<th scope="row">
				<?php
				if ( count( $all_langs ) < 2 ) {
					self::print_rendered( 'language_fallbacks' ); // No chain was printed.
				}
				?>
				<label for="perflocale-excluded-paths"><?php echo esc_html__( 'Excluded Paths', 'perflocale' ); ?></label>
			</th>
			<td>
				<textarea id="perflocale-excluded-paths" name="excluded_paths" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", $excluded_paths ) ); ?></textarea>
				<p class="description"><?php echo esc_html__( 'One path per line. These URL paths will bypass language routing.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the URL & Routing > Visitor Redirects fields: first-visit redirects, their order and the language cookie.
	 *
	 * @return void
	 */
	private function render_visitor_redirects_tab(): void {
		$redirect_browser = (bool) $this->settings->get( 'redirect_browser_lang' );
		$redirect_geo     = (bool) $this->settings->get( 'redirect_geo_enabled' );
		// The edge-hint redirect needs its own toggle and edge integration on.
		$redirect_edge_hint = (bool) $this->settings->get( 'redirect_edge_hint_enabled' )
			&& $this->settings->edge_integration_enabled();
		$geo_provider       = (string) $this->settings->get( 'geo_provider', '' );
		$geo_cache_hours    = (int) $this->settings->get( 'geo_cache_hours', 24 );
		$geo_country_map    = (array) $this->settings->get( 'geo_country_map', [] );
		$cookie_lifetime    = (int) $this->settings->get( 'cookie_lifetime' );

		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Browser Language Redirect', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="redirect_browser_lang" value="1" <?php checked( $redirect_browser ); ?>>
					<?php echo esc_html__( 'Redirect first-time visitors to their browser language.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'GeoIP Redirect', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="redirect_geo_enabled" value="1" <?php checked( $redirect_geo ); ?> id="perflocale-geo-enabled">
					<?php echo esc_html__( 'Redirect first-time visitors based on their IP geolocation.', 'perflocale' ); ?>
				</label>
				<p class="description">
				<?php echo esc_html__( 'Finds the visitor\'s country from a header your CDN or server sends, from a GeoIP database file (.mmdb) on this server, or from a GeoIP provider that another plugin registers. When more than one redirect method is on, the order set in "Redirect Priority" below decides which runs first.', 'perflocale' ); ?>
				<a href="https://perflocale.com/docs/geo-redirect/#settings" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'Provider comparison & setup', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
			</p>
			</td>
		</tr>

		<?php if ( $this->settings->edge_integration_enabled() ) : ?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Edge Hint Redirect', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="redirect_edge_hint_enabled" value="1" <?php checked( (bool) $this->settings->get( 'redirect_edge_hint_enabled' ) ); ?>>
					<?php self::print_rendered( 'redirect_edge_hint_enabled' ); ?>
					<?php echo esc_html__( 'Redirect first-time visitors using a language already chosen at the edge.', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Trusts the X-PerfLocale-Lang header (or perflocale_edge_lang cookie) set by your edge worker. The language is picked at the edge, so this method needs no country lookup.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<?php endif; ?>

		<?php
		// The reorder UI shows with 2+ redirect methods; with one, the order still round-trips in
		// hidden inputs so it survives.
		$enabled_count  = (int) $redirect_browser + (int) $redirect_geo + (int) $redirect_edge_hint;
		$priority_order = $enabled_count > 0 ? $this->settings->get_redirect_priority_order() : [];

		if ( $enabled_count >= 2 ) :
			$priority_methods = [
				'geo'       => [
					'enabled' => $redirect_geo,
					'icon'    => '🌍',
					'label'   => __( 'GeoIP location', 'perflocale' ),
				],
				'browser'   => [
					'enabled' => $redirect_browser,
					'icon'    => '🗣️',
					'label'   => __( 'Browser language', 'perflocale' ),
				],
				'edge_hint' => [
					'enabled' => $redirect_edge_hint,
					'icon'    => '⚡',
					'label'   => __( 'Edge hint', 'perflocale' ),
				],
			];

			// Render chips in saved order, but only those whose mechanism is on.
			$visible_methods = array_values(
				array_filter(
					$priority_order,
					static fn( $m ) => isset( $priority_methods[ $m ] ) && $priority_methods[ $m ]['enabled']
				)
			);
			?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Redirect Priority', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-bottom:10px;">
					<?php echo esc_html__( 'Drag to reorder the redirect mechanisms. The first one that triggers a redirect wins (subsequent handlers do not run). Only the mechanisms enabled above appear here.', 'perflocale' ); ?>
				</p>

				<div class="pl-prio-editor"
					role="group"
					aria-label="<?php echo esc_attr__( 'Redirect priority order', 'perflocale' ); ?>">
					<?php
					foreach ( $visible_methods as $idx => $method_key ) :
						$method = $priority_methods[ $method_key ];
						?>
						<div class="pl-prio-chip pl-fb-chip"
							data-method="<?php echo esc_attr( $method_key ); ?>"
							draggable="true"
							tabindex="0"
							aria-roledescription="<?php echo esc_attr__( 'Draggable priority item', 'perflocale' ); ?>"
							aria-label="<?php echo esc_attr( sprintf( /* translators: 1: ordinal position, 2: language name or redirect method name */ __( 'Position %1$d: %2$s', 'perflocale' ), $idx + 1, $method['label'] ) ); ?>">
							<span class="pl-fb-chip__grip" aria-hidden="true">⋮⋮</span>
							<span class="pl-fb-chip__move" aria-hidden="false"><button type="button" class="pl-fb-chip__up" aria-label="<?php echo esc_attr__( 'Move earlier', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Move earlier', 'perflocale' ); ?>">&#9650;</button><button type="button" class="pl-fb-chip__down" aria-label="<?php echo esc_attr__( 'Move later', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Move later', 'perflocale' ); ?>">&#9660;</button></span>
							<span class="pl-fb-chip__pos"><?php echo esc_html( (string) ( $idx + 1 ) ); ?></span>
							<span class="pl-fb-chip__name"><?php echo esc_html( $method['icon'] . ' ' . $method['label'] ); ?></span>
							<input type="hidden" name="redirect_priority_order[]" value="<?php echo esc_attr( $method_key ); ?>">
						</div>
					<?php endforeach; ?>
				</div>
			</td>
		</tr>
		<?php elseif ( $enabled_count === 1 ) : ?>
		<tr class="hidden" aria-hidden="true">
			<td>
				<?php foreach ( $priority_order as $method_key ) : ?>
					<input type="hidden" name="redirect_priority_order[]" value="<?php echo esc_attr( $method_key ); ?>">
				<?php endforeach; ?>
			</td>
		</tr>
		<?php endif; ?>

		<tr class="perflocale-geo-field"<?php echo $redirect_geo ? '' : ' hidden'; ?>>
			<th scope="row"><?php echo esc_html__( 'GeoIP Provider', 'perflocale' ); ?></th>
			<td>
				<?php
				$geo_providers = \PerfLocale\Router\GeoRedirect::get_providers();
				require_once __DIR__ . '/../../Router/GeoHeaderSource.php';
				$geo_headers = \PerfLocale\Router\GeoHeaderSource::labels( $geo_providers );
				?>
				<select id="perflocale-geo-provider" name="geo_provider">
					<?php
					// A stored id nothing offers (its plugin is off, or the id changed) gets its own option,
					// so saving the tab unchanged keeps it.
					if ( '' !== $geo_provider && 'local_mmdb' !== $geo_provider && ! isset( $geo_headers[ $geo_provider ] ) && ! isset( $geo_providers[ $geo_provider ] ) ) :
						?>
						<option value="<?php echo esc_attr( $geo_provider ); ?>" selected="selected">
							<?php
							/* translators: %s: provider id stored in the settings. */
							echo esc_html( sprintf( __( '%s (not registered)', 'perflocale' ), $geo_provider ) );
							?>
						</option>
					<?php endif; ?>
					<option value="" <?php selected( $geo_provider, '' ); ?>><?php echo esc_html__( 'None', 'perflocale' ); ?></option>
					<optgroup label="<?php echo esc_attr__( 'CDN or server header', 'perflocale' ); ?>">
						<?php foreach ( $geo_headers as $pid => $label ) : ?>
							<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $geo_provider, $pid ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</optgroup>
					<?php if ( ! isset( $geo_providers['local_mmdb'] ) ) : ?>
						<optgroup label="<?php echo esc_attr__( 'Database file on this server', 'perflocale' ); ?>">
							<option value="local_mmdb" <?php selected( $geo_provider, 'local_mmdb' ); ?>><?php echo esc_html__( 'GeoIP database file (.mmdb)', 'perflocale' ); ?></option>
						</optgroup>
					<?php endif; ?>
					<?php if ( ! empty( $geo_providers ) ) : ?>
						<optgroup label="<?php echo esc_attr__( 'Registered by your site', 'perflocale' ); ?>">
							<?php foreach ( $geo_providers as $pid => $pdef ) : ?>
								<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $geo_provider, $pid ); ?>><?php echo esc_html( (string) ( $pdef['name'] ?? $pid ) ); ?></option>
							<?php endforeach; ?>
						</optgroup>
					<?php endif; ?>
				</select>
				<p class="description"><?php echo esc_html__( 'A CDN or server header sends no visitor IP anywhere and is never cached. A CDN header counts only on requests from that CDN: Cloudflare\'s published addresses, or the addresses in geo_trusted_proxies (needed for CloudFront and behind a load balancer).', 'perflocale' ); ?></p>
				<p class="description"><?php echo esc_html__( 'A database file is read on this server: the visitor IP is not sent anywhere.', 'perflocale' ); ?></p>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Or register a provider with the perflocale/geo/providers filter, or return a country code from perflocale/geo/lookup_country.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/geo-redirect/#geoip-provider" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'Provider examples', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>

		<?php
		require_once __DIR__ . '/../SiteHealth/GeoDatabase.php';
		\PerfLocale\Admin\SiteHealth\GeoDatabase::setting_row( $this->settings, $redirect_geo && 'local_mmdb' === $geo_provider );
		?>

		<tr class="perflocale-geo-field"<?php echo $redirect_geo ? '' : ' hidden'; ?>>
			<th scope="row">
				<label for="perflocale-geo-cache"><?php echo esc_html__( 'Cache Duration', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="number" id="perflocale-geo-cache" name="geo_cache_hours" value="<?php echo absint( $geo_cache_hours ); ?>" class="small-text" min="0" max="720"> <?php echo esc_html__( 'hours', 'perflocale' ); ?>
				<p class="description"><?php echo esc_html__( 'How long to keep the country found for a visitor\'s network. Set to 0 to look it up on every first visit. Not used with a GeoIP database file: reading the file is as fast as reading a kept country, so nothing is kept.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
		$geo_lang_repo    = new \PerfLocale\Database\Repository\LanguageRepository( \PerfLocale\Plugin::get_instance()->get( 'cache' ) );
		$geo_langs        = $geo_lang_repo->get_active();
		$geo_default      = $geo_lang_repo->get_default();
		$geo_default_slug = is_object( $geo_default ) && ! empty( $geo_default->slug ) ? (string) $geo_default->slug : '';

		// The table renders only with a non-default active language to map.
		$geo_mappable = array_values( array_filter( $geo_langs, static fn( $l ) => ! empty( $l->slug ) && (string) $l->slug !== $geo_default_slug ) );

		if ( count( $geo_mappable ) >= 1 ) :
			?>
		<tr class="perflocale-geo-field"<?php echo $redirect_geo ? '' : ' hidden'; ?>>
			<th scope="row"><?php echo esc_html__( 'Country Mapping', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-bottom:8px;"><?php echo esc_html__( 'Map country codes to languages. Comma-separated ISO 3166-1 alpha-2 codes (e.g., US,GB,AU).', 'perflocale' ); ?></p>
				<?php
				// The note depends on whether the default locale has a country: GeoIP redirects only away from
				// the default, so a generic default (ar) needs no mapping.
				$default_label        = is_object( $geo_default ) ? \PerfLocale\Admin\LanguageLabel::get( $geo_default ) : $geo_default_slug;
				$default_locale       = is_object( $geo_default ) ? (string) ( $geo_default->locale ?? '' ) : '';
				$default_locale_parts = explode( '_', $default_locale );
				$default_has_country  = isset( $default_locale_parts[1] ) && preg_match( '/^[A-Za-z]{2}$/', $default_locale_parts[1] );

				if ( $default_has_country ) :
					?>
				<p class="description" style="margin-bottom:8px;color:#50575e;">
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: default language name (e.g. "English (US)"). */
							__( 'The default language (<strong>%s</strong>) is intentionally not mappable here - visitors whose country doesn&rsquo;t match any other mapping already stay on the default, so an explicit mapping for it would over-redirect.', 'perflocale' ),
							esc_html( $default_label )
						)
					);
					?>
				</p>
				<?php else : ?>
				<p class="description" style="margin-bottom:8px;color:#50575e;">
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: default language name (e.g. "Arabic"), 2: default language locale (e.g. "ar"). */
							__( 'Your default language (<strong>%1$s</strong>, locale <code>%2$s</code>) doesn&rsquo;t carry a country in its locale - that&rsquo;s fine. Visitors from any country that isn&rsquo;t mapped to a different language above will stay on the default automatically. <strong>You don&rsquo;t need a country code for the default</strong>; the default IS the catch-all.', 'perflocale' ),
							esc_html( $default_label ),
							esc_html( $default_locale !== '' ? $default_locale : $geo_default_slug )
						)
					);
					?>
				</p>
				<?php endif; ?>
				<p class="description" style="margin-bottom:8px;color:#50575e;"><?php echo esc_html__( 'Rows you leave blank are auto-derived from each language\'s locale (e.g. de_DE → DE). Languages without a country in their locale must be filled in explicitly.', 'perflocale' ); ?></p>
				<?php $heading = __( 'Country Codes', 'perflocale' ); ?>
				<table class="widefat fixed perflocale-stack" style="max-width:500px;">
					<caption class="screen-reader-text"><?php echo esc_html__( 'GeoIP country codes per language.', 'perflocale' ); ?></caption>
					<thead><tr><th scope="col" style="width:40%;padding-left:8px;"><?php echo esc_html__( 'Language', 'perflocale' ); ?></th><th scope="col"><?php echo esc_html( $heading ); ?></th></tr></thead>
					<tbody>
					<?php
					foreach ( $geo_mappable as $gl ) :
						$flag      = \PerfLocale\Helper::get_flag_emoji( $gl );
						$saved_val = $geo_country_map[ $gl->slug ] ?? '';

						// The locale's country (`en_US` gives `US`) is only the placeholder: the runtime derives it for a
						// blank row, so it is never stored.
						$locale_parts     = explode( '_', (string) ( $gl->locale ?? '' ) );
						$placeholder_code = isset( $locale_parts[1] ) && preg_match( '/^[A-Za-z]{2}$/', $locale_parts[1] )
							? strtoupper( substr( $locale_parts[1], 0, 2 ) )
							: '';
						?>
						<tr>
							<td style="padding-left:8px;"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::flagged( $gl ) ); ?></td>
							<td data-colname="<?php echo esc_attr( $heading ); ?>">
								<input type="text" name="geo_country_map[<?php echo esc_attr( $gl->slug ); ?>]" aria-label="<?php echo esc_attr( \PerfLocale\Admin\LanguageLabel::get( $gl ) . ': ' . $heading ); ?>" value="<?php echo esc_attr( $saved_val ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $placeholder_code !== '' ? $placeholder_code : __( 'e.g. SA, AE, EG', 'perflocale' ) ); ?>" pattern="^([A-Za-z]{2})(\s*,\s*[A-Za-z]{2})*$" style="width:100%;">
								<?php self::print_orig( 'geo_country_map', (string) $saved_val, (string) $gl->slug ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</td>
		</tr>
		<?php endif; ?>
		<tr>
			<th scope="row">
				<label for="perflocale-cookie-lifetime"><?php echo esc_html__( 'Cookie Lifetime', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="number" id="perflocale-cookie-lifetime" name="cookie_lifetime" value="<?php echo absint( $cookie_lifetime ); ?>" class="small-text" min="1" max="3650"> <?php echo esc_html__( 'days', 'perflocale' ); ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Language Cookie', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="disable_language_cookie" value="1" <?php checked( (bool) $this->settings->get( 'disable_language_cookie' ) ); ?>>
					<?php echo esc_html__( 'Cookieless mode - never set the language-preference cookie (perflocale_lang).', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'For strict GDPR / cookie-consent setups. Language routing keeps working (it is URL-based); you lose "remember my language" on non-prefixed URLs, and the automatic first-visit redirects (browser language, GeoIP, edge hint) do not run, because without the cookie they would redirect the visitor again on every page. A consent plugin can also gate the cookie via the perflocale/privacy/consent_given filter.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Merge checkbox sync fields with custom meta keys from textarea.
	 *
	 * @return array<int, string>
	 */
	private function merge_sync_fields(): array {
		// Repeated nonce check next to the $_POST reads for Plugin Check; AdminController::on_admin_init()
		// is the real gate.
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'perflocale_save_settings' ) ) {
			return [];
		}

		$checkbox_fields = isset( $_POST['sync_fields'] )
			? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['sync_fields'] ) )
			: [];

		$custom_meta = isset( $_POST['custom_sync_meta'] )
			? array_filter( array_map( 'sanitize_text_field', array_map( 'trim', explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['custom_sync_meta'] ) ) ) ) ) )
			: [];

		$fields = array_values( array_unique( array_merge( $checkbox_fields, $custom_meta ) ) );

		// The plugin's own meta keys (registry entries with sync `never`, and `_perflocale_` keys) and other plugins'
		// state keys describe one post each: mirrored, a sibling would take over another post's data. Left out and named.
		self::$refused_sync_fields = array_values( array_filter( $fields, [ self::class, 'is_refused_sync_key' ] ) );

		return array_values( array_diff( $fields, self::$refused_sync_fields ) );
	}

	/**
	 * Sync Fields entries the last settings save left out because they are
	 * the plugin's own meta keys.
	 *
	 * @return array<int, string>
	 */
	public static function last_refused_sync_fields(): array {
		return self::$refused_sync_fields;
	}

	/**
	 * Whole-number fields the last settings save refused (stored value kept).
	 *
	 * @return array<int, string>
	 */
	public static function last_refused_numbers(): array {
		return self::$refused_numbers;
	}

	/**
	 * The `sync-refused` keys merge_sync_fields() refuses (no space; never synced); a crafted link names no sentence.
	 *
	 * @param string $keys Comma-separated meta keys from the redirect.
	 * @return list<string>
	 */
	private static function refused_sync_keys( string $keys ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $keys ) ), static fn( string $key ): bool => 1 === preg_match( '/^[^\s\p{Z}\p{C}]{1,255}$/u', $key ) && self::is_refused_sync_key( $key ) ) );
	}

	/**
	 * Whether Sync Fields refuses a key, as ContentSync::sync_fields_to_post() does. Accepted: total_sales, which it leaves
	 * alone on products only (another post type may have its own field of that name).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function is_refused_sync_key( string $key ): bool {
		require_once __DIR__ . '/../../Translation/ForeignStateKeys.php';

		return DataRegistry::is_never_sync_meta( $key ) || \PerfLocale\Translation\ForeignStateKeys::has( $key ) || in_array( $key, [ '_wc_average_rating', '_wc_review_count' ], true );
	}

	/**
	 * Screen labels of the refused whole-number fields named in the redirect; unknown keys are dropped.
	 *
	 * @param string $keys Comma-separated field keys.
	 * @return array<int, string>
	 */
	private static function refused_number_labels( string $keys ): array {
		$labels = [
			'cookie_lifetime'       => __( 'Cookie Lifetime', 'perflocale' ),
			'geo_cache_hours'       => __( 'Cache Duration', 'perflocale' ),
			'mt_monthly_char_limit' => __( 'Monthly Character Limit', 'perflocale' ),
			'mt_network_char_limit' => __( 'Monthly Character Limit', 'perflocale' ),
			'mt_context_neighbours' => __( 'Neighbouring parts', 'perflocale' ),
			'mt_context_max_chars'  => __( 'Maximum context characters per piece', 'perflocale' ),
		];

		foreach ( self::PACE_FIELDS as $key => $provider ) {
			/* translators: %s: machine translation provider name */
			$labels[ $key ] = sprintf( __( 'Characters per minute (%s)', 'perflocale' ), $provider );
		}

		return array_values( array_intersect_key( $labels, array_flip( explode( ',', $keys ) ) ) );
	}

	/**
	 * Whether the last settings save refused a new agency URL that is not https.
	 *
	 * @since 1.0.7.5
	 */
	public static function last_refused_agency_url(): bool {
		return self::$refused_agency_url;
	}

	/**
	 * Whether this POST edits the WooCommerce currency table: the add-on is on and the form shows the table
	 * (CurrencyRows::form_edits(), the same test as the add-on's page check).
	 *
	 * @param string $tab Settings tab posted.
	 * @return bool
	 */
	private static function currency_table_edit( string $tab ): bool {
		if ( 'woocommerce' !== $tab || ! class_exists( 'PerfLocaleWooCommerce', false ) ) {
			return false;
		}

		require_once dirname( __DIR__, 2 ) . '/WooCommerce/CurrencyRows.php';
		require_once dirname( __DIR__, 3 ) . '/addons/woocommerce/PerfLocaleWooCommerceAdmin.php';

		return \PerfLocale\WooCommerce\CurrencyRows::form_edits( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by AdminController; only keys are checked.
	}

	/**
	 * Whether the last save left per-language currency off although it was ticked: the form showed no table.
	 *
	 * @since 1.0.8.3
	 * @return bool
	 */
	public static function last_switch_kept_off(): bool {
		return self::$switch_kept_off;
	}

	/**
	 * Why the last settings save stored nothing for its currency table ('store-currency', 'form-cut'); '' when it did not refuse.
	 *
	 * @since 1.0.8.3
	 * @return string
	 */
	public static function last_currency_refusal(): string {
		return self::$currency_refusal;
	}

	/**
	 * Keep `wp_template` and `wp_template_part` switched on together.
	 *
	 * One feature behind two types: a template without its parts renders a half-translated page.
	 * `perflocale/translatable_post_types` can still enable one alone.
	 *
	 * @param array<int, string> $types Submitted post types.
	 * @return array<int, string>
	 */
	private static function pair_block_template_types( array $types ): array {
		$has_any = array_intersect( [ 'wp_template', 'wp_template_part' ], $types ) !== [];

		// Add the missing one of the pair after the rest, and leave every other
		// entry where it is, so an unchanged list is written back unchanged.
		if ( $has_any ) {
			$types[] = 'wp_template';
			$types[] = 'wp_template_part';
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * The Content ReSync machine translation context choice, as the Translation tab shows it.
	 *
	 * @return string
	 */
	private function mt_context_label(): string {
		return match ( \PerfLocale\MachineTranslation\ContextSettings::mode( $this->settings ) ) {
			'neighbours' => sprintf(
				/* translators: %d: number of parts before and after each part */
				_n( 'Neighbouring parts: %d before and after each part.', 'Neighbouring parts: %d before and after each part.', \PerfLocale\MachineTranslation\ContextSettings::neighbours( $this->settings ), 'perflocale' ),
				\PerfLocale\MachineTranslation\ContextSettings::neighbours( $this->settings )
			),
			'section'    => __( 'Whole section.', 'perflocale' ),
			default      => __( 'Off: each part is sent on its own.', 'perflocale' ),
		};
	}

	/**
	 * The Content ReSync "Include" checkboxes: registered translatable post types by label, then custom fields.
	 *
	 * @return array<string, string> Entry => label.
	 */
	private function resync_include_entries(): array {
		$entries = [];

		foreach ( $this->settings->get_site_translate_post_types() as $type ) {
			$object           = get_post_type_object( $type );
			$entries[ $type ] = $object instanceof \WP_Post_Type ? \PerfLocale\Util\Scalar::str( $object->labels->name ?? $type ) : $type;
		}

		$entries[ \PerfLocale\Resync\Scope::CUSTOM_FIELDS ] = __( 'Custom fields', 'perflocale' );

		return $entries;
	}

	/**
	 * The post types the Translation tab shows a checkbox for: the public ones
	 * except `attachment`, and the curated non-public ones.
	 *
	 * @return array{0: array<string, \WP_Post_Type>, 1: array<string, \WP_Post_Type>} Public types, then non-public types.
	 */
	private function translation_tab_post_types(): array {
		$all_post_types = get_post_types( [ 'public' => true ], 'objects' );

		// `attachment` is never offered: media is translated in place (MediaTranslationManager), and
		// scoping it would language-filter every front-end attachment query.
		unset( $all_post_types['attachment'] );

		// Curated, not get_post_types( [ 'public' => false ] ): listed only when something serves the
		// translation. Template types rely on PostQueryFilter::never_scoped_post_types(): see
		// docs-ai/11-code-rationale.md, "SettingsPage: non-public post types".
		/**
		 * Non-public post types offered on the settings screen.
		 *
		 * @hook perflocale/settings/non_public_post_types
		 * @param string[] $types Post type names.
		 */
		$non_public_names = (array) apply_filters(
			'perflocale/settings/non_public_post_types',
			[ 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ]
		);

		$non_public_types = [];

		foreach ( $non_public_names as $non_public_name ) {
			$non_public_object = get_post_type_object( (string) $non_public_name );

			// Registered and not public only: a public type is already listed above.
			if ( $non_public_object && empty( $non_public_object->public ) ) {
				$non_public_types[ $non_public_object->name ] = $non_public_object;
			}
		}

		return [ $all_post_types, $non_public_types ];
	}

	/**
	 * The "What it does" text of a content type row: core's own, else the registered description, else a fallback.
	 *
	 * @param string $post_type   Post type name.
	 * @param mixed  $description Its registered description.
	 * @return string Plain text.
	 */
	private static function content_type_description( string $post_type, mixed $description ): string {
		$core    = [
			'post' => __( 'Blog posts and news articles.', 'perflocale' ),
			'page' => __( 'Pages such as Home, About and Contact.', 'perflocale' ),
		];
		$own     = is_string( $description ) ? trim( wp_strip_all_tags( $description ) ) : '';
		$default = $core[ $post_type ] ?? ( '' !== $own ? wp_trim_words( $own, 16, '…' ) : __( 'Content added by a plugin or your theme.', 'perflocale' ) );

		/**
		 * Filters the "What it does" text of a content type in the Content to translate table at Settings > Translation.
		 *
		 * @hook perflocale/settings/content_type_description
		 * @since 1.0.8
		 * @api
		 *
		 * @param string $text      Plain text, escaped on output. Default: PerfLocale's text, the type's description or a general line.
		 * @param string $post_type Post type name.
		 * @return string Plain text; a non-string or empty return keeps the default.
		 */
		return self::filtered_text( 'perflocale/settings/content_type_description', apply_filters( 'perflocale/settings/content_type_description', $default, $post_type ), $default );
	}

	/**
	 * Load the row texts of booted bundled add-ons (addons/<id>/content-types.php) for this table only.
	 *
	 * @return void
	 */
	private static function load_addon_content_types(): void {
		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( \PerfLocale\Plugin::SERVICE_ADDONS ) ) {
			return;
		}

		$registry = $plugin->addon_registry();

		foreach ( array_keys( $registry->get_loaded_addons() ) as $id ) {
			$file = dirname( __DIR__, 3 ) . '/addons/' . $id . '/content-types.php';

			if ( $registry->is_bundled( $id ) && $registry->is_booted( $id ) && is_readable( $file ) ) {
				require_once $file;
			}
		}
	}

	/**
	 * A text filter's result: a non-string is reported; it or an empty text gives the default.
	 *
	 * @param string $hook     Hook name.
	 * @param mixed  $text     What the callbacks returned.
	 * @param string $fallback Unfiltered text.
	 * @return string
	 */
	private static function filtered_text( string $hook, mixed $text, string $fallback ): string {
		if ( ! is_string( $text ) ) {
			return \PerfLocale\Util\FilterReturn::rejected( $hook, $text, $fallback );
		}

		$text = trim( $text );

		return '' === $text ? $fallback : $text;
	}

	/**
	 * One Content to translate row; the Item cell is the checkbox's label.
	 *
	 * @param string             $value   Checkbox value.
	 * @param string             $label   Item name.
	 * @param array<int, string> $types   Post type names for the Type column.
	 * @param string             $note    What it does.
	 * @param bool               $checked Ticked.
	 * @return void
	 */
	private function content_to_translate_row( string $value, string $label, array $types, string $note, bool $checked ): void {
		$id = 'perflocale-ctt-' . sanitize_html_class( $value );
		?>
		<tr>
			<td class="perflocale-ctt-check"><input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="translatable_post_types[]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $checked ); ?>></td>
			<td><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></td>
			<td class="perflocale-ctt-types">
				<?php foreach ( $types as $type ) : ?>
					<code><?php echo esc_html( $type ); ?></code>
				<?php endforeach; ?>
			</td>
			<td class="perflocale-ctt-note"><?php echo esc_html( $note ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Render a Translation subtab's fields.
	 *
	 * @param string $subtab 'general', 'content-resync' or 'bulk'.
	 * @return void
	 */
	private function render_translation_tab( string $subtab = 'general' ): void {
		if ( 'content-resync' === $subtab ) {
			$this->render_content_resync_tab();
			return;
		}

		if ( 'bulk' === $subtab ) {
			$this->render_bulk_translation_tab();
			return;
		}

		$translatable_pts  = $this->settings->get_translatable_post_types();
		$translatable_taxs = $this->settings->get_translatable_taxonomies();
		$default_status    = (string) $this->settings->get( 'default_translation_status' );
		$auto_stubs        = (bool) $this->settings->get( 'auto_create_stubs' );
		$sync_fields       = (array) $this->settings->get( 'sync_fields' );
		$translate_slugs   = $this->settings->translate_slugs_enabled();
		$content_links     = $this->settings->content_links_enabled();

		[ $all_post_types, $non_public_types ] = $this->translation_tab_post_types();
		$all_taxonomies                        = get_taxonomies( [ 'public' => true ], 'objects' );

		$available_sync_fields = [
			'featured_image' => __( 'Featured Image', 'perflocale' ),
			'menu_order'     => __( 'Menu Order', 'perflocale' ),
			'post_parent'    => __( 'Page Parent', 'perflocale' ),
			'post_date'      => __( 'Publish Date', 'perflocale' ),
			'post_author'    => __( 'Author', 'perflocale' ),
			'comment_status' => __( 'Comment Status', 'perflocale' ),
			'ping_status'    => __( 'Ping Status', 'perflocale' ),
		];

		// Separate custom meta keys from the built-in sync fields.
		$builtin_keys     = array_keys( $available_sync_fields );
		$custom_sync_meta = array_filter( $sync_fields, fn( $f ) => ! in_array( $f, $builtin_keys, true ) );

		// Templates and template parts share one box (pair_block_template_types()).
		$site_building = array_filter( $non_public_types, static fn( $t ) => ! \PerfLocale\Translation\BlockTemplateSupport::is_template_type( $t->name ) );
		$has_templates = count( $site_building ) < count( $non_public_types );
		$part_labels   = [
			'wp_block'      => __( 'Synced patterns', 'perflocale' ),
			'wp_navigation' => __( 'Navigation menus', 'perflocale' ),
		];
		$item_notes    = [
			'wp_block'      => __( 'Each language gets its own copy; pages show the right one.', 'perflocale' ),
			'wp_navigation' => __( 'Translates the menu labels of block themes. Links follow the language anyway.', 'perflocale' ),
		];
		self::load_addon_content_types();

		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Content to translate', 'perflocale' ); ?></th>
			<td>
				<p class="description perflocale-ctt-hint"><?php echo esc_html__( 'Tick what each language should have its own version of. Unticked items stay in one language.', 'perflocale' ); ?></p>
				<div class="perflocale-table-responsive perflocale-ub-table-wrap perflocale-ctt-wrap">
				<table class="widefat perflocale-ctt-table">
					<caption class="screen-reader-text"><?php echo esc_html__( 'Content to translate', 'perflocale' ); ?></caption>
					<thead>
						<tr>
							<th scope="col" class="perflocale-ctt-check"><?php echo esc_html__( 'Translate', 'perflocale' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Item', 'perflocale' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Type', 'perflocale' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'What it does', 'perflocale' ); ?></th>
						</tr>
					</thead>
					<tbody class="perflocale-ctt-content">
						<tr class="perflocale-ctt-group"><th scope="rowgroup" colspan="4"><?php echo esc_html__( 'Your content', 'perflocale' ); ?></th></tr>
						<?php foreach ( $all_post_types as $pt ) : ?>
							<?php $this->content_to_translate_row( $pt->name, \PerfLocale\Util\Scalar::str( $pt->labels->name ?? $pt->name ), [ $pt->name ], self::content_type_description( $pt->name, $pt->description ), in_array( $pt->name, $translatable_pts, true ) ); ?>
						<?php endforeach; ?>
					</tbody>
					<?php if ( $non_public_types ) : ?>
						<tbody class="perflocale-ctt-site-parts">
							<tr class="perflocale-ctt-group"><th scope="rowgroup" colspan="4"><?php echo esc_html__( 'Site parts', 'perflocale' ); ?></th></tr>
							<?php foreach ( $site_building as $npt ) : ?>
								<?php $this->content_to_translate_row( $npt->name, $part_labels[ $npt->name ] ?? \PerfLocale\Util\Scalar::str( $npt->labels->name ?? $npt->name ), [ $npt->name ], $item_notes[ $npt->name ] ?? self::content_type_description( $npt->name, $npt->description ), in_array( $npt->name, $translatable_pts, true ) ); ?>
							<?php endforeach; ?>
							<?php if ( $has_templates ) : ?>
								<?php $this->content_to_translate_row( 'wp_template', __( 'Templates and template parts', 'perflocale' ), [ 'wp_template', 'wp_template_part' ], __( 'Text you typed into the header, footer, 404 page and other templates. Both switch on together. Templates you never changed already follow the theme\'s translations.', 'perflocale' ), array_intersect( [ 'wp_template', 'wp_template_part' ], $translatable_pts ) !== [] ); ?>
							<?php endif; ?>
						</tbody>
					<?php endif; ?>
				</table>
				</div>
				<?php self::print_rendered( 'translatable_post_types', array_values( array_intersect( array_map( 'strval', array_merge( array_keys( $all_post_types ), array_keys( $non_public_types ) ) ), $translatable_pts ) ) ); ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Translatable Taxonomies', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<?php foreach ( $all_taxonomies as $tax ) : ?>
						<label>
							<input type="checkbox" name="translatable_taxonomies[]" value="<?php echo esc_attr( $tax->name ); ?>" <?php checked( in_array( $tax->name, $translatable_taxs, true ) ); ?>>
							<?php echo esc_html( $tax->labels->name ); ?> <code>(<?php echo esc_html( $tax->name ); ?>)</code>
						</label><br>
					<?php endforeach; ?>
				</fieldset>
				<?php self::print_rendered( 'translatable_taxonomies', array_values( array_intersect( array_map( 'strval', array_keys( $all_taxonomies ) ), $translatable_taxs ) ) ); ?>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-default-status"><?php echo esc_html__( 'Default Translation Status', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-default-status" name="default_translation_status">
					<option value="draft" <?php selected( 'pending' !== $default_status ); ?>><?php echo esc_html__( 'Draft', 'perflocale' ); ?></option>
					<option value="pending" <?php selected( $default_status, 'pending' ); ?>><?php echo esc_html__( 'Pending Review', 'perflocale' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Auto-Create Stubs', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="auto_create_stubs" value="1" <?php checked( $auto_stubs ); ?>>
					<?php echo esc_html__( 'Automatically create empty translation stubs when content is published.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Sync Fields', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<?php foreach ( $available_sync_fields as $field_key => $field_label ) : ?>
						<label>
							<input type="checkbox" name="sync_fields[]" value="<?php echo esc_attr( $field_key ); ?>" <?php checked( in_array( $field_key, $sync_fields, true ) ); ?>>
							<?php echo esc_html( $field_label ); ?>
						</label><br>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php echo esc_html__( 'These fields will be kept in sync across all translations.', 'perflocale' ); ?></p>
				<?php if ( defined( 'PODS_VERSION' ) ) : ?>
					<p class="description"><?php echo esc_html__( 'Sync Fields copies Pods relationship, image and file fields from the original to its translations. Two-way relationships are copied only when a translation is created, and not at all when the other side has a limit.', 'perflocale' ); ?></p>
				<?php endif; ?>
				<br>
				<label for="perflocale-custom-sync-meta"><strong><?php echo esc_html__( 'Custom Meta Keys', 'perflocale' ); ?></strong></label>
				<textarea id="perflocale-custom-sync-meta" name="custom_sync_meta" rows="3" class="large-text code" placeholder="<?php echo esc_attr__( 'my_custom_meta_key', 'perflocale' ); ?>"><?php echo esc_textarea( implode( "\n", $custom_sync_meta ) ); ?></textarea>
				<p class="description"><?php echo esc_html__( 'One meta key per line. These custom fields will be synced across translations (e.g., ACF fields, WooCommerce fields).', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Sync Term Hierarchy', 'perflocale' ); ?></th>
			<td>
				<?php $sync_term_hierarchy = (bool) $this->settings->get( 'sync_term_hierarchy', true ); ?>
				<label>
					<input type="checkbox" name="sync_term_hierarchy" value="1" <?php checked( $sync_term_hierarchy ); ?>>
					<?php echo esc_html__( 'Keep category/term parent structure identical across languages (parents mapped to each language\'s own translated terms).', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Uncheck to allow deliberately different category trees per language - e.g. a smaller, flatter catalog in one market. Term names, slugs, and descriptions are always translator-owned.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Translate Slugs', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="translate_slugs" value="1" <?php checked( $translate_slugs ); ?>>
					<?php echo esc_html__( 'Allow post and term slugs to be translated per language.', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Term archives use the clean per-language slug PerfLocale records - German stays at /de/tutorials/ rather than the unique tutorials-de the database needed - but the plugin does not translate slugs for you.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/url-routing/#translated-slugs" target="_blank" rel="noopener"><?php echo esc_html__( 'How display slugs work', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Update links in translations', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="content_link_mapping" value="1" <?php checked( $content_links ); ?>>
					<?php echo esc_html__( 'Update links in translations', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'When a translation is saved by machine translation or an XLIFF import, links to other pages of this site point to their published translation in the same language. Links to pages that are not translated yet stay as they are and are updated the next time the translation is machine translated or imported.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the Translation > Content ReSync fields; while it is off, only its switch.
	 *
	 * @return void
	 */
	private function render_content_resync_tab(): void {
		$resync_on       = \PerfLocale\Util\ResyncSwitch::on();
		$resync_stored   = (bool) $this->settings->get( 'resync_enabled' );
		$resync_excluded = array_values( array_filter( (array) $this->settings->get( 'resync_excluded', [] ), 'is_string' ) );
		$resync_mt_on    = $this->settings->mt_enabled();

		// The other ReSync fields are not printed while it is off, so its classes stay unloaded.
		$resync_person    = '';
		$resync_changed   = '';
		$resync_threshold = 100;
		$resync_keep      = true;

		if ( $resync_on ) {
			$resync_person    = \PerfLocale\Resync\ResyncSettings::person_blocks( $this->settings );
			$resync_changed   = \PerfLocale\Resync\ResyncSettings::changed_parts( $this->settings );
			$resync_threshold = \PerfLocale\Resync\ResyncSettings::match_threshold( $this->settings );
			$resync_keep      = \PerfLocale\Resync\ResyncSettings::keep_exceptions( $this->settings );
		}

		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Content ReSync', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="resync_enabled" value="1" <?php checked( $resync_stored ); ?>>
					<?php echo esc_html__( 'Turn on Content ReSync', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Brings the changes you make to the original over to its translations when you choose Resync from source or Update translations. You see an estimate first, and changes to published translations wait on a review screen. While it is off, it adds nothing to your site.', 'perflocale' ); ?></p>
				<?php if ( $resync_on !== $resync_stored ) : ?>
					<p class="description"><strong><?php echo esc_html( $resync_on ? __( 'A filter on this site keeps Content ReSync on, whatever this setting says.', 'perflocale' ) : __( 'A filter on this site keeps Content ReSync off, whatever this setting says.', 'perflocale' ) ); ?></strong></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php if ( $resync_on ) : ?>
			<?php if ( \PerfLocale\Resync\Store::legacy_sqlite() ) : ?>
		<tr>
			<td colspan="2"><div class="notice notice-warning inline"><p><?php echo esc_html( \PerfLocale\Resync\Store::unavailable_text() ); ?></p></div></td>
		</tr>
			<?php endif; ?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Content to update', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php echo esc_html__( 'Content ReSync: content to update', 'perflocale' ); ?></legend>
					<?php foreach ( $this->resync_include_entries() as $resync_entry => $resync_label ) : ?>
						<label>
							<input type="checkbox" name="resync_included[]" value="<?php echo esc_attr( $resync_entry ); ?>" <?php checked( ! in_array( $resync_entry, $resync_excluded, true ) ); ?>>
							<?php self::print_rendered( 'resync_included', [ (string) $resync_entry ] ); ?>
							<?php echo esc_html( $resync_label ); ?>
						</label><br>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php echo esc_html__( 'Which content types and custom fields to keep up to date. Content types you start translating later are included.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Changed and new parts', 'perflocale' ); ?></th>
			<td>
				<?php // A radio only where there is a choice: machine translation on, or a stored machine choice to switch back from. ?>
				<?php if ( $resync_mt_on || 'machine' === $resync_changed ) : ?>
					<fieldset>
						<legend class="screen-reader-text"><?php echo esc_html__( 'Content ReSync: changed and new parts', 'perflocale' ); ?></legend>
						<label>
							<input type="radio" name="resync_changed_parts" value="source" <?php checked( $resync_changed, 'source' ); ?>>
							<?php echo esc_html__( 'Leave them in the original language for a translator', 'perflocale' ); ?>
						</label>
						<?php if ( $resync_mt_on ) : ?>
							<br>
							<label>
								<input type="radio" name="resync_changed_parts" value="machine" <?php checked( $resync_changed, 'machine' ); ?>>
								<?php echo esc_html__( 'Machine translate them', 'perflocale' ); ?>
							</label>
						<?php endif; ?>
					</fieldset>
					<?php if ( ! $resync_mt_on && 'machine' === $resync_changed ) : ?>
						<p class="description"><?php echo esc_html__( 'Set to machine translate them, but machine translation is off: nothing runs until machine translation is switched on, or until you choose to leave them for a translator.', 'perflocale' ); ?></p>
					<?php endif; ?>
					<p class="description"><?php echo esc_html__( 'Parts such as paragraphs and headings that are new or changed in the original. Machine translation shows the characters it will use before anything runs. Parts left for a translator stay as they are until someone translates them or the original changes again.', 'perflocale' ); ?></p>
					<p class="description"><?php echo esc_html__( 'When you change this setting, updates you rejected are offered again at the next update. When parts are left for a translator, the update puts the text of the original into the translation.', 'perflocale' ); ?></p>
					<?php if ( ! $resync_mt_on ) : ?>
						<p class="description">
							<?php echo esc_html__( 'Machine translated parts can be chosen when machine translation is on.', 'perflocale' ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=machine-translation' ) ); ?>"><?php echo esc_html__( 'Machine translation settings', 'perflocale' ); ?></a>
						</p>
					<?php endif; ?>
				<?php else : ?>
					<p class="description">
						<?php echo esc_html__( 'Changed and new parts stay in the original language for a translator. To machine translate them, turn on machine translation.', 'perflocale' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=machine-translation' ) ); ?>"><?php echo esc_html__( 'Machine translation settings', 'perflocale' ); ?></a>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="perflocale-resync-match-threshold"><?php echo esc_html__( 'Keep the translation for small edits', 'perflocale' ); ?></label></th>
			<td>
				<select id="perflocale-resync-match-threshold" name="resync_match_threshold" aria-describedby="perflocale-resync-match-threshold-description">
					<?php foreach ( \PerfLocale\Resync\RunOptions::THRESHOLDS as $resync_value ) : ?>
						<option value="<?php echo esc_attr( (string) $resync_value ); ?>" <?php selected( $resync_threshold, $resync_value ); ?>>
							<?php
							echo esc_html(
								100 === $resync_value
									? __( 'Off: update every changed part', 'perflocale' )
									/* translators: %d: how similar the changed source text is, in percent. */
									: sprintf( __( 'Keep the old translation when the text is at least %d%% the same', 'perflocale' ), $resync_value )
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="description" id="perflocale-resync-match-threshold-description"><?php echo esc_html__( 'Example: you fix a typo in the original. The translation keeps its text and is marked Outdated, so someone can check it.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Keep per-language blocks and media', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="resync_keep_exceptions" value="1" <?php checked( $resync_keep ); ?>>
					<?php echo esc_html__( 'Keep the blocks, images and links that only a translation has', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Example: the French page has an extra block about a local office, or a different image. When this is on, updates keep them. When it is off, the translation follows the original exactly: extra blocks are removed, missing ones come back, and the original\'s images and links replace its own. Such an update always waits for review.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'When a translation was edited outside ReSync', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php echo esc_html__( 'Content ReSync: when a translation was edited outside ReSync', 'perflocale' ); ?></legend>
					<label>
						<input type="radio" name="resync_person_blocks" value="<?php echo esc_attr( \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_ALWAYS ); ?>" <?php checked( $resync_person, \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_ALWAYS ); ?>>
						<?php echo esc_html__( 'Ask every time (recommended)', 'perflocale' ); ?>
					</label>
					<p class="description"><?php echo esc_html__( 'Example: an editor rewrote a German paragraph. Each time its English original changes, the update waits on the review screen, so the edit is never replaced without someone checking.', 'perflocale' ); ?></p>
					<label>
						<input type="radio" name="resync_person_blocks" value="<?php echo esc_attr( \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_ONCE ); ?>" <?php checked( $resync_person, \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_ONCE ); ?>>
						<?php echo esc_html__( 'Ask once, then follow the original', 'perflocale' ); ?>
					</label>
					<p class="description"><?php echo esc_html__( 'The first update after the edit waits for review. After you apply or keep it, later updates no longer wait because of that edit.', 'perflocale' ); ?></p>
					<label>
						<input type="radio" name="resync_person_blocks" value="<?php echo esc_attr( \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_NEVER ); ?>" <?php checked( $resync_person, \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_NEVER ); ?>>
						<?php echo esc_html__( 'Never ask: replace those edits with the original', 'perflocale' ); ?>
					</label>
					<p class="description"><?php echo esc_html__( 'Example: the edited German paragraph is replaced when its English original changes. Every update can be undone. Good for sites that use only machine translation. Runs without a signed-in user (scheduled or command-line) still ask.', 'perflocale' ); ?> <?php echo esc_html__( 'Custom fields, such as SEO titles, are replaced too.', 'perflocale' ); ?></p>
				</fieldset>
				<?php if ( \PerfLocale\Resync\ResyncSettings::PERSON_BLOCKS_NEVER === $resync_person ) : ?>
				<p class="description"><strong><?php echo esc_html__( 'Edits made outside ReSync in a translation are replaced by the next update from the original. Each update can be undone.', 'perflocale' ); ?></strong></p>
				<?php endif; ?>
				<p class="description"><?php echo esc_html__( 'Edits in the editor and changes made by other plugins both count. Text outside blocks (classic content) that was changed outside ReSync: with the first choice, every later update that changes it waits for review.', 'perflocale' ); ?></p>
			</td>
		</tr>
			<?php if ( $resync_mt_on ) : ?>
			<tr>
				<th scope="row"><?php echo esc_html__( 'Machine translation context', 'perflocale' ); ?></th>
				<td>
					<p>
						<?php echo esc_html( $this->mt_context_label() ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=machine-translation' ) ); ?>"><?php echo esc_html__( 'Change it in the machine translation settings', 'perflocale' ); ?></a>
					</p>
				</td>
			</tr>
		<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the Translation > Bulk Translation tools (buttons, no settings).
	 *
	 * @return void
	 */
	private function render_bulk_translation_tab(): void {
		$resync_on = \PerfLocale\Util\ResyncSwitch::on();

		// The bulk tools below run from admin-settings.js on perflocaleBulkFetch (admin-bulk-fetch.js);
		// this tab loads the helper and gives them their data.
		\PerfLocale\Admin\Assets::enqueue_script( 'perflocale-admin-bulk-fetch', 'admin-bulk-fetch.js' );
		\PerfLocale\Admin\Assets::add_dependency( 'perflocale-admin-settings', 'perflocale-admin-bulk-fetch' );

		wp_localize_script(
			'perflocale-admin-settings',
			'perflocaleTranslationData',
			[
				'taxNonce'         => \PerfLocale\Admin\PostGate::ajax_nonce( 'perflocale_create_taxonomy_translations' ),
				'postLangNonce'    => \PerfLocale\Admin\PostGate::ajax_nonce( 'perflocale_assign_post_languages' ),
				'genTrNonce'       => \PerfLocale\Admin\PostGate::ajax_nonce( 'perflocale_generate_missing_translations' ),
				'i18nCreating'     => __( 'Creating taxonomy translations...', 'perflocale' ),
				'i18nAssigning'    => __( 'Assigning default language to unlinked posts...', 'perflocale' ),
				'i18nFailed'       => __( 'Failed', 'perflocale' ),
				'i18nFailedDot'    => __( 'Failed.', 'perflocale' ),
				'i18nDone'         => __( 'Done', 'perflocale' ),
				'i18nTaxonomy'     => __( 'Taxonomy', 'perflocale' ),
				'i18nPostType'     => __( 'Post type', 'perflocale' ),
				'i18nCreated'      => __( 'Created', 'perflocale' ),
				'i18nExisted'      => __( 'Existed', 'perflocale' ),
				'i18nAssigned'     => __( 'Assigned', 'perflocale' ),
				'i18nNetworkError' => __( 'Network error', 'perflocale' ),
			]
		);

		?>
		<?php $unimported = \PerfLocale\Migration\MigrationState::unimported_sources(); ?>
		<?php if ( $unimported !== [] ) : ?>
			<tr>
				<td colspan="2">
					<div class="notice notice-warning inline">
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: source plugin name(s), e.g. "WPML" or "WPML and Polylang" */
									__( '%s translations were found that have not been imported yet. Import them first (Settings → Export & Import). The tools below, run before the import, give those translations the default language and create duplicate drafts.', 'perflocale' ),
									\PerfLocale\Migration\MigrationState::source_names( $unimported )
								)
							);
							?>
						</p>
					</div>
				</td>
			</tr>
		<?php endif; ?>
		<?php $incomplete = $unimported === [] ? \PerfLocale\Migration\MigrationState::incomplete_sources() : []; ?>
		<?php if ( $incomplete !== [] ) : ?>
			<tr>
				<td colspan="2">
					<div class="notice notice-warning inline">
						<p><?php echo esc_html( \PerfLocale\Migration\MigrationState::incomplete_message( $incomplete ) ); ?></p>
					</div>
				</td>
			</tr>
		<?php endif; ?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Taxonomy Translations', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin:0 0 8px;">
					<?php echo esc_html__( 'Create translation stubs for all terms in your translatable taxonomies (categories, tags, etc.) across all active languages. Term names will be translated using local WordPress translations first, then machine translation if enabled. Existing translations will not be affected.', 'perflocale' ); ?>
				</p>
				<div style="display:flex;align-items:center;gap:8px;">
					<button type="button" class="button" id="perflocale-create-tax-translations">
						<?php echo esc_html__( 'Create Taxonomy Translations', 'perflocale' ); ?>
					</button>
				</div>
				<div id="perflocale-tax-progress" style="display:none;margin-top:10px;max-width:420px;">
					<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
						<span id="perflocale-tax-status" style="font-size:13px;color:#50575e;"></span>
						<span id="perflocale-tax-percent" style="font-size:12px;color:#50575e;font-weight:500;"></span>
					</div>
					<div style="width:100%;height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;">
						<div id="perflocale-tax-bar" style="width:0;height:100%;background:#2271b1;border-radius:4px;transition:width 0.3s ease;"></div>
					</div>
				</div>
				<div id="perflocale-tax-result" style="margin-top:8px;"></div>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Assign Default Language', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin:0 0 8px;">
					<?php echo esc_html__( 'Give every item that has no language yet the site\'s default language. This covers every content type ticked under Translation > General - posts, pages, products, and the types your addons add, such as forms and patterns. Anything that already has a language is left alone. Run it once after installing PerfLocale on an existing site, so language-aware pickers (nav menus, category checklists) stop offering unmanaged content in every language. Large sites are processed in batches and the button keeps going until it is finished.', 'perflocale' ); ?>
				</p>
				<p class="description" style="margin:0 0 8px;">
					<strong><?php echo esc_html__( 'This is step 1 of 2.', 'perflocale' ); ?></strong>
					<?php echo esc_html__( 'Assigning a language is what makes "Generate Missing Translations" below able to see your existing content. Run this one first, then that one.', 'perflocale' ); ?>
				</p>
				<div style="display:flex;align-items:center;gap:8px;">
					<button type="button" class="button" id="perflocale-assign-post-langs">
						<?php echo esc_html__( 'Assign Default Language to Unlinked Posts', 'perflocale' ); ?>
					</button>
				</div>
				<div id="perflocale-postlang-progress" style="display:none;margin-top:10px;max-width:420px;">
					<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
						<span id="perflocale-postlang-status" style="font-size:13px;color:#50575e;"></span>
						<span id="perflocale-postlang-percent" style="font-size:12px;color:#50575e;font-weight:500;"></span>
					</div>
					<div style="width:100%;height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;">
						<div id="perflocale-postlang-bar" style="width:0;height:100%;background:#2271b1;border-radius:4px;transition:width 0.3s ease;"></div>
					</div>
				</div>
				<div id="perflocale-postlang-result" style="margin-top:8px;"></div>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Generate Missing Translations', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin:0 0 8px;">
					<?php echo esc_html__( 'Create the missing translation drafts for content you already have, in every active language. Use this when you enable a new language, or turn on a content type whose existing items have no translations yet - forms and patterns are the usual cases, because nothing creates those in bulk otherwise.', 'perflocale' ); ?>
				</p>
				<p class="description" style="margin:0 0 8px;">
					<strong><?php echo esc_html__( 'Run "Assign Default Language" first.', 'perflocale' ); ?></strong>
					<?php echo esc_html__( 'This button only finds items that already have a language, so on a site that had content before PerfLocale it reports nothing to do until the button above has run.', 'perflocale' ); ?>
				</p>
				<p class="description" style="margin:0 0 8px;">
					<?php echo esc_html__( 'Creates empty drafts. Custom fields are copied from the original.', 'perflocale' ); ?>
					<?php echo esc_html__( 'Nothing becomes visible to visitors, and nothing is sent to a provider. Existing translations are never touched, so running it twice creates nothing the second time. It tells you how many it will create before it starts.', 'perflocale' ); ?>
				</p>
				<?php
				// The Translations page's "Update translations" dialog: shown to a user who can open the page and the dialog.
				$can_open_dialog = $resync_on && current_user_can( 'perflocale_manage_translations' ) && current_user_can( 'perflocale_translate' );
				?>
				<?php if ( $can_open_dialog ) : ?>
					<p class="description perflocale-generate-dialog">
						<?php
						// Machine translated drafts only when machine translation is on and the user may use it.
						if ( \PerfLocale\Admin\ResyncLinks::machine_fill_allowed() ) {
							echo esc_html__( '"Update translations" on the Translations page creates the missing translations of published content, as empty drafts or machine translated, and updates outdated translations, for the content types Content ReSync includes.', 'perflocale' );
						} else {
							echo esc_html__( '"Update translations" on the Translations page creates the missing translations of published content as empty drafts, and updates outdated translations, for the content types Content ReSync includes.', 'perflocale' );
						}
						echo ' ' . esc_html__( 'This button covers more: content that is published, scheduled, draft, pending review or private, of every translatable type, always as empty drafts.', 'perflocale' );
						?>
					</p>
				<?php endif; ?>
				<div style="display:flex;align-items:center;gap:8px;">
					<button type="button" class="button" id="perflocale-generate-translations">
						<?php echo esc_html__( 'Generate Missing Translations', 'perflocale' ); ?>
					</button>
					<?php
					if ( $can_open_dialog ) :
						$dialog_url = add_query_arg(
							[
								'page'              => 'perflocale-translations',
								'perflocale_update' => 'missing',
							],
							admin_url( 'admin.php' )
						) . '#perflocale-update-translations';
						?>
						<a class="button perflocale-generate-dialog-link" href="<?php echo esc_url( $dialog_url ); ?>"><?php echo esc_html__( 'Update translations', 'perflocale' ); ?></a>
					<?php endif; ?>
				</div>
				<div id="perflocale-gentr-progress" style="display:none;margin-top:10px;max-width:420px;">
					<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
						<span id="perflocale-gentr-status" style="font-size:13px;color:#50575e;"></span>
						<span id="perflocale-gentr-percent" style="font-size:12px;color:#50575e;font-weight:500;"></span>
					</div>
					<div style="width:100%;height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;">
						<div id="perflocale-gentr-bar" style="width:0;height:100%;background:#2271b1;border-radius:4px;transition:width 0.3s ease;"></div>
					</div>
				</div>
				<div id="perflocale-gentr-result" style="margin-top:8px;"></div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the Machine Translation tab fields.
	 *
	 * @return void
	 */
	private function render_machine_translation_tab(): void {
		$mt_enabled = $this->settings->mt_enabled();
		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Machine Translation', 'perflocale' ); ?></th>
			<td>
				<?php self::print_orig( 'mt_enabled', $mt_enabled ? '1' : '' ); ?>
				<label>
					<input type="checkbox" name="mt_enabled" value="1" <?php checked( $mt_enabled ); ?>>
					<?php echo esc_html__( 'Enable machine translation features', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Translate content using DeepL, Google Translate, Microsoft Translator, or LibreTranslate. Includes auto-translate on publish/create, bulk translation and monthly usage limits. Disabled by default to keep the plugin lightweight.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php

		if ( ! $mt_enabled ) {
			return;
		}

		$mt_provider  = $this->settings->get_mt_provider();
		$auto_publish = (bool) $this->settings->get( 'mt_auto_translate_on_publish' );
		$char_limit   = (int) $this->settings->get( 'mt_monthly_char_limit' );

		$deepl_key       = (string) $this->settings->get( 'mt_deepl_api_key' );
		$deepl_formality = (string) $this->settings->get( 'mt_deepl_formality' );
		$google_key      = (string) $this->settings->get( 'mt_google_api_key' );
		$ms_key          = (string) $this->settings->get( 'mt_microsoft_api_key' );
		$ms_region       = (string) $this->settings->get( 'mt_microsoft_region' );
		$ms_endpoint     = (string) $this->settings->get( 'mt_microsoft_endpoint' );
		$libre_url       = (string) $this->settings->get( 'mt_libre_url' );
		$libre_key       = (string) $this->settings->get( 'mt_libre_api_key' );
		$agency_url      = (string) $this->settings->get( 'mt_agency_url' );
		$agency_key      = (string) $this->settings->get( 'mt_agency_api_key' );
		$agency_batch    = (bool) $this->settings->get( 'mt_agency_batch', false );
		$agency_max      = ExternalAgencyProvider::max_chars_value( $this->settings->get( 'mt_agency_max_chars', 0 ) );
		?>
		<tr>
			<th scope="row">
				<label for="perflocale-mt-provider"><?php echo esc_html__( 'Provider', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php self::print_rendered( 'mt_fields' ); ?>
				<?php self::print_orig( 'mt_provider', $mt_provider ); ?>
				<select id="perflocale-mt-provider" name="mt_provider">
					<option value="" <?php selected( $mt_provider, '' ); ?>><?php echo esc_html__( '-- Select --', 'perflocale' ); ?></option>
					<option value="deepl" <?php selected( $mt_provider, 'deepl' ); ?>><?php echo esc_html__( 'DeepL', 'perflocale' ); ?></option>
					<option value="google" <?php selected( $mt_provider, 'google' ); ?>><?php echo esc_html__( 'Google Translate', 'perflocale' ); ?></option>
					<option value="microsoft" <?php selected( $mt_provider, 'microsoft' ); ?>><?php echo esc_html__( 'Microsoft Translator', 'perflocale' ); ?></option>
					<option value="libretranslate" <?php selected( $mt_provider, 'libretranslate' ); ?>><?php echo esc_html__( 'LibreTranslate', 'perflocale' ); ?></option>
					<option value="external_agency" <?php selected( $mt_provider, 'external_agency' ); ?>><?php echo esc_html__( 'External Agency', 'perflocale' ); ?></option>
					<?php
					// WP AI Client: selectable when the API is loaded or a resolver is plugged in, else listed
					// disabled. Detection mirrors WpAiClientProvider::resolve_client_callback().
					$supports_fn         = 'wp_supports_ai'; // Called by name: optional WP 7.0 fn, guarded.
					$ai_client_available = (
						function_exists( 'wp_ai_client_prompt' )
						&& ( ! function_exists( $supports_fn ) || $supports_fn() )
					) || is_callable( apply_filters( 'perflocale/mt/wp_ai_client_resolver', null ) );
					if ( $ai_client_available || $mt_provider === 'wp_ai_client' ) :
						?>
						<option value="wp_ai_client" <?php selected( $mt_provider, 'wp_ai_client' ); ?>><?php echo esc_html__( 'WordPress AI Client (WP 7.0+)', 'perflocale' ); ?></option>
					<?php else : ?>
						<option value="wp_ai_client" disabled><?php echo esc_html__( 'WordPress AI Client (requires WP 7.0+ with AI Client API)', 'perflocale' ); ?></option>
					<?php endif; ?>
				</select>
				<p class="description" style="margin-top:6px;">
					<a href="https://perflocale.com/docs/machine-translation/#providers" target="_blank" rel="noopener"><?php echo esc_html__( 'Compare providers', 'perflocale' ); ?></a>
					<span style="color:#c3c4c7;"> · </span>
					<a href="https://perflocale.com/docs/api-key-constants/" target="_blank" rel="noopener"><?php echo esc_html__( 'Keep API keys out of the database instead', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
				<?php
				// The WordPress AI Client takes its provider and key from core's
				// Connectors screen, which exists only on WordPress versions that
				// ship it.
				if ( 'wp_ai_client' === $mt_provider && file_exists( ABSPATH . 'wp-admin/options-connectors.php' ) ) :
					?>
					<p class="description">
						<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php echo esc_html__( 'Connect an AI provider under Settings → Connectors.', 'perflocale' ); ?></a>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Auto-Translate on Publish', 'perflocale' ); ?></th>
			<td>
				<?php self::print_orig( 'mt_auto_translate_on_publish', $auto_publish ? '1' : '' ); ?>
				<label>
					<input type="checkbox" name="mt_auto_translate_on_publish" value="1" <?php checked( $auto_publish ); ?>>
					<?php echo esc_html__( 'Automatically machine-translate content when it is published.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Auto-Translate on Create', 'perflocale' ); ?></th>
			<td>
				<?php $auto_create = (bool) $this->settings->get( 'mt_auto_translate_on_create' ); ?>
				<?php self::print_orig( 'mt_auto_translate_on_create', $auto_create ? '1' : '' ); ?>
				<label>
					<input type="checkbox" name="mt_auto_translate_on_create" value="1" <?php checked( $auto_create ); ?>>
					<?php echo esc_html__( 'Automatically translate title, content, and excerpt when creating a new translation.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Auto-Translate Target Languages', 'perflocale' ); ?></th>
			<td>
				<?php
				$auto_langs = (array) $this->settings->get( 'mt_auto_translate_languages', [] );
				$router     = \PerfLocale\Plugin::get_instance()->get( 'router' );
				/** @var object{slug: string}|null $default_l */
				$default_l  = $router->get_default_language();
				$boxes      = [];
				$ticked     = [];
				?>
				<fieldset>
					<?php foreach ( $router->get_active_languages() as $al ) : ?>
						<?php
						/** @var object{slug: string} $al */
						if ( $default_l && $al->slug === $default_l->slug ) {
							continue; // The default language is the MT source, never a target.
						}
						$checked = ( $auto_langs === [] || in_array( (string) $al->slug, $auto_langs, true ) );
						$boxes[] = (string) $al->slug;
						$ticked  = $checked ? [ ...$ticked, (string) $al->slug ] : $ticked;
						?>
						<label style="display:inline-block;margin:2px 14px 2px 0;">
							<input type="checkbox" name="mt_auto_translate_languages[]" value="<?php echo esc_attr( (string) $al->slug ); ?>" <?php checked( $checked ); ?>>
							<?php echo esc_html( \PerfLocale\Admin\LanguageLabel::get( $al ) ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<?php self::print_rendered( 'mt_auto_translate_languages', $boxes ); ?>
				<?php self::print_rendered( 'mt_auto_translate_languages_ticked', $ticked ); ?>
				<p class="description">
					<?php echo esc_html__( 'Both auto-translate flows only machine-translate into the checked languages; unchecked languages get clean, empty stubs for translators working from scratch. Checking every language keeps new languages included automatically; unchecking every language turns auto-translate off for all of them.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Bulk-Translate Strings', 'perflocale' ); ?></th>
			<td>
				<?php $bulk_strings_enabled = (bool) $this->settings->get( 'mt_bulk_strings_enabled', true ); ?>
				<label>
					<input type="checkbox" name="mt_bulk_strings_enabled" value="1" <?php checked( $bulk_strings_enabled ); ?>>
					<?php echo esc_html__( 'Show the bulk machine translation toolbar on the Strings admin page.', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Lets translators machine translate selected, filtered, or every string in a single dispatch (up to 5,000 strings per run). Disable to keep machine translation available for per-row edits only - useful when controlling provider costs.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'SEO Fields', 'perflocale' ); ?></th>
			<td>
				<?php $mt_meta_seo = (bool) $this->settings->get( 'mt_meta_seo', true ); ?>
				<label>
					<input type="checkbox" name="mt_meta_seo" value="1" <?php checked( $mt_meta_seo ); ?>>
					<?php echo esc_html__( 'Machine-translate SEO titles, descriptions and social texts from the SEO add-ons.', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'On by default. Applies when machine translation includes fields: Translate on create, the REST and Abilities translate calls, and bulk or WP-CLI runs with fields on. Auto-translate on publish leaves SEO fields out.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'SEO Focus Keywords', 'perflocale' ); ?></th>
			<td>
				<?php $mt_meta_seo_keywords = (bool) $this->settings->get( 'mt_meta_seo_keywords', false ); ?>
				<label>
					<input type="checkbox" name="mt_meta_seo_keywords" value="1" <?php checked( $mt_meta_seo_keywords ); ?>>
					<?php echo esc_html__( 'Translate SEO focus keywords', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Also machine-translates the Rank Math and Yoast SEO focus keywords when SEO Fields is on. This sends more text to your translation provider.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Custom Fields', 'perflocale' ); ?></th>
			<td>
				<?php $mt_meta_custom_fields = (bool) $this->settings->get( 'mt_meta_custom_fields', false ); ?>
				<label>
					<input type="checkbox" name="mt_meta_custom_fields" value="1" <?php checked( $mt_meta_custom_fields ); ?>>
					<?php echo esc_html__( 'Machine-translate custom field values from ACF, Meta Box and Pods.', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Off by default: field values are often names, SKUs, URLs or numbers that must not be translated. Turn it on only when your custom fields hold prose. Fields the addons exclude are still skipped.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-mt-char-limit"><?php echo esc_html__( 'Monthly Character Limit', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php if ( \PerfLocale\MachineTranslation\MtBudget::network_key( $this->settings, $mt_provider ) ) : ?>
					<?php $network_limit = \PerfLocale\MachineTranslation\MtBudget::network_limit(); ?>
					<?php // The network's key: one network cap; the site's own value stays stored, unused. ?>
					<?php if ( is_super_admin() ) : ?>
						<?php self::print_orig( 'mt_network_char_limit', null === $network_limit ? '' : (string) absint( $network_limit ) ); ?>
						<input type="number" id="perflocale-mt-char-limit" name="mt_network_char_limit" value="<?php echo null === $network_limit ? '' : absint( $network_limit ); ?>" class="regular-text" min="0" step="1000">
					<?php else : ?>
						<p><strong><?php echo esc_html( null === $network_limit ? __( 'The limit could not be read. Reload the page.', 'perflocale' ) : number_format_i18n( $network_limit ) ); ?></strong></p>
					<?php endif; ?>
					<?php if ( 'wp_ai_client' === $mt_provider ) : ?>
						<p class="description"><?php echo esc_html__( 'The WordPress AI Client translations of every site of the network count toward this limit, and only a super admin (or WP-CLI) can change it. 0 means unlimited.', 'perflocale' ); ?></p>
					<?php else : ?>
						<p class="description"><?php echo esc_html__( 'The network supplies this provider key, so this limit is shared by every site of the network and only a super admin (or WP-CLI) can change it. 0 means unlimited.', 'perflocale' ); ?></p>
					<?php endif; ?>
				<?php else : ?>
					<?php self::print_orig( 'mt_monthly_char_limit', (string) absint( $char_limit ) ); ?>
					<input type="number" id="perflocale-mt-char-limit" name="mt_monthly_char_limit" value="<?php echo absint( $char_limit ); ?>" class="regular-text" min="0" step="1000">
					<p class="description"><?php echo esc_html__( 'This limit counts the characters sent to your translation provider. 0 means unlimited. With the WordPress AI Client, the instructions sent with each text count too, and the provider also bills the answers, which this limit does not count.', 'perflocale' ); ?></p>
				<?php endif; ?>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'This is the only ceiling on what your translation provider can bill you in a month - 0 means unlimited, which with auto-translate on publish leaves the spend uncapped.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/machine-translation/#char-limit" target="_blank" rel="noopener"><?php echo esc_html__( 'What happens when the cap is reached', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>
		<?php
		$context_mode       = \PerfLocale\MachineTranslation\ContextSettings::mode( $this->settings );
		$context_neighbours = \PerfLocale\MachineTranslation\ContextSettings::neighbours( $this->settings );
		$context_previous   = \PerfLocale\MachineTranslation\ContextSettings::previous( $this->settings );
		$context_max_chars  = \PerfLocale\MachineTranslation\ContextSettings::max_chars( $this->settings );
		?>
		<tr>
			<th scope="row">
				<label for="perflocale-mt-context-mode"><?php echo esc_html__( 'Context sent with each piece', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-mt-context-mode" name="mt_context_mode" aria-describedby="perflocale-mt-context-mode-description">
					<option value="off" <?php selected( $context_mode, 'off' ); ?>><?php echo esc_html__( 'Off', 'perflocale' ); ?></option>
					<option value="neighbours" <?php selected( $context_mode, 'neighbours' ); ?>><?php echo esc_html__( 'Neighbouring parts', 'perflocale' ); ?></option>
					<option value="section" <?php selected( $context_mode, 'section' ); ?>><?php echo esc_html__( 'Whole section', 'perflocale' ); ?></option>
				</select>
				<p class="description" id="perflocale-mt-context-mode-description"><?php echo esc_html__( 'Used by Content ReSync when it machine translates new or changed parts of a translation ("Changed and new parts" under Settings, Translation, Content ReSync set to machine translate them), and by "Translate outdated and missing strings" for outdated strings (their current translation is sent with them). Text around each part (the parts before and after it, or the group, column or other container it sits in) is sent with it, so the provider can choose the right words. Sent only to providers that accept context: DeepL and the WordPress AI Client. The context is text of the same post; blocks marked not to translate are never part of it. When a post would need too many requests with context, less context or none is sent. DeepL does not bill context; with the WordPress AI Client it counts toward the Monthly Character Limit, up to the maximum context characters for each part sent. Off sends each part on its own.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-mt-context-neighbours"><?php echo esc_html__( 'Neighbouring parts', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="number" id="perflocale-mt-context-neighbours" name="mt_context_neighbours" value="<?php echo absint( $context_neighbours ); ?>" class="small-text" min="<?php echo absint( \PerfLocale\MachineTranslation\ContextSettings::NEIGHBOURS_MIN ); ?>" max="<?php echo absint( \PerfLocale\MachineTranslation\ContextSettings::NEIGHBOURS_MAX ); ?>" step="1" aria-describedby="perflocale-mt-context-neighbours-description">
				<p class="description" id="perflocale-mt-context-neighbours-description"><?php echo esc_html__( 'With Neighbouring parts: how many parts before and after each part are sent.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Previous translation', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="mt_context_previous" value="1" <?php checked( $context_previous ); ?>>
					<?php echo esc_html__( 'Include the previous translation of a changed part', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-mt-context-max-chars"><?php echo esc_html__( 'Maximum context characters per piece', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="number" id="perflocale-mt-context-max-chars" name="mt_context_max_chars" value="<?php echo absint( $context_max_chars ); ?>" class="small-text" min="<?php echo absint( \PerfLocale\MachineTranslation\ContextSettings::MAX_CHARS_MIN ); ?>" max="<?php echo absint( \PerfLocale\MachineTranslation\ContextSettings::MAX_CHARS_MAX ); ?>" step="1" aria-describedby="perflocale-mt-context-max-chars-description">
				<p class="description" id="perflocale-mt-context-max-chars-description"><?php echo esc_html__( 'Context longer than this is shortened: the previous translation is kept first, then the nearest parts, then the section.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<tr>
			<td colspan="2"><h3><?php echo esc_html__( 'DeepL Settings', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-deepl-key"><?php echo esc_html__( 'DeepL API Key', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_deepl_api_key', 'perflocale-deepl-key', $deepl_key ); ?>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-deepl-formality"><?php echo esc_html__( 'DeepL Formality', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-deepl-formality" name="mt_deepl_formality">
					<option value="default" <?php selected( $deepl_formality, 'default' ); ?>><?php echo esc_html__( 'Default', 'perflocale' ); ?></option>
					<option value="more" <?php selected( $deepl_formality, 'more' ); ?>><?php echo esc_html__( 'More formal', 'perflocale' ); ?></option>
					<option value="less" <?php selected( $deepl_formality, 'less' ); ?>><?php echo esc_html__( 'Less formal', 'perflocale' ); ?></option>
					<option value="prefer_more" <?php selected( $deepl_formality, 'prefer_more' ); ?>><?php echo esc_html__( 'Prefer more formal', 'perflocale' ); ?></option>
					<option value="prefer_less" <?php selected( $deepl_formality, 'prefer_less' ); ?>><?php echo esc_html__( 'Prefer less formal', 'perflocale' ); ?></option>
				</select>
			</td>
		</tr>
		<?php $this->render_pace_row( 'mt_deepl_chars_per_minute' ); ?>

		<tr>
			<td colspan="2"><h3><?php echo esc_html__( 'Google Translate Settings', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-google-key"><?php echo esc_html__( 'Google API Key', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_google_api_key', 'perflocale-google-key', $google_key ); ?>
			</td>
		</tr>
		<?php $this->render_pace_row( 'mt_google_chars_per_minute' ); ?>

		<tr>
			<td colspan="2"><h3><?php echo esc_html__( 'Microsoft Translator Settings', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-ms-key"><?php echo esc_html__( 'Microsoft API Key', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_microsoft_api_key', 'perflocale-ms-key', $ms_key ); ?>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-ms-region"><?php echo esc_html__( 'Microsoft Region', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="text" id="perflocale-ms-region" name="mt_microsoft_region" value="<?php echo esc_attr( $ms_region ); ?>" class="regular-text">
				<p class="description"><?php echo esc_html__( 'Azure region for the Translator resource (e.g., "global", "eastus").', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-ms-endpoint"><?php echo esc_html__( 'Microsoft Endpoint', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="hidden" name="mt_microsoft_region_orig" value="<?php echo esc_attr( $ms_region ); ?>">
				<?php $this->render_api_key_field( 'mt_microsoft_endpoint', 'perflocale-ms-endpoint', $ms_endpoint, 'url' ); ?>
				<?php $this->render_address_box( 'microsoft' ); ?>
				<p class="description"><?php echo esc_html__( 'Leave empty for the global endpoint. For an Azure AI Foundry or custom-domain Translator resource, enter its endpoint, e.g. https://<resource>.cognitiveservices.azure.com, and the key of that resource.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php $this->render_pace_row( 'mt_microsoft_chars_per_minute' ); ?>

		<tr>
			<td colspan="2"><h3><?php echo esc_html__( 'LibreTranslate Settings', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-libre-url"><?php echo esc_html__( 'LibreTranslate URL', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_libre_url', 'perflocale-libre-url', $libre_url, 'url' ); ?>
				<?php $this->render_address_box( 'libretranslate' ); ?>
				<p class="description">
					<?php
					printf(
						/* translators: %s: filter name */
						esc_html__( 'For a server on this machine (localhost) or on a private network, add its host to the %s filter.', 'perflocale' ),
						'<code>perflocale/mt/trusted_hosts</code>'
					);
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-libre-key"><?php echo esc_html__( 'LibreTranslate API Key', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_libre_api_key', 'perflocale-libre-key', $libre_key ); ?>
			</td>
		</tr>
		<?php $this->render_pace_row( 'mt_libre_chars_per_minute' ); ?>
		<tr>
			<td colspan="2"><h3><?php echo esc_html__( 'External Agency Settings', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-agency-url"><?php echo esc_html__( 'Agency Endpoint URL', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_agency_url', 'perflocale-agency-url', $agency_url, 'url' ); ?>
				<?php $this->render_address_box( 'external_agency' ); ?>
				<p class="description">
					<?php
					printf(
						/* translators: %s: filter name */
						esc_html__( 'HTTPS URL of the external translation agency endpoint. http:// only for a host added to the %s filter, such as a local or Docker endpoint.', 'perflocale' ),
						'<code>perflocale/mt/trusted_hosts</code>'
					);
					?>
				</p>
				<?php if ( '' !== $agency_url && ! OutboundUrl::is_https_or_trusted( $agency_url ) ) : ?>
					<div class="notice notice-warning inline"><p><?php echo esc_html__( 'This URL uses http://, so requests to the agency are not encrypted. Change it to an https:// address.', 'perflocale' ); ?></p></div>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-agency-key"><?php echo esc_html__( 'Agency API Key', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $this->render_api_key_field( 'mt_agency_api_key', 'perflocale-agency-key', $agency_key ); ?>
				<p class="description"><?php echo esc_html__( 'Optional. Sent as a Bearer token in the Authorization header.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Batch Requests', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="mt_agency_batch" value="1" <?php checked( $agency_batch ); ?>>
					<?php echo esc_html__( 'My endpoint accepts batches', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Sends several texts per request as {"texts": [...]} and expects {"translations": [...]}: one string per text, in the same order. Leave it off for an endpoint that takes one text per request.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-agency-max-chars"><?php echo esc_html__( 'Maximum characters per request', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php self::print_orig( 'mt_agency_max_chars', $agency_max > 0 ? (string) $agency_max : '' ); ?>
				<input type="number" id="perflocale-agency-max-chars" name="mt_agency_max_chars" value="<?php echo $agency_max > 0 ? absint( $agency_max ) : ''; ?>" class="perflocale-number perflocale-number--group" min="<?php echo absint( ExternalAgencyProvider::MAX_CHARS_MIN ); ?>" max="<?php echo absint( ExternalAgencyProvider::MAX_CHARS_MAX ); ?>" step="1">
				<p class="description">
					<?php
					printf(
						/* translators: 1: smallest value, 2: largest value */
						esc_html__( 'Optional, %1$s to %2$s. Long post content goes in parts of at most this many characters, and with batches on, one batch request holds at most this many. Empty: content goes whole in one text per request, and a batch holds up to 20,000 characters.', 'perflocale' ),
						esc_html( number_format_i18n( ExternalAgencyProvider::MAX_CHARS_MIN ) ),
						esc_html( number_format_i18n( ExternalAgencyProvider::MAX_CHARS_MAX ) )
					);
					?>
				</p>
			</td>
		</tr>
		<?php
		$this->render_pace_row( 'mt_agency_chars_per_minute' );
	}

	/**
	 * One provider's "Characters per minute" row (owner L-7868: a value per provider, 0 or empty is off).
	 *
	 * @param string $key Setting key, one of PACE_FIELDS.
	 * @return void
	 */
	private function render_pace_row( string $key ): void {
		require_once __DIR__ . '/../../MachineTranslation/ProviderPace.php';

		$value = \PerfLocale\MachineTranslation\ProviderPace::value( $this->settings->get( $key, 0 ) );
		$id    = 'perflocale-' . str_replace( '_', '-', $key );
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html__( 'Characters per minute', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php self::print_orig( $key, $value > 0 ? (string) $value : '' ); ?>
				<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo $value > 0 ? absint( $value ) : ''; ?>" class="perflocale-number perflocale-number--group" min="0" max="<?php echo absint( \PerfLocale\MachineTranslation\ProviderPace::MAX ); ?>" step="1000" aria-describedby="<?php echo esc_attr( $id ); ?>-description">
				<p class="description" id="<?php echo esc_attr( $id ); ?>-description"><?php echo esc_html__( 'Background jobs and WP-CLI wait between requests so no more than this many characters go to this provider per minute. Use it when your plan limits characters per minute or hour and runs stop with "rate limit". Empty or 0: no waiting.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the SEO tab fields.
	 *
	 * @return void
	 */
	private function render_seo_tab(): void {
		$hreflang_enabled   = $this->settings->hreflang_enabled();
		$hreflang_placement = (string) $this->settings->get( 'seo_hreflang_placement' );
		$x_default          = (bool) $this->settings->get( 'seo_x_default' );
		$include_fallbacks  = (bool) $this->settings->get( 'seo_hreflang_include_fallbacks' );
		$sitemap_enabled    = (bool) $this->settings->get( 'seo_sitemap_enabled' );
		$og_locale          = (bool) $this->settings->get( 'seo_og_locale' );
		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Hreflang Tags', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_hreflang_enabled" value="1" <?php checked( $hreflang_enabled ); ?>>
					<?php echo esc_html__( 'Output hreflang tags for multilingual pages.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-hreflang-placement"><?php echo esc_html__( 'Hreflang Placement', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-hreflang-placement" name="seo_hreflang_placement">
					<option value="head" <?php selected( $hreflang_placement, 'head' ); ?>><?php echo esc_html__( 'HTML Head', 'perflocale' ); ?></option>
					<option value="http_header" <?php selected( $hreflang_placement, 'http_header' ); ?>><?php echo esc_html__( 'HTTP Header', 'perflocale' ); ?></option>
					<option value="both" <?php selected( $hreflang_placement, 'both' ); ?>><?php echo esc_html__( 'Both', 'perflocale' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'x-default Tag', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_x_default" value="1" <?php checked( $x_default ); ?>>
					<?php echo esc_html__( 'Include an x-default hreflang tag pointing to the default language.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Include Fallback Languages', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_hreflang_include_fallbacks" value="1" <?php checked( $include_fallbacks ); ?>>
					<?php echo esc_html__( 'List every active language in hreflang - even ones where the post has no translation yet.', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Off (default): only languages that have a real translation are listed. Turn on if you show the original content when a translation is missing - search engines will then also see those URLs as available.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Multilingual Sitemap', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_sitemap_enabled" value="1" <?php checked( $sitemap_enabled ); ?>>
					<?php echo esc_html__( 'Add language links to sitemaps.', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'The sitemap lists the pages of every language. Where the sitemap supports it, each page also links to its translations that search engines may index. This applies to the WordPress sitemap and to the sitemap of a supported SEO plugin.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Page Language Tags', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_og_locale" value="1" <?php checked( $og_locale ); ?>>
					<?php echo esc_html__( 'Set the <html lang> attribute and add og:locale:alternate tags.', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'The lang attribute, and dir="rtl" for right-to-left languages, is set through your theme\'s language attributes, which almost every theme prints. The og:locale:alternate tags list the translated versions. They are added only when a supported SEO plugin is active, because that plugin usually prints the page\'s own og:locale.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<?php
		$schema_on           = (bool) $this->settings->get( 'seo_schema_enrichment_enabled' );
		$content_language_on = (bool) $this->settings->get( 'content_language_header', true );
		$fallback_nosnip_on  = (bool) $this->settings->get( 'fallback_nosnippet', true );
		$prerender_on        = (bool) $this->settings->get( 'prerender_on_hover', false );
		$vt_on               = (bool) $this->settings->get( 'view_transitions_enabled', false );
		?>

		<tr>
			<th scope="row"><?php echo esc_html__( 'Schema (JSON-LD) Enrichment', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="seo_schema_enrichment_enabled" value="1" <?php checked( $schema_on ); ?>>
					<?php echo esc_html__( 'Tell your SEO plugin which language the page is in and link translated versions together.', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Adds two small pieces of structured data to the SEO plugin you already use (Yoast, Rank Math, AIOSEO, SEOPress, Slim SEO, The SEO Framework): the current page\'s language, and pointers to its translations. Helps Google show the right language in search, and helps AI crawlers understand your site. Recommended.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/seo-schema/#what-gets-added" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'Schema enrichment docs', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row" colspan="2" style="padding-top:24px; border-top:1px solid #dcdcde;">
				<h3 style="margin:0 0 4px;"><?php echo esc_html__( 'Modern SEO & UX', 'perflocale' ); ?></h3>
				<p class="description" style="font-weight:normal;">
					<?php echo esc_html__( 'Optional extras for faster indexing and smoother switching. Safe to use alongside your existing SEO plugin.', 'perflocale' ); ?>
				</p>
			</th>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Content-Language Header', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="content_language_header" value="1" <?php checked( $content_language_on ); ?>>
					<?php echo esc_html__( 'Tell search engines the page\'s language in the HTTP response (on top of the usual <html lang> attribute).', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Adds a standard "Content-Language" header (e.g. de-DE) that names the language of the page. Harmless to leave on.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row"><?php echo esc_html__( 'Clean Snippets on Fallback Pages', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="fallback_nosnippet" value="1" <?php checked( $fallback_nosnip_on ); ?>>
					<?php echo esc_html__( 'When a translation is missing and the original is shown instead, hide that text from Google\'s search snippets.', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Only relevant if "Missing translation action" is set to "Show default language". Without this, the German /de/ page could show English text in the Google snippet - confusing for visitors. The page stays indexed; only the snippet is suppressed.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row"><?php echo esc_html__( 'Instant Language Switching', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="prerender_on_hover" value="1" <?php checked( $prerender_on ); ?>>
					<?php echo esc_html__( 'Pre-load the target translation while the user is hovering the language switcher (experimental).', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'The switch feels instant because the other language is already fetched. Works in Chrome, Edge, and other Chromium-based browsers; ignored safely elsewhere. Only kicks in on hover/focus, so it won\'t waste bandwidth for visitors who don\'t switch.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row"><?php echo esc_html__( 'Smooth Switch Animation', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="view_transitions_enabled" value="1" <?php checked( $vt_on ); ?>>
					<?php echo esc_html__( 'Crossfade between the old and new page when switching languages - no white flash (experimental).', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Works in Chrome 126+ and Safari 18.2+; other browsers just switch normally. If your theme already does its own page-transition animations (sliders, intro effects), test before turning this on - they can occasionally clash.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>

		<?php
	}

	/**
	 * A help mark that opens the part of the language switcher docs with the options of one way to place it.
	 *
	 * @param string $anchor Section of the docs page.
	 * @param string $method The way, as its card names it.
	 * @return void
	 */
	private static function switcher_docs_link( string $anchor, string $method ): void {
		?>
		<a href="<?php echo esc_url( 'https://perflocale.com/docs/language-switcher/#' . $anchor ); ?>" target="_blank" rel="noopener" class="perflocale-switcher-info__help" title="<?php echo esc_attr__( 'See all options in the documentation (opens in a new window)', 'perflocale' ); ?>">
			<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
			<span class="screen-reader-text">
				<?php
				/* translators: %s: Gutenberg Block, Customizer, Shortcode or PHP Template Tag. */
				echo esc_html( sprintf( __( '%s: see all options in the documentation (opens in a new window)', 'perflocale' ), $method ) );
				?>
			</span>
		</a>
		<?php
	}

	/**
	 * Render the Language Switcher tab fields.
	 *
	 * @return void
	 */
	private function render_language_switcher_tab(): void {
		$template          = (string) $this->settings->get( 'switcher_template' );
		$flag_style        = (string) $this->settings->get( 'switcher_flag_style' );
		$hide_current      = (bool) $this->settings->get( 'switcher_hide_current' );
		$untranslated_link = (string) $this->settings->get( 'switcher_untranslated_link' );
		$show_untranslated = (bool) $this->settings->get( 'switcher_show_untranslated' );
		$arrow_style       = (string) $this->settings->get( 'switcher_arrow_style' );
		$trigger_format    = (string) $this->settings->get( 'switcher_trigger_format' );
		$auto_insert       = (bool) $this->settings->get( 'switcher_auto_insert', false );
		// Stored verbatim (case-sensitive) - nav-menu location slugs can be
		// mixed-case; lowercasing here would break the checked() match.
		$menu_locations    = array_map( 'strval', (array) $this->settings->get( 'switcher_menu_locations', [] ) );
		?>
		<tr>
			<td colspan="2" style="padding: 0;">
				<div class="perflocale-switcher-info">
					<div class="perflocale-switcher-info__header">
						<span class="dashicons dashicons-info-outline"></span>
						<strong><?php echo esc_html__( 'These are global defaults', 'perflocale' ); ?></strong>
					</div>
					<p><?php echo esc_html__( 'The settings below define the default appearance when no per-instance options are set. You can place the language switcher using any of these methods:', 'perflocale' ); ?></p>
					<div class="perflocale-switcher-info__methods">
						<div class="perflocale-switcher-info__method">
							<span class="dashicons dashicons-block-default"></span>
							<div>
								<strong><?php echo esc_html__( 'Gutenberg Block', 'perflocale' ); ?><?php self::switcher_docs_link( 'gutenberg-block', __( 'Gutenberg Block', 'perflocale' ) ); ?></strong>
								<span><?php echo esc_html__( 'Search "Language Switcher" in the block inserter. Full settings in the sidebar.', 'perflocale' ); ?></span>
							</div>
						</div>
						<div class="perflocale-switcher-info__method">
							<span class="dashicons dashicons-admin-customizer"></span>
							<div>
								<strong><?php echo esc_html__( 'Customizer', 'perflocale' ); ?><?php self::switcher_docs_link( 'widget', __( 'Customizer', 'perflocale' ) ); ?></strong>
								<span><?php echo esc_html__( 'Add the Language Switcher widget to any sidebar, header, or footer area.', 'perflocale' ); ?></span>
							</div>
						</div>
						<div class="perflocale-switcher-info__method">
							<span class="dashicons dashicons-shortcode"></span>
							<div>
								<strong><?php echo esc_html__( 'Shortcode', 'perflocale' ); ?><?php self::switcher_docs_link( 'shortcode-perflocale-switcher', __( 'Shortcode', 'perflocale' ) ); ?></strong>
								<span><?php echo esc_html__( 'Paste this shortcode into any post, page, or widget:', 'perflocale' ); ?></span>
								<code class="perflocale-switcher-info__code" role="button" tabindex="0" data-perflocale-copy="[perflocale_switcher]" aria-label="<?php echo esc_attr__( 'Copy shortcode to clipboard', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Click to copy', 'perflocale' ); ?>">[perflocale_switcher]</code>
							</div>
						</div>
						<div class="perflocale-switcher-info__method">
							<span class="dashicons dashicons-editor-code"></span>
							<div>
								<strong><?php echo esc_html__( 'PHP Template Tag', 'perflocale' ); ?><?php self::switcher_docs_link( 'php-template-tag', __( 'PHP Template Tag', 'perflocale' ) ); ?></strong>
								<span><?php echo esc_html__( 'Use in your theme templates:', 'perflocale' ); ?></span>
								<code class="perflocale-switcher-info__code" role="button" tabindex="0" data-perflocale-copy="&lt;?php perflocale_language_switcher(); ?&gt;" aria-label="<?php echo esc_attr__( 'Copy PHP template tag to clipboard', 'perflocale' ); ?>" title="<?php echo esc_attr__( 'Click to copy', 'perflocale' ); ?>">&lt;?php perflocale_language_switcher(); ?&gt;</code>
							</div>
						</div>
					</div>
				</div>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-switcher-template"><?php echo esc_html__( 'Switcher Style', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-switcher-template" name="switcher_template">
					<option value="flags_names" <?php selected( $template, 'flags_names' ); ?>><?php echo esc_html__( 'Flags + Names', 'perflocale' ); ?></option>
					<option value="flags_only" <?php selected( $template, 'flags_only' ); ?>><?php echo esc_html__( 'Flags Only', 'perflocale' ); ?></option>
					<option value="names_only" <?php selected( $template, 'names_only' ); ?>><?php echo esc_html__( 'Names Only', 'perflocale' ); ?></option>
				</select>
				<p class="description"><?php echo esc_html__( 'What to show for each language in the switcher.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-switcher-display"><?php echo esc_html__( 'Display Mode', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $switcher_display = (string) $this->settings->get( 'switcher_display', 'inline' ); ?>
				<select id="perflocale-switcher-display" name="switcher_display">
					<option value="inline" <?php selected( $switcher_display, 'inline' ); ?>><?php echo esc_html__( 'Inline', 'perflocale' ); ?></option>
					<option value="simple" <?php selected( $switcher_display, 'simple' ); ?>><?php echo esc_html__( 'Simple', 'perflocale' ); ?></option>
					<option value="dropdown" <?php selected( $switcher_display, 'dropdown' ); ?>><?php echo esc_html__( 'Dropdown', 'perflocale' ); ?></option>
				</select>
				<p class="description">
					<?php echo esc_html__( 'Inline shows all languages with hover effects. Simple shows plain text without backgrounds. Dropdown shows a click-to-expand menu.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/language-switcher/#attributes" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'Shortcode attributes reference', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>
		<tr class="perflocale-row-dropdown-only" data-perflocale-show-when-display="dropdown"<?php echo 'dropdown' !== $switcher_display ? ' hidden' : ''; ?>>
			<th scope="row">
				<label for="perflocale-arrow-style"><?php echo esc_html__( 'Dropdown Arrow', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-arrow-style" name="switcher_arrow_style">
					<option value="single" <?php selected( $arrow_style, 'single' ); ?>><?php echo esc_html__( 'Single arrow (down chevron)', 'perflocale' ); ?></option>
					<option value="double" <?php selected( $arrow_style, 'double' ); ?>><?php echo esc_html__( 'Double arrow (up + down chevrons)', 'perflocale' ); ?></option>
					<option value="none" <?php selected( $arrow_style, 'none' ); ?>><?php echo esc_html__( 'No arrow', 'perflocale' ); ?></option>
				</select>
				<p class="description"><?php echo wp_kses( __( 'Icon shown next to the language label on the dropdown trigger. Themes can override the markup entirely via the <code>perflocale/switcher/arrow_html</code> filter.', 'perflocale' ), [ 'code' => [] ] ); ?></p>
			</td>
		</tr>
		<tr class="perflocale-row-dropdown-only" data-perflocale-show-when-display="dropdown"<?php echo 'dropdown' !== $switcher_display ? ' hidden' : ''; ?>>
			<th scope="row">
				<label for="perflocale-trigger-format"><?php echo esc_html__( 'Trigger Label Format', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-trigger-format" name="switcher_trigger_format">
					<option value="inherit" <?php selected( $trigger_format, 'inherit' ); ?>><?php echo esc_html__( 'Match Name Format (default)', 'perflocale' ); ?></option>
					<option value="native"  <?php selected( $trigger_format, 'native' ); ?>><?php echo esc_html__( 'Native (e.g. Deutsch)', 'perflocale' ); ?></option>
					<option value="english" <?php selected( $trigger_format, 'english' ); ?>><?php echo esc_html__( 'English (e.g. German)', 'perflocale' ); ?></option>
					<option value="both"    <?php selected( $trigger_format, 'both' ); ?>><?php echo esc_html__( 'Both (Deutsch / German)', 'perflocale' ); ?></option>
					<option value="slug"    <?php selected( $trigger_format, 'slug' ); ?>><?php echo esc_html__( 'Code only (DE)', 'perflocale' ); ?></option>
				</select>
				<p class="description"><?php echo esc_html__( 'Label shown on the dropdown trigger button, independent of the options format. "Match Name Format" keeps trigger and options in sync; pick a different format for compact headers (e.g. "EN" on the button, "English" inside the dropdown).', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-switcher-layout"><?php echo esc_html__( 'Layout', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $switcher_layout = (string) $this->settings->get( 'switcher_layout', 'horizontal' ); ?>
				<select id="perflocale-switcher-layout" name="switcher_layout">
					<option value="horizontal" <?php selected( $switcher_layout, 'horizontal' ); ?>><?php echo esc_html__( 'Horizontal', 'perflocale' ); ?></option>
					<option value="vertical" <?php selected( $switcher_layout, 'vertical' ); ?>><?php echo esc_html__( 'Vertical', 'perflocale' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-switcher-name-format"><?php echo esc_html__( 'Name Format', 'perflocale' ); ?></label>
			</th>
			<td>
				<?php $name_format = (string) $this->settings->get( 'switcher_name_format', 'native' ); ?>
				<select id="perflocale-switcher-name-format" name="switcher_name_format">
					<option value="native" <?php selected( $name_format, 'native' ); ?>><?php echo esc_html__( 'Native (e.g. Deutsch)', 'perflocale' ); ?></option>
					<option value="english" <?php selected( $name_format, 'english' ); ?>><?php echo esc_html__( 'English (e.g. German)', 'perflocale' ); ?></option>
					<option value="both" <?php selected( $name_format, 'both' ); ?>><?php echo esc_html__( 'Both (Deutsch / German)', 'perflocale' ); ?></option>
					<option value="slug" <?php selected( $name_format, 'slug' ); ?>><?php echo esc_html__( 'Code (e.g. DE)', 'perflocale' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Auto-insert in FSE headers', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="switcher_auto_insert" value="1" <?php checked( $auto_insert ); ?>>
					<?php echo esc_html__( 'Automatically place the language switcher block after the Site Title in block themes.', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo wp_kses( __( 'Uses the WordPress Block Hooks API (FSE / block themes only). Themes can redirect the insertion point via the <code>perflocale/switcher/auto_insert_anchor</code> filter.', 'perflocale' ), [ 'code' => [] ] ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Append to classic menus', 'perflocale' ); ?></th>
			<td>
				<?php $registered_locations = get_registered_nav_menus(); ?>
				<?php if ( $registered_locations === [] ) : ?>
					<?php self::print_rendered( 'switcher_menu_locations' ); ?>
					<p class="description"><?php echo esc_html__( 'Your active theme registers no classic menu locations. Block themes use the Language Switcher block instead.', 'perflocale' ); ?></p>
				<?php else : ?>
					<fieldset>
						<legend class="screen-reader-text"><?php echo esc_html__( 'Menu locations the switcher is appended to', 'perflocale' ); ?></legend>
						<?php foreach ( $registered_locations as $location_slug => $location_label ) : ?>
							<label style="display:block;margin-bottom:4px;">
								<input type="checkbox" name="switcher_menu_locations[]" value="<?php echo esc_attr( (string) $location_slug ); ?>" <?php checked( in_array( (string) $location_slug, $menu_locations, true ) ); ?>>
								<?php echo esc_html( $location_label ); ?> <code><?php echo esc_html( $location_slug ); ?></code>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php self::print_rendered( 'switcher_menu_locations', array_values( array_intersect( array_map( 'strval', array_keys( $registered_locations ) ), $menu_locations ) ) ); ?>
					<p class="description"><?php echo esc_html__( 'Appends the language switcher to the end of the selected classic menu locations (block themes: use the Language Switcher block).', 'perflocale' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Untranslated Languages', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="switcher_show_untranslated" value="1" <?php checked( $show_untranslated ); ?>>
					<?php echo esc_html__( 'Show languages even when a translation is not available.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Hide Current Language', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="switcher_hide_current" value="1" <?php checked( $hide_current ); ?>>
					<?php echo esc_html__( 'Hide the currently active language from the switcher.', 'perflocale' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-untranslated-link"><?php echo esc_html__( 'Untranslated Link Target', 'perflocale' ); ?></label>
			</th>
			<td>
				<select id="perflocale-untranslated-link" name="switcher_untranslated_link">
					<option value="homepage" <?php selected( $untranslated_link, 'homepage' ); ?>><?php echo esc_html__( 'Language Homepage', 'perflocale' ); ?></option>
					<option value="no_link" <?php selected( $untranslated_link, 'no_link' ); ?>><?php echo esc_html__( 'Show Without Link', 'perflocale' ); ?></option>
					<?php if ( 'hide' === $untranslated_link ) : // Not offered for a new choice; shown when stored so a save keeps it. ?>
						<option value="hide" selected="selected"><?php echo esc_html__( 'Hide the language', 'perflocale' ); ?></option>
					<?php endif; ?>
				</select>
				<p class="description"><?php echo esc_html__( 'Where to link when a translation does not exist for a given language.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="perflocale-switcher-class"><?php echo esc_html__( 'Custom CSS Class', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="text" id="perflocale-switcher-class" name="switcher_class" value="<?php echo esc_attr( (string) $this->settings->get( 'switcher_class' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'e.g. my-switcher custom-class', 'perflocale' ); ?>">
				<p class="description"><?php echo esc_html__( 'Add custom CSS classes to the language switcher. Separate multiple classes with spaces.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the Performance tab: page speed settings, then background jobs.
	 *
	 * @return void
	 */
	private function render_performance_tab(): void {
		$str_mode = (string) $this->settings->get( 'string_translation_mode' );
		?>
		<h2><?php echo esc_html__( 'Page speed', 'perflocale' ); ?></h2>
		<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php echo esc_html__( 'String Translation Mode', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="string_translation_mode" value="files" <?php checked( $str_mode, 'files' ); ?>>
						<?php echo esc_html__( 'Translation Files (Recommended)', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 12px 24px;">
						<?php echo esc_html__( 'Generates .l10n.php files for each domain and locale. Fastest performance - translations are served natively by WordPress with zero filter overhead.', 'perflocale' ); ?>
					</p>
					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="string_translation_mode" value="database" <?php checked( $str_mode, 'database' ); ?>>
						<?php echo esc_html__( 'Database (Lazy Load)', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 0 24px;">
						<?php echo esc_html__( 'Loads translations from the database on demand via gettext filter. No file generation needed - useful for development or read-only file systems.', 'perflocale' ); ?>
					</p>
					<p class="description" style="margin-top:6px;">
						<?php echo esc_html__( 'Keep Files unless your filesystem is read-only or the translations directory is not writable - that is the only reason to choose Database.', 'perflocale' ); ?>
						<a href="https://perflocale.com/docs/production-tuning/#string-mode" target="_blank" rel="noopener"><?php echo esc_html__( 'Which storage mode to use', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
					</p>
				</fieldset>
			</td>
		</tr>
		<?php if ( $str_mode === 'files' ) : ?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Translation Files', 'perflocale' ); ?></th>
			<td>
				<?php
				$dir        = ( new \PerfLocale\Strings\TranslationFileGenerator( \PerfLocale\Plugin::get_instance()->get( 'cache' ) ) )->get_translations_dir();
				$file_count = is_dir( $dir ) ? count( glob( $dir . '/*.l10n.php' ) ?: [] ) : 0;
				$regen_url  = ConfirmPage::url( 'regenerate' );
				?>
				<p class="description" style="margin-bottom: 8px;">
					<?php
					printf(
						/* translators: %1$d: file count, %2$s: directory path */
						esc_html__( '%1$d translation file(s) in %2$s', 'perflocale' ),
						absint( $file_count ),
						'<code>' . esc_html( str_replace( ABSPATH, '', $dir ) ) . '</code>'
					);
					?>
				</p>
				<a href="<?php echo esc_url( $regen_url ); ?>" class="button perflocale-btn-icon perflocale-btn-icon--md">
					<span class="dashicons dashicons-update"></span>
					<?php echo esc_html__( 'Regenerate Translation Files', 'perflocale' ); ?>
				</a>
			</td>
		</tr>
		<?php endif; ?>
		</table>

		<h2><?php echo esc_html__( 'Background jobs', 'perflocale' ); ?></h2>
		<table class="form-table" role="presentation">
			<?php $this->render_background_processing_rows(); ?>
		</table>
		<?php
	}

	/**
	 * Render the Background-processing rows on the Performance tab.
	 *
	 * Its four fields are read back by extract_tab_values() under the `performance` tab.
	 *
	 * @return void
	 */
	private function render_background_processing_rows(): void {
		$mode           = (string) $this->settings->get( 'background_processing', 'auto' );
		$engine         = (string) $this->settings->get( 'background_engine', 'auto' );
		$as_available   = \PerfLocale\Background\JobRunnerFactory::action_scheduler_available();
		$current_engine = \PerfLocale\Background\JobRunnerFactory::pick()->get_engine_name();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Background Processing', 'perflocale' ); ?></th>
			<td>
				<fieldset>
					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="background_processing" value="auto" <?php checked( $mode, 'auto' ); ?>>
						<?php esc_html_e( 'Auto (recommended)', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 10px 24px;">
						<?php esc_html_e( 'Run large operations (imports, migrations, bulk translation) in the background. Small ones still run inline so you see the result immediately.', 'perflocale' ); ?>
					</p>

					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="background_processing" value="always" <?php checked( $mode, 'always' ); ?>>
						<?php esc_html_e( 'Always', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 10px 24px;">
						<?php esc_html_e( 'Always run heavy operations in the background. Best on large sites or shared hosting with strict PHP timeouts.', 'perflocale' ); ?>
					</p>

					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="background_processing" value="never" <?php checked( $mode, 'never' ); ?>>
						<?php esc_html_e( 'Never', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 0 24px;">
						<?php esc_html_e( 'Always run inline. Not recommended on large sites - long operations can time out.', 'perflocale' ); ?>
					</p>
				</fieldset>
				<p class="description" style="margin-top: 10px;">
					<?php
					printf(
						/* translators: 1: URL of the background jobs admin page, 2: URL of the background-jobs documentation page. */
						wp_kses_post( __( 'Background jobs appear under <a href="%1$s">PerfLocale → Jobs</a> while they run. <a href="%2$s" target="_blank" rel="noopener">Learn more →</a>', 'perflocale' ) ),
						esc_url( admin_url( 'admin.php?page=perflocale-jobs' ) ),
						esc_url( 'https://perflocale.com/docs/background-jobs/#settings' )
					);
					?>
				</p>
			</td>
		</tr>

		<?php if ( $as_available ) : ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Background Engine', 'perflocale' ); ?></th>
			<td>
				<?php self::print_orig( 'background_engine', $engine ); ?>
				<fieldset>
					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="background_engine" value="auto" <?php checked( $engine, 'auto' ); ?>>
						<?php esc_html_e( 'Auto - use Action Scheduler', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 10px 24px;">
						<?php
						printf(
							/* translators: %s is a code element with the current engine name. */
							esc_html__( 'Action Scheduler is loaded on this site. Currently in use: %s.', 'perflocale' ),
							'<code>' . esc_html( $current_engine ) . '</code>'
						);
						?>
					</p>

					<label style="display:block; margin-bottom:6px;">
						<input type="radio" name="background_engine" value="force_wp_cron" <?php checked( $engine, 'force_wp_cron' ); ?>>
						<?php esc_html_e( 'Force WP-Cron', 'perflocale' ); ?>
					</label>
					<p class="description" style="margin: 0 0 0 24px;">
						<?php esc_html_e( 'Skip Action Scheduler and use WordPress’s built-in cron instead. Escape hatch for sites where Action Scheduler is misbehaving.', 'perflocale' ); ?>
					</p>
				</fieldset>
			</td>
		</tr>
		<?php endif; ?>

		<tr>
			<th scope="row"><?php esc_html_e( 'Pause queue', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="background_paused" value="1" <?php checked( (bool) $this->settings->get( 'background_paused', false ) ); ?>>
					<?php esc_html_e( 'Pause all background workers', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php esc_html_e( 'New dispatches are accepted but workers immediately re-queue them every 5 minutes instead of running. Use this as an emergency brake when something is mis-dispatching; uncheck to resume.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>

		<?php
		// Per-job threshold overrides. Defaults come from each job's
		// get_default_threshold(); leaving a row blank means "use default".
		$thresholds = (array) $this->settings->get( 'background_thresholds', [] );
		$factories  = [
			'data_import'              => static fn() => new \PerfLocale\Background\Jobs\DataImportJob(),
			'data_export'              => static fn() => new \PerfLocale\Background\Jobs\DataExportJob(),
			'wpml_migration'           => static fn() => new \PerfLocale\Background\Jobs\WpmlMigrationJob(),
			'polylang_migration'       => static fn() => new \PerfLocale\Background\Jobs\PolylangMigrationJob(),
			'translatepress_migration' => static fn() => new \PerfLocale\Background\Jobs\TranslatePressMigrationJob(),
			'string_scan'              => static fn() => new \PerfLocale\Background\Jobs\StringScanJob(),
			'bulk_translate'           => static fn() => new \PerfLocale\Background\Jobs\BulkTranslateJob(),
			'bulk_string_translate'    => static fn() => new \PerfLocale\Background\Jobs\BulkStringTranslateJob(),
			'site_translate'           => static fn() => new \PerfLocale\Background\Jobs\SiteTranslateJob(),
			'wc_stock_check'           => static fn() => new \PerfLocale\WooCommerce\StockCheckJob(),
			'wc_stock_align'           => static fn() => new \PerfLocale\WooCommerce\StockAlignJob(),
			'content_resync'           => static fn() => new \PerfLocale\Background\Jobs\ContentResyncJob(),
		];
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Background Thresholds', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin: 0 0 10px;">
					<?php esc_html_e( 'In Auto mode, operations below their threshold run inline; above, they queue. Leave a row blank to use the default. Filter perflocale/jobs/threshold/<type> is the programmatic equivalent.', 'perflocale' ); ?>
				</p>
				<?php
				// The data-label attributes make the phone layout: below 782px core's `.form-table td` rule
				// stacks these cells too, and a CSS `content:` string cannot be translated.
				$bg_label_default  = __( 'Default', 'perflocale' );
				$bg_label_override = __( 'Override', 'perflocale' );
				?>
				<table class="widefat striped perflocale-bgthresh" style="max-width:560px;">
					<caption class="screen-reader-text"><?php esc_html_e( 'Background job thresholds, with each job\'s default and the operator\'s override.', 'perflocale' ); ?></caption>
					<thead>
						<tr>
							<th scope="col" style="padding-left:14px;"><?php esc_html_e( 'Operation', 'perflocale' ); ?></th>
							<th scope="col" style="width:120px;"><?php echo esc_html( $bg_label_default ); ?></th>
							<th scope="col" style="width:160px;"><?php echo esc_html( $bg_label_override ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( self::shown_background_job_types() as $type => $label ) :
							$default  = (int) $factories[ $type ]()->get_default_threshold();
							$override = isset( $thresholds[ $type ] ) ? (int) $thresholds[ $type ] : 0;
							$field_id = 'perflocale-bgthresh-' . $type;
							?>
							<tr>
								<td class="perflocale-bgthresh__op" style="padding-left:14px;">
									<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label>
								</td>
								<td class="perflocale-bgthresh__default" data-label="<?php echo esc_attr( $bg_label_default ); ?>"><code><?php echo esc_html( (string) $default ); ?></code></td>
								<td class="perflocale-bgthresh__override" data-label="<?php echo esc_attr( $bg_label_override ); ?>">
									<input
										type="number"
										min="1"
										step="1"
										id="<?php echo esc_attr( $field_id ); ?>"
										name="background_thresholds[<?php echo esc_attr( $type ); ?>]"
										value="<?php echo $override > 0 ? esc_attr( (string) $override ) : ''; ?>"
										placeholder="<?php echo esc_attr( (string) $default ); ?>"
										style="width:100%;"
									>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the "Integrations" tab - CDN / edge worker / SEO schema toggles.
	 *
	 * Opt-in except schema; an off feature registers no hooks and no REST routes.
	 *
	 * @return void
	 */
	private function render_advanced_tab(): void {
		$edge_enabled  = (bool) $this->settings->get( 'edge_integration_enabled' );
		$cache_tags_on = (bool) $this->settings->get( 'cdn_cache_tags_enabled' );
		$config_url    = rest_url( 'perflocale/v1/config' );
		$abilities_on  = (bool) $this->settings->get( 'abilities_enabled', true );
		$ability_write = (bool) $this->settings->get( 'abilities_write_enabled', false );
		$abilities_api = function_exists( 'wp_register_ability' );
		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Admin Toolbar', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="admin_bar_switcher" value="1" <?php checked( (bool) $this->settings->get( 'admin_bar_switcher' ) ); ?>>
					<?php self::print_rendered( 'admin_bar_switcher' ); ?>
					<?php echo esc_html__( 'Show language switcher in the WordPress admin toolbar', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Displays the current language with a dropdown to switch languages. On the frontend it links to the translated page; in the admin it filters content by language.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Dashboard Widget', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="dashboard_widget_enabled" value="1" <?php checked( (bool) $this->settings->get( 'dashboard_widget_enabled' ) ); ?>>
					<?php echo esc_html__( 'Show a translation-overview widget on the WordPress Dashboard', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Displays active languages and content-translation coverage at a glance. Only shown to users who can manage languages, loads only on the Dashboard screen, and reads cached counts (no extra queries on dashboard load).', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'AI Agent Abilities', 'perflocale' ); ?></th>
			<td>
				<?php if ( ! $abilities_api ) : ?>
					<p class="description">
						<?php echo esc_html__( 'Requires WordPress 6.9 or newer. This site is running an older version, so nothing is registered either way.', 'perflocale' ); ?>
					</p>
				<?php endif; ?>
				<label>
					<input type="checkbox" name="abilities_enabled" value="1" <?php checked( $abilities_on ); ?>>
					<?php echo esc_html__( 'Let AI tools and agents look up translation information', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Registers four read-only abilities through WordPress\'s Abilities API: list languages, get a post\'s translations, detect a post\'s language, and convert a URL to another language. They respect the calling user\'s permissions and cost nothing when no agent is installed.', 'perflocale' ); ?>
				</p>
				<label style="display:block;margin-top:10px;">
					<input type="checkbox" name="abilities_write_enabled" value="1" <?php checked( $ability_write ); ?>>
					<?php echo esc_html__( 'Also let them create and machine-translate content', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Adds two abilities that WRITE: create a translation, and machine-translate a post, which can replace the text of an existing translation. Machine translation spends your provider quota, so an agent could use it without you seeing the request. Off by default for that reason - turn it on if you are deliberately automating translation through an agent.', 'perflocale' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Edge Worker Integration', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="edge_integration_enabled" value="1" <?php checked( $edge_enabled ); ?>>
					<?php echo esc_html__( 'Publish /perflocale/v1/config endpoint and honour X-PerfLocale-Lang hints', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Exposes a cache-friendly public REST endpoint that a Cloudflare Worker, Vercel Edge function, or Netlify Edge function can read to pre-route visitors to the correct language before the request reaches PHP. Also adds an Edge Hint Redirect method, which you switch on under URL &amp; Routing > Visitor Redirects; with two or more redirect methods enabled you can set the order they run in.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/edge-integration/#restricting-access" target="_blank" rel="noopener"><?php echo esc_html__( 'Restricting access to the endpoint', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
				<?php if ( $edge_enabled ) : ?>
					<p class="description" style="margin-top:6px;">
						<strong><?php echo esc_html__( 'Endpoint:', 'perflocale' ); ?></strong>
						<code><?php echo esc_html( $config_url ); ?></code>
					</p>
					<p class="description">
						<?php echo esc_html__( 'A reference Worker implementation is included at:', 'perflocale' ); ?>
						<code>assets/js/edge-helper.js</code>
					</p>
					<p class="description" style="margin-top:6px; color:#a65f05;">
						<?php echo esc_html__( 'Note: the endpoint is public (required so edge workers can read it without credentials). Any paths you add to "Excluded paths" in URL & Routing will be visible in the JSON payload. If a path is sensitive, route around it instead of relying on it being hidden.', 'perflocale' ); ?>
					</p>
				<?php else : ?>
					<p class="description" style="margin-top:6px; color:#646970;">
						<em><?php echo esc_html__( 'Leave disabled if you are not running a Cloudflare Worker / Vercel Edge / Netlify Edge function. When off, no REST route is registered and no hint headers are consumed.', 'perflocale' ); ?></em>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'CDN Cache-Tag Headers', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="cdn_cache_tags_enabled" value="1" <?php checked( $cache_tags_on ); ?>>
					<?php echo esc_html__( 'Emit Cache-Tag response headers so CDNs can purge by language or by specific content', 'perflocale' ); ?>
				</label>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'Adds a Cache-Tag header to every frontend page with tags like lang:bg_BG, post:123, home. Compatible with Cloudflare (Cache-Tag), Bunny (Cache-Tag), and Fastly (rename to Surrogate-Key via filter). Enables surgical purges instead of flushing the entire edge cache on every save.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/cache-tags/#cdn-support" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'CDN setup examples', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
				<?php if ( ! $cache_tags_on ) : ?>
					<p class="description" style="margin-top:6px; color:#646970;">
						<em><?php echo esc_html__( 'Leave disabled if your hosting does not sit behind a CDN that reads these tags. When off, no send_headers hook is registered.', 'perflocale' ); ?></em>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Uninstall', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( (bool) $this->settings->get( 'delete_data_on_uninstall' ) ); ?>>
					<?php echo esc_html__( 'Delete all plugin data when uninstalling', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo wp_kses( __( 'When enabled, deleting the plugin removes all PerfLocale data from this site: languages, translation links, string translations, settings and every PerfLocale database table, including the versions of post text that Content ReSync stores (source versions, updates waiting for review, and the text an applied update replaced, kept for Undo). Translated posts and pages stay as ordinary content. When disabled, all of it stays in the database for a reinstall, and by default Editors and Administrators keep their PerfLocale capabilities. Either way, the Translator role, PerfLocale\'s scheduled tasks, and import and export files that still wait in the uploads folder are removed. Turn this on before you delete the plugin from <em>Plugins → Installed Plugins</em>.', 'perflocale' ), [ 'em' => [] ] ); ?> <?php echo esc_html__( 'On an object cache that cannot clear groups, PerfLocale\'s cached copies expire on their own within a day, or within the GeoIP cache time you set.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php
	}


	/**
	 * Extract and sanitize per-job background-threshold overrides from POST.
	 *
	 * Keys are whitelisted against background_job_types(); empty, zero or negative inputs are
	 * dropped so the job's default applies. A row the form did not print keeps its stored override.
	 *
	 * @return array<string, int>|\Closure(): array<string, int> Empty when no row was posted.
	 */
	private function extract_background_thresholds(): array|\Closure {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by AdminController.
		if ( empty( $_POST['background_thresholds'] ) || ! is_array( $_POST['background_thresholds'] ) ) {
			return [];
		}

		$posted = [];

		// Every printed row posts its input, empty or not: the posted keys are the printed rows.
		foreach ( self::background_job_types() as $type => $_label ) {
			if ( isset( $_POST['background_thresholds'][ $type ] ) ) {
				$posted[ $type ] = (int) trim( sanitize_text_field( wp_unslash( (string) $_POST['background_thresholds'][ $type ] ) ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return self::at_write( $posted, $this->thresholds_to_store( ... ) );
	}

	/**
	 * The threshold overrides to store: the posted ones, and the stored ones of rows the form did not print.
	 *
	 * @param array<string, int> $posted Posted value per printed job type (0: none).
	 * @return array<string, int>
	 */
	private function thresholds_to_store( array $posted ): array {
		$out  = [];
		$kept = (array) $this->settings->get( 'background_thresholds', [] );

		foreach ( array_keys( self::background_job_types() ) as $type ) {
			// The WooCommerce stock and ReSync rows print only while those are on.
			$n = $posted[ $type ] ?? ( is_numeric( $kept[ $type ] ?? null ) ? (int) $kept[ $type ] : 0 );

			if ( $n > 0 ) {
				$out[ $type ] = $n;
			}
		}

		return $out;
	}

	/**
	 * Registered job types and their labels, for the Performance tab threshold rows.
	 *
	 * Mirrors the WorkerRegistry registrations in Bootstrap that dispatch by threshold; auto_translate always queues.
	 *
	 * @return array<string, string>
	 */
	private static function background_job_types(): array {
		return [
			'data_import'              => __( 'Data import (JSON)', 'perflocale' ),
			'data_export'              => __( 'Data export (JSON)', 'perflocale' ),
			'wpml_migration'           => __( 'WPML migration', 'perflocale' ),
			'polylang_migration'       => __( 'Polylang migration', 'perflocale' ),
			'translatepress_migration' => __( 'TranslatePress migration', 'perflocale' ),
			'string_scan'              => __( 'String scan', 'perflocale' ),
			'bulk_translate'           => __( 'Bulk machine translation', 'perflocale' ),
			'bulk_string_translate'    => __( 'Bulk machine translation of strings', 'perflocale' ),
			'site_translate'           => __( 'Site-wide machine translation (in steps)', 'perflocale' ),
			'wc_stock_check'           => __( 'WooCommerce stock check', 'perflocale' ),
			'wc_stock_align'           => __( 'WooCommerce stock alignment', 'perflocale' ),
			'content_resync'           => __( 'Content ReSync (Update translations)', 'perflocale' ),
		];
	}

	/**
	 * The job types whose threshold row the Performance tab shows: every
	 * type, except the WooCommerce stock jobs while the WooCommerce add-on
	 * did not boot or Inventory Sync is off.
	 *
	 * @return array<string, string>
	 */
	private static function shown_background_job_types(): array {
		$types    = self::background_job_types();
		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->has( 'settings' ) ? $plugin->get( 'settings' ) : null;
		$stock    = \PerfLocale\Helper::get_instance()->is_addon_active( 'woocommerce' )
			&& $settings instanceof \PerfLocale\Settings
			&& (bool) $settings->get( 'wc_sync_stock', true );

		if ( ! $stock ) {
			unset( $types['wc_stock_check'], $types['wc_stock_align'] );
		}

		if ( ! \PerfLocale\Util\ResyncSwitch::on() ) {
			unset( $types['content_resync'] );
		}

		return $types;
	}

	/**
	 * Renders the import outcome the Export & Import handlers redirect back with (ImportNotice).
	 *
	 * Printed above the tab strip, where core's admin script would otherwise move it.
	 *
	 * @return void
	 */
	private function render_import_notices(): void {
		$notice  = \PerfLocale\Admin\ImportNotice::take();
		$type    = $notice['type'] ?? '';
		$message = $notice['message'] ?? '';
		?>

		<?php if ( 'success' === $type ) : ?>
			<div class="notice notice-success" style="margin:16px 0 8px;"><p><?php echo esc_html( $message ); ?></p></div>
		<?php endif; ?>

		<?php if ( 'warning' === $type ) : ?>
			<div class="notice notice-warning" style="margin:16px 0 8px;"><p><strong><?php esc_html_e( 'Needs attention:', 'perflocale' ); ?></strong> <?php echo esc_html( $message ); ?></p></div>
		<?php endif; ?>

		<?php if ( 'error' === $type ) : ?>
			<div class="notice notice-error" style="margin:16px 0 8px;"><p><?php echo esc_html( $message ); ?></p></div>
		<?php endif; ?>
		<?php
	}

	/**
	 * WPML's default language and languages, against PerfLocale's.
	 *
	 * Reads WPML's settings option and its locale tables only (no content
	 * scan), so the tab stays cheap; the import runs the full check.
	 *
	 * @param \PerfLocale\Cache\CacheManager $cache Cache manager.
	 * @return void
	 */
	private function render_wpml_language_check( \PerfLocale\Cache\CacheManager $cache ): void {
		$reader   = new \PerfLocale\Migration\WpmlSettingsReader();
		$settings = $reader->settings();

		if ( ! $settings['found'] || $settings['default'] === '' ) {
			return;
		}

		$importer  = new \PerfLocale\Migration\WpmlImporter( $cache );
		$locales   = $reader->locales();
		$lang_repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$pl_def    = $lang_repo instanceof \PerfLocale\Database\Repository\LanguageRepository ? $lang_repo->get_default() : null;
		$pl_slug   = $pl_def !== null ? (string) $pl_def->slug : '';
		$label     = static fn( string $code ): string => isset( $locales[ $code ] ) ? $code . ' (' . $locales[ $code ] . ')' : $code;
		$missing   = [];

		foreach ( array_unique( array_merge( [ $settings['default'] ], $settings['active'] ) ) as $code ) {
			if ( $importer->language_for_code( (string) $code ) === null ) {
				$missing[] = $label( (string) $code );
			}
		}

		$default_ok = $importer->language_for_code( $settings['default'] ) === $pl_slug;
		?>
		<ul class="perflocale-migration-card__checks">
			<li>
				<span class="dashicons <?php echo esc_attr( $default_ok ? 'dashicons-yes' : 'dashicons-warning' ); ?>" aria-hidden="true"></span>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: WPML default language, e.g. "fr (fr_FR)", 2: PerfLocale default language slug */
						__( 'WPML\'s default language: %1$s. PerfLocale\'s default language: %2$s.', 'perflocale' ),
						$label( $settings['default'] ),
						$pl_slug
					)
				);
				echo ' ';
				echo esc_html(
					$default_ok
						? __( 'They match.', 'perflocale' )
						: sprintf(
							/* translators: %s: WPML default language, e.g. "fr (fr_FR)" */
							__( 'They differ: make %s the default language under PerfLocale → Languages before the import.', 'perflocale' ),
							$label( $settings['default'] )
						)
				);
				?>
			</li>
			<li>
				<span class="dashicons <?php echo esc_attr( $missing === [] ? 'dashicons-yes' : 'dashicons-warning' ); ?>" aria-hidden="true"></span>
				<?php
				echo esc_html(
					$missing === []
						? __( 'Every WPML language has a matching PerfLocale language.', 'perflocale' )
						: sprintf(
							/* translators: %s: comma-separated WPML languages, e.g. "bg (bg_BG)" */
							__( 'Missing in PerfLocale: %s. Add these languages under PerfLocale → Languages before the import.', 'perflocale' ),
							implode( ', ', $missing )
						)
				);
				?>
			</li>
		</ul>
		<?php
	}

	/**
	 * The export section's label as the screen shows it, translated.
	 *
	 * The registry holds the English label (it loads without WordPress); unknown sections show it.
	 *
	 * @param string $key   Section key.
	 * @param string $label The registry's label.
	 * @return string
	 */
	public static function export_section_label( string $key, string $label ): string {
		switch ( $key ) {
			case 'settings':
				return __( 'Settings', 'perflocale' );
			case 'roles':
				return __( 'Roles & Capabilities', 'perflocale' );
			case 'languages':
				return __( 'Languages', 'perflocale' );
			case 'translations':
				return __( 'Translation Links', 'perflocale' );
			case 'strings':
				return __( 'String Translations', 'perflocale' );
			case 'slugs':
				return __( 'Slug Translations', 'perflocale' );
			case 'hashes':
				return __( 'Content Hashes', 'perflocale' );
			case 'media':
				/* translators: export section: per-language alt text, captions, descriptions and featured-image overrides. */
				return __( 'Media', 'perflocale' );
			case 'menus':
				/* translators: export section: classic menus' languages and their pairing. */
				return __( 'Menus', 'perflocale' );
			case 'item_flags':
				/* translators: export section: per-post sync opt-out and SEO-exclude flags, the order language. */
				return __( 'Item flags', 'perflocale' );
			case 'addon_data':
				/* translators: export section: data add-ons store, for example Gravity Forms translations. */
				return __( 'Add-on data', 'perflocale' );
			default:
				return $label;
		}
	}

	/**
	 * The line on what an export leaves out and an import keeps (DataExporter::scope_note(), from the registry).
	 *
	 * @return void
	 */
	public static function render_export_scope(): void {
		echo '<p class="description">' . esc_html( \PerfLocale\Admin\DataExporter::scope_note() ) . '</p>';
	}

	/**
	 * The privacy sentence of an export that will hold webhooks: a webhook address can be a secret itself. The stylesheet
	 * hides it while Settings, the section that carries them, is not ticked.
	 *
	 * @return void
	 */
	public static function render_export_webhooks(): void {
		if ( \PerfLocale\Admin\ExportItems::exports_webhooks( get_option( 'perflocale_webhooks', [] ) ) ) {
			echo '<p class="description perflocale-export-webhooks">' . esc_html__( 'This file contains your webhook addresses. Keep it private.', 'perflocale' ) . '</p>';
		}
	}

	/**
	 * The line naming the add-ons whose settings an export leaves out; hidden with the webhook sentence, by the same class.
	 *
	 * @return void
	 */
	public static function render_export_left_out(): void {
		$note = \PerfLocale\Admin\DataExporter::left_out_note( get_option( 'perflocale_addon_settings', [] ) );

		if ( '' !== $note ) {
			echo '<p class="description perflocale-export-webhooks">' . esc_html( $note ) . '</p>';
		}
	}

	/**
	 * The size of the automation history a Replace import deletes in its transaction, with a warning when that can be slow.
	 *
	 * @param int $rows  History rows.
	 * @param int $bytes Their data size on the server, 0 when unknown (SQLite).
	 * @return void
	 */
	public static function render_replace_history( int $rows, int $bytes ): void {
		if ( $rows <= 0 ) {
			return;
		}

		$size = $bytes > 0
			/* translators: 1: number of rows, 2: data size, e.g. "120 MB". */
			? sprintf( _n( '%1$s row, about %2$s', '%1$s rows, about %2$s', $rows, 'perflocale' ), number_format_i18n( $rows ), \PerfLocale\Admin\AdminController::format_bytes( $bytes ) )
			/* translators: %s: number of rows. */
			: sprintf( _n( '%s row', '%s rows', $rows, 'perflocale' ), number_format_i18n( $rows ) );
		$slow = $rows >= self::REPLACE_SLOW_ROWS || $bytes >= self::REPLACE_SLOW_BYTES;

		echo '<div class="' . ( $slow ? 'notice notice-warning inline' : 'perflocale-replace-history' ) . '" data-perflocale-replace-history><p class="description">';
		/* translators: %s: the history's size, e.g. "250,000 rows, about 2 GB". "Automation Changes" is the export section's name. */
		echo esc_html( sprintf( __( 'A Replace with a file that holds Automation Changes first deletes this site\'s automation history: %s.', 'perflocale' ), $size ) );

		if ( $slow ) {
			echo ' ' . esc_html__( 'That runs in one database transaction and can take minutes, longer than many servers allow one request; the import then rolls back and changes nothing. WP-CLI (wp perflocale import) has no such time limit.', 'perflocale' );
		}

		if ( $bytes >= self::REPLACE_HUGE_BYTES ) {
			echo ' ' . esc_html__( 'Some database clusters refuse a transaction this large.', 'perflocale' );
		}

		echo '</p></div>';
	}

	/**
	 * A table's data size from the server's table statistics (no scan); 0 on SQLite or when unknown.
	 *
	 * @param string $table_name Table name without prefix.
	 * @return int Bytes.
	 */
	private static function table_data_bytes( string $table_name ): int {
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return 0;
		}

		$wpdb = \PerfLocale\Admin\Typed::wpdb();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bytes = $wpdb->get_var( $wpdb->prepare( 'SELECT DATA_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', \PerfLocale\Database\Schema::table( $table_name ) ) );

		return is_numeric( $bytes ) ? max( 0, (int) $bytes ) : 0;
	}

	/**
	 * Render the Export & Import tab.
	 *
	 * @return void
	 */
	private function render_export_import_tab(): void {
		$plugin = \PerfLocale\Plugin::get_instance();
		$cache  = $plugin->get( 'cache' );

		$wpml_available           = ( new \PerfLocale\Migration\WpmlImporter( $cache ) )->can_import();
		$polylang_available       = ( new \PerfLocale\Migration\PolylangImporter( $cache ) )->can_import();
		$translatepress_available = ( new \PerfLocale\Migration\TranslatePressImporter( $cache ) )->can_import();
		$sections                 = \PerfLocale\Admin\DataExporter::sections();
		$addon_groups             = \PerfLocale\Admin\DataExporter::addon_groups();

		// The import form names the importer's ceiling: a file larger than one request is sent in
		// pieces (admin-settings.js, ImportUpload), so PHP's limit only decides whether it is split.
		$single_request_bytes = \PerfLocale\Admin\AdminController::max_upload_bytes();
		$import_ceiling_bytes = \PerfLocale\Admin\AdminController::import_max_bytes();
		$import_ceiling       = \PerfLocale\Admin\AdminController::format_bytes( $import_ceiling_bytes );

		/* translators: %d: percentage of the file uploaded so far. */
		$upload_progress_msg = __( 'Uploading the file in pieces: %d%%', 'perflocale' );
		/* translators: %s: the reason the upload stopped. */
		$upload_failed_msg  = __( 'The upload stopped and nothing was imported: %s', 'perflocale' );
		$upload_network_msg = __( 'the connection to the server was lost.', 'perflocale' );
		$upload_piece_msg   = sprintf(
			/* translators: %s: the smallest piece the screen sends, e.g. "256 KB". "wp perflocale import" is a command and stays in English. */
			__( 'the server refused a piece of %s as too large. Ask your host to accept larger uploads, or import the file with WP-CLI: wp perflocale import <file>.', 'perflocale' ),
			\PerfLocale\Admin\AdminController::format_bytes( \PerfLocale\Admin\ImportUpload::MIN_PIECE )
		);

		// Warn when a full export exceeds the import ceiling; two queries per table, on this tab only.
		$exporter        = new \PerfLocale\Admin\DataExporter();
		$export_estimate = $exporter->estimate_bytes();
		$history_rows    = $exporter->counted_rows( 'pending_changes' );
		$history_bytes   = $history_rows > 0 ? self::table_data_bytes( 'pending_changes' ) : 0;

		?>

		<table class="form-table" role="presentation">

		<!-- Export -->
		<tr>
			<th scope="row"><?php echo esc_html__( 'Export', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-top:0;"><?php echo esc_html__( 'Select which data to include in the export.', 'perflocale' ); ?></p>
				<?php self::render_export_scope(); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=export-import' ) ); ?>" style="margin-top:8px;">
					<?php wp_nonce_field( 'perflocale_export_data' ); ?>
					<input type="hidden" name="perflocale_action" value="export">
					<input type="hidden" name="export_addon_groups_shown" value="1">
					<fieldset style="margin-bottom:12px;">
						<label style="display:block;margin-bottom:4px;">
							<input type="checkbox" id="perflocale-export-all" checked>
							<strong><?php echo esc_html__( 'Select All', 'perflocale' ); ?></strong>
						</label>
						<div style="margin-left:24px;display:grid;grid-template-columns:1fr 1fr;gap:2px 16px;">
							<?php foreach ( $sections as $key => $section ) : ?>
								<label>
									<input type="checkbox" name="export_sections[]" value="<?php echo esc_attr( $key ); ?>" class="perflocale-export-section" checked>
									<?php echo esc_html( self::export_section_label( (string) $key, (string) $section['label'] ) ); ?>
								</label>
							<?php endforeach; ?>
							<?php foreach ( $addon_groups as $group_key => $group_label ) : ?>
								<label>
									<input type="checkbox" name="export_addon_groups[]" value="<?php echo esc_attr( $group_key ); ?>" class="perflocale-export-section" checked>
									<?php echo esc_html( $group_label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="description" style="margin:10px 0 0 24px;">
							<?php echo esc_html__( 'Keep "Languages" selected whenever the export includes Translation Links, String Translations or Slug Translations. Those rows name their language by its numeric ID, and the same ID belongs to a different language on a different site - imported without the Languages section, a German translation can silently become a French one.', 'perflocale' ); ?>
						</p>
					</fieldset>
					<?php if ( $import_ceiling_bytes > 0 && $export_estimate > $import_ceiling_bytes ) : ?>
						<div class="notice notice-warning inline">
							<p>
								<?php
								printf(
									/* translators: 1: estimated size of a full export, e.g. "80 MB", 2: largest file this site accepts for an import through this screen, e.g. "64 MB". */
									esc_html__( 'A full export of this site will be about %1$s, more than this site accepts for an import through this screen (%2$s). To restore it, import it with WP-CLI (wp perflocale import), raise the import limit, or export the sections in smaller files.', 'perflocale' ),
									esc_html( \PerfLocale\Admin\AdminController::format_bytes( $export_estimate ) ),
									esc_html( $import_ceiling )
								);
								?>
							</p>
						</div>
					<?php endif; ?>
					<?php self::render_export_left_out(); ?>
					<?php self::render_export_webhooks(); ?>
					<?php submit_button( __( 'Export Data', 'perflocale' ), 'secondary', 'submit', false ); ?>
				</form>
			</td>
		</tr>

		<!-- Import -->
		<tr>
			<th scope="row"><?php echo esc_html__( 'Import', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-top:0;"><?php echo esc_html__( 'Restore data from a PerfLocale JSON export file. Large imports run in the background - track progress under PerfLocale → Jobs.', 'perflocale' ); ?></p>

				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=export-import' ) ); ?>" style="margin-top:8px;"
					data-perflocale-import-form
					data-single-limit="<?php echo esc_attr( (string) $single_request_bytes ); ?>"
					data-import-limit="<?php echo esc_attr( (string) $import_ceiling_bytes ); ?>"
					data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
					data-upload-nonce="<?php echo esc_attr( wp_create_nonce( \PerfLocale\Admin\ImportUpload::NONCE ) ); ?>"
					data-msg-too-large="<?php echo esc_attr( \PerfLocale\Admin\ImportUpload::too_large_message() ); ?>"
					data-msg-progress="<?php echo esc_attr( $upload_progress_msg ); ?>"
					data-msg-failed="<?php echo esc_attr( $upload_failed_msg ); ?>"
					data-msg-network="<?php echo esc_attr( $upload_network_msg ); ?>"
					data-min-piece="<?php echo esc_attr( (string) \PerfLocale\Admin\ImportUpload::MIN_PIECE ); ?>"
					data-msg-piece-refused="<?php echo esc_attr( $upload_piece_msg ); ?>">
					<?php wp_nonce_field( 'perflocale_import_data' ); ?>
					<input type="hidden" name="perflocale_action" value="import">
					<input type="hidden" name="perflocale_import_upload" value="">

					<div data-perflocale-dropzone class="perflocale-dropzone" style="border:2px dashed #c3c4c7;border-radius:4px;padding:24px;text-align:center;margin-bottom:12px;">
						<span class="dashicons dashicons-upload" style="font-size:32px;width:32px;height:32px;color:#8c8f94;"></span>
						<p style="margin:8px 0 0;color:#646970;">
							<?php echo esc_html__( 'Drag and drop your JSON export here, or choose a file below.', 'perflocale' ); ?>
						</p>
						<p data-perflocale-dropzone-name style="margin:8px 0 0;font-weight:600;color:#1e1e1e;"></p>
						<p style="margin:12px 0 0;">
							<label for="perflocale-import-file" class="screen-reader-text"><?php echo esc_html__( 'File to import', 'perflocale' ); ?></label>
							<input type="file" name="perflocale_import_file" id="perflocale-import-file" accept=".json,application/json" required>
						</p>
						<p style="margin:8px 0 0;font-size:11px;color:#646970;">
							<?php
							printf(
								/* translators: %s: largest file this site accepts for upload, e.g. "2 MB". */
								esc_html__( 'Maximum file size: %s.', 'perflocale' ),
								esc_html( $import_ceiling )
							);

							if ( $single_request_bytes > 0 && $single_request_bytes < $import_ceiling_bytes ) {
								echo ' ';
								printf(
									/* translators: %s: largest file the server accepts in one request, e.g. "8 MB". */
									esc_html__( 'A file larger than %s is sent in pieces.', 'perflocale' ),
									esc_html( \PerfLocale\Admin\AdminController::format_bytes( $single_request_bytes ) )
								);
							}
							?>
						</p>
					</div>
					<p class="description" data-perflocale-import-status role="status" hidden></p>

					<fieldset style="margin-bottom:12px;">
						<legend class="screen-reader-text"><?php echo esc_html__( 'Import Mode', 'perflocale' ); ?></legend>
						<label style="display:block;margin-bottom:4px;">
							<input type="radio" name="perflocale_import_mode" value="merge" checked>
							<strong><?php echo esc_html__( 'Merge', 'perflocale' ); ?></strong> - <?php echo esc_html__( 'add imported rows alongside existing data; this site\'s settings, add-on settings, add-on list and roles stay as they are', 'perflocale' ); ?>
						</label>
						<label style="display:block;">
							<input type="radio" name="perflocale_import_mode" value="replace">
							<strong><?php echo esc_html__( 'Replace', 'perflocale' ); ?></strong> - <?php echo esc_html__( 'clear this site\'s rows for the sections in the file, then load the file', 'perflocale' ); ?>
						</label>
						<?php self::render_replace_history( $history_rows, $history_bytes ); ?>
					</fieldset>

					<p class="description" style="margin-top:0;">
						<?php echo esc_html__( 'Replace clears this site\'s PerfLocale table rows for each section the file carries before loading it, so rows the file does not hold are gone; other data (flags on posts, terms and orders, menu and media languages, redirects, add-on data) is only overwritten where the file has a value. It also applies the file\'s settings, add-on settings, add-on list and roles; this site keeps its own domains, provider addresses, uninstall choice and paused queue. Merge only adds rows and never changes this site\'s configuration.', 'perflocale' ); ?>
						<a href="https://perflocale.com/docs/export-import/#merge-vs-replace" target="_blank" rel="noopener"><?php echo esc_html__( 'Merge vs Replace - what Replace clears', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
					</p>
					<p class="description" style="margin-top:0;">
						<?php echo esc_html__( 'Tip: re-importing the same backup in Merge mode creates fresh translation_groups rows (the table has no natural key) - the matching links de-duplicate via their object_lang (type, object_id, language_id) UNIQUE key, so the duplicate groups are linked to nothing and are swept at the end of every Merge import. For deterministic re-imports use Replace mode.', 'perflocale' ); ?>
					</p>

					<fieldset class="perflocale-import-addon" data-perflocale-import-addon>
						<legend><?php echo esc_html__( 'Add-on data to import', 'perflocale' ); ?></legend>
						<input type="hidden" name="perflocale_import_addon_shown" value="1">
						<label class="perflocale-import-addon__choice" data-perflocale-addon-choice="addon_data">
							<input type="checkbox" name="perflocale_import_addon[]" value="addon_data" checked>
							<?php echo esc_html( self::export_section_label( 'addon_data', 'Add-on data' ) ); ?>
						</label>
						<?php foreach ( $addon_groups as $group_key => $group_label ) : ?>
							<label class="perflocale-import-addon__choice" data-perflocale-addon-choice="<?php echo esc_attr( $group_key ); ?>">
								<input type="checkbox" name="perflocale_import_addon[]" value="<?php echo esc_attr( $group_key ); ?>" checked>
								<?php echo esc_html( $group_label ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>

					<fieldset style="margin:12px 0;">
						<legend class="screen-reader-text"><?php echo esc_html__( 'Cross-site import', 'perflocale' ); ?></legend>
						<label style="display:block;">
							<input type="checkbox" name="perflocale_import_same_ids" value="1">
							<?php
							/* translators: the import refusal messages in DataImporter quote this label back to the operator, minus the parenthetical. Translate the two together or the message will name a control that is not on screen. */
							echo esc_html__( 'This site is a copy of the site the file was exported from (post and term IDs match)', 'perflocale' );
							?>
						</label>
						<p class="description" style="margin:4px 0 0 24px;">
							<?php echo esc_html__( 'Translation links, translated slugs and content hashes name posts and terms by numeric ID. A file whose recorded site address is not this one is refused unless you tick this, because the same IDs belong to different content on a site that was set up separately. Tick it for a staging clone, a domain migration, or a backup of this site that records a language-specific address - not for a site that was rebuilt from a content export, which keeps the address and changes the IDs.', 'perflocale' ); ?>
						</p>
					</fieldset>

					<?php submit_button( __( 'Import Data', 'perflocale' ), 'secondary', 'submit', false ); ?>
				</form>

			</td>
		</tr>

		<?php
		// Each `covers` line names only what that importer imports (src/Migration/); none of them
		// touches nav menus.
		?>
		<!-- Migration -->
		<tr>
			<th scope="row"><?php echo esc_html__( 'Migration', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin-top:0;"><?php echo esc_html__( 'Import translations from WPML, Polylang, or TranslatePress. Your existing plugin&rsquo;s data is read, never modified. Imports run in the background and are safe to re-run.', 'perflocale' ); ?></p>

				<?php if ( ! $wpml_available && ! $polylang_available && ! $translatepress_available ) : ?>
					<p style="color:#646970;margin-top:8px;">
						<?php echo esc_html__( 'No WPML, Polylang, or TranslatePress data detected.', 'perflocale' ); ?>
					</p>
				<?php else : ?>
					<div class="perflocale-migration-cards">
						<?php if ( $wpml_available ) : ?>
							<div class="perflocale-migration-card">
								<h3 class="perflocale-migration-card__title">WPML</h3>
								<p class="perflocale-migration-card__covers"><?php echo esc_html__( 'Posts, pages, terms, and string translations.', 'perflocale' ); ?></p>
								<a class="button" href="<?php echo esc_url( ConfirmPage::url( 'migrate_wpml' ) ); ?>"><?php echo esc_html__( 'Import from WPML', 'perflocale' ); ?></a>
								<p class="perflocale-migration-card__found"><?php echo esc_html__( 'WPML data found', 'perflocale' ); ?></p>
								<?php $this->render_wpml_language_check( $cache ); ?>
							</div>
						<?php endif; ?>
						<?php if ( $polylang_available ) : ?>
							<div class="perflocale-migration-card">
								<h3 class="perflocale-migration-card__title">Polylang</h3>
								<p class="perflocale-migration-card__covers"><?php echo esc_html__( 'Posts, pages, and terms, with their language links.', 'perflocale' ); ?></p>
								<a class="button" href="<?php echo esc_url( ConfirmPage::url( 'migrate_polylang' ) ); ?>"><?php echo esc_html__( 'Import from Polylang', 'perflocale' ); ?></a>
								<?php $pll_policy_line = \PerfLocale\Migration\PolylangImporter::policy_line( \PerfLocale\Migration\PolylangImporter::conflict_policies() ); ?>
								<?php if ( $pll_policy_line !== '' ) : ?>
									<p class="perflocale-migration-card__policy"><?php echo esc_html( $pll_policy_line ); ?></p>
								<?php endif; ?>
								<p class="perflocale-migration-card__found"><?php echo esc_html__( 'Polylang data found', 'perflocale' ); ?></p>
							</div>
						<?php endif; ?>
						<?php if ( $translatepress_available ) : ?>
							<div class="perflocale-migration-card">
								<h3 class="perflocale-migration-card__title">TranslatePress</h3>
								<p class="perflocale-migration-card__covers"><?php echo esc_html__( 'Posts, pages, URL slugs, and string translations.', 'perflocale' ); ?></p>
								<a class="button" href="<?php echo esc_url( ConfirmPage::url( 'migrate_translatepress' ) ); ?>"><?php echo esc_html__( 'Import from TranslatePress', 'perflocale' ); ?></a>
								<p class="perflocale-migration-card__found"><?php echo esc_html__( 'TranslatePress data found', 'perflocale' ); ?></p>
							</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</td>
		</tr>
		</table>
		<?php
	}

	/**
	 * Render an API key field that respects external overrides (env var or PHP constant).
	 *
	 * An override disables the input and names its source; a stored key is never printed, and an
	 * empty submission keeps it ({@see self::MT_SECRET_KEYS}).
	 *
	 * @param string $key Setting key (e.g., 'mt_deepl_api_key').
	 * @param string $id HTML input ID.
	 * @param string $value Current value.
	 * @param string $type Input type ('password' or 'url').
	 * @return void
	 */
	private function render_api_key_field( string $key, string $id, string $value, string $type = 'password' ): void {
		$source     = $this->settings->get_override_source( $key );
		$const_name = $this->settings->get_constant_name( $key );

		if ( $source !== null ) {
			$masked = str_repeat( '*', 20 );
			?>
			<input type="text" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $masked ); ?>" class="regular-text" disabled>
			<p class="description">
				<?php
				if ( $source === 'env' ) {
					printf(
						/* translators: %s: environment variable name */
						esc_html__( 'Defined in the %s environment variable', 'perflocale' ),
						'<code>' . esc_html( $const_name ) . '</code>'
					);
				} elseif ( $source === 'connector' ) {
					esc_html_e( 'Provided by the WordPress Connectors API', 'perflocale' );
				} else {
					printf(
						/* translators: %s: PHP constant name */
						esc_html__( 'Defined in wp-config.php as %s', 'perflocale' ),
						'<code>' . esc_html( $const_name ) . '</code>'
					);
				}
				?>
			</p>
			<?php
		} else {
			$is_url      = $type === 'url';
			$input_type  = $is_url ? 'url' : 'password';
			$escaped     = $is_url ? esc_url( $value ) : '';
			$placeholder = ! $is_url && $value !== '' ? str_repeat( '*', 20 ) : '';

			// Never for a key: its field prints no value.
			if ( $is_url ) {
				self::print_orig( $key, $escaped );
			}
			?>
			<input type="<?php echo esc_attr( $input_type ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $escaped ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" class="regular-text" autocomplete="off">
			<?php if ( $const_name !== '' ) : ?>
				<p class="description">
					<?php
					printf(
						/* translators: %s: external override name (used for both env var and PHP constant) */
						esc_html__( 'For better security set this as the %s environment variable or define it in wp-config.php (same name).', 'perflocale' ),
						'<code>' . esc_html( $const_name ) . '</code>'
					);
					?>
				</p>
			<?php endif; ?>
			<?php
		}
	}
}
