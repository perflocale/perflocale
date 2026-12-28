<?php
/**
 * WooCommerce currency rows: one edit of wc_currencies, resolved inside the settings lock against the stored row.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded on first use by the settings writer, the settings view and the import/CLI callers: never on the front end.
 * A number is stored only with the store currency it was set for (MultiCurrency::row_rate()).
 *
 * @since 1.0.8.3
 */
final class CurrencyRows {

	/** Keys a row's version covers: what prices it. */
	private const MONEY = [ 'currency_code', 'exchange_rate', 'base_currency', 'manual_rate' ];

	/** Display values a row may store. */
	private const DISPLAY = [ 'symbol', 'code' ];

	/** Position values a row may store. */
	private const POSITION = [ 'default', 'left', 'left_space', 'right', 'right_space' ];

	/**
	 * Refused rows of the last resolve(): slug => [ reason, shown code, posted code ].
	 *
	 * @var array<string, array{0: string, 1: string, 2: string}>
	 */
	private array $refused = [];

	/**
	 * Whole-table refusal of the last resolve(): '', 'store-currency' or 'stored-map' (the stored map is not a map).
	 *
	 * @var string
	 */
	private string $whole = '';

	/**
	 * The store currency each row's number without base_currency was for at its first resolve: slug => code, store
	 * currency rows included. A retry reads newer rows and store currency, so it may not take another one.
	 *
	 * @var array<string, string>
	 */
	private array $inherited = [];

	/**
	 * Whether the form, its auto-sync box untouched, was printed under the other auto-sync state than the stored one.
	 *
	 * @var bool
	 */
	private bool $auto_moved = false;

	/**
	 * One edit.
	 *
	 * @param string       $origin    'form' (patch of the posted rows), 'cli' or 'file' (the whole map).
	 * @param array<mixed> $rows      Posted rows (form) or the given map.
	 * @param string       $page_base The store currency the form was rendered for; '' for a map.
	 * @param bool|null    $auto      The posted auto-sync value (form), null when not posted.
	 * @param bool         $auto_kept Whether that value is the one the form was printed with: no edit, the stored one stays.
	 */
	private function __construct( public readonly string $origin, public readonly array $rows, public readonly string $page_base, public readonly ?bool $auto, private readonly bool $auto_kept = false ) {}

	/**
	 * The settings form's currency table.
	 *
	 * @param array<mixed> $posted    wc_currencies as posted (unslashed).
	 * @param string       $page_base wc_currencies_for as posted.
	 * @param bool         $auto      The posted auto-sync checkbox.
	 * @param bool         $auto_kept Whether the checkbox is as printed (SettingsPage::box()).
	 * @return self
	 */
	public static function form( array $posted, string $page_base, bool $auto, bool $auto_kept = false ): self {
		return new self( 'form', $posted, MultiCurrency::base_code( $page_base ), $auto, $auto_kept );
	}

	/**
	 * A whole map from WP-CLI ('cli') or an import file ('file').
	 *
	 * @param array<mixed> $rows   Slug => row.
	 * @param string       $origin 'cli' or 'file'.
	 * @return self
	 */
	public static function map( array $rows, string $origin ): self {
		return new self( 'cli' === $origin ? 'cli' : 'file', $rows, '', null );
	}

	/**
	 * A row's version: a hash of its money keys as stored (absent stays absent); '0' for no row.
	 *
	 * @param mixed $row Stored row.
	 * @return string
	 */
	public static function version( mixed $row ): string {
		if ( ! is_array( $row ) ) {
			return '0';
		}

		$money = [];

		foreach ( self::MONEY as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$money[ $key ] = $row[ $key ];
			}
		}

		return substr( md5( serialize( $money ) ), 0, 12 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A content hash, never unserialized.
	}

	/**
	 * Whether a store currency is one WooCommerce knows (get_woocommerce_currencies(), custom codes through its filter).
	 * Writers only: the storefront reads the stored shape (MultiCurrency::base_code()).
	 *
	 * @param string $base MultiCurrency::base_code().
	 * @return bool
	 */
	public static function known_base( string $base ): bool {
		return '' !== $base && function_exists( 'get_woocommerce_currencies' ) && array_key_exists( $base, (array) get_woocommerce_currencies() );
	}

