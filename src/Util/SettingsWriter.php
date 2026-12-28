<?php
/**
 * Settings writes: sanitize and the locked save behind Settings::update().
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Util;

use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on the first Settings::update() or sanitize(), so a page view does not compile it.
 *
 * @internal
 */
final class SettingsWriter {

	private const OPTION_KEY = 'perflocale_settings';

	/**
	 * Writes save() tries; each lost compare-and-set re-reads the row.
	 */
	private const WRITE_ATTEMPTS = 5;

	/**
	 * Settings stored as slug => row maps (a list or a field map of scalars), sanitized by sanitize_nested_array().
	 */
	private const NESTED_MAPS = [ 'wc_currencies', 'language_fallbacks' ];

	/**
	 * Keys that decide a price together, sanitized in each write attempt: resolved against, and kept as, the row that attempt read.
	 */
	public const AT_WRITE = [ 'wc_currencies', 'wc_exchange_rate_auto', 'wc_currency_per_lang', 'wc_exchange_rate_provider', 'wc_exchange_rate_interval' ];

	/**
	 * The currency edit's refusal in the last update(): [ whole ('', 'store-currency' or 'stored-map'), refused rows ] (CurrencyRows).
	 *
	 * @var array{0: string, 1: array<string, array{0: string, 1: string, 2: string}>}
	 */
	private static array $currency = [ '', [] ];

	/**
	 * Why the last update() left out url_mode and language_domains (DomainGuard reasons); [] when it did not.
	 *
	 * @var array<int, string>
	 */
	private static array $domain_refusal = [];

	/**
	 * Whether the last update() saved nothing because the stored settings could not be read.
	 *
	 * @var bool
	 */
	private static bool $unread = false;

	/**
	 * Whether a save is at one of its writes or hooks now: a save made there is inside it.
	 *
	 * @var bool
	 */
	private static bool $writing = false;

	/**
	 * The URL mode and domain map the last write_row() stored after the filters; null when it settled none.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $settled = null;

	/**
	 * Bind the writer to one Settings instance.
	 *
	 * @param Settings $settings Settings instance.
	 * @param \Closure $load     Settings::load() on that instance.
	 * @param \Closure $remember Stores the saved settings as the instance memo.
	 * @phpstan-param \Closure(array<string, mixed>): array<string, mixed> $load
	 * @phpstan-param \Closure(array<string, mixed>): void $remember
	 */
	public function __construct( private Settings $settings, private \Closure $load, private \Closure $remember ) {}

