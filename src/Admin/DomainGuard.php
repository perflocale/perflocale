<?php
/**
 * The one check of language domains and host modes, run by the settings write under its lock.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Router\BrowserUrl;
use PerfLocale\Router\HostMap;
use PerfLocale\Router\LanguageRouter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/DomainHost.php';
require_once __DIR__ . '/../Router/BrowserUrl.php';
require_once __DIR__ . '/../Router/HostMap.php';

/**
 * Judged on values (a changed map or a switch to a host mode), never on which caller wrote them. A failed read or any
 * refusal drops both url_mode and language_domains; the rest of the write saves. Cold: settings writes and Site Health.
 *
 * @since 1.0.8.1
 * @internal
 */
final class DomainGuard {

	/**
	 * The values to write and the refusal ([] when none), judged against a snapshot read now under the settings lock.
	 *
	 * @param array<string, mixed>                       $current Settings the write merges onto.
	 * @param array<string, mixed>                       $applied Values about to be merged.
	 * @param array<string, array{0: string, 1: string}> $pending Form rows: slug => [ canonical ('' deletes), printed ].
	 * @return array{0: array<string, mixed>, 1: array<int, string>}
	 */
	public static function at_write( array $current, array $applied, array $pending ): array {
		$old_map = self::map( $current['language_domains'] ?? [] );

		// A switch to a path or query mode on the stored map claims no host: no snapshot, so a failed read never blocks it.
		if ( [] === $pending && in_array( $applied['url_mode'] ?? null, [ 'subdirectory', 'query' ], true ) && ( ! array_key_exists( 'language_domains', $applied ) || self::map( $applied['language_domains'] ) === $old_map ) ) {
			unset( $applied['language_domains'] );

			return [ $applied, [] ];
		}

		[ $snap, $why ] = self::snapshot();

		// The row read past every cache must be the one this write merges onto.
		$settings = null === $snap ? [] : $snap['settings'];

		foreach ( [ 'url_mode', 'language_domains' ] as $key ) {
			if ( null !== $snap && array_key_exists( $key, $settings ) && $settings[ $key ] !== ( $current[ $key ] ?? null ) ) {
				[ $snap, $why ] = [ null, 'busy' ];
			}
		}

		if ( null === $snap ) {
			return [ self::drop( $applied ), [ $why ] ];
		}

		$new_map  = array_key_exists( 'language_domains', $applied ) ? self::map( $applied['language_domains'] ) : $old_map;
		$old_mode = is_string( $current['url_mode'] ?? null ) ? $current['url_mode'] : '';
		$new_mode = array_key_exists( 'url_mode', $applied ) && is_string( $applied['url_mode'] ) ? $applied['url_mode'] : $old_mode;

		if ( [] !== $pending ) {
			[ $new_map, $refusal ] = self::apply_rows( $old_map, $pending );

			if ( [] !== $refusal ) {
				return [ self::drop( $applied ), $refusal ];
			}
		}

		// A value any writer adds or changes must be a host: one parse() refuses is never judged as text.
		foreach ( $new_map as $slug => $value ) {
			[ $canonical, $reason ] = '' === $value || $value === ( $old_map[ $slug ] ?? null ) ? [ '', '' ] : DomainHost::parse( $value );

			if ( null === $canonical ) {
				return [ self::drop( $applied ), [ 'invalid', $slug, $reason ] ];
			}
		}

		$refusal = [];
		$checked = false;

		if ( $new_map !== $old_map ) {
			$refusal = self::problem( 'domain', $new_map, $snap );
			$checked = true;
		}

		if ( [] === $refusal && $new_mode !== $old_mode && in_array( $new_mode, [ 'domain', 'subdomain' ], true ) ) {
			$refusal = self::problem( $new_mode, $new_map, $snap );
			$checked = true;
		}

		if ( [] === $refusal && $checked ) {
			/**
			 * Refuse a language domain or host-mode change core accepts (DNS, certificate or CDN not ready). Runs under the
			 * settings lock, on writes only, after core found no problem; it can add a refusal, never clear one.
			 *
			 * @hook perflocale/language_domains/refuse
			 * @since 1.0.8.1
			 * @param string                $reason       '' to allow; a non-empty text refuses (shown escaped, 200 characters at most).
			 * @param string                $mode         URL mode after the write.
			 * @param array<string, string> $domains      Slug => domain after the write.
			 * @param array<int, string>    $active_slugs Active language slugs, read now.
			 */
			/**
			 * A callback may return anything; only a non-empty string refuses.
			 *
			 * @var mixed $text
			 */
			$text = apply_filters( 'perflocale/language_domains/refuse', '', $new_mode, $new_map, $snap['slugs'] );

			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$clean   = sanitize_text_field( wp_strip_all_tags( $text ) );
				$refusal = [ 'filter', 1 === preg_match( '/^.{0,200}/su', $clean, $m ) ? $m[0] : '' ];
			}
		}

