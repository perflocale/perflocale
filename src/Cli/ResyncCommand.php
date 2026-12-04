<?php
/**
 * WP-CLI `wp perflocale resync` and `wp perflocale review`.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Admin\ResyncEntry;
use PerfLocale\Admin\ResyncLinks;
use PerfLocale\Admin\ResyncNotices;
use PerfLocale\Automation\ChangeService;
use PerfLocale\Background\CliLane;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\JobState;
use PerfLocale\Background\Jobs\ContentResyncJob;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\ObjectType;
use PerfLocale\Resync\Estimator;
use PerfLocale\Resync\GroupLinks;
use PerfLocale\Resync\RunRequest;
use PerfLocale\Resync\Store;
use PerfLocale\Util\ResyncOff;
use PerfLocale\Util\ResyncSwitch;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bodies of `wp perflocale resync` and `wp perflocale review` (PerfLocaleCommand forwards here): the screens' estimate,
 * run and decisions, as the --user. Loaded only by those commands.
 *
 * @phpstan-import-type Args from ContentResyncJob
 *
 * @internal
 */
final class ResyncCommand {

	/** Waiting updates read per page. */
	private const PAGE = 500;

	/** Columns of `review list`. */
	private const FIELDS = [ 'id', 'type', 'object_id', 'source_id', 'language', 'reason', 'area', 'created_at' ];

	/**
	 * Rows printer of PerfLocaleCommand (table, csv, json).
	 *
	 * @var \Closure(string, \Generator<int, array<string, int|string>>, list<string>, string): int
	 */
	private \Closure $print_rows;

	/**
	 * Language id => slug, read once per id.
	 *
	 * @var array<int, string>
	 */
	private array $slugs = [];

	/**
	 * Constructor.
	 *
	 * @param \Closure $print_rows PerfLocaleCommand::print_rows().
	 * @phpstan-param \Closure(string, \Generator<int, array<string, int|string>>, list<string>, string): int $print_rows
	 */
	public function __construct( \Closure $print_rows ) {
		$this->print_rows = $print_rows;
	}

