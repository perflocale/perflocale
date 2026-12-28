<?php
/**
 * WP-CLI subcommands for managing a PerfLocale addon's settings.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Addon\AddonSchemaManager;
use PerfLocale\Addon\AddonSettings;
use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-addon settings commands.
 *
 * Registered as `wp perflocale addon settings <subcommand>`.
 */
final class AddonSettingsCommand {

	/**
	 * Printed for a set password or credential-named value without --reveal.
	 */
	private const MASK = '********';

	public function __construct() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'perflocale addon settings', $this );
		}
	}

	/**
	 * Read a single addon setting. Returns the stored value as JSON if
	 * --format=json, else as the raw scalar / serialised form.
	 *
	 * ## OPTIONS
	 *
	 * <addon-id>
	 * : Addon ID.
	 *
	 * <key>
	 * : Setting key declared in the addon's get_settings_fields().
	 *
	 * [--default=<value>]
	 * : Fallback returned when the value isn't stored. Default: empty string.
	 *
	 * [--format=<format>]
	 * : Output format. Default: scalar (prints the value as-is).
	 * ---
	 * default: scalar
	 * options:
	 *   - scalar
	 *   - json
	 * ---
	 *
	 * [--reveal]
	 * : Print a password or credential-named setting in clear. Default: masked.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale addon settings get woocommerce wc_sync_stock
	 * wp perflocale addon settings get my-addon endpoint --default=https://api.example.com
	 * wp perflocale addon settings get my-addon batch_size --format=json
	 *
	 * @param array<int, string>   $args
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function get( array $args, array $assoc_args ): void {
		$addon_id = (string) ( $args[0] ?? '' );
		$key      = (string) ( $args[1] ?? '' );
		$default  = $assoc_args['default'] ?? '';
		$format   = (string) ( $assoc_args['format'] ?? 'scalar' );

		if ( ! AddonSchemaManager::validate_addon_id( $addon_id ) ) {
			\WP_CLI::error( 'Invalid addon id.' );
		}
		if ( $key === '' ) {
			\WP_CLI::error( 'Setting key required.' );
		}

		// Global-storage fields live in `perflocale_settings`: read the value the addon's runtime uses.
		$fields  = $this->fields_of( $addon_id );
		$unknown = $this->fields_unknown( $addon_id, $fields );
		$field   = $fields[ $key ] ?? null;
		if ( $field !== null && AddonSettings::is_global_storage( $field ) ) {
			$value = $this->read_global_setting( $key, $default );
		} else {
			$value = AddonSettings::get( $addon_id, $key, $default );
		}

		$value = $this->shown( $key, $field, $value, self::reveal( $assoc_args ), $unknown );

		if ( $format === 'json' ) {
			\WP_CLI::print_value( $value, [ 'format' => 'json' ] );
			return;
		}

		// Scalar mode: bool → 'true'/'false', null → '', arrays → JSON,
		// everything else → string-cast. Same conventions as `wp option get`.
		if ( is_bool( $value ) ) {
			\WP_CLI::log( $value ? 'true' : 'false' );
		} elseif ( $value === null ) {
			\WP_CLI::log( '' );
		} elseif ( is_array( $value ) || is_object( $value ) ) {
			\WP_CLI::log( (string) wp_json_encode( $value ) );
		} else {
			\WP_CLI::log( (string) $value );
		}
	}

	/**
	 * Set a single addon setting. The value is typed via --type; default
	 * is string. Returns an error when the addon's per-entry 16 KiB cap
	 * would be exceeded.
	 *
	 * ## OPTIONS
	 *
	 * <addon-id>
	 * : Addon ID.
	 *
	 * <key>
	 * : Setting key.
	 *
	 * <value>
	 * : Value to store. Interpretation depends on --type.
	 *
	 * [--type=<type>]
	 * : Value type. Default: string.
	 * ---
	 * default: string
	 * options:
	 *   - string
	 *   - bool
	 *   - int
	 *   - float
	 *   - json
	 * ---
	 *
	 * [--force]
	 * : Store the value for an add-on that is not active on this site. The value is not checked.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale addon settings set woocommerce wc_sync_stock true --type=bool
	 * wp perflocale addon settings set my-addon batch_size 50 --type=int
	 * wp perflocale addon settings set my-addon limits '{"max":100}' --type=json
	 *
	 * @param array<int, string>   $args
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function set( array $args, array $assoc_args ): void {
		$addon_id = (string) ( $args[0] ?? '' );
		$key      = (string) ( $args[1] ?? '' );
		$raw      = (string) ( $args[2] ?? '' );
		$type     = (string) ( $assoc_args['type'] ?? 'string' );

		if ( ! AddonSchemaManager::validate_addon_id( $addon_id ) ) {
			\WP_CLI::error( 'Invalid addon id.' );
		}
		if ( $key === '' ) {
			\WP_CLI::error( 'Setting key required.' );
		}

		// Only a registered add-on's fields can check the value; a typo would otherwise create an entry nothing reads.
		if ( null === $this->registered_addon( $addon_id ) ) {
			if ( empty( $assoc_args['force'] ) ) {
				\WP_CLI::error( "{$addon_id}.{$key} not saved: no add-on with the id '{$addon_id}' is active on this site, so the value cannot be checked. Check the id with 'wp perflocale addon list', or add --force to store it anyway." );
			}

			\WP_CLI::warning( "Add-on '{$addon_id}' is not loaded on this site; value not validated." );
		}

		switch ( $type ) {
			case 'bool':
				$value = in_array( strtolower( $raw ), [ '1', 'true', 'yes', 'on' ], true );
				break;
			case 'int':
				if ( ! is_numeric( $raw ) ) {
					\WP_CLI::error( "{$addon_id}.{$key} not saved: the value must be a number." );
				}
				$value = (int) $raw;
				break;
			case 'float':
				if ( ! is_numeric( $raw ) ) {
					\WP_CLI::error( "{$addon_id}.{$key} not saved: the value must be a number." );
				}
				$value = (float) $raw;
				break;
			case 'json':
				$value = json_decode( $raw, true );
				if ( json_last_error() !== JSON_ERROR_NONE ) {
					\WP_CLI::error( 'Invalid JSON: ' . json_last_error_msg() );
				}
				break;
			case 'string':
			default:
				$value = $raw;
				break;
		}

		// Global-storage fields are written through Settings::update(), so its invalidation (config cache, cron
		// reschedules, settings listeners) runs; a raw option write would leave all of that stale.
		// The fields decide the option: a failed read must not pick one (rule 23).
		$fields = $this->fields_of( $addon_id );
		if ( null === $fields ) {
			\WP_CLI::error( "{$addon_id}.{$key} not saved: the settings fields of add-on '{$addon_id}' could not be read, so where the value is stored is unknown. Check the add-on, then run the command again." );
		}
		$field = $fields[ $key ] ?? null;
		if ( $field !== null && AddonSettings::is_global_storage( $field ) ) {
			$plugin = \PerfLocale\Plugin::get_instance();

			if ( ! $plugin->has( 'settings' ) ) {
				\WP_CLI::error( 'PerfLocale settings service unavailable.' );
			}

			/** @var \PerfLocale\Settings $settings */
			$settings = $plugin->get( 'settings' );

			// The settings screen's rule: a new agency or LibreTranslate URL must be https; the stored value stays, http or not.
			$http_rule = in_array( $key, [ 'mt_agency_url', 'mt_libre_url' ], true );

			if ( $http_rule && \PerfLocale\Util\OutboundUrl::refuses_new_plain_http( $value, $settings->get( $key ) ) ) {
				\WP_CLI::error( "{$key} not saved: it must start with https:// (http:// only for a host added to the perflocale/mt/trusted_hosts filter). Run the command again with an https:// address." );
			}

			// Currency rows are checked one by one against the stored map, under the settings lock; a value that is not
			// a map of the right shape is refused whole, as an import file's (SettingsWriter::fits_shape()).
			if ( 'wc_currencies' === $key && ( ! is_array( $value ) || ! \PerfLocale\Util\SettingsWriter::fits_shape( $key, $value, [] ) ) ) {
				\WP_CLI::error( 'wc_currencies not saved: each language must map to an object of plain values (currency_code, exchange_rate, base_currency, manual_rate, display, position). Nothing was changed.' );
			}

			if ( 'wc_currencies' === $key && is_array( $value ) ) {
				require_once __DIR__ . '/../WooCommerce/CurrencyRows.php';
				$value = \PerfLocale\WooCommerce\CurrencyRows::map( $value, 'cli' );
			}

			if ( ! $settings->update( [ $key => $value ] ) && ! \PerfLocale\Settings::last_update_was_noop() ) {
				\WP_CLI::error( self::refusal( $key ) );
			}

			if ( $value instanceof \PerfLocale\WooCommerce\CurrencyRows ) {
				[ $whole, $refused ] = \PerfLocale\Util\SettingsWriter::currency_refusal();

				if ( 'stored-map' === $whole ) {
					\WP_CLI::error( "wc_currencies not saved: the stored currency rows are damaged. Clear them with wp perflocale addon settings set woocommerce wc_currencies '{}' --type=json, then set them again." );
				}

				if ( '' !== $whole ) {
					\WP_CLI::error( 'wc_currencies not saved: the store currency (woocommerce_currency) could not be read or is not a currency WooCommerce knows. Check it, then run the command again.' );
				}

				if ( [] !== $refused ) {
					\WP_CLI::error( 'wc_currencies not saved, nothing was changed: ' . implode( '; ', \PerfLocale\WooCommerce\CurrencyRows::refused_lines( $refused ) ) . '. Fix these rows, then run the command again.' );
				}

				\WP_CLI::success( "Saved {$key} to the global perflocale_settings option." );
				return;
			}

			// The same rule inside the settings lock: another save may have changed the stored URL since the check above.
			if ( $http_rule && \PerfLocale\Util\OutboundUrl::refused_plain_http( $key ) ) {
				\WP_CLI::error( "{$key} not saved: it must start with https:// (http:// only for a host added to the perflocale/mt/trusted_hosts filter). Run the command again with an https:// address." );
			}

			if ( 'wc_exchange_rate_auto' === $key && false === $value ) {
				\WP_CLI::warning( 'Auto-sync is off: each language is now priced at its own saved rate, or in the store currency when it has none.' );
			}

			if ( in_array( $key, \PerfLocale\Util\OutboundUrl::cleared_keys(), true ) ) {
				\WP_CLI::warning( "{$key} changed, so the API key saved for the old address was removed. Set a key if the new address needs one." );
			}

			$effective = $settings->get( $key );

			if ( $effective !== $value ) {
				// Sanitizer coercion or an env/constant override won.
				\WP_CLI::warning(
					"Saved, but the effective value of '{$key}' is " . wp_json_encode( $this->shown( $key, $field, $effective, false ) ) .
					' (sanitized, or overridden by an environment variable / PHP constant).'
				);
			}

			\WP_CLI::success( "Saved {$key} to the global perflocale_settings option." );
			return;
		}

		$ok = AddonSettings::set( $addon_id, $key, $value );

		if ( ! $ok ) {
			\WP_CLI::error( self::addon_refusal( "{$addon_id}.{$key}" ) );
		}

		\WP_CLI::success( "Saved {$addon_id}.{$key}." );
	}

	/**
	 * List all stored settings for one addon as a key/value table.
	 *
	 * ## OPTIONS
	 *
	 * <addon-id>
	 * : Addon ID.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * [--reveal]
	 * : Print password and credential-named settings in clear. Default: masked.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale addon settings list woocommerce
	 * wp perflocale addon settings list my-addon --format=json
	 *
	 * @param array<int, string>   $args
	 * @param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function list( array $args, array $assoc_args ): void {
		$addon_id = (string) ( $args[0] ?? '' );
		$format   = (string) ( $assoc_args['format'] ?? 'table' );

		if ( ! AddonSchemaManager::validate_addon_id( $addon_id ) ) {
			\WP_CLI::error( 'Invalid addon id.' );
		}

		$entry = AddonSettings::get_addon( $addon_id );

		// Global-storage fields too: declared by the addon, stored in `perflocale_settings`.
		$fields          = $this->fields_of( $addon_id );
		$unknown         = $this->fields_unknown( $addon_id, $fields );
		$declared_global = [];
		foreach ( $fields ?? [] as $k => $f ) {
			if ( AddonSettings::is_global_storage( $f ) ) {
				$declared_global[ $k ] = $this->read_global_setting( $k, $f['default'] ?? null );
			}
		}

		$reveal = self::reveal( $assoc_args );
		$rows   = [];
		foreach ( $entry as $k => $v ) {
			$rows[] = [
				'key'     => (string) $k,
				'value'   => $this->scalarize( $this->shown( (string) $k, $fields[ (string) $k ] ?? null, $v, $reveal, $unknown ) ),
				'storage' => 'addon',
			];
		}
		foreach ( $declared_global as $k => $v ) {
			$rows[] = [
				'key'     => (string) $k,
				'value'   => $this->scalarize( $this->shown( (string) $k, $fields[ (string) $k ] ?? null, $v, $reveal ) ),
				'storage' => 'global',
			];
		}

		if ( empty( $rows ) ) {
			if ( $format === 'table' ) {
				\WP_CLI::success( "No stored settings for '{$addon_id}'." );
				return;
			}
			// Machine formats still need a parseable empty payload.
			\WP_CLI\Utils\format_items( $format, [], [ 'key', 'value', 'storage' ] );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, [ 'key', 'value', 'storage' ] );
	}

	/**
	 * The value to print: a set value is masked unless --reveal when its field is a password, the export would drop it
	 * (credential name at any depth, credential URL), or the add-on's fields are unknown.
	 *
	 * @param string            $key     Setting key.
	 * @param array<mixed>|null $field   Its get_settings_fields() definition, if any.
	 * @param mixed             $value   Stored value.
	 * @param bool              $reveal  Whether --reveal was given.
	 * @param bool              $unknown Whether the add-on's fields are unknown (fields_unknown()).
	 * @return mixed
	 */
	private function shown( string $key, ?array $field, $value, bool $reveal, bool $unknown = false ) {
		if ( $reveal || in_array( $value, [ null, '', [] ], true ) ) {
			return $value;
		}

		$secret = $unknown
			|| 'password' === ( $field['type'] ?? '' )
			|| [ $key => $value ] !== \PerfLocale\Admin\DataExporter::redact_credentials( [ $key => $value ] );

		return $secret ? self::MASK : $value;
	}

	/**
	 * Whether --reveal is on: only a true value (`--reveal`, `=true`, `=1`, `=yes`, `=on`); `--reveal=false` keeps the mask.
	 *
	 * WriteText::to_bool(), not filter_var(): ext-filter is optional.
	 *
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	private static function reveal( array $assoc_args ): bool {
		return \PerfLocale\Util\WriteText::to_bool( $assoc_args['reveal'] ?? false );
	}

	/**
	 * Whether the field types are unknown (unreadable, or the add-on is not active); warns once, as every set value is masked.
	 *
	 * @param string                           $addon_id Add-on id.
	 * @param array<string, array<mixed>>|null $fields   fields_of() result.
	 */
	private function fields_unknown( string $addon_id, ?array $fields ): bool {
		if ( null !== $fields && null !== $this->registered_addon( $addon_id ) ) {
			return false;
		}

		\WP_CLI::warning( "Add-on '{$addon_id}' is not active on this site or its settings fields could not be read: its set values are masked unless --reveal is given, and its global settings are not shown." );

		return true;
	}

	/**
	 * A registered add-on's field definitions by key: [] when it is not registered or declares none, null when they
	 * cannot be read (callers then mask every value).
	 *
	 * @param string $addon_id Add-on id.
	 * @return array<string, array<string, mixed>>|null
	 */
	private function fields_of( string $addon_id ): ?array {
		$addon = $this->registered_addon( $addon_id );
		if ( ! $addon || ! method_exists( $addon, 'get_settings_fields' ) ) {
			return [];
		}
		try {
			$raw = (array) $addon->get_settings_fields();
		} catch ( \Throwable $e ) {
			return null;
		}
		$fields = [];
		foreach ( $raw as $k => $f ) {
			if ( is_array( $f ) ) {
				$fields[ (string) $k ] = \PerfLocale\Admin\Typed::map( $f );
			}
		}
		return $fields;
	}

	/**
	 * The registered add-on with this id, or null (not registered, or no registry).
	 *
	 * @param string $addon_id Add-on id.
	 * @return object|null
	 */
	private function registered_addon( string $addon_id ): ?object {
		$reg = Plugin::get_instance()->has( 'addon_registry' )
			? Plugin::get_instance()->get( 'addon_registry' )
			: null;
		if ( ! is_object( $reg ) || ! method_exists( $reg, 'get_addons' ) ) {
			return null;
		}
		$addon = ( (array) $reg->get_addons() )[ $addon_id ] ?? null;

		return is_object( $addon ) ? $addon : null;
	}

	/**
	 * One key of `perflocale_settings`, through the runtime's environment, constant and database resolution.
	 *
	 * @param mixed $default
	 * @return mixed
	 */
	private function read_global_setting( string $key, $default ) {
		try {
			$settings = Plugin::get_instance()->get( 'settings' );
			return $settings->get( $key, $default );
		} catch ( \Throwable $e ) {
			return $default;
		}
	}

	/**
	 * Render a setting value for the CLI table - bool → 'true'/'false',
	 * array/object → JSON, null → '', everything else string-cast.
	 *
	 * @param mixed $v
	 */
	private function scalarize( $v ): string {
		if ( is_bool( $v ) ) {
			return $v ? 'true' : 'false';
		}
		if ( is_array( $v ) || is_object( $v ) ) {
			return (string) wp_json_encode( $v );
		}
		if ( $v === null ) {
			return '';
		}
		return (string) $v;
	}

	/**
	 * Why a global key's save stored nothing: the settings lock, or OptionWriter's reason for the perflocale_settings row.
	 *
	 * @internal Also for `wp perflocale jobs pause|unpause`.
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function refusal( string $key ): string {
		$reason = \PerfLocale\Settings::last_update_was_busy() ? 'busy' : ( \PerfLocale\Database\OptionWriter::last_failure( 'perflocale_settings' )['reason'] ?? '' );

		switch ( $reason ) {
			case 'busy':
				return "{$key} not saved: another settings save was running. Run the command again.";
			case 'database':
				return "{$key} not saved: the database refused to store the option perflocale_settings, so the value may be too long or hold characters it cannot store. Check the value, then run the command again. "
					. ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? 'The database error is in the debug log.' : 'To log the database error, turn on WP_DEBUG_LOG and run the command again.' );
			case 'changed':
				return "{$key} not saved: another plugin or request kept changing the stored settings during this save. Run the command again.";
			case 'unchanged':
				return "{$key} not saved: a filter on the option perflocale_settings kept the stored value. Check the plugins that filter it, then run the command again.";
		}

		return "{$key} not saved; the stored settings are unchanged. Run the command again.";
	}

	/**
	 * Why an add-on setting was not saved, from AddonSettings::last_failure().
	 *
	 * @param string $item "<addon id>.<key>".
	 * @return string
	 */
	private static function addon_refusal( string $item ): string {
		switch ( AddonSettings::last_failure() ) {
			case 'busy':
				return "Could not save '{$item}': another add-on settings save was running. Run the command again.";
			case 'too_large':
				return "Could not save '{$item}': the add-on's settings would be larger than the " . intdiv( AddonSettings::MAX_ADDON_BYTES, 1024 ) . ' KiB stored per add-on. Use a shorter value, then run the command again.';
			case 'database':
				return "Could not save '{$item}': the database refused to store the option perflocale_addon_settings, so the value may hold characters it cannot store. Check the value, then run the command again. "
					. ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? 'The database error is in the debug log.' : 'To log the database error, turn on WP_DEBUG_LOG and run the command again.' );
			case 'unchanged':
				return "Could not save '{$item}': a filter on the option perflocale_addon_settings kept the stored value. Check the plugins that filter it, then run the command again.";
			case 'unreadable':
				return "Could not save '{$item}': the stored add-on settings could not be read, so nothing was saved. Run the command again.";
		}

		return "Could not save '{$item}'. Check the add-on id and key, then run the command again.";
	}
}
