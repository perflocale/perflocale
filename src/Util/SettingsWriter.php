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
	 * Writes update() tries; each lost compare-and-set re-reads the row.
	 */
	private const WRITE_ATTEMPTS = 5;

	/**
	 * Settings stored as slug => row maps (a list or a field map of scalars), sanitized by sanitize_nested_array().
	 */
	private const NESTED_MAPS = [ 'wc_currencies', 'language_fallbacks' ];

	/**
	 * Rows the last wc_currencies sanitize refused, as "slug (CODE)", for the settings notice.
	 *
	 * @var array<int, string>
	 */
	private static array $refused_rates = [];

	/**
	 * Why the last update() left out url_mode and language_domains (DomainGuard reasons); [] when it did not.
	 *
	 * @var array<int, string>
	 */
	private static array $domain_refusal = [];

	/**
	 * Auto-sync state the sanitized wc_currencies rows are judged by: this update's value, else the stored one.
	 *
	 * @var bool
	 */
	private bool $auto_sync = false;

	/**
	 * The URL mode and domain map the last write stored after the filters; null when it settled none.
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
	 * Merge sanitized values onto the stored row and save under the settings lock.
	 *
	 * @param array<string, mixed> $sanitized Values from sanitize().
	 * @return array{ok: bool, noop: bool, merged: array<string, mixed>, current: array<string, mixed>, refused: array<int, string>}|null Null when another save held the lock.
	 */
	public function update( array $sanitized ): ?array {
		self::$domain_refusal = [];

		// Locked read-modify-write: concurrent saves would overwrite each other's keys.
		$result = \PerfLocale\Concurrency\Lock::with(
			'settings_update',
			10,
			function () use ( $sanitized ): array {
				// A save refused before its first write reports no reason an earlier save left.
				\PerfLocale\Database\OptionWriter::clear_failure( self::OPTION_KEY );

				// Fresh read plus compare-and-set: see docs-ai/11-code-rationale.md, "Settings: update read and write".
				for ( $attempt = 0; ; $attempt++ ) {
					$this->settings->reset_cache();
					wp_cache_delete( self::OPTION_KEY, 'options' );
					wp_cache_delete( 'alloptions', 'options' );

					$pending              = class_exists( \PerfLocale\Admin\DomainRows::class, false ) ? \PerfLocale\Admin\DomainRows::pending() : [];
					self::$domain_refusal = [];

					// The merge and comparison must use the same read, including after a lost write.
					$read   = \PerfLocale\Database\OptionRead::of( self::OPTION_KEY );
					$stored = null === $read->bytes ? false : maybe_unserialize( $read->bytes );

					// A row that reads but is no array is overwritten, as update_option() does.
					$row = is_array( $stored ) ? $stored : [];

					if ( $read->failed ) {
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

					[ $applied, $refused ] = \PerfLocale\Util\OutboundUrl::provider_address_rules( $this->settings, $current, $sanitized );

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
					update_option( 'perflocale_flush_rules', 1, true );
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

		// The form's domain rows apply to this write only: a later update in the request keeps its own map.
		if ( class_exists( \PerfLocale\Admin\DomainRows::class, false ) ) {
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
			do_action( 'perflocale/language_domains/changed', self::domains( $result['merged'] ), self::domains( $result['current'] ), is_string( $mode ) ? $mode : '' );
		}

		// Content ReSync stored on by this write: its starting points are queued after the lock is released.
		if ( is_array( $result ) && true === $result['ok'] && is_array( $result['current'] ) && empty( $result['current']['resync_enabled'] ) && is_array( $result['merged'] ) && ! empty( $result['merged']['resync_enabled'] ) ) {
			\PerfLocale\Resync\StartPoints::after_switch_on( $result['current'] );
		}

		return $result;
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
	 * @param array<mixed> $row Stored settings.
	 * @return array<string, mixed>
	 */
	private function from_row( array $row ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's option filter.
		$filtered = apply_filters( 'option_perflocale_settings', $row, self::OPTION_KEY );
		$values   = \PerfLocale\Admin\Typed::map( is_array( $filtered ) ? array_replace( $row, $filtered ) : $row );

		return ( $this->load )( array_replace( $values, $this->host_pair( $row ) ) );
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

		return \PerfLocale\Database\OptionWriter::compare_and_set( self::OPTION_KEY, $merged, $stored, $expected, true, false, '', fn( mixed $value ): ?array => $this->settle( $value, $merged, $current ) );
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
		$sanitized       = [];
		$defaults        = $this->settings->get_defaults();
		$this->auto_sync = (bool) ( array_key_exists( 'wc_exchange_rate_auto', $values ) && is_scalar( $values['wc_exchange_rate_auto'] ) ? $values['wc_exchange_rate_auto'] : $this->settings->get( 'wc_exchange_rate_auto', false ) );

		// Form intent only. The locked address rules consume it before the merge.
		if ( true === ( $values['_mt_microsoft_unchanged'] ?? false ) ) {
			$sanitized['_mt_microsoft_unchanged'] = true;
			unset( $values['_mt_microsoft_unchanged'] );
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

			// A value of the wrong shape keeps the stored one: a cast would store "Array" or a coerced number.
			if ( ! self::fits_shape( $key, $value, $defaults[ $key ] ) ) {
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
		if ( $key === 'wc_currencies' ) {
			return $this->sanitize_wc_currencies( $value );
		}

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
	 * Currency rows the last wc_currencies sanitize refused for an unusable rate, as "slug (CODE)".
	 *
	 * @return array<int, string>
	 */
	public static function last_refused_rates(): array {
		return self::$refused_rates;
	}

	/**
	 * Sanitize the per-language currency configuration array.
	 *
	 * Expected input: `[ 'de' => [ 'currency_code' => 'EUR', 'exchange_rate' => '1.2' ], ... ]`
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array<string, array<mixed>> Sanitized currencies; a refused manual row keeps its stored row as stored.
	 */
	private function sanitize_wc_currencies( array $raw ): array {
		$out                 = [];
		self::$refused_rates = [];

		// The stored rows: a refused rate keeps the stored rate of its row.
		$stored = (array) $this->settings->get( 'wc_currencies', [] );
		$base   = strtoupper( \PerfLocale\Util\Scalar::str( get_option( 'woocommerce_currency', '' ) ) );

		foreach ( $raw as $slug => $data ) {
			$slug = sanitize_key( (string) $slug );

			if ( $slug === '' || ! is_array( $data ) ) {
				continue;
			}

			// Validated, never byte-truncated: half a UTF-8 character makes wpdb refuse the whole settings write.
			$raw_code = sanitize_text_field( (string) ( $data['currency_code'] ?? '' ) );
			$code     = preg_match( '/^[A-Za-z]{3}$/', $raw_code ) === 1 ? strtoupper( $raw_code ) : '';

			if ( $code === '' ) {
				continue;
			}

			$display  = sanitize_key( (string) ( $data['display'] ?? 'symbol' ) );
			$position = sanitize_key( (string) ( $data['position'] ?? 'default' ) );
			$manual   = ! empty( $data['manual_rate'] );
			$rate     = \PerfLocale\WooCommerce\MultiCurrency::rate_to_store( $data['exchange_rate'] ?? 1.0, $stored[ $slug ] ?? null, $code );
			// The store currency needs no rate.
			$rate = null === $rate && $code === $base ? 1.0 : $rate;

			// No usable rate, and none will come (manual, or auto-sync off): refused whole, as 1.0 would price 100 USD as 100 AED.
			// So is a changed row of another currency at 1 without Manual; a row kept as stored is not refused again.
			$kept = isset( $stored[ $slug ] ) && $stored[ $slug ] === $data;

			if ( ( null === $rate && ( $manual || ! $this->auto_sync ) ) || ( ! $kept && ! \PerfLocale\WooCommerce\MultiCurrency::meant_rate( $rate, $manual, $this->auto_sync, $code, $base ) ) ) {
				self::$refused_rates[] = $slug . ' (' . $code . ')';

				if ( isset( $stored[ $slug ] ) && is_array( $stored[ $slug ] ) ) {
					$out[ $slug ] = $stored[ $slug ];
				}

				continue;
			}

			$out[ $slug ] = [
				'currency_code' => $code,
				// The 1.0 placeholder is never priced without Manual (MultiCurrency::load_currencies()).
				'exchange_rate' => $rate ?? 1.0,
				// Pins this currency's rate against auto-sync.
				'manual_rate'   => $manual,
				'display'       => in_array( $display, [ 'symbol', 'code' ], true ) ? $display : 'symbol',
				'position'      => in_array( $position, [ 'default', 'left', 'left_space', 'right', 'right_space' ], true ) ? $position : 'default',
			];

			// The store currency the rate is for: a given one (a stored or imported row), else the store currency now.
			$row_base = isset( $data['base_currency'] ) && is_string( $data['base_currency'] ) && 1 === preg_match( '/^[A-Z]{3}$/', $data['base_currency'] ) ? $data['base_currency'] : $base;

			if ( '' !== $row_base ) {
				$out[ $slug ]['base_currency'] = $row_base;
			}
		}

		return $out;
	}
}
