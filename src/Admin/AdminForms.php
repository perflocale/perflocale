<?php
/**
 * Admin form and admin-post handlers.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The admin_init form handlers, the admin-post handlers and their helpers; AdminController forwards to them, so an
 * admin screen without a PerfLocale form does not load this class.
 *
 * @internal
 */
final class AdminForms {

	/** Transient prefix of a staged Replace import awaiting its confirm page. */
	private const IMPORT_REPLACE = 'perflocale_import_replace_';

	/** Cleanup delay of a staged Replace file: past its token's hour, so no claim can still take it. */
	private const REPLACE_CLEANUP_DELAY = 5400;

	/** Transient prefix (+ user id) of the one staged Replace PO import awaiting its confirm page. */
	private const PO_REPLACE = 'perflocale_po_replace_';

	/** File name of a staged Replace PO import in the temp folder. */
	private const PO_REPLACE_NAME = '/^po-replace-[a-f0-9]{32}\.po\z/';

	/**
	 * The slug form_slug() saved when it differs from what was typed ('' otherwise), for the "Slug saved as" notice.
	 *
	 * @var string
	 */
	private static string $slug_saved_as = '';

	/**
	 * Built-in features shown as Addons cards but not registered through AddonRegistry => their Settings flag.
	 *
	 * @var array<string, string>
	 */
	private const BUILTIN_FEATURE_TOGGLES = [
		'machine-translation' => 'mt_enabled',
	];

	/**
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Reschedule the exchange-rate sync with its first run now, queue a new-base refresh and clear the cached widget prices,
	 * when the WooCommerce add-on is booted. The refresh is separate: a running Action Scheduler sync counts as scheduled.
	 *
	 * @return void
	 */
	public function reschedule_rate_sync(): void {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$registry = $plugin->has( 'addon_registry' ) ? $plugin->get( 'addon_registry' ) : null;

		if ( $registry instanceof \PerfLocale\Addon\AddonRegistry && $registry->is_booted( 'woocommerce' ) ) {
			( new \PerfLocale\WooCommerce\ExchangeRateSync( $this->settings ) )->maybe_reschedule();
			\PerfLocale\WooCommerce\ExchangeRateRefresh::queue( $this->settings );
			// Rates set for the old store currency stop counting now.
			\PerfLocale\WooCommerce\ExchangeRateSync::clear_widget_cache();
		}
	}

	/**
	 * Process the settings forms early, before output.
	 *
	 * @return void
	 */
	public function process_settings_form(): void {
		// Route guard ("is this our page?"), not a security check: capability and nonce come before any side effect.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'perflocale-settings' ) {
			return;
		}

		// Regenerate translation files: only the confirm page's POST; any other method goes to that page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['perflocale_regenerate'] ) ) {
			PostGate::require_post( 'regenerate', [], current_user_can( 'manage_options' ) );

			$plugin    = \PerfLocale\Plugin::get_instance();
			$cache     = $plugin->get( 'cache' );
			$generator = new \PerfLocale\Strings\TranslationFileGenerator( $cache );
			$count     = $generator->generate_all();
			// generate_all() repairs orphaned rows first; the notice says how many were reconnected.
			$repaired = $generator->get_repaired_count();
			// Languages whose translations could not be read kept their files; the notice names them.
			$read_failed = count( $generator->get_read_failed_locales() );
			// Languages skipped as too large are read back from their record by the notice, never from the URL.
			$skipped = count( $generator->get_skipped_locales() );

