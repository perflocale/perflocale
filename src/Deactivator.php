<?php
/**
 * Plugin deactivator.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin deactivation cleanup; data stays (uninstall.php deletes it).
 *
 * Everything cleaned is per blog, Action Scheduler's tables included (named from `$wpdb->prefix`), so a network
 * deactivation runs deactivate_for_blog() on every site, switched in, except where PerfLocale stays active on its own.
 */
final class Deactivator {

	/**
	 * Share of `max_execution_time` the network sweep may spend before it stops (see sweep_deadline()).
	 *
	 * @var float
	 */
	private const NETWORK_SWEEP_TIME_SHARE = 0.7;

	/**
	 * Seconds of execution each swept blog may start with (core's value for long admin steps).
	 *
	 * @var int
	 */
	private const BLOG_TIME_LIMIT = 300;

	/**
	 * Run deactivation tasks.
	 *
	 * @param bool $network_deactivating True on "Network Deactivate" of a multisite install.
	 * @return void
	 */
	public static function deactivate( bool $network_deactivating = false ): void {
		if ( $network_deactivating && is_multisite() ) {
			self::deactivate_for_network();
		} elseif ( ! is_multisite() || ! self::stays_active( true ) ) {
			// Single site, or one site of a network that does not run PerfLocale there.
			self::deactivate_for_blog();
		}

		/** @hook perflocale/deactivated Fires after the plugin is deactivated. */
		do_action( 'perflocale/deactivated' );
	}

