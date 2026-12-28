<?php
/**
 * The site a paid job was started on.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The stamp in the args of a job that can pay a translation provider, so a copy of the database does not run it.
 * Hashes only: a search and replace would rewrite a plain address.
 *
 * @internal
 * @since 1.0.8.3
 */
final class JobSite {

	/**
	 * The stamp's key in the stored args.
	 */
	public const KEY = '__perflocale_site';

	/**
	 * Job types that can send to a paid provider.
	 */
	public const TYPES = [ 'bulk_translate', 'bulk_string_translate', 'site_translate', 'auto_translate', 'content_resync' ];

	/**
	 * Whether a job with these args can send to a paid provider: a ReSync run only with machine translation on.
	 *
	 * @param string       $type Job type.
	 * @param array<mixed> $args Job args.
	 * @return bool
	 */
	public static function can_pay( string $type, array $args ): bool {
		return in_array( $type, self::TYPES, true )
			&& ( 'content_resync' !== $type || ! empty( $args['machine'] ) || 'machine' === ( $args['fill'] ?? '' ) );
	}

	/**
	 * This site's stamp: the stored address, the address in use (WP_HOME and filters included) and the installation.
	 *
	 * @return string '' when the stored address could not be read.
	 */
	public static function stamp(): string {
		$row = \PerfLocale\Database\OptionRead::of( 'home' );

		if ( $row->failed ) {
			return '';
		}

		global $wpdb;

		$prefix  = $wpdb instanceof \wpdb ? $wpdb->base_prefix : '';
		$name    = defined( 'DB_NAME' ) ? constant( 'DB_NAME' ) : '';
		// Not DB_HOST: web and cron processes of one site can reach its database under different host names.
		$install = \PerfLocale\Util\StateHash::keyed( wp_salt( 'auth' ), 'perflocale-job-site', is_string( $name ) ? $name : '', \PerfLocale\Util\Scalar::str( $prefix ) );

		return self::address( $row->bytes ) . '.' . self::address( get_option( 'home' ) ) . '.' . substr( $install, 0, 16 );
	}

	/**
	 * Whether a job may run here. The stored address decides; the address in use may differ on one site (WP_HOME from
	 * the request, domain mapping), so it counts only when the installation differs too.
	 *
	 * @param array<mixed> $args Stored job args.
	 * @return bool|null True also without a stamp (a job from before 1.0.8.3); null when the address could not be read.
	 */
	public static function is_here( array $args ): ?bool {
		$stamp = $args[ self::KEY ] ?? null;

		if ( null === $stamp ) {
			return true;
		}

		$here = self::stamp();

		return '' === $here ? null : self::same( $stamp, $here );
	}

	/**
	 * The args without this site's stamp; another site's stays, so its job is no twin of one started here.
	 *
	 * @param array<mixed> $args Job args.
	 * @param string       $here stamp().
	 * @return array<mixed>
	 */
	public static function without( array $args, string $here ): array {
		if ( self::same( $args[ self::KEY ] ?? null, $here ) ) {
			unset( $args[ self::KEY ] );
		}

		return $args;
	}

	/**
	 * How the stored args of a job started at this stored address begin: the args and the stamp's first part.
	 *
	 * @param string $encoded JSON of the args without a stamp.
	 * @param string $here    stamp().
	 * @return string
	 */
	public static function twin_prefix( string $encoded, string $here ): string {
		return substr( $encoded, 0, -1 ) . ',"' . self::KEY . '":"' . substr( $here, 0, (int) strpos( $here, '.' ) + 1 );
	}

	/**
	 * Whether two stamps are of one site.
	 *
	 * @param mixed  $stamp A stored stamp.
	 * @param string $here  stamp().
	 * @return bool
	 */
	private static function same( mixed $stamp, string $here ): bool {
		$then = is_string( $stamp ) ? explode( '.', $stamp ) : [];
		$now  = explode( '.', $here );

		return 3 === count( $then ) && 3 === count( $now ) && $then[0] === $now[0]
			&& ( $then[2] === $now[2] || ( '' !== $now[1] && $then[1] === $now[1] ) );
	}

	/**
	 * Hash of an address: host without `www.` (core redirects between the two as one site), a port that is not the
	 * default, and path; never the scheme.
	 *
	 * @param mixed $url Address.
	 * @return string '' without a host.
	 */
	private static function address( mixed $url ): string {
		$parts = is_string( $url ) ? wp_parse_url( trim( $url ) ) : null;
		$host  = is_array( $parts ) ? strtolower( $parts['host'] ?? '' ) : '';

		if ( ! is_array( $parts ) || '' === $host ) {
			return '';
		}

		$port = $parts['port'] ?? 0;
		$port = in_array( $port, [ 0, 80, 443 ], true ) ? '' : ':' . $port;
		$host = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;

		return substr( \PerfLocale\Util\StateHash::plain( $host . $port . rtrim( $parts['path'] ?? '', '/' ) ), 0, 16 );
	}
}
