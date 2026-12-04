<?php
/**
 * Exception that stops a running worker whose job or type lease was lost.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown by the worker's progress callback when a lease renewal fails: another worker may own the job now, so
 * WorkerRunner writes nothing more to the job row and releases nothing (cold: loaded only when thrown). A cancel
 * subclass, so every job passes it through where it passes a cancel; job handlers that write rethrow it first.
 */
final class JobLeaseLostException extends JobCanceledException {
}
