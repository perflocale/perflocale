<?php
/**
 * GeoIP database file: the settings row, its save, and the Site Health test.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\SiteHealth;

use PerfLocale\Plugin;
use PerfLocale\Router\GeoDatabaseSource;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin side of the `local_mmdb` geo provider; loaded by the settings screen, its save and Site Health only.
 *
 * @since 1.0.8.1
 */
final class GeoDatabase {

	public const ID = 'perflocale_geo_database';

	/**
	 * Whether the last to_store() refused the posted path.
	 *
	 * @var bool
	 */
	public static bool $refused = false;

	/**
	 * The last to_store() refusal: [GeoFileCheck code, posted path], or ['', ''].
	 *
	 * @var array{0: string, 1: string}
	 */
	private static array $refusal = [ '', '' ];

	/**
	 * The last path to_store() passed: [stored value, posted path], or ['', ''].
	 *
	 * @var array{0: string, 1: string}
	 */
	private static array $passed = [ '', '' ];

	/**
	 * The geo_database_path value to save: the posted path (relative to wp-content when inside it), or null (the
	 * locked write keeps the stored one) when the path or an existing file fails GeoFileCheck, or the user may not set
	 * it (multisite: super admins only).
	 *
	 * @param string $typed The field as typed: unslashed, not sanitized.
	 * @return string|null
	 */
	public static function to_store( string $typed ): ?string {
		self::$refusal = [ '', '' ];
		self::$passed  = [ '', '' ];

		if ( ! self::may_set_path() ) {
			return null;
		}

		// Over 1,024 bytes as typed is refused (the import's rule): sanitizing and trim would get it under.
		if ( strlen( $typed ) > 1024 ) {
			self::$refused = true;
			self::$refusal = [ 'refused', trim( sanitize_text_field( $typed ) ) ];
			return null;
		}

		$posted = trim( sanitize_text_field( $typed ) );

		if ( '' === $posted ) {
			return '';
		}

		self::load();
		[ $code, $value ] = \PerfLocale\Router\Geo\GeoFileCheck::check( $posted, false );

		if ( '' !== $code ) {
			self::$refused = true;
			self::$refusal = [ $code, $posted ];
			return null;
		}

		self::$passed = [ $value, $posted ];

		return $value;
	}

	/**
	 * The last refused save, by to_store() or by the locked write after it: [code, posted path], or ['', ''].
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function refusal(): array {
		$late = '' === self::$passed[0] ? '' : \PerfLocale\Router\Geo\GeoFileCheck::refused( self::$passed[0] );

		return '' === $late ? self::$refusal : [ $late, self::$passed[1] ];
	}

	/**
	 * The settings screen's notice for a refused save: the file, the cause, the next step.
	 *
	 * @param string $code GeoFileCheck code.
	 * @param string $path Posted path, plain text.
	 * @return string
	 */
	public static function refusal_text( string $code, string $path ): string {
		switch ( $code ) {
			case 'missing':
				/* translators: %s: the path as typed */
				return sprintf( __( 'Database File not saved: no file was found at %s. Check the path or upload the file, then save. The stored path is kept.', 'perflocale' ), $path );
			case 'invalid':
				/* translators: %s: full path, e.g. "/var/www/example/GeoLite2-Country.mmdb" */
				return sprintf( __( 'Database File not saved: %s is not a valid .mmdb file. Download it again, then save. The stored path is kept.', 'perflocale' ), $path );
			case 'wrong_type':
				/* translators: %s: full path */
				return sprintf( __( 'Database File not saved: %s has no countries. Choose a Country or City database, or IPinfo Lite. The stored path is kept.', 'perflocale' ), $path );
			case 'changed':
				/* translators: %s: full path */
				return sprintf( __( 'Database File not saved: %s changed while it was being saved. Save again. The stored path is kept.', 'perflocale' ), $path );
			default:
				/* translators: %s: the path as typed */
				return sprintf( __( 'Database File not saved: %s is not a path to a .mmdb file on this server. Enter the full path to the file. The stored path is kept.', 'perflocale' ), $path );
		}
	}