	/**
	 * The store currency from woocommerce_currency's row bytes, as get_option() serves it to the shop (core's filters in
	 * core's order); '' for no row. The caller has already refused a failed read.
	 *
	 * @param string|null $bytes The row's bytes; null: no row.
	 * @return string MultiCurrency::base_code().
	 */
	public static function store_base( ?string $bytes ): string {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_option()'s own filters for this option.
		$pre = apply_filters( 'pre_option_woocommerce_currency', false, 'woocommerce_currency', '' );
		$pre = apply_filters( 'pre_option', $pre, 'woocommerce_currency', '' );

		if ( false !== $pre ) {
			return MultiCurrency::base_code( $pre );
		}

		return null === $bytes ? '' : MultiCurrency::base_code( apply_filters( 'option_woocommerce_currency', maybe_unserialize( $bytes ), 'woocommerce_currency' ) );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * A form row's `[shown]` marker as the page prints it ("VERSION|CODE|RATE|MODE"); null when malformed.
	 * Used by the page check and the writer, so both refuse the same markers.
	 *
	 * @param mixed $raw Posted marker.
	 * @return array{0: string, 1: string, 2: string, 3: string}|null
	 */
	public static function shown( mixed $raw ): ?array {
		$parts = is_string( $raw ) ? explode( '|', $raw ) : [];

		if ( 4 !== count( $parts ) || 1 !== preg_match( '/^(0|[0-9a-f]{12})$/', $parts[0] ) || 1 !== preg_match( '/^([A-Za-z]{3})?$/', $parts[1] )
			|| ( '' !== $parts[2] && null === MultiCurrency::usable_rate( $parts[2] ) ) || ! in_array( $parts[3], [ 'r', 'e', 'm' ], true ) ) {
			return null;
		}

		return [ $parts[0], $parts[1], $parts[2], $parts[3] ];
	}

	/**
	 * Whether a settings form POST edits the currency table: per-language currency ticked and rows posted. A hidden
	 * table still posts its rows; the page check and the edit both ask this, so they agree.
	 *
	 * @param array<mixed> $post The POST (slashed or not).
	 * @return bool
	 * @phpstan-assert-if-true array{wc_currencies: non-empty-array<mixed>, ...} $post
	 */
	public static function form_edits( array $post ): bool {
		return isset( $post['wc_currency_per_lang'] ) && ! empty( $post['wc_currencies'] ) && is_array( $post['wc_currencies'] );
	}

	/**
	 * Refused rows of the last resolve().
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function refused(): array {
		return $this->refused;
	}

	/**
	 * Whole-table refusal of the last resolve(): '', 'store-currency' or 'stored-map'.
	 *
	 * @return string
	 */
	public function whole(): string {
		return $this->whole;
	}

	/**
	 * The settings patch this edit makes on $current (inside the lock): wc_currencies, and for the form the
	 * auto-sync value (the stored one while the box is as printed) unless a row was refused. [] when the table is refused whole.
	 *
	 * @param array<string, mixed> $current Settings as read in this attempt.
	 * @return array<string, mixed>
	 */
	public function resolve( array $current ): array {
		$this->refused = [];
		$this->whole   = '';

		// An empty table over none holds no money: nothing to judge by the store currency, also without WooCommerce.
		if ( 'file' === $this->origin && [] === $this->rows && [] === ( $current['wc_currencies'] ?? [] ) ) {
			return [ 'wc_currencies' => [] ];
		}

		$read = \PerfLocale\Database\OptionRead::of( 'woocommerce_currency' );
		$base = $read->failed ? '' : self::store_base( $read->bytes );

		if ( '' === $base || ! self::known_base( $base ) || ( 'form' === $this->origin && $this->page_base !== $base ) ) {
			$this->whole = 'store-currency';

			return [];
		}

		$stored = $current['wc_currencies'] ?? [];
		$is_map = 'form' !== $this->origin;

		// A stored map that is not one proves no row; only an explicit empty map may replace it.
		if ( ! is_array( $stored ) && ! ( $is_map && [] === $this->rows ) ) {
			$this->whole = 'stored-map';

			return [];
		}

		$stored = is_array( $stored ) ? $stored : [];
		$langs  = \PerfLocale\Router\UrlBases\Inputs::slugs();

		// A map (WP-CLI, import) is all or nothing: any refused row keeps the stored map (and the caller its auto-sync).
		if ( $is_map ) {
			$rows = $this->resolve_map( $stored, $base, $langs );

			return [] === $this->refused ? [ 'wc_currencies' => $rows ] : [];
		}

		$was_auto          = ! empty( $current['wc_exchange_rate_auto'] );
		$auto              = $this->auto_kept ? $was_auto : ( $this->auto ?? $was_auto );
		$this->auto_moved  = $this->auto_kept && $this->auto !== $was_auto;
		$pin               = $was_auto && ! $auto;
		[ $pinned, $kept ] = $this->form_map( $stored, $base, $pin, $langs );

		// Auto-sync changes only with every row saved (off: its pins with it); else a price moves to an unseen number.
		if ( [] !== $this->refused ) {
			return [ 'wc_currencies' => $kept ];
		}

		return null === $this->auto ? [ 'wc_currencies' => $pinned ] : [
			'wc_currencies'         => $pinned,
			'wc_exchange_rate_auto' => $auto,
		];
	}

	/**
	 * The stored map with the posted rows applied, in one pass: [ with auto-sync going off as posted, with it kept ].
	 * The two differ only in synced rows the page showed ('r'), pinned when it goes off; a refused row is the stored row
	 * in both, and the refusals are those of the first (any refusal keeps the stored auto-sync).
	 *
	 * @param array<mixed>      $stored Stored map.
	 * @param string            $base   Store currency now.
	 * @param bool              $pin    Auto-sync goes off in this save.
	 * @param list<string>|null $langs  Language slugs; null when unread.
	 * @return array{0: array<mixed>, 1: array<mixed>}
	 * @phpstan-impure Sets $this->refused.
	 */
	private function form_map( array $stored, string $base, bool $pin, ?array $langs ): array {
		$this->refused = [];
		$maps          = [ $stored, $stored ];

		foreach ( $this->rows as $slug => $post ) {
			$slug = sanitize_key( (string) $slug );

			if ( '' === $slug || ! is_array( $post ) ) {
				continue;
			}

			$row  = $this->form_row( $slug, $post, $stored[ $slug ] ?? null, $base, $pin, $langs );
			$rows = [ $row, $row ];

			// A synced row not refused: also as it stays when auto-sync is kept (never a refusal of this save).
			if ( $pin && false !== $row && 'r' === ( self::shown( $post['shown'] ?? null )[3] ?? '' ) ) {
				$refused = $this->refused;
				$kept    = $this->form_row( $slug, $post, $stored[ $slug ] ?? null, $base, false, $langs );

				$this->refused = $refused;
				$rows[1]       = $kept;
			}

			foreach ( $rows as $i => $one ) {
				if ( null === $one ) {
					unset( $maps[ $i ][ $slug ] );
				} elseif ( false !== $one ) {
					$maps[ $i ][ $slug ] = $one;
				}
			}
		}

		return $maps;
	}

	/**
	 * One posted row against the stored one: the row to store, null to remove it, false to keep the stored row.
	 *
	 * @param string            $slug   Language slug.
	 * @param array<mixed>      $post   Posted fields.
	 * @param mixed             $stored Stored row.
	 * @param string            $base   Store currency now (= the page's).
	 * @param bool              $pin    Auto-sync goes off in this save.
	 * @param list<string>|null $langs  Language slugs; null when unread.
	 * @return array<mixed>|null|false
	 */
	private function form_row( string $slug, array $post, mixed $stored, string $base, bool $pin, ?array $langs ): array|null|false {
		$shown = self::shown( $post['shown'] ?? null );

		if ( null === $shown ) {
			return $this->refuse( $slug, 'changed', '', '' );
		}

		[ $s_version, $s_code, $s_rate, $s_mode ] = $shown;

		// A field never posted is no edit; one posted with another shape is refused (W6).
		if ( ! array_key_exists( 'currency_code', $post ) ) {
			return false;
		}

		if ( ! is_string( $post['currency_code'] ) ) {
			return $this->refuse( $slug, 'invalid', $s_code, '' );
		}

		if ( array_key_exists( 'exchange_rate', $post ) && ! is_string( $post['exchange_rate'] ) ) {
			return $this->refuse( $slug, 'rate', $s_code, '' );
		}

		$stored   = is_array( $stored ) ? $stored : null;
		$raw_code = trim( $post['currency_code'] );
		$fresh    = self::version( $stored ) === $s_version;

		// An emptied code removes the row the page showed; never posted or never shown is no edit.
		if ( '' === $raw_code ) {
			if ( '' === $s_code || null === $stored ) {
				return false;
			}

			return $fresh ? null : $this->refuse( $slug, 'changed', $s_code, '' );
		}

		if ( 1 !== preg_match( '/^[A-Za-z]{3}$/', $raw_code ) ) {
			return $this->refuse( $slug, 'invalid', $s_code, $raw_code );
		}

		$code   = strtoupper( $raw_code );
		$manual = ! empty( $post['manual_rate'] );
		$text   = trim( \PerfLocale\Util\Scalar::str( $post['exchange_rate'] ?? '' ) );
		$keyed  = '1' === \PerfLocale\Util\Scalar::str( $post['typed'] ?? '' );
		// An absent rate field is no edit (a cut or crafted post), never an emptied rate. A read-only synced input
		// under its shown code changes only by script (a code edit empties it), so only a keyed rate is the owner's.
		$typed = array_key_exists( 'exchange_rate', $post ) && ( $keyed || ( $text !== $s_rate && ! ( 'r' === $s_mode && $code === strtoupper( $s_code ) ) ) );
		$looks = [
			'display'  => in_array( $post['display'] ?? '', self::DISPLAY, true ) ? $post['display'] : 'symbol',
			'position' => in_array( $post['position'] ?? '', self::POSITION, true ) ? $post['position'] : 'default',
		];

		// A deleted language's row is never created again; an unread language list proves neither, so the row is named.
		if ( null === $stored && ( null === $langs || ! in_array( $slug, $langs, true ) ) ) {
			return null === $langs ? $this->refuse( $slug, 'changed', $s_code, $code ) : false;
		}

		$touched = $typed || $code !== strtoupper( $s_code ) || $manual !== ( 'm' === $s_mode ) || ( $pin && 'r' === $s_mode && '' !== $s_rate );

		// Money as the page showed it: kept as stored now, only display and position applied.
		if ( ! $touched ) {
			return null === $stored ? false : array_merge( $stored, $looks );
		}

		// An edited rate without Manual would now be priced another way than the page showed.
		if ( $this->auto_moved && ! $manual && $code !== $base ) {
			return $this->refuse( $slug, 'changed', $s_code, $code );
		}

		$money = [
			'currency_code' => $code,
			'manual_rate'   => $manual,
		];

		if ( $code !== $base ) {
			$number = null;

			if ( $typed ) {
				$number = '' === $text ? null : MultiCurrency::usable_rate( $text );

				if ( '' !== $text && null === $number ) {
					return $this->refuse( $slug, 'rate', $s_code, $code );
				}
			} elseif ( $code !== strtoupper( $s_code ) && '' !== $s_rate ) {
				// The number shown was for the shown code, not this one.
				return $this->refuse( $slug, 'currency-rate', $s_code, $code );
			} elseif ( '' !== $s_rate && ( 'r' !== $s_mode || $manual || $pin ) ) {
				// Shown, not typed: a synced number newly pinned, or the row's own number under its own code.
				$number = MultiCurrency::usable_rate( $s_rate );
				// A synced 1 pinned when auto-sync goes off is the owner's 1: kept with Manual.
				$manual = $manual || ( $pin && 'r' === $s_mode && 1.0 === $number );
			}

			if ( ( null === $number && $manual ) || ( 1.0 === $number && ! $manual ) ) {
				return $this->refuse( $slug, 'rate', $s_code, $code );
			}

			$money['manual_rate'] = $manual;

			if ( null !== $number ) {
				$money['exchange_rate'] = $number;
				$money['base_currency'] = $base;
			}
		} else {
			// No rate, but named: 1.0.8.2 prices an unnamed Manual row 1:1 under a later store currency (rollback).
			$money['base_currency'] = $base;
		}

		$row = array_merge( $money, $looks );

		if ( null !== $stored && self::version( $row ) === self::version( $stored ) ) {
			return array_merge( $stored, $looks );
		}

		return $fresh ? $row : $this->refuse( $slug, 'changed', $s_code, $code );
	}

	/**
	 * A whole map (WP-CLI or import): each row checked and refusals recorded; resolve() stores it only with none.
	 *
	 * @param array<mixed>      $stored Stored map.
	 * @param string            $base   Store currency now.
	 * @param list<string>|null $langs  Language slugs; null when unread.
	 * @return array<mixed>
	 * @phpstan-impure Sets $this->refused.
	 */
	private function resolve_map( array $stored, string $base, ?array $langs ): array {
		$map = [];

		foreach ( $this->rows as $key => $given ) {
			$slug = sanitize_key( (string) $key );

			// A key that is not its own slug (empty, or EN beside en) names no row: refused, never skipped.
			if ( (string) $key !== $slug ) {
				$this->refuse( (string) $key, 'language', '', is_array( $given ) ? self::code_of( $given ) : '' );
				continue;
			}

			$row = is_array( $given ) ? $this->map_row( $slug, $given, $stored[ $slug ] ?? null, $base ) : $this->refuse( $slug, 'invalid', '', '' );

			if ( false === $row ) {
				if ( isset( $stored[ $slug ] ) ) {
					$map[ $slug ] = $stored[ $slug ];
				}

				continue;
			}

			// A deleted language's row is never created again.
			if ( ! isset( $stored[ $slug ] ) && ( null === $langs || ! in_array( $slug, $langs, true ) ) ) {
				$this->refuse( $slug, 'language', '', self::code_of( $given ) );
				continue;
			}

			$old          = $stored[ $slug ] ?? null;
			$map[ $slug ] = is_array( $old ) && self::version( $old ) === self::version( $row ) && ( $old['display'] ?? null ) === $row['display'] && ( $old['position'] ?? null ) === $row['position'] ? $old : $row;
		}

		return $map;
	}

	/**
	 * One given row, normalised; null when refused.
	 *
	 * @param string       $slug   Language slug.
	 * @param array<mixed> $given  Given row.
	 * @param mixed        $stored Stored row.
	 * @param string       $base   Store currency now.
	 * @return array<string, mixed>|false
	 */
	private function map_row( string $slug, array $given, mixed $stored, string $base ): array|false {
		$code = self::code_of( $given );

		if ( 1 !== preg_match( '/^[A-Za-z]{3}$/', $code ) ) {
			return $this->refuse( $slug, 'invalid', '', $code );
		}

		$code   = strtoupper( $code );
		$manual = $given['manual_rate'] ?? false;

		// A given store currency must be valid, with or without a number (W9).
		if ( array_key_exists( 'base_currency', $given ) && ! self::known_base( MultiCurrency::base_code( $given['base_currency'] ) ) ) {
			return $this->refuse( $slug, 'base', '', $code );
		}

		if ( 'file' === $this->origin && ! is_bool( $manual ) ) {
			return $this->refuse( $slug, 'manual', '', $code );
		}

		$manual = (bool) $manual;
		$row    = [
			'currency_code' => $code,
			'manual_rate'   => $manual,
		];

		$number = null;

		// Every given rate is checked, a store currency row's too: one bad value refuses the whole map.
		if ( array_key_exists( 'exchange_rate', $given ) ) {
			$number = MultiCurrency::usable_rate( $given['exchange_rate'] );

			if ( null === $number ) {
				return $this->refuse( $slug, 'rate', '', $code );
			}
		}

		// Manual without a rate, as the form refuses it: versions up to 1.0.8.2 would price it 1:1 after a rollback.
		if ( null === $number && $manual && $code !== $base ) {
			return $this->refuse( $slug, 'rate', '', $code );
		}

		if ( null !== $number ) {
			// A store currency row's number is for that currency; recorded too, so a retry on another one refuses.
			$for = $code === $base ? $base : $this->map_base( $given, $stored, $code, $number, $base );

			if ( '' === $for ) {
				return $this->refuse( $slug, 'base', '', $code );
			}

			if ( ! array_key_exists( 'base_currency', $given ) ) {
				if ( ( $this->inherited[ $slug ] ?? $for ) !== $for ) {
					return $this->refuse( $slug, 'changed', '', $code );
				}

				$this->inherited[ $slug ] = $for;
			}

			// The old placeholder (1 without Manual) was "no rate": stored without a number.
			if ( $code !== $base && ( 1.0 !== $number || $manual ) ) {
				$row['exchange_rate'] = $number;
				$row['base_currency'] = $for;
			}
		}

		if ( $code === $base ) {
			$row['base_currency'] = $base; // As form_row().
		}

		$row['display']  = in_array( $given['display'] ?? '', self::DISPLAY, true ) ? $given['display'] : 'symbol';
		$row['position'] = in_array( $given['position'] ?? '', self::POSITION, true ) ? $given['position'] : 'default';

		return $row;
	}

	/**
	 * The store currency a given number is for: the given one (valid); for WP-CLI without one, the stored row's when
	 * code and number equal it, else the store currency now. '' when refused.
	 *
	 * @param array<mixed> $given  Given row.
	 * @param mixed        $stored Stored row.
	 * @param string       $code   Currency code.
	 * @param float        $number Given rate.
	 * @param string       $base   Store currency now.
	 * @return string
	 */
	private function map_base( array $given, mixed $stored, string $code, float $number, string $base ): string {
		if ( array_key_exists( 'base_currency', $given ) ) {
			$for = MultiCurrency::base_code( $given['base_currency'] );

			return self::known_base( $for ) ? $for : '';
		}

		if ( 'cli' !== $this->origin ) {
			return '';
		}

		// The stored number again: its own stamp; an absent one is today's store currency (as the upgrade task, L-10028),
		// a malformed one proves no pair, so it is refused.
		if ( is_array( $stored ) && MultiCurrency::row_code( $stored ) === $code && MultiCurrency::usable_rate( $stored['exchange_rate'] ?? null ) === $number ) {
			return array_key_exists( 'base_currency', $stored ) ? MultiCurrency::base_code( $stored['base_currency'] ) : $base;
		}

		return $base;
	}

	/**
	 * A given row's raw code.
	 *
	 * @param array<mixed> $given Row.
	 * @return string
	 */
	private static function code_of( array $given ): string {
		return trim( is_string( $given['currency_code'] ?? null ) ? $given['currency_code'] : '' );
	}

	/**
	 * Record a refused row: false, the stored row stays.
	 *
	 * @param string $slug Language slug.
	 * @param string $why  'invalid', 'manual', 'rate', 'currency-rate', 'changed', 'base' or 'language'.
	 * @param string $was  The code the page showed ('' for a map).
	 * @param string $now  The code posted or given.
	 * @return false
	 */
	private function refuse( string $slug, string $why, string $was, string $now ): bool {
		$this->refused[ $slug ] = [ $why, $was, $now ];

		return false;
	}

	/**
	 * The refused rows, one plain line each, e.g. "de (USD to PLN): the rate shown was for USD; enter a rate for PLN".
	 *
	 * @param array<string, array{0: string, 1: string, 2: string}> $refused CurrencyRows::refused().
	 * @return list<string>
	 */
	public static function refused_lines( array $refused ): array {
		$lines = [];

		foreach ( $refused as $slug => [ $why, $was, $now ] ) {
			$label = '' !== $was && '' !== $now && strtoupper( $was ) !== strtoupper( $now ) ? sprintf( '%1$s (%2$s to %3$s)', $slug, $was, $now ) : sprintf( '%1$s (%2$s)', $slug, '' !== $now ? $now : $was );

			$lines[] = $label . ': ' . match ( $why ) {
				'invalid'       => __( 'the currency code must be three letters', 'perflocale' ),
				'manual'        => __( 'Manual (manual_rate) must be true or false', 'perflocale' ),
				/* translators: 1: the currency code the page showed, 2: the code entered. */
				'currency-rate' => sprintf( __( 'the rate shown was for %1$s; enter a rate for %2$s', 'perflocale' ), $was, $now ),
				'changed'       => __( 'changed since this page loaded; reload the page', 'perflocale' ),
				'base'          => __( 'the rate has no valid store currency', 'perflocale' ),
				'language'      => __( 'no such language', 'perflocale' ),
				default         => __( 'enter a rate above 0 (tick Manual to use a rate of 1)', 'perflocale' ),
			};
		}

		return $lines;
	}
}
