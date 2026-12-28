<?php
/**
 * WooCommerce stock alignment: the "Check stock" job of the add-on settings.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Background\AbstractJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts the drifting copy groups and the copies an alignment would change, and lists the first ones: at most LISTED
 * groups and StockAlignJob::MAX_EXPECTED_MEMBERS members.
 * Writes only what follows from a product's own stored stock: a flagged status or lookup row, the catalog term of a
 * product hidden although in stock.
 * Stores ids and numbers only: the status request adds product names for the user who asked.
 *
 * @internal Internal to PerfLocale; not a public API.
 *
 * @phpstan-import-type StockGroup from StockDriftScan
 * @phpstan-import-type StockPlan from StockDriftAlign
 * @phpstan-type StockSoFar array{done: bool, cursor: int, read: int, total: int, drifting: int, copies: int, skipped: int, groups: list<array<mixed>>, started: int, shown_at: int, shown: int, shown_ids: list<int>, refreshed?: list<int>, tax?: list<int>}
 * @phpstan-type StockListed array{group: int, parent_id: int, members: list<array{0: int, 1: string, 2: float}>, reference: int, code: string}
 */
final class StockCheckJob extends AbstractJob {

	/**
	 * Job type.
	 */
	public const TYPE = 'wc_stock_check';

	/**
	 * Most groups listed for the screen.
	 */
	public const LISTED = 100;

	/**
	 * Seconds of work per slice when run as a job.
	 */
	private const SLICE_SECONDS = 20;

	/**
	 * Groups per scan page.
	 */
	private const BATCH = 50;

	/**
	 * Groups whose scan costs about as much as one product shown again.
	 */
	private const SHOW_COST = 10;

	/**
	 * Most products shown again listed by id (as StockDriftFlag::IDS).
	 */
	private const SHOWN_LISTED = 20;

