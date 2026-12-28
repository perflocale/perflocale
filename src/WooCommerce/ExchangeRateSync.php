<?php
/**
 * Automatic exchange rate synchronisation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Background\BackgroundEvents;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches exchange rates on a schedule (the built-in ECB source or a registered provider) and stores them per language.
 */
final class ExchangeRateSync {

	/**
	 * WordPress cron hook name.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'perflocale_exchange_rate_sync';

	/**
	 * Option key for last sync metadata.
	 *
	 * @var string
	 */
	public const LAST_SYNC_OPTION = 'perflocale_exchange_rates_last_sync';

	/**
	 * Dedicated option holding machine-fetched rates keyed by language slug.
	 *
	 * Not in `perflocale_settings`: a sync and a settings save would overwrite each other's writes.
	 *
	 * @var string
	 */
	public const RATES_OPTION = 'perflocale_exchange_rates';

	/**
	 * Built-in provider definitions; `ecb` is fetched by EcbRates.
	 *
	 * @var array<string, array{name: string, needs_key: bool, key_setting: string}>
	 */
	private const PROVIDERS = [
		'ecb' => [
			'name'        => 'European Central Bank',
			'needs_key'   => false,
			'key_setting' => '',
		],
	];

	/**
	 * Available sync intervals, keyed by interval setting slug.
	 *
	 * @var array<string, string>
	 */
	private const INTERVALS = [
		'hourly'         => 'Every Hour',
		'every_2_hours'  => 'Every 2 Hours',
		'every_4_hours'  => 'Every 4 Hours',
		'every_6_hours'  => 'Every 6 Hours',
		'every_8_hours'  => 'Every 8 Hours',
		'every_12_hours' => 'Every 12 Hours',
		'daily'          => 'Once Daily',
		'weekly'         => 'Once Weekly',
		'monthly'        => 'Once Monthly',
	];

	/**
	 * Settings instance.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * This run's EcbRates reason or note, and whether its failure is the store's setup (kept off the breaker).
	 *
	 * @var array{0: string, 1: bool}
	 */
	private array $fetch_note = [ '', false ];

	/**
	 * The last error this sync_rates() call recorded: the manual sync replies with it, not a re-read of the option.
	 *
	 * @var string
	 */
	private string $run_error = '';

