<?php
/**
 * The monthly MT cap and its usage counter: per site, or network-wide for a key the network supplies.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Admin\Typed;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * On multisite, a provider key from env, a constant or Connectors is the network's, and so is every AI Client send: its
 * cap is a network option only a super admin or WP-CLI changes, and its counter is one row in the main site's options
 * table (unique option_name keeps the atomic upsert).
 *
 * @since 1.0.8.1
 */
final class MtBudget {

	/**
	 * Network option (sitemeta) holding the network cap; absent = the per-site default.
	 */
	public const NETWORK_LIMIT_OPTION = 'perflocale_mt_network_char_limit';

	/**
	 * Counter name prefixes (+ Y_m).
	 */
	public const SITE_PREFIX    = 'perflocale_mt_usage_';
	public const NETWORK_PREFIX = 'perflocale_mt_net_usage_';

	/**
	 * Default cap, as the per-site setting's.
	 */
	private const DEFAULT_LIMIT = 500000;

	/**
	 * Built-in provider id => its key setting.
	 */
	private const KEY_SETTING = [
		'deepl'           => 'mt_deepl_api_key',
		'google'          => 'mt_google_api_key',
		'microsoft'       => 'mt_microsoft_api_key',
		'libretranslate'  => 'mt_libre_api_key',
		'external_agency' => 'mt_agency_api_key',
	];

	/**
	 * Constructor: the budget as read now (each admission reads its own).
	 *
	 * @param bool   $network  Network-wide cap and counter.
	 * @param int    $limit    Monthly cap, 0 for none.
	 * @param string $table    Options table holding the counter.
	 * @param bool   $unread   The cap could not be read (the budget refuses every send).
	 * @param string $provider Provider id whose calls spend it.
	 * @param string $month    Its month (Y_m, UTC).
	 */
	private function __construct(
		public readonly bool $network,
		public readonly int $limit,
		private readonly string $table,
		public readonly bool $unread,
		private readonly string $provider,
		private readonly string $month
	) {}

	/**
	 * The budget a provider's calls spend.
	 *
	 * @param Settings $settings    Settings.
	 * @param string   $provider_id Provider id; '' = the selected provider.
	 * @return self
	 */
	public static function of( Settings $settings, string $provider_id = '' ): self {
		$provider_id = '' === $provider_id ? $settings->get_mt_provider() : $provider_id;
		$month       = gmdate( 'Y_m' );

		if ( self::network_key( $settings, $provider_id ) ) {
			$limit = self::network_limit();

			return new self( true, $limit ?? self::DEFAULT_LIMIT, Typed::wpdb()->get_blog_prefix( get_main_site_id() ) . 'options', null === $limit, $provider_id, $month );
		}

		$limit = self::site_cap( $settings->get( 'mt_monthly_char_limit', self::DEFAULT_LIMIT ) );

		// get_option() gives the defaults on a failed read or an undecodable row: the stored row may only lower the cap.
		$limit = self::stored_site_limit( $limit );

		return new self( false, $limit ?? self::DEFAULT_LIMIT, self::site_table(), null === $limit, $provider_id, $month );
	}

	/**
	 * Tell listeners that a send was refused over this monthly limit; nothing is read when no one listens.
	 *
	 * @return void
	 */
	public function limit_reached(): void {
		if ( ! has_action( 'perflocale/mt/limit_reached' ) ) {
			return;
		}

		/**
		 * Fires when a machine translation send is refused because it would pass the monthly character limit. Once per
		 * refused call; it cannot change the refusal (listeners that alert someone should rate-limit themselves).
		 *
		 * @hook perflocale/mt/limit_reached
		 * @since 1.0.8.1
		 *
		 * @param string $scope       'network' for the limit shared across the network, else 'site'.
		 * @param int    $limit       The monthly limit in characters.
		 * @param int    $used        Characters counted this month; -1 when the counter could not be read.
		 * @param string $provider_id The provider the send was for.
		 */
		do_action( 'perflocale/mt/limit_reached', $this->network ? 'network' : 'site', $this->limit, $this->used() ?? -1, $this->provider );
	}

	/**
	 * The counter row this budget counts on (table and month), to tell two budgets' counters apart.
	 *
	 * @return string
	 */
	public function row(): string {
		return $this->table . ' ' . $this->month_key();
	}