	/**
	 * {@inheritDoc}
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_required_capability(): string {
		return 'manage_woocommerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_default_threshold(): int {
		return 2000;
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_continuation(): bool {
		return true;
	}

	/**
	 * The shop's product translation groups, and the products to show again.
	 *
	 * @param array<string, mixed> $args Worker args.
	 * @return int
	 */
	protected function args_size( array $args ): int {
		return StockAlignSite::product_groups() + self::SHOW_COST * StockStatusTerm::count_hidden();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args     Worker args (`from`: 'default').
	 * @param callable             $progress Progress callback.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the alignment cannot run or a read fails.
	 */
	public function execute( array $args, callable $progress ): array {
		$sync = Api::ready();

		if ( $sync instanceof \WP_Error ) {
			throw new \RuntimeException( esc_html( $sync->get_error_message() ) );
		}

		$site   = new StockAlignSite( $sync );
		$engine = $site->engine();
		$from   = $site->reference( 'default' );
		$result = self::resume( $args );
		$began  = microtime( true );
		$sliced = is_array( $args['__perflocale_slice'] ?? null ) && empty( $args['__perflocale_slice']['foreground'] );
		$pages  = $site->pages();
		$listed = 0;

		foreach ( $result['groups'] as $group ) {
			$listed += is_array( $group['members'] ?? null ) ? count( $group['members'] ) : 0;
		}

		if ( 0 === $result['total'] ) {
			$result['total'] = StockAlignSite::product_groups();
		}

		$go_on = static fn(): bool => ! $sliced || microtime( true ) - $began < self::SLICE_SECONDS;
		$total = max( 1, $result['total'] );
		$alive = static function () use ( $progress, $total ): void {
			$progress( 0, $total );
		};

		if ( ! self::show_hidden( $result, $go_on, $alive ) ) {
			$result['__perflocale_continue'] = true;

			return $result;
		}

		do {
			$page = $pages( $result['cursor'], self::BATCH, null );

			foreach ( $page['groups'] as $group ) {
				$plan = $engine->plan( $group, $from, null );

				// Every group found so far is listed: the list is the first ones, with none left out between them.
				$first = count( $result['groups'] ) === $result['drifting'];

				++$result['drifting'];

				if ( '' !== $plan['code'] ) {
					++$result['skipped'];
				} else {
					$result['copies'] += count( $plan['targets'] );
				}

				// "Align all" posts what is listed: no more than StockAlignJob::expected() takes.
				if ( $first && count( $result['groups'] ) < self::LISTED && $listed + count( $group['members'] ) <= StockAlignJob::MAX_EXPECTED_MEMBERS ) {
					$listed            += count( $group['members'] );
					$result['groups'][] = self::listed( $group, $plan );
				}
			}

			$result['read']  += self::BATCH;
			$result['cursor'] = (int) ( $page['next'] ?? 0 );

			$progress( min( $result['read'], max( 1, $result['total'] ) ), max( 1, $result['total'] ) );

			if ( null === $page['next'] ) {
				$result['done'] = true;

				$result['refreshed'] = self::refresh_flagged( 0 === $result['drifting'], $result['started'] );
				$result['tax']       = StockDriftFlag::read()['tax'];

				return $result;
			}
		} while ( ! $sliced || microtime( true ) - $began < self::SLICE_SECONDS );

		$result['__perflocale_continue'] = true;

		return $result;
	}

	/**
	 * Show the products again that an earlier version left hidden: each term set from the status stored at that moment.
	 *
	 * @param StockSoFar       $result   The result so far (cursor `shown_at`, -1 when through; count and first ids).
	 * @param callable(): bool $go_on    Whether the slice has time left.
	 * @param callable(): void $progress Progress callback.
	 * @param-out StockSoFar $result
	 * @return bool Whether all windows are through.
	 * @throws \RuntimeException When a read fails.
	 */
	private static function show_hidden( array &$result, callable $go_on, callable $progress ): bool {
		while ( $result['shown_at'] >= 0 ) {
			$page = StockStatusTerm::hidden( $result['shown_at'] );

			foreach ( $page['ids'] as $id ) {
				if ( StockStatusTerm::follow( $id ) ) {
					++$result['shown'];

					if ( count( $result['shown_ids'] ) < self::SHOWN_LISTED ) {
						$result['shown_ids'][] = $id;
					}
				}

				$result['shown_at'] = $id;

				// After the product: a slow read never leaves a slice without one done.
				if ( ! $go_on() ) {
					return false;
				}
			}

			$result['shown_at'] = $page['next'] ?? -1;

			\PerfLocale\Cache\CacheManager::flush_runtime();
			$progress();

			if ( $result['shown_at'] >= 0 && ! $go_on() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Refresh the stock status, its catalog term and the lookup row of the flagged copies (all derived from the copy's
	 * own stock, so a refresh is always right), and drop the flag's stock ids when no group drifts.
	 *
	 * @param bool $no_drift Whether the check found no drifting group.
	 * @param int  $started  When the check started (a flag noted later keeps its stock ids).
	 * @return list<int> The refreshed ids.
	 */
	private static function refresh_flagged( bool $no_drift, int $started ): array {
		require_once __DIR__ . '/StockDriftFlag.php';
		require_once __DIR__ . '/StockRelativeWrite.php';

		$ids = StockDriftFlag::read()['refresh'];

		// Cleared first: a refresh that fails again flags its id anew.
		StockDriftFlag::clear( $no_drift ? null : [], $ids, $started );

		foreach ( $ids as $id ) {
			StockRelativeWrite::status( $id );
			StockStatusTerm::later( $id );
			StockRelativeWrite::lookup( $id );
		}

		StockStatusTerm::drain();

		return $ids;
	}

	/**
	 * The result so far: the stored result of the previous slice, or a new one.
	 *
	 * @param array<string, mixed> $args Worker args.
	 * @return StockSoFar
	 */
	private static function resume( array $args ): array {
		$fresh  = [
			'done'      => false,
			'cursor'    => 0,
			'read'      => 0,
			'total'     => 0,
			'drifting'  => 0,
			'copies'    => 0,
			'skipped'   => 0,
			'groups'    => [],
			'started'   => time(),
			'shown_at'  => 0,
			'shown'     => 0,
			'shown_ids' => [],
		];
		$slice  = $args['__perflocale_slice'] ?? null;
		$stored = is_array( $slice ) ? ( $slice['resume'] ?? null ) : null;

		if ( ! is_array( $stored ) || ! isset( $stored['cursor'], $stored['groups'] ) || ! is_array( $stored['groups'] ) ) {
			return $fresh;
		}

		foreach ( [ 'cursor', 'read', 'total', 'drifting', 'copies', 'skipped' ] as $key ) {
			$fresh[ $key ] = is_numeric( $stored[ $key ] ?? null ) ? max( 0, (int) $stored[ $key ] ) : 0;
		}

		$fresh['shown_at']  = is_numeric( $stored['shown_at'] ?? null ) ? max( -1, (int) $stored['shown_at'] ) : 0;
		$fresh['shown']     = is_numeric( $stored['shown'] ?? null ) ? max( 0, (int) $stored['shown'] ) : 0;
		$fresh['shown_ids'] = array_values( array_map( [ \PerfLocale\Util\Scalar::class, 'int' ], is_array( $stored['shown_ids'] ?? null ) ? $stored['shown_ids'] : [] ) );

		$fresh['started'] = is_numeric( $stored['started'] ?? null ) ? (int) $stored['started'] : 0;

		$fresh['groups'] = array_values( array_filter( array_slice( $stored['groups'], 0, self::LISTED ), 'is_array' ) );

		return $fresh;
	}

	/**
	 * One listed group: ids and numbers only.
	 *
	 * @param StockGroup $group A StockDriftScan group.
	 * @param StockPlan  $plan  Its plan.
	 * @return StockListed
	 */
	private static function listed( array $group, array $plan ): array {
		$members = [];

		foreach ( $group['members'] as $member ) {
			$members[] = [ $member['product_id'], $member['language'], $member['stock'] ];
		}

		return [
			'group'     => $group['group'],
			'parent_id' => $group['parent_id'],
			'members'   => $members,
			'reference' => $plan['reference'],
			'code'      => $plan['code'],
		];
	}
}
