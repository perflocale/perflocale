<?php
/**
 * What a ReSync run may still send to machine translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Database\OpCounter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Cold: off the classmap, loaded with the run budget only.
require_once __DIR__ . '/../MachineTranslation/SendCharge.php';

/**
 * The approved ceiling (job args `mt_budget`, fixed) minus what the run charged. Charged by AbstractProvider::admit_in()
 * per attempt, with the monthly limit's figure, inside the pair's with_send_charge(). A background run with a ceiling
 * keeps its charge in the counter row `<run option>.mt` (OpCounter: the monthly counter's grant rule); an inline run and
 * a run with no ceiling count in memory. Nothing is given back. Cold: jobs, admin-post and WP-CLI only.
 */
final class RunBudget implements \PerfLocale\MachineTranslation\SendCharge {

	/** The charge row's suffix after the run option's name. */
	public const SUFFIX = '.mt';

	/** The reason of a pair the ceiling left out, and of a stop on an unread charge row. */
	public const REASON = 'run_budget';

	/** Log line for a charge row that is no count: deleting it would hand a retried run its spent total back. */
	private const INVALID = '[PerfLocale] the option %s holds no valid count of a Content ReSync run\'s characters, so the run sends nothing more under its approved total. Run the estimate again and start a new run.';

	/**
	 * Characters charged in memory (the whole charge of an in-memory budget).
	 *
	 * @var int
	 */
	private int $local = 0;

	/**
	 * Characters and requests this process charged.
	 *
	 * @var array{0: int, 1: int}
	 */
	private array $charged = [ 0, 0 ];

	/**
	 * Constructor.
	 *
	 * @param int|null $ceiling Characters the run may charge; null: no ceiling (counted only).
	 * @param string   $row     The charge row; '' counts in memory.
	 * @param string   $table   Options table, bound here: a send under switch_to_blog() still charges this blog's row.
	 * @param bool     $handed  A job an inline run handed on: its ceiling is what that run left, so 0 means "spent".
	 */
	private function __construct( public readonly ?int $ceiling, private readonly string $row = '', private readonly string $table = '', public readonly bool $handed = false ) {}

	/**
	 * A budget counted in this process only (inline runs, runs with no ceiling).
	 *
	 * @param int|null $ceiling Characters the run may charge; null: no ceiling.
	 * @return self
	 */
	public static function in_memory( ?int $ceiling ): self {
		return new self( null === $ceiling ? null : max( 0, $ceiling ) );
	}

	/**
	 * A background run's budget on its charge row ({@see open()} made it at the enqueue).
	 *
	 * @param int    $ceiling Characters the run may charge.
	 * @param string $job_id  Job id.
	 * @param bool   $handed  The job continues an inline run (args `run_id`).
	 * @return self
	 */
	public static function stored( int $ceiling, string $job_id, bool $handed = false ): self {
		return new self( max( 0, $ceiling ), self::row( $job_id ), self::db()->options ?? '', $handed );
	}

	/**
	 * Open an approved run's charge row at 0 when its job row is created: the only place allowance is made.
	 *
	 * @param string $job_id Job id.
	 * @return bool False when the row could not be made or read back.
	 */
	public static function open( string $job_id ): bool {
		return self::seed( $job_id, 0 );
	}