			wp_safe_redirect(
				add_query_arg(
					[
						'page'              => 'perflocale-settings',
						'tab'               => 'performance',
						'files_generated'   => $count,
						'repaired'          => $repaired,
						'files_read_failed' => $read_failed,
						'files_skipped'     => $skipped,
						'files_queued'      => $generator->was_queued() ? 1 : 0,
					],
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// Settings save: capability first, then nonce.
		if ( empty( $_POST['perflocale_settings_tab'] ) ) {
			return;
		}

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! wp_verify_nonce( $nonce, 'perflocale_save_settings' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		$tab    = sanitize_key( wp_unslash( $_POST['perflocale_settings_tab'] ) );
		$page   = new Pages\SettingsPage( $this->settings );
		$values = $page->extract_tab_values( $tab );
		$urls   = $this->url_shape();

		// wpdb refuses a too-long or invalid-UTF-8 value instead of storing it, so the notice carries the real result;
		// update() also returns false for a save that changed nothing, hence the no-op signal.
		// A currency table refused by its guard stores nothing of this save.
		$currency_refused = Pages\SettingsPage::last_currency_refusal();
		$settings_saved   = '' === $currency_refused && ( $this->settings->update( $values ) || \PerfLocale\Settings::last_update_was_noop() );
		// Nothing else runs on a save that stored nothing: its notice says nothing was changed.
		$network_cap = 'machine-translation' === $tab && $settings_saved ? self::save_network_mt_cap() : true;

		// The performance tab may change the string translation mode.
		if ( $tab === 'performance' && $settings_saved ) {
			$plugin = \PerfLocale\Plugin::get_instance();
			$cache  = $plugin->get( 'cache' );

			if ( ( $values['string_translation_mode'] ?? '' ) === 'files' ) {
				$generator = new \PerfLocale\Strings\TranslationFileGenerator( $cache );
				$generator->generate_all();
			} else {
				// Database mode: remove the generated files.
				$generator = new \PerfLocale\Strings\TranslationFileGenerator( $cache );
				$generator->clean_all();
			}
		}

		// Add-on sub-tabs (built-in and filtered) redirect back to the Integrations tab.
		$addon_subtabs = array_keys(
			(array) apply_filters(
				'perflocale/settings/addon_subtabs',
				[
					'machine-translation' => '',
					'woocommerce'         => '',
				]
			)
		);

		$redirect_args = [
			'page'             => 'perflocale-settings',
			'settings-updated' => $settings_saved ? 'true' : 'false',
		];

		$save_failed = $settings_saved ? '' : ( '' !== $currency_refused ? $currency_refused : self::settings_save_failure() );

		if ( '' !== $save_failed ) {
			$redirect_args['save-failed'] = $save_failed;
		}

		if ( [] !== \PerfLocale\Settings::last_update_refused_addresses() ) {
			$redirect_args['mt-address-refused'] = '1';
		}

		if ( class_exists( \PerfLocale\MachineTranslation\MtAddressMark::class, false ) && \PerfLocale\MachineTranslation\MtAddressMark::box_unfit() ) {
			UserNotice::queue( 'warning', __( 'The network\'s API key was not approved for the address, because it changed after this page was opened. Check the address, then tick the box and save again.', 'perflocale' ) );
			$redirect_args += UserNotice::args();
		}

		foreach ( $settings_saved ? \PerfLocale\Util\OutboundUrl::cleared_keys() : [] as $url_key ) {
			/* translators: %s: setting name, for example "Agency Endpoint URL". */
			UserNotice::queue( 'warning', __( '%s changed, so the API key saved for the old address was removed. Enter a key if the new address needs one.', 'perflocale' ), [ DataExporter::setting_labels()[ $url_key ] ?? $url_key ] );
			$redirect_args += UserNotice::args();
		}

		// Loaded only by a save that turned Content ReSync on.
		if ( class_exists( \PerfLocale\Resync\StartPoints::class, false ) && '' !== \PerfLocale\Resync\StartPoints::last() ) {
			$redirect_args['resync-start'] = \PerfLocale\Resync\StartPoints::last();
		}

		if ( Pages\SettingsPage::last_refused_agency_url() || \PerfLocale\Util\OutboundUrl::refused_plain_http() ) {
			$redirect_args['mt-agency-http'] = '1';
		}

		if ( \PerfLocale\Util\OutboundUrl::refused_microsoft_endpoint() ) {
			$redirect_args['mt-ms-endpoint'] = '1';
		}

		if ( \PerfLocale\Util\OutboundUrl::refused_plain_http( 'mt_libre_url' ) ) {
			$redirect_args['mt-libre-http'] = '1';
		}

		// A refused domain save: kept per user on the server, the redirect names the record.
		$domain_refused = class_exists( DomainRows::class, false ) ? DomainRows::redirect_arg() : '';

		if ( '' !== $domain_refused ) {
			$redirect_args['domain-shared'] = $domain_refused;
		}

		// A refused GeoIP database path keeps the stored one; the notice names the file and the cause.
		$geo_refusal = class_exists( SiteHealth\GeoDatabase::class, false ) ? SiteHealth\GeoDatabase::refusal() : [ '', '' ];

		// The path stays server-side (UserNotice): a link cannot put text into the notice.
		if ( '' !== $geo_refusal[0] ) {
			$geo_path                          = strlen( $geo_refusal[1] ) > 300 ? substr( $geo_refusal[1], 0, 300 ) . '...' : $geo_refusal[1];
			$redirect_args['geo-path-refused'] = $geo_refusal[0];
			UserNotice::queue( 'error', SiteHealth\GeoDatabase::refusal_text( $geo_refusal[0], $geo_path ) );
			$redirect_args += UserNotice::args();
		}

		// Currency rows the locked write refused keep their stored rows; the rest of the save stands.
		[ $currency_whole, $currency_rows ] = $settings_saved ? \PerfLocale\Util\SettingsWriter::currency_refusal() : [ '', [] ];

		if ( '' !== $currency_whole || [] !== $currency_rows ) {
			UserNotice::queue(
				'error',
				'stored-map' === $currency_whole
					? __( 'Currency rows and auto-sync were not saved, because the saved rows are damaged. Ask your developer to reset them, then enter them again.', 'perflocale' )
					: ( '' !== $currency_whole
					? __( 'Currency rows were not saved: the store currency is missing, unknown or just changed. Reload the page and save again.', 'perflocale' )
					/* translators: %s: the refused rows, each "slug (CODE): reason", as a list (wp_sprintf %l). */
					: sprintf( __( 'Currency rows not saved, their stored rows are unchanged: %s.', 'perflocale' ), wp_sprintf( '%l', \PerfLocale\WooCommerce\CurrencyRows::refused_lines( $currency_rows ) ) ) )
			);
			$redirect_args['currency-refused'] = '1';
			$redirect_args                    += UserNotice::args();
		}

		if ( $settings_saved && Pages\SettingsPage::last_switch_kept_off() ) {
			UserNotice::queue( 'error', __( 'Per-language currency was not switched on: this page showed no currency table, and the shop has saved rates. The table needs at least two active languages. Reload the page, check the rates, then switch it on.', 'perflocale' ) );
			$redirect_args['currency-refused'] = '1';
			$redirect_args                    += UserNotice::args();
		}

		// A change to how language paths are built: the notice names the root posts a language prefix now takes.
		if ( $urls !== $this->url_shape() ) {
			$redirect_args['slug-clash'] = '1';
		}

		$refused_numbers = array_merge( Pages\SettingsPage::last_refused_numbers(), $network_cap ? [] : [ 'mt_network_char_limit' ] );

		if ( [] !== $refused_numbers ) {
			$redirect_args['number-refused'] = rawurlencode( implode( ',', $refused_numbers ) );
		}

		if ( [] !== Pages\SettingsPage::last_refused_sync_fields() ) {
			$redirect_args['sync-refused'] = rawurlencode( implode( ',', Pages\SettingsPage::last_refused_sync_fields() ) );
		}

		if ( in_array( $tab, $addon_subtabs, true ) ) {
			$redirect_args['tab']    = 'integrations';
			$redirect_args['subtab'] = $tab;
		} else {
			$redirect_args['tab'] = $tab;
			$subtab               = isset( $_POST['perflocale_settings_subtab'] ) && is_string( $_POST['perflocale_settings_subtab'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_settings_subtab'] ) ) : '';

			if ( in_array( $subtab, Pages\SettingsPage::SUBTABS[ $tab ] ?? [], true ) ) {
				$redirect_args['subtab'] = $subtab;
			}
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The root paths of a language with this slug and locale (its code and URL prefix).
	 *
	 * @param string $slug   Language slug.
	 * @param string $locale Locale.
	 * @return array<int, string>
	 */
	private static function paths_of( string $slug, string $locale ): array {
		require_once dirname( __DIR__ ) . '/Translation/LanguageCodeSlugs.php';

		return '' !== $slug ? \PerfLocale\Translation\LanguageCodeSlugs::paths( $slug, $locale, \PerfLocale\Plugin::get_instance()->settings() ) : [];
	}

	/**
	 * The slug the Languages form saves, through LanguageSlugInput; a refusal keeps the typed fields and the notice for
	 * this user and redirects back to the form (no return). An unchanged stored slug on edit is kept as it is.
	 *
	 * @param string                                             $action  'add' or 'edit'.
	 * @param int                                                $lang_id Language being edited (0 on add).
	 * @param string                                             $stored  Its stored slug ('' on add).
	 * @param string                                             $locale  Locale for the suggested slug.
	 * @param \PerfLocale\Database\Repository\LanguageRepository $repo    Languages.
	 * @return string
	 */
	private function form_slug( string $action, int $lang_id, string $stored, string $locale, \PerfLocale\Database\Repository\LanguageRepository $repo ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by the caller; LanguageSlugInput::normalize() is the sanitizer.
		$raw = isset( $_POST['slug'] ) && is_string( $_POST['slug'] ) ? wp_unslash( $_POST['slug'] ) : '';

		self::$slug_saved_as = '';

		if ( 'edit' === $action && $raw === $stored ) {
			return $stored;
		}

		$n = \PerfLocale\Database\Repository\LanguageSlugInput::normalize( $raw );

		// The slug as the writer will store it (sanitize_key() and its filter) must be the one checked, before any rename commits.
		$stored_as = \PerfLocale\Database\Repository\LanguageRepository::sanitize_data( [ 'slug' => $n['slug'] ] )['slug'] ?? null;

		if ( '' !== $n['error'] || $stored_as !== $n['slug'] ) {
			self::refuse_language_form( $action, $lang_id, 'invalid_slug', \PerfLocale\Database\Repository\LanguageSlugInput::refusal( $locale ) );
		}

		if ( 'edit' !== $action || $n['slug'] !== $stored ) {
			[ $code, $why ] = \PerfLocale\Database\Repository\LanguageSlugInput::clash( $n['slug'], $lang_id, $repo );

			if ( '' !== $why ) {
				self::refuse_language_form( $action, $lang_id, 'duplicate' === $code ? 'duplicate_slug' : 'slug_refused', $why );
			}
		}

		self::$slug_saved_as = $n['slug'] !== $raw ? $n['slug'] : '';

		return $n['slug'];
	}

	/**
	 * A rename box's new slug through LanguageSlugInput; a refusal redirects back to the Add Language form (no return).
	 *
	 * @param string                                             $old  Slug of the language moved out of the way.
	 * @param string                                             $raw  Typed new slug.
	 * @param \PerfLocale\Database\Repository\LanguageRepository $repo Languages.
	 * @return string
	 */
	private static function rename_slug_of( string $old, string $raw, \PerfLocale\Database\Repository\LanguageRepository $repo ): string {
		$lang = $repo->find_by_slug( $old );
		$n    = \PerfLocale\Database\Repository\LanguageSlugInput::normalize( $raw );

		if ( '' !== $n['error'] ) {
			self::refuse_language_form( 'add', 0, 'invalid_slug', \PerfLocale\Database\Repository\LanguageSlugInput::refusal( is_object( $lang ) && is_string( $lang->locale ?? null ) ? $lang->locale : '' ) );
		}

		if ( $n['slug'] !== $old ) {
			$why = \PerfLocale\Database\Repository\LanguageSlugInput::clash( $n['slug'], \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $lang, 'id' ) ), $repo )[1];

			if ( '' !== $why ) {
				self::refuse_language_form( 'add', 0, 'slug_refused', $why );
			}
		}

		return $n['slug'];
	}

	/**
	 * Keep the typed Languages form fields and the refusal for this user, then back to the form; the URL carries a flag only.
	 *
	 * @param string $action  'add' or 'edit'.
	 * @param int    $lang_id Language being edited (0 on add).
	 * @param string $code    Message code of the screen.
	 * @param string $text    Refusal text (plain).
	 * @return never
	 */
	private static function refuse_language_form( string $action, int $lang_id, string $code, string $text ): never {
		UserNotice::queue( 'error', $text );
		self::back_to_language_form( $action, $lang_id, $code );
	}

	/**
	 * Whether a typed flag shows none: plain letters or digits that are no two-letter code. A pasted flag passes.
	 *
	 * @param string $flag Typed flag.
	 * @return bool
	 */
	private static function no_flag( string $flag ): bool {
		return '' !== $flag && 1 !== preg_match( '/^[a-z]{2}$|[^\x00-\x7F]/i', $flag );
	}

	/**
	 * Back to the form with its typed fields kept; the screen words the refusal from the code and its arguments.
	 *
	 * @param string                $action  'add' or 'edit'.
	 * @param int                   $lang_id Language being edited (0 on add).
	 * @param string                $code    Message code of the screen.
	 * @param array<string, string> $args    What the message names, URL-encoded.
	 * @return never
	 */
	private static function back_to_language_form( string $action, int $lang_id, string $code, array $args = [] ): never {
		$fields = [];

		foreach ( LanguageFormKeep::FIELDS as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the caller.
			$fields[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		}

		// A field not touched in an edit form comes back as it is stored now, not as the older form had it.
		$stored = 'edit' === $action ? \PerfLocale\Plugin::get_instance()->lang_repo()->find( $lang_id ) : null;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by the caller; only the field names are used.
		foreach ( array_keys( LanguageFormKeep::untouched( wp_unslash( $_POST ) ) ) as $field ) {
			$fields[ $field ] = null !== $stored ? LanguageFormKeep::printed( $stored, $field ) : $fields[ $field ];
		}

		// The ticked rename boxes, by the slug each would rename.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by the caller; only the keys are read, sanitize_key()'d below.
		$ticked                      = isset( $_POST['perflocale_rename'] ) && is_array( $_POST['perflocale_rename'] ) ? array_keys( wp_unslash( $_POST['perflocale_rename'] ) ) : [];
		$fields['perflocale_rename'] = implode( ',', array_filter( array_map( static fn( $old ): string => sanitize_key( (string) $old ), $ticked ) ) );

		LanguageFormKeep::keep( $action, $lang_id, $fields );

		wp_safe_redirect(
			self::list_url(
				'perflocale-languages',
				array_filter(
					[
						'action'      => $action,
						'language_id' => 'edit' === $action ? $lang_id : 0,
						'message'     => $code,
					]
				) + $args + UserNotice::args()
			)
		);
		exit;
	}

	/**
	 * Redirect arguments for "Slug saved as": the flag when form_slug() changed the typed slug (the notice is queued).
	 *
	 * @return array<string, string>
	 */
	private static function saved_as_args(): array {
		if ( '' === self::$slug_saved_as ) {
			return [];
		}

		/* translators: %s: the language slug as saved, e.g. pt-br. */
		UserNotice::queue( 'success', __( 'Slug saved as %s.', 'perflocale' ), [ self::$slug_saved_as ] );

		return UserNotice::args();
	}

	/**
	 * The Languages list with a notice code and the language it names.
	 *
	 * @param string $message     Notice code (LanguagesPage::render_admin_notice()).
	 * @param int    $language_id Language named in the notice, or 0.
	 * @return string
	 */
	private static function languages_url( string $message, int $language_id = 0 ): string {
		return self::list_url( 'perflocale-languages', [ 'message' => $message ] + ( $language_id > 0 ? [ 'language_id' => $language_id ] : [] ) );
	}

	/**
	 * A list screen on the page the form was sent from, as core's list actions use wp_get_referer(); the screen clamps it.
	 *
	 * @param string                    $page Screen slug.
	 * @param array<string, int|string> $args Query args.
	 * @return string
	 */
	private static function list_url( string $page, array $args = [] ): string {
		parse_str( (string) wp_parse_url( (string) wp_get_referer(), PHP_URL_QUERY ), $from );

		foreach ( $page === ( $from['page'] ?? '' ) ? [ 'paged', 'stopped_paged' ] : [] as $key ) {
			$number = absint( is_string( $from[ $key ] ?? null ) ? $from[ $key ] : 0 );
			$args  += $number > 1 ? [ $key => $number ] : [];
		}

		return add_query_arg( [ 'page' => $page ] + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Turn a language off or on, then back to the list (no return). Off keeps every translation; the default is refused.
	 * Repeating it changes nothing: a language already in that state writes nothing.
	 *
	 * @param bool $on      True to turn on.
	 * @param int  $lang_id Language ID.
	 * @return void
	 */
	private function toggle_language( bool $on, int $lang_id ): void {
		if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! PostGate::is_post() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=perflocale-languages' ), 303 );
			exit;
		}

		PostGate::require_body_nonce( $on ? 'language_on' : 'language_off', $lang_id );

		$repo     = \PerfLocale\Plugin::get_instance()->lang_repo();
		$language = $repo->find( $lang_id );

		// A failed or empty read changes nothing.
		if ( ! $language ) {
			wp_safe_redirect( self::languages_url( 'toggle_failed', $lang_id ) );
			exit;
		}

		if ( $on !== ! empty( $language->is_active ) ) {
			$slug   = isset( $language->slug ) && is_string( $language->slug ) ? $language->slug : '';
			$locale = isset( $language->locale ) && is_string( $language->locale ) ? $language->locale : '';
			// Turning on takes the language's root paths, as the edit form's activation does.
			$dup = $on ? self::code_clash( $slug, $locale ) : '';

			if ( '' !== $dup ) {
				wp_safe_redirect( self::list_url( 'perflocale-languages', [ 'message' => 'slug_used_by_content', 'dup' => rawurlencode( $dup ) ] ) );
				exit;
			}

			// update() refuses deactivating the default under its write: the one refusal, also for a default set since the read.
			if ( ! $repo->update( $lang_id, [ 'is_active' => $on ? 1 : 0 ] ) ) {
				$why = \PerfLocale\Database\Repository\LanguageWrites::refused();
				wp_safe_redirect( self::languages_url( 'default_inactive' === $why ? 'default_refused' : 'toggle_failed', $lang_id ) );
				exit;
			}
		}

		wp_safe_redirect( self::languages_url( $on ? 'turned_on' : 'turned_off', $lang_id ) );
		exit;
	}

	/**
	 * The first root path an active language with this slug and locale would take from a published root post, or ''.
	 *
	 * @param string             $slug   Language slug.
	 * @param string             $locale Locale.
	 * @param array<int, string> $except Paths it holds already.
	 * @return string
	 */
	private static function code_clash( string $slug, string $locale, array $except = [] ): string {
		$paths = array_values( array_diff( self::paths_of( $slug, $locale ), $except ) );

		return \PerfLocale\Translation\LanguageCodeSlugs::clash( $paths, \PerfLocale\Plugin::get_instance()->settings() )[0];
	}

	/**
	 * The settings that decide the root paths languages take; the settings save notice compares them.
	 *
	 * @return array<int, mixed>
	 */
	private function url_shape(): array {
		return [ $this->settings->get_url_mode(), $this->settings->get( 'translatable_post_types' ), $this->settings->get( 'url_prefix_type' ), $this->settings->get( 'hide_default_prefix' ) ];
	}

	/**
	 * Store the posted network MT cap (MtBudget); only a super admin may; as printed keeps the stored one. The caller checked
	 * the nonce and manage_options.
	 *
	 * @return bool False when a posted value was refused (not a whole number).
	 */
	private static function save_network_mt_cap(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The settings save verified the nonce.
		if ( ! isset( $_POST['mt_network_char_limit'] ) || ! is_multisite() || ! is_super_admin() || Pages\SettingsPage::unchanged( 'mt_network_char_limit' ) ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
		$raw = is_string( $_POST['mt_network_char_limit'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['mt_network_char_limit'] ) ) ) : '';

		if ( 1 !== preg_match( '/^[0-9]{1,12}$/D', $raw ) ) {
			return false;
		}

		update_network_option( null, \PerfLocale\MachineTranslation\MtBudget::NETWORK_LIMIT_OPTION, (int) $raw );

		return true;
	}

	/**
	 * Why the settings save stored nothing, for the screen's notice: busy, or OptionWriter's reason for the settings row.
	 *
	 * @return string 'busy', 'database', 'changed', 'unchanged', or '' when unknown.
	 */
	private static function settings_save_failure(): string {
		if ( \PerfLocale\Settings::last_update_was_busy() ) {
			return 'busy';
		}

		return \PerfLocale\Database\OptionWriter::last_failure( 'perflocale_settings' )['reason'] ?? '';
	}

	/**
	 * The notice of a finished inline WPML import: [ type, message ]; a warning when a line needs attention.
	 *
	 * @param array<string, mixed> $r Import result.
	 * @return array{0: string, 1: string}
	 */
	private static function wpml_import_notice( array $r ): array {
		$msg = sprintf(
			/* translators: %1$d: number of posts imported, %2$d: number of terms imported, %3$d: number of strings imported */
			__( 'WPML import complete. %1$d posts, %2$d terms, %3$d strings imported.', 'perflocale' ),
			(int) ( $r['posts'] ?? 0 ),
			(int) ( $r['terms'] ?? 0 ),
			(int) ( $r['strings'] ?? 0 )
		);

		if ( ! empty( $r['errors'] ) ) {
			$msg .= ' ' . sprintf(
				/* translators: %d: number of errors */
				__( '%d errors occurred.', 'perflocale' ),
				count( $r['errors'] )
			);
		}

		$skipped_lines = \PerfLocale\Migration\WpmlImporter::skipped_lines( $r );

		if ( $skipped_lines !== [] ) {
			$msg .= ' ' . implode( ' ', $skipped_lines );
		}

		$strings_sanitized = $r['strings_sanitized'] ?? 0;
		$msg              .= self::sanitized_import_note( is_int( $strings_sanitized ) ? $strings_sanitized : 0 );
		$strings_rejected  = $r['strings_rejected'] ?? 0;
		$rejected_note     = \PerfLocale\Migration\WpmlImporter::rejected_strings_note( is_int( $strings_rejected ) ? $strings_rejected : 0 );

		if ( $rejected_note !== '' ) {
			$msg .= ' ' . $rejected_note;
		}

		$clashes = array_merge( \PerfLocale\Migration\MigrationRunner::protection_lines( $r ), \PerfLocale\Migration\MigrationRunner::clash_lines( $r ) );

		return [ [] !== $clashes ? 'warning' : 'success', implode( ' ', array_merge( [ $msg ], $clashes ) ) ];
	}

	/**
	 * The WPML import notice's sentence (with a leading space) when the untrusted-user filters changed stored string
	 * translations; '' for 0. As the JSON import's.
	 *
	 * @param int $count Rows the filters changed.
	 * @return string
	 */
	private static function sanitized_import_note( int $count ): string {
		if ( $count <= 0 ) {
			return '';
		}

		return ' ' . sprintf(
			/* translators: %d: number of imported rows (string translations, languages, translated slugs) the filters changed */
			_n(
				'%d imported item was cleaned before it was saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other values may be reformatted the way the PerfLocale screens save them).',
				'%d imported items were cleaned before they were saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other values may be reformatted the way the PerfLocale screens save them).',
				$count,
				'perflocale'
			),
			$count
		);
	}

	/**
	 * Import an uploaded PO file at the uploading user's trust level: without `unfiltered_html` the Strings screen's
	 * markup rules apply (Strings\UntrustedTranslation::clean()). Decided here, so WP-CLI is unaffected.
	 *
	 * @internal
	 *
	 * @param string     $path      Readable PO file.
	 * @param string     $lang      Target language slug.
	 * @param bool       $replace   Replace mode, as PoSync::import_from_file().
	 * @param bool       $plan      Only count what a Replace deletes, as there.
	 * @param array|null $confirmed What the user confirmed, as there; a Replace without it changes nothing.
	 * @phpstan-param array{unlisted: int, links: int, domains: list<string>, language: int}|null $confirmed
	 * @return array{
	 *     imported:int,
	 *     skipped:int,
	 *     errors:array<int,string>,
	 *     inserted:int,
	 *     updated:int,
	 *     unchanged:int,
	 *     no_translation:int,
	 *     fuzzy_skipped:int,
	 *     total_entries:int,
	 *     sanitized:int,
	 *     sanitized_empty:int,
	 *     unlisted?:int,
	 *     links?:int,
	 *     domains?:list<string>,
	 *     language?:int,
	 *     note?:string,
	 *     kept_forms?:string,
	 * } PoSync::import_from_file() result.
	 */
	public static function import_po_upload( string $path, string $lang, bool $replace, bool $plan = false, ?array $confirmed = null ): array {
		$sanitize = current_user_can( 'unfiltered_html' )
			? null
			: [ \PerfLocale\Strings\UntrustedTranslation::class, 'clean' ];

		return \PerfLocale\Admin\PoSync::import_from_file( $path, $lang, $replace, $sanitize, \PerfLocale\Strings\Domains::restricted_for_current_user(), $plan, $confirmed );
	}

	/**
	 * A staged Replace import the current user confirmed on this site: its file and choices; null when none or expired.
	 *
	 * @param string $pending Confirm page token.
	 * @return array{path: string, same_ids: bool, addon_choices: list<string>|null}|null
	 */
	public static function import_replace_pending( string $pending ): ?array {
		$staged = 1 === preg_match( '/^[a-f0-9]{32}$/', $pending ) ? get_transient( self::IMPORT_REPLACE . $pending ) : false;

		if ( ! is_array( $staged ) || ( $staged['user'] ?? 0 ) !== get_current_user_id() || ( $staged['blog'] ?? 0 ) !== get_current_blog_id()
			|| ! is_string( $staged['path'] ?? null ) || ! is_file( $staged['path'] ) ) {
			return null;
		}

		$choices = $staged['addon_choices'] ?? null;

		return [
			'path'          => $staged['path'],
			'same_ids'      => ! empty( $staged['same_ids'] ),
			'addon_choices' => is_array( $choices ) ? array_values( array_filter( $choices, 'is_string' ) ) : null,
		];
	}

	/**
	 * Stage a Replace import for its confirm page: its token, or '' when it could not be stored (the file is then deleted).
	 *
	 * @param string            $path          Staged file.
	 * @param bool              $same_ids      The file's site is a copy of this one.
	 * @param list<string>|null $addon_choices Add-on data to import.
	 * @return string
	 */
	private static function stage_replace( string $path, bool $same_ids, ?array $addon_choices ): string {
		$pending = bin2hex( random_bytes( 16 ) );
		$stored  = set_transient(
			self::IMPORT_REPLACE . $pending,
			[
				'user'          => get_current_user_id(),
				'blog'          => get_current_blog_id(),
				'path'          => $path,
				'same_ids'      => $same_ids,
				'addon_choices' => $addon_choices,
			],
			HOUR_IN_SECONDS
		);

		if ( true !== $stored ) {
			self::discard_staged( $path );

			return '';
		}

		return $pending;
	}

	/**
	 * Take a staged Replace import once: under its lock, read again, and only a delete that removed it makes the claimant.
	 *
	 * A busy lock, a gone entry or a failed delete is someone else's claim: the caller touches nothing.
	 *
	 * @param string $pending Confirm page token.
	 * @return array{path: string, same_ids: bool, addon_choices: list<string>|null}|null
	 */
	private static function import_replace_claim( string $pending ): ?array {
		$lock = self::IMPORT_REPLACE . $pending;

		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $pending ) || ! \PerfLocale\Concurrency\Lock::acquire( $lock, 30 ) ) {
			return null;
		}

		try {
			$staged = self::import_replace_pending( $pending );

			return null !== $staged && true === delete_transient( self::IMPORT_REPLACE . $pending ) ? $staged : null;
		} finally {
			\PerfLocale\Concurrency\Lock::release( $lock );
		}
	}

	/**
	 * The current user's staged Replace PO import on this site under $token: its file, language and what it deletes
	 * (PoSync::import_from_file()); null when none.
	 *
	 * @param string $token Confirm page token.
	 * @return array{path: string, lang: string, unlisted: int, links: int, domains: list<string>, language: int}|null
	 */
	public static function po_replace_pending( string $token ): ?array {
		$staged = 1 === preg_match( '/^[a-f0-9]{32}$/', $token ) ? get_transient( self::PO_REPLACE . get_current_user_id() ) : false;
		$dir    = \PerfLocale\Helper::uploads_temp_dir();

		if ( ! is_array( $staged ) || ! is_string( $staged['token'] ?? null ) || ! hash_equals( $staged['token'], $token )
			|| ( $staged['blog'] ?? 0 ) !== get_current_blog_id() || ! is_string( $staged['lang'] ?? null ) || '' === $staged['lang']
			|| ! is_int( $staged['unlisted'] ?? null ) || ! is_int( $staged['links'] ?? null ) || ! is_array( $staged['domains'] ?? null )
			|| ! is_int( $staged['language'] ?? null )
			|| ! is_string( $staged['path'] ?? null ) || '' === $dir || dirname( $staged['path'] ) !== $dir
			|| 1 !== preg_match( self::PO_REPLACE_NAME, basename( $staged['path'] ) ) || ! is_file( $staged['path'] ) ) {
			return null;
		}

		return [
			'path'     => $staged['path'],
			'lang'     => $staged['lang'],
			'unlisted' => $staged['unlisted'],
			'links'    => $staged['links'],
			'domains'  => array_values( array_filter( $staged['domains'], 'is_string' ) ),
			'language' => $staged['language'],
		];
	}

	/**
	 * Stage a copy of a .po for its Replace confirm page: its token, or '' when it could not be stored (nothing left behind).
	 *
	 * One per user: a newer staging deletes the older file, so staged files never pile up.
	 *
	 * @param string $tmp_path PHP's upload, or a claimed staged file.
	 * @param string $lang     Language slug.
	 * @param array  $goes     What the Replace deletes, as the page shows.
	 * @phpstan-param array{unlisted: int, links: int, domains: list<string>, language: int} $goes
	 * @return string
	 */
	private static function stage_po_replace( string $tmp_path, string $lang, array $goes ): string {
		$dir = \PerfLocale\Helper::uploads_temp_dir();

		if ( '' === $dir || ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		\PerfLocale\Helper::harden_directory( $dir );

		$path = $dir . '/po-replace-' . bin2hex( random_bytes( 16 ) ) . '.po';
		$data = file_get_contents( $tmp_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's upload, size-checked by the caller.
		$dest = false === $data ? false : \PerfLocale\Util\OwnerOnlyFile::create( $path );

		if ( false === $dest ) {
			return '';
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with create().
		$written = strlen( (string) $data ) === fwrite( $dest, (string) $data );
		$written = fclose( $dest ) && $written;
		// phpcs:enable

		if ( ! $written ) {
			wp_delete_file( $path );

			return '';
		}

		\PerfLocale\Background\Jobs\DataImportJob::arm_cleanup( $path, self::REPLACE_CLEANUP_DELAY );

		$key = self::PO_REPLACE . get_current_user_id();

		if ( ! \PerfLocale\Concurrency\Lock::acquire( $key, 30 ) ) {
			self::discard_staged( $path );

			return '';
		}

		try {
			$old   = self::po_replace_pending( \PerfLocale\Util\Scalar::str( ( (array) get_transient( $key ) )['token'] ?? '' ) );
			$token = bin2hex( random_bytes( 16 ) );
			$saved = set_transient(
				$key,
				[
					'token'    => $token,
					'blog'     => get_current_blog_id(),
					'path'     => $path,
					'lang'     => $lang,
					'unlisted' => $goes['unlisted'],
					'links'    => $goes['links'],
					'domains'  => $goes['domains'],
					'language' => $goes['language'],
				],
				HOUR_IN_SECONDS
			);

			if ( true !== $saved ) {
				self::discard_staged( $path );

				return '';
			}

			if ( null !== $old ) {
				self::discard_staged( $old['path'] );
			}

			return $token;
		} finally {
			\PerfLocale\Concurrency\Lock::release( $key );
		}
	}

	/**
	 * Take the current user's staged Replace PO import once, under its lock: only a delete that removed it claims.
	 *
	 * @param string $token Confirm page token.
	 * @return array{path: string, lang: string, unlisted: int, links: int, domains: list<string>, language: int}|null
	 */
	private static function po_replace_claim( string $token ): ?array {
		$key = self::PO_REPLACE . get_current_user_id();

		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) || ! \PerfLocale\Concurrency\Lock::acquire( $key, 30 ) ) {
			return null;
		}

		try {
			$staged = self::po_replace_pending( $token );

			return null !== $staged && true === delete_transient( $key ) ? $staged : null;
		} finally {
			\PerfLocale\Concurrency\Lock::release( $key );
		}
	}

	/**
	 * Delete a staged import file this request owns, its safety-net event and its upload's quota slot.
	 *
	 * @param string $path Staged file.
	 * @return void
	 */
	private static function discard_staged( string $path ): void {
		wp_delete_file( $path );
		\PerfLocale\Background\Jobs\DataImportJob::disarm_cleanup( $path );
		ImportUpload::release_path( $path );
	}

	/**
	 * End a refused backup request: the string-domain text when only that is missing, else the plain refusal.
	 *
	 * @param string $core Core capability: export or import.
	 * @return never
	 */
	private static function backup_refused( string $core ): never {
		$why = BackupAccess::domain_refusal( $core );

		wp_die( esc_html( '' !== $why ? $why : __( 'Insufficient permissions.', 'perflocale' ) ), '', [ 'response' => 403 ] );
	}

	/**
	 * The notice when a staged Replace import is no longer there to take.
	 *
	 * @internal
	 * @return string
	 */
	public static function replace_gone_message(): string {
		return __( 'This import was already started or canceled, or it has expired. Choose the file and import it again.', 'perflocale' );
	}

	/**
	 * Run a staged import (inline or queued) and redirect with its outcome.
	 *
	 * @param string            $persisted_path Staged file.
	 * @param bool              $replace        Replace mode.
	 * @param bool              $same_ids       The file's site is a copy of this one.
	 * @param list<string>|null $addon_choices  Add-on data to import (null: all the file has).
	 * @param string            $redirect_url   The Export & Import tab.
	 * @return never
	 */
	private static function dispatch_import( string $persisted_path, bool $replace, bool $same_ids, ?array $addon_choices, string $redirect_url ): never {
		// Through Dispatcher: inline below the threshold (counts on the redirect), else a job (estimated from file size).
		$import_job  = new \PerfLocale\Background\Jobs\DataImportJob();
		$import_args = [
			'file_path'         => $persisted_path,
			'replace'           => $replace,
			'allow_foreign_ids' => $same_ids,
			'addon_choices'     => $addon_choices,
		];
		$refused     = \PerfLocale\Background\WebLimit::refusal( $import_job, $import_args, 'wp perflocale import <file>' );

		if ( '' !== $refused ) {
			wp_delete_file( $persisted_path );
			\PerfLocale\Background\Jobs\DataImportJob::disarm_cleanup( $persisted_path );
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
			exit;
		}

		// A queued import is created under the staging lock after one more live-import check; an inline run holds the
		// import lock instead, for longer than the staging lock lives.
		$settings = \PerfLocale\Plugin::get_instance()->get( 'settings' );
		$dispatch = static fn(): array => \PerfLocale\Background\Dispatcher::dispatch( $import_job, $import_args );
		$result   = $settings instanceof \PerfLocale\Settings && $import_job->should_run_async( $import_args, $settings )
			? \PerfLocale\Admin\ImportUpload::dispatch_alone( $dispatch )
			: $dispatch();

		if ( $result['mode'] === 'async' ) {
			wp_safe_redirect( add_query_arg( 'perflocale_notice', 'import_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
			exit;
		}

		$r = is_array( $result['result'] ?? null ) ? $result['result'] : [];

		// Inline run done: delete the file and its safety-net event. A job row that names the file keeps both, for Retry.
		if ( empty( $result['unconfirmed'] ) ) {
			if ( file_exists( $persisted_path ) ) {
				wp_delete_file( $persisted_path );
			}
			\PerfLocale\Background\Jobs\DataImportJob::disarm_cleanup( $persisted_path );
		}

		// Every outcome but async lands here; a thrown inline run, `denied` and `error` report only `error`, with no result,
		// which must not end at the success notice. After the file cleanup, as on success.
		if ( ! empty( $result['error'] ) ) {
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', (string) $result['error'] ) );
			exit;
		}

		// Said whether or not errors were reported: the rows were stored.
		$sanitized_note = '';

		if ( (int) ( $r['sanitized'] ?? 0 ) > 0 ) {
			$sanitized_note = ' ' . sprintf(
				/* translators: %d: number of imported rows (string translations, languages, translated slugs) the filters changed */
				_n(
					'%d imported item was cleaned before it was saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other values may be reformatted the way the PerfLocale screens save them).',
					'%d imported items were cleaned before they were saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other values may be reformatted the way the PerfLocale screens save them).',
					(int) $r['sanitized'],
					'perflocale'
				),
				(int) $r['sanitized']
			);
		}

		// A merge import leaves the file's configuration unapplied; the importer's notice says so and points to Replace.
		$not_applied_note = isset( $r['notice'] ) && is_string( $r['notice'] ) && '' !== $r['notice'] ? ' ' . $r['notice'] : '';

		// A provider address the settings update refused is named too.
		if ( isset( $r['address_notice'] ) && is_string( $r['address_notice'] ) && '' !== $r['address_notice'] ) {
			$not_applied_note .= ' ' . $r['address_notice'];
		}

		// What the import left out, kept or changed on purpose, one sentence each.
		foreach ( (array) ( $r['notes'] ?? [] ) as $note ) {
			if ( is_string( $note ) && '' !== $note ) {
				$not_applied_note .= ' ' . $note;
			}
		}

		// rawurlencode(): translated text that may carry the file's own error text; a raw `&`, `#` or `+` would cut it.
		if ( ! empty( $r['errors'] ) ) {
			// A merge that wrote rows and hit errors says how far it got (the notice shows three errors); a refused file only
			// says why.
			$errors   = Typed::strs( $r['errors'] );
			$imported = Typed::int( $r['imported'] ?? 0 );
			$skipped  = Typed::int( $r['skipped'] ?? 0 );
			$counts   = $imported + $skipped > 0
				? sprintf(
					/* translators: 1: number of errors, 2: imported count, 3: skipped count */
					_n( 'Import finished with %1$d error (%2$d items imported, %3$d skipped):', 'Import finished with %1$d errors (%2$d items imported, %3$d skipped):', count( $errors ), 'perflocale' ),
					count( $errors ),
					$imported,
					$skipped
				) . ' '
				: '';
			$msg = $counts . implode( '; ', array_slice( $errors, 0, 3 ) ) . $sanitized_note . $not_applied_note;
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $msg ) );
		} else {
			/* translators: %1$d: imported count, %2$d: skipped count */
			$msg = sprintf( __( 'Import complete. %1$d items imported, %2$d skipped.', 'perflocale' ), (int) ( $r['imported'] ?? 0 ), (int) ( $r['skipped'] ?? 0 ) ) . $sanitized_note . $not_applied_note;
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'success', $msg ) );
		}

		exit;
	}

	/**
	 * The add-on data choices a form posted that this site declares (DataExporter::addon_groups() keys, plus the
	 * shared `addon_data` with `$with_shared`). The form also posts `<field>_shown`; without it the answer is null
	 * (every choice).
	 *
	 * @param string $field       POST field (a checkbox list).
	 * @param bool   $with_shared Whether the shared Add-on data choice is one of them.
	 * @return list<string>|null
	 */
	private static function posted_addon_choices( string $field, bool $with_shared ): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Called by the export and import handlers after their nonce checks.
		if ( empty( $_POST[ $field . '_shown' ] ) ) {
			return null;
		}

		$posted = isset( $_POST[ $field ] ) ? Typed::strs( map_deep( wp_unslash( (array) $_POST[ $field ] ), 'sanitize_text_field' ) ) : [];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$allowed = array_keys( \PerfLocale\Admin\DataExporter::addon_groups() );

		if ( $with_shared ) {
			$allowed[] = 'addon_data';
		}

		// Exact allowed keys only: nothing posted reaches the exporter or importer unchecked.
		return array_values( array_intersect( $posted, $allowed ) );
	}

	/**
	 * Why an admin-started migration did not run ('' when it ran): `error` for an exception (another import holds the
	 * lock), `blocked` with reasons first in `errors`. Nothing was written either way.
	 *
	 * @param array<string, mixed> $dispatched Dispatcher::dispatch() result.
	 * @return string
	 */
	private static function migration_refusal( array $dispatched ): string {
		if ( ! empty( $dispatched['error'] ) ) {
			return wp_specialchars_decode( (string) $dispatched['error'], ENT_QUOTES );
		}

		$r = (array) ( $dispatched['result'] ?? [] );

		if ( empty( $r['blocked'] ) ) {
			return '';
		}

		return implode( ' ', array_slice( array_map( 'strval', (array) ( $r['errors'] ?? [] ) ), 0, 2 ) );
	}

	/**
	 * Handle the export, import and migration actions.
	 *
	 * @return void
	 */
	public function process_export_import(): void {
		// Route guard; capability and nonce per action below, capability first.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['perflocale_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action       = sanitize_key( wp_unslash( $_POST['perflocale_action'] ) );
		$redirect_url = admin_url( 'admin.php?page=perflocale-settings&tab=export-import' );

		// Export.
		if ( $action === 'export' ) {
			// Core's export capability with the backup's own (BackupAccess), as the background export and the download.
			if ( ! BackupAccess::may_export() ) {
				self::backup_refused( 'export' );
			}

			if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_export_data' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			$sections = isset( $_POST['export_sections'] )
				? array_map( 'sanitize_key', wp_unslash( (array) $_POST['export_sections'] ) )
				: [];

			// The ticked add-on groups this site declares; null (every group) for a post not from such a form.
			$groups = self::posted_addon_choices( 'export_addon_groups', false );

			// Sync or async decided here, not by Dispatcher::dispatch(): the sync path sends the download from this request;
			// the async path goes through Dispatcher so JobState records it.
			$plugin   = \PerfLocale\Plugin::get_instance();
			$settings = $plugin->get( 'settings' );
			$job      = new \PerfLocale\Background\Jobs\DataExportJob();
			$job_args = [
				'sections'     => $sections,
				'addon_groups' => $groups,
				'path'         => '',
			];

			$refused = \PerfLocale\Background\WebLimit::refusal( $job, $job_args, 'wp perflocale export <file>' );

			if ( '' !== $refused ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			if ( $job->should_run_async( $job_args, $settings ) ) {
				$result = \PerfLocale\Background\Dispatcher::dispatch( $job, $job_args, async_only: true );

				if ( $result['mode'] === 'async' ) {
					wp_safe_redirect( add_query_arg( 'perflocale_notice', 'export_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
					exit;
				}

				// Never also inline: an unconfirmed job may be queued, and busy or a veto must not be bypassed.
				$error = isset( $result['error'] ) && '' !== $result['error']
					? $result['error']
					: __( 'The export could not be queued. Check the Jobs list, then try again.', 'perflocale' );
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $error ) );
				exit;
			}

			$exporter = new \PerfLocale\Admin\DataExporter();
			$exporter->download( $sections, $groups ); // Dies after sending the file.
		}

		// Import.
		if ( $action === 'import' ) {
			// As the upload and the job: before anything is staged.
			if ( ! BackupAccess::may_import() ) {
				self::backup_refused( 'import' );
			}

			if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_import_data' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			// A file sent in pieces (ImportUpload): the form carries the token, the assembled copy is staged; taking it ends the
			// upload and frees its quota place.
			$upload_token   = isset( $_POST['perflocale_import_upload'] ) && is_string( $_POST['perflocale_import_upload'] ) ? sanitize_text_field( wp_unslash( $_POST['perflocale_import_upload'] ) ) : '';
			$claim_refused  = '';
			$persisted_path = '' !== $upload_token ? \PerfLocale\Admin\ImportUpload::claim( $upload_token, $claim_refused ) : '';

			if ( '' !== $claim_refused ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $claim_refused ) );
				exit;
			}

			if ( null === $persisted_path ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', \PerfLocale\Admin\ImportUpload::busy_message() ) );
				exit;
			}

			if ( '' !== $upload_token && '' === $persisted_path ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'The file was not uploaded completely, or the upload has expired. Choose the file and import it again.', 'perflocale' ) ) );
				exit;
			}

