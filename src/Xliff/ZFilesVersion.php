<?php
/**
 * The version the files in src/ are from.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Xliff;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Must stay the last file of src/ by name: rsync and FTP copy in that order, so once it is new, the others are too.
 *
 * The release sets VERSION with PERFLOCALE_VERSION (checked by check-release-zip.php). Read by UpgradeRunner::files_complete().
 *
 * @since 1.0.8.3
 * @internal
 */
final class ZFilesVersion {

	public const VERSION = '1.0.8.3';
}