	/**
	 * Network-deactivation sweep: the per-blog cleanup on every site of the CURRENT network, switched in.
	 *
	 * Scoped by `network_id` (WP_Site_Query's 0 means all networks) and chunked like network activation. Every site
	 * status is swept: archived, spam and deleted blogs hold the plugin's rules and schedules too.
	 *
	 * @return void
	 */
	private static function deactivate_for_network(): void {
		/** @hook perflocale/activation/chunk_size Sites fetched per iteration. Must be >= 1. */
		$filtered_chunk = apply_filters( 'perflocale/activation/chunk_size', 100 );
		// A non-numeric return takes the default, not a chunk of 1 (one site query per blog).
		$chunk = is_numeric( $filtered_chunk ) ? max( 1, (int) $filtered_chunk ) : 100;

		$deadline       = self::sweep_deadline();
		$network_id     = get_current_network_id();
		$here           = get_current_blog_id();
		$offset         = 0;
		$listed         = 0;
		$entered        = 0;
		$swept          = 0;
		$kept           = 0;
		$out_of_time    = false;
		$got_full_chunk = false;

		do {
			$site_ids = get_sites(
				[
					'fields'     => 'ids',
					'number'     => $chunk,
					'offset'     => $offset,
					// Offset paging needs a fixed order; it also puts the main site first.
					'orderby'    => 'id',
					'network_id' => $network_id,
				]
			);
			$site_ids = (array) $site_ids;
			$listed  += count( $site_ids );

			foreach ( $site_ids as $site_id ) {
				$site_id = (int) $site_id;
				if ( $site_id <= 0 ) {
					continue;
				}

				// Each blog gets a fresh execution limit, as core's long admin steps do; the deadline applies only where PHP
				// refuses that. Checked before switch_to_blog(), so no blog is left half-cleaned; at least one blog is swept.
				if ( null !== $deadline && ! self::extend_time_limit() && $entered > 0 && microtime( true ) >= $deadline ) {
					$out_of_time = true;
					break 2;
				}

				++$entered;
				switch_to_blog( $site_id );
				try {
					if ( self::stays_active( false ) ) {
						++$kept;

						if ( $here === $site_id ) {
							add_action( 'update_site_option_active_sitewide_plugins', [ self::class, 'on_network_entry_removed' ], 10, 2 );
						}

						continue;
					}

					// Its failed steps are logged inside; the blog still counts as swept (every step ran).
					self::deactivate_for_blog();
					++$swept;
				} catch ( \Throwable $e ) {
					// One blog's failure does not stop the sweep; always logged, as the failed steps are.
					error_log( '[PerfLocale] deactivation cleanup failed on site ' . $site_id . ': ' . Database\UpgradeRunner::describe( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				} finally {
					restore_current_blog();
				}
			}

			$offset        += $chunk;
			$got_full_chunk = ( count( $site_ids ) === $chunk );
		} while ( $got_full_chunk );

		// Always logged: the plugin is off by now, so no screen can show it.
		$total = (int) get_sites(
			[
				'network_id' => $network_id,
				'count'      => true,
			]
		);

		// A failed page read answers like the last page: fewer sites listed than counted (or no count) is an incomplete sweep.
		if ( ! $out_of_time && ( $total <= 0 || $listed < $total ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on the incomplete-cleanup path.
			error_log(
				sprintf(
					'[PerfLocale] network deactivation could read only %d of %s sites and swept %d, with %d more left as they are (active on their own, or unread); the remaining sites keep their perflocale rewrite rules, scheduled events and Translator role. Re-activate and network-deactivate again to finish the sweep.',
					$listed,
					$total > 0 ? (string) $total : 'an unknown number of',
					$swept,
					$kept
				)
			);
		}

		if ( $out_of_time ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on the incomplete-cleanup path.
			error_log(
				sprintf(
					'[PerfLocale] network deactivation swept %d of %d sites, with %d more left as they are (active on their own, or unread), before running out of max_execution_time budget; the remaining sites keep their perflocale rewrite rules, scheduled events and Translator role. Re-activate and network-deactivate again from WP-CLI (where max_execution_time is 0) to finish the sweep.',
					$swept,
					$total,
					$kept
				)
			);
		}
	}

	/**
	 * Whether the current site keeps PerfLocale: core removes only the entry it was asked for (deactivate_plugins()).
	 * An unread list counts as active, as cleaning a running site is what harms, and is logged.
	 *
	 * @param bool $network True: its network lists PerfLocale; false: its own active_plugins does.
	 * @return bool
	 */
	private static function stays_active( bool $network ): bool {
		// A lost database reply fails one query and wpdb reconnects for the next, so one more try can succeed.
		$list = self::active_list( $network ) ?? self::active_list( $network );

		if ( null === $list ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on the incomplete-cleanup path.
			error_log( sprintf( '[PerfLocale] deactivation could not read the active plugins of site %d and left it as it is. If PerfLocale is not active there, activate and deactivate it on that site to clean it up.', get_current_blog_id() ) );
			return true;
		}

		return in_array( self::plugin(), $network ? array_keys( $list ) : $list, true );
	}

	/**
	 * PerfLocale's plugin basename, as core lists it.
	 *
	 * @return string
	 */
	private static function plugin(): string {
		return plugin_basename( Util\Scalar::str( constant( 'PERFLOCALE_FILE' ) ) );
	}

	/**
	 * The stored list of active plugins past every cache: the network's (basename => time) or the site's own.
	 *
	 * @param bool $network The network's.
	 * @return array<mixed>|null Null when the read failed.
	 */
	private static function active_list( bool $network ): ?array {
		if ( ! $network ) {
			$own = Database\OptionRead::of( 'active_plugins' );

			return $own->failed ? null : Admin\Typed::arr( maybe_unserialize( (string) $own->bytes ) );
		}

		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */
		$rows = Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s AND site_id = %d LIMIT 1', $wpdb->sitemeta, 'active_sitewide_plugins', get_current_network_id() ) );

		return null === $rows ? null : Admin\Typed::arr( maybe_unserialize( Util\Scalar::str( $rows[0]['meta_value'] ?? '' ) ) );
	}

	/**
	 * `update_site_option_active_sitewide_plugins`, core's last write: deactivate_plugins() for both ($network_wide null)
	 * has removed this site's own entry too by now, so the site the sweep kept is cleaned.
	 *
	 * @param mixed $option Option name.
	 * @param mixed $after  Network list after.
	 * @return void
	 */
	public static function on_network_entry_removed( mixed $option, mixed $after ): void {
		if ( ! array_key_exists( self::plugin(), Admin\Typed::arr( $after ) ) && ! self::stays_active( false ) ) {
			self::deactivate_for_blog();
		}
	}

	/**
	 * Restart the execution clock for one more blog (core: update-core.php, class-wp-upgrader.php).
	 *
	 * @return bool False where set_time_limit() is disabled or refused.
	 */
	private static function extend_time_limit(): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- A host may forbid it; false keeps the deadline.
		return function_exists( 'set_time_limit' ) && false !== @set_time_limit( self::BLOG_TIME_LIMIT );
	}

	/**
	 * Deadline for the network sweep, from the request start, or null without an execution limit (WP-CLI).
	 *
	 * Core records the deactivation only after this hook, so a timeout mid-sweep leaves the plugin active on stripped
	 * blogs; stopping early leaves the rest untouched and lets core finish.
	 *
	 * @return float|null
	 */
	private static function sweep_deadline(): ?float {
		$limit = (int) ini_get( 'max_execution_time' );

		if ( $limit <= 0 ) {
			return null;
		}

		$started = isset( $GLOBALS['timestart'] ) && is_numeric( $GLOBALS['timestart'] )
			? (float) $GLOBALS['timestart']
			: microtime( true );

		// The rest covers core's own work after the hook and the blog mid-cleanup at the deadline.
		return $started + max( 1.0, $limit * self::NETWORK_SWEEP_TIME_SHARE );
	}

	/**
	 * Per-blog deactivation cleanup of the current blog: schedules, rewrite rules and caches.
	 *
	 * Every step runs even when another fails; a failed step is tried once more after the rest, then logged (the
	 * plugin is off by then, so no screen can show it). Roles and capabilities stay; uninstall removes them.
	 *
	 * @return array<string, string> Steps that failed twice: step => cause.
	 */
	private static function deactivate_for_blog(): array {
		$failed = self::run_steps( self::blog_steps() );

		if ( [] !== $failed ) {
			self::log_failed_steps( $failed );
		}

		return $failed;
	}

	/**
	 * The option steps alone, for an uninstall that keeps the data: the site may never have been deactivated.
	 *
	 * @return array<string, string> Steps that failed twice: step => cause.
	 */
	public static function clear_request_options(): array {
		return self::run_steps( self::option_steps() );
	}

	/**
	 * Run every step, a failed one once more after the rest.
	 *
	 * @param array<string, callable(): void> $steps Steps.
	 * @return array<string, string> Steps that failed twice: step => cause.
	 */
	private static function run_steps( array $steps ): array {
		$failed = [];

		foreach ( $steps as $name => $step ) {
			$cause = self::run_step( $step );

			if ( null !== $cause ) {
				$failed[ $name ] = $cause;
			}
		}

		// A lost database reply fails one query and wpdb reconnects for the next, so one more try can succeed.
		foreach ( array_keys( $failed ) as $name ) {
			$cause = self::run_step( $steps[ $name ] );

			if ( null === $cause ) {
				unset( $failed[ $name ] );
			} else {
				$failed[ $name ] = $cause;
			}
		}

		return $failed;
	}

	/**
	 * The steps on the rows PerfLocale leaves in requests: derived ones go, the URL bases stay out of autoload.
	 *
	 * @return array<string, callable(): void>
	 */
	private static function option_steps(): array {
		$steps = [];

		// Deleted, not flush_rewrite_rules(): switch_to_blog() keeps the first blog's $wp_rewrite, so a flush would write
		// its rules into this blog, and they would stick. Each blog regenerates its own on its next front-end request.
		$steps['option rewrite_rules'] = static function (): void {
			self::clear_db_error();
			self::throw_on_db_error( delete_option( 'rewrite_rules' ) );
		};

		// Per-blog flag set by the Activator.
		$steps['option perflocale_flush_rules'] = static function (): void {
			self::clear_db_error();
			self::throw_on_db_error( delete_option( 'perflocale_flush_rules' ) );
		};

		// Repair state of unproven rewrite rules (the next generation after reactivation proves or records them again).
		$steps['option perflocale_rules_repair'] = static function (): void {
			self::clear_db_error();
			self::throw_on_db_error( delete_option( 'perflocale_rules_repair' ) );
		};

		// Derived: rewritten by the next URL-bases read after reactivation.
		$steps['option perflocale_url_bases_none'] = static function (): void {
			self::clear_db_error();
			self::throw_on_db_error( delete_option( 'perflocale_url_bases_none' ) );
		};

		// The 6-hour throttle of the recurring-schedule check: the first admin load after reactivation checks the events again.
		$steps['option perflocale_schedules_verified_at'] = static function (): void {
			self::clear_db_error();
			self::throw_on_db_error( delete_option( 'perflocale_schedules_verified_at' ) );
		};

		// Kept, but not loaded on every request while inactive; Activator::seed_request_options() autoloads them again.
		$steps['autoload'] = static function (): void {
			self::clear_db_error();
			$done = wp_set_option_autoload_values(
				[
					'perflocale_url_bases_map'     => false,
					'perflocale_url_bases_dirty'   => false,
					'perflocale_url_bases_checked' => false,
				]
			);

			// False also means "already off" or "absent"; only a database error is a failure.
			self::throw_on_db_error( ! in_array( false, $done, true ) );
		};

		return $steps;
	}

	/**
	 * The per-blog cleanup steps, in order: step name => callable that throws on failure.
	 *
	 * @return array<string, callable(): void>
	 */
	private static function blog_steps(): array {
		$steps = [
			'background events' => [ self::class, 'unschedule_background_events' ],
			// Unhooked first: the still-hooked filter would add every language rule back when the rules regenerate.
			'rewrite filter'    => static function (): void {
				$plugin = Plugin::get_instance();

				if ( $plugin->has( 'rewrite_manager' ) ) {
					remove_filter( 'rewrite_rules_array', [ $plugin->get( 'rewrite_manager' ), 'filter_rewrite_rules' ] );
				}
			},
			// Before the rules go: deleting them would queue a compile that autoloads the URL bases rows again.
			'url bases'         => [ \PerfLocale\Router\UrlBases\Lifecycle::class, 'stop' ],
		] + self::option_steps();

		// Every plugin cache of this blog, or stale links serve wrong-language content after reactivation.
		$steps['caches'] = static function (): void {
			try {
				$plugin = Plugin::get_instance();

				if ( $plugin->has( 'cache' ) ) {
					$plugin->get( 'cache' )->flush_all();
				}
			} catch ( \Throwable $e ) {
				// The container may not be initialised: flush_all()'s steps without it.
				self::flush_without_container();
			}
		};

		return $steps;
	}

	/**
	 * Run one cleanup step.
	 *
	 * @param callable(): void $step The step.
	 * @return string|null The cause when it failed, null when it ran.
	 */
	private static function run_step( callable $step ): ?string {
		try {
			$step();
			return null;
		} catch ( \Throwable $e ) {
			return \PerfLocale\Database\UpgradeRunner::describe( $e );
		}
	}

	/**
	 * Throw when a write answered false with a database error; false alone also means "absent" or "unchanged".
	 *
	 * @param bool $done The write's answer.
	 * @return void
	 * @throws \RuntimeException On a database error (the server's text stays out: it can carry data).
	 */
	private static function throw_on_db_error( bool $done ): void {
		if ( ! $done && '' !== self::db_error() ) {
			throw new \RuntimeException( 'database error', \PerfLocale\Database\UpgradeRunner::OWN_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An int constant.
		}
	}

	/**
	 * Forget wpdb's last error before a write that may run no query (delete_option() with a notoptions hit).
	 *
	 * @return void
	 */
	private static function clear_db_error(): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */
		$wpdb->last_error = '';
	}

	/**
	 * The error of wpdb's last query ('' when it succeeded).
	 *
	 * @return string
	 */
	private static function db_error(): string {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */
		return (string) $wpdb->last_error;
	}

	/**
	 * Always logged: the plugin is off, so no screen can show which cleanup steps this blog still needs.
	 *
	 * @param array<string, string> $failed Step => cause.
	 * @return void
	 */
	private static function log_failed_steps( array $failed ): void {
		$parts = [];

		foreach ( $failed as $name => $cause ) {
			$parts[] = $name . ' (' . $cause . ')';
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic on the incomplete-cleanup path.
		error_log(
			sprintf(
				'[PerfLocale] deactivation of site %d left %d cleanup step(s) undone: %s. Activate and deactivate PerfLocale again (WP-CLI on a network) to retry them.',
				get_current_blog_id(),
				count( $failed ),
				implode( '; ', $parts )
			)
		);
	}

	/**
	 * CacheManager::flush_all() without the container: the generation bumps, the transient rows and, under a persistent
	 * cache, the fixed-name transients. Never wp_cache_flush(): it empties every site's and plugin's cache.
	 *
	 * @return void
	 */
	private static function flush_without_container(): void {
		foreach ( \PerfLocale\Cache\CacheManager::GROUPS as $group ) {
			\PerfLocale\Cache\CacheManager::bump_group_generation( $group );
		}

		self::delete_namespace_transients();

		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete_multiple( \PerfLocale\Cache\CacheManager::FLUSH_DELETED_TRANSIENTS, 'transient' );
		}

		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Delete this blog's registered cache transients without the container, as flush_all() does: never an unlisted
	 * `perflocale_` name, and never the state ones it keeps (paid MT checkpoints, rate limits, breakers).
	 *
	 * @return void
	 */
	private static function delete_namespace_transients(): void {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$like = [];
		$not  = [];

		require_once __DIR__ . '/Cache/TransientSweep.php';

		foreach ( \PerfLocale\Cache\TransientSweep::FLUSH_DELETED_PREFIXES as $prefix ) {
			$like[] = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
			$like[] = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
		}

		$exact = [];

		foreach ( \PerfLocale\Cache\CacheManager::FLUSH_DELETED_TRANSIENTS as $name ) {
			$exact[] = '_transient_' . $name;
			$exact[] = '_transient_timeout_' . $name;
		}

		foreach ( \PerfLocale\Cache\CacheManager::FLUSH_KEPT_TRANSIENTS as $kept ) {
			$not[] = $wpdb->esc_like( '_transient_' . $kept ) . '%';
			$not[] = $wpdb->esc_like( '_transient_timeout_' . $kept ) . '%';
		}

		// Placeholders from counts: literal parts (PHPStan) joined by calls Plugin Check follows (no array_merge(), sprintf()
		// or literal at the end).
		$any     = implode( ' OR ', [ implode( ' OR ', array_fill( 0, count( $like ), 'option_name LIKE %s' ) ), implode( '', [ 'option_name IN (', implode( ', ', array_fill( 0, count( $exact ), '%s' ) ), ')' ] ) ] );
		$not_sql = implode( '', array_fill( 0, count( $not ), ' AND option_name NOT LIKE %s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The placeholders are built above.
		$wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the spread arrays fill the placeholders of $any and $not_sql.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $any and $not_sql hold only placeholders.
				"DELETE FROM %i WHERE ( {$any} ){$not_sql}",
				$wpdb->options,
				...$like,
				...$exact,
				...$not
			) ?? ''
		);
	}

	/**
	 * Clear this blog's pending background work in WP-Cron and Action Scheduler, both per blog.
	 *
	 * Each hook on its own, so one failure never leaves the other hooks pending.
	 *
	 * @return void
	 * @throws \RuntimeException With the failure count and the first one, after every hook ran.
	 */
	private static function unschedule_background_events(): void {
		global $wpdb;

		// Errors silenced: a never-visited subsite has no Action Scheduler tables, and wpdb logs (and may print) each
		// failed query even without WP_DEBUG, which breaks the redirect. An absent table means nothing to cancel.
		$suppress_errors = $wpdb->suppress_errors( true );
		$errors          = [];

		try {
			// Every occurrence in both engines: the engine setting can change, leaving a hook pending in the other one.
			foreach ( self::cron_hooks() as $hook ) {
				try {
					\PerfLocale\Background\BackgroundEvents::unschedule_all( $hook );
				} catch ( \Throwable $e ) {
					$errors[] = $hook . ': ' . \PerfLocale\Database\UpgradeRunner::describe( $e );
				}
			}

			// The whole group too, for hooks not in cron_hooks() (per-job runner hooks); Action Scheduler may be absent.
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				try {
					as_unschedule_all_actions( '', [], \PerfLocale\Background\ActionSchedulerRunner::GROUP );
				} catch ( \Throwable $e ) {
					$errors[] = 'group ' . \PerfLocale\Background\ActionSchedulerRunner::GROUP . ': ' . \PerfLocale\Database\UpgradeRunner::describe( $e );
				}
			}
		} finally {
			$wpdb->suppress_errors( $suppress_errors );
		}

		if ( [] !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Logged by log_failed_steps(), never printed.
			throw new \RuntimeException( sprintf( '%d unschedule call(s) failed, first: %s', count( $errors ), $errors[0] ), \PerfLocale\Database\UpgradeRunner::OWN_ERROR );
		}
	}

	/**
	 * Every cron hook the plugin schedules, from DataRegistry::cron_hooks( 'deactivate' ).
	 *
	 * Includes retired hooks of removed features, so upgraded sites get them unscheduled: never drop a retired entry.
	 *
	 * @return list<string>
	 */
	private static function cron_hooks(): array {
		return \PerfLocale\Database\DataRegistry::cron_hooks( 'deactivate' );
	}
}
