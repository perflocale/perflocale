<?php
/**
 * WP-CLI `wp perflocale strings translate`.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Admin\ResyncEntry;
use PerfLocale\Background\CliLane;
use PerfLocale\Background\Dispatcher;
use PerfLocale\Background\JobState;
use PerfLocale\Background\Jobs\BulkStringTranslateJob;
use PerfLocale\BootstrapMaintenance;
use PerfLocale\Database\Repository\StringRepository;
use PerfLocale\MachineTranslation\CostEstimator;
use PerfLocale\MachineTranslation\ProviderChoice;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Plugin;
use PerfLocale\Strings\Domains;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Body of `wp perflocale strings translate`: the Strings screen's "Translate filtered" for one text domain, as the
 * --user. Loaded only by that command.
 *
 * @internal
 */
final class StringsTranslateCommand {

	/** Fields of `--dry-run --format=json` after the three of the refusal. */
	private const ESTIMATE_FIELDS = [ 'domain', 'languages', 'strings', 'translations', 'characters', 'strings_per_run', 'monthly_limit', 'monthly_used', 'monthly_remaining' ];

	/**
	 * `--dry-run --format=json` runs: every refusal is printed as its JSON object.
	 *
	 * @var bool
	 */
	private static bool $json = false;

	/**
	 * Run the command; the output form is put back after it, for a command that a hook runs inside another.
	 *
	 * @param array<string, mixed> $assoc_args Named args.
	 * @return void
	 */
	public static function run( array $assoc_args ): void {
		$outer = self::$json;

		try {
			self::translate( $assoc_args );
		} finally {
			self::$json = $outer;
		}
	}

	/**
	 * Estimate, ask, then run the screen's job.
	 *
	 * @param array<string, mixed> $assoc_args Named args.
	 * @return void
	 */
	private static function translate( array $assoc_args ): void {
		$on = [];

		// WP-CLI passes `--yes=false` as text, which counts as given, and `--no-yes` as false.
		foreach ( [ 'dry-run', 'async', 'yes' ] as $flag ) {
			$on[ $flag ] = $assoc_args[ $flag ] ?? false;

			if ( ! is_bool( $on[ $flag ] ) ) {
				\WP_CLI::error( "--{$flag} takes no value. Nothing was run." );
			}
		}

		$format = $assoc_args['format'] ?? null;

		if ( null !== $format && ! $on['dry-run'] ) {
			\WP_CLI::error( '--format works only with --dry-run. Nothing was run.' );
		}

		if ( null !== $format && 'json' !== $format ) {
			\WP_CLI::error( 'Unknown --format. Use json, or leave it out for text.' );
		}

		self::$json = null !== $format;

		self::check_access();

		$domain  = self::domain( self::value( $assoc_args, 'domain' ) );
		$targets = self::targets( self::value( $assoc_args, 'to' ) );
		$job     = new BulkStringTranslateJob();
		// The arguments POST /strings/machine-translate builds for the screen's filter by this domain.
		$args = [
			'mode'            => 'filter',
			'target_lang_ids' => array_keys( $targets ),
			'provider_id'     => self::provider( isset( $assoc_args['provider'] ) ? self::value( $assoc_args, 'provider' ) : null ),
			'skip_existing'   => true,
			'exclude_domains' => Domains::restricted_for_current_user(),
			'filter'          => [
				'domain'      => $domain,
				'context'     => '',
				'search'      => '',
				'search_mode' => 'contains',
				'status'      => '',
				'language_id' => 0,
			],
		];
		$ids  = $job->resolve_ids_for_admission( $args );

		$estimate = ( new CostEstimator( Plugin::get_instance()->settings(), $args['provider_id'] ) )->estimate_strings( $ids, $args['target_lang_ids'] );

		if ( null === $ids || ! empty( $estimate['unknown'] ) ) {
			self::refuse( 'estimate_not_available', CostEstimator::unread_text() );
		}

		$limited = Scalar::int( $estimate['monthly_limit'] ?? 0 ) > 0;
		$figures = [
			'domain'            => $domain,
			'languages'         => array_values( $targets ),
			'strings'           => count( $ids ),
			'translations'      => Scalar::int( $estimate['items'] ?? 0 ),
			'characters'        => Scalar::int( $estimate['chars'] ?? 0 ),
			'strings_per_run'   => BulkStringTranslateJob::max_per_dispatch(),
			'monthly_limit'     => $limited ? Scalar::int( $estimate['monthly_limit'] ?? 0 ) : null,
			'monthly_used'      => $limited ? Scalar::int( $estimate['monthly_used'] ?? 0 ) : null,
			'monthly_remaining' => $limited ? Scalar::int( $estimate['monthly_remaining'] ?? 0 ) : null,
		];

		// Done already is no error: a repeated run (cron) ends with exit code 0.
		if ( [] === $ids && ! self::$json ) {
			\WP_CLI::success( 'Every selected string already has a translation in the chosen languages.' );
			return;
		}

		if ( ! self::$json ) {
			self::print_estimate( $figures );
		}

		// The dispatch asks the same gate again: here it lets a dry run say what a real one would.
		$gate = BootstrapMaintenance::mt_budget_gate( true, $job, $args );

		if ( true !== $gate ) {
			$text = Scalar::str( $gate );
			self::refuse( CostEstimator::chars_unread_text() === $text ? 'estimate_not_available' : 'monthly_limit', $text, $figures );
		}

		if ( self::$json ) {
			\WP_CLI::line( (string) wp_json_encode( self::json_fields( '', '', $figures ) ) );
			return;
		}

		if ( $on['dry-run'] ) {
			\WP_CLI::success( 'Dry run: nothing was changed or sent.' );
			return;
		}

		\WP_CLI::confirm( 'Start this run?', $on );

		self::dispatch( $job, $args, (bool) $on['async'] );
	}