	/**
	 * `wp perflocale resync`.
	 *
	 * @param array<int, string>    $args       Source post ids.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function resync( array $args, array $assoc_args ): void {
		self::require_user();

		if ( ! Store::available() ) {
			\WP_CLI::error( self::text( Store::unavailable_text() ) );
		}

		if ( ! ResyncSwitch::on() ) {
			\WP_CLI::error( self::text( ResyncOff::refused_text() ) );
		}

		$ids  = self::ids( $args );
		$kind = [] === $ids ? RunRequest::KIND_DIALOG : RunRequest::KIND_BULK;

		if ( ! current_user_can( RunRequest::capability( $kind ) ) ) {
			\WP_CLI::error( 'You do not have permission to do this: the --user needs the perflocale_manage_translations capability.' );
		}

		$args     = $this->run_args( $ids, $assoc_args );
		$estimate = Estimator::estimate( $args );

		if ( '' !== Scalar::str( $estimate['first_error'] ?? '' ) ) {
			\WP_CLI::error( self::text( Scalar::str( $estimate['first_error'] ) ) );
		}

		if ( '' !== $args['fill'] ) {
			$estimate['migration_warning'] = ResyncEntry::migration_warning();
		}

		$view = ResyncNotices::estimate_view(
			[
				'kind'     => $kind,
				'args'     => $args,
				'estimate' => $estimate,
			],
			''
		);

		\WP_CLI::log( self::text( $view['title'] ) );

		foreach ( $view['lines'] as $line ) {
			\WP_CLI::log( '  ' . self::text( $line['text'] ) );
		}

		if ( '' !== $view['refusal'] ) {
			\WP_CLI::error( self::text( $view['refusal'] ) );
		}

		if ( isset( $assoc_args['dry-run'] ) ) {
			\WP_CLI::success( 'Dry run: nothing was changed or sent.' );
			return;
		}

		\WP_CLI::confirm( 'Start this run?', $assoc_args );

		$args['mt_budget'] = null;

		$this->dispatch( $kind, ContentResyncJob::normalize_args( $args ), isset( $assoc_args['async'] ) );
	}

	/**
	 * `wp perflocale review`.
	 *
	 * @param array<int, string>    $args       Action, then change ids.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function review( array $args, array $assoc_args ): void {
		$action = (string) array_shift( $args );

		if ( ! in_array( $action, [ 'list', 'approve', 'reject', 'keep' ], true ) ) {
			\WP_CLI::error( sprintf( 'Unknown action "%s". Use list, approve, reject or keep.', $action ) );
		}

		// Keep is decided one update at a time: a named id is a reviewed Keep.
		if ( 'keep' === $action && isset( $assoc_args['all'] ) ) {
			\WP_CLI::error( 'Keep is not available for many updates at once. Keep each one: wp perflocale review keep <id>.' );
		}

		self::require_user();

		if ( ! ChangeService::available() ) {
			\WP_CLI::error( self::text( Store::unavailable_text() ) );
		}

		$langs = self::language_ids( $assoc_args['lang'] ?? '' );
		$type  = sanitize_key( $assoc_args['type'] ?? '' );

		if ( '' !== $type && ! in_array( $type, [ 'post', 'string' ], true ) ) {
			\WP_CLI::error( 'Unknown --type. Use post or string.' );
		}

		if ( 'list' === $action ) {
			$this->review_list( $langs, $type, (string) ( $assoc_args['format'] ?? 'table' ) );
			return;
		}

		$ids = self::ids( $args );
		$all = isset( $assoc_args['all'] );

		if ( $all === ( [] !== $ids ) ) {
			\WP_CLI::error( 'Give change ids, or --all for every waiting update you may decide (narrowed by --lang and --type).' );
		}

		if ( $all && ! ResyncSwitch::on() ) {
			\WP_CLI::error( self::text( ResyncOff::refused_text() ) );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( ! in_array( $format, [ 'table', 'json' ], true ) ) {
			\WP_CLI::error( 'Unknown --format. Use table or json.' );
		}

		// A decision writes (intents, states, translations): never while ReSync is off (exit code 1, as every error here).
		if ( ! ResyncSwitch::on() ) {
			\WP_CLI::error( self::text( ResyncOff::refused_text() ) );
		}

		$outcomes = $all ? $this->decide_all( $action, $langs, $type, $assoc_args ) : $this->decide_ids( $action, $ids );

		$this->report( $outcomes, $format );
	}

	/**
	 * The job arguments of a resync, refusing what the screens refuse.
	 *
	 * @param list<int>             $ids        Source ids ([] = query mode).
	 * @param array<string, string> $assoc_args Named args.
	 * @return array<string, mixed>
	 * @phpstan-return Args
	 */
	private function run_args( array $ids, array $assoc_args ): array {
		$outdated = isset( $assoc_args['outdated'] );
		$missing  = isset( $assoc_args['missing'] );
		$record   = isset( $assoc_args['record-in-sync'] );
		$langs    = ResyncEntry::target_languages( self::language_ids( $assoc_args['langs'] ?? '', true ) );

		if ( [] === $langs ) {
			\WP_CLI::error( 'No target language: --langs names no active language other than the default, or the site has none.' );
		}

		if ( isset( $assoc_args['fill'] ) && ! $missing ) {
			\WP_CLI::error( '--fill works only with --missing.' );
		}

		$fill = '';

		if ( $missing ) {
			$fill = ResyncEntry::fill_choice( (string) ( $assoc_args['fill'] ?? ResyncEntry::default_fill() ) );

			if ( '' === $fill ) {
				\WP_CLI::error( '--fill must be empty or machine; machine needs machine translation switched on and the perflocale_use_mt capability.' );
			}
		}

		if ( [] !== $ids ) {
			foreach ( [ 'record-in-sync', 'post-types' ] as $flag ) {
				if ( isset( $assoc_args[ $flag ] ) ) {
					\WP_CLI::error( "--{$flag} works only without post ids." );
				}
			}

			return ContentResyncJob::normalize_args(
				[
					'mode'          => ContentResyncJob::MODE_SOURCES,
					'source_ids'    => self::sources( $ids ),
					'language_ids'  => $langs,
					'fill'          => $fill,
					'only_outdated' => $outdated,
					'machine'       => ResyncEntry::machine(),
					'trigger'       => 'resync_bulk',
				]
			);
		}

		if ( ! $outdated && ! $missing && ! $record ) {
			\WP_CLI::error( 'Nothing to run: give source post ids, or pick what to update with --outdated, --missing or --record-in-sync.' );
		}

		$scope = ResyncLinks::scope_types();
		$types = '' === ( $assoc_args['post-types'] ?? '' ) ? $scope : array_values( array_unique( array_map( 'sanitize_key', explode( ',', $assoc_args['post-types'] ) ) ) );
		$out   = array_values( array_diff( $types, $scope ) );

		if ( [] !== $out || [] === $types ) {
			\WP_CLI::error( sprintf( 'Content ReSync does not cover: %s. Covered types: %s.', implode( ', ', $out ), implode( ', ', $scope ) ) );
		}

		return ContentResyncJob::normalize_args(
			[
				'mode'         => ContentResyncJob::MODE_QUERY,
				'language_ids' => $langs,
				'query'        => [
					'post_types'     => $types,
					'outdated'       => $outdated,
					'missing'        => $missing,
					'record_in_sync' => $record,
				],
				'fill'         => $fill,
				'machine'      => ResyncEntry::machine(),
				'trigger'      => 'resync_bulk',
			]
		);
	}

