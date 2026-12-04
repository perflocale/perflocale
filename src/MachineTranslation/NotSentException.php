<?php
/**
 * Thrown when a machine translation send is refused before it goes out.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The monthly character limit refused the send, or could not be read or counted: nothing reached the provider.
 *
 * @since 1.0.8.1
 */
final class NotSentException extends \RuntimeException {
}
