<?php
/**
 * A second limit charged with the monthly one at the money point.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Charged by AbstractProvider::admit_in() with the same figure as the monthly limit, per attempt, inside
 * AbstractProvider::with_send_charge(). A Content ReSync run's approved total (Resync\RunBudget).
 *
 * @since 1.0.8.3
 */
interface SendCharge {

	/**
	 * Whether $chars still fit, without charging.
	 *
	 * @param int $chars Characters of the attempt.
	 * @return bool|null Null: the count could not be read.
	 */
	public function check( int $chars ): ?bool;

	/**
	 * Charge $chars.
	 *
	 * @param int $chars Characters of the attempt.
	 * @return bool|null True charged, false over the total (nothing charged), null unknown (nothing may be sent).
	 */
	public function take( int $chars ): ?bool;

	/**
	 * Characters still admitted (PHP_INT_MAX: no limit); null when the count could not be read.
	 *
	 * @return int|null
	 */
	public function remaining(): ?int;

	/**
	 * The approved total, for the refusal text.
	 *
	 * @return int
	 */
	public function approved(): int;

	/**
	 * The refusal text when the count could not be read or stored.
	 *
	 * @return string
	 */
	public static function unread_text(): string;
}