	/**
	 * Queue the run and, unless --async, run it here (CliLane, as `jobs run`), then print the screen's result lines.
	 *
	 * @param string               $kind  Run kind.
	 * @param array<string, mixed> $args  Normalised arguments.
	 * @phpstan-param Args $args
	 * @param bool                 $async Leave it to the background workers.
	 * @return void
	 */
	private function dispatch( string $kind, array $args, bool $async ): void {
		$r      = Dispatcher::enqueue( new ContentResyncJob(), $args );
		$job_id = Scalar::str( $r['job_id'] ?? '' );

		if ( 'async' !== $r['mode'] || '' === $job_id ) {
			$error = Scalar::str( $r['error'] ?? '' );
			\WP_CLI::error( self::text( '' !== $error ? $error : 'The run could not be queued.' ) );
			return;
		}

		$joined = ! empty( $r['duplicate'] ) ? ' (the same run was already queued; this joins it)' : '';

		if ( $async ) {
			\WP_CLI::success( "Queued as job {$job_id}{$joined}. Follow it with: wp perflocale jobs get {$job_id}" );
			return;
		}

		\WP_CLI::log( "Running job {$job_id}{$joined} here." );

		[ $completed, $message ] = CliLane::run(
			$job_id,
			static function ( string $line ): void {
				\WP_CLI::log( $line );
			}
		);

		if ( ! $completed ) {
			\WP_CLI::error( self::text( $message ) );
		}

		$state  = JobState::get_fresh( $job_id );
		$result = is_array( $state['result'] ?? null ) ? $state['result'] : [];
		$view   = ResyncNotices::result_view(
			[
				'kind'           => $kind,
				'mode'           => 'sync',
				'counts'         => $result,
				'items'          => is_array( $result['items'] ?? null ) ? $result['items'] : [],
				'continued'      => '',
				'first_error'    => Scalar::str( $result['first_error'] ?? '' ),
				'stopped'        => Scalar::str( $result['stopped'] ?? '' ),
				'mt_unavailable' => Scalar::str( $result['mt_unavailable'] ?? '' ),
			]
		);

		foreach ( $view['lines'] as $line ) {
			\WP_CLI::log( '  ' . self::text( $line['text'] ) );
		}

		if ( Scalar::int( $result['held'] ?? 0 ) > 0 ) {
			\WP_CLI::log( '  Decide on the held updates with: wp perflocale review list' );
		}

		if ( 'success' !== $view['status'] ) {
			\WP_CLI::warning( "Job {$job_id} finished, but not everything was done." );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $message );
	}