	/**
	 * Sanitize values, merge them onto the stored row and save under the settings lock.
	 *
	 * Not named update(): an older Settings or writer file left behind by a copy then stops with an error, storing nothing.
	 * A \Closure value is built in each write attempt, while Settings::get() answers from the row that attempt read.
	 *
	 * @param array<string, mixed> $values Raw values; a \Closure value is composed from the stored settings.
	 * @return array{ok: bool, noop: bool, merged: array<string, mixed>, current: array<string, mixed>, refused: array<int, string>}|null Null when another save held the lock.
	 */
	public function save( array $values ): ?array {
		self::$domain_refusal = [];
		self::$unread         = false;
		self::$currency       = [ '', [] ];

		$late      = array_filter( $values, static fn( mixed $value, int|string $key ): bool => $value instanceof \Closure || in_array( $key, self::AT_WRITE, true ), ARRAY_FILTER_USE_BOTH );
		$sanitized = $this->sanitize( array_diff_key( $values, $late ) );

		// Locked read-modify-write: concurrent saves would overwrite each other's keys.
		$result = \PerfLocale\Concurrency\Lock::with(
			'settings_update',
			10,
			function () use ( $sanitized, $late ): array {
				// A save refused before its first write reports no reason an earlier save left.
				\PerfLocale\Database\OptionWriter::clear_failure( self::OPTION_KEY );

				// Fresh read plus compare-and-set: see docs-ai/11-code-rationale.md, "Settings: update read and write".
				for ( $attempt = 0; ; $attempt++ ) {
					$this->settings->reset_cache();
					wp_cache_delete( self::OPTION_KEY, 'options' );
					wp_cache_delete( 'alloptions', 'options' );

					$pending              = ! self::$writing && class_exists( \PerfLocale\Admin\DomainRows::class, false ) ? \PerfLocale\Admin\DomainRows::pending() : [];
					self::$domain_refusal = [];

					// The merge and comparison must use the same read, including after a lost write.
					$read   = \PerfLocale\Database\OptionRead::of( self::OPTION_KEY );
					$stored = null === $read->bytes ? false : maybe_unserialize( $read->bytes );

					// A row that reads but is no array is overwritten, as update_option() does.
					$row = is_array( $stored ) ? $stored : [];

					self::$currency = [ '', [] ];

					if ( $read->failed ) {
						self::$unread = true;

						if ( isset( $sanitized['url_mode'] ) || isset( $sanitized['language_domains'] ) || [] !== $pending ) {
							self::$domain_refusal = [ 'busy' ];
						}

						return [
							'ok'      => false,
							'noop'    => false,
							'merged'  => [],
							'current' => [],
							'refused' => [],
						];
					}

					$current = $this->from_row( $row );

					$values = [] === $late ? $sanitized : array_merge( $sanitized, $this->at_write( $late, $current ) );
					$edit   = $values['wc_currencies'] ?? null;

					// Currency rows over bytes that do not decode prove nothing (rule 23): the whole save is unread.
					if ( $edit instanceof \PerfLocale\WooCommerce\CurrencyRows && null !== $read->bytes && ! is_array( $stored ) ) {
						self::$unread = true;

						return [
							'ok'      => false,
							'noop'    => false,
							'merged'  => [],
							'current' => [],
							'refused' => [],
						];
					}

					// The currency table is judged on the row read here (CurrencyRows): the form's auto-sync goes with it, and
					// a table refused whole keeps the stored auto-sync of any caller (the two decide the price together).
					if ( $edit instanceof \PerfLocale\WooCommerce\CurrencyRows ) {
						unset( $values['wc_currencies'] );
						$patch = $edit->resolve( $current );
						$bad   = '' !== $edit->whole() || [] !== $edit->refused();

						// The form's patch carries its own; a refused map keeps the stored one.
						if ( 'form' === $edit->origin || $bad ) {
							unset( $values['wc_exchange_rate_auto'] );
						}

						// Over kept rows nothing may start to price: a file's switch, provider and interval go with its table, and a
						// form does not switch on what is off.
						if ( $bad && 'form' !== $edit->origin ) {
							$values = array_diff_key( $values, array_flip( self::AT_WRITE ) );
						} elseif ( $bad && empty( $current['wc_currency_per_lang'] ) ) {
							unset( $values['wc_currency_per_lang'] );
						}

						$values        += $patch;
						self::$currency = [ $edit->whole(), $edit->refused() ];
					}

					[ $applied, $refused ] = \PerfLocale\Util\OutboundUrl::provider_address_rules( $this->settings, $current, $values );

					// A new GeoIP database path is checked again here: its file may have changed since the caller's check.
					if ( isset( $applied['geo_database_path'] ) && $applied['geo_database_path'] !== ( $current['geo_database_path'] ?? '' ) ) {
						require_once __DIR__ . '/../Router/Geo/GeoFileCheck.php';
						$applied = \PerfLocale\Router\Geo\GeoFileCheck::at_write( $applied, $current );
					}

					// A changed domain map or URL mode (any caller), or the form's rows: judged on what is stored now.
					if ( [] !== $pending || self::host_change( $current, $applied ) ) {
						require_once __DIR__ . '/../Admin/DomainGuard.php';
						[ $applied, self::$domain_refusal ] = \PerfLocale\Admin\DomainGuard::at_write( $current, $applied, $pending );
					}

					$merged  = array_merge( $current, $applied );
					$written = $this->write_row( $merged, $read->bytes, $stored, $current );

					if ( null !== $written || $attempt + 1 >= self::WRITE_ATTEMPTS ) {
						break;
					}
				}

				$saved = true === $written;

				// The stored URL mode and domain map, in place (key order is part of the stored bytes).
				foreach ( $saved && null !== $this->settled ? $this->settled : [] as $key => $value ) {
					$merged[ $key ] = $value;
				}

				// Memo only what is stored: a failed write must not leave get() ahead of the database.
				if ( (bool) $saved ) {
					( $this->remember )( $merged );
				} elseif ( $merged === $current ) {
					// A no-op save: the merged value is already stored.
					( $this->remember )( $merged );
				}

				// Flush rewrite rules only when a URL-affecting setting changed.
				if ( (bool) $saved && $this->url_affecting_change( $current, $merged ) ) {
					self::around( static fn() => update_option( 'perflocale_flush_rules', 1, true ) );
				}

				return [
					'ok'      => (bool) $saved,
					'noop'    => $merged === $current,
					'merged'  => $merged,
					'current' => $current,
					'refused' => $refused,
				];
			}
		);

		// The form's domain rows apply to this write only: a later update in the request keeps its own map, one inside it leaves them.
		if ( ! self::$writing && class_exists( \PerfLocale\Admin\DomainRows::class, false ) ) {
			\PerfLocale\Admin\DomainRows::written( self::$domain_refusal );
		}

		if ( is_array( $result ) && true === ( $result['ok'] ?? null ) && is_array( $result['current'] ?? null ) && is_array( $result['merged'] ?? null ) && self::host_change( $result['current'], $result['merged'] ) ) {
			$mode = $result['merged']['url_mode'] ?? '';

			/**
			 * Fires after a stored change of the language domains or of a host URL mode (domain or subdomain), once the
			 * settings lock is released: for DNS, certificate and CDN automation.
			 *
			 * @hook perflocale/language_domains/changed
			 * @since 1.0.8.1
			 * @param array<string, string> $new  Slug => domain now stored.
			 * @param array<string, string> $old  Slug => domain before.
			 * @param string                $mode URL mode now stored.
			 */
			self::around( static fn() => do_action( 'perflocale/language_domains/changed', self::domains( $result['merged'] ), self::domains( $result['current'] ), is_string( $mode ) ? $mode : '' ) );
		}

		// Content ReSync stored on by this write: its starting points are queued after the lock is released.
		if ( is_array( $result ) && true === $result['ok'] && is_array( $result['current'] ) && empty( $result['current']['resync_enabled'] ) && is_array( $result['merged'] ) && ! empty( $result['merged']['resync_enabled'] ) ) {
			self::around( static fn() => \PerfLocale\Resync\StartPoints::after_switch_on( $result['current'] ) );
		}

		/** @var array{ok: bool, noop: bool, merged: array<string, mixed>, current: array<string, mixed>, refused: array<int, string>}|null $result */
		return $result;
	}