	/** Whether this sync_rates() call had no rate to fetch: every other currency has a manual one. */
	private bool $all_manual = false;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register hooks, calling this instance (WcLazyHooks::rates_hooks()).
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		WcLazyHooks::rates_hooks( $this->settings, $this );
	}

	/**
	 * Write-context hooks: the boot reconcile, Action Scheduler's recurring check and the new-base refresh.
	 *
	 * @return void
	 */
	public function register_write_hooks(): void {
		// At init 20: before action_scheduler_init BackgroundEvents cannot see Action Scheduler and picks WP-Cron.
		// The settings-update hook is the main path.
		if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
			$this->reconcile_on_boot();
		} else {
			add_action(
				'init',
				function (): void {
					$this->reconcile_on_boot();
				},
				20
			);
		}

		add_action(
			'action_scheduler_ensure_recurring_actions',
			function (): void {
				$this->ensure_scheduled();
			}
		);

		// ExchangeRateRefresh::HOOK, written out: the refresh class loads only when its event runs.
		add_action( 'perflocale_exchange_rate_refresh', [ ExchangeRateRefresh::class, 'run' ], 10, 2 );
	}

	/**
	 * Check the schedule once per write-context boot; no query while the event is where the engine keeps it.
	 *
	 * Under Action Scheduler a WP-Cron copy is a duplicate, cleared only once Action Scheduler holds the event.
	 *
	 * @return void
	 */
	private function reconcile_on_boot(): void {
		if ( ! (bool) $this->settings->get( 'wc_exchange_rate_auto', false ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}

		$wp_cron = wp_next_scheduled( self::CRON_HOOK );

		if ( BackgroundEvents::is_action_scheduler_engine() ) {
			if ( false === $wp_cron ) {
				return;
			}

			// BackgroundEvents::is_scheduled() counts the WP-Cron copy too,
			// so the check here asks Action Scheduler alone.
			$held = BackgroundEvents::is_scheduled_in_action_scheduler( self::CRON_HOOK );

			if ( ! $held ) {
				$this->schedule_event();
				$held = BackgroundEvents::is_scheduled_in_action_scheduler( self::CRON_HOOK );
			}

			if ( $held ) {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}

			return;
		}

		if ( false !== $wp_cron ) {
			return;
		}

		$this->ensure_scheduled();
	}

	/**
	 * Staleness threshold multiplier applied to the configured interval: one skipped run is tolerated.
	 */
	private const STALE_THRESHOLD_MULTIPLIER = 2;

	/**
	 * Whether the last successful sync is older than the stale threshold.
	 *
	 * @return bool True if rates are stale (or never synced while auto-sync enabled).
	 */
	public function is_stale(): bool {
		if ( ! (bool) $this->settings->get( 'wc_exchange_rate_auto', false ) ) {
			return false;
		}

		$last = get_option( self::LAST_SYNC_OPTION, [] );

		if ( ! is_array( $last ) || empty( $last['timestamp'] ) ) {
			return true;
		}

		$interval = (string) $this->settings->get( 'wc_exchange_rate_interval', 'daily' );
		$seconds  = $this->interval_seconds( $interval );

		return ( time() - (int) $last['timestamp'] ) > ( $seconds * self::STALE_THRESHOLD_MULTIPLIER );
	}

	/**
	 * Whether a sync has anything to fetch: per-language currency on and a stored currency other than the store's that
	 * is not pinned Manual.
	 *
	 * @return bool
	 */
	public function has_sync_targets(): bool {
		if ( ! (bool) $this->settings->get( 'wc_currency_per_lang', false ) ) {
			return false;
		}

		$base = \PerfLocale\Util\Scalar::str( get_option( 'woocommerce_currency', 'USD' ) );

		foreach ( (array) $this->settings->get( 'wc_currencies', [] ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$code = is_string( $row['currency_code'] ?? null ) ? $row['currency_code'] : '';

			if ( '' !== $code && $code !== $base && empty( $row['manual_rate'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the admin screen is a PerfLocale or WooCommerce one.
	 *
	 * @return bool
	 */
	private static function on_shop_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}

		if ( str_contains( $screen->id, 'perflocale' ) ) {
			return true;
		}

		return function_exists( 'wc_get_screen_ids' ) && in_array( $screen->id, (array) wc_get_screen_ids(), true );
	}

	/**
	 * Whether any rate source is wired at all (mirrors do_sync_rates()'s abort condition).
	 *
	 * @return bool True when a sync could actually fetch something.
	 */
	public function has_rate_source(): bool {
		$providers   = $this->get_providers();
		$provider_id = (string) $this->settings->get( 'wc_exchange_rate_provider', '' );

		if ( isset( $providers[ $provider_id ] ) ) {
			return true;
		}

		return has_filter( 'perflocale/woocommerce/exchange_rates_fetched' );
	}

	/**
	 * Resolve a cron-interval slug to a second count.
	 *
	 * @param string $interval Interval slug.
	 * @return int Seconds.
	 */
	private function interval_seconds( string $interval ): int {
		return match ( $interval ) {
			'hourly' => HOUR_IN_SECONDS,
			'every_2_hours' => 2 * HOUR_IN_SECONDS,
			'every_4_hours' => 4 * HOUR_IN_SECONDS,
			'every_6_hours' => 6 * HOUR_IN_SECONDS,
			'every_8_hours' => 8 * HOUR_IN_SECONDS,
			'every_12_hours' => 12 * HOUR_IN_SECONDS,
			'daily' => DAY_IN_SECONDS,
			'weekly' => WEEK_IN_SECONDS,
			'monthly' => 30 * DAY_IN_SECONDS,
			default => DAY_IN_SECONDS,
		};
	}

	/**
	 * Render the stale-rates admin notice for shop managers.
	 *
	 * @return void
	 */
	public function maybe_render_stale_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->is_stale() || ! $this->has_sync_targets() || ! self::on_shop_screen() ) {
			return;
		}

		$last        = (array) get_option( self::LAST_SYNC_OPTION, [] );
		$timestamp   = (int) ( $last['timestamp'] ?? 0 );
		$last_synced = $timestamp > 0
			? human_time_diff( $timestamp ) . ' ' . __( 'ago', 'perflocale' )
			: __( 'never', 'perflocale' );

		// Without a rate source every sync aborts before fetching: say so, not "check WP-Cron".
		$message = $this->has_rate_source()
			? sprintf(
				/* translators: %s: Human-readable time since last sync, or "never". */
				__( 'Exchange rates have not been updated recently (last sync: %s). Check that WP-Cron is running, or sync manually from the Currencies settings.', 'perflocale' ),
				$last_synced
			)
			: sprintf(
				/* translators: %s: Human-readable time since last sync, or "never". */
				__( 'Automatic exchange-rate sync is on, but no rate source is configured, so rates cannot update (last sync: %s). Select the European Central Bank as the rate provider, register a provider with the perflocale/woocommerce/exchange_rate_providers filter, supply rates directly with perflocale/woocommerce/exchange_rates_fetched, or turn auto-sync off in the Currencies settings.', 'perflocale' ),
				$last_synced
			);

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'PerfLocale:', 'perflocale' ),
			esc_html( $message )
		);
	}

	// ------------------------------------------------------------------
	// Cron scheduling
	// ------------------------------------------------------------------

	/**
	 * Register custom cron intervals.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Existing schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function register_schedules( array $schedules ): array {
		return RateSchedules::add( $schedules );
	}

	/**
	 * Map an interval setting slug to its WP-Cron schedule name.
	 *
	 * @param string $interval Interval setting slug.
	 * @return string WP-Cron schedule name.
	 */
	private function cron_schedule_name( string $interval ): string {
		return match ( $interval ) {
			'hourly', 'daily', 'weekly' => $interval,
			'every_2_hours', 'every_4_hours', 'every_6_hours',
			'every_8_hours', 'every_12_hours', 'monthly' => 'perflocale_' . $interval,
			default => 'daily',
		};
	}

	/**
	 * Ensure the cron event is scheduled when auto-sync is enabled.
	 *
	 * @return void
	 */
	private function ensure_scheduled(): void {
		if ( ! (bool) $this->settings->get( 'wc_exchange_rate_auto', false ) ) {
			// Auto-sync disabled - clear any existing schedule.
			$this->unschedule();
			return;
		}

		if ( BackgroundEvents::is_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$this->schedule_event();
	}

	/**
	 * Schedule the recurring sync at the configured interval, in the engine BackgroundEvents picks.
	 *
	 * @return bool Whether the scheduler admitted the event.
	 */
	private function schedule_event(): bool {
		$interval = (string) $this->settings->get( 'wc_exchange_rate_interval', 'daily' );

		if ( ! isset( self::INTERVALS[ $interval ] ) ) {
			$interval = 'daily';
		}

		return BackgroundEvents::enqueue_recurring(
			self::CRON_HOOK,
			time(),
			$this->interval_seconds( $interval ),
			$this->cron_schedule_name( $interval )
		);
	}

	/**
	 * Reschedule when settings change (interval or auto-sync toggle).
	 *
	 * @return void
	 */
	public function maybe_reschedule(): void {
		$this->unschedule();
		$this->ensure_scheduled();
	}

	/**
	 * Clear the scheduled cron event in both back-ends.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		BackgroundEvents::unschedule_recurring( self::CRON_HOOK );
	}

	// ------------------------------------------------------------------
	// Rate fetching
	// ------------------------------------------------------------------

	/**
	 * Cron callback: sync_rates() without its return value.
	 *
	 * @return void
	 */
	public function cron_sync_rates(): void {
		$this->sync_rates();
	}

	/**
	 * Sync exchange rates from the configured provider.
	 *
	 * @return array<string, float> Fetched rates (currency_code => rate), empty on failure.
	 */
	public function sync_rates(): array {
		$this->run_error  = '';
		$this->all_manual = false;

		// During uninstall the options this touches may be partly dropped.
		if ( \PerfLocale\Plugin::is_uninstalling() ) {
			return [];
		}

		if ( ! function_exists( 'get_woocommerce_currency' ) ) {
			$this->log_sync_error( 'WooCommerce is not active.' );
			return [];
		}

		// The breaker covers provider failures only: config errors (no key, no targets) bypass it,
		// as retrying cannot fix them.
		$breaker_key = 'fx_sync';

		if ( \PerfLocale\Concurrency\Breaker::is_open( $breaker_key ) ) {
			$status = \PerfLocale\Concurrency\Breaker::status( $breaker_key );
			$this->log_sync_error(
				sprintf(
				/* translators: %d: seconds until probe */
					'Sync skipped (circuit breaker open; retry in %ds).',
					(int) ( $status['cooldown_remaining'] ?? 0 )
				)
			);
			return [];
		}

		// Serialise ticks so two workers do not both spend provider quota and fire the synced action.
		$result = \PerfLocale\Concurrency\Lock::with(
			'exchange_rate_sync',
			5 * MINUTE_IN_SECONDS,
			function (): array {
				return $this->do_sync_rates();
			}
		);

		// Lock held: another tick is in flight and records the breaker outcome.
		return $result ?? [];
	}

	/**
	 * Keep stored rates the current reply did not cover: an omission means "unchanged", not "gone".
	 *
	 * Only while the base and the language's currency match the last record, from that record's own pairs.
	 * See docs-ai/11-code-rationale.md, "ExchangeRateSync: carried rates".
	 *
	 * @param array<string, float> $fresh          Rates resolved from this reply.
	 * @param array<string, mixed> $currencies     Per-language currency config.
	 * @param string               $base_currency  Store base currency.
	 * @return array<string, float>|null Fresh rates, plus any still-valid carried ones; null when the record could not be read.
	 */
	private function carry_forward_rates( array $fresh, array $currencies, string $base_currency ): ?array {
		// This request's `notoptions` may predate another request's sync that created the rows:
		// unlist both (the rates row is written next).
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && ( isset( $notoptions[ self::LAST_SYNC_OPTION ] ) || isset( $notoptions[ self::RATES_OPTION ] ) ) ) {
			\PerfLocale\Database\NotOptions::unlist( [ self::LAST_SYNC_OPTION, self::RATES_OPTION ] );
		}

		$read = \PerfLocale\Database\OptionRead::of( self::LAST_SYNC_OPTION );

		if ( $read->failed ) {
			return null;
		}

		$last = null === $read->bytes ? [] : (array) maybe_unserialize( $read->bytes );

		// Base changed (or never recorded): never mix two bases in one map.
		if ( (string) ( $last['base'] ?? '' ) !== $base_currency ) {
			return $fresh;
		}

		// Numbers and their currencies from the same record; a record without slug_rates has no bound pair.
		$previous = is_array( $last['slug_rates'] ?? null ) ? $last['slug_rates'] : [];
		$codes    = (array) ( $last['codes'] ?? [] );
		$carried  = [];

		foreach ( $currencies as $slug => $config ) {
			$slug = (string) $slug;
			$code = (string) ( $config['currency_code'] ?? '' );

			// This reply covered it (the fresh value wins), or no rate is needed.
			if ( isset( $fresh[ $slug ] ) || $code === '' || $code === $base_currency ) {
				continue;
			}

			// The recorded rate of this currency, under whichever slug it was synced (a rename keeps it).
			foreach ( array_keys( $codes, $code, true ) as $synced ) {
				$rate = $previous[ $synced ] ?? null;

				if ( is_numeric( $rate ) && is_finite( (float) $rate ) && (float) $rate > 0 ) {
					$carried[ $slug ] = (float) $rate;
					break;
				}
			}
		}

		// Union, not array_merge(), which renumbers integer-like slugs. Fresh rates win.
		return $fresh + $carried;
	}

	/**
	 * Body of sync_rates(); the caller holds the `exchange_rate_sync` lock (sync_rates(), ExchangeRateRefresh::run()).
	 *
	 * @internal
	 * @return array<string, float> Fetched rates (currency_code => rate),
	 *                              empty on failure.
	 */
	public function do_sync_rates(): array {
		$breaker_key = 'fx_sync';

		// Track recurring-handler timing for the Jobs admin panel.
		$started_at       = time();
		$this->fetch_note = [ '', false ];

		// Captured up front so a blog switch mid-sync cannot write one blog's rates into another.
		$origin_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		// Raw option, not get_woocommerce_currency(): MultiCurrency filters that to the language's currency. Read past
		// the caches: a rate fetched for a failed or stale read would be stored for the wrong store currency.
		$read          = \PerfLocale\Database\OptionRead::of( 'woocommerce_currency' );
		$base_currency = $read->failed ? '' : CurrencyRows::store_base( $read->bytes );

		if ( '' === $base_currency || ! CurrencyRows::known_base( $base_currency ) ) {
			$this->log_sync_error( 'Sync stopped: the store currency (woocommerce_currency) could not be read or is not a currency WooCommerce knows. Nothing was changed.' );
			return [];
		}

		// Per-language currency, auto-sync and the rows from one read of the stored settings, not this request's copy.
		$read = \PerfLocale\Database\OptionRead::of( 'perflocale_settings' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_option()'s own filter for this option, as SettingsWriter::from_row().
		$settings = $read->failed || null === $read->bytes ? null : apply_filters( 'option_perflocale_settings', maybe_unserialize( $read->bytes ), 'perflocale_settings' );

		if ( ! is_array( $settings ) ) {
			$this->log_sync_error( 'Sync stopped: the PerfLocale settings could not be read. Nothing was changed.' );
			return [];
		}

		if ( empty( $settings['wc_currency_per_lang'] ) || empty( $settings['wc_exchange_rate_auto'] ) ) {
			$this->log_sync_error( 'Sync stopped: currency per language or auto-sync is off. Nothing was fetched.' );
			return [];
		}

		if ( $this->blog_switched( $origin_blog_id ) ) {
			return [];
		}
		$providers   = $this->get_providers();
		$provider_id = (string) $this->settings->get( 'wc_exchange_rate_provider', '' );
		$provider    = $providers[ $provider_id ] ?? null;

		// Abort only when neither a registered provider nor the exchange_rates_fetched filter is
		// wired: a site may supply rates through the filter alone.
		$has_rate_filter = has_filter( 'perflocale/woocommerce/exchange_rates_fetched' );

		if ( null === $provider && ! $has_rate_filter ) {
			$this->log_sync_error(
				$provider_id === ''
					? 'No exchange-rate provider configured. Register one via the perflocale/woocommerce/exchange_rate_providers filter, or supply rates directly with perflocale/woocommerce/exchange_rates_fetched.'
					: 'Unknown provider: the selected exchange-rate provider is not registered.'
			);
			return [];
		}

		// Resolve API key.
		$api_key = '';

		if ( null !== $provider && ! empty( $provider['needs_key'] ) && ! empty( $provider['key_setting'] ) ) {
			$api_key = (string) $this->settings->get( $provider['key_setting'], '' );

			if ( $api_key === '' ) {
				$this->log_sync_error( 'API key missing for the selected exchange-rate provider.' );
				return [];
			}
		}

		// Target codes from the per-language config, with entries for languages added since the last save.
		$currencies = is_array( $settings['wc_currencies'] ?? null ) ? $settings['wc_currencies'] : [];
		$plugin     = \PerfLocale\Plugin::get_instance();

		if ( $plugin->has( 'cache' ) ) {
			$lang_repo = new \PerfLocale\Database\Repository\LanguageRepository( $plugin->get( 'cache' ) );
			$all_langs = $lang_repo->get_active();

			foreach ( $all_langs as $lang ) {
				if ( ! isset( $currencies[ $lang->slug ] ) ) {
					$currencies[ $lang->slug ] = [
						'currency_code' => $base_currency,
						'exchange_rate' => 1.0,
					];
				}
			}
		}

		$target_codes = [];
		$has_non_base = false;

		foreach ( $currencies as $config ) {
			$code = $config['currency_code'] ?? '';

			if ( $code === '' || $code === $base_currency ) {
				continue;
			}

			$has_non_base = true;

			// Manual-rate currencies are not fetched: the overrides loop below discards them anyway.
			if ( empty( $config['manual_rate'] ) ) {
				$target_codes[ $code ] = true;
			}
		}

		if ( empty( $target_codes ) ) {
			// Every non-base currency is manual (valid) versus none at all.
			if ( $has_non_base ) {
				// All manual: record a successful sync so is_stale() does not warn forever.
				$record = [
					'timestamp' => time(),
					'rates'     => [],
					'base'      => $base_currency,
				];
				update_option( self::LAST_SYNC_OPTION, $record, false );

				if ( ! self::stored_as( self::LAST_SYNC_OPTION, $record ) ) {
					$this->log_sync_error( 'The sync record could not be saved. Sync again.' );

					return [];
				}

				$this->all_manual = true;

				return [];
			}

			$this->log_sync_error(
				sprintf(
					/* translators: %s: store currency code. */
					__( 'Nothing to sync: every language uses the store currency (%s). In the exchange rate table, enter another currency for a language, then save the settings and sync again.', 'perflocale' ),
					1 === preg_match( '/^[A-Z]{3}\z/', $base_currency ) ? $base_currency : '?'
				)
			);
			return [];
		}

		// Without a provider the filter below is the only source.
		$rates = null !== $provider
			? $this->fetch_rates( $provider_id, $provider, $base_currency, array_keys( $target_codes ), $api_key )
			: [];

		if ( $this->blog_switched( $origin_blog_id ) ) {
			return [];
		}

		try {
			/**
			 * Filter fetched exchange rates before they are saved.
			 *
			 * @param array<string, float> $rates Currency code => rate.
			 * @param string $base_currency WooCommerce base currency.
			 * @param string $provider_id Selected provider ID.
			 */
			$rates = (array) apply_filters( 'perflocale/woocommerce/exchange_rates_fetched', $rates, $base_currency, $provider_id );
		} catch ( \Throwable $e ) {
			// A rate source too: its exception text is never kept. Logged below, after the blog check.
			$rates            = [];
			$this->fetch_note = [ self::provider_error( $e ), false ];
		}

		// Rechecked here: this filter may switch blogs and not switch back.
		if ( $this->blog_switched( $origin_blog_id ) ) {
			return [];
		}

		if ( empty( $rates ) ) {
			// Names only PerfLocale's own provider: a registered one's label is not ours to store.
			$source = null === $provider ? 'the exchange_rates_fetched filter' : ( self::PROVIDERS[ $provider_id ]['name'] ?? 'the selected exchange-rate provider' );
			$this->log_sync_error( $this->fetch_note[0] !== '' ? $this->fetch_note[0] : 'No rates returned from ' . $source . '.' );

			// Provider failure: feed the breaker. A setup fault (an unpublished currency) is not retried away.
			if ( ! $this->fetch_note[1] ) {
				\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, 'fetch_empty' );
			}

			return [];
		}

		// Not record_success() yet: a non-empty reply can still be all invalid, and must still trip the breaker.
		$rate_overrides = [];
		$rejected       = [];
		$accepted       = [];

		foreach ( $currencies as $slug => $config ) {
			$code = $config['currency_code'] ?? '';

			if ( $code === '' || $code === $base_currency ) {
				continue;
			}

			// Manual rates win, matching the read-side merge in MultiCurrency.
			if ( ! empty( $config['manual_rate'] ) ) {
				continue;
			}

			// Not isset(): a null rate is a provider fault to report.
			if ( ! array_key_exists( $code, $rates ) ) {
				continue;
			}

			$raw = $rates[ $code ];

			// Arbitrary input: a bare (float) cast turns 'unavailable' into 0.0 and '4,2513' into 4.0.
			if ( ! is_scalar( $raw ) || ! is_numeric( $raw ) ) {
				$rejected[] = $code;
				continue;
			}

			// Stored unrounded: 6 decimals put IDR -> EUR (0.0000495) about 1% off; amounts round at the price decimals.
			$value = MultiCurrency::usable_rate( $raw );

			if ( null === $value ) {
				$rejected[] = $code;
				continue;
			}

			$rate_overrides[ $slug ] = $value;
			$accepted[ $code ]       = $value;
		}

		// One stored message: the rejected rates, then the source's note (currencies it does not publish).
		$notes = [];

		if ( $rejected !== [] ) {
			// Codes only, never the value: a provider can return its error text (a key, a URL) in place of a rate.
			$codes = array_map( static fn( $code ): string => 1 === preg_match( '/^[A-Z]{3}\z/', (string) $code ) ? (string) $code : '?', $rejected );

			$notes[] = sprintf(
				/* translators: %s: comma-separated currency codes whose rate was rejected. */
				__( 'Ignored invalid exchange rates (must be a positive number): %s', 'perflocale' ),
				implode( ', ', $codes )
			);
		}

		if ( $this->fetch_note[0] !== '' ) {
			$notes[] = $this->fetch_note[0];
		}

		if ( $notes !== [] ) {
			$this->log_sync_error( implode( ' ', $notes ) );
		}

		// Every target currency came back invalid: a provider fault, not a success.
		if ( $rate_overrides === [] && $rejected !== [] ) {
			\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, 'fetch_invalid' );
			return [];
		}

		// Past validation: the run counts as a success here, not before.
		\PerfLocale\Concurrency\Breaker::record_success( $breaker_key );

		// No currency in use came back: nothing to store, not a success.
		if ( [] === $rate_overrides ) {
			$this->log_sync_error( '' !== $this->fetch_note[0] ? $this->fetch_note[0] : 'The reply had no rate for the currencies in use. Nothing was changed.' );
			return [];
		}

		// The option is written whole: carry forward rates this reply omitted.
		$rate_overrides = $this->carry_forward_rates( $rate_overrides, $currencies, $base_currency );

		// Dedicated option, not autoloaded (see RATES_OPTION); the record names its pairs only once the rates are stored.
		if ( null !== $rate_overrides ) {
			update_option( self::RATES_OPTION, $rate_overrides, false );
		}

		if ( null === $rate_overrides || ! self::stored_as( self::RATES_OPTION, $rate_overrides ) ) {
			$this->log_sync_error( 'The synced rates could not be saved. The old rates are unchanged. Sync again.' );
			return [];
		}

		// The currency each slug's rate was fetched for, read by carry_forward_rates().
		$synced_codes = [];

		foreach ( $currencies as $code_slug => $code_config ) {
			$code_for_slug = (string) ( $code_config['currency_code'] ?? '' );

			if ( $code_for_slug !== '' ) {
				$synced_codes[ (string) $code_slug ] = $code_for_slug;
			}
		}

		// Last sync metadata. No provider id (an unregistered one is imported text); validated rates only (a reply can hold rejected text).
		$record = [
			'timestamp'  => time(),
			'rates'      => $accepted,
			'base'       => $base_currency,
			'codes'      => $synced_codes,
			'slug_rates' => $rate_overrides,
		];
		$before = get_option( self::LAST_SYNC_OPTION, [] );
		update_option( self::LAST_SYNC_OPTION, $record, false );
		$recorded = self::stored_as( self::LAST_SYNC_OPTION, $record );

		if ( ! $recorded ) {
			$this->log_sync_error( 'The sync record could not be saved, so the new rates do not apply yet. Sync again.' );
			return [];
		}

		$paired = static fn( $row ): array => is_array( $row ) ? [ $row['base'] ?? null, $row['codes'] ?? null, $row['slug_rates'] ?? null ] : [];

		// Compared by value: carried rates may move in the map. The timestamp changes on every run.
		if ( $paired( $before ) != $paired( $record ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Key order does not count.
			self::clear_widget_cache();
		}

		// A clean run retires the last error, here under the sync lock on this site (not before the lock, as a miss syncs nothing).
		if ( [] === $notes ) {
			delete_option( 'perflocale_exchange_rate_last_error' );
		}

		/** @hook perflocale/woocommerce/exchange_rates_synced Fires after the rates and their record are stored (both read back). */
		do_action( 'perflocale/woocommerce/exchange_rates_synced', $rates, $base_currency, $provider_id );

		// Completion and duration for the Jobs panel, on a successful sync only.
		if ( ! empty( $rates ) ) {
			\PerfLocale\Background\BackgroundEvents::record_run( self::CRON_HOOK, $started_at );
		}

		return $rates;
	}

	/**
	 * Clear WooCommerce's cached product widgets, which hold converted prices without an expiry, as WooCommerce does when a
	 * product is saved (WC_Widget::flush_widget_cache()). Only a persistent object cache keeps them.
	 *
	 * @internal Also called when a currency setting or the store currency changes.
	 * @since 1.0.8.3
	 *
	 * @return void
	 */
	public static function clear_widget_cache(): void {
		$factory = $GLOBALS['wp_widget_factory'] ?? null;

		if ( ! wp_using_ext_object_cache() || ! $factory instanceof \WP_Widget_Factory ) {
			return;
		}

		foreach ( $factory->widgets as $widget ) {
			if ( is_a( get_class( $widget ), 'WC_Widget', true ) && method_exists( $widget, 'flush_widget_cache' ) ) {
				$widget->flush_widget_cache();
			}
		}
	}

	/**
	 * Whether a just-written sync option's row holds exactly this value, read past the caches: update_option() false also means "unchanged".
	 *
	 * @param string       $option Option name.
	 * @param array<mixed> $value  Value.
	 * @return bool
	 */
	private static function stored_as( string $option, array $value ): bool {
		wp_cache_delete( $option, 'options' );
		$read = \PerfLocale\Database\OptionRead::of( $option );

		return ! $read->failed && serialize( $value ) === $read->bytes; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The bytes update_option() stores for an array.
	}

	/**
	 * Whether the request left the blog the sync started on; the abort is logged on that blog, nothing on this one.
	 *
	 * @param int $origin_blog_id Blog id at the start of the sync.
	 * @return bool
	 * @phpstan-impure Callbacks between two calls may switch blogs.
	 */
	private function blog_switched( int $origin_blog_id ): bool {
		if ( ! is_multisite() || $origin_blog_id <= 0 || $origin_blog_id === (int) get_current_blog_id() ) {
			return false;
		}

		switch_to_blog( $origin_blog_id );
		$this->log_sync_error( 'Aborting sync: blog context changed mid-request.' );
		restore_current_blog();

		return true;
	}

	/**
	 * Fetch rates from the selected provider.
	 *
	 * @param string                                                                               $provider_id Provider slug.
	 * @param array{name: string, needs_key: bool, key_setting: string, fetch_callback?: callable} $provider Provider definition.
	 * @param string                                                                               $base Base currency code.
	 * @param array<int, string>                                                                   $targets Target currency codes.
	 * @param string                                                                               $api_key API key (empty if not needed).
	 * @return array<string, float> Currency code => exchange rate.
	 * @phpstan-impure Sets $fetch_note.
	 */
	private function fetch_rates( string $provider_id, array $provider, string $base, array $targets, string $api_key ): array {
		// Allow custom providers to supply a callback.
		if ( isset( $provider['fetch_callback'] ) && is_callable( $provider['fetch_callback'] ) ) {
			try {
				return (array) call_user_func( $provider['fetch_callback'], $base, $targets, $api_key );
			} catch ( \Throwable $e ) {
				// Logged by the caller after its blog check.
				$this->fetch_note = [ self::provider_error( $e ), false ];
				return [];
			}
		}

		if ( $provider_id === 'ecb' ) {
			require_once __DIR__ . '/EcbRates.php';
			[ $rates, $note, $setup ] = EcbRates::fetch( $base, $targets );
			$this->fetch_note         = [ $note, $setup ];

			return $rates;
		}

		return [];
	}

	/**
	 * A rate source's exception as stored text: its class and integer code only (the message can carry the key in any encoding).
	 *
	 * @param \Throwable $e The exception.
	 * @return string
	 */
	private static function provider_error( \Throwable $e ): string {
		$class = get_class( $e );
		$parts = 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_\\\\]{0,127}$/', $class ) ? [ $class ] : [];

		if ( is_int( $e->getCode() ) && 0 !== $e->getCode() ) {
			$parts[] = 'code ' . $e->getCode();
		}

		return 'Custom provider error' . ( [] === $parts ? '.' : ' (' . implode( ', ', $parts ) . ').' );
	}

	/**
	 * Log a sync error (debug mode only) and store it for the admin UI.
	 *
	 * Callers pass fixed text, codes and numbers only, never provider text; the mask is defence.
	 *
	 * @param string $message Error message.
	 * @return void
	 */
	private function log_sync_error( string $message ): void {
		$message         = \PerfLocale\Util\SecretMasker::mask( $message );
		$this->run_error = $message;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'PerfLocale Exchange Rate Sync: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		// Written only when the message changes: an unwired site fails every run. Do not unschedule
		// here: wiring a rate source is a code change that fires no settings save.
		// See docs-ai/11-code-rationale.md, "ExchangeRateSync: last error write".
		$existing = get_option( 'perflocale_exchange_rate_last_error', [] );

		// Rewritten after a later sync, or Site Health reads the old timestamp as resolved.
		if ( is_array( $existing ) && true === ( $existing['safe'] ?? null ) && ( $existing['message'] ?? null ) === $message ) {
			$last = get_option( self::LAST_SYNC_OPTION, [] );

			$then    = is_int( $existing['timestamp'] ?? null ) ? $existing['timestamp'] : 0;
			$last_ts = is_array( $last ) && is_int( $last['timestamp'] ?? null ) ? $last['timestamp'] : 0;

			if ( $then >= $last_ts ) {
				return;
			}
		}

		update_option(
			'perflocale_exchange_rate_last_error',
			[
				'timestamp' => time(),
				'message'   => $message,
				// Site Health shows `message` only from rows with this mark: older rows kept provider text.
				'safe'      => true,
			],
			false
		);
	}

	// ------------------------------------------------------------------
	// Public accessors (for admin UI)
	// ------------------------------------------------------------------

	/**
	 * The last fetch's note on currencies the source does not publish ('' when none).
	 *
	 * @return string
	 */
	public function fetch_note(): string {
		return $this->fetch_note[0];
	}

	/**
	 * Whether this sync_rates() call had no rate to fetch, which is no error.
	 *
	 * @return bool
	 */
	public function all_manual(): bool {
		return $this->all_manual;
	}

	/**
	 * This sync_rates() call's own error ('' when none): never the stored option, which another run or site may hold.
	 *
	 * @return string
	 */
	public function run_error(): string {
		return $this->run_error;
	}

	/**
	 * Get all available providers (built-in + custom via filter).
	 *
	 * @return array<string, array{name: string, needs_key: bool, key_setting: string}>
	 */
	public function get_providers(): array {
		/**
		 * Filter exchange rate providers.
		 *
		 * Each takes name, needs_key, key_setting and fetch_callback( $base, $targets, $key ) returning code => rate.
		 *
		 * @param array<string, array> $providers Provider definitions.
		 */
		return (array) apply_filters( 'perflocale/woocommerce/exchange_rate_providers', self::PROVIDERS );
	}

	/**
	 * Get available sync intervals.
	 *
	 * @return array<string, string> Key => label.
	 */
	public static function get_intervals(): array {
		return self::INTERVALS;
	}

	/**
	 * Get the last sync metadata.
	 *
	 * @return array{timestamp: int, rates: array<string, float>, base: string}|array{}
	 */
	public static function get_last_sync(): array {
		$data = get_option( self::LAST_SYNC_OPTION, [] );

		return is_array( $data ) ? $data : [];
	}
}
