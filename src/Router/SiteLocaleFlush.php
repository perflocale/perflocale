<?php
/**
 * PerfLocale's own rewrite flushes (the flag on init, the rules-missing self-heal).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router;

use PerfLocale\Database\OptionWriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Claims the flush flag, flushes, clears the claim only after the flush. The rules are built without the visitor's
 * language by RuleGeneration; the request locale is never switched.
 */
final class SiteLocaleFlush {

	/**
	 * The flush flag LanguageRouter reads on init.
	 */
	private const FLAG = 'perflocale_flush_rules';

	/**
	 * Seconds a flag claim ("c<time>") holds off other requests; a request that dies leaves it to expire.
	 */
	private const CLAIM_TTL = 120;

	/**
	 * The flag is due ($due = its stored value): claim it, flush, clear it only after the flush.
	 *
	 * @param string $due Stored flag value.
	 * @return void
	 */
	public static function flagged( string $due ): void {
		// A command that skips themes or plugins would store rules without theirs: the flag stays due.
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI', false ) && ( \WP_CLI::get_config( 'skip-themes' ) || \WP_CLI::get_config( 'skip-plugins' ) ) ) {
			return;
		}

		// Before wp_loaded core only queues a flush for wp_loaded, outside this class: run there instead.
		if ( ! did_action( 'wp_loaded' ) ) {
			add_action(
				'wp_loaded',
				static function () use ( $due ): void {
					self::flagged( $due );
				}
			);
			return;
		}

		if ( str_starts_with( $due, 'c' ) && time() - (int) substr( $due, 1 ) < self::CLAIM_TTL ) {
			return;
		}

		// The claim keeps a herd from flushing. A writer's 1 during the flush replaces it, the clear fails, the flag stays due.
		$claim = 'c' . time();

		if ( true === OptionWriter::compare_and_set( self::FLAG, $claim, $due, $due, true ) && self::run( true ) ) {
			OptionWriter::compare_and_set( self::FLAG, 0, $claim, $claim, true );
		}
	}

	/**
	 * RewriteManager's self-heal (language rules missing): the flag, then the one flush path behind its claim.
	 *
	 * @return void
	 */
	public static function heal(): void {
		OptionWriter::compare_and_set( self::FLAG, 1, '0', '0', true );
		self::flagged( '1' );
	}

	/**
	 * Flush; the generation reads the unprefixed home URL from its first home_url() call on (the latch).
	 *
	 * @param bool $hard Passed to flush_rewrite_rules().
	 * @return bool True only when the flush settled (RuleProof::settled()); false keeps the claim to expire.
	 */
	private static function run( bool $hard ): bool {
		$base = SiteBase::resolve();

		// Unresolved: the flag stays due and the claim expires meanwhile (no front-end generation).
		if ( 'failed' === $base['kind'] ) {
			return false;
		}

		$blog                          = get_current_blog_id();
		UrlConverter::$generation_seen = true;
		RuleProof::forget( $blog );
		flush_rewrite_rules( $hard );

		// Core's flush reports nothing: a refused, vetoed or lost store must not clear the claim unless verify owns it.
		return RuleProof::settled( $blog );
	}
}