	/**
	 * The late values built and sanitized on this attempt's row: get() answers from it, then forgets it (memos derived
	 * from it must not outlive the write).
	 *
	 * @param array<string, mixed> $late    Closures and AT_WRITE values.
	 * @param array<string, mixed> $current Settings the attempt read.
	 * @return array<string, mixed>
	 */
	private function at_write( array $late, array $current ): array {
		( $this->remember )( $current );

		try {
			return $this->sanitize( array_map( static fn( mixed $value ): mixed => $value instanceof \Closure ? $value() : $value, $late ) );
		} finally {
			$this->settings->reset_cache();
		}
	}

	/**
	 * Whether the last update() saved nothing because the stored settings could not be read.
	 *
	 * @return bool
	 */
	public static function last_update_unread(): bool {
		return self::$unread;
	}

	/**
	 * Why the last update() left out the URL mode and the language domains; [] when it did not.
	 *
	 * @return array<int, string>
	 */
	public static function last_domain_refusal(): array {
		return self::$domain_refusal;
	}

	/**
	 * Slug => domain of these settings, string values only.
	 *
	 * @param array<mixed> $settings Settings.
	 * @return array<string, string>
	 */
	private static function domains( array $settings ): array {
		$out = [];

		foreach ( is_array( $settings['language_domains'] ?? null ) ? $settings['language_domains'] : [] as $slug => $host ) {
			if ( is_string( $host ) ) {
				$out[ (string) $slug ] = $host;
			}
		}

		return $out;
	}