	/**
	 * The text of an option; '' for none, a bare one and `--no-<option>`.
	 *
	 * @param array<string, mixed> $assoc_args Named args.
	 * @param string               $option     Option.
	 * @return string
	 */
	private static function value( array $assoc_args, string $option ): string {
		return is_string( $assoc_args[ $option ] ?? null ) ? $assoc_args[ $option ] : '';
	}

	/**
	 * The user, rights and switches the screen's button needs.
	 *
	 * @return void
	 */
	private static function check_access(): void {
		if ( get_current_user_id() <= 0 ) {
			self::refuse( 'no_user', 'No current user; run with --user=<id>' );
		}

		foreach ( [
			'no_permission'                   => 'perflocale_manage_translations',
			'machine_translation_not_allowed' => 'perflocale_use_mt',
		] as $code => $capability ) {
			if ( ! current_user_can( $capability ) ) {
				self::refuse( $code, "You do not have permission to do this: the --user needs the {$capability} capability." );
			}
		}

		$settings = Plugin::get_instance()->settings();

		if ( ! $settings->mt_enabled() ) {
			self::refuse( 'machine_translation_off', 'Machine translation is not enabled. Enable it in Settings → Integrations → Machine Translation.' );
		}

		if ( ! $settings->mt_bulk_strings_enabled() ) {
			self::refuse( 'bulk_strings_off', 'Bulk machine translation of strings is disabled in Settings.' );
		}
	}

	/**
	 * The text domain, refusing one without a string the user may see (a hidden one is not told from an unknown one).
	 *
	 * @param string $given The --domain value.
	 * @return string
	 */
	private static function domain( string $given ): string {
		// Compared after the filter's own clean-up: a value it empties would select every domain.
		$domain = sanitize_text_field( $given );

		if ( '' === $given ) {
			self::refuse( 'no_domain', 'Text domain is required: --domain=<domain>' );
		}

		$rows = $domain !== $given ? [] : ( new StringRepository( Plugin::get_instance()->cache() ) )->find_all_checked(
			[
				'domain'          => $domain,
				'exclude_domains' => Domains::restricted_for_current_user(),
				'limit'           => 1,
			]
		);

		if ( null === $rows ) {
			self::refuse( 'read_failed', CostEstimator::unread_text() );
		}

		if ( [] === $rows ) {
			self::refuse( 'unknown_domain', sprintf( 'No strings with the text domain "%s".', $given ) );
		}

		return $domain;
	}

