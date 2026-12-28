<?php
/**
 * WP-CLI `wp perflocale terms`.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Plugin;
use PerfLocale\Settings;
use PerfLocale\Translation\TermReconcile;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Body of `wp perflocale terms reconcile` (PerfLocaleCommand::terms() forwards here).
 *
 * @internal
 */
final class TermsCommand {

	/**
	 * Cache manager.
	 *
	 * @var CacheManager
	 */
	private CacheManager $cache;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Run a subcommand.
	 *
	 * @param Plugin                $plugin     Plugin container.
	 * @param array<int, string>    $args       Positional args (subcommand first).
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function run( Plugin $plugin, array $args, array $assoc_args ): void {
		$cache    = $plugin->get( 'cache' );
		$settings = $plugin->get( 'settings' );

		if ( ! $cache instanceof CacheManager || ! $settings instanceof Settings ) {
			self::fail( 'PerfLocale is not fully loaded.' );
		}

		$this->cache    = $cache;
		$this->settings = $settings;

		if ( 'reconcile' !== ( $args[0] ?? '' ) ) {
			self::fail( 'Usage: wp perflocale terms reconcile [--dry-run] [--taxonomy=<taxonomy>] [--lang=<slug>]' );
		}

		$this->reconcile( $assoc_args );
	}

