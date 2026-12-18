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

	/** Code of a refusal because a size or the month usage could not be read: busy, REST answers 503. */
	public const UNREAD = 503;

	/**
	 * A failed limit or size read is a temporary refusal at every admission point.
	 *
	 * @param MtBudget|null $budget Budget whose limit failed, null for a size or usage failure.
	 * @throws NotSentException Always.
	 */
	public static function refuse_unread( ?MtBudget $budget = null ): never {
		$message = match ( $budget?->network ) {
			true    => __( 'The network limit could not be read; nothing was sent. Try again.', 'perflocale' ),
			false   => __( 'The monthly character limit could not be read; nothing was sent. Try again.', 'perflocale' ),
			null    => __( 'The size of this translation could not be read, so it was not started. Try again.', 'perflocale' ),
		};

		throw new NotSentException( esc_html( $message ), self::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped and the code is an integer.
	}
}