	/**
	 * `review list`: the waiting updates the user may see, a page at a time.
	 *
	 * @param list<int> $langs  Language ids ([] = all).
	 * @param string    $type   post, string or '' (both).
	 * @param string    $format table, csv, json or count.
	 * @return void
	 */
	private function review_list( array $langs, string $type, string $format ): void {
		if ( ! in_array( $format, [ 'table', 'csv', 'json', 'count' ], true ) ) {
			\WP_CLI::error( 'Unknown --format. Use table, csv, json or count.' );
		}

		$rows = ( function () use ( $langs, $type ): \Generator {
			foreach ( $this->pending( $langs, $type ) as $row ) {
				if ( self::visible( $row ) ) {
					yield [
						'id'         => $row['id'],
						'type'       => $row['object_type'],
						'object_id'  => $row['object_id'],
						'source_id'  => $row['source_id'],
						'language'   => $this->slug( $row['language_id'] ),
						'reason'     => $row['reason'],
						'area'       => $row['area'],
						'created_at' => $row['created_at'],
					];
				}
			}
		} )();

		if ( 'count' === $format ) {
			$n = 0;

			foreach ( $rows as $row ) {
				++$n;
			}

			\WP_CLI::line( (string) $n );
			return;
		}

		try {
			( $this->print_rows )( $format, $rows, self::FIELDS, 'No update is waiting for review.' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( self::text( $e->getMessage() ) );
		}
	}

	/**
	 * Decide the given changes; one the user may not see answers not_found, as on the review screen.
	 *
	 * @param string    $action approve, reject or keep.
	 * @param list<int> $ids    Change ids.
	 * @return list<array{id: int, ok: bool, code: string, message: string}>
	 */
	private function decide_ids( string $action, array $ids ): array {
		$repo = new PendingChangeRepository();
		$out  = [];

		try {
			foreach ( $ids as $id ) {
				$row = $repo->find( $id );

				// A change the user may not see answers not_found; one they see but may not decide gets decide()'s answer.
				if ( null === $row || 'forbidden' === self::refusal( $row, $action ) ) {
					$out[] = [ 'id' => $id ] + ChangeService::outcome( 'not_found' );
					continue;
				}

				// `keep <id>` names one update: a reviewed Keep.
				$out[] = [ 'id' => $id ] + ChangeService::decide( $id, $action, null, false, 'keep' === $action );
			}
		} finally {
			ChangeService::end_batch();
		}

		return $out;
	}

	/**
	 * Approve or reject every waiting update in scope the user may decide, after one confirmation.
	 *
	 * @param string                $action     approve or reject.
	 * @param list<int>             $langs      Language ids ([] = all).
	 * @param string                $type       post, string or ''.
	 * @param array<string, string> $assoc_args Named args (--yes).
	 * @return list<array{id: int, ok: bool, code: string, message: string}>
	 */
	private function decide_all( string $action, array $langs, string $type, array $assoc_args ): array {
		$ids     = [];
		$refused = [];

		foreach ( $this->pending( $langs, $type ) as $row ) {
			$why = self::refusal( $row, $action );

			if ( '' === $why ) {
				$ids[] = $row['id'];
			} elseif ( 'needs_approver' === $why ) {
				$refused[] = $row['id'];
			}
		}

		if ( [] === $ids && [] === $refused ) {
			\WP_CLI::success( 'No update you may decide is waiting.' );
			\WP_CLI::halt( 0 );
		}

		$out = [];

		if ( [] !== $ids ) {
			\WP_CLI::confirm( sprintf( '%s %d waiting update(s)?', 'approve' === $action ? 'Approve and write' : 'Reject', count( $ids ) ), $assoc_args );

			foreach ( array_chunk( $ids, self::PAGE ) as $page ) {
				$out = array_merge( $out, $this->decide_ids( $action, $page ) );
			}
		}

		// Listed, so report() names them and exits 1: the run left them for an approver.
		foreach ( $refused as $id ) {
			$out[] = [ 'id' => $id ] + ChangeService::outcome( 'needs_approver' );
		}

		return $out;
	}

	/**
	 * Print each decision; exit 1 when one was not taken.
	 *
	 * @param list<array{id: int, ok: bool, code: string, message: string}> $outcomes Outcomes.
	 * @param string                                                         $format   table or json.
	 * @return void
	 */
	private function report( array $outcomes, string $format ): void {
		$failed = count( array_filter( $outcomes, static fn ( array $o ): bool => ! $o['ok'] ) );

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $outcomes ) );
		} else {
			foreach ( $outcomes as $o ) {
				\WP_CLI::log( sprintf( 'Change %d: %s. %s', $o['id'], $o['code'], self::text( $o['message'] ) ) );
			}
		}

		if ( $failed > 0 ) {
			\WP_CLI::warning( sprintf( '%d of %d decision(s) were not taken.', $failed, count( $outcomes ) ) );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( sprintf( '%d decision(s) taken.', count( $outcomes ) ) );
	}

	/**
	 * Waiting (pending, undecided) updates in id order, a page at a time; a failed read stops with an error.
	 *
	 * @param list<int> $langs Language ids ([] = all).
	 * @param string    $type  post, string or ''.
	 * @return \Generator<int, array{id: int, area: string, object_type: string, object_id: int, source_id: int, language_id: int, reason: string, created_at: string}>
	 */
	private function pending( array $langs, string $type ): \Generator {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			\WP_CLI::error( 'The database is not available.' );
			return;
		}

		$after = 0;

		do {
			$sql    = 'SELECT id, area, object_type, object_id, source_id, language_id, reason, created_at FROM %i WHERE status = %s AND decided_at IS NULL AND id > %d';
			$values = [ Schema::table( 'pending_changes' ), PendingChangeRepository::STATUS_PENDING, $after ];

			if ( '' !== $type ) {
				$sql     .= ' AND object_type = %s';
				$values[] = $type;
			}

			if ( [] !== $langs ) {
				$sql   .= ' AND language_id IN (' . implode( ',', array_fill( 0, count( $langs ), '%d' ) ) . ')';
				$values = array_merge( $values, $langs );
			}

			$values[] = self::PAGE;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id LIMIT %d', $values ), ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				\WP_CLI::error( 'The waiting updates could not be read. Try again in a few minutes.' );
				return;
			}

			foreach ( $rows as $row ) {
				$after = Scalar::int( $row['id'] ?? 0 );

				yield [
					'id'          => $after,
					'area'        => Scalar::str( $row['area'] ?? '' ),
					'object_type' => Scalar::str( $row['object_type'] ?? '' ),
					'object_id'   => Scalar::int( $row['object_id'] ?? 0 ),
					'source_id'   => Scalar::int( $row['source_id'] ?? 0 ),
					'language_id' => Scalar::int( $row['language_id'] ?? 0 ),
					'reason'      => Scalar::str( $row['reason'] ?? '' ),
					'created_at'  => Scalar::str( $row['created_at'] ?? '' ),
				];
			}
		} while ( count( $rows ) === self::PAGE );
	}

	/**
	 * Whether `review list` shows the row to the current user (the type's capability and may_see()).
	 *
	 * @param array<string, mixed> $row Change row.
	 * @return bool
	 */
	private static function visible( array $row ): bool {
		return ChangeService::reviewable( $row );
	}

	/**
	 * The review screen's gate: '' (allowed), `forbidden` (no type capability or target rights) or `needs_approver`.
	 *
	 * @param array<string, mixed> $row    Change row.
	 * @param string               $action approve, reject or keep.
	 * @return string
	 */
	private static function refusal( array $row, string $action ): string {
		if ( ! current_user_can( 'string' === ( $row['object_type'] ?? '' ) ? 'perflocale_manage_translations' : 'perflocale_translate' ) ) {
			return 'forbidden';
		}

		return ChangeService::decision_refusal( $row, 'keep' === $action ? 'keep' : 'approve' );
	}

	/**
	 * Refuse without a current user: every right is checked as the --user, so none would count nothing as done.
	 *
	 * @return void
	 */
	private static function require_user(): void {
		if ( get_current_user_id() <= 0 ) {
			\WP_CLI::error( 'No current user; run with --user=<id>' );
		}
	}

	/**
	 * Source ids, refusing a translation by naming its source.
	 *
	 * @param list<int> $ids Post ids.
	 * @return list<int>
	 */
	private static function sources( array $ids ): array {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$default = Scalar::int( Scalar::prop( $plugin->lang_repo()->get_default(), 'id' ) );

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
				\WP_CLI::error( "Post {$id} does not exist." );
			}

			// Uncached, false on a failed read: a post that cannot be told from a translation is refused.
			$link = $default > 0 ? $plugin->group_repo()->find_translation_link_uncached( $id, ObjectType::Post, $default ) : false;

			if ( false === $link ) {
				\WP_CLI::error( "Post {$id}: its translations could not be read, so nothing was run. Try again." );
			}

			if ( is_array( $link ) && $link['object_id'] !== $id ) {
				$lang = (string) array_search( $id, GroupLinks::of( $id ), true );
				$what = '' === $lang ? 'a translation' : "a {$lang} translation";

				\WP_CLI::error( "Post {$id} is {$what}. Use source post {$link['object_id']}." );
			}
		}

		return $ids;
	}

	/**
	 * Positive integer ids from positional args, refusing anything else.
	 *
	 * @param array<int, string> $args Args.
	 * @return list<int>
	 */
	private static function ids( array $args ): array {
		$ids = [];

		foreach ( $args as $arg ) {
			$id = Scalar::parse_int( trim( $arg ) );

			if ( null === $id || $id <= 0 ) {
				\WP_CLI::error( sprintf( 'Not an id: "%s".', $arg ) );
				continue;
			}

			$ids[ $id ] = $id;
		}

		return array_values( $ids );
	}

	/**
	 * Language ids of comma-separated slugs ([] for none given), refusing an unknown slug.
	 *
	 * @param string $slugs   Slugs.
	 * @param bool   $default '' means every active language (else no filter).
	 * @return list<int>
	 */
	private static function language_ids( string $slugs, bool $default = false ): array {
		if ( '' === trim( $slugs ) ) {
			return $default ? array_values( array_map( static fn ( object $l ): int => Scalar::int( Scalar::prop( $l, 'id' ) ), \PerfLocale\Plugin::get_instance()->lang_repo()->get_active() ) ) : [];
		}

		$repo = \PerfLocale\Plugin::get_instance()->lang_repo();
		$ids  = [];

		foreach ( explode( ',', $slugs ) as $slug ) {
			$lang = $repo->find_by_slug( sanitize_key( $slug ) );

			if ( null === $lang ) {
				\WP_CLI::error( sprintf( 'Unknown language: "%s".', trim( $slug ) ) );
				continue;
			}

			$ids[] = Scalar::int( Scalar::prop( $lang, 'id' ) );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * A language's slug ('' when it is gone).
	 *
	 * @param int $id Language id.
	 * @return string
	 */
	private function slug( int $id ): string {
		return $this->slugs[ $id ] ??= Scalar::str( Scalar::prop( \PerfLocale\Plugin::get_instance()->lang_repo()->find( $id ), 'slug' ) );
	}

	/**
	 * Screen text as terminal text.
	 *
	 * @param string $text Text (may hold entities).
	 * @return string
	 */
	private static function text( string $text ): string {
		return wp_specialchars_decode( $text, ENT_QUOTES );
	}
}
