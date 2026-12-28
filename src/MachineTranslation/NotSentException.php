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
 * The monthly character limit or a ReSync run's approved total refused the send, or could not be read or counted:
 * nothing reached the provider.
 *
 * @since 1.0.8.1
 */
final class NotSentException extends \RuntimeException {

	/** Code of a refusal because a size, the month usage or the translation could not be read or counted: busy, REST 503. */
	public const UNREAD = 503;

	/**
	 * A Content ReSync run's approved total refused the send ({@see SendCharge}).
	 *
	 * @since 1.0.8.3
	 */
	public const RUN_OVER = 2;

	/**
	 * A Content ReSync run's own count could not be read or stored.
	 *
	 * @since 1.0.8.3
	 */
	public const RUN_UNREAD = 3;

	/**
	 * The run's approved total, for a RUN_OVER refusal's texts.
	 *
	 * @var int
	 */
	public int $approved = 0;

	/**
	 * Only this pair waits, for a ReSync fill or its kept answers: a run goes on with the others.
	 *
	 * @since 1.0.8.3
	 * @var bool
	 */
	public bool $pair_waits = false;

	/**
	 * Refuse a pair whose ReSync fill runs now, or left answers that cannot be decoded.
	 *
	 * @since 1.0.8.3
	 * @param bool $runs A ReSync slice runs now.
	 * @throws NotSentException Always.
	 */
	public static function refuse_kept( bool $runs ): never {
		$e = new NotSentException( esc_html( $runs ? __( 'This translation is being changed right now. Try again in a few minutes.', 'perflocale' ) : \PerfLocale\Resync\UnitTranslator::kept_unread_text() ), self::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here; the code is an integer.

		$e->pair_waits = true;

		throw $e;
	}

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