	/**
	 * Whether these values change the language domains, or switch the URL mode to or from a host mode.
	 *
	 * @param array<mixed> $before Settings before.
	 * @param array<mixed> $after  Values written (keys absent: unchanged).
	 * @return bool
	 */
	private static function host_change( array $before, array $after ): bool {
		$old = $before['url_mode'] ?? null;
		$new = array_key_exists( 'url_mode', $after ) ? $after['url_mode'] : $old;

		return ( array_key_exists( 'language_domains', $after ) && $after['language_domains'] !== ( $before['language_domains'] ?? null ) )
			|| ( $new !== $old && ( in_array( $new, [ 'domain', 'subdomain' ], true ) || in_array( $old, [ 'domain', 'subdomain' ], true ) ) );
	}

	/**
	 * Apply the option filter as get_option() does, keeping the stored host settings for DomainGuard.
	 *
	 * The currency group stays as the row holds it too: its rows are judged on the bytes the write compares.
	 *
	 * @param array<mixed> $row Stored settings.
	 * @return array<string, mixed>
	 */
	private function from_row( array $row ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's option filter.
		$filtered = apply_filters( 'option_perflocale_settings', $row, self::OPTION_KEY );
		$values   = \PerfLocale\Admin\Typed::map( is_array( $filtered ) ? array_replace( $row, $filtered ) : $row );

		$defaults = $this->settings->get_defaults();
		$raw      = $this->host_pair( $row );

		foreach ( self::AT_WRITE as $key ) {
			$raw[ $key ] = array_key_exists( $key, $row ) ? $row[ $key ] : ( $defaults[ $key ] ?? null );
		}

		return ( $this->load )( array_replace( $values, $raw ) );
	}

	/**
	 * Write only while the row still holds the bytes used for this merge.
	 *
	 * @param array<string, mixed> $merged   Settings to store.
	 * @param string|null          $expected Row bytes, null for a confirmed absence.
	 * @param mixed                $stored   Stored option before defaults, as get_option() gives it (false when absent).
	 * @param array<string, mixed> $current  Settings before the merge.
	 * @return bool|null True on success, false for no change, null to retry.
	 */
	private function write_row( array $merged, ?string $expected, mixed $stored, array $current ): ?bool {
		$this->settled = null;
		$own           = self::answers();

		// Filters run before settle(), the option's hooks after it: a save made by either keeps its answers to itself.
		$settle = function ( mixed $value ) use ( $merged, $current, &$own ): ?array {
			self::answers( $own );
			$value = $this->settle( $value, $merged, $current );
			$own   = self::answers();

			return $value;
		};

		$inside        = self::$writing; // Itself inside another save's write (on another site).
		self::$writing = true;

		try {
			return \PerfLocale\Database\OptionWriter::compare_and_set( self::OPTION_KEY, $merged, $stored, $expected, true, false, '', $settle );
		} finally {
			self::$writing = $inside;
			self::answers( $own );
		}
	}