	/**
	 * The target languages, refusing any slug that is not one.
	 *
	 * @param string $slugs Comma-separated slugs, or all.
	 * @return array<int, string> Language id => slug.
	 */
	private static function targets( string $slugs ): array {
		if ( '' === trim( $slugs ) ) {
			self::refuse( 'no_target_language', 'Target language is required: --to=<lang>' );
		}

		$repo  = Plugin::get_instance()->lang_repo();
		$named = [];

		if ( ! $repo->get_default() ) {
			self::refuse( 'no_default_language', 'No default language configured.' );
		}

		foreach ( 'all' === trim( $slugs ) ? $repo->get_active() : explode( ',', $slugs ) as $slug ) {
			$lang = is_string( $slug ) ? $repo->find_by_slug( sanitize_key( $slug ) ) : $slug;

			if ( null === $lang ) {
				self::refuse( 'unknown_language', sprintf( 'Unknown language: "%s".', trim( $slug ) ) );
			}

			$named[ Scalar::int( Scalar::prop( $lang, 'id' ) ) ] = Scalar::str( Scalar::prop( $lang, 'slug' ) );
		}

		$allowed = array_flip( ResyncEntry::target_languages( array_keys( $named ) ) );
		$targets = [];

		// In the site's order, as the screen sends them: the order is part of what makes two runs one job.
		foreach ( $repo->get_active() as $lang ) {
			$id = Scalar::int( Scalar::prop( $lang, 'id' ) );

			if ( isset( $allowed[ $id ] ) ) {
				$targets[ $id ] = Scalar::str( Scalar::prop( $lang, 'slug' ) );
			}
		}

		$refused = 'all' === trim( $slugs ) ? [] : array_diff_key( $named, $targets );

		if ( [] === $targets || [] !== $refused ) {
			self::refuse( 'no_target_language', [] === $refused ? 'No target language: the site has no active language other than the default.' : sprintf( 'Not a target language (the default language, or not active): %s.', implode( ', ', $refused ) ) );
		}

		return $targets;
	}

	/**
	 * The provider id of the run, refusing one the user may not choose or that is not ready.
	 *
	 * @param string|null $given The --provider value; null when the option was not given: the selected one.
	 * @return string
	 */
	private static function provider( ?string $given ): string {
		$plugin = Plugin::get_instance();
		$id     = sanitize_key( $given ?? $plugin->settings()->get_mt_provider() );

		// Never the selected provider for a name that is none.
		if ( '' === $given ) {
			self::refuse( 'machine_translation_no_provider', '--provider needs a value. Leave it out for the provider selected in the settings.' );
		}

		if ( '' === $id && null !== $given ) {
			self::refuse( 'machine_translation_no_provider', "Unknown translation provider: {$given}" );
		}

		if ( ! ProviderChoice::allowed( $id ) ) {
			self::refuse( 'provider_not_allowed', 'Only an administrator can choose a provider other than the one selected in the settings.' );
		}

		try {
			( new TranslationService( $plugin->settings(), $plugin->cache() ) )->get_provider( $id );
		} catch ( \RuntimeException $e ) {
			self::refuse( 'machine_translation_no_provider', $e->getMessage() );
		}

		return $id;
	}

	/**
	 * The estimate as text.
	 *
	 * @param array{domain: string, languages: list<string>, strings: int, translations: int, characters: int, strings_per_run: int, monthly_limit: int|null, monthly_used: int|null, monthly_remaining: int|null} $figures Figures.
	 * @return void
	 */
	private static function print_estimate( array $figures ): void {
		\WP_CLI::log( self::text( sprintf( 'Translate the strings of "%s" to %s: estimate', $figures['domain'], implode( ', ', $figures['languages'] ) ) ) );
		\WP_CLI::log( self::text( sprintf( '  Strings: %s.', number_format_i18n( $figures['strings'] ) ) ) );
		\WP_CLI::log( self::text( sprintf( '  Translations in this run: %s.', number_format_i18n( $figures['translations'] ) ) ) );
		\WP_CLI::log( self::text( sprintf( '  Characters sent to machine translation: about %s.', number_format_i18n( $figures['characters'] ) ) ) );

		if ( null !== $figures['monthly_limit'] ) {
			\WP_CLI::log( self::text( sprintf( '  Monthly limit: %s of %s characters used.', number_format_i18n( (int) $figures['monthly_used'] ), number_format_i18n( $figures['monthly_limit'] ) ) ) );
		}

		if ( $figures['strings'] >= $figures['strings_per_run'] ) {
			\WP_CLI::log( self::text( sprintf( '  One run translates at most %s strings; run it again to continue.', number_format_i18n( $figures['strings_per_run'] ) ) ) );
		}
	}

