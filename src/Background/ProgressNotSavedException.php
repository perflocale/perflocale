<?php
/**
 * Exception that stops a worker whose progress could not be stored.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown by the worker's progress callback (WorkerRunner::run()) when the jobs table refused a checkpoint twice: a job
 * that wraps another must let it through, so the run fails and is retried instead of ending as done.
 */
final class ProgressNotSavedException extends \RuntimeException {}