	/**
	 * What the last save left for its caller (refusals, cleared keys, unread), as one set; puts $set back when given.
	 *
	 * @param array<int, mixed>|null $set An earlier answer of this method.
	 * @phpstan-param array{array{string, array<string, array{string, string, string}>}, array<int, string>, bool, array{array<int, string>, bool, list<string>}, bool}|null $set
	 * @phpstan-return array{array{string, array<string, array{string, string, string}>}, array<int, string>, bool, array{array<int, string>, bool, list<string>}, bool}
	 * @return array<int, mixed>
	 */
	private static function answers( ?array $set = null ): array {
		if ( null !== $set ) {
			[ self::$currency, self::$domain_refusal, self::$unread ] = $set;
		}

		$unfit = class_exists( \PerfLocale\MachineTranslation\MtAddressMark::class, false ) && \PerfLocale\MachineTranslation\MtAddressMark::box_unfit( $set[4] ?? null );

		return [ self::$currency, self::$domain_refusal, self::$unread, OutboundUrl::answers( $set[3] ?? null ), $unfit ];
	}

	/**
	 * Run what a save fires or writes beside its own row: a save made by a listener does not replace this one's answers.
	 *
	 * @internal
	 *
	 * @param \Closure $hooks Does it.
	 * @return void
	 */
	public static function around( \Closure $hooks ): void {
		$own     = self::answers();
		$failure = \PerfLocale\Database\OptionWriter::last_failure( self::OPTION_KEY );
		$inside  = self::$writing;

		self::$writing = true;

		try {
			$hooks();
		} finally {
			self::$writing = $inside;
			self::answers( $own );
			\PerfLocale\Database\OptionWriter::clear_failure( self::OPTION_KEY, $failure );
		}
	}

	/**
	 * The value the pre_update_option filters return, with a URL mode and domain map they changed judged again: kept
	 * when as judged, as stored or allowed by DomainGuard, else back to the stored ones. Null (no write) for a non-array.
	 *
	 * @param mixed                $value   Value after the filters.
	 * @param array<string, mixed> $merged  Value before the filters.
	 * @param array<string, mixed> $current Settings the merge was built on.
	 * @return array<mixed>|null
	 */
	private function settle( mixed $value, array $merged, array $current ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$pair = $this->host_pair( $value );

		if ( $pair !== $this->host_pair( $merged ) && $pair !== $this->host_pair( $current ) ) {
			require_once __DIR__ . '/../Admin/DomainGuard.php';
			[ , $why ] = \PerfLocale\Admin\DomainGuard::at_write( $current, $pair, [] );

			if ( [] !== $why ) {
				self::$domain_refusal = $why;
				$pair                 = $this->host_pair( $current );
				$value                = array_replace( $value, $pair );
			}
		}

		$this->settled = $pair;

		return $value;
	}

	/**
	 * The url_mode and language_domains of these settings, in that order (absent: the default the next load gives).
	 *
	 * @param array<mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private function host_pair( array $settings ): array {
		$defaults = $this->settings->get_defaults();

		return [
			'url_mode'         => array_key_exists( 'url_mode', $settings ) ? $settings['url_mode'] : ( $defaults['url_mode'] ?? null ),
			'language_domains' => array_key_exists( 'language_domains', $settings ) ? $settings['language_domains'] : ( $defaults['language_domains'] ?? null ),
		];
	}


	/**
	 * Keys that, when changed, require a rewrite-rule flush.
	 *
	 * @var array<int, string>
	 */
	private const URL_AFFECTING_KEYS = [
		'url_mode',
		'url_prefix_type',
		'hide_default_prefix',
		'translatable_post_types',
		'translatable_taxonomies',
		'translate_slugs',
		'language_domains',
		'excluded_paths',
	];

