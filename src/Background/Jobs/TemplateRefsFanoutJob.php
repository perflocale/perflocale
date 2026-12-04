<?php
/**
 * The containers a menu or pattern event reaches beyond those its own request rewrote.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Background\Jobs;

use PerfLocale\Background\AbstractJob;
use PerfLocale\Translation\TemplateBlockRefs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies a menu or pattern event (translation created, linked, trashed, deleted, restored or moved) to the translated
 * templates and parts its request did not reach. Args: `task` (the event), `after` (the resume point) and `held` /
 * `held_id` (a container the request's page held: the task stays in the outbox). Each page
 * first checks the event still stands; a read or write failure fails the job for a retry from the last container.
 */
final class TemplateRefsFanoutJob extends AbstractJob {

	/**
	 * Containers read per page.
	 */
	private const PAGE = 50;

	/**
	 * Seconds of work per slice.
	 */
	private const SLICE_SECONDS = 10;

	/** {@inheritDoc} */
	public function get_type(): string {
		return 'template_refs_fanout';
	}

	/**
	 * {@inheritDoc}
	 *
	 * `edit_theme_options`: who edits templates and template parts.
	 */
	public function get_required_capability(): string {
		return 'edit_theme_options';
	}

	/** {@inheritDoc} */
	public function get_default_threshold(): int {
		return 0;
	}

	/** {@inheritDoc} */
	public function supports_continuation(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Result: `read`, `updated` and `references` counts, `after` (the last container done, the resume point), and `held`
	 * / `held_id` (the first container waiting in the outbox).
	 *
	 * @param array<string, mixed> $args     Worker args (`__perflocale_slice` from the worker).
	 * @param callable             $progress Progress reporter.
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException When the containers could not be read or a container could not be written.
	 */
	public function execute( array $args, callable $progress ): array {
		$slice  = is_array( $args['__perflocale_slice'] ?? null ) ? $args['__perflocale_slice'] : [];
		$resume = is_array( $slice['resume'] ?? null ) ? $slice['resume'] : [];
		$count  = static fn( $value ): int => is_numeric( $value ) ? max( 0, (int) $value ) : 0;
		$held   = $resume['held'] ?? ( $args['held'] ?? '' );
		$result = [
			'read'       => $count( $resume['read'] ?? 0 ),
			'updated'    => $count( $resume['updated'] ?? 0 ),
			'references' => $count( $resume['references'] ?? 0 ),
			'after'      => $count( $resume['after'] ?? ( $args['after'] ?? 0 ) ),
			'held'       => is_string( $held ) ? $held : '',
			'held_id'    => $count( $resume['held_id'] ?? ( $args['held_id'] ?? 0 ) ),
		];
		$task   = TemplateBlockRefs::fan_out_task( $args['task'] ?? null );
		$sliced = [] !== $slice;
		$until  = microtime( true ) + self::SLICE_SECONDS;

		if ( null === $task ) {
			return $result;
		}

		// A queued restore is retired, never run: its box stays; a failed retire fails the run for a retry.
		if ( 'restore' === $task['kind'] ) {
			if ( null === \PerfLocale\Translation\TemplateRefs\RefOutbox::done( $task ) ) {
				throw new \RuntimeException( esc_html( self::failure_message( false, 'retire' ) ) );
			}

			return $result;
		}

		do {
			// A sliced run checks its time budget after each container.
			$page = TemplateBlockRefs::fan_out_job_page( $task, $result['after'], self::PAGE, $sliced ? $until : null, '' !== $result['held'] );

			if ( $page['error'] ) {
				throw new \RuntimeException( esc_html( self::failure_message( $page['failed'] > 0, $page['cause'], $page['failed'] ) ) );
			}

			if ( '' === $result['held'] && '' !== $page['held'] ) {
				$result['held']    = $page['held'];
				$result['held_id'] = $page['held_id'];
			}

			$result['read']       += $page['read'];
			$result['updated']    += $page['updated'];
			$result['references'] += $page['references'];
			$result['after']       = $page['next'];

			$progress( $result['read'], 0 === $page['next'] ? max( 1, $result['read'] ) : $result['read'] + self::PAGE );

			// A container held in the outbox fails the row once the rest is done; the outbox retries it.
			if ( 0 === $page['next'] && '' !== $result['held'] ) {
				throw new \RuntimeException( esc_html( self::failure_message( true, $result['held'], $result['held_id'] ) ) );
			}

			if ( 0 === $page['next'] ) {
				return $result;
			}
		} while ( ! $sliced || microtime( true ) < $until );

		$result['__perflocale_continue'] = true;

		return $result;
	}

	/**
	 * The Jobs-row message of a failed page, one per cause. The runner retries every cause (a missing default language
	 * too: the job goes on once one is set); a held container also waits in the outbox.
	 *
	 * @param bool   $write     Whether a container's write failed or was held (otherwise the page could not be read).
	 * @param string $cause     A write: 'conflict', 'grammar', 'parser', 'record', 'denied' or a database cause. A read:
	 *                          'language' (no default language), 'database' or 'retire' (a queued restore not closed: its read or its write failed).
	 * @param int    $container The template id (0: none).
	 * @return string
	 */
	public static function failure_message( bool $write, string $cause, int $container = 0 ): string {
		if ( $write && 'record' === $cause && $container <= 0 ) {
			return __( 'A menu or pattern restore record was saved by another PerfLocale version, so it was left as it is. It is tried again after the next WordPress or PerfLocale update.', 'perflocale' );
		}

		if ( $write && in_array( $cause, [ 'parser', 'record', 'denied' ], true ) ) {
			switch ( $cause ) {
				case 'parser':
					/* translators: %d: template or template part ID. */
					return sprintf( __( 'Template %d was left as it is: the block parser another plugin sets on this site reads its blocks differently from WordPress. It is tried again later; if it keeps failing, check that plugin.', 'perflocale' ), $container );
				case 'record':
					/* translators: %d: template or template part ID. */
					return sprintf( __( 'Template %d was left as it is: its menu or pattern record was saved by another PerfLocale version. It is tried again after the next WordPress or PerfLocale update.', 'perflocale' ), $container );
				default:
					/* translators: %d: template or template part ID. */
					return sprintf( __( 'Template %d was not updated: the user who made the change may not edit it. It is tried again in the background.', 'perflocale' ), $container );
			}
		}

		if ( $write && 'grammar' === $cause ) {
			return __( 'A template or template part could not be read as blocks right now, so its menu or pattern reference was not updated yet. It is tried again later.', 'perflocale' );
		}

		if ( $write ) {
			return 'conflict' === $cause
				? __( 'A template or template part was being edited at the same time, so its menu or pattern reference was not updated yet. It is tried again later.', 'perflocale' )
				: __( 'A template or template part could not be saved because the database did not accept the change. It is tried again later.', 'perflocale' );
		}

		if ( 'retire' === $cause ) {
			return __( 'The queued menu or pattern restore could not be closed. PerfLocale tries again later.', 'perflocale' );
		}

		return 'language' === $cause
			? __( 'The templates and template parts could not be updated because the site has no default language. Set one under PerfLocale → Languages. It is tried again later.', 'perflocale' )
			: __( 'The templates and template parts to update could not be read because the database returned an error. It is tried again later.', 'perflocale' );
	}
}