		if ( [] !== $refusal ) {
			return [ self::drop( $applied ), $refusal ];
		}

		if ( $new_map !== $old_map ) {
			$applied['language_domains'] = $new_map;
		} else {
			unset( $applied['language_domains'] );
		}

		return [ $applied, [] ];
	}

	/**
	 * Why this mode cannot serve these domains: [ 'shared', owner, slug, host ], [ 'default_hidden', slug, default,
	 * host ], [ 'home_name' ], or [] when nothing is wrong. Other modes: always [].
	 *
	 * @param string                $mode    URL mode.
	 * @param array<string, string> $domains Slug => domain.
	 * @param array<string, mixed>  $snap    A snapshot().
	 * @phpstan-param array{settings: array<mixed>, slugs: array<int, string>, default: string, home: string} $snap
	 * @return array<int, string>
	 */
	public static function problem( string $mode, array $domains, array $snap ): array {
		if ( 'subdomain' === $mode ) {
			[ $home ] = DomainHost::parse( $snap['home'] );

			return null === $home || DomainHost::is_ip( DomainHost::identity( $home ) ) ? [ 'home_name' ] : [];
		}

		if ( 'domain' !== $mode ) {
			return [];
		}

		$keys = [];

		// Each row as the links write it, then its host: a row written blank (a default or leading-zero port) claims none.
		foreach ( $domains as $slug => $value ) {
			$keys[ $slug ] = self::key( BrowserUrl::authority( $value ) );
		}

		// The home host as a browser sends it (an expanded IPv6 address arrives compressed).
		$home  = self::key( BrowserUrl::authority( $snap['home'] ) );
		$hosts = HostMap::build( $snap['default'], $home, $keys, $snap['slugs'] );

		foreach ( $snap['slugs'] as $slug ) {
			$key = $keys[ $slug ] ?? '';

			if ( '' !== $key && ( $hosts[ $key ] ?? null ) !== $slug ) {
				return [ 'shared', (string) ( $hosts[ $key ] ?? '' ), $slug, $key ];
			}
		}

		if ( '' !== $snap['default'] && ! in_array( $snap['default'], $hosts, true ) ) {
			return [ 'default_hidden', (string) ( $hosts[ $home ] ?? '' ), $snap['default'], $home ];
		}

		return [];
	}

	/**
	 * Settings, active languages and the home host, each read past every cache: [ snapshot, '' ], or [ null, 'busy' ]
	 * (settings or home unreadable, or no home host) or [ null, 'read' ] (languages unreadable).
	 *
	 * @return array{0: array{settings: array<mixed>, slugs: array<int, string>, default: string, home: string}|null, 1: string}
	 */
	public static function snapshot(): array {
		global $wpdb;

		$row      = \PerfLocale\Database\OptionRead::of( 'perflocale_settings' );
		$settings = null === $row->bytes ? [] : maybe_unserialize( $row->bytes );

		// The raw row must be readable; the value compared is what the router uses (WP_HOME and filters included).
		$raw  = \PerfLocale\Database\OptionRead::of( 'home' );
		$home = get_option( 'home' );
		$home = is_string( $home ) ? wp_parse_url( $home, PHP_URL_HOST ) : null;

		if ( $row->failed || ! is_array( $settings ) || $raw->failed || $raw->absent() || ! is_string( $home ) || '' === $home ) {
			return [ null, 'busy' ];
		}

		$rows = $wpdb instanceof \wpdb ? \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT * FROM %i WHERE is_active = 1 ORDER BY sort_order ASC, id ASC', \PerfLocale\Database\Schema::table( 'languages' ) ) ) : null;

		if ( null === $rows ) {
			return [ null, 'read' ];
		}

		$slugs   = [];
		$default = '';

		foreach ( $rows as $lang ) {
			if ( ! is_string( $lang['slug'] ?? null ) || '' === $lang['slug'] ) {
				return [ null, 'read' ];
			}

			$slugs[] = $lang['slug'];
			$default = '' === $default && is_numeric( $lang['is_default'] ?? null ) && 1 === (int) $lang['is_default'] ? $lang['slug'] : $default;
		}

		return [
			[
				'settings' => $settings,
				'slugs'    => $slugs,
				'default'  => $default,
				'home'     => $home,
			],
			'',
		];
	}

	/**
	 * The form's rows applied to the stored map, compare-and-set per row: [ map, [] ], else [ stored map, [ 'changed' ] ]
	 * or [ stored map, [ 'changed', slug, holder, host ] ] (a clear of a host another language now holds).
	 *
	 * @param array<string, string>                      $stored Stored map.
	 * @param array<string, array{0: string, 1: string}> $rows   Slug => [ canonical ('' deletes), printed ].
	 * @return array{0: array<string, string>, 1: array<int, string>}
	 */
	private static function apply_rows( array $stored, array $rows ): array {
		$out = $stored;

		foreach ( $rows as $slug => [ $value, $was ] ) {
			$now = $stored[ $slug ] ?? '';

			// Changed since printing, unless to exactly this value (a replayed form whose save already landed).
			if ( $now !== $was && $now !== $value ) {
				return [ $stored, [ 'changed' ] ];
			}

			// A row already gone is a replayed clear only while no language holds the host it showed (a rename moves it)
			// other than one this form gives it to.
			if ( '' === $value && '' === $now && '' !== $was ) {
				foreach ( $stored as $other => $host ) {
					if ( self::key( $host ) === self::key( $was ) && $host !== ( $rows[ $other ][0] ?? null ) ) {
						return [ $stored, [ 'changed', (string) $slug, (string) $other, $was ] ];
					}
				}
			}

			if ( '' === $value ) {
				unset( $out[ $slug ] );
			} else {
				$out[ $slug ] = $value;
			}
		}

		return [ $out, [] ];
	}

	/**
	 * The host a stored value is shared on: its canonical identity, else the router's normalised host.
	 *
	 * @param string $value Stored domain.
	 * @return string
	 */
	private static function key( string $value ): string {
		[ $canonical ] = DomainHost::parse( $value );

		return null === $canonical ? LanguageRouter::normalize_host( $value ) : DomainHost::identity( $canonical );
	}

	/**
	 * Slug => domain, string values only.
	 *
	 * @param mixed $domains Stored or written value.
	 * @return array<string, string>
	 */
	private static function map( mixed $domains ): array {
		$out = [];

		foreach ( is_array( $domains ) ? $domains : [] as $slug => $host ) {
			if ( is_string( $host ) ) {
				$out[ (string) $slug ] = $host;
			}
		}

		return $out;
	}

	/**
	 * These values without the URL mode and the domains.
	 *
	 * @param array<string, mixed> $applied Values.
	 * @return array<string, mixed>
	 */
	private static function drop( array $applied ): array {
		unset( $applied['url_mode'], $applied['language_domains'] );

		return $applied;
	}
}