	/**
	 * Queue the run through the limits of every dispatch and, unless --async, run it here (CliLane, as `jobs run`).
	 *
	 * @param BulkStringTranslateJob $job   Job.
	 * @param array<string, mixed>   $args  Job arguments.
	 * @param bool                   $async Leave it to the background workers.
	 * @return void
	 */
	private static function dispatch( BulkStringTranslateJob $job, array $args, bool $async ): void {
		$r      = Dispatcher::dispatch( $job, $args, true );
		$job_id = Scalar::str( $r['job_id'] ?? '' );

		if ( 'async' !== $r['mode'] || '' === $job_id ) {
			$error = Scalar::str( $r['error'] ?? '' );
			\WP_CLI::error( self::text( '' !== $error ? $error : 'The run could not be queued.' ) );
			return;
		}

		$joined = ! empty( $r['duplicate'] ) ? ' (the same run was already queued; this joins it)' : '';

		if ( $async ) {
			\WP_CLI::success( "Queued as job {$job_id}{$joined}. Follow it with: " . self::follow_up( 'get', $job_id ) );
			return;
		}

		$cancel = 'To cancel it: ' . self::follow_up( 'cancel', $job_id );

		\WP_CLI::log( "Running job {$job_id}{$joined} here. Ctrl+C does not cancel it: it goes on in the background. {$cancel}" );

		[ $completed, $message ] = CliLane::run(
			$job_id,
			static function ( string $line ): void {
				\WP_CLI::log( $line );
			},
			false
		);

		$state  = JobState::read( $job_id );
		$result = is_array( $state['result'] ?? null ) ? $state['result'] : [];
		$count  = static fn ( string $key ): int => Scalar::int( $result[ $key ] ?? 0 );
		$reason = Scalar::str( $result['first_error'] ?? '' );
		$ended  = is_array( $state ) && JobState::is_terminal( Scalar::str( $state['status'] ?? '' ) );

		// The counts say whether everything was done: without them the end is not known to be a success.
		if ( $completed && ( ! $ended || ! isset( $result['translated'] ) ) ) {
			\WP_CLI::error( "Job {$job_id} ended, but its result could not be read. See it with: " . self::follow_up( 'get', $job_id ) );
		}

		// A job that has not ended (paused queue, another worker) still holds the counts of its last stop.
		if ( is_array( $state ) && ! $ended ) {
			\WP_CLI::log( "Job {$job_id} is still stored and runs in the background, or when the queue is unpaused. {$cancel}" );
		} elseif ( isset( $result['translated'] ) ) {
			\WP_CLI::log( sprintf( '  %d translated, %d skipped, %d failed.', $count( 'translated' ), $count( 'skipped' ), $count( 'failed' ) ) );
		}

		if ( ! $completed ) {
			\WP_CLI::error( self::text( $message ) );
		}

		if ( '' !== $reason && ( $count( 'failed' ) > 0 || 0 === $count( 'translated' ) ) ) {
			\WP_CLI::log( '  ' . ( $count( 'failed' ) > 0 ? 'First error: ' : '' ) . self::text( $reason ) );
		}

		if ( $count( 'capped' ) > 0 ) {
			\WP_CLI::log( sprintf( '  Still missing a translation: %d. Run it again to continue.', $count( 'capped' ) ) );
		}

		if ( $count( 'failed' ) > 0 ) {
			\WP_CLI::warning( "Job {$job_id} finished, but not everything was done." );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $message );
	}

	/**
	 * A `jobs` command for a job; on a multisite with the site it runs on.
	 *
	 * @param string $action get or cancel.
	 * @param string $job_id Job id.
	 * @return string
	 */
	private static function follow_up( string $action, string $job_id ): string {
		$site = is_multisite() ? get_site() : null;

		return "wp perflocale jobs {$action} {$job_id}" . ( null === $site ? '' : ' --url=' . escapeshellarg( $site->domain . $site->path ) );
	}

	/**
	 * Refuse the run: an error, or with --format=json the same text in the JSON object (exit code 1).
	 *
	 * @param string               $code    Stable code (documented in the command's help).
	 * @param string               $text    Text.
	 * @param array<string, mixed> $figures The estimate's figures, when counted.
	 * @return never
	 */
	private static function refuse( string $code, string $text, array $figures = [] ): never {
		if ( self::$json ) {
			\WP_CLI::line( (string) wp_json_encode( self::json_fields( $code, self::text( $text ), $figures ) ) );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::error( self::text( $text ) );
		exit( 1 );
	}

	/**
	 * The JSON object: null for every figure that was not counted, never a 0.
	 *
	 * @param string               $code    Refusal code, '' for none.
	 * @param string               $text    Refusal text, '' for none.
	 * @param array<string, mixed> $figures Figures.
	 * @return array<string, mixed>
	 */
	private static function json_fields( string $code, string $text, array $figures ): array {
		return [
			'can_start'    => '' === $code,
			'refusal_code' => $code,
			'refusal_text' => $text,
		] + $figures + array_fill_keys( self::ESTIMATE_FIELDS, null ) + [ 'warnings' => [] ];
	}

	/**
	 * Screen text as terminal text.
	 *
	 * @param string $text Text (may hold entities).
	 * @return string
	 */
	private static function text( string $text ): string {
		return wp_specialchars_decode( str_replace( '&nbsp;', ' ', $text ), ENT_QUOTES );
	}
}