			if ( '' === $persisted_path ) {
				// PHP's `error` slot is the only record of why there is no tmp_name: read it before the emptiness check, or a file
				// refused as too big would be "No file uploaded".
				$upload_error = isset( $_FILES['perflocale_import_file']['error'] ) && is_scalar( $_FILES['perflocale_import_file']['error'] )
					? (int) $_FILES['perflocale_import_file']['error']
					: UPLOAD_ERR_NO_FILE;

				if ( UPLOAD_ERR_OK !== $upload_error ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', AdminController::upload_error_message( $upload_error ) ) );
					exit;
				}

				if ( empty( $_FILES['perflocale_import_file']['tmp_name'] ) ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'No file uploaded.', 'perflocale' ) ) );
					exit;
				}

				// tmp_name is a server path: is_uploaded_file() is the check, sanitize_text_field() could break it.
				$tmp_path = $_FILES['perflocale_import_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

				if ( ! is_uploaded_file( $tmp_path ) ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Invalid file upload.', 'perflocale' ) ) );
					exit;
				}

				// Size check before staging (PHP's own measurement), against import_max_bytes() as the form shows it.
				$max_import_bytes = AdminController::import_max_bytes();
				$upload_size      = isset( $_FILES['perflocale_import_file']['size'] )
					? (int) $_FILES['perflocale_import_file']['size']
					: 0;

				if ( $upload_size <= 0 || $upload_size > max( 1024 * 1024, $max_import_bytes ) ) {
					wp_safe_redirect(
						ImportNotice::url(
							$redirect_url,
							'error',
							sprintf(
								/* translators: %s: maximum allowed import file size, e.g. "50 MB" */
								__( 'Import file exceeds the maximum allowed size (%s).', 'perflocale' ),
								size_format( $max_import_bytes )
							)
						)
					);
					exit;
				}

				// Copy PHP's temp upload into uploads/perflocale/temp/ in chunks (Plugin Check refuses move_uploaded_file(), rename()
				// and copy()), so a later background run still finds it.
				$temp_dir = \PerfLocale\Helper::uploads_temp_dir();

				if ( $temp_dir === '' || ! wp_mkdir_p( $temp_dir ) ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Could not create temporary upload directory.', 'perflocale' ) ) );
					exit;
				}

				\PerfLocale\Helper::harden_directory( $temp_dir );

				$token          = wp_generate_password( 16, false );
				$persisted_path = $temp_dir . '/import-' . $token . '.json';
				$dest           = false;

				$stage_refused = \PerfLocale\Admin\ImportUpload::stage_within_quota(
					$upload_size,
					static function () use ( $persisted_path, $upload_size, &$dest ): bool {
						$dest = \PerfLocale\Admin\ImportUpload::open_reserved( $persisted_path, $upload_size );

						return false !== $dest;
					}
				);

				if ( '' !== $stage_refused ) {
					if ( $dest ) {
						fclose( $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing handle.
						wp_delete_file( $persisted_path );
					}
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $stage_refused ) );
					exit;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Reading a fresh PHP upload tmp file; WP_Filesystem cannot reach php_uploaded_file area; @ suppresses open-failure warning handled by the truthiness check below.
				$source = @fopen( $tmp_path, 'rb' );

				if ( ! $source || ! $dest ) {
					if ( $source ) {
						fclose( $source ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing handle.
					if ( $dest ) {
						fclose( $dest ); }   // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing handle.
					wp_delete_file( $persisted_path );
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Could not stage uploaded file.', 'perflocale' ) ) );
					exit;
				}

				// Every read and write checked: a full disk would leave a truncated copy reported as invalid JSON.
				$staged = true;
				$copied = 0;

				while ( ! feof( $source ) ) {
					$chunk = fread( $source, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Chunked copy of fresh PHP upload tmp file.
					if ( $chunk === false ) {
						$staged = false;
						break;
					}
					if ( strlen( $chunk ) !== fwrite( $dest, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Chunked write into wp-content/uploads scratch dir.
						$staged = false;
						break;
					}
					$copied += strlen( $chunk );
				}
				fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing handle.
				$staged = fclose( $dest ) && $staged && $copied === $upload_size; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing handle.
				wp_delete_file( $tmp_path );

				if ( ! $staged ) {
					wp_delete_file( $persisted_path );
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Could not stage the uploaded file: the server could not write a full copy of it (the disk may be full). Nothing was imported.', 'perflocale' ) ) );
					exit;
				}

				if ( ! file_exists( $persisted_path ) || filesize( $persisted_path ) === 0 ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Staged upload is empty.', 'perflocale' ) ) );
					exit;
				}
			}

			$replace = ( sanitize_key( $_POST['perflocale_import_mode'] ?? 'merge' ) === 'replace' );

			// Safety-net cleanup through the importer's own hook; a staged Replace is released soon after its token expires.
			\PerfLocale\Background\Jobs\DataImportJob::arm_cleanup( $persisted_path, $replace ? self::REPLACE_CLEANUP_DELAY : DAY_IN_SECONDS );

			// The "this site is a copy of the source" checkbox (same post and term ids); in the job args so an async run keeps it.
			$same_ids = ! empty( $_POST['perflocale_import_same_ids'] );

			// The add-on data to import (shared and per group); null (all the file has) for a post not from such a form.
			$addon_choices = self::posted_addon_choices( 'perflocale_import_addon', true );

			// Replace clears this site's rows: it runs only from its confirm page; the file stays staged until then.
			if ( $replace ) {
				$pending = self::stage_replace( $persisted_path, $same_ids, $addon_choices );

				if ( '' === $pending ) {
					wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', __( 'Could not stage uploaded file.', 'perflocale' ) ) );
					exit;
				}

				wp_safe_redirect( Pages\ConfirmPage::url( 'import_replace', [ 'upload' => $pending ] ), 303 );
				exit;
			}

			self::dispatch_import( $persisted_path, false, $same_ids, $addon_choices, $redirect_url );
		}

		// The Replace import its confirm page posts: one use of the staged file.
		if ( $action === 'import_replace' ) {
			$pending = isset( $_POST['perflocale_import_pending'] ) && is_string( $_POST['perflocale_import_pending'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_import_pending'] ) ) : '';
			$can     = BackupAccess::may_import() && null !== self::import_replace_pending( $pending );

			PostGate::require_post( 'import_replace', [ 'upload' => $pending ], $can );

			$staged = self::import_replace_claim( $pending );

			if ( null === $staged ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', self::replace_gone_message() ) );
				exit;
			}

			// The import (or a Retry of its job) reads the file: the normal safety net from here.
			\PerfLocale\Background\Jobs\DataImportJob::disarm_cleanup( $staged['path'] );
			\PerfLocale\Background\Jobs\DataImportJob::arm_cleanup( $staged['path'], DAY_IN_SECONDS );

			self::dispatch_import( $staged['path'], true, $staged['same_ids'], $staged['addon_choices'], $redirect_url );
		}

		// Cancel on the Replace confirm page: the claimant deletes the staged file.
		if ( $action === 'import_replace_cancel' ) {
			$pending = isset( $_POST['perflocale_import_pending'] ) && is_string( $_POST['perflocale_import_pending'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_import_pending'] ) ) : '';
			$can     = BackupAccess::may_import() && null !== self::import_replace_pending( $pending );

			PostGate::require_post( 'import_replace_cancel', [ 'upload' => $pending ], $can );

			$staged = self::import_replace_claim( $pending );

			if ( null === $staged ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', self::replace_gone_message() ) );
				exit;
			}

			self::discard_staged( $staged['path'] );
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'success', __( 'The import was canceled and its file deleted.', 'perflocale' ) ) );
			exit;
		}

		// Migrate from WPML.
		if ( $action === 'migrate_wpml' ) {
			// Site-wide and hard to undo: only the confirm page's POST runs it.
			PostGate::require_post( 'migrate_wpml', [], current_user_can( 'manage_options' ) );

			// Through Dispatcher: small sites inline (results at once), large ones as a job on the Jobs screen.
			$migration = new \PerfLocale\Background\Jobs\WpmlMigrationJob();
			$refused   = \PerfLocale\Background\WebLimit::refusal( $migration, [], 'wp perflocale migrate wpml' );

			if ( '' !== $refused ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			$result = \PerfLocale\Background\Dispatcher::dispatch( $migration, [] );

			if ( $result['mode'] === 'async' ) {
				$last_progress = (int) ( $result['updated_at'] ?? 0 );

				if ( ! empty( $result['duplicate'] ) && ( $result['status'] ?? '' ) === 'running' ) {
					$queued_msg = sprintf(
						/* translators: %s: time since the import last reported progress, e.g. "3 mins" */
						__( 'A WPML import is already running (last progress %s ago); no second import was started. Track its progress under PerfLocale → Jobs.', 'perflocale' ),
						human_time_diff( $last_progress > 0 ? $last_progress : time() )
					);
				} elseif ( ! empty( $result['duplicate'] ) ) {
					$queued_msg = __( 'A WPML import is already queued; no second import was started. Track its progress under PerfLocale → Jobs.', 'perflocale' );
				} elseif ( ! empty( $result['replaced'] ) ) {
					$queued_msg = __( 'The previous WPML import stopped without finishing and was marked failed. A new WPML import was queued. Track its progress under PerfLocale → Jobs.', 'perflocale' );
				} else {
					$queued_msg = __( 'WPML migration queued. Track progress under PerfLocale → Jobs.', 'perflocale' );
				}

				// The Jobs page shows this one-shot notice (same transient as the string scan's).
				set_transient( 'perflocale_scan_queued_notice_' . get_current_user_id(), (string) $queued_msg, 60 );
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-jobs' ) );
				exit;
			}

			$refused = self::migration_refusal( $result );

			if ( $refused !== '' ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			[ $type, $message ] = self::wpml_import_notice( $result['result'] ?? [] );

			wp_safe_redirect( ImportNotice::url( $redirect_url, $type, $message ) );
			exit;
		}

		// Migrate from Polylang.
		if ( $action === 'migrate_polylang' ) {
			// Site-wide and hard to undo: only the confirm page's POST runs it.
			PostGate::require_post( 'migrate_polylang', [], current_user_can( 'manage_options' ) );

			$migration = new \PerfLocale\Background\Jobs\PolylangMigrationJob();
			$refused   = \PerfLocale\Background\WebLimit::refusal( $migration, [], 'wp perflocale migrate polylang' );

			if ( '' !== $refused ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			$result = \PerfLocale\Background\Dispatcher::dispatch( $migration, [] );

			if ( $result['mode'] === 'async' ) {
				wp_safe_redirect( add_query_arg( 'perflocale_notice', 'polylang_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
				exit;
			}

			$refused = self::migration_refusal( $result );

			if ( $refused !== '' ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			$r = $result['result'] ?? [];

			// An unfinished import is reported as the job and CLI report it, with the notice to run it again.
			if ( ! empty( $r['run_failed'] ) ) {
				$reason = $r['first_error'] ?? '';

				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', is_string( $reason ) ? $reason : '' ) );
				exit;
			}

			$msg = sprintf(
				/* translators: %1$d: number of posts imported, %2$d: number of terms imported */
				__( 'Polylang import complete. %1$d posts, %2$d terms imported.', 'perflocale' ),
				(int) ( $r['posts'] ?? 0 ),
				(int) ( $r['terms'] ?? 0 )
			);

			// Failures are counted; the run's notices are shown as they are.
			$errors = (array) ( $r['errors'] ?? [] );

			if ( $errors !== [] ) {
				$msg .= ' ' . sprintf(
					/* translators: %d: number of errors */
					_n( '%d error occurred.', '%d errors occurred.', count( $errors ), 'perflocale' ),
					count( $errors )
				);
			}

			$notices = array_filter( (array) ( $r['notices'] ?? [] ), 'is_string' );

			if ( $notices !== [] ) {
				$msg .= ' ' . implode( ' ', $notices );
			}

			// Items read and not imported, and root posts a language prefix takes: an attention notice instead of a plain success.
			$skipped_lines = array_merge( \PerfLocale\Migration\MigrationRunner::skipped_lines( 'polylang', $r ), \PerfLocale\Migration\MigrationRunner::clash_lines( $r ) );

			if ( $skipped_lines !== [] ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'warning', $msg . ' ' . implode( ' ', $skipped_lines ) ) );
				exit;
			}

			// Encoded as the attention notice is: wp_sanitize_redirect() drops an apostrophe.
			wp_safe_redirect( ImportNotice::url( $redirect_url, 'success', $msg ) );
			exit;
		}

		// Migrate from TranslatePress.
		if ( $action === 'migrate_translatepress' ) {
			// Site-wide and hard to undo: only the confirm page's POST runs it.
			PostGate::require_post( 'migrate_translatepress', [], current_user_can( 'manage_options' ) );

			$migration = new \PerfLocale\Background\Jobs\TranslatePressMigrationJob();
			$refused   = \PerfLocale\Background\WebLimit::refusal( $migration, [], 'wp perflocale migrate translatepress' );

			if ( '' !== $refused ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			$result = \PerfLocale\Background\Dispatcher::dispatch( $migration, [] );

			if ( $result['mode'] === 'async' ) {
				wp_safe_redirect( add_query_arg( 'perflocale_notice', 'translatepress_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
				exit;
			}

			$refused = self::migration_refusal( $result );

			if ( $refused !== '' ) {
				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', $refused ) );
				exit;
			}

			$r = $result['result'] ?? [];

			// An unfinished import is reported as the job and CLI report it, with the notice to run it again.
			if ( ! empty( $r['run_failed'] ) ) {
				$reason = $r['first_error'] ?? '';

				wp_safe_redirect( ImportNotice::url( $redirect_url, 'error', trim( implode( ' ', array_merge( [ is_string( $reason ) ? $reason : '' ], \PerfLocale\Migration\MigrationRunner::skipped_lines( 'translatepress', $r ) ) ) ) ) );
				exit;
			}

			$msg = sprintf(
				/* translators: %1$d: number of posts imported, %2$d: number of strings imported, %3$d: number of slugs imported */
				__( 'TranslatePress import complete. %1$d posts, %2$d strings, %3$d slugs imported.', 'perflocale' ),
				(int) ( $r['posts'] ?? 0 ),
				(int) ( $r['strings'] ?? 0 ),
				(int) ( $r['slugs'] ?? 0 )
			);

			if ( ! empty( $r['errors'] ) ) {
				$msg .= ' ' . sprintf(
					/* translators: %d: number of errors */
					__( '%d errors occurred.', 'perflocale' ),
					count( $r['errors'] )
				);
			}

			$clashes = array_merge( \PerfLocale\Migration\MigrationRunner::skipped_lines( 'translatepress', $r ), \PerfLocale\Migration\MigrationRunner::clash_lines( $r ) );

			wp_safe_redirect( ImportNotice::url( $redirect_url, [] !== $clashes ? 'warning' : 'success', implode( ' ', array_merge( [ $msg ], $clashes ) ) ) );
			exit;
		}
	}

	/**
	 * Process the language forms early, before output.
	 *
	 * @return void
	 */
	public function process_language_forms(): void {
		// Route guard; capability and nonce per branch below, capability first.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'perflocale-languages' ) {
			return;
		}

		// Set as Default: only the confirm page's POST, its nonce bound to the language; any other method goes to that page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['action'] ) && $_GET['action'] === 'set_default' && isset( $_GET['language_id'] ) ) {
			$lang_id = absint( $_GET['language_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies next; nothing acts before.

			PostGate::require_post( 'set_default', [ 'language_id' => $lang_id ], current_user_can( 'perflocale_manage_languages' ) );

			$plugin = \PerfLocale\Plugin::get_instance();
			$cache  = $plugin->get( 'cache' );
			$repo   = new \PerfLocale\Database\Repository\LanguageRepository( $cache );

			$new_lang = $repo->find( $lang_id );

			// The default already: nothing to change, and the front page and rules are left alone.
			if ( $new_lang && ! empty( $new_lang->is_default ) ) {
				wp_safe_redirect( self::languages_url( 'already_default', $lang_id ) );
				exit;
			}

			// set_default() refuses a missing or inactive target (an inactive default would resolve to null everywhere):
			// everything below runs only when the promotion landed.
			if ( ! $new_lang || ! $repo->set_default( $lang_id ) ) {
				wp_safe_redirect( self::languages_url( 'default_change_failed' ) );
				exit;
			}

			// The front page follows to the new default's version.
			$this->swap_front_page_to_language( $new_lang );

			// URL prefixes change with the default: flush rewrite rules.
			update_option( 'perflocale_flush_rules', 1, true );

			// Expires the language cookie of this browser on this host only: no response reaches other hosts' or visitors' cookies.
			if ( ! headers_sent() ) {
				setcookie(
					'perflocale_lang',
					'',
					[
						'expires'  => time() - 3600,
						'path'     => COOKIEPATH,
						'domain'   => COOKIE_DOMAIN,
						'secure'   => is_ssl(),
						'httponly' => true,
						'samesite' => 'Lax',
					]
				);
			}

			wp_safe_redirect( self::languages_url( 'default_changed' ) );
			exit;
		}

		// Delete: only the preview's form POST (LanguagesPage::render_delete_preview()), its nonce bound to the language.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['action'] ) && $_POST['action'] === 'confirm-delete' && isset( $_POST['language_id'] ) ) {
			$lang_id = absint( $_POST['language_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The target of the nonce PostGate verifies below; nothing acts before.

			if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
				wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			PostGate::require_body_nonce( 'delete_language', $lang_id );

			$plugin   = \PerfLocale\Plugin::get_instance();
			$cache    = $plugin->get( 'cache' );
			$repo     = new \PerfLocale\Database\Repository\LanguageRepository( $cache );
			$language = $repo->find( $lang_id );

			// The default is refused by name, as core refuses its default category (edit-tags.php).
			if ( $language && ! empty( $language->is_default ) ) {
				wp_safe_redirect( self::languages_url( 'default_refused', $lang_id ) );
				exit;
			}

			// delete() returns false after its ROLLBACK and that is reported; a missing language is refused with a message too.
			$deletable = (bool) $language;

			// A language with posts is refused (LanguageRepository::delete_blockers()), checked again here since content can be
			// added after the preview; a failed count refuses too.
			$blockers = $deletable ? $repo->delete_blockers( $lang_id ) : null;

			if ( $deletable && is_array( $blockers ) && $blockers['posts'] !== [] ) {
				wp_safe_redirect( self::languages_url( 'delete_blocked', $lang_id ) );
				exit;
			}

			$deleted = ( $deletable && is_array( $blockers ) )
				? $repo->delete( $lang_id )
				: false;
			// Refused while it has URL bases data a table without transactions could not release with it, or not confirmed.
			$why     = ! $deleted && $deletable && is_array( $blockers ) ? \PerfLocale\Database\Repository\LanguageWrites::refused() : '';
			$message = [
				'delete_data'    => 'delete_url_bases',
				'delete_default' => 'default_refused',
				'delete_unknown' => 'delete_unknown',
			][ $why ] ?? 'delete_failed';

			wp_safe_redirect( self::languages_url( $deleted ? 'deleted' : $message ) );
			exit;
		}

		// Turn off / Turn on: a POST from the list or the delete screen, its nonce bound to the operation and the language.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$toggle = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; toggle_language() verifies the nonce.
		if ( ( 'language_off' === $toggle || 'language_on' === $toggle ) && isset( $_POST['language_id'] ) ) {
			$this->toggle_language( 'language_on' === $toggle, absint( is_scalar( $_POST['language_id'] ) ? $_POST['language_id'] : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The target of the nonce toggle_language() verifies.
		}

		// Add or edit via POST.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Route guard; the nonce is verified below.
		if ( empty( $_POST['perflocale_language_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// Bound to this site, the operation and the language, so one site's form saves nothing on another.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The target of the nonce PostGate verifies next; nothing acts before.
		$bound = 'edit' === $_POST['perflocale_language_action'] ? [ 'edit_language', absint( is_scalar( $_POST['language_id'] ?? 0 ) ? $_POST['language_id'] ?? 0 : 0 ) ] : [ 'add_language' ];
		PostGate::require_body_nonce( ...$bound );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$data = [
			'slug'           => isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '',
			'locale'         => isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '',
			'name'           => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'native_name'    => isset( $_POST['native_name'] ) ? sanitize_text_field( wp_unslash( $_POST['native_name'] ) ) : '',
			'flag'           => isset( $_POST['flag'] ) ? sanitize_text_field( wp_unslash( $_POST['flag'] ) ) : '',
			// The form's rtl/ltr when given, else derived from the locale (as REST and CLI), so RTL works without the preset JS.
			'text_direction' => ( isset( $_POST['text_direction'] ) && in_array( $_POST['text_direction'], [ 'rtl', 'ltr' ], true ) )
				? sanitize_key( wp_unslash( $_POST['text_direction'] ) )
				: \PerfLocale\Helper::default_text_direction( isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '' ),
			'date_format'    => isset( $_POST['date_format'] ) ? sanitize_text_field( wp_unslash( $_POST['date_format'] ) ) : '',
			'time_format'    => isset( $_POST['time_format'] ) ? sanitize_text_field( wp_unslash( $_POST['time_format'] ) ) : '',
			'is_active'      => isset( $_POST['is_active'] ) ? 1 : 0,
		];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$plugin      = \PerfLocale\Plugin::get_instance();
		$cache       = $plugin->get( 'cache' );
		$repo        = new \PerfLocale\Database\Repository\LanguageRepository( $cache );
		$action_type = sanitize_text_field( wp_unslash( $_POST['perflocale_language_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.

		if ( $action_type === 'add' ) {
			// LanguageSlugInput: normalized, or refused with the typed fields kept (no return).
			$data['slug'] = $this->form_slug( 'add', 0, '', $data['locale'], $repo );

			if ( '' === $data['name'] || '' === $data['native_name'] ) {
				self::refuse_language_form( 'add', 0, 'no_name', __( 'Enter the English name and the native name. Nothing was saved.', 'perflocale' ) );
			}

			if ( ! \PerfLocale\Database\Repository\LanguageWrites::locale_ok( $data['locale'] ) ) {
				self::back_to_language_form( 'add', 0, 'invalid_locale', [ 'dup' => rawurlencode( $data['locale'] ) ] );
			}

			$long = \PerfLocale\Database\Repository\LanguageWrites::too_long( $data );

			if ( '' !== $long ) {
				self::back_to_language_form( 'add', 0, 'too_long', [ 'field' => $long ] );
			}

			if ( self::no_flag( $data['flag'] ) ) {
				self::refuse_language_form( 'add', 0, 'invalid_flag', __( 'There is no flag for this code. Use the two letters of a country, for example "us".', 'perflocale' ) );
			}

			// Locale is UNIQUE: a friendly notice instead of the raw "Duplicate entry" SQL error (the slug was checked above).
			if ( $data['locale'] !== '' && $repo->find_by_locale( $data['locale'] ) ) {
				self::back_to_language_form( 'add', 0, 'duplicate_locale', [ 'dup' => rawurlencode( $data['locale'] ) ] );
			}

			$dup = 1 === $data['is_active'] ? self::code_clash( $data['slug'], $data['locale'] ) : '';

			if ( '' !== $dup ) {
				self::back_to_language_form( 'add', 0, 'slug_used_by_content', [ 'dup' => rawurlencode( $dup ) ] );
			}

			// Ticked rename boxes, `perflocale_rename[old_slug] = new_slug`, unslashed and sanitize_key()'d; empty and no-op
			// pairs dropped (nonce verified above).
			$rename_payload = [];

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified earlier in this branch.
			if ( isset( $_POST['perflocale_rename'] ) && is_array( $_POST['perflocale_rename'] ) ) {
				// wp_unslash() recurses, so one call covers every key and value; each pair is sanitize_key()'d below.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; sanitized per-element via sanitize_key() in the foreach below.
				$rename_raw = wp_unslash( (array) $_POST['perflocale_rename'] );

				foreach ( $rename_raw as $old => $new ) {
					$old_clean = sanitize_key( (string) $old );

					if ( $old_clean === '' || ! is_string( $new ) || '' === trim( $new ) ) {
						continue;
					}

					$new_clean = self::rename_slug_of( $old_clean, $new, $repo );

					if ( $old_clean === $new_clean ) {
						continue;
					}

					$rename_payload[ $old_clean ] = $new_clean;
				}
			}

			// The new language and each rename need a slug of their own: refused before the first rename.
			$wanted = [ $data['slug'], ...array_values( $rename_payload ) ];

			foreach ( array_keys( array_diff( array_count_values( $wanted ), [ 1 ] ) ) as $twice ) {
				/* translators: %s: a language slug. */
				self::refuse_language_form( 'add', 0, 'slug_refused', sprintf( __( 'Two languages would get the slug %s, so nothing was saved. Each language needs its own slug.', 'perflocale' ), (string) $twice ) );
			}

			// A renamed active language takes its new prefix's root path, as an added one does: refused before any write.
			foreach ( $rename_payload as $old_slug => $new_slug ) {
				$candidate = $repo->find_by_slug( $old_slug );
				$locale    = is_object( $candidate ) && is_string( $candidate->locale ?? null ) ? $candidate->locale : '';
				$dup       = $candidate && ! empty( $candidate->is_active ) ? self::code_clash( $new_slug, $locale, self::paths_of( $old_slug, $locale ) ) : '';

				if ( '' !== $dup ) {
					self::back_to_language_form( 'add', 0, 'slug_used_by_content', [ 'dup' => rawurlencode( $dup ) ] );
				}
			}

			$renamed_count = 0;

			foreach ( $rename_payload as $old_slug => $new_slug ) {
				$candidate = $repo->find_by_slug( $old_slug );

				if ( ! $candidate ) {
					continue;
				}

				if ( $repo->rename_slug( (int) $candidate->id, $new_slug ) ) {
					++$renamed_count;
					// Said with every outcome of the add, also when it then fails.
					/* translators: 1: the old language slug, 2: the new language slug. */
					UserNotice::queue( 'success', __( 'The slug %1$s was changed to %2$s.', 'perflocale' ), [ $old_slug, $new_slug ] );
				} elseif ( '' !== \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
					self::back_to_language_form( 'add', 0, 'rename_refused', [ 'reason' => \PerfLocale\Database\Repository\LanguageWrites::refused(), 'dup' => rawurlencode( $new_slug ) ] );
				}
			}

			// New languages go to the end of the list: the column default 0 would sort them first.
			global $wpdb;
			$lt = $wpdb->prefix . 'perflocale_languages';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $lt is `$wpdb->prefix . 'perflocale_languages'`, plugin-controlled, never user input.
			$max_sort           = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COALESCE(MAX(sort_order), 0) FROM %i',
					$lt
				)
			);
			$data['sort_order'] = $max_sort + 1;

			$result = $repo->insert( $data );

			if ( $result !== false ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'page'    => 'perflocale-languages',
							'message' => $renamed_count > 0 ? 'added_renamed' : 'added',
						] + self::saved_as_args() + UserNotice::args(),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}

			$named = sprintf( '%1$s (%2$s)', $data['name'], $data['slug'] );

			// Not confirmed either way: the list shows what was stored.
			if ( 'add_unknown' === \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
				UserNotice::queue( 'warning', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'add_unknown', $named ) );
				wp_safe_redirect(
					add_query_arg(
						[
							'page'    => 'perflocale-languages',
							'message' => 'add_unknown',
						] + UserNotice::args(),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}

			self::refuse_language_form( 'add', 0, 'add_failed', \PerfLocale\Database\Repository\LanguageWrites::refusal( 'add_failed', $named ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		if ( $action_type === 'edit' && isset( $_POST['language_id'] ) ) {
			$lang_id = absint( $_POST['language_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
			$before  = $repo->find( $lang_id );

			// A failed read never saves: the slug checks need the stored row, and a later read could succeed.
			if ( ! $before ) {
				UserNotice::queue( 'error', __( 'The language could not be read, so nothing was saved. Reload the Languages list and try again.', 'perflocale' ) );
				wp_safe_redirect( add_query_arg( [ 'page' => 'perflocale-languages' ] + UserNotice::args(), admin_url( 'admin.php' ) ) );
				exit;
			}

			$old          = $before->slug ?? null;
			$old          = is_string( $old ) ? $old : '';
			$locale       = $before->locale ?? null;
			$locale       = is_string( $locale ) ? $locale : '';

			// Active is written only when it was changed in this form: an older form never undoes another tab's change. The
			// default language's form has no choice to send.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
			if ( ! isset( $_POST['was_active'] ) || ( '1' === $_POST['was_active'] ) === ( 1 === $data['is_active'] ) ) {
				unset( $data['is_active'] );
			}

			$active = $data['is_active'] ?? ( empty( $before->is_active ) ? 0 : 1 );

			// The other fields alike; one changed here and somewhere else is refused.
			$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.

			if ( LanguageFormKeep::conflicts( $post, $before ) ) {
				self::refuse_language_form( 'edit', $lang_id, 'changed', __( 'This language was changed somewhere else at the same time, so nothing was saved. Check it and try again.', 'perflocale' ) );
			}

			$same           = LanguageFormKeep::untouched( $post );
			$data['locale'] = isset( $same['locale'] ) ? $locale : $data['locale'];
			$data['slug']   = isset( $same['slug'] ) ? $old : $this->form_slug( 'edit', $lang_id, $old, '' !== $data['locale'] ? $data['locale'] : $locale, $repo );
			$code           = '' !== $data['slug'] ? $data['slug'] : $old;

			if ( ( ! isset( $same['name'] ) && '' === $data['name'] ) || ( ! isset( $same['native_name'] ) && '' === $data['native_name'] ) ) {
				self::refuse_language_form( 'edit', $lang_id, 'no_name', __( 'Enter the English name and the native name. Nothing was saved.', 'perflocale' ) );
			}

			// Off and the default at once: refused before anything is written, as set_default() would after it.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
			if ( 0 === $active && ! empty( $_POST['is_default'] ) && empty( $before->is_default ) ) {
				self::back_to_language_form( 'edit', $lang_id, 'default_change_failed' );
			}

			// A changed locale must have the locale shape; an unchanged legacy one keeps saving the other columns.
			if ( $data['locale'] !== $locale && ! \PerfLocale\Database\Repository\LanguageWrites::locale_ok( $data['locale'] ) ) {
				self::back_to_language_form( 'edit', $lang_id, 'invalid_locale', [ 'dup' => rawurlencode( $data['locale'] ) ] );
			}

			$long = \PerfLocale\Database\Repository\LanguageWrites::too_long( array_diff_key( $data, $same ) );

			if ( '' !== $long ) {
				self::back_to_language_form( 'edit', $lang_id, 'too_long', [ 'field' => $long ] );
			}

			if ( ! isset( $same['flag'] ) && self::no_flag( $data['flag'] ) && $data['flag'] !== ( $before->flag ?? '' ) ) {
				self::refuse_language_form( 'edit', $lang_id, 'invalid_flag', __( 'There is no flag for this code. Use the two letters of a country, for example "us".', 'perflocale' ) );
			}

			// An activation takes the language's root paths; a new code or locale its new ones.
			$dup = 1 === $active ? self::code_clash( $code, '' !== $data['locale'] ? $data['locale'] : $locale, empty( $before->is_active ) ? [] : self::paths_of( $old, $locale ) ) : '';

			if ( '' !== $dup ) {
				self::back_to_language_form( 'edit', $lang_id, 'slug_used_by_content', [ 'dup' => rawurlencode( $dup ) ] );
			}

			// The add branch's duplicate check, excluding this row: otherwise update() fails with a raw SQL error and the
			// default side effects would still run.
			if ( $data['slug'] !== '' ) {
				$slug_match = $repo->find_by_slug( $data['slug'] );

				if ( $slug_match && (int) $slug_match->id !== $lang_id ) {
					self::refuse_language_form( 'edit', $lang_id, 'duplicate_slug', \PerfLocale\Database\Repository\LanguageSlugInput::duplicate_text( $data['slug'], \PerfLocale\Admin\LanguageLabel::get( $slug_match ) ) );
				}
			}

			if ( $data['locale'] !== '' ) {
				$locale_match = $repo->find_by_locale( $data['locale'] );

				if ( $locale_match && (int) $locale_match->id !== $lang_id ) {
					self::back_to_language_form( 'edit', $lang_id, 'duplicate_locale', [ 'dup' => rawurlencode( $data['locale'] ) ] );
				}
			}

			$result = $repo->update( $lang_id, array_diff_key( $data, $same ) );

			if ( $result !== false ) {
				// "Default language" ticked: saved first, then the same question the list's button asks.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
				$ask = ! empty( $_POST['is_default'] ) && empty( $before->is_default ) ? [ 'action' => 'default', 'language_id' => $lang_id ] : [];

				wp_safe_redirect( self::list_url( 'perflocale-languages', $ask + [ 'message' => 'updated' ] + self::saved_as_args() ) );
				exit;
			}

			// A slug change not done: refused before its row write, or not confirmed after it (refused() says which).
			if ( '' !== \PerfLocale\Database\Repository\LanguageWrites::refused() ) {
				self::back_to_language_form( 'edit', $lang_id, 'rename_refused', [ 'reason' => \PerfLocale\Database\Repository\LanguageWrites::refused(), 'dup' => rawurlencode( $data['slug'] ) ] );
			}

			// update() refuses a slug routing cannot express before writing anything (the other changes go with it): name it,
			// as the duplicate checks do.
			self::refuse_language_form( 'edit', $lang_id, 'invalid_slug', \PerfLocale\Database\Repository\LanguageSlugInput::refusal( $data['locale'] ) );
		}
	}

	/**
	 * Process the Strings grid's inline translation saves.
	 *
	 * @return void
	 */
	public function process_string_translations(): void {
		if ( empty( $_POST['perflocale_save_string_translations'] ) ) {
			return;
		}

		// The form's nonce action marks a page that sends the record of what it showed (it cannot be dropped like a field);
		// the old action is a page rendered before the record existed, and its nonce expires within a day.
		if ( ! current_user_can( 'perflocale_manage_translations' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		$nonce    = sanitize_key( $_POST['_wpnonce'] ?? '' );
		$recorded = (bool) wp_verify_nonce( $nonce, \PerfLocale\Admin\Pages\StringsPage::SAVE_NONCE );

		if ( ! $recorded && ! wp_verify_nonce( $nonce, 'perflocale_string_translations' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// wp_kses_post, not sanitize_textarea_field(): originals carry markup (`<a href="%s">`, entities), which that
		// would strip with the placeholder inside, and %xx; kses keeps post-safe markup and drops <script> and on*.
		// Stored with "\n", as gettext: a browser posts CRLF.
		$clean        = static fn( $text ): string => \PerfLocale\Admin\Pages\StringsPage::line_ends( wp_kses_post( Typed::str( $text ) ) );
		$translations = isset( $_POST['perflocale_str_trans'] ) ? map_deep( wp_unslash( $_POST['perflocale_str_trans'] ), $clean ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! is_array( $translations ) ) {
			return;
		}

		// Extra plural forms 2..N, [string_id][lang_id] = [form2, ...], with the same markup handling.
		$extra_forms_post = isset( $_POST['perflocale_str_extra'] ) ? map_deep( wp_unslash( $_POST['perflocale_str_extra'] ), $clean ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$extra_forms_post = is_array( $extra_forms_post ) ? $extra_forms_post : [];

		// What each cell showed at render (StringsPage::render_shown_field()); null on a page rendered before the field
		// existed: then every posted cell is compared with the stored value only.
		$shown = isset( $_POST['perflocale_str_shown'] ) && is_string( $_POST['perflocale_str_shown'] ) ? json_decode( wp_unslash( $_POST['perflocale_str_shown'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decoded, then only compared.
		$shown = is_array( $shown ) ? $shown : null;

		// A current page without a readable record: nothing is written, since edits made by others since could not be told apart.
		if ( $recorded && null === $shown ) {
			wp_safe_redirect(
				add_query_arg(
					self::strings_filters(
						[
							'page'           => 'perflocale-strings',
							'save_unchecked' => 1,
						]
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// The cells as the browser posted them, only hashed or tested for '': kses may rewrite untouched text, which would
		// read as an edit, or remove all of it, which must not read as a clear.
		$raw_trans = isset( $_POST['perflocale_str_trans'] ) ? Typed::arr( wp_unslash( $_POST['perflocale_str_trans'] ) ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only hashed or compared with ''.
		$raw_extra = isset( $_POST['perflocale_str_extra'] ) ? Typed::arr( wp_unslash( $_POST['perflocale_str_extra'] ) ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only hashed or compared with ''.
		$blank     = \PerfLocale\Admin\Pages\StringsPage::cell_fingerprint( '', [], false );
		// Edited cells another writer changed after render: not written, reported as "<string_id>_<lang_id>".
		$stale = [];
		// Cells whose typed text kses removed entirely: not written (never a clear), reported as "<string_id>_<lang_id>".
		$emptied = [];
		// Edited cells whose value would make the theme's sprintf() throw: not written, reported likewise with the first reason.
		$format_refused = [];
		$format_why     = '';

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$links_table   = \PerfLocale\Database\Schema::table( 'translation_links' );
		$strings_table = \PerfLocale\Database\Schema::table( 'strings' );
		$groups_table  = \PerfLocale\Database\Schema::table( 'translation_groups' );
		$plugin        = \PerfLocale\Plugin::get_instance();
		$cache         = $plugin->get( 'cache' );
		$group_repo    = new \PerfLocale\Database\Repository\TranslationGroupRepository( $cache );

		$saved   = 0;
		$deleted = 0;
		// Cells whose write could not be attempted (group INSERT or link upsert failed), reported on the redirect.
		$link_failures = 0;
		// Cells the database could not compare byte for byte (table and connection character sets differ).
		$mismatch = 0;
		// Edited cells whose string row was deleted (since render, or by a fold before the write with no single survivor).
		$gone = 0;
		// Edited cells whose plural forms cannot be encoded as JSON (non-UTF-8 blog without mbstring).
		$unencodable = 0;

		// Every string's group_id in one query (also dedups repeated ids); a string of a domain the user may not see
		// (perflocale/strings/domain_capability) is skipped and counted.
		$string_ids = array_values( array_filter( array_map( 'absint', array_keys( $translations ) ) ) );
		$group_map  = [];
		$tuples     = [];
		$seen       = [];
		$listed     = false;
		$restricted = 0;

		if ( ! empty( $string_ids ) ) {
			$rows   = $wpdb instanceof \wpdb ? self::save_rows( $wpdb, $strings_table, $string_ids ) : null;
			$listed = null !== $rows;

			foreach ( $rows ?? [] as $row ) {
				$id          = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'id' ) );
				$domain      = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'domain' ) );
				$seen[ $id ] = true;

				if ( \PerfLocale\Strings\Domains::is_restricted( $domain ) ) {
					++$restricted;
					continue;
				}

				$group_map[ $id ] = \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'group_id' ) );
				// Finds the survivor when an identity fold deletes this row before the write (StringCellWrite::save_live()).
				$tuples[ $id ] = [ $domain, \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'context' ) ), \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'original' ) ) ];
			}
		}

		// Stored translations in one query, [string_id][language_id]: the grid posts every cell, so unchanged cells are
		// skipped (no write, no needs_update reset, no kses normalisation of untouched text).
		$current_map       = [];
		$current_extra_map = [];

		if ( ! empty( $string_ids ) ) {
			$st_table     = \PerfLocale\Database\Schema::table( 'string_translations' );
			$placeholders = implode( ',', array_fill( 0, count( $string_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$current_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT string_id, language_id, translation, extra_forms FROM %i WHERE string_id IN ({$placeholders})",
					array_merge( [ $st_table ], $string_ids )
				)
			);

			foreach ( (array) $current_rows as $row ) {
				$current_map[ (int) $row->string_id ][ (int) $row->language_id ]       = (string) $row->translation;
				$current_extra_map[ (int) $row->string_id ][ (int) $row->language_id ] = null === $row->extra_forms ? null : (string) $row->extra_forms;
			}
		}

		// Without unfiltered_html no raw `"` the original lacks (L-9224 stopgap; remove with MUST #10, L-9225).
		if ( ! \PerfLocale\Strings\UntrustedTranslation::trusted() ) {
			foreach ( $translations as $string_id => $lang_translations ) {
				foreach ( [ &$translations, &$extra_forms_post ] as &$posted ) {
					$texts = $posted[ $string_id ] ?? null;

					if ( ! is_array( $texts ) ) {
						continue;
					}

					foreach ( $texts as $lang_id => $value ) {
						$texts[ $lang_id ] = map_deep( $value, static fn( $text ) => is_string( $text ) ? \PerfLocale\Strings\UntrustedTranslation::quotes( $text, $tuples[ absint( $string_id ) ][2] ?? '', absint( $lang_id ) ) : $text );
					}

					$posted[ $string_id ] = $texts;
				}
				unset( $posted );
			}
		}

		// Languages written or deleted, to scope the cache flush and file regeneration.
		$touched_lang_ids = [];
		foreach ( $translations as $string_id => $lang_translations ) {
			$string_id = absint( $string_id );

			if ( ! is_array( $lang_translations ) ) {
				continue;
			}

			// A restricted string (counted above), or no list read: skipped.
			if ( ! isset( $group_map[ $string_id ] ) && ( isset( $seen[ $string_id ] ) || ! $listed ) ) {
				continue;
			}

			// Null: no `strings` row (deleted since render); its edited cells are reported below, never written.
			$group_id = $group_map[ $string_id ] ?? null;

			// group_id can be 0, gone, or a post or term group's; links under any of them would orphan or repoint that group,
			// and skipping would lose the typed text without a message. So the group is healed at the first write below. An
			// unread type heals nothing: the string's written cells fail.
			$fits         = null === $group_id ? true : $group_repo->is_string_group( $group_id );
			$needs_group  = true !== $fits;
			$unread_group = null === $fits;

			foreach ( $lang_translations as $lang_id => $value ) {
				$lang_id = absint( $lang_id );
				// Already unslashed and sanitized by map_deep() above: another wp_unslash() would eat real backslashes.
				$value = (string) $value;

				$over_mt   = false;
				$raw_text  = Typed::str( Typed::arr( $raw_trans[ $string_id ] ?? null )[ $lang_id ] ?? '' );
				$raw_forms = Typed::strs( Typed::arr( $raw_extra[ $string_id ] ?? null )[ $lang_id ] ?? null );
				$row_extra = $extra_forms_post[ $string_id ][ $lang_id ] ?? null;

				if ( null !== $shown ) {
					$key        = $string_id . '_' . $lang_id;
					$was        = is_string( $shown[ $key ] ?? null ) ? $shown[ $key ] : $blank;
					$posted_now = \PerfLocale\Admin\Pages\StringsPage::cell_fingerprint( $raw_text, $raw_forms, false );

					// Untouched by the person: never written, so a stale form cannot clear or revert what others saved since.
					if ( $posted_now === $was ) {
						continue;
					}

					// As the grid would show the stored row now (StringsPage::preload_translation_texts() skips empty ones).
					$stored_text  = $current_map[ $string_id ][ $lang_id ] ?? '';
					$stored_forms = '' === $stored_text ? [] : array_slice( Typed::strs( json_decode( (string) ( $current_extra_map[ $string_id ][ $lang_id ] ?? '' ), true ) ), 0, count( $raw_forms ) );
					$stored_now   = \PerfLocale\Admin\Pages\StringsPage::cell_fingerprint( $stored_text, $stored_forms, true );

					// Already as posted (a resubmitted form, or another save of the same text): nothing to write or report.
					if ( $stored_now === $posted_now ) {
						continue;
					}

					// Changed since the page was rendered: the person's edit replaces only a machine translation; another
					// writer's change is reported.
					$over_mt = $stored_now !== $was;
				}

				// Only a field submitted empty clears; text kses removed entirely is refused, so stored text stays (rule 23).
				if ( self::kses_emptied( $value, $raw_text, $row_extra, $raw_forms ) ) {
					$emptied[] = $string_id . '_' . $lang_id;
					continue;
				}

				if ( null === $group_id ) {
					$gone += '' === $value ? 0 : 1;
					continue;
				}

				$read_text  = $current_map[ $string_id ][ $lang_id ] ?? null;
				$read_forms = $current_extra_map[ $string_id ][ $lang_id ] ?? null;
				$cell       = $string_id . '_' . $lang_id;

				// Posted forms in canonical form, checked before any branch writes: unencodable forms refuse the whole cell, a
				// clear included (blank forms are null, so a deliberate clear still runs).
				$posted_extra_json = null;

				if ( is_array( $row_extra ) ) {
					$posted_extra_json = \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( Typed::strs( $row_extra ) );

					if ( false === $posted_extra_json ) {
						++$unencodable;
						continue;
					}
				}

				// Without a string group no link can say the stored value is a machine translation.
				if ( $needs_group && $over_mt && ! $unread_group ) {
					$stale[] = $cell;
					continue;
				}

				if ( $value === '' ) {
					if ( $needs_group ) {
						// Value only: the unusable group_id may be a live post or term group's, so its links stay.
						$outcome = null === $read_text ? 'none' : ( $unread_group ? false : \PerfLocale\Strings\StringCellWrite::clear( $string_id, $lang_id, $read_text, is_array( $row_extra ) ? $read_forms : false ) );
						$outcome = match ( $outcome ) {
							1       => 'saved',
							0       => 'stale',
							false   => 'failed',
							default => 'none',
						};
					} else {
						$outcome = \PerfLocale\Strings\StringCellWrite::remove( $group_repo, $group_id, $string_id, $lang_id, $read_text, is_array( $row_extra ) ? $read_forms : false, $over_mt );
					}

					if ( 'saved' === $outcome ) {
						++$deleted;
						$touched_lang_ids[ $lang_id ] = true;
					} elseif ( 'stale' === $outcome ) {
						$stale[] = $cell;
					} elseif ( 'mismatch' === $outcome ) {
						++$mismatch;
					} elseif ( 'failed' === $outcome ) {
						++$link_failures;
					}

					continue;
				}

				$text_change = $read_text !== $value;

				// Only the forms the grid shows for this language come from the post; stored forms past them stay.
				$posted_extra_json = null;

				if ( is_array( $row_extra ) ) {
					/** @var \PerfLocale\Database\Repository\LanguageRepository $langs */
					$langs             = $plugin->get( 'lang_repo' );
					$lang              = $langs->find( $lang_id );
					$posted_extra_json = null === $lang ? false : self::grid_forms( $row_extra, $read_forms, \PerfLocale\Admin\Pages\StringsPage::extra_form_count( (object) [ 'context' => $tuples[ $string_id ][1] ?? '' ], $lang ) );

					// No language to count its forms, or stored forms that are not a list: nothing is written.
					if ( false === $posted_extra_json ) {
						++$link_failures;
						continue;
					}
				}

				// Touched when the text or the stored plural forms differ (compared in canonical form), so unchanged forms are no edit.
				$extra_change = is_array( $row_extra ) && $posted_extra_json !== $read_forms;

				// Untouched cell: left alone, or the write would reset a needs_update the source tracker set and re-run wp_kses.
				if ( ! $text_change && ! $extra_change && ! $over_mt ) {
					continue;
				}

				// Last, on the forms as stored (L-8970): one the theme's sprintf() would throw on fatals every page printing it.
				require_once __DIR__ . '/../Strings/Placeholders.php';
				$why = isset( $tuples[ $string_id ] )
					? \PerfLocale\Strings\Placeholders::row_refusal( $tuples[ $string_id ][0], $tuples[ $string_id ][1], $tuples[ $string_id ][2], array_merge( [ $value ], Typed::strs( json_decode( (string) $posted_extra_json, true ) ) ), $lang_id, $string_id )
					: 'original';

				if ( '' !== $why ) {
					$format_refused[] = $cell;
					$format_why       = '' === $format_why ? $why : $format_why;
					continue;
				}

				// Mint a string group and point the string at it first (repair_orphaned_translations() step 2's statements), so
				// the value is written once, with its link; only the first written cell pays.
				if ( $needs_group ) {
					if ( $unread_group || ! $wpdb instanceof \wpdb ) {
						++$link_failures;
						continue 2;
					}

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$minted = (bool) $wpdb->insert(
						$groups_table,
						[ 'type' => \PerfLocale\Enum\ObjectType::String->value ],
						[ '%s' ]
					);

					if ( ! $minted ) {
						++$link_failures;
						continue 2;
					}

					$minted_id = (int) $wpdb->insert_id;
					$taken     = $minted_id > 0 ? \PerfLocale\Database\Repository\StringGroupAssigner::repoint( $wpdb, $string_id, $group_id, $minted_id ) : 0;

					// Moved only while it still named the group read; a repair another writer made first is used.
					if ( 0 === $taken ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reclaiming the group just created, by primary key.
						$wpdb->delete( $groups_table, [ 'id' => $minted_id ], [ '%d' ] );
						++$link_failures;
						continue 2;
					}

					$group_id    = $taken;
					$needs_group = false;
				}

				// Forms go with the text, so another writer's forms never stay next to it.
				$forms   = is_array( $row_extra ) ? $posted_extra_json : false;
				// Written to $to_id: the string, or the survivor of its tuple when a fold deleted the row since the read.
				[ $outcome, $to_id, $to_group ] = \PerfLocale\Strings\StringCellWrite::save_live( $group_repo, $group_id, $string_id, $lang_id, $read_text, $read_forms, $value, $forms, $over_mt, $tuples[ $string_id ] ?? [ '', '', '' ] );

				// A missing link is created (upsert_link() reaps this string's row under a dead group).
				if ( 'unlinked' === $outcome && false !== $group_repo->upsert_link( $to_group, $to_id, $lang_id, 'translated', \PerfLocale\Enum\SourceType::Manual ) ) {
					$outcome = 'saved';
				}

				if ( 'gone' === $outcome ) {
					++$gone;
					continue;
				}

				if ( 'stale' === $outcome ) {
					$stale[] = $to_id . '_' . $lang_id;
					continue;
				}

				if ( 'mismatch' === $outcome ) {
					++$mismatch;
					continue;
				}

				if ( 'unlinked' === $outcome ) {
					// No link for the text: put the row back as read (while it is still the person's).
					$back = null === $read_text
						? \PerfLocale\Strings\StringCellWrite::clear( $to_id, $lang_id, $value, $forms )
						: \PerfLocale\Strings\StringCellWrite::write( $to_id, $lang_id, $value, false === $forms ? null : $forms, $read_text, false === $forms ? false : $read_forms );

					// A value left stored is flushed like a saved one, so caches and files match the table.
					if ( 1 !== $back ) {
						$touched_lang_ids[ $lang_id ] = true;
					}

					$outcome = 'failed';
				}

				if ( 'failed' === $outcome ) {
					++$link_failures;
					continue;
				}

				++$saved;

				if ( 'same' !== $outcome ) {
					$touched_lang_ids[ $lang_id ] = true;
				}
			}
		}

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Flush the string cache and regenerate files, also for a delete-only save, or removed translations stay served.
		if ( [] !== $touched_lang_ids && $cache instanceof \PerfLocale\Cache\CacheManager ) {
			$lang_repo = new \PerfLocale\Database\Repository\LanguageRepository( $cache );
			$all_langs = $lang_repo->get_active();

			foreach ( $all_langs as $lang ) {
				$cache->delete( "all_str3_translations_{$lang->id}", 'perflocale_strings' );
			}

			require_once __DIR__ . '/../Cache/CacheDiagnostics.php';
			\PerfLocale\Cache\CacheDiagnostics::forget_map_sizes( $cache, array_column( $all_langs, 'id' ) );

			// Files mode: regenerate only the touched languages. The all-language cache delete above stays broad: an add-on's
			// gettext bridge depends on it.
			if ( $this->settings->get( 'string_translation_mode' ) === 'files' ) {
				$generator = new \PerfLocale\Strings\TranslationFileGenerator( $cache );
				$generator->generate_all( array_keys( $touched_lang_ids ) );
			}

			/**
			 * Fires after the Strings screen saved string translations, so add-ons deriving state from the string tables can
			 * refresh it.
			 *
			 * @hook perflocale/strings/changed
			 *
			 * @param string $origin What changed the strings ('admin_save').
			 */
			do_action( 'perflocale/strings/changed', 'admin_save' );
		}

		// Back with the count.
		$redirect_args = [
			'page'  => 'perflocale-strings',
			'saved' => $saved,
		];

		if ( $link_failures > 0 ) {
			$redirect_args['save_failed'] = $link_failures;
		}

		if ( [] !== $stale ) {
			$redirect_args['save_stale']   = implode( ',', array_slice( $stale, 0, 10 ) );
			$redirect_args['save_stale_n'] = count( $stale );
		}

		if ( [] !== $emptied ) {
			$redirect_args['save_emptied']   = implode( ',', array_slice( $emptied, 0, 10 ) );
			$redirect_args['save_emptied_n'] = count( $emptied );
		}

		if ( [] !== $format_refused ) {
			$redirect_args['save_format']     = implode( ',', array_slice( $format_refused, 0, 10 ) );
			$redirect_args['save_format_n']   = count( $format_refused );
			$redirect_args['save_format_why'] = $format_why;
		}

		if ( $mismatch > 0 ) {
			$redirect_args['save_mismatch'] = $mismatch;
		}

		if ( $gone > 0 ) {
			$redirect_args['save_gone'] = $gone;
		}

		if ( $unencodable > 0 ) {
			$redirect_args['save_unencodable'] = $unencodable;
		}

		if ( $restricted > 0 ) {
			$redirect_args['restricted'] = $restricted;
		}

		wp_safe_redirect( add_query_arg( self::strings_filters( $redirect_args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The posted strings' rows (id, group_id, domain, context, original) by this SELECT only; null when it did not run
	 * as sent (a cancelled read leaves another query's rows, whose missing domain would read as '').
	 *
	 * @param \wpdb           $wpdb  Database.
	 * @param string          $table The strings table.
	 * @param array<int, int> $ids   String ids.
	 * @return list<object>|null
	 */
	private static function save_rows( \wpdb $wpdb, string $table, array $ids ): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The id list is placeholders only.
		$sql  = $wpdb->prepare( 'SELECT id, group_id, domain, context, original FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( [ $table ], $ids ) );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		return null === $rows ? null : array_map( static fn( array $row ): object => (object) $row, $rows );
	}

	/**
	 * Plural forms 2..N to store for a grid cell: the first $shown posted, every stored form past them byte for byte.
	 *
	 * @param array<mixed> $posted Forms 2..N as posted (after kses).
	 * @param string|null  $stored Stored extra_forms JSON.
	 * @param int          $shown  Forms 2..N the grid shows for the row and language.
	 * @return string|false|null JSON, null for none, false when the stored value is not a list.
	 */
	private static function grid_forms( array $posted, ?string $stored, int $shown ): string|false|null {
		$forms = null === $stored || '' === $stored ? [] : json_decode( $stored, true );

		if ( ! is_array( $forms ) || array_values( $forms ) !== $forms ) { // Not array_is_list(): Plugin Check flags it as WordPress 6.5.
			return false;
		}

		$read = $forms;

		foreach ( array_slice( array_values( $posted ), 0, $shown ) as $i => $form ) {
			$forms[ $i ] = Typed::str( $form );
		}

		// Unchanged forms keep the stored JSON as it is, never re-encoded.
		if ( $forms === $read ) {
			return $stored;
		}

		return \PerfLocale\Database\Repository\StringTranslationRepository::normalize_extra_forms( array_map( 'strval', $forms ) );
	}

	/**
	 * Whether kses removed all of a typed grid field (form 1 or a plural form) that was not submitted empty.
	 *
	 * @param string             $value     Form 1 after kses.
	 * @param string             $raw_text  Form 1 as posted.
	 * @param mixed              $row_extra Plural forms after kses, or null.
	 * @param array<int, string> $raw_forms Plural forms as posted.
	 * @return bool
	 */
	private static function kses_emptied( string $value, string $raw_text, $row_extra, array $raw_forms ): bool {
		if ( '' === $value ) {
			return '' !== \PerfLocale\Admin\Pages\StringsPage::line_ends( $raw_text ); // Form 1 submitted empty clears the whole cell: its plural forms do not matter.
		}

		foreach ( array_values( Typed::arr( $row_extra ) ) as $i => $form ) {
			if ( '' === Typed::str( $form ) && '' !== \PerfLocale\Admin\Pages\StringsPage::line_ends( $raw_forms[ $i ] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Strings save's redirect args plus the filters the form posted, encoded for add_query_arg().
	 *
	 * @param array<string, int|string> $args Redirect args.
	 * @return array<string, int|string>
	 */
	private static function strings_filters( array $args ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The callers verified the nonce.
		// The form posts the search text as `search`.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filter_args() sanitizes each filter.
		$args += array_map( 'rawurlencode', \PerfLocale\Admin\Pages\StringsPage::filter_args( wp_unslash( [ 's' => $_POST['search'] ?? '' ] + $_POST ) ) );

		if ( ! empty( $_POST['paged'] ) ) {
			$args['paged'] = absint( $_POST['paged'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $args;
	}

	/**
	 * Handle the "Translate the entire site" submit (nonce and capability checked by process_translations_bulk()).
	 *
	 * @return void
	 */
	private function process_site_translate(): void {
		if ( ! AdminController::bulk_mt_translate_available() ) {
			wp_safe_redirect( add_query_arg( 'message', 'bulk_mt_unavailable', admin_url( 'admin.php?page=perflocale-translations' ) ) );
			exit;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$site_lang_ids = isset( $_POST['site_lang_ids'] ) && is_array( $_POST['site_lang_ids'] )
			? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['site_lang_ids'] ) ) ) )
			: [];

		$site_post_types = isset( $_POST['site_post_types'] ) && is_array( $_POST['site_post_types'] )
			? array_values( array_filter( array_map( 'sanitize_key', wp_unslash( $_POST['site_post_types'] ) ) ) )
			: [];

		$include_meta = ! empty( $_POST['include_meta'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Only types this site translates may be targeted; anything else posted is dropped.
		$settings_for_types = \PerfLocale\Plugin::get_instance()->get( 'settings' );
		$allowed_types      = $settings_for_types->get_site_translate_post_types();
		$requested_types    = $site_post_types;
		$requested_count    = count( $site_post_types );
		$site_post_types    = array_values( array_intersect( $site_post_types, $allowed_types ) );

		if ( $site_lang_ids === [] || $site_post_types === [] ) {
			// Say why the selection was empty: a configured type whose plugin is off looks like a run with no content.
			$message = 'site_translate_empty';

			// Only the types this request asked for, so the reason points at the right type.
			$dropped = $requested_count > 0
				? array_values( array_intersect( $requested_types, $settings_for_types->get_unregistered_translatable_post_types() ) )
				: [];

			if ( $site_lang_ids !== [] && $dropped !== [] ) {
				$message = 'site_translate_unregistered';
			}

			wp_safe_redirect(
				add_query_arg(
					array_filter(
						[
							'message' => $message,
							'types'           => $message === 'site_translate_unregistered' ? implode( ',', $dropped ) : false,
						]
					),
					admin_url( 'admin.php?page=perflocale-translations' )
				)
			);
			exit;
		}

		$outcome = \PerfLocale\Background\Dispatcher::dispatch(
			new \PerfLocale\Background\Jobs\SiteTranslateJob(),
			[
				'post_types'      => $site_post_types,
				'target_lang_ids' => $site_lang_ids,
				'include_meta'    => $include_meta,
				'after_id'        => 0,
			]
		);

		if ( 'denied' === $outcome['mode'] || 'error' === $outcome['mode'] ) {
			set_transient( 'perflocale_bulk_mt_error_' . get_current_user_id(), (string) ( $outcome['error'] ?? __( 'Dispatch failed.', 'perflocale' ) ), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'message', 'site_translate_denied', admin_url( 'admin.php?page=perflocale-translations' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'perflocale_notice', 'bulk_mt_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
		exit;
	}

	/**
	 * Process the Translations screen's bulk actions: mt_translate (selected posts into a language or all, existing
	 * pairs skipped; inline below the Settings > Performance threshold, else a job), mark_needs_update (the selected
	 * editable posts' links in the target languages). resync_keep (Keep in bulk) is refused: Keep is decided one by one.
	 *
	 * @return void
	 */
	public function process_translations_bulk(): void {
		if ( empty( $_POST['perflocale_translations_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'perflocale_manage_translations' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_translations_bulk' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// Completeness before branching, for site_translate too: the form ends with `perflocale_form_end`, and PHP drops
		// input past max_input_vars in order. Refused only when the marker is missing and the request reached the limit
		// (a caller may simply not send it).
		$max_input_vars = (int) ini_get( 'max_input_vars' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$form_complete  = isset( $_POST['perflocale_form_end'] );

		if ( ! $form_complete && $max_input_vars > 0 ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
			$posted_vars = count( $_POST, COUNT_RECURSIVE );

			if ( $posted_vars >= $max_input_vars ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'page'    => 'perflocale-translations',
							'message' => 'bulk_truncated',
							'limit'   => $max_input_vars,
						],
						admin_url( 'admin.php' )
					)
				);
				exit;
			}
		}

		// "Translate the entire site" posts the same nonce with action=site_translate: the SiteTranslateJob chain, never inline.
		if ( sanitize_key( wp_unslash( $_POST['perflocale_translations_action'] ) ) === 'site_translate' ) {
			$this->process_site_translate();
			return;
		}

		// Content ReSync's "Update translations" dialog: the same nonce, capability and completeness marker, then the
		// estimate step.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is the sanitiser; Scalar::str() only types the value for it.
		if ( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['perflocale_translations_action'] ) ) ) === 'update_translations' ) {
			if ( ! \PerfLocale\Util\ResyncSwitch::on() ) {
				\PerfLocale\Util\ResyncOff::refuse();
			}

			ResyncEntry::translations_dialog();
			return;
		}

		$bulk_action = sanitize_key( wp_unslash( $_POST['bulk_action'] ?? '' ) );
		$bulk_value  = sanitize_text_field( wp_unslash( $_POST['bulk_value'] ?? '' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() applied per-element on the next line.
		$ids_raw = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? wp_unslash( $_POST['ids'] ) : [];
		$ids     = array_values( array_filter( array_map( 'absint', (array) $ids_raw ), fn( $i ) => $i > 0 ) );

		// Keep the filters so the redirect returns to the same view.
		$preserve = [];
		foreach ( [ 'post_type_filter', 'status_filter', 'source_filter', 'source_status', 's', 'perflocale_lang', 'paged', 'orderby', 'order' ] as $arg ) {
			if ( isset( $_POST[ $arg ] ) && $_POST[ $arg ] !== '' ) {
				$preserve[ $arg ] = sanitize_text_field( wp_unslash( (string) $_POST[ $arg ] ) );
			}
		}

		$redirect = function ( string $message, array $extra = [] ) use ( $preserve ): void {
			wp_safe_redirect(
				add_query_arg(
					array_merge(
						$preserve,
						[
							'page'    => 'perflocale-translations',
							'message' => $message,
						],
						$extra
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		};

		if ( empty( $ids ) || $bulk_action === '' ) {
			$redirect( 'bulk_no_selection' );
		}

		$plugin    = \PerfLocale\Plugin::get_instance();
		$cache     = $plugin->get( 'cache' );
		$settings  = $plugin->get( 'settings' );
		$lang_repo = new \PerfLocale\Database\Repository\LanguageRepository( $cache );

		// Target languages: "all" is every active language but the default.
		$default    = $lang_repo->get_default();
		$default_id = $default ? (int) $default->id : 0;
		$active     = $lang_repo->get_active();

		$target_lang_ids = [];

		if ( $bulk_value === 'all' ) {
			foreach ( $active as $l ) {
				if ( (int) $l->id !== $default_id ) {
					$target_lang_ids[] = (int) $l->id;
				}
			}
		} else {
			$resolved = $lang_repo->find_by_slug( sanitize_key( $bulk_value ) );
			if ( $resolved && (int) $resolved->id !== $default_id ) {
				$target_lang_ids[] = (int) $resolved->id;
			}
		}

		if ( empty( $target_lang_ids ) ) {
			$redirect( 'bulk_no_target_language' );
		}

		$lang_by_id = [];
		foreach ( $active as $l ) {
			$lang_by_id[ (int) $l->id ] = $l;
		}

		switch ( $bulk_action ) {
			case 'update_translations':
				// Content ReSync on the ticked rows: the estimate step, then Start.
				if ( ! \PerfLocale\Util\ResyncSwitch::on() ) {
					\PerfLocale\Util\ResyncOff::refuse();
				}

				ResyncEntry::translations_bulk( $ids, $target_lang_ids, $preserve );
				break;

			case 'resync_keep':
				// "Mark as up to date": KeepDecision keeps only holds with stored proof; ResyncKeepNotice reads the counts back.
				if ( ! \PerfLocale\Util\ResyncSwitch::on() ) {
					\PerfLocale\Util\ResyncOff::refuse();
				}

				// The confirm step's own nonce, bound to this action; a post without it (an older form) keeps nothing.
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is the sanitiser; Scalar::str() only types the value for it.
				if ( ! wp_verify_nonce( sanitize_key( \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['perflocale_keep_nonce'] ?? '' ) ) ), 'perflocale_resync_keep' ) ) {
					$redirect( 'bulk_keep_unconfirmed' );
				}

				// The previous press's token (the redirect's keep_next, sent back by the confirm box) continues its walk.
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- token() keeps only its own alphabet.
				$keep_next = \PerfLocale\Admin\ResyncKeepNotice::token( wp_unslash( $_POST['perflocale_keep_next'] ?? '' ) );

				// Marked Outdated without a held update, counted before the keep (which decides holds only); said on the first press.
				$no_hold = '' === $keep_next ? array_filter( \PerfLocale\Database\Repository\PendingChangeReads::flagged_without_hold( $ids, $target_lang_ids ) ?? [], [ \PerfLocale\Helper::class, 'user_can_edit_object' ] ) : [];

				$redirect( 'bulk_resync_kept', [ 'keep_no_hold' => count( $no_hold ) ] + \PerfLocale\Admin\ResyncKeepNotice::args( \PerfLocale\Automation\KeepDecision::held_pages( $ids, $target_lang_ids, $keep_next ) ) );
				// The redirect closure exits: no break.

			case 'mt_translate':
				if ( ! AdminController::bulk_mt_translate_available() ) {
					$redirect( 'bulk_mt_unavailable' );
				}

				// Through Dispatcher: BulkTranslateJob inline below the threshold, else a job on the Jobs screen. The meta opt-in
				// is also gated by the settings, so passing it is safe.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified at the top of process_translations_bulk().
				$bulk_include_meta = ! empty( $_POST['include_meta'] );

				$result = \PerfLocale\Background\Dispatcher::dispatch(
					new \PerfLocale\Background\Jobs\BulkTranslateJob(),
					[
						'source_ids'      => $ids,
						'target_lang_ids' => $target_lang_ids,
						'include_meta'    => $bulk_include_meta,
					]
				);

				if ( $result['mode'] === 'async' ) {
					wp_safe_redirect( add_query_arg( 'perflocale_notice', 'bulk_mt_queued', admin_url( 'admin.php?page=perflocale-jobs' ) ) );
					exit;
				}

				// Refused (permission, budget, a veto) or stopped before any row: say why instead of "0 created".
				if ( in_array( $result['mode'], [ 'denied', 'error' ], true ) || isset( $result['error'] ) ) {
					set_transient( 'perflocale_bulk_mt_error_' . get_current_user_id(), (string) ( $result['error'] ?? __( 'Dispatch failed.', 'perflocale' ) ), 5 * MINUTE_IN_SECONDS );
					$redirect( 'bulk_mt_denied' );
				}

				$r           = is_array( $result['result'] ?? null ) ? $result['result'] : [];
				$created     = (int) ( $r['created'] ?? 0 );
				$skipped     = (int) ( $r['skipped'] ?? 0 );
				$failed      = (int) ( $r['failed'] ?? 0 );
				$first_error = (string) ( $r['first_error'] ?? '' );
				$no_access   = min( $skipped, max( 0, (int) ( $r['skipped_permission'] ?? 0 ) ) );
				$kept        = min( $created, max( 0, (int) ( $r['kept'] ?? 0 ) ) );

				// The first error goes in a per-user transient, not the URL (odd characters, reflection).
				if ( $first_error !== '' ) {
					set_transient( 'perflocale_bulk_mt_error_' . get_current_user_id(), $first_error, 5 * MINUTE_IN_SECONDS );
				}

				// Same for the warnings: the first (a kept-source row, a short title or excerpt), then each other pair an
				// earlier stopped run left.
				$warnings = array_values( array_unique( array_filter( array_merge( [ $r['first_warning'] ?? '' ], is_array( $r['redo_notes'] ?? null ) ? $r['redo_notes'] : [] ), static fn( mixed $w ): bool => is_string( $w ) && '' !== trim( $w ) ) ) );
				$more     = is_numeric( $r['redo_notes_more'] ?? null ) ? max( 0, (int) $r['redo_notes_more'] ) : 0;

				if ( $more > 0 ) {
					/* translators: %d: number of further warnings of the same kind that are not listed. */
					$warnings[] = sprintf( _n( '%d more is not listed.', '%d more are not listed.', $more, 'perflocale' ), $more );
				}

				// One warning stays a string: the form a downgraded release reads.
				if ( [] !== $warnings ) {
					set_transient( 'perflocale_bulk_mt_warning_' . get_current_user_id(), 1 === count( $warnings ) ? $warnings[0] : $warnings, 5 * MINUTE_IN_SECONDS );
				}

				$redirect(
					'bulk_mt_done',
					[
						// Selection and target ('all' or a slug), reported by the perflocale.translations.bulkFinished hook.
						'posts'     => count( $ids ),
						'target'    => sanitize_key( $bulk_value ),
						'created'   => $created,
						'skipped'   => $skipped - $no_access,
						'no_access' => $no_access,
						'failed'    => $failed,
						'kept'      => $kept,
					]
				);
				break;

			case 'mark_needs_update':
				global $wpdb;

				// Only the groups of selected posts this user may edit (a selected post can be of a type they cannot edit).
				_prime_post_caches( $ids, false, false );
				$ids = array_values( array_filter( $ids, static fn( int $id ): bool => \PerfLocale\Helper::user_can_edit_object( $id ) ) );

				if ( $ids === [] ) {
					/**
					 * No selected post is editable by this user: nothing flagged, the action still fires with a count of zero.
					 *
					 * @hook perflocale/translations/bulk_marked_needs_update
					 */
					do_action( 'perflocale/translations/bulk_marked_needs_update', $ids, $target_lang_ids, 0 );

					// The redirect closure exits.
					$redirect( 'bulk_marked_needs_update', [ 'count' => 0 ] );
				}

				$tl                = \PerfLocale\Database\Schema::table( 'translation_links' );
				$tg                = \PerfLocale\Database\Schema::table( 'translation_groups' );
				$id_placeholders   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$lang_placeholders = implode( ',', array_fill( 0, count( $target_lang_ids ), '%d' ) );
				$post_type         = \PerfLocale\Enum\ObjectType::Post->value;

				// Join through group_id (the checkboxes carry source ids, whose own row is the default language the targets
				// exclude), posts only through translation_groups.type; the scope is read first for the cache invalidation and a
				// re-run-proof count. Docs: docs-ai/11-code-rationale.md, "AdminController: bulk needs_update scope".
				$scope_args = array_merge(
					[ $tl, $tg, $tl, $post_type ],
					$ids,
					$target_lang_ids
				);

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scope resolution for the bulk flip: no cache to read. The two interpolated variables are generated "%d,%d,..." placeholder lists, never data. Replacements arrive as one array ($scope_args), which WPCS cannot count; it holds exactly the three %i, the one %s and the two %d id lists.
				$scope_rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT t.group_id AS group_id, COUNT(DISTINCT t.id) AS matched
						FROM %i AS t
						INNER JOIN %i AS g ON g.id = t.group_id
						INNER JOIN %i AS s ON s.group_id = t.group_id
						WHERE g.type = %s AND s.object_id IN ($id_placeholders)
						AND t.language_id IN ($lang_placeholders)
						GROUP BY t.group_id",
						$scope_args
					)
				);
				// phpcs:enable

				$group_ids = [];
				$count     = 0;

				foreach ( $scope_rows as $scope_row ) {
					$group_ids[] = (int) $scope_row->group_id;
					$count      += (int) $scope_row->matched;
				}

				if ( $count > 0 ) {
					// The SELECT's scope in the same order, so rows counted and rows written match; each t row is assigned once.
					$update_args = array_merge(
						[ $tl, $tg, $tl, \PerfLocale\Enum\TranslationStatus::NeedsUpdate->value, $post_type ],
						$ids,
						$target_lang_ids
					);

					// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bulk status flip: no cache to read. The two interpolated variables are generated "%d,%d,..." placeholder lists, never data. Replacements arrive as one array ($update_args), which WPCS cannot count; it holds exactly the three %i, the two %s and the two %d id lists.
					if ( ! $wpdb instanceof \wpdb ) {
						$updated = false;
					} elseif ( '' === \PerfLocale\Database\Schema::touch_write_time( [ [ 't.status', "'needs_update'", 'text' ] ], 't.' ) ) {
						$updated = $wpdb->query(
							$wpdb->prepare(
								"UPDATE %i AS t
							INNER JOIN %i AS g ON g.id = t.group_id
							INNER JOIN %i AS s ON s.group_id = t.group_id
							SET t.status = %s
							WHERE g.type = %s AND s.object_id IN ($id_placeholders)
							AND t.language_id IN ($lang_placeholders)",
								$update_args
							) ?? ''
						);
					} else {
						// SQLite: with the write time MySQL's ON UPDATE CURRENT_TIMESTAMP gives (Schema::touch_write_time() written out).
						$updated = $wpdb->query(
							$wpdb->prepare(
								"UPDATE %i AS t
							INNER JOIN %i AS g ON g.id = t.group_id
							INNER JOIN %i AS s ON s.group_id = t.group_id
							SET t.status = %s, t.updated_at = CASE WHEN CAST(t.status AS BINARY) = CAST('needs_update' AS BINARY) THEN t.updated_at ELSE NOW() END
							WHERE g.type = %s AND s.object_id IN ($id_placeholders)
							AND t.language_id IN ($lang_placeholders)",
								$update_args
							) ?? ''
						);
					}
					// phpcs:enable

					if ( $updated === false ) {
						// The scope matched but the write failed: no cache invalidation, and its own error message instead of the green
						// "0 flagged" an empty selection gets.
						/**
						 * The bulk flip wrote no rows; the action still fires with a count of zero.
						 *
						 * @hook perflocale/translations/bulk_marked_needs_update
						 */
						do_action( 'perflocale/translations/bulk_marked_needs_update', $ids, $target_lang_ids, 0 );

						$redirect( 'bulk_mark_failed' );
						break;
					}

					$repo = new \PerfLocale\Database\Repository\TranslationGroupRepository( $cache );
					foreach ( $group_ids as $gid ) {
						$repo->invalidate_group_cache( $gid );
					}
				}

				/** @hook perflocale/translations/bulk_marked_needs_update */
				do_action( 'perflocale/translations/bulk_marked_needs_update', $ids, $target_lang_ids, $count );

				$redirect( 'bulk_marked_needs_update', [ 'count' => $count ] );
				break;

			default:
				$redirect( 'bulk_unknown' );
		}
	}

	public function process_strings_po_forms(): void {
		if ( empty( $_POST['perflocale_strings_action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['perflocale_strings_action'] ) );

		if ( $action === 'po_export' ) {
			if ( ! current_user_can( 'perflocale_import_export' ) ) {
				wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_strings_po_export' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			$lang = sanitize_key( wp_unslash( $_POST['lang'] ?? '' ) );

			if ( $lang === '' ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=no_lang' ) );
				exit;
			}

			// Buffer the build so a stray notice cannot land before the Content-Type header and corrupt the .po file.
			ob_start();
			$tmp    = wp_tempnam( 'perflocale-po-' );
			$report = [];
			$bytes  = \PerfLocale\Admin\PoSync::export_to_file( $tmp, $lang, '', $report, \PerfLocale\Strings\Domains::restricted_for_current_user() );
			ob_end_clean();

			if ( $bytes === false ) {
				wp_delete_file( $tmp );
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=export_fail' ) );
				exit;
			}

			$filename = 'perflocale-' . $lang . '-' . gmdate( 'Y-m-d-His' ) . '.po';
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . (string) (int) $bytes );
			nocache_headers();
			readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			wp_delete_file( $tmp );
			exit;
		}

		if ( $action === 'po_import' ) {
			if ( ! current_user_can( 'perflocale_import_export' ) ) {
				wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_strings_po_import' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
			}

			$lang = sanitize_key( wp_unslash( $_POST['lang'] ?? '' ) );

			if ( $lang === '' ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=missing_input' ) );
				exit;
			}

			// As for the JSON import: only the `error` slot says an over-limit file was refused. Only the numeric code travels in
			// the redirect; the page builds the sentence, so nothing from the request is echoed.
			$upload_error = isset( $_FILES['po_file']['error'] ) && is_scalar( $_FILES['po_file']['error'] )
				? (int) $_FILES['po_file']['error']
				: UPLOAD_ERR_NO_FILE;

			if ( UPLOAD_ERR_OK !== $upload_error ) {
				wp_safe_redirect(
					add_query_arg(
						[
							'page'          => 'perflocale-strings',
							'po_message'    => 'upload_error',
							'po_upload_err' => $upload_error,
						],
						admin_url( 'admin.php' )
					)
				);
				exit;
			}

			if ( empty( $_FILES['po_file']['tmp_name'] ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=missing_input' ) );
				exit;
			}

			$replace = ! empty( $_POST['replace_mode'] );
			// tmp_name is a server path: is_uploaded_file() is the check, sanitize_text_field() could break it.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guarded by is_uploaded_file() below.
			$tmp_path = \PerfLocale\Util\Scalar::str( wp_unslash( $_FILES['po_file']['tmp_name'] ) );

			if ( ! is_uploaded_file( $tmp_path ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=invalid_upload' ) );
				exit;
			}

			// Size check before parsing: core's \PO holds every entry in memory (as the JSON import's gate).
			$max_po_bytes = AdminController::po_max_bytes();
			$po_size      = isset( $_FILES['po_file']['size'] )
				? (int) $_FILES['po_file']['size']
				: 0;

			if ( $po_size <= 0 ) {
				$po_size = (int) ( @filesize( $tmp_path ) ?: 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			if ( $po_size > $max_po_bytes ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=too_large' ) );
				exit;
			}

			// Replace deletes rows, so it runs only from its confirm page; a file that can replace nothing is answered now.
			if ( $replace ) {
				$plan = self::import_po_upload( $tmp_path, $lang, true, true );

				// Without a named domain nothing is deleted, so nothing is asked; the plan's "nothing" is what is confirmed.
				if ( [] === ( $plan['domains'] ?? null ) ) {
					$plan = self::import_po_upload( $tmp_path, $lang, true, false, self::po_goes( $plan ) );
				}

				self::po_replace_confirm( $tmp_path, $lang, $plan );
			}

			self::po_import_done( self::import_po_upload( $tmp_path, $lang, false ), $lang );
		}

		// The confirm page's Replace or Cancel: one use of the staged file.
		if ( $action === 'po_import_replace' || $action === 'po_import_replace_cancel' ) {
			$token = isset( $_POST['perflocale_po_pending'] ) && is_string( $_POST['perflocale_po_pending'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_po_pending'] ) ) : '';

			// A token that is not staged any more is answered after the claim, or by the confirm page: started or expired.
			PostGate::require_post( $action, [ 'upload' => $token ], current_user_can( 'perflocale_import_export' ) );

			$staged = self::po_replace_claim( $token );

			if ( null === $staged ) {
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=replace_gone' ) );
				exit;
			}

			if ( $action === 'po_import_replace_cancel' ) {
				self::discard_staged( $staged['path'] );
				wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=replace_canceled' ) );
				exit;
			}

			$result = self::import_po_upload( $staged['path'], $staged['lang'], true, false, self::po_goes( $staged ) );

			// Other numbers or domains than the confirmed ones deleted nothing: the page asks again with the current ones.
			self::po_replace_confirm( $staged['path'], $staged['lang'], $result, true );
		}
	}

	/**
	 * What a Replace deletes, from a PoSync result or a staged record; null when it holds none.
	 *
	 * @param array $from Result or record.
	 * @phpstan-param array{unlisted?: int, links?: int, domains?: list<string>, language?: int, ...} $from
	 * @return array{unlisted: int, links: int, domains: list<string>, language: int}|null
	 */
	private static function po_goes( array $from ): ?array {
		return isset( $from['unlisted'], $from['links'], $from['domains'], $from['language'] ) ? [
			'unlisted' => $from['unlisted'],
			'links'    => $from['links'],
			'domains'  => $from['domains'],
			'language' => $from['language'],
		] : null;
	}

	/**
	 * End a Replace request: to the confirm page while the result counts what is still to be confirmed, else to its outcome.
	 *
	 * @param string $path    PHP's upload, or a claimed staged file.
	 * @param string $lang    Language slug.
	 * @param array  $result  import_po_upload() result.
	 * @param bool   $discard Whether $path is a staged file to delete.
	 * @return never
	 * @phpstan-param array{imported: int, skipped: int, errors: array<int, string>, inserted: int, updated: int, unchanged: int, no_translation: int, fuzzy_skipped: int, total_entries: int, sanitized: int, sanitized_empty: int, unlisted?: int, links?: int, domains?: list<string>, language?: int, note?: string, kept_forms?: string} $result
	 */
	private static function po_replace_confirm( string $path, string $lang, array $result, bool $discard = false ): never {
		$goes  = self::po_goes( $result );
		$token = null !== $goes ? self::stage_po_replace( $path, $lang, $goes ) : '';

		if ( $discard ) {
			self::discard_staged( $path );
		}

		if ( null === $goes ) {
			self::po_import_done( $result, $lang );
		}

		if ( '' === $token ) {
			wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings&po_message=stage_fail' ) );
			exit;
		}

		wp_safe_redirect( Pages\ConfirmPage::url( 'po_import_replace', [ 'upload' => $token ] ), 303 );
		exit;
	}

	/**
	 * Store a PO import's outcome for the Strings screen and go there.
	 *
	 * @param array  $result import_po_upload() result.
	 * @param string $lang   Language slug.
	 * @return never
	 * @phpstan-param array{imported: int, skipped: int, errors: array<int, string>, inserted: int, updated: int, unchanged: int, no_translation: int, fuzzy_skipped: int, total_entries: int, sanitized: int, sanitized_empty: int, note?: string, kept_forms?: string} $result
	 */
	private static function po_import_done( array $result, string $lang ): never {
		// The full breakdown in a per-user transient (deleted on first read), not URL params, as the string scanner does.
		set_transient(
			'perflocale_po_import_result_' . get_current_user_id(),
			[
				'imported'        => (int) $result['imported'],
				'skipped'         => (int) $result['skipped'],
				'errors'          => count( $result['errors'] ),
				'inserted'        => (int) $result['inserted'],
				'updated'         => (int) $result['updated'],
				'unchanged'       => (int) $result['unchanged'],
				'no_translation'  => (int) $result['no_translation'],
				'fuzzy_skipped'   => (int) $result['fuzzy_skipped'],
				'total_entries'   => (int) $result['total_entries'],
				'sanitized'       => (int) $result['sanitized'],
				'sanitized_empty' => (int) $result['sanitized_empty'],
				// The first messages, so the notice says which entries failed or were partly imported.
				'error_messages'  => array_slice( array_map( 'strval', $result['errors'] ), 0, 3 ),
				'note'            => $result['note'] ?? '',
				'kept_forms'      => $result['kept_forms'] ?? '',
				'lang'            => $lang,
			],
			MINUTE_IN_SECONDS * 5
		);

		wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings' ) );
		exit;
	}

	/**
	 * Back to the Jobs screen with why nothing was done; a page of its own when the notice cannot be kept.
	 *
	 * @param string $message Plain text.
	 * @return never
	 */
	private static function jobs_error( string $message ): never {
		if ( ! UserNotice::queue( 'error', $message ) ) {
			wp_die( esc_html( $message ), '', [ 'response' => 409, 'back_link' => true ] );
		}

		wp_safe_redirect( self::list_url( 'perflocale-jobs', UserNotice::args() ) );
		exit;
	}

	/**
	 * Admin-post `perflocale_job_retry` / `perflocale_job_delete`: the Jobs page's Retry and Delete, posted from their
	 * confirm page; the REST handler does the work and its own checks.
	 *
	 * @param string $op retry or delete.
	 * @return never
	 */
	public static function handle_job_action( string $op ): never {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies next; nothing acts before.
		$job_id = isset( $_GET['job'] ) && is_string( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '';
		$job    = '' !== $job_id && current_user_can( 'perflocale_translate' ) ? \PerfLocale\Background\JobState::read( $job_id ) : null;

		// A failed read is busy, not a refusal.
		if ( false === $job ) {
			self::jobs_error( __( 'The job could not be read or deleted right now. Try again in a moment.', 'perflocale' ) );
		}

		PostGate::require_post( 'job_' . $op, [ 'job' => $job_id ], self::may_handle_job( $job, 'retry' === $op ) );

		$request = new \WP_REST_Request( 'retry' === $op ? 'POST' : 'DELETE', '/perflocale/v1/jobs/' . $job_id );
		$request->set_url_params( [ 'id' => $job_id ] );
		$jobs   = new \PerfLocale\Api\JobsController();
		$result = 'retry' === $op ? $jobs->retry_job( $request ) : $jobs->delete_job( $request );

		// The routes answer 429 and 503 as a response, not a WP_Error.
		if ( $result instanceof \WP_REST_Response && $result->is_error() ) {
			$result = $result->as_error();
		}

		if ( is_wp_error( $result ) ) {
			self::jobs_error( $result->get_error_message() );
		}

		set_transient( 'perflocale_scan_queued_notice_' . get_current_user_id(), 'retry' === $op ? __( 'The job was queued again.', 'perflocale' ) : __( 'The job was deleted.', 'perflocale' ), 60 );
		wp_safe_redirect( self::list_url( 'perflocale-jobs' ) );
		exit;
	}

	/**
	 * Sync Now (admin-post `perflocale_sync_rates`): the confirm page's POST syncs the rates, then back to the WooCommerce tab.
	 *
	 * @return never
	 */
	public static function handle_rate_sync(): never {
		// Site-wide (shop prices): a GET goes to the confirm page.
		PostGate::require_post( 'rates_sync', [], current_user_can( 'manage_options' ) );

		$sync = new \PerfLocale\WooCommerce\ExchangeRateSync( \PerfLocale\Plugin::get_instance()->settings() );
		$back = admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=woocommerce' );

		if ( [] === $sync->sync_rates() ) {
			// This run's own text, never an option read: a callback may have left this site.
			$msg = $sync->run_error();

			// Nothing failed and nothing is left to do: no "Needs attention:" before it.
			if ( $sync->all_manual() ) {
				wp_safe_redirect( ImportNotice::url( $back, 'success', __( 'No rates to sync. Every currency has a manual rate or is the shop\'s own currency.', 'perflocale' ) ) );
				exit;
			}

			wp_safe_redirect( ImportNotice::url( $back, 'error', '' !== $msg ? $msg : __( 'No rates returned. Check your provider settings and API key.', 'perflocale' ) ) );
			exit;
		}

		// The source's note names currencies it does not publish, which keep their stored rate.
		$note = $sync->fetch_note();

		wp_safe_redirect( ImportNotice::url( $back, 'success', __( 'Exchange rates updated successfully.', 'perflocale' ) . ( '' !== $note ? ' ' . $note : '' ) ) );
		exit;
	}

	/**
	 * Whether the user may retry (JobAccess::may_retry()) or delete (may_handle() and may_delete()) this job; a missing
	 * job: no.
	 *
	 * @param array<string, mixed>|null $job   Job row.
	 * @param bool                      $retry A retry.
	 * @return bool
	 */
	private static function may_handle_job( ?array $job, bool $retry ): bool {
		if ( null === $job ) {
			return false;
		}

		return $retry ? \PerfLocale\Background\JobAccess::may_retry( $job ) : \PerfLocale\Background\JobAccess::may_handle( $job ) && \PerfLocale\Background\JobAccess::may_delete( $job );
	}

	/**
	 * Stream a finished `data_export` job's file as a download (admin_init, `perflocale_export_download=<JOB_ID>`).
	 *
	 * Gates: the per-job nonce, JobAccess::may_handle() on the row as read (for a backup: BackupAccess, owner or super
	 * admin), JobAccess::may_download(), a complete data_export job with a `path`, and its realpath inside
	 * uploads/perflocale/exports/. Deleted after.
	 *
	 * @return void
	 */
	public function process_export_download(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified explicitly below.
		if ( empty( $_GET['perflocale_export_download'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See nonce check below.
		$job_id = sanitize_key( wp_unslash( (string) $_GET['perflocale_export_download'] ) );

		if ( $job_id === '' ) {
			return;
		}

		// The capabilities first (a GET reads nothing); after the nonce the row decides, on the one read it is served from.
		PostGate::require_post( 'export_download', [ 'job' => $job_id ], BackupAccess::may_export() );

		$job = \PerfLocale\Background\JobState::get( $job_id );

		if ( ! is_array( $job ) ) {
			self::jobs_error( __( 'Export not ready.', 'perflocale' ) );
		}

		if ( ! \PerfLocale\Background\JobAccess::may_handle( $job ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! \PerfLocale\Background\JobAccess::may_download( $job ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ( $job['type'] ?? '' ) !== 'data_export'
			|| ( $job['status'] ?? '' ) !== 'complete' ) {
			self::jobs_error( __( 'Export not ready.', 'perflocale' ) );
		}

		$result    = is_array( $job['result'] ?? null ) ? $job['result'] : [];
		$file_path = isset( $result['path'] ) ? (string) $result['path'] : '';

		if ( $file_path === '' || ! file_exists( $file_path ) ) {
			self::jobs_error( __( 'Export file is no longer available.', 'perflocale' ) );
		}

		// The file must be inside uploads/perflocale/exports/.
		$exports_dir = \PerfLocale\Helper::uploads_exports_dir();
		$real_dir    = $exports_dir !== '' ? realpath( $exports_dir ) : false;
		$real_path   = realpath( $file_path );

		if ( $real_dir === false || $real_path === false
			|| ! str_starts_with( $real_path, rtrim( $real_dir, '/' ) . DIRECTORY_SEPARATOR ) ) {
			self::jobs_error( __( 'Export file is no longer available.', 'perflocale' ) );
		}

		// The file is owner-only: a job run by another system account (a system cron) wrote it for that account alone.
		if ( ! is_readable( $real_path ) ) {
			self::jobs_error(
				sprintf(
					/* translators: %s: export file name */
					__( 'Export file %s cannot be read by this website. Most likely another server account, the one that runs background jobs, wrote it and only that account can read it. Run background jobs as the web server\'s account, then export again.', 'perflocale' ),
					basename( $real_path )
				)
			);
		}

		/**
		 * Fires after every gate passed and before any header is sent, as the export file is about to be streamed (audit
		 * logs, monitoring). Do not echo: it would land in the download.
		 *
		 * @hook  perflocale/export/download/before_serve
		 * @since 1.0.0
		 *
		 * @param string             $job_id    UUID of the data_export job.
		 * @param string             $real_path Absolute path of the file
		 *                                      about to be streamed (already
		 *                                      validated inside uploads/).
		 * @param array<string,mixed> $job      The JobState row.
		 */
		do_action( 'perflocale/export/download/before_serve', $job_id, $real_path, $job );

		// Check and stream the same handle. A jobs link may outlive the file its path named.
		$stream = @fopen( $real_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A missing export is a handled refusal.
		$stat   = is_resource( $stream ) ? fstat( $stream ) : false;
		if ( ! is_resource( $stream ) || ! is_array( $stat ) || $stat['size'] <= 0
			|| ( isset( $result['bytes'] ) && Typed::int( $result['bytes'] ) !== $stat['size'] )
			|| ( isset( $result['ino'] ) && Typed::str( $result['ino'] ) !== (string) $stat['ino'] )
			|| ( isset( $result['dev'] ) && Typed::str( $result['dev'] ) !== (string) $stat['dev'] ) ) {
			if ( is_resource( $stream ) ) {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream.
			}
			self::jobs_error( __( 'Export file is no longer available.', 'perflocale' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		$safe_filename = sanitize_file_name( basename( $real_path ) );
		header( 'Content-Disposition: attachment; filename="' . $safe_filename . '"' );
		header( 'Content-Length: ' . $stat['size'] );

		$sent = @fpassthru( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Never append a warning to a partial download.
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream.

		if ( $sent !== $stat['size'] || connection_aborted() ) {
			exit;
		}

		/**
		 * Fires after the export file was streamed and before it is deleted: the last chance to read it (an offsite copy,
		 * a follow-up check). Do not echo: the body is being sent.
		 *
		 * @hook  perflocale/export/download/after_serve
		 * @since 1.0.0
		 *
		 * @param string              $job_id    Job UUID.
		 * @param string              $real_path Path of the file just served
		 *                                       (still on disk until the
		 *                                       wp_delete_file() call below).
		 * @param array<string,mixed> $job       The JobState row.
		 * @param int                 $size      Bytes streamed.
		 */
		do_action( 'perflocale/export/download/after_serve', $job_id, $real_path, $job, $sent );

		\PerfLocale\Background\JobState::delete_owned_artifact( $job_id, $job );

		exit;
	}

	public function process_string_scan(): void {
		if ( empty( $_POST['perflocale_scan'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_scan_strings' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// mode='all' always runs as a background job (StringScanJob::should_run_async()).
		$scan    = new \PerfLocale\Background\Jobs\StringScanJob();
		$refused = \PerfLocale\Background\WebLimit::refusal( $scan, [ 'mode' => 'all' ], 'wp perflocale strings scan --dir=<theme or plugin directory>' );

		if ( '' !== $refused ) {
			wp_die( esc_html( $refused ) );
		}

		$result = \PerfLocale\Background\Dispatcher::dispatch( $scan, [ 'mode' => 'all' ] );

		if ( in_array( $result['mode'], [ 'denied', 'error' ], true ) ) {
			wp_die( esc_html( (string) ( $result['error'] ?? __( 'Dispatch failed.', 'perflocale' ) ) ) );
		}

		if ( $result['mode'] === 'async' ) {
			// The confirmation in a user transient, shown on the Jobs page's next load (clean URL).
			set_transient(
				'perflocale_scan_queued_notice_' . get_current_user_id(),
				(string) __( 'String scan queued. Track progress below.', 'perflocale' ),
				60
			);
			wp_safe_redirect( admin_url( 'admin.php?page=perflocale-jobs' ) );
			exit;
		}

		$r = $result['result'] ?? [];

		// Scan results in a transient, not URL params.
		set_transient(
			'perflocale_scan_result_' . get_current_user_id(),
			[
				'scan_new'   => (int) ( $r['scan_new'] ?? $r['inserted'] ?? 0 ),
				'scan_total' => (int) ( $r['scan_total'] ?? 0 ),
			],
			60
		);

		wp_safe_redirect( admin_url( 'admin.php?page=perflocale-strings' ) );
		exit;
	}

	/**
	 * Handle "Create translation" from the Translations panel (the classic metabox and host plugins' panels).
	 * Docs: docs-ai/11-code-rationale.md, "AdminController: Create translation".
	 *
	 * @return void
	 */
	public function handle_create_translation(): void {
		$source_id   = absint( $_GET['source_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.
		$target_lang = sanitize_key( $_GET['target_lang'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.

		if ( $source_id === 0 || $target_lang === '' ) {
			wp_die( esc_html__( 'Invalid request.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		// As the REST create route: the capability, then edit rights through the Helper (a `map_meta_cap => false` host
		// type answers a bare edit_post false); then only the confirm page's POST, its nonce bound to source and language.
		$can = current_user_can( 'perflocale_translate' ) && \PerfLocale\Helper::user_can_edit_object( $source_id );

		PostGate::require_post( 'create_translation', [ 'source_id' => $source_id, 'target_lang' => $target_lang ], $can );

		$plugin   = \PerfLocale\Plugin::get_instance();
		$cache    = $plugin->get( 'cache' );
		$settings = $plugin->get( 'settings' );
		$manager  = new \PerfLocale\Translation\PostTranslationManager( $cache, $settings );
		$new_id   = false;

		// A live translation is opened, never created again or machine-translated.
		$existing = $manager->get_translation_id( $source_id, $target_lang );

		if ( $existing !== null && get_post( $existing ) ) {
			// Listed as missing on the panel: say why nothing can be created, naming no post.
			if ( \PerfLocale\Api\TranslationsController::hidden_translation( $source_id, (int) $existing ) ) {
				wp_die( esc_html( \PerfLocale\Api\TranslationsController::unavailable_message( $target_lang ) ), '', [ 'response' => 403 ] );
			}

			$new_id = (int) $existing;
		}

		// create_translation() copies from get_copy_source_id()'s post: edit and read on it, also when it is the post
		// clicked (edit alone does not prove read), before any provider call (0: nothing would be created).
		$copy_from = $manager->get_copy_source_id( $source_id, $target_lang );

		if ( $copy_from > 0 && ! \PerfLocale\Helper::user_can_copy_translation_source( $copy_from ) ) {
			wp_die( esc_html( \PerfLocale\Api\TranslationsController::source_refusal( $copy_from, $target_lang )->get_error_message() ), '', [ 'response' => 403 ] );
		}

		// The new post takes the copy source's type: that type's create capability.
		if ( $copy_from > 0 && ! \PerfLocale\Helper::user_can_create_like( $copy_from ) ) {
			wp_die( esc_html__( 'You do not have permission to create translations of this content.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// Before any provider call: a trashed original is never copied.
		if ( $copy_from > 0 && 'trash' === get_post( $copy_from )?->post_status ) {
			wp_die( esc_html( \PerfLocale\Api\TranslationsController::trashed_source( $copy_from )->get_error_message() ), '', [ 'response' => 409, 'back_link' => true ] );
		}

		// Machine translation only for languages in mt_auto_translate_languages (empty: all); others get a clean stub.
		$mt_in_scope   = \PerfLocale\MachineTranslation\MtOnCreate::in_scope( $plugin->settings(), $target_lang );
		$mt_reason     = '';
		$mt_reason_own = false;
		$mt_warning    = '';

		// Only when a translation is about to be created and no link row exists, of the post copied. A refusal or failure
		// gives the stub; a queued one goes back to the post clicked.
		if ( $copy_from > 0 && $existing === null ) {
			$plain = static fn(): array => [ $manager->create_translation( $source_id, $target_lang, $mt_in_scope ), false ];
			$mt    = \PerfLocale\MachineTranslation\MtOnCreate::run( $plugin->settings(), $plugin->cache(), $copy_from, $target_lang, $plain );

			// Another Create of the pair is paying the provider: a stub now would take the slot it fills.
			if ( $mt['busy'] ) {
				wp_die(
					esc_html( $mt['reason'] ),
					'',
					[
						'response'  => 409,
						'back_link' => true,
					]
				);
			}

			// Queued, or the pair's jobs unread: back to the post clicked with the notice, no stub.
			$new_id        = $mt['queued'] || $mt['unread'] ? $source_id : ( $mt['id'] > 0 ? $mt['id'] : false );
			$mt_reason     = $mt['reason'];
			$mt_reason_own = $mt['own'];
			$mt_warning    = $mt['warning'];
		}

		// The stub: out-of-scope languages get it empty (auto-MT can fill it later), other fallbacks copy the source.
		if ( ! $new_id ) {
			$new_id = $manager->create_translation( $source_id, $target_lang, $mt_in_scope );
		}

		if ( $new_id === false ) {
			$trashed = \PerfLocale\Translation\PostTranslationWrites::create_refused_trashed();

			wp_die( $trashed > 0 ? esc_html( \PerfLocale\Api\TranslationsController::trashed_source( $trashed )->get_error_message() ) : esc_html__( 'Failed to create translation.', 'perflocale' ) );
		}

		if ( '' !== $mt_reason ) {
			MtCreateNotice::remember( $new_id, $mt_reason, $mt_reason_own );
		} elseif ( '' !== $mt_warning ) {
			MtCreateNotice::remember_warning( $new_id, $mt_warning );
		}

		// A translation the user may not view is never named (one linked meanwhile): back to the source.
		$named = $new_id;

		if ( $named !== $source_id && ! \PerfLocale\Helper::user_can_view_object( $named ) ) {
			$new_id = $source_id;
		}

		// The translation is already written: a type without its own editor has no edit URL, so fall back to the
		// Translations screen (also for a relative '?classic-editor' URL) instead of reporting a failure.
		$edit_url = ObjectLinks::edit_url( (int) $new_id );

		if ( $edit_url === '' ) {
			$edit_url = add_query_arg(
				[
					'page'                => 'perflocale-translations',
					'perflocale_created'  => (int) $new_id,
				],
				admin_url( 'admin.php' )
			);
		}

		wp_safe_redirect( $edit_url );
		exit;
	}

	/**
	 * Handle "Create term translation".
	 *
	 * @return void
	 */
	public function handle_create_term_translation(): void {
		$source_id   = absint( $_GET['source_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.
		$taxonomy    = sanitize_key( $_GET['taxonomy'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.
		$target_lang = sanitize_key( $_GET['target_lang'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.

		if ( $source_id === 0 || $taxonomy === '' || $target_lang === '' ) {
			wp_die( esc_html__( 'Invalid request.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		// perflocale_translate, as for posts (edit rights on the term are not translation rights); then only the confirm
		// page's POST, its nonce bound to source, taxonomy and language (a language slug has no underscore).
		$can = current_user_can( 'perflocale_translate' ) && current_user_can( 'edit_term', $source_id );

		PostGate::require_post( 'create_term_translation', [ 'source_id' => $source_id, 'taxonomy' => $taxonomy, 'target_lang' => $target_lang ], $can );

		$plugin  = \PerfLocale\Plugin::get_instance();
		$cache   = $plugin->get( 'cache' );
		$manager = new \PerfLocale\Translation\TermTranslationManager( $cache );

		// The new term is seeded from get_copy_source_id()'s term: checked too.
		$copy_from = $manager->get_copy_source_id( $source_id, $taxonomy, $target_lang );

		// A term the user may not edit is left out of its maps: refused naming none.
		if ( $copy_from > 0 && $copy_from !== $source_id && ! current_user_can( 'edit_term', $copy_from ) ) {
			wp_die( esc_html( \PerfLocale\Api\TranslationsController::source_unavailable_message( $target_lang ) ), '', [ 'response' => 403 ] );
		}

		// wp_insert_term() checks no capability: the copy source taxonomy's own create rule.
		if ( $copy_from > 0 && ! \PerfLocale\Helper::user_can_create_term_like( $copy_from ) ) {
			wp_die( esc_html__( 'You do not have permission to create translations of this content.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		$new_id = $manager->create_translation( $source_id, $taxonomy, $target_lang, true );

		if ( $new_id === false ) {
			wp_die( esc_html__( 'Failed to create term translation.', 'perflocale' ) );
		}

		$edit_url = get_edit_term_link( $new_id, $taxonomy );

		if ( ! $edit_url ) {
			wp_die( esc_html__( 'Failed to create term translation.', 'perflocale' ) );
		}

		wp_safe_redirect( $edit_url );
		exit;
	}

	/**
	 * Handle Site Health's "Reset breaker" link: force-close one breaker after the operator checked the service, instead
	 * of waiting for the cooldown. manage_options, as Site Health; a nonce per key.
	 *
	 * @return void
	 */
	public function handle_reset_breaker_action(): void {
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The target of the nonce PostGate verifies below; nothing acts before.
		// Breaker::sanitize_key()'s rule, so nonce and reset target the same key.
		$key = strtolower( $key );
		$key = (string) preg_replace( '/[^a-z0-9_-]+/', '_', $key );

		if ( $key === '' ) {
			wp_die( esc_html__( 'Invalid breaker key.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		PostGate::require_post( 'reset_breaker', [ 'key' => $key ], current_user_can( 'manage_options' ) );

		\PerfLocale\Concurrency\Breaker::reset( $key );

		// Back to Site Health to show the new state; the dashboard when the referrer is not an admin page.
		$back = wp_get_referer();
		if ( ! is_string( $back ) || $back === '' ) {
			$back = admin_url( 'site-health.php' );
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'message' => 'breaker_reset',
					'key'     => rawurlencode( $key ),
				],
				$back
			)
		);
		exit;
	}

	/**
	 * Save an add-on card's inline settings form (action=perflocale_save_addon_settings, one addon_id,
	 * `settings[$key]` per editable field of get_settings_fields()); hidden and add-on-managed fields are left alone.
	 *
	 * @return void
	 */
	public function handle_save_addon_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$addon_id = isset( $_POST['addon_id'] ) ? sanitize_key( wp_unslash( $_POST['addon_id'] ) ) : '';

		if ( $addon_id === '' ) {
			wp_die( esc_html__( 'Invalid addon.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		if ( ! current_user_can( 'perflocale_manage_addons' ) ) {
			wp_die( esc_html__( 'You do not have permission to update addon settings.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_save_addon_settings_' . $addon_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		$plugin = \PerfLocale\Plugin::get_instance();

		if ( ! $plugin->has( 'addon_registry' ) ) {
			wp_die( esc_html__( 'Addon registry unavailable.', 'perflocale' ) );
		}

		$registry = $plugin->get( 'addon_registry' );
		$addons   = $registry->get_addons();

		if ( ! isset( $addons[ $addon_id ] ) ) {
			wp_die( esc_html__( 'Unknown addon.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		$addon = $addons[ $addon_id ];
		// A third-party get_settings_fields() may throw: treated as no fields, as on render.
		try {
			$fields = (array) $addon->get_settings_fields();
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'PerfLocale handle_save_addon_settings: get_settings_fields() threw for "%s": %s', $addon_id, $e->getMessage() ) );
			}
			$fields = [];
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; each value is sanitised per-field by AddonSettings::sanitize_field() below
		$raw_settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : [];

		// Before the field loop: a custom sanitize_callback reads the stored entry, and save() proves that read under the lock.
		$seen   = AddonSettingsSave::begin( $addon_id );
		$fields = null === $seen ? [] : $fields;

		// The form's fields only: merge_addon() keeps the stored add-on-managed state (hidden and undeclared fields).
		$values = [];
		$keep   = [];

		foreach ( $fields as $key => $field ) {
			if ( ! is_string( $key ) || $key === '' || ! is_array( $field ) ) {
				continue;
			}

			if ( ! \PerfLocale\Addon\AddonSettings::is_user_editable_field( $field ) ) {
				continue;
			}

			$raw       = $raw_settings[ $key ] ?? null;
			$sanitized = \PerfLocale\Addon\AddonSettings::sanitize_field( $field, $raw, $addon_id, $key );

			// An empty password keeps the stored one as read under the lock, so a rotation since the memo read stays.
			if ( 'password' === ( $field['type'] ?? 'text' ) && '' === ( is_string( $raw ) ? sanitize_text_field( $raw ) : '' ) ) {
				$keep[ $key ] = $field['default'] ?? '';
				continue;
			}

			// A 'custom' field without sanitize_callback means "leave the stored value".
			if ( $sanitized !== \PerfLocale\Addon\AddonSettings::CUSTOM_NO_SANITIZE ) {
				$values[ $key ] = $sanitized;
			}
		}

		// The token of the entry the form showed; a missing or malformed one never matches, so it never skips the check.
		$if_state = AddonSettingsSave::parse_token( $_POST['perflocale_state'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- nonce verified above; matched whole against a fixed pattern.

		// A failed read or a malformed entry: no field was sanitized from it, and nothing is written (CODING-RULES A).
		$saved  = null !== $seen && AddonSettingsSave::save( $addon_id, $values, $keep, $if_state, $seen );
		$reason = null === $seen ? 'unreadable' : AddonSettingsSave::last_failure();

		$back = wp_get_referer();
		if ( ! is_string( $back ) || $back === '' ) {
			$back = admin_url( 'admin.php?page=perflocale-integrations' );
		}

		$flash = [
			'perflocale_msg'   => $saved ? 'addon_saved' : 'addon_save_failed',
			'perflocale_addon' => rawurlencode( $addon_id ),
		];

		// The cause the notice names: busy, too_large, database, unchanged, unreadable or changed.
		if ( ! $saved && '' !== $reason ) {
			$flash['perflocale_reason'] = $reason;
		}

		wp_safe_redirect( add_query_arg( $flash, $back ) );
		exit;
	}

	/**
	 * Toggle an add-on or built-in feature: a built-in flips its Settings flag (mt_enabled), anything else goes through
	 * AddonRegistry::set_disabled(), bundled add-ons included.
	 *
	 * @return void
	 */
	public function handle_toggle_addon(): void {
		// Only the addon id first: it scopes the nonce action. Nothing is acted on before nonce and capability pass.
		$addon_id = isset( $_POST['addon_id'] ) ? sanitize_key( wp_unslash( $_POST['addon_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- id only scopes the nonce action verified immediately below; not acted upon.

		if ( $addon_id === '' ) {
			wp_die( esc_html__( 'Invalid addon.', 'perflocale' ), '', [ 'response' => 400 ] );
		}

		if ( ! current_user_can( 'perflocale_manage_addons' ) ) {
			wp_die( esc_html__( 'You do not have permission to toggle addons.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		if ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), 'perflocale_toggle_addon_' . $addon_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// Nonce and capability passed: read the rest.
		$desired  = isset( $_POST['disable'] ) ? (string) wp_unslash( $_POST['disable'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared as string === '1' only; never output, stored raw, or used in SQL.
		$want_off = ( $desired === '1' );

		if ( isset( self::BUILTIN_FEATURE_TOGGLES[ $addon_id ] ) ) {
			// A built-in: flip its flag (Settings::update() writes under its own lock and says whether it committed).
			$flag    = self::BUILTIN_FEATURE_TOGGLES[ $addon_id ];
			$new_val = ! $want_off; // want_off => flag false.
			$toggled = $this->settings->update( [ $flag => $new_val ] );
		} else {
			$toggled = \PerfLocale\Addon\AddonRegistry::set_disabled( $addon_id, $want_off );
		}

		$back = wp_get_referer();
		if ( ! is_string( $back ) || $back === '' ) {
			$back = admin_url( 'admin.php?page=perflocale-integrations' );
		}

		if ( ! $toggled ) {
			$msg = 'addon_toggle_failed';
		} else {
			$msg = $want_off ? 'addon_disabled' : 'addon_enabled';
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'perflocale_msg'   => $msg,
					'perflocale_addon' => rawurlencode( $addon_id ),
				],
				$back
			)
		);
		exit;
	}

	/**
	 * Point the front page and the posts page at the new default language's versions.
	 *
	 * @param object $new_lang New default language object.
	 * @return void
	 */
	private function swap_front_page_to_language( object $new_lang ): void {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$cache   = $plugin->get( 'cache' );
		$manager = new \PerfLocale\Translation\PostTranslationManager( $cache, $this->settings );

		// page_on_front.
		$front_page_id = (int) get_option( 'page_on_front' );

		if ( $front_page_id > 0 ) {
			$translated = $manager->get_translation_id( $front_page_id, $new_lang->slug );

			// Only a published translation may become the front page: Generate Missing Translations creates drafts, and a draft
			// front page breaks the site. Otherwise the option stays on the old page.
			if ( $translated && $translated !== $front_page_id && get_post_status( $translated ) === 'publish' ) {
				// A string, as the Reading screen saves it: an object cache keeps the type, and WooCommerce compares strictly.
				update_option( 'page_on_front', (string) $translated );
			}
		}

		// page_for_posts.
		$blog_page_id = (int) get_option( 'page_for_posts' );

		if ( $blog_page_id > 0 ) {
			$translated = $manager->get_translation_id( $blog_page_id, $new_lang->slug );

			// Same rule: a draft posts page is no posts page.
			if ( $translated && $translated !== $blog_page_id && get_post_status( $translated ) === 'publish' ) {
				update_option( 'page_for_posts', (string) $translated );
			}
		}
	}

	/**
	 * Process the dashboard's quick actions (clear cache, refresh permalinks): POST only, so a GET (an old link, a
	 * prefetch) does no work and shows the screen.
	 *
	 * @return void
	 */
	public function process_dashboard_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['perflocale_dashboard_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'perflocale' ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified next, before any work.
		$action = is_string( $_POST['perflocale_dashboard_action'] ) ? sanitize_key( wp_unslash( $_POST['perflocale_dashboard_action'] ) ) : '';

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		// The nonce names the button's own action (DR-6: a form POST, no confirm page).
		PostGate::require_body_nonce( 'dashboard_' . $action );

		$redirect = admin_url( 'admin.php?page=perflocale' );

		if ( $action === 'clear_cache' ) {
			$plugin = \PerfLocale\Plugin::get_instance();
			$cache  = $plugin->get( 'cache' );

			// PerfLocale's caches only: other plugins' and WordPress's data and flush_all()'s kept state records stay.
			$cleared = ! $cache instanceof \PerfLocale\Cache\CacheManager || $cache->flush_all();

			$redirect = add_query_arg( 'perflocale_notice', $cleared ? 'cache_cleared' : 'cache_not_cleared', $redirect );
		} elseif ( $action === 'flush_permalinks' ) {
			// The deferred flush (one claimer, on the next request's init), asked at most every 10 seconds: repeated clicks
			// make one flush.
			if ( \PerfLocale\Concurrency\Lock::acquire( 'dashboard_flush_permalinks', 10 ) ) {
				update_option( 'perflocale_flush_rules', 1, true );
			}

			$redirect = add_query_arg( 'perflocale_notice', 'permalinks_flushed', $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Apply, reject, undo or keep one held update (admin-post), then return to its screen.
	 *
	 * @param string $kind 'apply', 'reject', 'undo' or 'keep'.
	 * @return void
	 */
	public static function handle_review( string $kind ): void {
		$id   = \PerfLocale\Util\Scalar::int( $_POST['change'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- A non-negative integer through Scalar::int(), never output or stored as text; it scopes the nonce action verified next, and nothing is acted upon before.
		$base = current_user_can( 'perflocale_translate' ) || current_user_can( 'perflocale_manage_translations' );
		$row  = $base && $id > 0 ? ( new \PerfLocale\Database\Repository\PendingChangeRepository() )->find( $id ) : null;

		$action = [
			'apply'  => 'approve',
			'reject' => 'reject',
			'undo'   => 'undo',
			'keep'   => 'keep',
		][ $kind ] ?? '';

		// The row's own right before the nonce; a change the user may not see answers after it as a missing one.
		$may = null !== $row && current_user_can( 'string' === $row['object_type'] ? 'perflocale_manage_translations' : 'perflocale_translate' )
			&& ( \PerfLocale\Automation\ChangeService::may_act_on( $row, $action ) || ( 'undo' === $action && \PerfLocale\Automation\ChangeService::may_see( $row ) ) );
		$can = $base && ( $may || null === $row || ! \PerfLocale\Automation\ChangeService::may_see( $row ) );

		if ( ! $can ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		PostGate::require_body_nonce( 'review_' . $kind, $id );

		if ( ! $may ) {
			wp_die( esc_html__( 'The change no longer exists.', 'perflocale' ), '', [ 'response' => 404 ] );
		}

		if ( 'keep' === $kind ) {
			$outcome = \PerfLocale\Automation\ChangeService::keep( $id, true );
		} elseif ( 'apply' === $kind ) {
			$kses_ok = '1' === \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['kses_ok'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PostGate verified the nonce above. Compared as string === '1' only; never output, stored or used in SQL.
			$edit    = '1' === \PerfLocale\Util\Scalar::str( wp_unslash( $_POST['edit'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PostGate verified the nonce above. Compared as string === '1' only; never output, stored or used in SQL.
			$outcome = \PerfLocale\Automation\ChangeService::approve( $id, null, $kses_ok );
			$link    = $outcome['ok'] && $edit && 'post' === $row['object_type'] ? ObjectLinks::edit_url( $row['object_id'] ) : '';

			if ( '' !== $link ) {
				wp_safe_redirect( $link );
				exit;
			}
		} else {
			$outcome = 'reject' === $kind ? \PerfLocale\Automation\ChangeService::reject( $id ) : \PerfLocale\Automation\ChangeService::undo( $id );
		}

		$url = 'string' === $row['object_type']
			? add_query_arg(
				[
					'page'                     => 'perflocale-strings',
					StringReview::OUTCOME_FLAG => $id,
					'outcome'                  => sanitize_key( $outcome['code'] ),
				],
				admin_url( 'admin.php' )
			)
			: add_query_arg( 'outcome', sanitize_key( $outcome['code'] ), ReviewUpdate::url( $id ) );

		wp_safe_redirect( $url );
		exit;
	}
}