	/**
	 * Whether any URL-affecting setting changed between two snapshots.
	 *
	 * @param array<string, mixed> $before Previous settings.
	 * @param array<string, mixed> $after New settings (merged).
	 * @return bool
	 */
	private function url_affecting_change( array $before, array $after ): bool {
		foreach ( self::URL_AFFECTING_KEYS as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sanitize setting values.
	 *
	 * @param array<string, mixed> $values Raw values.
	 * @return array<string, mixed> Sanitized values.
	 */
	public function sanitize( array $values ): array {
		$sanitized = [];
		$defaults  = $this->settings->get_defaults();

		// Form intent only. The locked address rules consume it before the merge.
		if ( true === ( $values['_mt_microsoft_unchanged'] ?? false ) ) {
			$sanitized['_mt_microsoft_unchanged'] = true;
			unset( $values['_mt_microsoft_unchanged'] );
		}

		if ( is_array( $values['_mt_address_allow'] ?? null ) ) {
			$sanitized['_mt_address_allow'] = $values['_mt_address_allow'];
			unset( $values['_mt_address_allow'] );
		}

		foreach ( $values as $key => $value ) {
			// Only allow known keys.
			if ( ! array_key_exists( $key, $defaults ) ) {
				_doing_it_wrong(
					'PerfLocale\\Settings::sanitize',
					esc_html(
						sprintf(
							/* translators: %s is the unknown settings key being silently dropped. */
							__( 'Settings::update() received unknown key "%s" - silently dropped. Verify the key against Settings::DEFAULTS, or extend the schema.', 'perflocale' ),
							(string) $key
						)
					),
					'1.0.0'
				);
				continue;
			}

			// An overridden key is not stored: the override would win on the next read.
			if ( $this->settings->is_overridden( $key ) ) {
				continue;
			}

			// The locked address rule must see invalid endpoints too. Text cleanup could turn one into another host.
			if ( 'mt_microsoft_endpoint' === $key ) {
				$sanitized[ $key ] = is_string( $value ) ? $value : null;
				continue;
			}

			if ( $value instanceof \PerfLocale\WooCommerce\CurrencyRows && 'wc_currencies' === $key ) {
				$sanitized[ $key ] = $value;
				continue;
			}

			// A value of the wrong shape keeps the stored one: a cast would store "Array" or a coerced number.
			if ( ! self::fits_shape( $key, $value, $defaults[ $key ] ) ) {
				continue;
			}

			// Any other caller's map is checked row by row against the stored map inside the lock.
			if ( 'wc_currencies' === $key && is_array( $value ) ) {
				require_once __DIR__ . '/../WooCommerce/CurrencyRows.php';
				$sanitized[ $key ] = \PerfLocale\WooCommerce\CurrencyRows::map( $value, 'file' );
				continue;
			}

			// HTML-safe keys that use wp_kses_post instead of sanitize_text_field.
			$is_html_key = false;

			// Nested maps: the flat-array branch would turn each row into the string "Array".
			$is_nested_array = in_array( $key, self::NESTED_MAPS, true );

			$sanitized[ $key ] = match ( true ) {
				$is_nested_array => $this->sanitize_nested_array( $key, (array) $value ),
				'mt_agency_max_chars' === $key => \PerfLocale\MachineTranslation\Provider\ExternalAgencyProvider::max_chars_value( $value ),
				str_starts_with( $key, 'mt_' ) && str_ends_with( $key, '_chars_per_minute' ) => self::pace_value( $value ),
				is_bool( $defaults[ $key ] ) => (bool) $value,
				is_int( $defaults[ $key ] ) => absint( $value ),
				is_array( $defaults[ $key ] ) => $this->sanitize_flat_array( (array) $value ),
				$is_html_key => wp_kses_post( (string) $value ),
				is_string( $defaults[ $key ] ) => sanitize_text_field( (string) $value ),
				default => $value,
			};
		}

		return $sanitized;
	}

	/**
	 * A characters-per-minute value as ProviderPace stores it (a cold class outside the classmap, owner 10-31).
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private static function pace_value( mixed $value ): int {
		require_once __DIR__ . '/../MachineTranslation/ProviderPace.php';

		return \PerfLocale\MachineTranslation\ProviderPace::value( $value );
	}

	/**
	 * Whether a value has its setting's shape: the default's type (an integer as a non-negative int or digits), a list of
	 * scalars for an array, rows of scalars for NESTED_MAPS. The Replace import refuses a file by the same rule.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $value   Value to store.
	 * @param mixed  $default The setting's default (Settings::get_defaults()).
	 * @return bool
	 */
	public static function fits_shape( string $key, mixed $value, mixed $default ): bool {
		if ( in_array( $key, self::NESTED_MAPS, true ) ) {
			if ( ! is_array( $value ) ) {
				return false;
			}

			foreach ( $value as $row ) {
				if ( ! is_array( $row ) || ! self::all_scalar( $row ) ) {
					return false;
				}
			}

			return true;
		}

		if ( is_array( $default ) ) {
			return is_array( $value ) && self::all_scalar( $value );
		}

		// ExternalAgencyProvider::max_chars_value() reads any scalar (empty or text is 0).
		if ( is_int( $default ) && 'mt_agency_max_chars' !== $key ) {
			return ( is_int( $value ) && $value >= 0 ) || ( is_string( $value ) && \PerfLocale\Helper::is_ascii_digits( $value ) );
		}

		return is_scalar( $value );
	}

	/**
	 * Whether every value of an array is a scalar.
	 *
	 * @param array<mixed> $values Values.
	 * @return bool
	 */
	private static function all_scalar( array $values ): bool {
		foreach ( $values as $v ) {
			if ( ! is_scalar( $v ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sanitize a flat settings array, keys included, and drop non-scalar values.
	 *
	 * String keys are slugs: sanitize_key() stops a crafted POST storing arbitrary bytes as option keys.
	 *
	 * @param array<int|string, mixed> $value Raw array.
	 * @return array<int|string, string> Sanitized array.
	 */
	private function sanitize_flat_array( array $value ): array {
		$out = [];

		foreach ( $value as $k => $v ) {
			if ( is_string( $k ) ) {
				$k = sanitize_key( $k );

				if ( $k === '' ) {
					continue;
				}
			}

			if ( ! is_scalar( $v ) ) {
				continue;
			}

			$out[ $k ] = sanitize_text_field( (string) $v );
		}

		return $out;
	}

	/**
	 * Sanitize a nested settings array with the sanitizer for its key.
	 *
	 * @param string               $key Setting key.
	 * @param array<string, mixed> $value Raw value array.
	 * @return array<string, mixed> Sanitized array.
	 */
	private function sanitize_nested_array( string $key, array $value ): array {
		if ( $key === 'language_fallbacks' ) {
			return $this->sanitize_language_fallbacks( $value );
		}

		return [];
	}

	/**
	 * Sanitize the fallback map: no self-references, empties or duplicates; chains clipped to MAX_FALLBACK_DEPTH.
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array<string, array<int, string>>
	 */
	private function sanitize_language_fallbacks( array $raw ): array {
		$out = [];

		foreach ( $raw as $slug => $list ) {
			$slug = sanitize_key( (string) $slug );

			if ( $slug === '' ) {
				continue;
			}

			if ( ! is_array( $list ) ) {
				continue;
			}

			$clean = [];

			foreach ( $list as $entry ) {
				$entry = sanitize_key( (string) $entry );

				if ( $entry === '' || $entry === $slug ) {
					continue;
				}

				if ( in_array( $entry, $clean, true ) ) {
					continue;
				}

				$clean[] = $entry;

				if ( count( $clean ) >= Settings::MAX_FALLBACK_DEPTH ) {
					break;
				}
			}

			if ( $clean !== [] ) {
				$out[ $slug ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * The currency edit's refusal in the last update(): [ '', 'store-currency' or 'stored-map', slug => [ reason, shown code, code ] ].
	 *
	 * @return array{0: string, 1: array<string, array{0: string, 1: string, 2: string}>}
	 */
	public static function currency_refusal(): array {
		return self::$currency;
	}
}