	/**
	 * Plan every taxonomy first, then create (or only list with --dry-run).
	 *
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	private function reconcile( array $assoc_args ): void {
		$dry_run   = ! empty( $assoc_args['dry-run'] );
		$lang_repo = new LanguageRepository( $this->cache );
		$default   = $lang_repo->get_default();
		$locales   = [];

		foreach ( $lang_repo->get_active() as $lang ) {
			$locales[ Scalar::str( Scalar::prop( $lang, 'slug' ) ) ] = Scalar::str( Scalar::prop( $lang, 'locale' ) );
		}

		if ( null === $default || count( $locales ) < 2 ) {
			self::fail( 'At least two active languages are required.' );
		}

		$translatable = array_values( array_filter( $this->settings->get_translatable_taxonomies(), 'taxonomy_exists' ) );
		$taxonomies   = self::pick( $assoc_args['taxonomy'] ?? '', $translatable, 'taxonomy', 'not a translatable taxonomy' );
		$targets      = self::pick( $assoc_args['lang'] ?? '', array_keys( $locales ), 'language', 'not an active language' );

		$default_slug = Scalar::str( Scalar::prop( $default, 'slug' ) );
		$plans        = [];
		$rows         = [];
		$unassigned   = 0;

		foreach ( $taxonomies as $taxonomy ) {
			$read = TermReconcile::read( $taxonomy );

			// No answer is never "nothing missing".
			if ( false === $read ) {
				self::fail( sprintf( 'Could not read the terms of %s from the database.', $taxonomy ) );
			}

			$plan               = TermReconcile::plan( $read['rows'], $read['parents'], $default_slug, $targets );
			$plans[ $taxonomy ] = $plan['actions'];
			$unassigned        += $plan['unassigned'];

			foreach ( $plan['actions'] as $action ) {
				$term   = get_term( $action['term_id'], $taxonomy );
				$rows[] = [
					'taxonomy' => $taxonomy,
					'term_id'  => $action['term_id'],
					'name'     => $term instanceof \WP_Term ? $term->name : '',
					'from'     => $action['source_lang'],
					'language' => $action['lang'],
				];
			}
		}

		if ( $unassigned > 0 ) {
			self::say( 'warning', sprintf( '%d term(s) have no language and were skipped: set their language first.', $unassigned ) );
		}

		if ( $dry_run ) {
			if ( [] !== $rows ) {
				self::table( $rows, [ 'taxonomy', 'term_id', 'name', 'from', 'language' ] );
			}

			self::say( 'success', sprintf( 'Dry run: %d sibling(s) would be created.', count( $rows ) ) );
			return;
		}

		// Nothing missing: no lock, no cache flush, no write.
		if ( [] === $rows ) {
			self::say( 'success', 'Created 0 sibling(s): every term has its siblings.' );
			return;
		}

		$out = ( new TermReconcile( $this->cache, $this->settings ) )->apply( array_filter( $plans ), $default_slug, $locales );

		if ( $out['busy'] ) {
			self::fail( 'Another term translation run is in progress. Try again when it ends.' );
		}

		$table  = [];
		$totals = [
			'created' => 0,
			'existed' => 0,
			'failed'  => 0,
		];

		foreach ( $out['results'] as $taxonomy => $counts ) {
			$table[] = [ 'taxonomy' => $taxonomy ] + $counts;

			foreach ( $totals as $key => $n ) {
				$totals[ $key ] = $n + $counts[ $key ];
			}
		}

		self::table( $table, [ 'taxonomy', 'created', 'existed', 'failed' ] );

		if ( $out['kept'] > 0 ) {
			self::say( 'warning', $out['kept'] . ' x ' . __( 'Not saved: someone edited the translation while the provider was translating it, so their edit was kept. Review it, then translate again if you still want machine text.', 'perflocale' ) );
		}

		if ( $out['lost'] > 0 ) {
			self::say( 'warning', $out['lost'] . ' x ' . __( 'A row could not be saved because of a database error.', 'perflocale' ) );
		}

		if ( $out['stopped'] ) {
			self::fail( sprintf( 'Stopped: the run lost its lock after %d creation(s). Run it again to finish.', $totals['created'] ) );
		}

		if ( $totals['failed'] > 0 ) {
			self::fail( sprintf( '%d sibling(s) could not be created (see the PHP error log); %d created.', $totals['failed'], $totals['created'] ) );
		}

		self::say( 'success', sprintf( 'Created %d sibling(s).', $totals['created'] ) );
	}

	/**
	 * The comma-separated values asked for, each checked against the allowed list; all allowed when none asked.
	 *
	 * @param string       $asked   Option value.
	 * @param list<string> $allowed Allowed values.
	 * @param string       $label   Option label.
	 * @param string       $refusal Refusal text.
	 * @return list<string>
	 */
	private static function pick( string $asked, array $allowed, string $label, string $refusal ): array {
		if ( '' === trim( $asked ) ) {
			return $allowed;
		}

		$picked = [];

		foreach ( array_filter( array_map( 'trim', explode( ',', $asked ) ) ) as $value ) {
			if ( ! in_array( $value, $allowed, true ) ) {
				self::fail( sprintf( '"%s" is %s. Allowed %s values: %s.', $value, $refusal, $label, implode( ', ', $allowed ) ) );
			}

			$picked[] = $value;
		}

		return array_values( array_unique( $picked ) );
	}

	/**
	 * Print an error and exit 1.
	 *
	 * @param string $message Message.
	 * @return never
	 */
	private static function fail( string $message ): never {
		if ( class_exists( '\WP_CLI' ) ) {
			\WP_CLI::error( $message );
		}

		exit( 1 );
	}

	/**
	 * Print a warning or success line.
	 *
	 * @param string $kind    'warning' or 'success'.
	 * @param string $message Message.
	 * @return void
	 */
	private static function say( string $kind, string $message ): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		if ( 'warning' === $kind ) {
			\WP_CLI::warning( $message );
		} else {
			\WP_CLI::success( $message );
		}
	}

	/**
	 * Print rows as a table.
	 *
	 * @param list<array<string, int|string>> $rows   Rows.
	 * @param list<string>                    $fields Columns.
	 * @return void
	 */
	private static function table( array $rows, array $fields ): void {
		if ( function_exists( '\WP_CLI\Utils\format_items' ) ) {
			\WP_CLI\Utils\format_items( 'table', $rows, $fields );
		}
	}
}