	/**
	 * The options table holding the counter.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->table;
	}

	/**
	 * This site's options table ('' without a database object).
	 *
	 * @return string
	 */
	public static function site_table(): string {
		global $wpdb;

		return is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) ? $wpdb->options : '';
	}

	/**
	 * Whether the provider's calls spend the network cap (multisite only): a built-in provider's key from env, a constant
	 * or Connectors, and every AI Client send.
	 *
	 * @param Settings $settings    Settings.
	 * @param string   $provider_id Provider id.
	 * @return bool
	 */
	public static function network_key( Settings $settings, string $provider_id ): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		if ( 'wp_ai_client' === $provider_id ) {
			return true;
		}

		$key = self::KEY_SETTING[ $provider_id ] ?? '';

		return '' !== $key && $settings->is_overridden( $key );
	}

	/**
	 * The network cap, read past every filter and cache: a stored whole number (several rows: the lowest above 0), else
	 * the default; null when the read failed.
	 *
	 * @return int|null
	 */
	public static function network_limit(): ?int {
		$values = self::stored( 'SELECT meta_value FROM %i WHERE site_id = %d AND meta_key = %s', \PerfLocale\Util\Scalar::str( Typed::wpdb()->sitemeta ), get_current_network_id(), self::NETWORK_LIMIT_OPTION );

		return null === $values ? null : self::limit_of( $values );
	}

	/**
	 * A site cap setting as a cap: missing or not a number = the default, below 0 = 0 (unlimited).
	 *
	 * @param mixed $value Stored or filtered setting.
	 * @return int
	 */
	private static function site_cap( mixed $value ): int {
		return max( 0, Typed::int( $value, self::DEFAULT_LIMIT ) );
	}

	/**
	 * The lower above 0 of $limit and the cap in the stored settings row, read past every filter and cache (no row or no
	 * key: the default); null when the read failed or the row does not decode to settings.
	 *
	 * @param int $limit The cap Settings gave.
	 * @return int|null
	 */
	private static function stored_site_limit( int $limit ): ?int {
		$values = self::stored( 'SELECT option_value FROM %i WHERE option_name = %s', self::site_table(), Settings::OPTION_KEY );

		if ( null === $values ) {
			return null;
		}

		$stored = [];

		if ( [] !== $values ) {
			$raw = is_string( $values[0] ) ? trim( $values[0] ) : '';
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Only what get_option() decodes too (is_serialized() wants the closing brace); no objects.
			$stored = str_starts_with( $raw, 'a:' ) && str_ends_with( $raw, '}' ) ? @unserialize( $raw, [ 'allowed_classes' => false ] ) : false;
		}

		if ( ! is_array( $stored ) ) {
			return null;
		}

		$cap = self::site_cap( $stored['mt_monthly_char_limit'] ?? null );

		return $cap > 0 && ( 0 === $limit || $cap < $limit ) ? $cap : $limit;
	}

	/**
	 * One key's stored values as stored (no filter, no cache); null when the read failed or did not run as sent (cancelled,
	 * lost or rewritten). sitemeta has no unique key, so a key may hold several rows.
	 *
	 * @param literal-string $sql     Statement: %i the table, then the key's placeholders.
	 * @param mixed          ...$args The table, then the key's values.
	 * @return list<mixed>|null
	 */
	private static function stored( string $sql, mixed ...$args ): ?array {
		global $wpdb;

		// The table is unset outside multisite (sitemeta) or without a database.
		if ( ! $wpdb instanceof \wpdb || '' === ( $args[0] ?? '' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Literal statements with their placeholders.
		$prepared = $wpdb->prepare( $sql, ...$args );

		// Only this statement's rows: get_results() would give the previous rows or none when query() returned false.
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $prepared ) ? $prepared : null );

		return null === $rows ? null : array_map( static fn( array $row ): mixed => array_values( $row )[0] ?? null, $rows );
	}

	/**
	 * The cap the stored values give: none = the default, a value that is not a whole number = the default, several = the
	 * lowest above 0 (0 = unlimited only when every row says so).
	 *
	 * @param array<int, mixed> $values Stored values.
	 * @return int
	 */
	private static function limit_of( array $values ): int {
		$limits = [];

		foreach ( $values as $raw ) {
			$limits[] = is_string( $raw ) && 1 === preg_match( '/^[0-9]{1,12}$/D', trim( $raw ) ) ? (int) $raw : self::DEFAULT_LIMIT;
		}

		$capped = array_filter( $limits, static fn( int $l ): bool => $l > 0 );

		return match ( true ) {
			[] === $limits => self::DEFAULT_LIMIT,
			[] === $capped => 0,
			default        => min( $capped ),
		};
	}

	/**
	 * The budget's month counter row name.
	 *
	 * @return string
	 */
	public function month_key(): string {
		return ( $this->network ? self::NETWORK_PREFIX : self::SITE_PREFIX ) . $this->month;
	}

	/**
	 * Characters counted this month; null when the read failed (callers refuse then).
	 *
	 * @return int|null
	 */
	public function used(): ?int {
		if ( $this->unread ) {
			return null;
		}

		if ( ! $this->network && self::site_table() === $this->table ) {
			return Typed::int( get_option( $this->month_key(), 0 ) );
		}

		$wpdb = Typed::wpdb();
		$sql  = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->table, $this->month_key() );

		if ( null === $sql ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The counter row, uncached on purpose; prepared above.
		$value = $wpdb->get_var( $sql );

		// wpdb clears last_error at every query: an error here is this read's.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return Typed::int( $value );
	}

	/**
	 * Whether sending $chars more would pass the cap (a failed read counts as passing).
	 *
	 * @param int $chars Characters.
	 * @return bool
	 */
	public function would_exceed( int $chars ): bool {
		if ( 0 === $this->limit ) {
			return false;
		}

		$used = $this->used();

		return null === $used || $used >= $this->limit || ( $used + max( 0, $chars ) ) > $this->limit;
	}

	/**
	 * Count $chars of one send under the cap, before it goes out: one conditional UPDATE (an upsert without a cap). Only
	 * ever adds, so a statement wpdb runs twice over-counts and never opens room.
	 *
	 * @param int $chars Characters (> 0).
	 * @return bool|null True counted, false over the cap (0 rows: also a replay that already counted), null a failed write.
	 */
	public function admit( int $chars ): ?bool {
		if ( 0 === $this->limit ) {
			$this->count( $chars );

			return true;
		}

		global $wpdb;
		/**
		 * WordPress database access object (also a test double: hence not Typed::wpdb()).
		 *
		 * @var \wpdb $wpdb
		 */

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The counter row past the object cache; each statement is the prepare() result just before it.
		$update = $wpdb->prepare( 'UPDATE %i SET option_value = option_value + %d WHERE option_name = %s AND option_value + %d <= %d', $this->table, $chars, $this->month_key(), $chars, $this->limit );
		$won    = null === $update ? false : $wpdb->query( $update );

		// No row for this month yet: add it at 0 (adds nothing to a row another worker wrote), then once more.
		if ( 0 === $won ) {
			$row = $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, 0, 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 0", $this->table, $this->month_key() );
			$won = null === $row || false === $wpdb->query( $row ) ? false : $wpdb->query( $update );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$this->forget_cache();

		return is_int( $won ) ? $won > 0 : null;
	}

	/**
	 * Add $chars to the counter unconditionally (a send no cap gates, or one a provider counted without admit()).
	 *
	 * @param int $chars Characters (> 0).
	 * @return void
	 */
	public function count( int $chars ): void {
		global $wpdb;
		/**
		 * WordPress database access object (also a test double: hence not Typed::wpdb()).
		 *
		 * @var \wpdb $wpdb
		 */

		// One atomic upsert: a get_option() read-modify-write undercounts under parallel runs; not add_option(), whose
		// upsert resets a row another worker incremented. Docs: docs-ai/11-code-rationale.md, "MtBudget: who pays, and a counter that only grows".
		$sql = $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %d, 'no') ON DUPLICATE KEY UPDATE option_value = option_value + %d", $this->table, $this->month_key(), $chars, $chars );

		if ( null !== $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- As admit().
			$wpdb->query( $sql );
		}

		$this->forget_cache();
	}

	/**
	 * As add_option() does: drop the counter from core's `notoptions` (else every get_option() answers 0 and the cap is
	 * off) and its cached value. Only this site's table is in that cache.
	 *
	 * @return void
	 */
	private function forget_cache(): void {
		if ( self::site_table() !== $this->table ) {
			return;
		}

		$key = $this->month_key();

		\PerfLocale\Database\NotOptions::unlist( [ $key ] );
		wp_cache_delete( $key, 'options' );
	}
}