	/**
	 * The "Database File" row of the GeoIP settings; shown while geo is on and this provider is selected.
	 *
	 * @param Settings $settings Plugin settings.
	 * @param bool     $visible  Whether the row starts visible.
	 * @return void
	 */
	public static function setting_row( Settings $settings, bool $visible ): void {
		self::load();
		$value    = $settings->get( 'geo_database_path', '' );
		$value    = is_string( $value ) ? $value : '';
		$editable = self::may_set_path();
		$status   = self::status( $settings );
		?>
		<tr class="perflocale-geo-field perflocale-geo-db-field"<?php echo $visible ? '' : ' hidden'; ?>>
			<th scope="row">
				<label for="perflocale-geo-database-path"><?php echo esc_html__( 'Database File', 'perflocale' ); ?></label>
			</th>
			<td>
				<input type="text" id="perflocale-geo-database-path" name="geo_database_path" value="<?php echo $editable ? esc_attr( GeoDatabaseSource::full( $value ) ) : ''; ?>" class="regular-text code"<?php echo $editable ? '' : ' disabled'; ?>>
				<p class="description"><?php echo esc_html__( 'Download GeoLite2-Country.mmdb from MaxMind and enter the full path to the file.', 'perflocale' ); ?></p>
				<p class="description">
					<?php echo esc_html__( 'The provider\'s license terms apply to the site that uses the file.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/geo-redirect/#database-file" target="_blank" rel="noopener"><?php echo esc_html__( 'Where to get the file', 'perflocale' ); ?></a>
				</p>
				<?php if ( ! $editable ) : ?>
					<p class="description"><?php echo esc_html__( 'Only a network administrator can change this path.', 'perflocale' ); ?></p>
				<?php endif; ?>
				<p class="description">
					<?php
					/* translators: %s: the database file's state, such as "Found - GeoLite2-Country, built 2026-11-07 (7 days ago)." */
					echo esc_html( sprintf( __( 'Status: %s', 'perflocale' ), self::status_text( $status, $editable ) ) );
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Site Health test, registered only while geo is on with this provider.
	 *
	 * @return array<string, mixed>
	 */
	public static function test(): array {
		$plugin   = Plugin::get_instance();
		$settings = $plugin->has( 'settings' ) ? $plugin->get( 'settings' ) : null;

		if ( ! $settings instanceof Settings ) {
			return self::result( 'recommended', __( 'The GeoIP database file was not found', 'perflocale' ), '' );
		}

		self::load();
		$status = self::status( $settings );
		$labels = [
			'empty'      => __( 'No GeoIP database file is set', 'perflocale' ),
			'refused'    => __( 'The GeoIP database path is not allowed', 'perflocale' ),
			'missing'    => __( 'The GeoIP database file was not found', 'perflocale' ),
			'unreadable' => __( 'The GeoIP database file cannot be read', 'perflocale' ),
			'invalid'    => __( 'The GeoIP database file is not a valid .mmdb file', 'perflocale' ),
			'wrong_type' => __( 'The GeoIP database file has no countries', 'perflocale' ),
			'old'        => __( 'The GeoIP database file is more than a month old', 'perflocale' ),
		];
		$desc   = '<p>' . esc_html( self::status_text( $status, self::may_set_path() ) ) . '</p>';

		if ( isset( $labels[ $status['code'] ] ) ) {
			// An old file still answers; the others stop every lookup.
			if ( 'old' !== $status['code'] ) {
				$desc .= '<p>' . esc_html__( 'Nobody is redirected by country until this is fixed.', 'perflocale' ) . '</p>';
			}

			return self::result( 'recommended', $labels[ $status['code'] ], $desc );
		}

		$router = $plugin->has( 'router' ) ? $plugin->get( 'router' ) : null;

		$geo  = $router instanceof \PerfLocale\Router\LanguageRouter ? new \PerfLocale\Router\GeoRedirect( $settings, $router ) : null;
		$peer = $_SERVER['REMOTE_ADDR'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- server-set; only inet_pton() reads it.

		// Behind Cloudflare without trusted proxy headers the file would locate Cloudflare's edge.
		if ( null !== $geo && is_string( $peer ) && $geo->is_cloudflare_ip( $peer ) && $geo->get_visitor_ip() === $peer ) {
			return self::result(
				'recommended',
				__( 'The GeoIP database file finds Cloudflare, not your visitors', 'perflocale' ),
				$desc . '<p>' . esc_html__( 'Requests reach WordPress from Cloudflare addresses, so the file looks up Cloudflare\'s location instead of the visitor\'s. Choose the Cloudflare source (CF-IPCountry header) as GeoIP Provider instead.', 'perflocale' ) . '</p>'
			);
		}

		if ( 4 === $status['ip_version'] ) {
			$desc .= '<p>' . esc_html__( 'This file has IPv4 addresses only: visitors with an IPv6 address are not redirected by country.', 'perflocale' ) . '</p>';
		}

		if ( $status['public'] ) {
			return self::result( 'recommended', __( 'The GeoIP database file can be downloaded by visitors', 'perflocale' ), $desc );
		}

		return self::result( 'good', __( 'The GeoIP database file can be read', 'perflocale' ), $desc );
	}

	/**
	 * The lookup's file state (GeoDatabaseSource::status()), with 'filter': whether the database_path filter, not the
	 * saved path, gave the path. A filter that returns the saved path, in any spelling locate() gives it, is no source.
	 *
	 * @param Settings $settings Plugin settings.
	 * @return array{code: string, path: string, type: string, epoch: int, ip_version: int, public: bool, filter: bool}
	 */
	private static function status( Settings $settings ): array {
		$status = GeoDatabaseSource::status( $settings );
		$saved  = GeoDatabaseSource::saved( $settings->get( 'geo_database_path', '' ) );

		// locate() makes the saved path absolute only when its syntax passes: both forms are the setting's.
		$status['filter'] = false !== has_filter( 'perflocale/geo/database_path' )
			&& ! in_array( $status['path'], [ GeoDatabaseSource::full( $saved ), GeoDatabaseSource::shown( $saved ) ], true );

		return $status;
	}

	/**
	 * One line for a status from status(); the server path only for those who may set it.
	 *
	 * @param array{code: string, path: string, type: string, epoch: int, ip_version: int, public?: bool, filter?: bool} $status    Status.
	 * @param bool                                                                                                       $with_path Whether to name the path.
	 * @return string
	 */
	public static function status_text( array $status, bool $with_path = true ): string {
		$with_path = $with_path && '' !== $status['path'];
		$public    = ! empty( $status['public'] ) ? ' ' . __( 'This file can be downloaded by visitors. Store it outside the public web folder.', 'perflocale' ) : '';

		if ( ! empty( $status['filter'] ) ) {
			return self::filter_text( $status, $with_path ) . $public;
		}

		$date = $status['epoch'] > 0 ? wp_date( 'Y-m-d', $status['epoch'] ) : '';
		$days = (int) floor( max( 0, time() - $status['epoch'] ) / DAY_IN_SECONDS );

		switch ( $status['code'] ) {
			case 'ok':
				/* translators: 1: database type, such as GeoLite2-Country, 2: build date, 3: number of days */
				$line = sprintf( _n( 'Found - %1$s, built %2$s (%3$d day ago).', 'Found - %1$s, built %2$s (%3$d days ago).', $days, 'perflocale' ), $status['type'], (string) $date, $days );
				break;
			case 'old':
				/* translators: %s: build date */
				$line = sprintf( __( 'Found, but built %s, more than a month ago. Download a new copy.', 'perflocale' ), (string) $date );
				break;
			case 'empty':
				$line = __( 'No file set. Enter the full path to the file.', 'perflocale' );
				break;
			case 'missing':
				$line = $with_path
					/* translators: %s: full path, e.g. "/var/www/example/GeoLite2-Country.mmdb" */
					? sprintf( __( 'File not found: %s. Enter the full path to the file.', 'perflocale' ), $status['path'] )
					: __( 'File not found. Enter the full path to the file.', 'perflocale' );
				break;
			case 'unreadable':
				$line = $with_path
					/* translators: %s: full path, e.g. "/var/www/example/GeoLite2-Country.mmdb" */
					? sprintf( __( 'Cannot be read: give the web server read access to %s.', 'perflocale' ), $status['path'] )
					: __( 'Cannot be read: give the web server read access to the file.', 'perflocale' );
				break;
			case 'invalid':
				$line = __( 'Not a valid .mmdb file. Download it again: a partly uploaded file looks like this.', 'perflocale' );
				break;
			case 'wrong_type':
				/* translators: %s: database type, such as GeoLite2-ASN */
				$line = sprintf( __( 'This is a %s database, which has no countries. Choose a Country or City database, or IPinfo Lite.', 'perflocale' ), '' === $status['type'] ? '?' : $status['type'] );
				break;
			default:
				$line = __( 'Not allowed: the path must lead to a .mmdb file.', 'perflocale' );
		}

		return $line . $public;
	}

	/**
	 * The status_text() line for a path the database_path filter gave: no advice to edit the field. A refused value is
	 * not shown: it may be any string.
	 *
	 * @param array{code: string, path: string, type: string, epoch: int, ip_version: int, public?: bool, filter?: bool} $status    Status.
	 * @param bool                                                                                                       $with_path Whether to name the path.
	 * @return string
	 */
	private static function filter_text( array $status, bool $with_path ): string {
		switch ( $status['code'] ) {
			case 'empty':
				return __( 'No file: the perflocale/geo/database_path filter in the site\'s code returns no path.', 'perflocale' );
			case 'refused':
				return __( 'Not allowed: the perflocale/geo/database_path filter in the site\'s code returns a path that does not lead to a .mmdb file.', 'perflocale' );
			case 'missing':
				$line = __( 'File not found.', 'perflocale' );
				break;
			default:
				$line = self::status_text(
					[
						'filter' => false,
						'public' => false,
					] + $status,
					false
				);
		}

		$source = $with_path
			/* translators: %s: full path, e.g. "/var/www/example/GeoLite2-Country.mmdb" */
			? sprintf( __( 'Path set by the perflocale/geo/database_path filter in the site\'s code: %s.', 'perflocale' ), $status['path'] )
			: __( 'Path set by the perflocale/geo/database_path filter in the site\'s code.', 'perflocale' );

		return $line . ' ' . $source;
	}

	/**
	 * Whether this user may set the path and see it (multisite: super admins only); also gates export and import.
	 *
	 * @return bool
	 */
	public static function may_set_path(): bool {
		return ! is_multisite() || true === self::super_admin_read();
	}

	/**
	 * Whether the current user is in the network's super admin list; null when the list cannot be read.
	 *
	 * @internal For may_set_path() and JobAccess::may_download().
	 *
	 * @return bool|null
	 */
	public static function super_admin_read(): ?bool {
		// Not is_super_admin(): a failed read there gives core's ['admin'] (capabilities.php:1166); here it is unknown.
		$admins = isset( $GLOBALS['super_admins'] ) ? $GLOBALS['super_admins'] : get_site_option( 'site_admins', null );

		if ( ! is_array( $admins ) ) {
			return null;
		}

		$user = wp_get_current_user();

		return $user->exists() && in_array( $user->user_login, $admins, true );
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $status good or recommended.
	 * @param string $label  Title.
	 * @param string $desc   Escaped HTML.
	 * @return array<string, mixed>
	 */
	private static function result( string $status, string $label, string $desc ): array {
		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [
				'label' => __( 'Translation', 'perflocale' ),
				'color' => 'blue',
			],
			'description' => $desc,
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=url-routing&subtab=redirects' ) ) . '">' . esc_html__( 'GeoIP settings', 'perflocale' ) . '</a></p>',
			'test'        => self::ID,
		];
	}

	/**
	 * Load the provider class and the file check.
	 *
	 * @return void
	 */
	private static function load(): void {
		require_once __DIR__ . '/../../Router/GeoDatabaseSource.php';
		require_once __DIR__ . '/../../Router/Geo/GeoFileCheck.php';
	}
}