	/**
	 * A worker's budget: on the charge row its enqueue opened. A row proven absent (a job enqueued before 1.0.8.3, or a
	 * lost row) is made at the ceiling: the run sends nothing more.
	 *
	 * @param int    $ceiling Characters the run may charge.
	 * @param string $job_id  Job id.
	 * @param bool   $handed  The job continues an inline run (args `run_id`).
	 * @return self
	 * @throws \RuntimeException When the row could not be read or made (the slice stops and is retried).
	 */
	public static function for_worker( int $ceiling, string $job_id, bool $handed ): self {
		$wpdb = self::db();
		$name = self::row( $job_id );
		$row  = null === $wpdb ? null : OpCounter::read( $wpdb, $wpdb->options, $name, self::INVALID );
		self::uncache( $name );

		if ( false === $row ) {
			error_log( sprintf( '[PerfLocale] the Content ReSync job %s has no record of the characters it sent, so it sends nothing more. Run the estimate again and start a new run.', $job_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Why a run stopped.
			$row = self::seed( $job_id, $ceiling ) ? [] : null;
		}

		if ( ! is_array( $row ) ) {
			throw new \RuntimeException( esc_html( self::unread_text() ) );
		}

		return self::stored( $ceiling, $job_id, $handed );
	}

	/**
	 * The charge row of a job.
	 *
	 * @param string $job_id Job id.
	 * @return string
	 */
	public static function row( string $job_id ): string {
		return \PerfLocale\Background\Jobs\ContentResyncJob::run_option( $job_id ) . self::SUFFIX;
	}

	/**
	 * Make a job's charge row hold at least $at_least: created there when missing, raised when lower, kept when higher.
	 *
	 * @param string $job_id   Job id.
	 * @param int    $at_least The charge it must hold.
	 * @return bool False when the row could not be made or read.
	 */
	public static function seed( string $job_id, int $at_least ): bool {
		$wpdb = self::db();

		if ( null === $wpdb ) {
			return false;
		}

		$name     = self::row( $job_id );
		$at_least = max( 0, $at_least );

		try {
			OpCounter::seed( $wpdb, $wpdb->options, $name, $at_least );
			$row = OpCounter::read( $wpdb, $wpdb->options, $name, self::INVALID );

			if ( ! is_array( $row ) ) {
				return false;
			}

			return $row['spent'] >= $at_least || true === OpCounter::raise( $wpdb, $wpdb->options, $name, $at_least );
		} finally {
			self::uncache( $name );
		}
	}

	/**
	 * A job row's status and last change as housekeeping may act on them: status '' when the row is proven gone; null
	 * when the read failed or did not run as sent (keep everything).
	 *
	 * @param string $job_id Job id.
	 * @return array{status: string, updated: int}|null
	 */
	public static function sweepable( string $job_id ): ?array {
		$wpdb = self::db();

		if ( null === $wpdb ) {
			return null;
		}

		$sql  = $wpdb->prepare( 'SELECT status, updated_at FROM %i WHERE uuid = %s', \PerfLocale\Database\Schema::table( 'jobs' ), $job_id );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows || count( $rows ) > 1 ) {
			return null;
		}

		if ( [] === $rows ) {
			return [
				'status'  => '',
				'updated' => 0,
			];
		}

		$status  = $rows[0]['status'] ?? null;
		$updated = $rows[0]['updated_at'] ?? null;
		$updated = is_numeric( $updated ) ? (int) $updated : ( is_string( $updated ) ? strtotime( $updated . ' UTC' ) : false );

		return is_string( $status ) && '' !== $status && is_int( $updated ) ? [
			'status'  => $status,
			'updated' => $updated,
		] : null;
	}

	/**
	 * What the run may still charge; PHP_INT_MAX with no ceiling, null when the charge row could not be read or is gone.
	 *
	 * @return int|null
	 */
	public function remaining(): ?int {
		if ( null === $this->ceiling ) {
			return PHP_INT_MAX;
		}

		if ( '' === $this->row ) {
			return $this->ceiling - $this->local;
		}

		$row = $this->read();

		return null === $row ? null : $this->ceiling - $row['spent'];
	}

	/**
	 * Whether $chars still fit, without charging.
	 *
	 * @param int $chars Characters.
	 * @return bool|null Null: the charge row could not be read.
	 */
	public function check( int $chars ): ?bool {
		$left = $chars <= 0 ? PHP_INT_MAX : $this->remaining();

		return null === $left ? null : $chars <= $left;
	}

	/**
	 * The approved total (0 with no ceiling, which never refuses).
	 *
	 * @return int
	 */
	public function approved(): int {
		return (int) $this->ceiling;
	}

	/**
	 * Charge $chars before a send.
	 *
	 * @param int $chars    Characters the send carries.
	 * @param int $requests Requests it counts as.
	 * @return bool|null True: send. False: over the ceiling, nothing charged. Null: unknown, nothing may be sent.
	 */
	public function take( int $chars, int $requests = 1 ): ?bool {
		$chars = max( 0, $chars );
		$took  = '' === $this->row ? $this->take_local( $chars ) : $this->take_row( $chars );

		if ( true === $took ) {
			$this->charged = [ $this->charged[0] + $chars, $this->charged[1] + $requests ];
		}

		return $took;
	}

	/**
	 * Characters and requests this process charged.
	 *
	 * @return array{0: int, 1: int}
	 */
	public function charged(): array {
		return $this->charged;
	}

	/**
	 * Whether $e is a refusal of a run's total (RUN_OVER or RUN_UNREAD), not of the monthly limit or the provider.
	 *
	 * @param \Throwable $e The exception.
	 * @return bool
	 * @phpstan-assert-if-true =\PerfLocale\MachineTranslation\NotSentException $e
	 */
	public static function refused( \Throwable $e ): bool {
		return $e instanceof \PerfLocale\MachineTranslation\NotSentException && in_array( $e->getCode(), [ \PerfLocale\MachineTranslation\NotSentException::RUN_OVER, \PerfLocale\MachineTranslation\NotSentException::RUN_UNREAD ], true );
	}

	/**
	 * The stop text when the run's charge could not be read or stored.
	 *
	 * @return string
	 */
	public static function unread_text(): string {
		return __( 'The characters counted for this run could not be read, so nothing more was sent. Run it again to continue.', 'perflocale' );
	}

	/**
	 * Charge in memory.
	 *
	 * @param int $chars Characters.
	 * @return bool
	 */
	private function take_local( int $chars ): bool {
		if ( null !== $this->ceiling && $this->local + $chars > $this->ceiling ) {
			return false;
		}

		$this->local += $chars;

		return true;
	}

	/**
	 * Charge on the row by OpCounter's compare-and-set under the ceiling; a missing row is unknown, never created here.
	 *
	 * @param int $chars Characters.
	 * @return bool|null
	 */
	private function take_row( int $chars ): ?bool {
		$wpdb = self::db();

		// 0 characters write nothing, and a ceiling of 0 is OpCounter's "no cap": both need a readable row only.
		if ( null === $wpdb || 0 === $chars || 0 === $this->ceiling ) {
			$row = null === $wpdb ? null : $this->read();

			return null === $row ? null : 0 === $chars;
		}

		try {
			return OpCounter::add( $wpdb, $this->table, $this->row, $chars, (int) $this->ceiling, false );
		} finally {
			self::uncache( $this->row );
		}
	}

	/**
	 * The charge row past every cache; null when unread, gone or no counter value.
	 *
	 * @return array{spent: int, raw: string}|null
	 */
	private function read(): ?array {
		$wpdb = self::db();
		$row  = null === $wpdb ? null : OpCounter::read( $wpdb, $this->table, $this->row, self::INVALID );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Drop the row from core's options caches, as add_option() does.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function uncache( string $name ): void {
		\PerfLocale\Database\NotOptions::unlist( [ $name ] );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * The database, null when there is none.
	 *
	 * @return \wpdb|null
	 */
	private static function db(): ?\wpdb {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		return $wpdb instanceof \wpdb ? $wpdb : null;
	}
}
