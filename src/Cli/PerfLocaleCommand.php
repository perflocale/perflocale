<?php
/**
 * WP-CLI commands for PerfLocale.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Repository\TranslationLinkRepository;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\SourceType;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Plugin;
use PerfLocale\Strings\StringScanner;
use PerfLocale\Translation\PostTranslationManager;
use PerfLocale\Translation\TermTranslationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PerfLocale multilingual plugin commands.
 *
 * ## EXAMPLES
 *
 * # List all languages
 * wp perflocale languages list
 *
 * # Translate a post (single or bulk)
 * wp perflocale translate 42 --to=fr
 * wp perflocale translate --all --to=de --post-type=post --skip-existing
 *
 * # Manage translations
 * wp perflocale translations list 42
 * wp perflocale translations set-language 42 --lang=en
 *
 * # Scan for translatable strings
 * wp perflocale strings scan
 *
 * # Slug management
 * wp perflocale slugs backfill
 *
 * # Health check
 * wp perflocale health-check
 *
 * # Flush caches
 * wp perflocale cache flush
 *
 * # Content ReSync: estimate, run, then decide on held updates
 * wp perflocale resync --outdated --dry-run --user=1
 * wp perflocale review list --user=1
 */
final class PerfLocaleCommand {

	/**
	 * Rows a diagnostic command's table holds at once while printing.
	 */
	private const PRINT_PAGE = 500;

	/**
	 * @var Plugin
	 */
	private readonly Plugin $plugin;

	/**
	 * For health-check --fix: the reference tables that were empty (true) or unreadable (null) before any repair ran.
	 *
	 * @var array<string, bool|null>
	 */
	private static array $empty_at_start = [];

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin container.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'perflocale', $this );
		}
	}

	// No register_hooks(): WP-CLI exposes every public method as a subcommand, and the container's duck typing skips
	// a class without it.

	// =========================================================================
	// Languages
	// =========================================================================

	/**
	 * Manage languages.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand to run.
	 * ---
	 * options:
	 *   - list
	 *   - add
	 *   - delete
	 * ---
	 *
	 * [<locale_or_slug>]
	 * : Locale (for add, e.g. en_US) or slug (for delete, e.g. bg). Ignored by list.
	 *
	 * [--default]
	 * : When adding, mark the new language as default.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt when deleting.
	 *
	 * [--format=<format>]
	 * : Output format for `list`. Accepted: table, json, csv, yaml, count, ids.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale languages list
	 *     wp perflocale languages list --format=json
	 *     wp perflocale languages add en_US
	 *     wp perflocale languages add de_DE --default
	 *     wp perflocale languages delete bg
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function languages( array $args, array $assoc_args ): void {
		$subcommand = $args[0] ?? 'list';

		switch ( $subcommand ) {
			case 'list':
				$this->languages_list( $assoc_args );
				break;

			case 'add':
				$this->languages_add( $args[1] ?? '', $assoc_args );
				break;

			case 'delete':
				$this->languages_delete( $args[1] ?? '', $assoc_args );
				break;

			default:
				\WP_CLI::error( "Unknown subcommand: {$subcommand}. Available: list, add, delete" );
		}
	}

	/**
	 * List languages.
	 *
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	private function languages_list( array $assoc_args ): void {
		$cache = $this->plugin->get( 'cache' );
		$repo  = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$langs = $repo->find_all();

		$items = array_map(
			fn( $l ) => [
				'ID'        => $l->id,
				'Slug'      => $l->slug,
				'Locale'    => $l->locale,
				'Name'      => $l->name,
				'Default'   => $l->is_default ? 'Yes' : 'No',
				'Active'    => $l->is_active ? 'Yes' : 'No',
				'Direction' => $l->text_direction,
			],
			$langs
		);

		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			// format_items() cannot render 'ids' from associative rows: emit the ID column, so `--format=ids` stays scriptable.
			\WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'ID' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $items, [ 'ID', 'Slug', 'Locale', 'Name', 'Default', 'Active', 'Direction' ] );
	}

	/**
	 * Add a language.
	 *
	 * @param string                $locale Locale code.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	private function languages_add( string $locale, array $assoc_args ): void {
		if ( $locale === '' ) {
			\WP_CLI::error( 'Locale is required. Usage: wp perflocale languages add en_US' );
		}

		// Recognised locale shapes only (2-3 letter tag, optional _XX region or _Variant), so typos are not inserted.
		if ( ! \PerfLocale\Database\Repository\LanguageWrites::locale_ok( $locale ) ) {
			\WP_CLI::error( "Invalid locale format: {$locale}. Expected something like en_US, fr_FR, or de_DE_formal." );
		}

		$cache = $this->plugin->get( 'cache' );
		$repo  = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );

		$existing = $repo->find_by_locale( $locale );

		if ( $existing ) {
			\WP_CLI::error( "Language with locale {$locale} already exists." );
		}

		// Display data from the bundled language table, as the admin quick-select: the native name for the public switcher
		// and the regional slug (en_GB => 'en-gb') instead of a two-letter collision.
		$preset = null;
		if ( defined( 'PERFLOCALE_DIR' ) && file_exists( PERFLOCALE_DIR . 'data/languages.php' ) ) {
			foreach ( (array) require PERFLOCALE_DIR . 'data/languages.php' as $candidate ) {
				if ( is_array( $candidate ) && strcasecmp( (string) ( $candidate['locale'] ?? '' ), $locale ) === 0 ) {
					$preset = $candidate;
					break;
				}
			}
		}

		// The slug through LanguageSlugInput, as the Languages screen: the bundled language's, else language-region.
		$slug      = \PerfLocale\Database\Repository\LanguageSlugInput::from_locale( $locale );
		$direction = (string) ( $preset['text_direction'] ?? \PerfLocale\Helper::default_text_direction( $locale ) );

		$labels = [
			'name'        => (string) ( $preset['name'] ?? $locale ),
			'native_name' => (string) ( $preset['native_name'] ?? $locale ),
			// The bundled flag, else none: Helper::get_flag_emoji() shows the locale's region ("sv" is not El Salvador).
			'flag'        => (string) ( $preset['flag'] ?? '' ),
		];
		$long   = \PerfLocale\Database\Repository\LanguageWrites::too_long( $labels );

		// A label over its column is refused at the one error call below, before any query.
		$refused = '' !== $long ? \PerfLocale\Database\Repository\LanguageWrites::too_long_notice( $long ) : '';

		if ( '' === $refused ) {
			require_once dirname( __DIR__ ) . '/Translation/LanguageCodeSlugs.php';

			// No slug derives, a code another language has or WordPress reserves, a page, post or term, or a root post.
			[ $kind, $clash ] = '' !== $slug && $repo instanceof \PerfLocale\Database\Repository\LanguageRepository ? \PerfLocale\Database\Repository\LanguageSlugInput::clash( $slug, 0, $repo ) : [ '', '' ];
			$refused          = '' === $slug
				? "No language slug derives from {$locale}. Add this language on the Languages screen, where the slug can be typed."
				: ( '' !== $clash ? $clash . ( 'lookup' === $kind ? '' : ' Add this language on the Languages screen to choose another slug.' ) : \PerfLocale\Translation\LanguageCodeSlugs::clash( \PerfLocale\Translation\LanguageCodeSlugs::paths( $slug, $locale, \PerfLocale\Plugin::get_instance()->settings() ), \PerfLocale\Plugin::get_instance()->settings() )[1] );
		}

		if ( '' !== $refused ) {
			\WP_CLI::error( $refused );
		}

		$id = $repo->insert(
			$labels + [
				'slug'           => $slug,
				'locale'         => $locale,
				// Inserted non-default and promoted by set_default() below, which demotes the old default in one transaction.
				'is_default'     => 0,
				'is_active'      => 1,
				'text_direction' => $direction,
			]
		);

		if ( $id === false ) {
			\WP_CLI::error( 'add_unknown' === \PerfLocale\Database\Repository\LanguageWrites::refused() ? \PerfLocale\Database\Repository\LanguageWrites::refusal( 'add_unknown', $slug ) : 'Failed to add language.' );
		}

		if ( isset( $assoc_args['default'] ) ) {
			$repo->set_default( (int) $id );
		}

		\WP_CLI::success( "Language {$locale} added with ID {$id} (direction: {$direction})." );
	}

	/**
	 * Delete a language after the safety checks.
	 *
	 * @param string                $slug Language slug.
	 * @param array<string, string> $assoc_args Passed through so `--yes` reaches WP_CLI::confirm().
	 * @return void
	 */
	private function languages_delete( string $slug, array $assoc_args = [] ): void {
		if ( $slug === '' ) {
			\WP_CLI::error( 'Slug is required. Usage: wp perflocale languages delete bg' );
		}

		$cache = $this->plugin->get( 'cache' );
		$repo  = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$lang  = $repo->find_by_slug( $slug );

		// An old slug from a rename (`delete en` after `en` became `en-us`) names the new one, as the router's cookie fallback.
		if ( ! $lang ) {
			$redirects = LanguageRepository::get_slug_redirects();

			if ( isset( $redirects[ $slug ] ) ) {
				$resolved = (string) $redirects[ $slug ];
				$lang     = $repo->find_by_slug( $resolved );

				if ( $lang ) {
					\WP_CLI::warning(
						"Slug '{$slug}' was renamed to '{$resolved}'. " .
						"Operating on '{$resolved}' instead. " .
						'Update your scripts to use the new slug.'
					);
				}
			}
		}

		if ( ! $lang ) {
			\WP_CLI::error( "Language '{$slug}' not found." );
		}

		if ( (int) $lang->is_default === 1 ) {
			\WP_CLI::error( 'Cannot delete the default language.' );
		}

		// A language with posts is refused (LanguageRepository::delete_blockers()), before the confirmation prompt.
		$blockers = $repo instanceof LanguageRepository ? $repo->delete_blockers( (int) $lang->id ) : null;

		if ( null === $blockers ) {
			\WP_CLI::error( "Could not check the content of language '{$slug}'; nothing was changed." );
			return;
		}

		if ( $blockers['posts'] !== [] ) {
			\WP_CLI::error(
				"Language '{$slug}' still has content (" . \PerfLocale\Helper::post_type_counts_summary( $blockers['posts'] ) . '). ' .
				'Move those posts to the Trash first, or deactivate the language instead ' .
				'(Languages screen, or REST PATCH is_active=false): an inactive language keeps its translations linked.'
			);
		}

		if ( $blockers['terms'] > 0 || $blockers['attachments'] > 0 || $blockers['templates'] > 0 ) {
			\WP_CLI::warning( "{$blockers['terms']} term(s), {$blockers['attachments']} media item(s) and {$blockers['templates']} block theme template(s) or template part(s) use this language. They will be unlinked from their translations." );
		}

		\WP_CLI::confirm( "Delete language '{$slug}' ({$lang->name})?", $assoc_args );

		// delete() returns false after its ROLLBACK (the language and its rows are still there), or when not confirmed.
		if ( ! $repo->delete( (int) $lang->id ) ) {
			$why = \PerfLocale\Database\Repository\LanguageWrites::refused();
			\WP_CLI::error( in_array( $why, [ 'delete_data', 'delete_unknown' ], true ) ? \PerfLocale\Database\Repository\LanguageWrites::refusal( $why ) : 'The language could not be deleted; nothing was changed.' );
		}

		\WP_CLI::success( "Language '{$slug}' deleted." );
	}

	// =========================================================================
	// Translate (single + bulk)
	// =========================================================================

	/**
	 * The send trigger of `translate`: posts named by id (positional or --post-ids) are cli_ids, an --all run cli_all.
	 *
	 * @param array<int|string, mixed> $args       Positional arguments.
	 * @param array<string, mixed>     $assoc_args Flags.
	 * @return string
	 */
	private static function translate_trigger( array $args, array $assoc_args ): string {
		return ! empty( $args[0] ) || isset( $assoc_args['post-ids'] ) ? 'cli_ids' : 'cli_all';
	}

	/**
	 * Translate posts using machine translation.
	 *
	 * ## OPTIONS
	 *
	 * [<post_id>]
	 * : Single post ID to translate: a source post. A translation's id is refused with its source's id.
	 *
	 * --to=<lang>
	 * : Target language slug.
	 *
	 * [--provider=<provider>]
	 * : Translation provider (deepl, google, microsoft, libretranslate). With --async only the one selected in the settings.
	 *
	 * [--post-type=<type>]
	 * : Post type for bulk translation. Default: post.
	 *
	 * [--all]
	 * : Translate all published posts of the given post type that are in the
	 * default language or have no language yet.
	 *
	 * [--post-ids=<ids>]
	 * : Comma-separated list of post IDs.
	 *
	 * [--skip-existing]
	 * : Skip posts that already have a translation in the target language. Without it, an existing translation is
	 *   translated again from its source and overwritten in place (same post ID), unless it has edits made after its
	 *   last machine translation (or no record of one): then it is kept and named.
	 *
	 * [--include-edited]
	 * : Also replace existing translations that have edits made after their last machine translation. Not with --async.
	 *
	 * [--dry-run]
	 * : Estimate characters/cost for the selection, counting the translations the run would create, those it would
	 *   translate again and those it would keep for their edits; nothing is translated.
	 *
	 * [--async]
	 * : Only with --all: dispatch the chunked background chain instead of
	 * looping in-process. Track it under PerfLocale → Jobs.
	 *
	 * [--include-meta]
	 * : Also machine-translate registered meta fields (SEO titles etc.).
	 *
	 * [--meta-only]
	 * : Existing translations only: machine-translate the registered meta fields that still hold the source's value, or
	 *   that PerfLocale filled and whose source changed since. A field a person edited or emptied is left, and so are
	 *   titles, content and excerpts; posts without a translation are skipped. With --dry-run it lists the fields.
	 *
	 * [--refresh-meta=<keys>]
	 * : Like --meta-only, and also translate these meta fields (comma-separated keys) when they differ from the source
	 *   and PerfLocale has no record of filling them (fields filled before version 1.0.8.3). Run it with --dry-run first.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale translate 42 --to=fr
	 * wp perflocale translate --all --to=de --meta-only
	 * wp perflocale translate --all --to=de --refresh-meta=rank_math_title,rank_math_description --dry-run
	 * wp perflocale translate --all --to=de --post-type=post --skip-existing
	 * wp perflocale translate --post-ids=1,2,3 --to=fr
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function translate( array $args, array $assoc_args ): void {
		$target_lang = $assoc_args['to'] ?? '';
		$provider    = $assoc_args['provider'] ?? '';

		// --meta-only (and --refresh-meta, which implies it) takes none of the flags that create, skip or dispatch.
		$refresh   = isset( $assoc_args['refresh-meta'] ) ? self::meta_key_list( (string) $assoc_args['refresh-meta'] ) : [];
		$meta_only = isset( $assoc_args['meta-only'] ) || isset( $assoc_args['refresh-meta'] );
		$meta_flag = isset( $assoc_args['refresh-meta'] ) ? '--refresh-meta' : '--meta-only';
		$refusal   = '' === $target_lang ? 'Target language is required: --to=<lang>' : '';

		if ( '' === $refusal && isset( $assoc_args['refresh-meta'] ) && [] === $refresh ) {
			$refusal = '--refresh-meta needs one or more meta keys, for example --refresh-meta=rank_math_title,rank_math_description.';
		}

		foreach ( $meta_only && '' === $refusal ? [ 'include-meta', 'skip-existing', 'async', 'include-edited' ] : [] as $flag ) {
			$refusal = '' === $refusal && isset( $assoc_args[ $flag ] ) ? "{$meta_flag} cannot be combined with --{$flag}." : $refusal;
		}

		if ( '' !== $refusal ) {
			\WP_CLI::error( $refusal );
		}

		$settings = $this->plugin->get( 'settings' );
		$cache    = $this->plugin->get( 'cache' );

		if ( ! $settings->mt_enabled() ) {
			\WP_CLI::error( 'Machine translation is not enabled. Enable it in Settings → Integrations → Machine Translation.' );
		}

		// --async exists only with --all; running in the foreground otherwise would do the opposite of what was asked.
		if ( isset( $assoc_args['async'] ) && ! isset( $assoc_args['all'] ) ) {
			\WP_CLI::error( '--async works only with --all. Run the command without --async to translate these posts now.' );
		}

		// The background chain skips every existing translation, so it has nothing to replace.
		if ( isset( $assoc_args['async'], $assoc_args['include-edited'] ) ) {
			\WP_CLI::error( '--include-edited cannot be combined with --async: a background run never replaces an existing translation. Run it without --async.' );
		}

		// The background chain sends through the provider of the settings; asked before the estimate, which prices the named one.
		if ( isset( $assoc_args['async'] ) && ! in_array( sanitize_key( $provider ), [ '', $this->plugin->settings()->get_mt_provider() ], true ) ) {
			\WP_CLI::error( '--provider cannot be combined with --async: a background run uses the provider selected in the settings. Run it without --async.' );
		}

		$include_meta = isset( $assoc_args['include-meta'] );

		// --dry-run: an estimate only, nothing dispatched or spent (a meta dry run lists its fields in the loop below).
		if ( isset( $assoc_args['dry-run'] ) && ! $meta_only ) {
			$this->translate_dry_run( $args, $assoc_args, $target_lang, $settings );
			return;
		}

		// --async --all: the SiteTranslateJob chain instead of an in-process loop (any size, survives disconnects).
		if ( isset( $assoc_args['async'] ) && isset( $assoc_args['all'] ) ) {
			$lang_repo = $this->plugin->get( 'lang_repo' );
			$lang      = $lang_repo->find_by_slug( sanitize_key( $target_lang ) );

			if ( ! $lang ) {
				\WP_CLI::error( "Unknown target language: {$target_lang}" );
			}

			$outcome = \PerfLocale\Background\Dispatcher::dispatch(
				new \PerfLocale\Background\Jobs\SiteTranslateJob(),
				[
					'post_types'      => [ sanitize_key( $assoc_args['post-type'] ?? 'post' ) ],
					'target_lang_ids' => [ (int) $lang->id ],
					'include_meta'    => isset( $assoc_args['include-meta'] ),
					'after_id'        => 0,
					'trigger'         => 'cli_all',
				]
			);

			if ( 'denied' === $outcome['mode'] || 'error' === $outcome['mode'] ) {
				\WP_CLI::error( (string) ( $outcome['error'] ?? 'Dispatch failed.' ) );
			}

			\WP_CLI::success( sprintf( 'Site-wide translation chain started (job %s). Track it under PerfLocale → Jobs or `wp perflocale jobs list`.', (string) ( $outcome['job_id'] ?? 'inline' ) ) );
			return;
		}

		// One post (--meta-only takes the bulk path below).
		if ( ! empty( $args[0] ) && ! $meta_only ) {
			$this->translate_single( absint( $args[0] ), $target_lang, $provider, $settings, $cache, $include_meta, isset( $assoc_args['skip-existing'] ), isset( $assoc_args['include-edited'] ) );
			return;
		}

		// Bulk mode: pages of at most 500 ids, so memory and the cache prime stay at one page.
		$pages = [];
		$total = 0;

		if ( ! empty( $args[0] ) ) {
			$pages = [ [ absint( $args[0] ) ] ];
			$total = 1;
		} elseif ( isset( $assoc_args['post-ids'] ) ) {
			$pages = array_chunk( self::post_id_list( (string) $assoc_args['post-ids'] ), 500 );
			$total = array_sum( array_map( 'count', $pages ) );
		} elseif ( isset( $assoc_args['all'] ) ) {
			$types = (string) ( $assoc_args['post-type'] ?? 'post' );
			$types = 'any' === $types ? array_values( get_post_types( [ 'exclude_from_search' => false ] ) ) : [ $types ];
			$last  = $this->last_published_id( $types );

			// Counted first for the progress bar; ids published after the start are not translated.
			try {
				foreach ( $this->default_language_pages( $types, $last ) as $page ) {
					$total += count( $page );
				}
			} catch ( \UnexpectedValueException $e ) {
				\WP_CLI::error( 'The list of posts to translate could not be read (database error), so nothing was translated. Run the command again.' );
			}

			$pages = $this->default_language_pages( $types, $last );
		}

		if ( 0 === $total ) {
			\WP_CLI::error( 'No posts to translate. Use <post_id>, --post-ids=1,2,3, or --all --post-type=post.' );
		}

		wp_raise_memory_limit( 'admin' );

		// The trigger: posts named on the command line, or every post of the type.
		$skip_existing = isset( $assoc_args['skip-existing'] );
		$edited        = isset( $assoc_args['include-edited'] );
		$trigger       = self::translate_trigger( $args, $assoc_args );
		$manager       = new PostTranslationManager( $cache, $settings );
		$service       = new TranslationService( $settings, $cache );
		$meta          = $meta_only ? new \PerfLocale\MachineTranslation\MetaTranslator( \PerfLocale\Plugin::get_instance()->settings(), $service ) : null;
		$meta_target   = 0;
		$meta_source   = '';
		$meta_dry      = $meta_only && isset( $assoc_args['dry-run'] );
		$planned       = 0;
		$planned_chars = 0;
		$no_record     = 0;
		$kept_edits    = 0;
		$progress      = \WP_CLI\Utils\make_progress_bar( "Translating to {$target_lang}", $total );
		$translated    = 0;
		$warned        = 0;
		$skipped       = 0;
		$failed        = 0;
		$not_source    = 0;
		$named         = ! empty( $args[0] ) || isset( $assoc_args['post-ids'] );

		// Each page's translation links are primed in one SELECT before its posts.
		$repo = \PerfLocale\Plugin::get_instance()->get( 'group_repo' );

		// A SIGINT trap: Ctrl-C finishes the current post (no torn writes) and prints the partial summary. Without pcntl
		// Ctrl-C still ends the process, without the summary.
		$interrupted = false;

		// A translation written for a language deleted or deactivated meanwhile is removed and counted failed: checkpoint
		// before each translated post, settled every SETTLE_EVERY posts and at the end, each removal reported.
		$guard       = new \PerfLocale\MachineTranslation\TargetLanguageGuard();
		$lang_repo   = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$target_id   = $lang_repo instanceof \PerfLocale\Database\Repository\LanguageRepository ? \PerfLocale\MachineTranslation\TargetLanguageGuard::id_of( $lang_repo->find_by_slug( $target_lang ) ) : 0;
		$target_gone = false;
		$seen        = 0;
		$report      = static function ( string $line ): void {
			\WP_CLI::warning( $line );
		};
		$guard_count = static function () use ( $guard, &$translated, &$failed, $report ): void {
			foreach ( array_keys( $guard->settle() ) as $removed_id ) {
				--$translated;
				++$failed;
				$report( "Translation {$removed_id}: " . \PerfLocale\MachineTranslation\TargetLanguageGuard::reason() );
			}
		};
		$gone        = static function ( int $pid ) use ( &$failed, $report ): void {
			++$failed;
			$report( "Post {$pid}: " . \PerfLocale\MachineTranslation\TargetLanguageGuard::gone_reason() );
		};

		if ( function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal' ) ) {
			pcntl_async_signals( true );
			pcntl_signal(
				SIGINT,
				static function () use ( &$interrupted ): void {
					$interrupted = true;
				}
			);
		}

		// --all reads its list page by page: a page that cannot be read stops the run (no guessed sources).
		$unread    = false;
		$last_seen = 0;
		$no_credit = '';

		foreach ( self::pages_until_unread( $pages, $unread ) as $page ) {
			$repo->prime_translations( \PerfLocale\Enum\ObjectType::Post, $page );

			// Named posts may be translations (--all reads sources only): never translate from one.
			$refusal = $named ? $this->not_a_source( $page ) : [];

			foreach ( $page as $pid ) {
				if ( $interrupted ) {
					break 2;
				}

				$last_seen = $pid;
				$refused   = null === $refusal || isset( $refusal[ $pid ] );

				if ( $seen > 0 && 0 === $seen % \PerfLocale\MachineTranslation\TargetLanguageGuard::SETTLE_EVERY ) {
					$guard_count();
				}

				++$seen;

				if ( $target_gone && ! $refused ) {
					$gone( $pid );
					continue;
				}

				// Before the checkpoint, so a skipped post costs no query; by language id, which a code change keeps.
				$skip = $refused || ( $skip_existing && ( $target_id > 0 ? $manager->has_translation_in( $pid, $target_id ) : $manager->get_translation_id( $pid, $target_lang ) !== null ) );

				// A password-protected post: the trigger's policy (may_send_post()).
				if ( ! $skip ) {
					$source = get_post( $pid );
					$skip   = $source instanceof \WP_Post && ! TranslationService::may_send_post( $source, $trigger );
				}

				// Before every post that is translated.
				if ( ! $skip && $target_id > 0 && $guard->checkpoint() ) {
					$guard_count();

					$fresh = $guard->live_target( $target_id );

					if ( null === $fresh ) {
						$target_gone = true;
						$gone( $pid );
						continue;
					}

					$target_lang = \PerfLocale\MachineTranslation\TargetLanguageGuard::slug_of( $fresh );

					// The language may have a new code: look the translation up under it.
					$skip = $skip_existing && $manager->get_translation_id( $pid, $target_lang ) !== null;
				}

				// --meta-only: an existing translation of a post in another language, else skipped.
				if ( ! $skip && null !== $meta ) {
					$meta_target = (int) $manager->get_translation_id( $pid, $target_lang );
					$language    = $manager->detect_post_language( $pid );
					$meta_source = is_object( $language ) && isset( $language->slug ) && is_string( $language->slug ) ? $language->slug : '';
					$skip        = $meta_target <= 0 || $meta_target === $pid || '' === $meta_source || $meta_source === $target_lang;
				}

				if ( $skip ) {
					if ( ! $refused ) {
						++$skipped;
					} elseif ( null === $refusal ) {
						\WP_CLI::warning( "Post {$pid}: its translations could not be read, so nothing was translated." );
						++$failed;
					} else {
						\WP_CLI::warning( $refusal[ $pid ] );
						++$not_source;
					}

					$progress->tick();
					continue;
				}

				// A meta dry run lists what the run would send; nothing is sent or written.
				if ( $meta_dry && null !== $meta ) {
					$plan = $meta->plan_post_meta( $pid, $meta_target, $target_lang, true, $refresh );

					if ( null === $plan ) {
						\WP_CLI::warning( "Post {$pid}: the fields of its translation could not be read, so nothing was listed." );
						++$failed;
					} else {
						foreach ( $plan['send'] as $key => $chars ) {
							\WP_CLI::log( sprintf( 'Translation %d of post %d (%s): %s, %d characters', $meta_target, $pid, $target_lang, (string) $key, $chars ) );
							$planned_chars += $chars;
						}

						$planned    += count( $plan['send'] );
						$no_record  += count( $plan['no_record'] );
						$kept_edits += count( $plan['edited'] );
						$translated += [] === $plan['send'] ? 0 : 1;
						$skipped    += [] === $plan['send'] ? 1 : 0;
					}

					$progress->tick();
					continue;
				}

				try {
					$inserted = false;
					$close    = \PerfLocale\MachineTranslation\SendGate::open( \PerfLocale\MachineTranslation\SendOrigin::post( $pid, $trigger ) );

					try {
						$fields = null === $meta ? null : $meta->translate_post_meta( $pid, $meta_target, $meta_source, $target_lang, $provider, true, $refresh );
						$result = null === $fields ? $service->translate_post( $pid, $target_lang, $provider, false, TranslationService::include_meta( $include_meta, 'cli', $pid, $target_lang ), $inserted, include_edited: $edited ) : [ 'warnings' => $fields['errors'] ];
					} finally {
						$close();
					}

					$counts      = $fields ?? ( is_array( $result['meta'] ?? null ) ? $result['meta'] : [] );
					$no_record  += \PerfLocale\Util\Scalar::int( $counts['no_record'] ?? 0 );
					$kept_edits += \PerfLocale\Util\Scalar::int( $counts['edited'] ?? 0 );

					// --meta-only: a translation with nothing left to translate counts as skipped.
					if ( null !== $fields && 0 === $fields['translated'] + $fields['failed'] ) {
						++$skipped;
					} else {
						++$translated;
					}

					// Only a translation this run inserted: an updated one existed before and is never removed.
					if ( $inserted && $target_id > 0 && isset( $result['post_id'] ) && is_numeric( $result['post_id'] ) ) {
						$guard->written( (int) $result['post_id'], $target_id );
					}

					foreach ( (array) ( $result['warnings'] ?? [] ) as $warning ) {
						if ( is_string( $warning ) ) {
							\WP_CLI::warning( "Post {$pid}: " . $warning );
						}
					}

					$warned += empty( $result['warnings'] ) ? 0 : 1;
				} catch ( \Throwable $e ) {
					$kept = $e instanceof \PerfLocale\MachineTranslation\NotSavedException && TranslationService::KEPT_EDITED === $e->getCode();

					\WP_CLI::warning( $kept ? self::edited_line( $pid, $target_lang, $manager ) : "Post {$pid}: " . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );

					// Withheld by the send rule (protected or unreadable since its check) or kept for its edits: skipped, not failed.
					if ( TranslationService::WITHHELD === $e->getCode() || $kept ) {
						++$skipped;
					} else {
						++$failed;
					}

					// No credit or no provider: every later post would fail the same way.
					$stop = \PerfLocale\MachineTranslation\AbstractProvider::stop_reason( $e );

					if ( 'no_provider' === $stop ) {
						$no_credit = 'No AI provider is connected, so the run stopped. Connect one under Settings → Connectors. ';
						break 2;
					}

					if ( 'quota' === $stop ) {
						$no_credit = 456 === $e->getCode()
							? 'The provider quota for this period is used up, so the run stopped. Change the plan with the provider or wait for the next period. '
							: 'The provider account has no credit left, so the run stopped. Add credit or check billing with the provider. ';
						break 2;
					}
				}

				$progress->tick();
			}

			CacheManager::release_runtime_posts( $page );
		}

		$guard_count();
		$progress->finish();

		self::log_kept_fields( $no_record, $kept_edits );

		$list_unread = $last_seen > 0 ? "The list of posts to translate could not be read after post {$last_seen} (database error), so the run stopped. " : 'The list of posts to translate could not be read (database error), so the run stopped. ';

		if ( $meta_dry ) {
			// Posts not reached or not read: the cost shown is too low, so never a success (exit codes as the run).
			if ( $failed > 0 || $not_source > 0 || $unread || $interrupted ) {
				$why = $unread ? $list_unread : ( $interrupted ? 'Interrupted by SIGINT - ' : '' );

				\WP_CLI::warning( "{$why}Dry run incomplete - nothing was translated. Fields to translate: {$planned} ({$planned_chars} characters of source text), Failed: {$failed}" . ( $not_source > 0 ? ", Not a source: {$not_source}" : '' ) . '.' );
				\WP_CLI::halt( $interrupted && ! $unread ? 130 : 1 );
			}

			\WP_CLI::success( "Dry run complete - nothing was translated. Fields to translate: {$planned} ({$planned_chars} characters of source text)." );
			return;
		}

		// Non-zero exit after a failure or an interrupt (scripts read only the exit code), with the same summary either way;
		// --skip-existing skips are no failure.
		$summary = "Done. Translated: {$translated}" . ( $warned > 0 ? " (With warnings: {$warned})" : '' ) . ", Skipped: {$skipped}, Failed: {$failed}" . ( $not_source > 0 ? ", Not a source: {$not_source}" : '' ) . '.';

		if ( $unread ) {
			\WP_CLI::error( $list_unread . $summary . ' Run the command again with --skip-existing to continue.' );
		}

		if ( '' !== $no_credit ) {
			\WP_CLI::error( $no_credit . $summary . ' Run the command again with --skip-existing to continue.' );
		}

		if ( $interrupted ) {
			$remaining = $total - ( $translated + $skipped + $failed + $not_source );
			\WP_CLI::warning( 'Interrupted by SIGINT - ' . $summary . " Remaining: {$remaining}." );
			\WP_CLI::halt( 130 ); // 128 + SIGINT (2), the shell's Ctrl-C exit code.
		}

		if ( $failed > 0 || $not_source > 0 ) {
			\WP_CLI::warning( $summary );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $summary );
	}

	/**
	 * Translate a single post.
	 *
	 * @param int                  $post_id Post ID.
	 * @param string               $target_lang Target language.
	 * @param string               $provider Provider ID.
	 * @param \PerfLocale\Settings $settings Settings.
	 * @param CacheManager         $cache Cache.
	 * @return void
	 */
	/**
	 * The --refresh-meta list: trimmed, non-empty, unique meta keys.
	 *
	 * @param string $raw Comma-separated keys.
	 * @return list<string>
	 */
	private static function meta_key_list( string $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn( string $k ): bool => '' !== $k ) ) );
	}

	/**
	 * The --post-ids list: positive, unique, in the given order, so the estimate, the cap and the sends see one list.
	 *
	 * @param string $raw Comma-separated ids.
	 * @return list<int>
	 */
	private static function post_id_list( string $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ) );
	}

	/**
	 * `translate --dry-run`: estimate characters and cost of the selection without dispatching or spending.
	 *
	 * @param array<int, string>    $args        Positional args.
	 * @param array<string, mixed>  $assoc_args  Assoc args.
	 * @param string                $target_lang Target language slug.
	 * @param \PerfLocale\Settings $settings    Settings.
	 * @return void
	 */
	private function translate_dry_run( array $args, array $assoc_args, string $target_lang, \PerfLocale\Settings $settings ): void {
		$lang_repo = $this->plugin->get( 'lang_repo' );
		$lang      = $lang_repo->find_by_slug( sanitize_key( $target_lang ) );

		if ( ! $lang ) {
			\WP_CLI::error( "Unknown target language: {$target_lang}" );
		}

		$post_ids = [];

		if ( ! empty( $args[0] ) ) {
			$post_ids = [ absint( $args[0] ) ];
		} elseif ( isset( $assoc_args['post-ids'] ) ) {
			$post_ids = self::post_id_list( (string) $assoc_args['post-ids'] );
		} elseif ( isset( $assoc_args['all'] ) ) {
			global $wpdb;
			$post_type = sanitize_key( $assoc_args['post-type'] ?? 'post' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$post_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $post_type ) ) );
			$post_ids = $this->default_language_sources( $post_ids );

			if ( null === $post_ids ) {
				\WP_CLI::error( 'The list of posts to translate could not be read (database error). Run the command again.' );
				return;
			}
		}

		if ( $post_ids === [] ) {
			\WP_CLI::error( 'No posts selected. Use <post_id>, --post-ids=1,2,3, or --all --post-type=post.' );
		}

		// Named posts may be translations (--all reads sources only); the run refuses those.
		$named   = ! empty( $args[0] ) || isset( $assoc_args['post-ids'] );
		$refusal = $named ? $this->not_a_source( $post_ids ) : [];

		if ( null === $refusal ) {
			\WP_CLI::error( 'The translations of the selected posts could not be read, so nothing was estimated. Try again.' );
			return;
		}

		foreach ( $refusal as $line ) {
			\WP_CLI::warning( $line );
		}

		$trigger = $named ? 'cli_ids' : 'cli_all';
		// As the run, which sends through the named provider.
		$provider = sanitize_key( \PerfLocale\Util\Scalar::str( $assoc_args['provider'] ?? '' ) );
		$counts   = $this->dry_run_counts( array_values( array_diff( $post_ids, array_keys( $refusal ) ) ), (int) $lang->id, isset( $assoc_args['skip-existing'] ), isset( $assoc_args['include-meta'] ), $trigger, $settings, isset( $assoc_args['include-edited'] ), $provider );

		if ( null === $counts ) {
			\WP_CLI::error( 'The translations of the selected posts could not be read, so nothing was estimated. Try again.' );
			return;
		}

		$estimator = new \PerfLocale\MachineTranslation\CostEstimator( $settings, $provider );
		$estimate  = $estimator->summarize( $counts['chars'], $counts['create'] + $counts['update'], $counts['existing'] );

		\WP_CLI::log( sprintf( 'Items to translate:   %d', $counts['create'] + $counts['update'] ) );
		\WP_CLI::log( sprintf( '  New translations:   %d', $counts['create'] ) );
		\WP_CLI::log( sprintf( '  Translated again:   %d (existing translations overwritten in place; marked Outdated: %d)', $counts['update'], $counts['outdated'] ) );
		\WP_CLI::log( sprintf( 'Skipped (existing):   %d', $counts['existing'] ) );

		$other = [
			'Kept (edited):        %d (edits made after the last machine translation; --include-edited replaces them)' => $counts['kept'],
			'Not a source:         %d'            => count( $refusal ),
			'Password-protected:   %d (not sent)' => $counts['protected'],
			'Not found:            %d'            => $counts['missing'],
		];

		foreach ( $other as $format => $n ) {
			if ( $n > 0 ) {
				\WP_CLI::log( sprintf( $format, $n ) );
			}
		}

		\WP_CLI::log( sprintf( 'Estimated characters: %s%d', $counts['chars'] > 0 && $estimator->counts_calls() ? 'at least ' : '', $counts['chars'] ) );
		\WP_CLI::log( sprintf( 'Monthly usage:        %d / %s', (int) $estimate['monthly_used'], $estimate['monthly_limit'] === 0 ? 'unlimited' : (string) $estimate['monthly_limit'] ) );

		$notes = array_filter(
			[
				empty( $estimate['would_exceed'] ) ? '' : 'This run would exceed the monthly character limit.',
				\PerfLocale\MachineTranslation\CostEstimator::builder_note( $counts['layouts'] ),
			]
		);

		foreach ( $notes as $note ) {
			\WP_CLI::warning( $note );
		}

		\WP_CLI::success( 'Dry run complete - nothing was translated.' );
	}

	/**
	 * What the run would do with each source in one language, as `translate` decides it: an existing translation is
	 * translated again (skipped with --skip-existing, kept for its edits without --include-edited), a password-protected
	 * post is not sent. Null when a read failed.
	 *
	 * @param array<int, int>      $post_ids      Source ids.
	 * @param int                  $lang_id       Target language id.
	 * @param bool                 $skip_existing --skip-existing.
	 * @param bool                 $include_meta  --include-meta.
	 * @param string               $trigger       The run's trigger (cli_ids or cli_all).
	 * @param \PerfLocale\Settings $settings      Settings.
	 * @param bool                 $include_edited --include-edited.
	 * @param string               $provider      --provider ('' = the setting).
	 * @return array{create: int, update: int, outdated: int, existing: int, kept: int, protected: int, missing: int, chars: int, layouts: int}|null
	 */
	private function dry_run_counts( array $post_ids, int $lang_id, bool $skip_existing, bool $include_meta, string $trigger, \PerfLocale\Settings $settings, bool $include_edited = false, string $provider = '' ): ?array {
		global $wpdb;

		$out = [
			'create'    => 0,
			'update'    => 0,
			'outdated'  => 0,
			'existing'  => 0,
			'kept'      => 0,
			'protected' => 0,
			'missing'   => 0,
			'chars'     => 0,
			'layouts'   => 0,
		];

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$estimator = new \PerfLocale\MachineTranslation\CostEstimator( $settings, $provider );
		$links     = Schema::table( 'translation_links' );

		foreach ( array_chunk( array_values( array_unique( $post_ids ) ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- %d list built from array_fill; tables bound through %i.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT l1.object_id AS source_id, l2.object_id AS translation_id, l2.status FROM %i l1 INNER JOIN %i l2 ON l2.group_id = l1.group_id AND l2.language_id = %d WHERE l1.type = %s AND l1.object_id IN ({$in})",
					array_merge( [ $links, $links, $lang_id, 'post' ], $chunk )
				),
				ARRAY_A
			);
			// phpcs:enable

			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}

			$existing     = [];
			$translations = [];

			foreach ( $rows as $row ) {
				$existing[ \PerfLocale\Util\Scalar::int( $row['source_id'] ?? 0 ) ]     = \PerfLocale\Util\Scalar::str( $row['status'] ?? '' );
				$translations[ \PerfLocale\Util\Scalar::int( $row['source_id'] ?? 0 ) ] = \PerfLocale\Util\Scalar::int( $row['translation_id'] ?? 0 );
			}

			$chars = $estimator->chars_by_post( $chunk, $include_meta );

			if ( null === $chars ) {
				return null;
			}

			$builders = \PerfLocale\MachineTranslation\BuilderLayout::names_by_post( array_keys( $chars ) );

			_prime_post_caches( $chunk, false, false );

			foreach ( $chunk as $pid ) {
				$post = get_post( $pid );

				if ( ! $post instanceof \WP_Post || ! isset( $chars[ $pid ] ) ) {
					++$out['missing'];
					continue;
				}

				if ( $skip_existing && isset( $existing[ $pid ] ) ) {
					++$out['existing'];
					continue;
				}

				if ( ! TranslationService::may_send_post( $post, $trigger ) ) {
					++$out['protected'];
					continue;
				}

				// Kept as translate_post() keeps it; a failed read estimates nothing.
				$kept = isset( $existing[ $pid ] ) && ! $include_edited ? TranslationService::kept_for_edits( $pid, $translations[ $pid ] ) : '';

				if ( null === $kept ) {
					return null;
				}

				if ( '' !== $kept ) {
					++$out['kept'];
					continue;
				}

				if ( isset( $existing[ $pid ] ) ) {
					++$out['update'];
					$out['outdated'] += 'needs_update' === $existing[ $pid ] ? 1 : 0;
				} else {
					++$out['create'];
				}

				$out['chars']   += $chars[ $pid ];
				$out['layouts'] += isset( $builders[ $pid ] ) ? 1 : 0;
			}

			CacheManager::release_runtime_posts( $chunk );
		}

		return $out;
	}

	/**
	 * The refusal of each post that is a translation of a default-language source (translating from it would
	 * overwrite its siblings from a translation). Null when the read failed.
	 *
	 * @param array<int, int> $post_ids Post ids.
	 * @return array<int, string>|null Post id => refusal.
	 */
	private function not_a_source( array $post_ids ): ?array {
		global $wpdb;

		$lang_repo = $this->plugin->get( 'lang_repo' );
		$default   = $lang_repo instanceof LanguageRepository ? $lang_repo->get_default() : null;
		$default   = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;
		$post_ids  = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		$out       = [];

		if ( $post_ids === [] ) {
			return $out;
		}

		// No default language read = no way to tell a source: refuse.
		if ( $default <= 0 || ! $wpdb instanceof \wpdb || ! $lang_repo instanceof LanguageRepository ) {
			return null;
		}

		$links = Schema::table( 'translation_links' );

		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- %d list built from array_fill; tables bound through %i.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT l1.object_id AS post_id, l1.language_id, l2.object_id AS source_id FROM %i l1 INNER JOIN %i l2 ON l2.group_id = l1.group_id AND l2.language_id = %d WHERE l1.type = %s AND l1.language_id <> %d AND l1.object_id IN ({$in})",
					array_merge( [ $links, $links, $default, 'post', $default ], $chunk )
				),
				ARRAY_A
			);
			// phpcs:enable

			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$post_id = \PerfLocale\Util\Scalar::int( $row['post_id'] ?? 0 );
				$lang_id = \PerfLocale\Util\Scalar::int( $row['language_id'] ?? 0 );
				$slug    = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $lang_repo->find( $lang_id ), 'slug' ) );

				$out[ $post_id ] = sprintf( 'Post %d is a %s translation. Use source post %d.', $post_id, '' === $slug ? (string) $lang_id : $slug, \PerfLocale\Util\Scalar::int( $row['source_id'] ?? 0 ) );
			}
		}

		return $out;
	}

	private function translate_single( int $post_id, string $target_lang, string $provider, $settings, CacheManager $cache, bool $include_meta = false, bool $skip_existing = false, bool $include_edited = false ): void {
		if ( $post_id === 0 ) {
			\WP_CLI::error( 'Invalid post ID.' );
		}

		$refusal = $this->not_a_source( [ $post_id ] );

		if ( null === $refusal ) {
			\WP_CLI::error( "Post {$post_id}: its translations could not be read, so nothing was translated. Try again." );
		}

		if ( isset( $refusal[ $post_id ] ) ) {
			\WP_CLI::error( $refusal[ $post_id ] );
		}

		// --skip-existing: a linked translation is never sent or overwritten; read past the caches, a failed read refuses.
		if ( $skip_existing ) {
			$lang_repo = $this->plugin->get( 'lang_repo' );
			$groups    = $this->plugin->get( 'group_repo' );
			$lang_id   = $lang_repo instanceof LanguageRepository ? \PerfLocale\MachineTranslation\TargetLanguageGuard::id_of( $lang_repo->find_by_slug( sanitize_key( $target_lang ) ) ) : 0;
			$linked    = $lang_id > 0 && $groups instanceof \PerfLocale\Database\Repository\TranslationGroupRepository ? $groups->find_translation_link_uncached( $post_id, \PerfLocale\Enum\ObjectType::Post, $lang_id ) : false;

			if ( $lang_id <= 0 ) {
				\WP_CLI::error( "Unknown target language: {$target_lang}" );
			}

			if ( false === $linked ) {
				\WP_CLI::error( "Post {$post_id}: its translations could not be read, so nothing was translated. Try again." );
			}

			if ( is_array( $linked ) ) {
				\WP_CLI::success( "Skipped: post {$post_id} already has a {$target_lang} translation (post {$linked['object_id']})." );
				return;
			}
		}

		$source = get_post( $post_id );

		if ( $source instanceof \WP_Post && ! TranslationService::may_send_post( $source, 'cli_ids' ) ) {
			\WP_CLI::warning( "Post {$post_id}: " . TranslationService::password_protected_skip_message() );
			return;
		}

		$service = new TranslationService( $settings, $cache );

		try {
			\WP_CLI::log( "Translating post {$post_id} to {$target_lang}..." );

			$result = \PerfLocale\MachineTranslation\SendGate::within( \PerfLocale\MachineTranslation\SendOrigin::post( $post_id, 'cli_ids' ), fn() => $service->translate_post( $post_id, $target_lang, $provider, false, TranslationService::include_meta( $include_meta, 'cli', $post_id, $target_lang ), include_edited: $include_edited ) );

			foreach ( (array) ( $result['warnings'] ?? [] ) as $warning ) {
				if ( is_string( $warning ) ) {
					\WP_CLI::warning( $warning );
				}
			}

			$fields = is_array( $result['meta'] ?? null ) ? $result['meta'] : [];
			self::log_kept_fields( \PerfLocale\Util\Scalar::int( $fields['no_record'] ?? 0 ), \PerfLocale\Util\Scalar::int( $fields['edited'] ?? 0 ) );

			[ $level, $message ] = self::translate_single_message( $result );

			'warning' === $level ? \WP_CLI::warning( $message ) : \WP_CLI::success( $message );
		} catch ( \PerfLocale\MachineTranslation\NotSavedException $e ) {
			if ( TranslationService::KEPT_EDITED !== $e->getCode() ) {
				\WP_CLI::error( 'Translation failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			}

			// Kept for its edits: nothing was sent or changed, so not a failure.
			\WP_CLI::warning( self::edited_line( $post_id, $target_lang, new PostTranslationManager( $cache, $this->plugin->settings() ) ) );
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Translation failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
	}

	/**
	 * The meta fields a run or dry run kept, so none is left silent.
	 *
	 * @param int $no_record Fields that differ from the source and have no record.
	 * @param int $edited    Fields changed since their record.
	 * @return void
	 */
	private static function log_kept_fields( int $no_record, int $edited ): void {
		if ( $no_record > 0 ) {
			\WP_CLI::log( sprintf( 'Kept: %d meta fields that differ from the source and have no record of PerfLocale filling them (edited by a person, or filled before version 1.0.8.3). To translate them, run with --refresh-meta=<keys> --dry-run first.', $no_record ) );
		}

		if ( $edited > 0 ) {
			\WP_CLI::log( sprintf( 'Kept: %d meta field(s) changed after PerfLocale filled them.', $edited ) );
		}
	}

	/**
	 * The line for a translation kept for its edits (TranslationService::KEPT_EDITED).
	 *
	 * @param int                    $post_id     Source post.
	 * @param string                 $target_lang Target language slug.
	 * @param PostTranslationManager $manager     Post translation manager.
	 * @return string
	 */
	private static function edited_line( int $post_id, string $target_lang, PostTranslationManager $manager ): string {
		$id = (int) $manager->get_translation_id( $post_id, $target_lang );

		return "Translation {$id} of post {$post_id} was not changed: it has edits made after its last machine translation. Use --include-edited to replace them.";
	}

	/**
	 * The success line of `wp perflocale translations create`. "New post ID" only for a post this call inserted.
	 *
	 * @param int  $id      Translation post ID.
	 * @param bool $created Whether create_translation() inserted it (false: it returned the linked one).
	 * @return string
	 */
	private static function translations_create_message( int $id, bool $created ): string {
		return $created ? "Translation created. New post ID: {$id}" : "Translation already exists. Post ID: {$id}";
	}

	/**
	 * The last line of `wp perflocale translate <id>`, from what translate_post() did. "New post ID" only for a created post.
	 *
	 * @param array<string, mixed> $result translate_post() result.
	 * @return array{0: string, 1: string} WP_CLI method ('success' or 'warning') and message.
	 */
	private static function translate_single_message( array $result ): array {
		$id     = \PerfLocale\Util\Scalar::int( $result['post_id'] ?? 0 );
		$warned = empty( $result['warnings'] ) ? '' : ', with the warning above';

		// Title, content and excerpt all kept and no meta step: the save stopped before it wrote anything.
		if ( ! isset( $result['meta'] ) && [] === array_diff( [ 'title', 'content', 'excerpt' ], \PerfLocale\Util\Scalar::strings( $result['kept'] ?? [] ) ) ) {
			return [ 'warning', "Translation {$id} was not changed." . ( '' === $warned ? '' : ' See the warning above.' ) ];
		}

		return empty( $result['created'] )
			? [ 'success', "Translation updated{$warned}. Post ID: {$id}" ]
			: [ 'success', "Translation created{$warned}. New post ID: {$id}" ];
	}

	/**
	 * The highest published post id of the types (0 when there is none).
	 *
	 * @param list<string> $types Post types.
	 * @return int
	 */
	private function last_published_id( array $types ): int {
		global $wpdb;

		if ( $types === [] || ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- %s list built from array_fill; table bound through %i.
		$last = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM %i WHERE post_type IN ({$in}) AND post_status = 'publish'", array_merge( [ $wpdb->posts ], $types ) ) );
		// phpcs:enable

		return is_numeric( $last ) ? (int) $last : 0;
	}

	/**
	 * The pages, until one cannot be read: then $unread is set and the pages end.
	 *
	 * @param iterable $pages  Pages of post ids.
	 * @param bool     $unread Set when a page could not be read.
	 * @phpstan-param iterable<int, list<int>> $pages
	 * @return \Generator<int, list<int>>
	 */
	private static function pages_until_unread( iterable $pages, bool &$unread ): \Generator {
		try {
			yield from $pages;
		} catch ( \UnexpectedValueException $e ) {
			$unread = true;
		}
	}

	/**
	 * Published posts of the types up to $last, by id in pages of 500 (keyset, not OFFSET),
	 * each narrowed by default_language_sources().
	 *
	 * @param list<string> $types Post types.
	 * @param int          $last  Highest id to read.
	 * @return \Generator<int, list<int>>
	 * @throws \UnexpectedValueException When a page or its languages cannot be read.
	 */
	private function default_language_pages( array $types, int $last ): \Generator {
		global $wpdb;

		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$after = 0;

		while ( $types !== [] && $after < $last && $wpdb instanceof \wpdb ) {
			$ids = [];

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- %s list built from array_fill; table bound through %i.
			$col = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN ({$in}) AND post_status = 'publish' AND ID > %d AND ID <= %d ORDER BY ID ASC LIMIT 500", array_merge( [ $wpdb->posts ], $types, [ $after, $last ] ) ) );
			// phpcs:enable

			if ( '' !== $wpdb->last_error ) {
				throw new \UnexpectedValueException( 'posts' );
			}

			foreach ( $col as $id ) {
				if ( is_numeric( $id ) ) {
					$ids[] = (int) $id;
				}
			}

			if ( $ids === [] ) {
				return;
			}

			$after = $ids[ count( $ids ) - 1 ];
			$page  = $this->default_language_sources( $ids );

			if ( null === $page ) {
				throw new \UnexpectedValueException( 'languages' );
			}

			if ( $page !== [] ) {
				yield $page;
			}
		}
	}

	/**
	 * Keep the site's source content: default-language posts and posts without a language (default content elsewhere in
	 * the plugin); --all translates from the default language only.
	 *
	 * @param int[] $post_ids Candidate post ids.
	 * @return list<int>|null The ids to translate, in their original order; null when the default language or a
	 *                        post's language cannot be read (a failed read never makes a post a source).
	 */
	private function default_language_sources( array $post_ids ): ?array {
		global $wpdb;

		$post_ids  = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		$lang_repo = $this->plugin->get( 'lang_repo' );
		$default   = $lang_repo instanceof LanguageRepository ? $lang_repo->get_default() : null;

		$default_id = is_object( $default ) && isset( $default->id ) && is_numeric( $default->id ) ? (int) $default->id : 0;

		if ( $post_ids === [] ) {
			return [];
		}

		if ( $default_id <= 0 || ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$links_table = Schema::table( 'translation_links' );
		$other       = [];

		foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- %d list built from array_fill; table bound through %i.
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT object_id FROM %i WHERE type = %s AND language_id <> %d AND object_id IN ({$placeholders})",
					array_merge( [ $links_table, 'post', $default_id ], $chunk )
				)
			);
			// phpcs:enable

			if ( '' !== $wpdb->last_error ) {
				return null;
			}

			foreach ( (array) $rows as $id ) {
				if ( is_numeric( $id ) ) {
					$other[ (int) $id ] = true;
				}
			}
		}

		return array_values( array_filter( $post_ids, static fn( int $id ): bool => ! isset( $other[ $id ] ) ) );
	}

	// =========================================================================
	// Translations management
	// =========================================================================

	/**
	 * Manage post translations.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (list, create, delete, set-language).
	 *
	 * <post_id>
	 * : Source post ID the subcommand operates on.
	 *
	 * [--to=<lang>]
	 * : Target language (create).
	 *
	 * [--lang=<lang>]
	 * : Language slug (delete, set-language).
	 *
	 * [--yes]
	 * : Skip the confirmation prompt when deleting or unlinking.
	 *
	 * [--dry-run]
	 * : With delete: list what would be deleted or unlinked; change nothing.
	 *
	 * [--unlink-only]
	 * : With delete: remove the post from its translation group and keep it, in its language.
	 *
	 * [--format=<format>]
	 * : Output format for `list`. Accepted: table, json, csv, yaml, count, ids.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale translations list 42
	 *     wp perflocale translations list 42 --format=json
	 *     wp perflocale translations create 42 --to=de
	 *     wp perflocale translations delete 42 --lang=de --yes
	 *     wp perflocale translations delete 42 --lang=de --dry-run
	 *     wp perflocale translations delete 42 --lang=de --unlink-only --yes
	 *     wp perflocale translations set-language 42 --lang=en
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function translations( array $args, array $assoc_args ): void {
		$subcommand = $args[0] ?? '';
		$post_id    = absint( $args[1] ?? 0 );

		if ( $post_id === 0 && $subcommand !== '' ) {
			\WP_CLI::error( 'Post ID is required. Usage: wp perflocale translations <subcommand> <post_id>' );
		}

		$cache    = $this->plugin->get( 'cache' );
		$settings = $this->plugin->get( 'settings' );
		$manager  = new PostTranslationManager( $cache, $settings );

		switch ( $subcommand ) {
			case 'list':
				$translations = $manager->get_translations( $post_id );
				$post_lang    = $manager->detect_post_language( $post_id );

				// Prime the post cache in one query, so the loop's get_post() is a memory lookup (as XliffExporter).
				if ( ! empty( $translations ) && function_exists( '_prime_post_caches' ) ) {
					_prime_post_caches( array_map( 'intval', array_values( $translations ) ), false, false );
				}

				$items  = [];
				$format = $assoc_args['format'] ?? 'table';

				// A deleted post's status: "-" in the table, empty in json, csv and yaml.
				$none = 'table' === $format ? '-' : '';

				foreach ( $translations as $lang_slug => $tid ) {
					$post    = get_post( $tid );
					$items[] = [
						'Language' => \PerfLocale\Helper::format_locale_as_bcp47( $lang_slug ) . ( $post_lang && $post_lang->slug === $lang_slug ? ' *' : '' ),
						'Post ID'  => $tid,
						'Title'    => $post ? $post->post_title : '(deleted)',
						'Status'   => $post ? $post->post_status : $none,
					];
				}

				if ( empty( $items ) && in_array( $format, [ 'table' ], true ) ) {
					\WP_CLI::log( 'No translations found for this post.' );
					return;
				}

				if ( 'ids' === $format ) {
					// format_items() cannot render 'ids' from associative rows: emit the Post ID column.
					\WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'Post ID' ) ) );
					break;
				}

				\WP_CLI\Utils\format_items( $format, $items, [ 'Language', 'Post ID', 'Title', 'Status' ] );
				break;

			case 'create':
				$to = $assoc_args['to'] ?? '';

				if ( $to === '' ) {
					\WP_CLI::error( 'Target language required: --to=<lang>' );
				}

				$created = null;
				$new_id  = $manager->create_translation( $post_id, $to, true, SourceType::Cli, $created );

				if ( $new_id === false ) {
					\WP_CLI::error( 'Failed to create translation.' );
				}

				\WP_CLI::success( self::translations_create_message( (int) $new_id, true === $created ) );
				break;

			case 'delete':
				$lang = $assoc_args['lang'] ?? '';

				if ( $lang === '' ) {
					\WP_CLI::error( 'Language required: --lang=<slug>' );
				}

				$translated_id = $manager->get_translation_id( $post_id, $lang );

				if ( ! $translated_id ) {
					\WP_CLI::error( "No {$lang} translation found for post {$post_id}." );
				}

				$this->translations_delete( $manager, $post_id, $lang, (int) $translated_id, $assoc_args );
				break;

			case 'set-language':
				$lang = $assoc_args['lang'] ?? '';

				if ( $lang === '' ) {
					\WP_CLI::error( 'Language required: --lang=<slug>' );
				}

				$result = $manager->set_post_language( $post_id, $lang );

				if ( ! $result ) {
					\WP_CLI::error( 'Failed to set language. The language may already be used by a sibling translation.' );
				}

				\WP_CLI::success( "Post {$post_id} language set to {$lang}." );
				break;

			default:
				\WP_CLI::error( 'Unknown subcommand. Available: list, create, delete, set-language' );
		}
	}

	/**
	 * Delete one translation, or with --unlink-only take it out of its group and keep it; --dry-run changes nothing.
	 *
	 * @param PostTranslationManager $manager       Post translation manager.
	 * @param int                    $post_id       Post named on the command line.
	 * @param string                 $lang          Language slug.
	 * @param int                    $translated_id That language's post in the group.
	 * @param array<string, string>  $assoc_args    Named args.
	 * @return void
	 */
	private function translations_delete( PostTranslationManager $manager, int $post_id, string $lang, int $translated_id, array $assoc_args ): void {
		$unlink = ! empty( $assoc_args['unlink-only'] );
		$post   = get_post( $translated_id );
		$groups = $this->plugin->group_repo();
		$link   = null;
		$what   = "{$lang} translation of post {$post_id}: post {$translated_id}" . ( $post ? " \"{$post->post_title}\" ({$post->post_status})" : ' (deleted)' );

		if ( ! $unlink ) {
			$plan     = 'Would delete permanently: ' . $what;
			$question = "Delete {$lang} translation (post {$translated_id})?";
		} elseif ( ! $post ) {
			// A link whose post is gone: only the link is removed.
			$plan     = "Would remove the link of post {$translated_id} (the post no longer exists).";
			$question = "Remove the link of post {$translated_id}, which no longer exists?";
		} else {
			$siblings = count( $manager->get_translations( $translated_id ) ) - 1;
			$link     = $groups->find_link_for_object( $translated_id, \PerfLocale\Enum\ObjectType::Post );

			if ( $siblings < 1 || null === $link ) {
				self::say( 'error', "Post {$translated_id} has no other translations; nothing to unlink." );
				return;
			}

			$default = $this->plugin->lang_repo()->get_default();

			if ( is_object( $default ) && ( $default->slug ?? '' ) === $lang ) {
				self::say( 'warning', "Post {$translated_id} is in the default language: its {$siblings} other translation(s) stay linked to each other without it as their source." );
			}

			$plan     = 'Would unlink (post kept): ' . $what;
			$question = "Unlink {$lang} translation (post {$translated_id}) from its translations? The post is kept.";
		}

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			self::say( 'log', $plan );
			self::say( 'success', 'Dry run: nothing changed.' );
			return;
		}

		\WP_CLI::confirm( $question, $assoc_args );

		if ( ! $unlink ) {
			$outcome = $this->delete_if_still_linked( $post_id, $lang, $translated_id );

			if ( 'deleted' !== $outcome ) {
				self::say(
					'error',
					match ( $outcome ) {
						'busy'   => "Post {$translated_id} was not deleted: another change to this translation is in progress. Run the command again.",
						'unread' => "Post {$translated_id} was not deleted: its translation link could not be read (database error). Run the command again.",
						'moved'  => "Post {$translated_id} was not deleted: it is no longer the {$lang} translation of post {$post_id} (relinked or removed meanwhile).",
						default  => "Post {$translated_id} was not deleted; it is still linked.",
					}
				);
				return;
			}

			self::say( 'success', "Translation deleted (post {$translated_id})." );
			return;
		}

		if ( null === $link ) {
			if ( ! $groups->unlink_by_object_id( $translated_id, 'post' ) ) {
				self::say( 'error', "The link of post {$translated_id} was not removed." );
				return;
			}

			PostTranslationManager::forget_post_language( $translated_id );
			self::say( 'success', "Link removed (post {$translated_id} no longer exists)." );
			return;
		}

		// Hreflang first, while the link still names the siblings.
		if ( $this->plugin->has( 'cache_invalidator' ) ) {
			$invalidator = $this->plugin->get( 'cache_invalidator' );

			if ( $invalidator instanceof \PerfLocale\Cache\CacheInvalidator ) {
				$invalidator->clear_hreflang_before_unlink( $translated_id );
			}
		}

		if ( ! $groups->unlink_by_object_id( $translated_id, 'post' ) ) {
			self::say( 'error', "Post {$translated_id} was not unlinked." );
			return;
		}

		PostTranslationManager::forget_post_language( $translated_id );

		// A post without a link shows in every language: it gets a group of its own in its language, or its link back.
		if ( ! $manager->set_post_language( $translated_id, $lang ) ) {
			$group_id = is_numeric( $link->group_id ?? null ) ? (int) $link->group_id : 0;
			$lang_id  = is_numeric( $link->language_id ?? null ) ? (int) $link->language_id : 0;
			$status   = is_string( $link->status ?? null ) ? $link->status : 'translated';
			$source   = is_string( $link->source ?? null ) ? \PerfLocale\Enum\SourceType::tryFrom( $link->source ) : null;
			$restored = $group_id > 0 && $lang_id > 0 && false !== $groups->upsert_link( $group_id, $translated_id, $lang_id, $status, $source ?? \PerfLocale\Enum\SourceType::Cli );

			PostTranslationManager::forget_post_language( $translated_id );

			self::say(
				'error',
				$restored
					? "Post {$translated_id} was not unlinked: its own group could not be created. Its link is restored."
					: "Post {$translated_id} was unlinked but has no language now. Run: wp perflocale translations set-language {$translated_id} --lang={$lang}"
			);
			return;
		}

		self::say( 'success', "Translation unlinked (post {$translated_id} kept, language {$lang})." );
	}

	/**
	 * Force-delete $translated_id after the prompt only while the link read from the table under the pair's creation lock
	 * still names it, as the REST delete does: a relink or a stale cache during the prompt changes nothing.
	 *
	 * @param int    $post_id       Post named on the command line.
	 * @param string $lang          Language slug.
	 * @param int    $translated_id Translation the prompt named.
	 * @return string 'deleted', 'busy', 'unread', 'moved' or 'refused'.
	 */
	private function delete_if_still_linked( int $post_id, string $lang, int $translated_id ): string {
		$found   = $this->plugin->lang_repo()->find_by_slug( $lang );
		$lang_id = null === $found ? 0 : \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $found, 'id' ) );
		$groups  = $this->plugin->group_repo();

		$outcome = \PerfLocale\Concurrency\Lock::with(
			'create_xlat_post_' . $post_id . '_' . $lang,
			60,
			static function () use ( $post_id, $lang_id, $translated_id, $groups ): string {
				$link = $lang_id > 0 ? $groups->find_translation_link_uncached( $post_id, \PerfLocale\Enum\ObjectType::Post, $lang_id ) : false;

				if ( false === $link ) {
					return 'unread';
				}

				if ( null === $link || $link['object_id'] !== $translated_id ) {
					return 'moved';
				}

				return wp_delete_post( $translated_id, true ) ? 'deleted' : 'refused';
			}
		);

		return is_string( $outcome ) ? $outcome : 'busy';
	}

	/**
	 * One output line of translations delete; 'error' exits 1.
	 *
	 * @param string $level   error, warning, log or success.
	 * @param string $message Line.
	 * @return void
	 */
	private static function say( string $level, string $message ): void {
		if ( 'error' === $level ) {
			\WP_CLI::error( $message );
		} elseif ( 'warning' === $level ) {
			\WP_CLI::warning( $message );
		} elseif ( 'log' === $level ) {
			\WP_CLI::log( $message );
		} else {
			\WP_CLI::success( $message );
		}
	}

	// =========================================================================
	// Strings
	// =========================================================================

	/**
	 * Manage translatable strings: scan code for them, or machine translate one text domain.
	 *
	 * `translate` does what the Strings screen's "Translate filtered" button does for a filter by that domain: it sends
	 * the strings that have no translation yet, as the --user, with that user's rights and the same monthly and hourly
	 * limits. It shows the size first and asks. Existing translations stay as they are.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (scan, translate).
	 *
	 * [--domain=<domain>]
	 * : Text domain. scan: only its strings. translate: required.
	 *
	 * [--dir=<dir>]
	 * : scan: directory, or one .php file, to scan (default: active theme). Named --dir, not --path:
	 * wp-cli extracts its GLOBAL --path (the WordPress root) from anywhere
	 * on the command line, so a subcommand --path flag can never reach the
	 * command - wp-cli consumes it and tries to bootstrap WordPress from
	 * the scan directory instead.
	 *
	 * [--to=<langs>]
	 * : translate: target language slugs, comma-separated, or all (every active language except the default). Required.
	 *
	 * [--provider[=<provider>]]
	 * : translate: translation provider. Default: the one selected in the settings; only an administrator can choose
	 * another.
	 *
	 * [--dry-run]
	 * : translate: print the estimate only; nothing is written or sent.
	 *
	 * [--format=<format>]
	 * : translate, with --dry-run only: json prints one JSON object instead of text, also when the run is refused (exit
	 * code 1).
	 * ---
	 * options:
	 *   - json
	 * ---
	 *
	 * [--async]
	 * : translate: queue the run as a background job (see `wp perflocale jobs`) instead of running it here.
	 *
	 * [--yes]
	 * : translate: start the run without asking after the estimate.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale strings scan --domain=my-theme
	 *     wp perflocale strings translate --domain=my-theme --to=de --dry-run --user=1
	 *     wp perflocale strings translate --domain=my-theme --to=de,fr --user=1
	 *     wp perflocale strings translate --domain=my-theme --to=all --async --yes --user=1
	 *     wp perflocale strings translate --domain=my-theme --to=all --dry-run --format=json --user=1
	 *
	 * ## JSON FIELDS
	 *
	 * Every field is always there; null means not known (a refusal before the estimate).
	 *
	 * - can_start: whether a real run with these options would start (the hourly limit is asked only by a real run).
	 * - refusal_code, refusal_text: why not; both "" when it would. Codes: no_user, no_permission,
	 *   machine_translation_not_allowed, machine_translation_off, bulk_strings_off, no_domain, unknown_domain, no_default_language, no_target_language, unknown_language,
	 *   provider_not_allowed, machine_translation_no_provider, read_failed, estimate_not_available, monthly_limit.
	 * - domain, languages: the text domain and the target languages, as slugs.
	 * - strings: strings in the run, 0 when every string has its translations (no refusal, exit code 0); translations: strings times the languages they miss; characters: characters sent.
	 * - strings_per_run: the most strings one run translates; run it again when strings reaches it.
	 * - monthly_limit, monthly_used, monthly_remaining: characters; null without a limit.
	 * - warnings: always an empty list for now.
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function strings( array $args, array $assoc_args ): void {
		$subcommand = $args[0] ?? 'scan';

		// The options are declared for the whole command: `scan --dry-run` must not store rows.
		foreach ( 'translate' === $subcommand ? [ 'dir' ] : [ 'to', 'provider', 'dry-run', 'format', 'async', 'yes' ] as $option ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				\WP_CLI::error( "--{$option} works only with " . ( 'translate' === $subcommand ? 'scan' : 'translate' ) . '. Nothing was run.' );
			}
		}

		if ( 'translate' === $subcommand ) {
			StringsTranslateCommand::run( $assoc_args );
			return;
		}

		if ( $subcommand !== 'scan' ) {
			\WP_CLI::error( "Unknown subcommand: {$subcommand}. Available: scan, translate" );
		}

		$cache   = $this->plugin->get( 'cache' );
		$scanner = new StringScanner( $cache );
		$domain  = $assoc_args['domain'] ?? '';
		$path    = $assoc_args['dir'] ?? get_stylesheet_directory();

		if ( ! is_readable( $path ) || ! ( is_dir( $path ) || ( is_file( $path ) && 'php' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) ) ) {
			\WP_CLI::error( "Path is not a readable directory or .php file: {$path}" );
		}

		\WP_CLI::log( "Scanning {$path}..." );

		$result = $scanner->scan( $path, $domain );

		\WP_CLI::success(
			sprintf(
				'Found %d strings, inserted %d new.',
				$result['found'],
				$result['inserted']
			)
		);
	}

	// =========================================================================
	// Slugs
	// =========================================================================

	/**
	 * Manage slug translations.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (backfill, verify).
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale slugs backfill
	 * wp perflocale slugs verify
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function slugs( array $args, array $assoc_args ): void {
		$subcommand = $args[0] ?? '';
		$cache      = $this->plugin->get( 'cache' );

		switch ( $subcommand ) {
			case 'backfill':
				$manager = new TermTranslationManager( $cache );
				$count   = $manager->backfill_slug_translations();
				\WP_CLI::success( "Backfilled {$count} slug translation entries." );
				break;

			case 'verify':
				$this->slugs_verify( $cache );
				break;

			default:
				\WP_CLI::error( 'Unknown subcommand. Available: backfill, verify' );
		}
	}

	/**
	 * Report terms whose slug translations are missing.
	 *
	 * @param CacheManager $cache Cache manager (unused; signature parity with the other slugs_* commands).
	 * @return void
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature parity with sibling slugs_* subcommands.
	private function slugs_verify( CacheManager $cache ): void {
		global $wpdb;

		$links_table  = Schema::table( 'translation_links' );
		$groups_table = Schema::table( 'translation_groups' );
		$slugs_table  = Schema::table( 'slug_translations' );

		// Terms in groups without slug translations; importer-linked terms keep their own slug (`slugs backfill` skips them).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from Schema::table() are safe constants.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$missing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT l.object_id)
				FROM %i l
				INNER JOIN %i g ON g.id = l.group_id AND g.type = 'term'
				LEFT JOIN %i st ON st.object_id = l.object_id AND st.object_type = 'term' AND st.language_id = l.language_id
				WHERE st.id IS NULL
				AND l.source NOT IN ( %s, %s, %s )",
				$links_table,
				$groups_table,
				$slugs_table,
				\PerfLocale\Enum\SourceType::ImportedWpml->value,
				\PerfLocale\Enum\SourceType::ImportedPolylang->value,
				\PerfLocale\Enum\SourceType::ImportedTrp->value
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$total = (int) $missing;

		if ( $total === 0 ) {
			\WP_CLI::success( 'All term translations have slug entries.' );
		} else {
			\WP_CLI::warning( "{$total} terms are missing slug translations. Run 'wp perflocale slugs backfill' to fix." );
		}
	}

	// =========================================================================
	// Terms
	// =========================================================================

	/**
	 * Set a term's URL slug in its own language; the old slug keeps redirecting.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (url-slug).
	 *
	 * <term_id>
	 * : Term ID.
	 *
	 * <slug>
	 * : URL slug.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale term url-slug 42 nachrichten
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function term( array $args, array $assoc_args ): void {
		unset( $assoc_args );

		if ( 'url-slug' !== ( $args[0] ?? '' ) || ! isset( $args[1], $args[2] ) || 1 !== preg_match( '/^[0-9]+$/', $args[1] ) ) {
			\WP_CLI::error( 'Usage: wp perflocale term url-slug <term_id> <slug>' );
		}

		$result = \PerfLocale\Admin\TermUrlSlugField::write( (int) $args[1], $args[2] );

		foreach ( $result['notes'] as $note ) {
			\WP_CLI::log( $note );
		}

		if ( ! $result['ok'] ) {
			\WP_CLI::error( $result['message'] );
		}

		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Create the missing siblings of terms added after a translation run.
	 *
	 * Per term group, each active language it lacks is created from its default-language term (else its lowest
	 * term id), parents before children, with names as the Create taxonomy translations tool sets them. Existing
	 * siblings are never changed; a second run creates nothing. Terms without a language are skipped.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (reconcile).
	 *
	 * [--dry-run]
	 * : List what would be created; write nothing.
	 *
	 * [--taxonomy=<taxonomy>]
	 * : Only these translatable taxonomies (comma-separated).
	 *
	 * [--lang=<slug>]
	 * : Only these active languages (comma-separated slugs).
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale terms reconcile --dry-run
	 *     wp perflocale terms reconcile --taxonomy=category,product_cat --lang=de
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function terms( array $args, array $assoc_args ): void {
		( new TermsCommand() )->run( $this->plugin, $args, $assoc_args );
	}

	// =========================================================================
	// Cache
	// =========================================================================

	/**
	 * Manage PerfLocale caches.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (flush).
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function cache( array $args, array $assoc_args ): void {
		$subcommand = $args[0] ?? 'flush';

		if ( $subcommand === 'flush' ) {
			$cache   = $this->plugin->get( 'cache' );
			$deleted = $cache->flush_all();

			// The add-on bootable-set transient too, so `cache flush` resets every cached decision.
			\PerfLocale\Addon\AddonRegistry::flush_bootable_cache();

			if ( false === $deleted ) {
				\WP_CLI::error( 'The cache was not flushed completely: the stored entries could not be deleted because of a database error. Run the command again.' );
			}

			\WP_CLI::success( 'All PerfLocale caches flushed.' );
		} else {
			\WP_CLI::error( "Unknown subcommand: {$subcommand}. Available: flush" );
		}
	}

	// =========================================================================
	// Export / Import
	// =========================================================================

	/**
	 * Export PerfLocale data to a JSON file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Output file path (e.g. backup.json). Only this account can read the file,
	 *   unless its folder has a default ACL or its disk sets one mode for every
	 *   file (a fixed-mode mount): then a warning says so.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale export /tmp/perflocale-backup.json
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function export( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';

		if ( $file === '' ) {
			\WP_CLI::error( 'Output file path required. Usage: wp perflocale export <file>' );
		}

		$dir = dirname( $file );

		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			\WP_CLI::error( "Directory is not writable: {$dir}" );
		}

		\WP_CLI::log( 'Exporting PerfLocale data...' );

		$exporter = new \PerfLocale\Admin\DataExporter();

		// Straight to disk with write_to_file() (download() exits); [] means every section this build knows.
		// The operator's folder: a file its ACL or disk gives to others is written with a warning, as core writes there.
		$bytes = $exporter->write_to_file( $file, [], null, shared_ok: true );

		if ( $bytes === false || $bytes === 0 ) {
			$cause = \PerfLocale\Util\OwnerOnlyFile::refusal();
			\WP_CLI::error( "Failed to write to: {$file}" . ( '' === $cause ? '' : ". {$cause}" ) );
		}

		$shared = \PerfLocale\Util\OwnerOnlyFile::shared_mode();

		if ( null !== $shared ) {
			// Others' bits, else the owner lacks read or write (a 0400 or 0200 file).
			$what = 0 !== ( $shared & 0077 ) ? 'other accounts on this server have access to it' : 'this account cannot both read and write it';
			\WP_CLI::warning( sprintf( '%1$s was written, but %2$s (mode %3$o). Either its folder has a default ACL, or its disk sets one mode for every file (for example a CIFS, WSL or Docker Desktop mount). Choose a folder on a disk that keeps file permissions, or remove that folder\'s default ACL.', $file, $what, $shared ) );
		}

		$left_out = $exporter->last_left_out_note();

		if ( '' !== $left_out ) {
			\WP_CLI::warning( self::printable( $left_out ) );
		}

		$size_kb = round( $bytes / 1024, 1 );
		\WP_CLI::success( "Exported to {$file} ({$size_kb} KB)." );
	}

	/**
	 * Import PerfLocale data from a JSON file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Input file path (PerfLocale export JSON).
	 *
	 * [--mode=<mode>]
	 * : Import mode: merge (default) or replace. Merge adds the file's rows and
	 *   leaves this site's settings, add-on settings, add-on list and roles as
	 *   they are. Replace clears this site's rows for every section the file
	 *   declares, then loads the file and applies its configuration; the
	 *   site's own domains, provider addresses, uninstall choice and paused
	 *   queue are kept and named in a warning when the file differs. Where it
	 *   keeps an add-on's own passwords or keys, it can also keep this site's
	 *   other settings for that add-on.
	 * ---
	 * default: merge
	 * options:
	 *   - merge
	 *   - replace
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation prompt shown in replace mode.
	 *
	 * [--force]
	 * : Import a bundle whose recorded site address is not this site's. The
	 *   translation links, translated slugs and content hashes it carries name
	 *   posts and terms by numeric ID, so use this only when this site is a
	 *   copy of the exporting one and those IDs still match (a staging clone, a
	 *   domain migration), or for a backup this site itself wrote under an
	 *   older version, which could record a language-specific address.
	 *   Addresses compare as host, port and path with the scheme ignored. A
	 *   file written by PerfLocale 1.0.7.3 or later that records no address,
	 *   or whose rows that name posts, terms or orders carry no fingerprints,
	 *   needs this flag too; an older file that records no address is not
	 *   checked. One whose recorded address cannot be read counts as a
	 *   mismatch. With `--mode=replace` a
	 *   foreign bundle is refused for the sections it DECLARES, carrying rows
	 *   for them or not, because replace deletes this site's rows for those
	 *   sections first. Same meaning as `network-import --force`.
	 *
	 * [--addon-data=<choices>]
	 * : The add-on data to import, as on the import screen: a comma-separated
	 *   list of `addon_data` (the "Add-on data" checkbox) and the add-ons' own
	 *   checkboxes by key (`<owner>/<group>`, as the file's `addon_groups`
	 *   names them), or `none`. Default: all the add-on data the file carries.
	 *   Add-on data whose add-on is not active on this site is skipped and
	 *   named in a warning.
	 *
	 * [--batch-size=<rows>]
	 * : Rows the importer reads and checks per piece, from 50 to 5000, for
	 *   this run, in place of the perflocale/import/batch_size filter
	 *   (default 500). Larger pieces need fewer look-up queries; smaller ones
	 *   keep peak memory lower.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale import /tmp/perflocale-backup.json
	 * wp perflocale import /tmp/backup.json --mode=replace --yes
	 * wp perflocale import /tmp/staging.json --force
	 * wp perflocale import /tmp/backup.json --addon-data=ext:acme/acme-settings
	 * wp perflocale import /tmp/backup.json --batch-size=2000
	 *
	 * @subcommand import
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function import_data( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';
		$mode = $assoc_args['mode'] ?? 'merge';

		if ( $file === '' ) {
			\WP_CLI::error( 'Input file path required. Usage: wp perflocale import <file>' );
		}

		if ( ! file_exists( $file ) || ! is_readable( $file ) ) {
			\WP_CLI::error( "File not found or not readable: {$file}" );
		}

		$replace = ( $mode === 'replace' );

		self::apply_batch_size( $assoc_args );

		if ( $replace ) {
			\WP_CLI::confirm( 'Replace mode deletes this site\'s PerfLocale rows for every section the file declares, then loads the file. Continue?', $assoc_args );
		}

		\WP_CLI::log( "Importing from {$file} (mode: {$mode})..." );

		$importer = new \PerfLocale\Admin\DataImporter();

		// import() throws a RuntimeException for a replace the database refused part-way (after its rollback): a command
		// error, not a PHP fatal. Other errors stay uncaught.
		try {
			$addon_choices = self::addon_data_choices( $assoc_args );
			// A --user without unfiltered_html imports at that user's trust level (L-9224).
			$result        = $importer->import(
				$file,
				$replace,
				! \PerfLocale\Strings\UntrustedTranslation::trusted(),
				// Shell access is the trust level: the flag is the confirmation the admin form's checkbox gives.
				[
					'allow_foreign_ids' => ! empty( $assoc_args['force'] ),
					'addon_choices'     => $addon_choices,
				]
			);
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( 'Import failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		// A warning, not a log line: a script expecting the file's configuration to apply must see that merge left it alone.
		if ( ! empty( $result['not_applied'] ) ) {
			\WP_CLI::warning( $this->merge_not_applied_message( array_map( 'strval', (array) $result['not_applied'] ) ) );
		}

		// WP-CLI may change a network-supplied provider address; set only when a filter or rule refused one.
		if ( ! empty( $result['address_notice'] ) ) {
			\WP_CLI::warning( $result['address_notice'] );
		}

		// What the import left out, kept or changed on purpose.
		foreach ( (array) ( $result['notes'] ?? [] ) as $note ) {
			\WP_CLI::warning( (string) $note );
		}

		if ( ! empty( $result['errors'] ) ) {
			foreach ( $result['errors'] as $error ) {
				\WP_CLI::warning( $error );
			}

			// Non-zero exit: `errors` holds real failures only (merge skips never land there), and a restore script reading only
			// the exit code must not see success after an import that changed nothing.
			\WP_CLI::error(
				sprintf(
					'Import finished with %d error(s). Imported: %d, Skipped: %d.',
					count( $result['errors'] ),
					$result['imported'],
					$result['skipped']
				)
			);
		}

		\WP_CLI::success(
			sprintf(
				'Import complete. Imported: %d, Skipped: %d.',
				$result['imported'] ?? 0,
				$result['skipped'] ?? 0
			)
		);
	}

	/**
	 * `--batch-size=<rows>` of `import` and `network-import`: the rows per piece for this command, in place of the
	 * perflocale/import/batch_size filter.
	 *
	 * @param array<string, string> $assoc_args Named args.
	 * @return void Ends the command with an error on a value that is not a
	 *              whole number from 50 to 5000.
	 */
	private static function apply_batch_size( array $assoc_args ): void {
		if ( ! isset( $assoc_args['batch-size'] ) ) {
			return;
		}

		$raw = (string) $assoc_args['batch-size'];
		$min = \PerfLocale\Admin\DataImporter::BATCH_SIZE_MIN;
		$max = \PerfLocale\Admin\DataImporter::BATCH_SIZE_MAX;

		if ( 1 !== preg_match( '/^[0-9]{1,9}$/', $raw ) || (int) $raw < $min || (int) $raw > $max ) {
			\WP_CLI::error( "Invalid --batch-size: use a whole number from {$min} to {$max}." );
		}

		$size = (int) $raw;

		add_filter( 'perflocale/import/batch_size', static fn(): int => $size, PHP_INT_MAX );
	}

	/**
	 * The `--addon-data` choices of `import`: null without the flag (all the file carries), [] for `none`.
	 *
	 * @param array<string, string> $assoc_args Named args.
	 * @return list<string>|null
	 * @throws \RuntimeException On a value that is not `addon_data`, a group key or `none`.
	 */
	private static function addon_data_choices( array $assoc_args ): ?array {
		if ( ! isset( $assoc_args['addon-data'] ) ) {
			return null;
		}

		$choices = [];

		foreach ( explode( ',', (string) $assoc_args['addon-data'] ) as $choice ) {
			$choice = trim( $choice );

			if ( '' !== $choice ) {
				$choices[] = $choice;
			}
		}

		if ( [ 'none' ] === $choices ) {
			return [];
		}

		foreach ( $choices as $choice ) {
			if ( ! \PerfLocale\Admin\DataExporter::is_addon_choice( $choice ) ) {
				throw new \RuntimeException( esc_html( "Unknown --addon-data value: {$choice}. Use addon_data, an add-on group key (owner/group) or none." ) );
			}
		}

		return $choices;
	}

	/**
	 * The warning printed when a merge left parts of the file unapplied: the configuration, the automation history, or both.
	 *
	 * @param array<int, string> $not_applied The import result's `not_applied`.
	 * @return string
	 */
	private function merge_not_applied_message( array $not_applied ): string {
		$lines = [];

		if ( [] !== array_diff( $not_applied, [ 'automation' ] ) ) {
			$lines[] = 'Settings, add-on settings, the add-on list and roles in the file were not applied: merge mode keeps this site\'s configuration. Run the import with --mode=replace to apply them (a file that carries only those sections deletes no rows).';
		}

		if ( in_array( 'automation', $not_applied, true ) ) {
			$lines[] = 'The automation history in the file was not applied: merge mode leaves it out. Run the import with --mode=replace to restore it.';
		}

		return implode( ' ', $lines );
	}



	/**
	 * Export every site's PerfLocale data into a single network-wide JSON.
	 *
	 * Iterates each site in the network with switch_to_blog(), runs the
	 * regular DataExporter against it, and concatenates the results under
	 * one envelope. Handy for backing up a translation network to one file.
	 * When a site cannot be exported, no file is written and an existing
	 * file at that path is kept.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Output file path.
	 *
	 * [--include-inactive]
	 * : Also export sites where the plugin isn't active. Default: skip them.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale network-export /tmp/network.json
	 *
	 * @subcommand network-export
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Named args.
	 * @return void
	 * @throws \Throwable A failure while writing the file, after the partial file is deleted.
	 */
	public function network_export( array $args, array $assoc_args ): void {
		if ( ! is_multisite() ) {
			\WP_CLI::error( 'network-export requires a multisite install. Use `wp perflocale export` for single sites.' );
		}

		$file = $args[0] ?? '';

		if ( $file === '' ) {
			\WP_CLI::error( 'Usage: wp perflocale network-export <file> [--include-inactive]' );
		}

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			\WP_CLI::error( "Directory is not writable: {$dir}" );
		}

		$include_inactive = isset( $assoc_args['include-inactive'] );
		$plugin_basename  = plugin_basename( PERFLOCALE_FILE );

		// get_sites( number 0, this network, by id ) as a checked read: core's get_col() answers an unread list as "no sites".
		// Only the network WP-CLI points at (--url): other networks' sites would land under this network's url and plugin state.
		$db     = \PerfLocale\Admin\Typed::wpdb();
		$sql    = $db->prepare( 'SELECT blog_id FROM %i WHERE site_id = %d ORDER BY blog_id ASC', $db->blogs, get_current_network_id() );
		$listed = \PerfLocale\Database\Readback::select( $db, is_string( $sql ) ? $sql : null );

		if ( null === $listed || [] === $listed ) {
			\WP_CLI::error( "Network export not written: the list of sites could not be read. {$file} was left as it was." );
			return;
		}

		$site_ids   = array_map( static fn( array $row ): int => \PerfLocale\Util\Scalar::int( $row['blog_id'] ?? 0 ), $listed );
		$row_active = false;

		// Each site's "not network-active" from core is backed by the row core reads: a failed read is not "no".
		if ( ! $include_inactive ) {
			// Core's statement; the first row, as an uncached get_network_option() takes it; OR-ed with core's own answer below.
			$sql  = $db->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s AND site_id = %d', $db->sitemeta, 'active_sitewide_plugins', get_current_network_id() );
			$rows = \PerfLocale\Database\Readback::select( $db, is_string( $sql ) ? $sql : null );

			if ( null === $rows ) {
				\WP_CLI::error( "Network export not written: the network's active plugins could not be read. {$file} was left as it was." );
				return;
			}

			$meta       = $rows[0]['meta_value'] ?? null;
			$row_active = is_string( $meta ) && isset( ( (array) maybe_unserialize( $meta ) )[ $plugin_basename ] );
		}

		$exported_count = 0;
		$failed_sites   = [];

		// Each site's export is staged next to the target, in a folder only this user can open.
		$stage = self::private_stage( $dir );

		if ( null === $stage ) {
			\WP_CLI::error( "Failed to write to: {$file} (no private folder for the per-site files could be made in {$dir})." );
			return;
		}

		// A stream: each site's export is copied in byte for byte, never decoded (memory: one buffer), into a temp file
		// renamed over the target, so a crash never leaves a truncated file.
		$out_tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		$out = \PerfLocale\Admin\DataExporter::owner_only_file( $out_tmp, name: basename( $file ) );

		if ( false === $out ) {
			$cause = \PerfLocale\Util\OwnerOnlyFile::refusal( \PerfLocale\Admin\DataExporter::REFUSED_NEXT_STEP_NETWORK );
			self::drop_stage( $stage );
			\WP_CLI::error( "Failed to write to: {$file}" . ( '' === $cause ? '' : '. ' . $cause ) );
			return;
		}

		$ok   = true;
		$head = [
			'perflocale_export' => true,
			'network'           => true,
			'format_version'    => \PerfLocale\Admin\DataExporter::FORMAT_VERSION,
			'version'           => PERFLOCALE_VERSION,
			'exported_at'       => gmdate( 'c' ),
			'network_url'       => network_home_url(),
		];

		$write = static function ( string $bytes ) use ( $out, &$ok ): void {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write.
			if ( $ok && strlen( $bytes ) !== fwrite( $out, $bytes ) ) {
				$ok = false;
			}
		};

		$head_json = wp_json_encode( $head );
		$write( substr( (string) $head_json, 0, -1 ) . ",\n\"sites\": {" );

		$first = true;

		// Every switch_blog of the loop (restore and core's own switches too) runs this before core's reader (priority 1):
		// a cold load that does not run then finds no rows of the previous blog.
		$flush = static function () use ( $db ): void {
			$db->flush();
		};
		add_action( 'switch_blog', $flush, 0 );

		try {
			foreach ( $site_ids as $site_id ) {
				$site_id = (int) $site_id;
				switch_to_blog( $site_id );

				try {
					// As is_plugin_active(), from checked reads: an unread activation or address row is a failed site, never skipped.
					try {
						// Before the skip decision: a switch may have cached another blog's list for this one.
						$exporter = new \PerfLocale\Admin\DataExporter();
						$exporter->begin_options();
						$active = $include_inactive || is_plugin_active_for_network( $plugin_basename ) || $row_active || in_array( $plugin_basename, (array) \PerfLocale\Admin\ExportItems::option( 'active_plugins', [] ), true );

						// Roles only for a site that is exported: a skipped site's role row decides nothing.
						if ( $active ) {
							$exporter->begin_site();
						}

						$site_url = $active ? \PerfLocale\Admin\DataExporter::site_address() : '';
					} catch ( \RuntimeException $e ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The read's name, as the exporter logs it.
						error_log( 'PerfLocale network-export: ' . $e->getMessage() );
						\WP_CLI::warning( "Failed to export site {$site_id}." );
						$failed_sites[] = $site_id;
						continue;
					}

					if ( ! $active ) {
						\WP_CLI::log( "Skipping site {$site_id}: PerfLocale not active." );
						continue;
					}

					// The per-site export through the single-site exporter's checks into a staged file, then copied under sites[].
					$tmp   = $stage . "/site-{$site_id}.json";
					$bytes = $exporter->write_to_file( $tmp, [] );

					if ( $bytes === false || $bytes <= 0 ) {
						$cause = false === $bytes ? \PerfLocale\Util\OwnerOnlyFile::refusal() : '';
						\WP_CLI::warning( "Failed to export site {$site_id}." . ( '' === $cause ? '' : ' ' . $cause ) );
						wp_delete_file( $tmp );
						$failed_sites[] = $site_id;
						continue;
					}

					$left_out = $exporter->last_left_out_note();

					if ( '' !== $left_out ) {
						\WP_CLI::warning( "Site {$site_id}: " . self::printable( $left_out ) );
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read of the file written above.
					$in = fopen( $tmp, 'rb' );

					if ( ! $in ) {
						wp_delete_file( $tmp );
						\WP_CLI::warning( "Failed to read site {$site_id} export." );
						$failed_sites[] = $site_id;
						continue;
					}

					// From the producer of the per-site envelope's own `site_url`, the copy network-import reads; this outer one is for
					// operators reading the file.
					$write( ( $first ? "\n" : ",\n" ) . wp_json_encode( (string) $site_id ) . ': {"site_url": ' . wp_json_encode( $site_url ) . ', "export": ' );

					while ( $ok && ! feof( $in ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming copy.
						$chunk = fread( $in, 1048576 );

						if ( false === $chunk ) {
							$ok = false;
							break;
						}

						$write( $chunk );
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the fopen above.
					fclose( $in );
					wp_delete_file( $tmp );

					$write( '}' );
					$first = false;
					++$exported_count;
				} finally {
					restore_current_blog();
				}
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with owner_only_file().
			fclose( $out );
			wp_delete_file( $out_tmp );
			self::drop_stage( $stage );

			throw $e;
		} finally {
			remove_action( 'switch_blog', $flush, 0 );
		}

		self::drop_stage( $stage );
		$write( "\n}}\n" );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Streaming write.
		$ok = $ok && fflush( $out );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with owner_only_file().
		$ok = fclose( $out ) && $ok;

		// A backup missing sites never replaces the last good file (scripts read only the exit status).
		if ( [] !== $failed_sites ) {
			wp_delete_file( $out_tmp );
			\WP_CLI::error( sprintf( 'Network export not written: site(s) %1$s could not be exported. %2$s was left as it was.', implode( ', ', $failed_sites ), $file ) );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publish of the file written above.
		if ( ! $ok || ! rename( $out_tmp, $file ) ) {
			wp_delete_file( $out_tmp );
			\WP_CLI::error( "Failed to write to: {$file}" );
			return;
		}

		$bytes = (int) filesize( $file );
		$kb    = round( $bytes / 1024, 1 );
		\WP_CLI::success( "Network export: {$exported_count} site(s) → {$file} ({$kb} KB)." );
	}

	/**
	 * A new folder in $parent only this user can open, for network-export and network-import's per-site files (they hold
	 * unpublished text); null when it cannot be made.
	 *
	 * @param string $folder Folder to make it in.
	 * @return string|null
	 */
	private static function private_stage( string $folder ): ?string {
		$dir = rtrim( $folder, '/\\' ) . '/.perflocale-net-' . bin2hex( random_bytes( 6 ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged -- A private folder; WP_Filesystem cannot set 0700. The result is checked.
		if ( ! @mkdir( $dir, 0700 ) ) {
			return null;
		}

		// mkdir() applies the umask; 0700 is set whatever it is.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- See above.
		chmod( $dir, 0700 );

		return $dir;
	}

	/**
	 * Delete a private_stage() folder and the files left in it.
	 *
	 * @param string $dir The folder.
	 * @return void
	 */
	private static function drop_stage( string $dir ): void {
		foreach ( (array) glob( $dir . '/*' ) as $left ) {
			wp_delete_file( (string) $left );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Paired with private_stage().
		@rmdir( $dir );
	}

	/**
	 * Import a network-export JSON across the matching sites.
	 *
	 * For each site_id in the envelope, switches to that site and runs the
	 * DataImporter against its slice. A slice whose site does not exist on
	 * the receiving network, cannot be read or does not match its site counts
	 * as an error: the other sites are still imported, and the command ends
	 * with exit status 1. Restore a slice into another site with --site.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Input file path (network-export JSON).
	 *
	 * [--mode=<mode>]
	 * : merge or replace. Default: merge. Merge leaves each site's settings,
	 *   add-on settings, add-on list and roles as they are; replace applies the
	 *   slice's.
	 * ---
	 * default: merge
	 * options:
	 *   - merge
	 *   - replace
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation prompt shown in replace mode.
	 *
	 * [--site=<id>]
	 * : Restore only one source site_id (e.g. when migrating one site to a
	 *   smaller network). The CURRENT blog receives the data. An id that is
	 *   not a whole number, or has no slice in the file, is an error.
	 *
	 * [--force]
	 * : Import a slice even when its recorded site_url does not match the
	 *   target blog. Use only when the blog IDs are known-correct (e.g. after
	 *   a domain migration); by default a mismatched slice is skipped because
	 *   its translation links reference site-specific post/term IDs.
	 *   Addresses compare as host, port and path with the scheme ignored, so an
	 *   http-to-https move still matches while two installs that differ only by
	 *   port do not. The target is the blog's `home` option. A file written by
	 *   an older version from a front-end request may have recorded the address
	 *   of whichever language was active then, and needs this flag.
	 *
	 * [--batch-size=<rows>]
	 * : Rows the importer reads and checks per piece, from 50 to 5000, for
	 *   this run, in place of the perflocale/import/batch_size filter
	 *   (default 500). Larger pieces need fewer look-up queries; smaller ones
	 *   keep peak memory lower.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale network-import /tmp/network.json
	 * wp perflocale network-import /tmp/network.json --mode=replace
	 * wp perflocale network-import /tmp/network.json --site=42  # into current blog
	 *
	 * @subcommand network-import
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Named args.
	 * @return void
	 */
	public function network_import( array $args, array $assoc_args ): void {
		if ( ! is_multisite() && ! isset( $assoc_args['site'] ) ) {
			\WP_CLI::error( 'network-import on a single-site install requires --site=<id> to pick which slice to use.' );
		}

		$file = $args[0] ?? '';

		if ( $file === '' || ! file_exists( $file ) || ! is_readable( $file ) ) {
			\WP_CLI::error( 'File not readable. Usage: wp perflocale network-import <file> [--mode=replace] [--site=<id>]' );
		}

		if ( isset( $assoc_args['site'] ) && 1 !== preg_match( '/^[1-9][0-9]{0,18}$/', (string) $assoc_args['site'] ) ) {
			\WP_CLI::error( 'Invalid --site: use the site id of a slice in the file (a whole number).' );
		}

		self::apply_batch_size( $assoc_args );

		// Read in pieces: the structure indexed once, each slice copied into its own file for the importer. Never decoded whole.
		$reader = \PerfLocale\Admin\ImportReader::open( $file );

		if ( null === $reader ) {
			\WP_CLI::error( "Failed to read: {$file}" );
			return;
		}

		// The import's own limits (perflocale/import/quality_limits); of the envelope only network-export's keys are read.
		$limits = \PerfLocale\Admin\DataImporter::quality_limits();
		$bounds = \PerfLocale\Admin\DataImporter::reader_limits( $limits );

		$reader->limit( $bounds['max_captured_bytes'], $bounds['max_top_level_members'], $bounds['max_data_members'] );

		try {
			$reader->index_network(
				$bounds['max_section_bytes'],
				static fn( string $key ): bool => in_array( $key, [ 'perflocale_export', 'network', 'format_version', 'version', 'exported_at', 'network_url' ], true )
			);
		} catch ( \UnexpectedValueException $e ) {
			$reader->close();
			$over_a_limit = in_array( $e->getCode(), [ \PerfLocale\Admin\ImportReader::ERR_TOO_MUCH_KEPT, \PerfLocale\Admin\ImportReader::ERR_TOO_MANY_MEMBERS, \PerfLocale\Admin\ImportReader::ERR_TOO_MANY_DATA_MEMBERS ], true );

			\WP_CLI::error( $over_a_limit ? \PerfLocale\Admin\DataImporter::read_error_message( $e, $limits ) : 'File is not a valid network-export envelope: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) . '.' );
			return;
		}

		$envelope = $reader->envelope();
		$sites    = $reader->sites();

		if ( empty( $envelope['network'] ) || [] === $sites ) {
			$reader->close();
			\WP_CLI::error( 'File is not a network-export envelope (missing `network: true` or `sites`).' );
			return;
		}

		$mode    = $assoc_args['mode'] ?? 'merge';
		$replace = ( $mode === 'replace' );

		if ( $replace ) {
			// `--yes` (in the synopsis) reaches WP_CLI::confirm() through assoc_args, so scripted runs skip the prompt.
			\WP_CLI::confirm( 'Replace mode will WIPE matching data on every targeted site. Continue?', $assoc_args );
		}

		$only_site      = isset( $assoc_args['site'] ) ? (string) (int) $assoc_args['site'] : '';
		$forced         = ! empty( $assoc_args['force'] );
		$total_imported = 0;
		$total_errors   = 0;
		$matched        = false;
		$importer       = new \PerfLocale\Admin\DataImporter();

		// Each slice is staged in a folder only this user can open: it holds unpublished text.
		$stage = self::private_stage( get_temp_dir() );

		if ( null === $stage ) {
			$reader->close();
			\WP_CLI::error( 'No private folder for the per-site files could be made in the temp folder (' . get_temp_dir() . '). Set WP_TEMP_DIR to a writable folder.' );
			return;
		}

		try {
			$this->network_import_slices( $sites, $reader, $importer, $stage, $only_site, $forced, $replace, $bounds, $total_imported, $total_errors, $matched );
		} finally {
			self::drop_stage( $stage );
		}

		$reader->close();

		if ( $only_site !== '' && ! $matched ) {
			\WP_CLI::error( "The file has no slice for site {$only_site}. Nothing was imported." );
		}

		if ( $total_errors > 0 ) {
			// Counted: slices of absent sites, slices that could not be staged or read, row failures, address mismatches and
			// aborted slices; only a site without PerfLocale at export time has no slice. Non-zero means data did not land.
			\WP_CLI::error( "Network import finished with {$total_errors} error(s). Imported across sites: {$total_imported}." );
		}

		\WP_CLI::success( "Network import done. Imported across sites: {$total_imported}; total errors: {$total_errors}." );
	}

	/**
	 * The loop of network-import over the file's slices: each staged into $stage, checked and imported into its site.
	 *
	 * @param array                          $sites          The file's slices by source site id (ImportReader::sites()).
	 * @param \PerfLocale\Admin\ImportReader $reader         The open file.
	 * @param \PerfLocale\Admin\DataImporter $importer       Importer.
	 * @param string                         $stage          private_stage() folder.
	 * @param string                         $only_site      --site, or ''.
	 * @param bool                           $forced         --force.
	 * @param bool                           $replace        Replace mode.
	 * @param array<string, int>             $bounds         DataImporter::reader_limits().
	 * @param int                            $total_imported Rows imported; increased.
	 * @param int                            $total_errors   Errors; increased.
	 * @param bool                           $matched        Set when --site named a slice of the file.
	 * @phpstan-param array<array-key, array{offset: int|null, is_object: bool, site_url: mixed}> $sites
	 * @return void
	 */
	private function network_import_slices( array $sites, \PerfLocale\Admin\ImportReader $reader, \PerfLocale\Admin\DataImporter $importer, string $stage, string $only_site, bool $forced, bool $replace, array $bounds, int &$total_imported, int &$total_errors, bool &$matched ): void {
		foreach ( $sites as $source_site_id => $slice ) {
			if ( $only_site !== '' && (string) $source_site_id !== $only_site ) {
				continue;
			}

			$matched = true;

			if ( ! $slice['is_object'] ) {
				\WP_CLI::warning( "Site {$source_site_id} slice missing 'export'; skipping." );
				++$total_errors;
				continue;
			}

			// The slice copied into its own file (DataImporter reads a path in pieces); its address is read from that envelope.
			$tmp = $stage . "/site-{$source_site_id}.json";
			// copy_export() may fail before create(): the warning below must not repeat an earlier slice's refusal.
			\PerfLocale\Util\OwnerOnlyFile::forget();

			try {
				$staged = $reader->copy_export( $source_site_id, $tmp );
			} catch ( \UnexpectedValueException $e ) {
				$staged = false;
			}

			$slice_reader = $staged ? \PerfLocale\Admin\ImportReader::open( $tmp ) : null;
			$slice_env    = null;

			if ( null !== $slice_reader ) {
				$slice_reader->limit( $bounds['max_captured_bytes'], $bounds['max_top_level_members'], $bounds['max_data_members'] );

				try {
					$slice_reader->index( $bounds['max_section_bytes'], [ \PerfLocale\Admin\DataImporter::class, 'reads_member' ] );
					$slice_env = $slice_reader->envelope();
				} catch ( \UnexpectedValueException $e ) {
					// Not valid JSON: the import below refuses it and says so.
					$slice_env = [ '__invalid' => true ];
				} finally {
					$slice_reader->close();
				}
			}

			// A failed stage removed only its own file; anything else at $tmp is left for drop_stage().
			if ( null === $slice_env ) {
				\WP_CLI::warning( trim( "Failed to stage slice for site {$source_site_id}; skipping. " . \PerfLocale\Util\OwnerOnlyFile::refusal() ) );
				++$total_errors;
				continue;
			}

			if ( [] === $slice_env ) {
				wp_delete_file( $tmp );
				\WP_CLI::warning( "Site {$source_site_id} slice missing 'export'; skipping." );
				++$total_errors;
				continue;
			}

			// Single site with --site=<id>: into the current blog, no switch. Multisite without --site: the matching site id.
			$switched = false;

			if ( $only_site === '' ) {
				// get_blog_details() answers false after a failed lookup too (and caches it): one confirmed read of the row decides.
				$site_row = get_blog_details( (int) $source_site_id ) ? [ [] ] : self::blog_row( (int) $source_site_id );

				if ( null === $site_row || [] === $site_row ) {
					wp_delete_file( $tmp );
					\WP_CLI::warning(
						null === $site_row
							? sprintf( 'Site %d: could not confirm that the site exists; skipping. Run the import again.', (int) $source_site_id )
							: "Site {$source_site_id} doesn't exist on this network; skipping. To restore it into another site, run the import on that site with --site={$source_site_id}."
					);
					++$total_errors;
					continue;
				}
				switch_to_blog( (int) $source_site_id );
				$switched = true;
			}

			// Blog ids are matched by position and differ across networks, so the slice's address must match (DataImporter's
			// comparison); --force overrides for a domain-migrated network. No address is not checked; an unreadable one mismatches.
			$slice_url = $slice_env['site_url'] ?? null;
			$has_url   = isset( $slice_env['site_url'] ) && '' !== $slice_env['site_url'];

			// An unread target address is never a mismatch: the slice is skipped as failed, to run again.
			try {
				$verdict = \PerfLocale\Admin\DataImporter::bundle_matches_this_site( $slice_url );
			} catch ( \RuntimeException $e ) {
				\WP_CLI::warning( "Site {$source_site_id}: this site's address could not be read; skipping. Run the import again." );

				if ( $switched ) {
					restore_current_blog();
				}

				wp_delete_file( $tmp );
				++$total_errors;
				continue;
			}

			if ( ! $forced && ( false === $verdict || ( $has_url && null === $verdict ) ) ) {
				// The slice address as the file recorded it; the target as the comparison reads it (the raw `home` option).
				try {
					$target = \PerfLocale\Admin\DataExporter::site_address();
				} catch ( \RuntimeException $e ) {
					$target = '(unread)';
				}

				\WP_CLI::warning(
					sprintf(
						'Site %1$s: export site_url (%2$s) does not match target (%3$s); skipping. Pass --force if the blog IDs are correct (e.g. after a domain migration).',
						$source_site_id,
						is_string( $slice_url ) ? $slice_url : '(none)',
						$target
					)
				);

				if ( $switched ) {
					restore_current_blog();
				}

				wp_delete_file( $tmp );
				++$total_errors;
				continue;
			}

			try {
				// --force carries through (the check above already passed or was forced). A slice the database refused part-way is
				// rolled back, counted and its file dropped; the next site follows.
				try {
					$result = $importer->import( $tmp, $replace, ! \PerfLocale\Strings\UntrustedTranslation::trusted(), [ 'allow_foreign_ids' => $forced ] );
				} catch ( \RuntimeException $e ) {
					wp_delete_file( $tmp );
					\WP_CLI::warning( "Site {$source_site_id}: " . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
					++$total_errors;
					continue;
				}
				wp_delete_file( $tmp );

				$total_imported += (int) ( $result['imported'] ?? 0 );
				$total_errors   += count( $result['errors'] ?? [] );

				foreach ( $result['errors'] ?? [] as $err ) {
					\WP_CLI::warning( "Site {$source_site_id}: {$err}" );
				}

				if ( ! empty( $result['not_applied'] ) ) {
					\WP_CLI::warning( "Site {$source_site_id}: " . $this->merge_not_applied_message( array_map( 'strval', (array) $result['not_applied'] ) ) );
				}

				if ( ! empty( $result['address_notice'] ) ) {
					\WP_CLI::warning( "Site {$source_site_id}: " . $result['address_notice'] );
				}

				foreach ( (array) ( $result['notes'] ?? [] ) as $note ) {
					\WP_CLI::warning( "Site {$source_site_id}: " . (string) $note );
				}

				\WP_CLI::log(
					sprintf(
						'Site %s: %d imported, %d skipped, %d errors.',
						$source_site_id,
						(int) ( $result['imported'] ?? 0 ),
						(int) ( $result['skipped'] ?? 0 ),
						count( $result['errors'] ?? [] )
					)
				);
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Export string translations as a gettext PO file (one language).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Output PO path.
	 *
	 * --lang=<slug>
	 * : Target language slug (matches the language's slug column, e.g. `fr`).
	 *
	 * [--domain=<domain>]
	 * : Restrict export to one translation domain. Default: all domains.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale po-export /tmp/fr.po --lang=fr
	 * wp perflocale po-export /tmp/fr-myplugin.po --lang=fr --domain=my-plugin
	 *
	 * @subcommand po-export
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Named args.
	 * @return void
	 */
	public function po_export( array $args, array $assoc_args ): void {
		$file   = $args[0] ?? '';
		$lang   = $assoc_args['lang'] ?? '';
		$domain = $assoc_args['domain'] ?? '';

		if ( $file === '' || $lang === '' ) {
			\WP_CLI::error( 'Usage: wp perflocale po-export <file> --lang=<slug> [--domain=<domain>]' );
		}

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			\WP_CLI::error( "Directory is not writable: {$dir}" );
		}

		$report = [];
		$bytes  = \PerfLocale\Admin\PoSync::export_to_file( $file, $lang, $domain, $report );

		if ( $bytes === false ) {
			\WP_CLI::error( "PO export failed (unknown lang slug, database read error or write error): {$file}" );
		}

		// Both leave the .po valid (warnings), but the damage appears only when the file is imported back.
		if ( ! empty( $report['dup_groups'] ) ) {
			\WP_CLI::warning(
				sprintf(
					'%1$d duplicate msgctxt/msgid pair(s) covering %2$d strings: a PO file cannot hold two entries with the same key, so re-importing this file will merge them and one string becomes unreachable through PO.',
					(int) $report['dup_groups'],
					(int) $report['dup_rows']
				)
			);
		}

		if ( ! empty( $report['unhashable'] ) ) {
			\WP_CLI::warning(
				sprintf(
					'%1$d of %2$d strings will not round-trip: their stored hash was not computed from the text now in the row, so re-importing creates a new row instead of updating theirs. Serving is unaffected. First ids: %3$s',
					(int) $report['unhashable'],
					(int) $report['rows'],
					implode( ', ', array_map( 'intval', (array) $report['unhashable_ids'] ) )
				)
			);
		}

		if ( ! empty( $report['forms_not_written'] ) ) {
			\WP_CLI::warning(
				sprintf(
					'%1$d plural string(s) have plural forms that are not in this file: their singular string could not be identified, or the language has fewer plural forms. Importing this file keeps those forms as they are. First ids: %2$s',
					(int) $report['forms_not_written'],
					implode( ', ', array_map( 'intval', (array) $report['forms_not_written_ids'] ) )
				)
			);
		}

		$kb = round( ( (int) $bytes ) / 1024, 1 );
		\WP_CLI::success( "PO exported to {$file} ({$kb} KB)." );
	}

	/**
	 * Text from a file, for the terminal: a control or text-direction character could hide or rewrite the line.
	 *
	 * @param string $text Text, UTF-8.
	 * @return string With "?" for each; '?' alone when it is not UTF-8.
	 */
	private static function printable( string $text ): string {
		return preg_replace( '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '?', $text ) ?? '?';
	}

	/**
	 * Import string translations from a gettext PO file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Input PO path.
	 *
	 * --lang=<slug>
	 * : Target language slug.
	 *
	 * [--replace]
	 * : Delete this language's translations that are not in the file, only in the text domains the file contains.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt that --replace shows when it deletes something.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale po-import /tmp/fr.po --lang=fr
	 * wp perflocale po-import /tmp/fr.po --lang=fr --replace --yes
	 *
	 * @subcommand po-import
	 * @param array<int,string>    $args       Positional args.
	 * @param array<string,string> $assoc_args Named args.
	 * @return void
	 */
	public function po_import( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';
		$lang = $assoc_args['lang'] ?? '';

		if ( $file === '' || $lang === '' ) {
			\WP_CLI::error( 'Usage: wp perflocale po-import <file> --lang=<slug> [--replace]' );
		}

		if ( ! file_exists( $file ) || ! is_readable( $file ) ) {
			\WP_CLI::error( "File not found: {$file}" );
		}

		$replace = isset( $assoc_args['replace'] );
		// A --user without unfiltered_html imports at that user's trust level (L-9224).
		$sanitize  = \PerfLocale\Strings\UntrustedTranslation::trusted() ? null : [ \PerfLocale\Strings\UntrustedTranslation::class, 'clean' ];
		$confirmed = ! empty( $assoc_args['yes'] );
		$plan      = [];

		// Asked with what the plan counts, and only when something goes; the import then deletes exactly that or nothing.
		if ( $replace && ! $confirmed ) {
			$plan = \PerfLocale\Admin\PoSync::import_from_file( $file, $lang, true, $sanitize, [], true );

			if ( isset( $plan['unlisted'], $plan['links'], $plan['domains'], $plan['language'] ) ) {
				$confirmed = [
					'unlisted' => $plan['unlisted'],
					'links'    => $plan['links'],
					'domains'  => $plan['domains'],
					'language' => $plan['language'],
				];
				$where     = 'in these text domains: ' . self::printable( implode( ', ', $plan['domains'] ) ) . '. Continue?';

				if ( $plan['unlisted'] > 0 ) {
					\WP_CLI::confirm( "Replace mode will delete {$plan['unlisted']} {$lang} translation(s) that are not in the file, {$where}", $assoc_args );
				} elseif ( $plan['links'] > 0 ) {
					\WP_CLI::confirm( "Replace mode will remove {$plan['links']} {$lang} \"translated\" mark(s) without a translation that are not in the file, {$where}", $assoc_args );
				}
			}
		}

		// A plan that could not count is the answer: its errors, and exit code 1.
		/** @var array{imported: int, skipped: int, errors: array<int, string>, inserted: int, updated: int, unchanged: int, no_translation: int, fuzzy_skipped: int, total_entries: int, sanitized: int, sanitized_empty: int, unlisted?: int, links?: int, domains?: list<string>, language?: int, note?: string, kept_forms?: string} $result Never the empty first plan: an unconfirmed Replace asked for one. */
		$result = $replace && false === $confirmed ? $plan : \PerfLocale\Admin\PoSync::import_from_file( $file, $lang, $replace, $sanitize, [], false, $confirmed );

		// These lines name domains of the file too.
		foreach ( $result['errors'] as $err ) {
			\WP_CLI::warning( self::printable( $err ) );
		}

		if ( isset( $result['note'] ) ) {
			\WP_CLI::warning( self::printable( $result['note'] ) );
		}

		if ( isset( $result['kept_forms'] ) ) {
			\WP_CLI::warning( $result['kept_forms'] );
		}

		if ( isset( $result['unlisted'] ) ) {
			\WP_CLI::warning( 'What this import deletes has changed since the question. Run the command again.' );
		}

		// As `wp perflocale import`: an unreadable PO that changed nothing must not exit 0.
		if ( ! empty( $result['errors'] ) ) {
			\WP_CLI::error(
				sprintf(
					'PO import finished with %d error(s). Imported: %d, Skipped: %d.',
					count( $result['errors'] ),
					$result['imported'],
					$result['skipped']
				)
			);
		}

		\WP_CLI::success(
			sprintf(
				'PO import complete. Imported: %d, Skipped: %d.',
				$result['imported'],
				$result['skipped']
			)
		);
	}

	// =========================================================================
	// Migrate
	// =========================================================================

	/**
	 * Migrate translation data from another plugin.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Source plugin (wpml, polylang, translatepress).
	 *
	 * [--dry-run]
	 * : Check the languages and whether the import would run, not each item. Makes no changes.
	 *
	 * [--yes]
	 * : Skip the "this cannot be undone" confirmation prompt.
	 *
	 * [--force-restart]
	 * : Clear the migration source-map for <source> before importing. Use
	 * after a deliberate DB restore to a known-good pre-migration state
	 * when you want re-import to allocate fresh translation_groups rather
	 * than reuse mappings from the prior run. WITHOUT this flag, re-import
	 * looks up the existing (migration_type, source_key) → group_id
	 * mapping and reuses it (the disaster-recovery default) - running
	 * --force-restart on a database whose translation_groups already
	 * point at the source plugin's data WILL orphan those groups.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale migrate wpml
	 * wp perflocale migrate polylang
	 * wp perflocale migrate translatepress
	 * wp perflocale migrate translatepress --dry-run
	 * wp perflocale migrate polylang --yes
	 * wp perflocale migrate wpml --force-restart --yes
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function migrate( array $args, array $assoc_args ): void {
		$source        = strtolower( $args[0] ?? '' );
		$dry_run       = isset( $assoc_args['dry-run'] );
		$force_restart = isset( $assoc_args['force-restart'] );
		$cache         = $this->plugin->get( 'cache' );

		$importer = match ( $source ) {
			'wpml' => new \PerfLocale\Migration\WpmlImporter( $cache ),
			'polylang' => new \PerfLocale\Migration\PolylangImporter( $cache ),
			'translatepress' => new \PerfLocale\Migration\TranslatePressImporter( $cache ),
			default => null,
		};

		if ( $importer === null ) {
			\WP_CLI::error( "Unknown source: {$source}. Available: wpml, polylang, translatepress" );
		}

		if ( ! $importer->can_import() ) {
			\WP_CLI::error( ucfirst( $source ) . ' data not detected. Make sure the plugin was active and has translation data.' );
		}

		// A non-default language conflict policy is announced before anything runs.
		$policy_line = $source === 'polylang' ? \PerfLocale\Migration\PolylangImporter::policy_line( \PerfLocale\Migration\PolylangImporter::conflict_policies() ) : '';

		if ( $policy_line !== '' ) {
			\WP_CLI::warning( $policy_line );
		}

		if ( $dry_run ) {
			\WP_CLI::log( "Dry run - checking {$source} data..." );
			if ( $force_restart ) {
				\WP_CLI::log( '(--force-restart would also clear the source-map for this importer.)' );
			}

			$this->migrate_dry_run( $source, $importer );
			return;
		}

		\WP_CLI::confirm( "Migrate translation data from {$source}? This cannot be undone.", $assoc_args );

		// --force-restart: clear this importer's source map so groups are created fresh ('translatepress' is stored as 'trp'),
		// inside the import lock (clearing under a running import would orphan its groups).
		$before = null;

		if ( $force_restart ) {
			$before = static function () use ( $source ): void {
				$migration_type = $source === 'translatepress' ? 'trp' : $source;
				$source_map     = new \PerfLocale\Database\Repository\MigrationSourceMapRepository();
				$cleared        = $source_map->delete_for_type( $migration_type );
				\WP_CLI::log( sprintf( '--force-restart: cleared %d source-map row(s) for %s.', $cleared, $source ) );

				// TranslatePress also keeps a resume checkpoint: without clearing it a re-import skips every post below it.
				if ( $source === 'translatepress' ) {
					delete_option( \PerfLocale\Migration\TranslatePressImporter::POST_CHECKPOINT_OPTION );
					\WP_CLI::log( '--force-restart: cleared TranslatePress post checkpoint.' );
				}
			};
		}

		\WP_CLI::log( "Migrating from {$source}..." );

		// The runner holds the import lock, runs the import and, unless refused, flushes what the admin migration jobs flush
		// (files-mode bundles included).
		$result = [];

		try {
			$result = \PerfLocale\Migration\MigrationRunner::import( $source, $cache, $before, null, ! \PerfLocale\Strings\UntrustedTranslation::trusted() );
		} catch ( \PerfLocale\Migration\MigrationLockedException $e ) {
			\WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}

		if ( ! empty( $result['errors'] ) ) {
			foreach ( \PerfLocale\Util\Scalar::strings( $result['errors'] ) as $error ) {
				\WP_CLI::warning( $error );
			}
		}

		foreach ( (array) ( $result['notices'] ?? [] ) as $notice ) {
			\WP_CLI::warning( is_string( $notice ) ? $notice : '' );
		}

		// Items the import read and left out, per reason, with examples.
		$skipped_lines = \PerfLocale\Migration\MigrationRunner::skipped_lines( $source, $result );

		// Then the root posts a language prefix takes.
		foreach ( array_merge( $skipped_lines, \PerfLocale\Migration\MigrationRunner::clash_lines( $result ) ) as $line ) {
			\WP_CLI::warning( $line );
		}

		if ( ! empty( $result['blocked'] ) ) {
			\WP_CLI::error( 'The import was refused and nothing was imported. Fix the problems above, then run it again (--dry-run shows the check).' );
		}

		$parts = [];

		if ( isset( $result['posts'] ) && $result['posts'] > 0 ) {
			$parts[] = "{$result['posts']} posts";
		}

		if ( isset( $result['terms'] ) && $result['terms'] > 0 ) {
			$parts[] = "{$result['terms']} terms";
		}

		if ( isset( $result['strings'] ) && $result['strings'] > 0 ) {
			$parts[] = "{$result['strings']} strings";
		}

		if ( isset( $result['slugs'] ) && $result['slugs'] > 0 ) {
			$parts[] = "{$result['slugs']} slugs";
		}

		$summary = ! empty( $parts ) ? implode( ', ', $parts ) : '0 items';

		// Part of the source was not imported: the rest is kept, and the run fails so scripts see it.
		if ( ! empty( $result['incomplete'] ) ) {
			\WP_CLI::log( "Imported: {$summary}." );
			\WP_CLI::error( 'The import did not finish: some data could not be read or written (see the warnings above). What it imported is kept. Run it again to import the rest.' );
		}

		// Polylang: items left out need attention; exit 0, but not a plain success.
		if ( $source === 'polylang' && $skipped_lines !== [] ) {
			\WP_CLI::warning( "Migration finished. Imported: {$summary}. Some Polylang items were not imported and need attention (see above)." );
			return;
		}

		\WP_CLI::success( "Migration complete. Imported: {$summary}." );
	}

	/**
	 * Print what an import would find and whether it would run: a row per source language, the problems, exit 0 (would
	 * run) or 1 (refused); a catch-up import that would run despite errors ends with a warning. Writes nothing, no lock.
	 *
	 * @param string $source   wpml, polylang or translatepress.
	 * @param object $importer The source's importer.
	 * @return void
	 */
	private function migrate_dry_run( string $source, object $importer ): void {
		if ( $importer instanceof \PerfLocale\Migration\WpmlImporter ) {
			$pre     = $importer->preflight();
			$default = (string) ( $pre['wpml']['default'] ?? '' );
			$locales = (array) ( $pre['wpml']['locales'] ?? [] );
			$content = (array) ( $pre['wpml']['content'] ?? [] );
		} else {
			$languages = $this->plugin->get( 'lang_repo' );
			$pre       = $source === 'polylang'
				? \PerfLocale\Migration\SourcePreflight::polylang( $languages )
				: \PerfLocale\Migration\SourcePreflight::translatepress( $languages );
			$default   = (string) $pre['default'];
			$locales   = (array) $pre['locales'];
			$content   = (array) $pre['content'];
		}

		$rows = [];

		foreach ( (array) $pre['map'] as $code => $slug ) {
			$code   = (string) $code;
			$rows[] = [
				'code'       => $code,
				'locale'     => (string) ( $locales[ $code ] ?? '' ),
				'items'      => (int) ( $content[ $code ] ?? 0 ),
				'perflocale' => $slug === null ? '' : (string) $slug,
				'status'     => $slug === null ? 'no match' : ( $code === $default ? 'default' : 'ok' ),
			];
		}

		if ( $rows !== [] ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'code', 'locale', 'items', 'perflocale', 'status' ] );
		}

		$blocking   = ! empty( $pre['blocking'] );
		$has_errors = false;

		foreach ( (array) $pre['problems'] as $problem ) {
			$has_errors = $has_errors || $problem['level'] === 'error';
			\WP_CLI::warning( ( $blocking && $problem['level'] === 'error' ? 'Error: ' : '' ) . $problem['message'] );
		}

		if ( $blocking ) {
			\WP_CLI::error( ucfirst( $source ) . ' data detected, but the import would be refused. Fix the errors above, then run it again.' );
		}

		\WP_CLI::log( 'This check covers the languages and whether the import would run, not each item: the import reports what it leaves out.' );

		// A catch-up import runs despite these: say what it would leave out.
		if ( $has_errors ) {
			$left_out = [];

			foreach ( (array) $pre['map'] as $code => $slug ) {
				$raw   = $content[ (string) $code ] ?? 0;
				$items = is_numeric( $raw ) ? (int) $raw : 0;

				if ( $slug === null && $items > 0 ) {
					$left_out[] = "{$items} items in {$code}";
				}
			}

			\WP_CLI::warning(
				ucfirst( $source ) . ' data detected. The import would run'
				. ( $left_out !== [] ? ' and skip ' . implode( ', ', $left_out ) . ' (no matching PerfLocale language)' : '' )
				. '. Fix the problems above first, or run without --dry-run to import the rest.'
			);
			return;
		}

		\WP_CLI::success( ucfirst( $source ) . ' data detected and ready to import. Run without --dry-run to proceed.' );
	}

	// =========================================================================
	// Health Check
	// =========================================================================

	/**
	 * Run database integrity checks.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Fix the issues found. The checks are listed first and you are asked to confirm, as rows are deleted.
	 *
	 * [--yes]
	 * : With --fix: skip the confirmation.
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale health-check
	 * wp perflocale health-check --fix
	 * wp perflocale health-check --fix --yes
	 *
	 * @subcommand health-check
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function health_check( array $args, array $assoc_args ): void {
		// --fix deletes rows: the report first, then one confirmation (--yes skips it), as the other destructive commands.
		if ( isset( $assoc_args['fix'] ) && empty( $assoc_args['yes'] ) ) {
			$fixable = $this->health_checks( false, true );

			if ( $fixable <= 0 ) {
				return;
			}

			\WP_CLI::confirm( "Fix the {$fixable} issue(s) listed above? The rows are deleted from the database and come back only from a backup.", $assoc_args );
			\WP_CLI::log( '' );
		}

		$this->health_checks( isset( $assoc_args['fix'] ), false );
	}

	/**
	 * The integrity checks; with $fix they repair. A $preview with issues --fix can repair prints no closing line.
	 *
	 * @param bool $fix     Repair.
	 * @param bool $preview The report before the confirmation of --fix.
	 * @return int Issues --fix can repair.
	 */
	private function health_checks( bool $fix, bool $preview ): int {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from Schema::table() are safe constants.
		global $wpdb;

		// The --fix DELETEs use one table each: the SQLite integration's 2.2.x legacy driver rejects `DELETE g FROM` and
		// mishandles a JOIN.

		$links_table   = Schema::table( 'translation_links' );
		$groups_table  = Schema::table( 'translation_groups' );
		$lang_table    = Schema::table( 'languages' );
		$strings_table = Schema::table( 'strings' );
		$issues        = 0;
		// Counted apart: --fix must not claim to have repaired what it cannot.
		$unfixable     = 0;

		\WP_CLI::log( 'Running PerfLocale health checks...' );
		\WP_CLI::log( '' );

		// Before any repair: the string-link repair below creates groups, so a table emptied by a part restore stays known.
		self::$empty_at_start = $fix ? self::empty_tables( [ 'posts', 'terms', $lang_table, $links_table, $strings_table, $groups_table ] ) : [];

		// First: check 1 removes replaced links that name no post, so they are listed before.
		$regenerate = $this->check_string_links( $fix, $issues, $unfixable );

		// 1. Post links whose post is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphaned_posts = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i l
				INNER JOIN %i g ON g.id = l.group_id AND g.type = 'post'
				LEFT JOIN %i p ON p.ID = l.object_id
				WHERE p.ID IS NULL",
				$links_table,
				$groups_table,
				$wpdb->posts
			)
		);

		if ( $orphaned_posts > 0 ) {
			\WP_CLI::warning( " Orphaned post links: {$orphaned_posts}" );
			$issues += $orphaned_posts;

			$refused = $fix ? self::fix_refusal( $orphaned_posts, "SELECT COUNT(*) FROM %i l INNER JOIN %i g ON g.id = l.group_id AND g.type = 'post'", [ $links_table, $groups_table ], 'post link', 'posts', $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Hardcoded cleanup query with no user input; table names from Schema::table().
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i
						WHERE group_id IN ( SELECT id FROM %i WHERE type = 'post' )
						AND object_id NOT IN ( SELECT ID FROM %i )",
						$links_table,
						$groups_table,
						$wpdb->posts
					)
				);
				\WP_CLI::log( " Fixed: removed {$orphaned_posts} orphaned post links." );
			}
		} else {
			\WP_CLI::log( ' Orphaned post links: 0 ✓' );
		}

		// 2. Term links whose term is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphaned_terms = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i l
				INNER JOIN %i g ON g.id = l.group_id AND g.type = 'term'
				LEFT JOIN %i t ON t.term_id = l.object_id
				WHERE t.term_id IS NULL",
				$links_table,
				$groups_table,
				$wpdb->terms
			)
		);

		if ( $orphaned_terms > 0 ) {
			\WP_CLI::warning( " Orphaned term links: {$orphaned_terms}" );
			$issues += $orphaned_terms;

			$refused = $fix ? self::fix_refusal( $orphaned_terms, "SELECT COUNT(*) FROM %i l INNER JOIN %i g ON g.id = l.group_id AND g.type = 'term'", [ $links_table, $groups_table ], 'term link', 'terms', $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Hardcoded cleanup query with no user input; table names from Schema::table().
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i
						WHERE group_id IN ( SELECT id FROM %i WHERE type = 'term' )
						AND object_id NOT IN ( SELECT term_id FROM %i )",
						$links_table,
						$groups_table,
						$wpdb->terms
					)
				);
				\WP_CLI::log( " Fixed: removed {$orphaned_terms} orphaned term links." );
			}
		} else {
			\WP_CLI::log( ' Orphaned term links: 0 ✓' );
		}

		// 3. Links to languages that do not exist.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bad_langs = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*)
				FROM %i l
				LEFT JOIN %i lang ON lang.id = l.language_id
				WHERE lang.id IS NULL',
				$links_table,
				$lang_table
			)
		);

		if ( $bad_langs > 0 ) {
			\WP_CLI::warning( " Links with invalid language: {$bad_langs}" );
			$issues += $bad_langs;

			$refused = $fix ? self::fix_refusal( $bad_langs, 'SELECT COUNT(*) FROM %i', [ $links_table ], 'translation link', $lang_table, $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Hardcoded cleanup query with no user input; table names from Schema::table().
				$wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE language_id NOT IN ( SELECT id FROM %i )',
						$links_table,
						$lang_table
					)
				);
				\WP_CLI::log( " Fixed: removed {$bad_langs} links with invalid languages." );
			}
		} else {
			\WP_CLI::log( ' Invalid language references: 0 ✓' );
		}

		// 4. Non-string groups without links (string groups are StringRepository's; briefly empty is valid there).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$empty_groups = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i g
				LEFT JOIN %i l ON l.group_id = g.id
				WHERE l.id IS NULL AND g.type != 'string'",
				$groups_table,
				$links_table
			)
		);

		if ( $empty_groups > 0 ) {
			\WP_CLI::warning( " Widow translation groups (non-string): {$empty_groups}" );
			$issues += $empty_groups;

			$refused = $fix ? self::fix_refusal( $empty_groups, "SELECT COUNT(*) FROM %i WHERE type != 'string'", [ $groups_table ], 'translation group', $links_table, $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Hardcoded cleanup query with no user input; table names from Schema::table().
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i WHERE type != 'string' AND id NOT IN ( SELECT group_id FROM %i )",
						$groups_table,
						$links_table
					)
				);
				\WP_CLI::log( " Fixed: removed {$empty_groups} widow groups." );
			}
		} else {
			\WP_CLI::log( ' Widow translation groups: 0 ✓' );
		}

		// 4b. String groups whose string is gone (no links; the widow check above skips them).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$orphan_string_groups = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i g
				WHERE g.type = 'string'
				AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.group_id = g.id )",
				$groups_table,
				$strings_table
			)
		);

		if ( $orphan_string_groups > 0 ) {
			\WP_CLI::warning( " Orphan string groups (no owning string): {$orphan_string_groups}" );
			$issues += $orphan_string_groups;

			$refused = $fix ? self::fix_refusal( $orphan_string_groups, "SELECT COUNT(*) FROM %i WHERE type = 'string'", [ $groups_table ], 'string group', $strings_table, $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM %i WHERE type = 'string' AND id NOT IN ( SELECT group_id FROM %i )",
						$groups_table,
						$strings_table
					)
				);
				\WP_CLI::log( " Fixed: removed {$orphan_string_groups} orphan string groups." );
			}
		} else {
			\WP_CLI::log( ' Orphan string groups: 0 ✓' );
		}

		// 5. Links whose group is gone (a direct DELETE that skipped the cascade).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$groupless_links = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*)
				FROM %i l
				LEFT JOIN %i g ON g.id = l.group_id
				WHERE g.id IS NULL',
				$links_table,
				$groups_table
			)
		);

		if ( $groupless_links > 0 ) {
			\WP_CLI::warning( " Orphan links (missing group): {$groupless_links}" );
			$issues += $groupless_links;

			$refused = $fix ? self::fix_refusal( $groupless_links, 'SELECT COUNT(*) FROM %i', [ $links_table ], 'translation link', $groups_table, $unfixable ) : false;

			if ( $fix && ! $refused ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Hardcoded cleanup query with no user input; table names from Schema::table().
				$wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE group_id NOT IN ( SELECT id FROM %i )',
						$links_table,
						$groups_table
					)
				);
				\WP_CLI::log( " Fixed: removed {$groupless_links} groupless orphan links." );
			}
		} else {
			\WP_CLI::log( ' Orphan links (missing group): 0 ✓' );
		}

		// 6. String links without a value (a save or run stopped between its link and value writes): reported only, as the
		// cell shows blank and a typed translation or a skip-existing MT run fills it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$valueless = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM %i l
				INNER JOIN %i g ON g.id = l.group_id AND g.type = 'string'
				WHERE NOT EXISTS ( SELECT 1 FROM %i st WHERE st.string_id = l.object_id AND st.language_id = l.language_id AND LENGTH( st.translation ) > 0 )",
				$links_table,
				$groups_table,
				Schema::table( 'string_translations' )
			)
		);

		if ( $valueless > 0 ) {
			\WP_CLI::warning( " String links without a translation: {$valueless}" );
			\WP_CLI::log( '   Not removed: type the translation on the Strings screen, or run machine translation with skip existing.' );
			$issues    += $valueless;
			$unfixable += $valueless;
		} else {
			\WP_CLI::log( ' String links without a translation: 0 ✓' );
		}

		\WP_CLI::log( '' );

		// 7. Strings whose `original` disagrees with `original_hash` (an old insert ran wp_kses_post() on it): a PO round trip
		// creates phantom rows. Only entity-encoded rows whose decoded hash matches are repaired; stripped text is reported.
		// Docs: docs-ai/11-code-rationale.md, "PerfLocaleCommand: translate and health-check".
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$string_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, domain, context, original, original_hash FROM %i', $strings_table )
		);

		$repairable = [];
		$damaged    = 0;

		foreach ( (array) $string_rows as $row ) {
			$stored = (string) $row->original_hash;

			// Either identity form: a row the identity switch-over has not moved yet agrees with its other-form hash.
			if ( in_array( $stored, \PerfLocale\Database\Repository\StringRepository::identity_hashes( (string) $row->domain, (string) $row->context, (string) $row->original ), true ) ) {
				continue;
			}

			$decoded = html_entity_decode( (string) $row->original, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( in_array( $stored, \PerfLocale\Database\Repository\StringRepository::identity_hashes( (string) $row->domain, (string) $row->context, $decoded ), true ) ) {
				$repairable[ (int) $row->id ] = $decoded;
			} else {
				++$damaged;
			}
		}

		unset( $string_rows );

		if ( $repairable !== [] || $damaged > 0 ) {
			\WP_CLI::warning( sprintf( ' Strings whose text disagrees with its hash: %d (%d repairable)', count( $repairable ) + $damaged, count( $repairable ) ) );
			$issues    += count( $repairable ) + $damaged;
			$unfixable += $damaged;

			if ( $damaged > 0 ) {
				\WP_CLI::log( sprintf( '   %d cannot be repaired (text was stripped, not encoded) - the next string scan re-adds them from source.', $damaged ) );
			}

			if ( $fix && $repairable !== [] ) {
				foreach ( $repairable as $id => $decoded ) {
					// Only `original`: the hash matches the live source already; recomputing it from damaged text would be wrong.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $strings_table, [ 'original' => $decoded ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
				}

				\WP_CLI::log( sprintf( '   Repaired %d string(s).', count( $repairable ) ) );
			}
		} else {
			\WP_CLI::log( ' Strings matching their hash: all ✓' );
		}

		if ( $preview && $issues > $unfixable ) {
			return $issues - $unfixable;
		}

		if ( $issues === 0 ) {
			// Name what was checked rather than certifying the whole database.
			\WP_CLI::success( 'All ten orphan, duplicate and string-integrity checks passed.' );
		} elseif ( $fix ) {
			$this->refresh_after_fix( $regenerate );

			$fixed = $issues - $unfixable;

			if ( $unfixable > 0 ) {
				\WP_CLI::success( "Fixed {$fixed} issue(s); {$unfixable} could not be repaired automatically (see above)." );
			} else {
				\WP_CLI::success( "Fixed {$issues} issues." );
			}
		} else {
			if ( $unfixable === $issues && $issues > 0 ) {
				\WP_CLI::warning( "Found {$issues} issue(s), none of which --fix can repair (see above)." );
			} else {
				\WP_CLI::warning( "Found {$issues} issues. Run with --fix to repair." );
			}
		}

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $issues - $unfixable;
	}

	/**
	 * Refuse a --fix DELETE by absence when the table it checks against is empty or unreadable, or when every row would
	 * go: an emptied or half-restored table makes every row look orphaned. A refusal is printed and counted unfixable.
	 *
	 * @param int                $count      Rows the check found.
	 * @param literal-string     $total_sql  COUNT(*) of the rows the DELETE chooses from, with %i placeholders.
	 * @param array<int, string> $total_args Its table names.
	 * @param string             $what       What a row is, for the message.
	 * @param string             $reference  The table the check reads presence from; 'posts' or 'terms' for WordPress's.
	 * @param int                $unfixable  Issues --fix cannot repair; increased on a refusal.
	 * @return bool Whether the fix was refused.
	 */
	private static function fix_refusal( int $count, string $total_sql, array $total_args, string $what, string $reference, int &$unfixable ): bool {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$reference = match ( $reference ) {
			'posts' => $wpdb->posts,
			'terms' => $wpdb->terms,
			default => $reference,
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The caller's fixed SQL; table names from Schema::table() and $wpdb.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Each caller passes a fixed COUNT(*) template.
		$total      = $wpdb->get_var( $wpdb->prepare( $total_sql, ...$total_args ) );
		$total_read = '' === $wpdb->last_error && is_numeric( $total );
		$has_rows   = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $reference ) );
		$ref_read   = '' === $wpdb->last_error;
		// phpcs:enable

		$at_start = array_key_exists( $reference, self::$empty_at_start ) ? self::$empty_at_start[ $reference ] : false;

		$reason = match ( true ) {
			! $total_read || ! $ref_read || null === $at_start => "the {$reference} table could not be read",
			null === $has_rows || true === $at_start           => "the {$reference} table is empty",
			$count >= (int) $total                             => "this would remove every {$what} ({$count})",
			default                                            => '',
		};

		if ( '' === $reason ) {
			return false;
		}

		\WP_CLI::warning( "   Not fixed: {$reason}. This usually means a table is empty or only partly restored. Finish the restore or check the database, then run the check again." );
		$unfixable += $count;

		return true;
	}

	/**
	 * Which tables are empty (true), hold rows (false) or could not be read (null), by name.
	 *
	 * @param array<int, string> $tables Table names; 'posts' or 'terms' for WordPress's.
	 * @return array<string, bool|null> By the resolved table name.
	 */
	private static function empty_tables( array $tables ): array {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$out = [];

		foreach ( $tables as $table ) {
			$table = 'posts' === $table ? $wpdb->posts : ( 'terms' === $table ? $wpdb->terms : $table );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A presence read of a fixed table.
			$row           = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) );
			$out[ $table ] = '' !== $wpdb->last_error ? null : null === $row;
		}

		return $out;
	}

	/**
	 * Flush the caches after health-check --fix wrote, and write the string files again when strings got links.
	 *
	 * @param bool $regenerate Whether string links were moved or written.
	 * @return void
	 */
	private function refresh_after_fix( bool $regenerate ): void {
		// The repairs' direct DELETEs bypass the repositories' invalidation: flush_all() (groups, eager map, translations).
		$cache = $this->plugin->get( 'cache' );

		if ( $cache instanceof \PerfLocale\Cache\CacheManager ) {
			$cache->flush_all();
		}

		// Strings got links: compiled files serve them only once written again.
		if ( $regenerate && $cache instanceof \PerfLocale\Cache\CacheManager ) {
			$settings = $this->plugin->get( 'settings' );

			if ( $settings instanceof \PerfLocale\Settings && 'files' === $settings->get( 'string_translation_mode' ) ) {
				( new \PerfLocale\Strings\TranslationFileGenerator( $cache ) )->generate_all();
			}

			/**
			 * Fires after `wp perflocale health-check --fix` linked strings.
			 *
			 * @hook perflocale/strings/changed
			 *
			 * @param string $origin What changed the strings ('health_check').
			 */
			do_action( 'perflocale/strings/changed', 'health_check' );
		}
	}

	/**
	 * String link checks: links a string import replaced (listed; checks 1 and 2 remove those naming nothing) and strings
	 * without their own string group (given one by --fix).
	 *
	 * @param bool $fix       Repair.
	 * @param int  $issues    Issues found; increased.
	 * @param int  $unfixable Issues --fix cannot repair; increased.
	 * @return bool Whether --fix moved or wrote string links.
	 */
	private function check_string_links( bool $fix, int &$issues, int &$unfixable ): bool {
		// SQLite: the engine is read before the repair class is named, so it is not loaded on MySQL.
		$sqlite_pending = defined( 'DB_ENGINE' ) && 'sqlite' === constant( 'DB_ENGINE' ) && \PerfLocale\Strings\SqliteGroupRepair::applies();
		$check          = new \PerfLocale\Strings\StringLinkCheck();

		try {
			$report = $check->run( $fix && ! $sqlite_pending );
			$slugs  = [] === $report['replaced'] && [] === $report['blocked'] ? [] : $check->language_slugs();
		} catch ( \RuntimeException $e ) {
			$done = $check->committed();

			// Committed repairs stay: refresh what they changed and name them.
			if ( $done['fixed'] > 0 ) {
				$this->refresh_after_fix( $done['moved'] + $done['linked'] > 0 );

				\WP_CLI::error( sprintf( 'Health check stopped: %1$s. Before it stopped, %2$d string(s) got their own translation group (%3$d link(s) moved, %4$d link(s) added). Run the check again.', rtrim( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), '.' ), $done['fixed'], $done['moved'], $done['linked'] ) );
			}

			\WP_CLI::error( 'Health check stopped: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );

			return false;
		}

		$replaced = $report['replaced'];

		if ( [] === $replaced ) {
			\WP_CLI::log( ' Post or term links replaced by a string import: 0 ✓' );
		} else {
			\WP_CLI::warning( ' Post or term links replaced by a string import: ' . count( $replaced ) );

			$reasons = [
				'string_group' => 'the id of a string in this group',
				'other_group'  => 'also linked in another group',
				'post_type'    => 'not the post type of the group',
			];
			$kept    = 0;

			foreach ( $replaced as $i => $row ) {
				$kept += in_array( 'missing', $row['flags'], true ) ? 0 : 1;

				if ( $i >= 20 ) {
					continue;
				}

				$why = array_map( static fn( string $flag ): string => 'missing' === $flag ? 'no such ' . $row['group_type'] : ( $reasons[ $flag ] ?? $flag ), $row['flags'] );

				\WP_CLI::log(
					sprintf(
						'   %1$s group #%2$d, %3$s: the link names #%4$d (%5$s); the group\'s other members: %6$s.',
						ucfirst( $row['group_type'] ),
						$row['group_id'],
						$slugs[ $row['language_id'] ] ?? '#' . $row['language_id'],
						$row['object_id'],
						implode( ', ', $why ),
						[] === $row['members'] ? 'none' : '#' . implode( ', #', $row['members'] )
					)
				);
			}

			if ( count( $replaced ) > 20 ) {
				\WP_CLI::log( sprintf( '   ... and %d more.', count( $replaced ) - 20 ) );
			}

			if ( $kept < count( $replaced ) ) {
				\WP_CLI::log( '   --fix removes the ones that name no post or term (counted under orphaned links below).' );
			}

			if ( $kept > 0 ) {
				\WP_CLI::log( '   The others name an existing post or term: --fix leaves them; check those groups by hand.' );
			}

			$issues    += $kept;
			$unfixable += $kept;
		}

		$needy = $report['missing'] + $report['not_string'] + $report['shared'] + $report['foreign_link'];

		if ( 0 === $needy ) {
			\WP_CLI::log( ' Strings without their own translation group: 0 ✓' );

			return false;
		}

		$issues += $needy;

		\WP_CLI::warning( sprintf( ' Strings without their own translation group: %1$d (group missing: %2$d, not a string group: %3$d, shared: %4$d, holds another item\'s link: %5$d)', $needy, $report['missing'], $report['not_string'], $report['shared'], $report['foreign_link'] ) );
		\WP_CLI::log( '   String ids: ' . implode( ', ', $report['sample'] ) . ( $needy > count( $report['sample'] ) ? sprintf( ' and %d more', $needy - count( $report['sample'] ) ) : '' ) . '.' );

		if ( ! $fix ) {
			return false;
		}

		if ( $sqlite_pending ) {
			\WP_CLI::log( '   Not fixed: the SQLite string-group repair has not finished. Run wp perflocale db-migrate, then this check again.' );
			$unfixable += $needy;

			return false;
		}

		\WP_CLI::log( sprintf( ' Fixed: gave %1$d string(s) their own translation group (%2$d link(s) moved, %3$d link(s) added).', $report['fixed'], $report['moved'], $report['linked'] ) );

		$blocked = count( array_unique( array_column( $report['blocked'], 'string' ) ) );

		foreach ( array_slice( $report['blocked'], 0, 20 ) as $b ) {
			\WP_CLI::log( sprintf( '   String #%1$d was not changed: string #%2$d would lose its %3$s translation, because its own link for that language is in group #%4$d.', $b['string'], $b['member'], $slugs[ $b['language'] ] ?? '#' . $b['language'], $b['link_group'] ) );
		}

		if ( null !== $report['engine'] ) {
			\WP_CLI::log( '   Fixing stopped: ' . $report['engine'] );
		}

		$db_failed = $report['failed'] - $blocked - ( null === $report['engine'] ? 0 : 1 );

		if ( $db_failed > 0 ) {
			\WP_CLI::log( sprintf( '   %d string(s) could not be changed (a database error; each was rolled back). Run the check again.', $db_failed ) );
		}

		$unfixable += null === $report['engine'] ? $report['failed'] : $needy - $report['fixed'];

		return $report['moved'] + $report['linked'] > 0;
	}

	// =========================================================================
	// Damaged block markup
	// =========================================================================

	/**
	 * List translations whose content has damaged block markup.
	 *
	 * Reads every post translation (a linked post whose language is not the
	 * default language) and reports the ones whose post_content holds escaped
	 * block-delimiter text (`&lt;!-- wp:`), block-delimiter text that is not a
	 * delimiter (a cut-off opener left as text) or unbalanced block
	 * delimiters, more of a kind than the default-language source holds, and
	 * blocks that lost comment attributes their source block has (a key the
	 * block editor would have kept). Each row names the first damaged spot.
	 * Changes no content or settings; reads in batches.
	 *
	 * With --fix, each listed translation is translated again from its
	 * source (machine translation, as `translate <source> --to=<lang>`) and
	 * written in place: same post, same slug. The plan is printed first; a
	 * translation with an update waiting for review, a password-protected
	 * source, or a person's edit since the last automatic write is skipped
	 * and named.
	 *
	 * Exit status: 0 when no translation is listed, 2 when translations are
	 * listed, 1 when the command cannot run. With --fix: 0, or 1 when a
	 * translation could not be repaired.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<slug>]
	 * : Only translations in this language.
	 *
	 * [--post-type=<type>]
	 * : Only translations of this post type.
	 *
	 * [--batch-size=<number>]
	 * : Translations read per query.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * [--fix]
	 * : Repair the listed translations: translate each again from its source and overwrite it in place. Needs
	 *   --user=<login> of a user who may use machine translation, translate and edit both posts.
	 *
	 * [--dry-run]
	 * : With --fix: print the plan and the characters it sends; change nothing.
	 *
	 * [--include-edited]
	 * : With --fix: also replace translations a person edited since the last automatic write.
	 *
	 * [--provider=<provider>]
	 * : With --fix: the machine translation provider (default: the one in the settings).
	 *
	 * [--yes]
	 * : With --fix: repair without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     # Every damaged translation
	 *     wp perflocale damaged-blocks
	 *
	 *     # What --fix would do for German, then do it
	 *     wp perflocale damaged-blocks --lang=de --fix --dry-run --user=admin
	 *     wp perflocale damaged-blocks --lang=de --fix --yes --user=admin
	 *
	 *     # German pages as JSON, for a script (exit status 2 when something is listed)
	 *     wp perflocale damaged-blocks --lang=de --post-type=page --format=json
	 *
	 * @subcommand damaged-blocks
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function damaged_blocks( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$langs  = $this->plugin->get( 'lang_repo' );

		if ( ! in_array( $format, [ 'table', 'csv', 'json' ], true ) ) {
			\WP_CLI::error( 'Unknown --format. Use table, csv or json.' );
		}

		if ( ! $langs instanceof LanguageRepository ) {
			\WP_CLI::error( 'The language repository is not available.' );
			return;
		}

		foreach ( [ 'dry-run', 'include-edited', 'provider' ] as $flag ) {
			if ( isset( $assoc_args[ $flag ] ) && ! isset( $assoc_args['fix'] ) ) {
				\WP_CLI::error( "--{$flag} works only with --fix." );
			}
		}

		if ( isset( $assoc_args['fix'] ) ) {
			( new DamagedBlocksFix() )->run( $langs, $assoc_args );
			return;
		}

		$batch     = (int) ( $assoc_args['batch-size'] ?? 200 );
		$lang_slug = sanitize_key( (string) ( $assoc_args['lang'] ?? '' ) );
		$post_type = sanitize_key( (string) ( $assoc_args['post-type'] ?? '' ) );

		// Page by page: one page of contents and rows in memory, rows printed as found.
		$rows = ( static function () use ( $langs, $batch, $lang_slug, $post_type ): \Generator {
			$cursor = 0;

			do {
				$page   = \PerfLocale\MachineTranslation\DamagedBlockScan::page( $langs, $cursor, $batch, $lang_slug, $post_type );
				$cursor = $page['next'];

				foreach ( $page['rows'] as $row ) {
					yield $row;
				}

				// What the page read leaves the runtime cache (no query).
				\PerfLocale\Cache\CacheManager::flush_runtime();
			} while ( null !== $cursor );
		} )();

		try {
			$listed = $this->print_rows( $format, $rows, [ 'post_id', 'language', 'source_id', 'issue', 'spot' ], 'No translation has damaged block markup.' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		// Listed translations end with status 2 (1 stays the error status), as stock-drift.
		if ( $listed > 0 ) {
			\WP_CLI::halt( 2 );
		}
	}

	// =========================================================================
	// Template reference backfill
	// =========================================================================

	/**
	 * Point the menus and synced patterns of translated templates and template parts at their language's translations.
	 *
	 * Runs the one-time update backfill again, inline: every template and
	 * template part linked in a language other than the default whose
	 * Navigation block or synced pattern still names the source-language menu
	 * or pattern that its original names too is pointed at that menu's or
	 * pattern's translation in its language, when the translation exists and
	 * the editor opens it. A reference changed in the Site Editor is kept.
	 * What a visitor sees does not change: the page already renders the
	 * translation. Records the backfill as done for this site.
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<number>]
	 * : Templates and template parts read per query (1-500).
	 * ---
	 * default: 50
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale template-refs-backfill
	 *
	 * @subcommand template-refs-backfill
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function template_refs_backfill( array $args, array $assoc_args ): void {
		$batch  = max( 1, min( 500, (int) ( $assoc_args['batch-size'] ?? 50 ) ) );
		$after  = 0;
		$totals = [
			'read'       => 0,
			'updated'    => 0,
			'references' => 0,
		];

		do {
			$page = \PerfLocale\Translation\TemplateBlockRefs::backfill_page( $after, $batch );

			if ( $page['error'] ) {
				\WP_CLI::error(
					$page['failed'] > 0
						? sprintf(
							'conflict' === $page['cause']
								? 'Template or template part #%1$d was edited at the same time and was not updated yet; %2$d read and %3$d updated so far. Run the command again. The backfill is not recorded as done.'
								: 'Template or template part #%1$d could not be saved because the database did not accept the change; %2$d read and %3$d updated so far. The backfill is not recorded as done.',
							$page['failed'],
							$totals['read'] + $page['read'],
							$totals['updated'] + $page['updated']
						)
						: sprintf( 'The templates and template parts after #%d could not be read (database error, or no default language); %d read and %d updated so far. The backfill is not recorded as done.', $after, $totals['read'], $totals['updated'] )
				);
				return;
			}

			$totals['read']       += $page['read'];
			$totals['updated']    += $page['updated'];
			$totals['references'] += $page['references'];
			$after                 = $page['next'];

			// The page's posts and meta leave the runtime cache: one page in memory.
			\PerfLocale\Background\MigrationCacheHelper::release_batch_memory();
		} while ( $after > 0 );

		update_option( \PerfLocale\Background\Jobs\TemplateRefsBackfillJob::OPTION, 'done:' . time(), true );

		\WP_CLI::success( sprintf( '%d template(s) and template part(s) read, %d updated, %d reference(s) pointed at a translation.', $totals['read'], $totals['updated'], $totals['references'] ) );
	}

	// =========================================================================
	// Stock drift
	// =========================================================================

	/**
	 * List language copies of a product whose stock differs, and align them.
	 *
	 * Inventory Sync keeps the language copies of a product as one stock. This
	 * reads every product translation group and lists the groups whose copies
	 * hold different stock quantities: products that manage their own stock,
	 * and each variation with its matching variation in every other language.
	 * Copies that do not manage their stock or are excluded from the sync are
	 * left out. Changes no content, settings or stock; reads in batches.
	 *
	 * With --fix, copies are changed through WooCommerce, so stock status and
	 * other plugins' stock hooks run as on any stock change. Exit status 2
	 * also when a dry run plans changes or a group is left as it was.
	 *
	 * Exit status: 0 when no copies differ, 2 when copies differ (listed),
	 * 1 when the command cannot run.
	 *
	 * ## OPTIONS
	 *
	 * [--product=<ids>]
	 * : Only these products: ids of any language copy, comma-separated, up to 500.
	 *
	 * [--fix]
	 * : Set each differing copy to the stock of the reference copy. Prints the plan; writes only with --yes.
	 *
	 * [--from=<from>]
	 * : The reference: default (the default-language copy) or an active language slug.
	 *
	 * [--yes]
	 * : Write the planned changes.
	 *
	 * [--batch-size=<number>]
	 * : Translation groups read per query (1-500).
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Every copy group whose stock differs
	 *     wp perflocale stock-drift
	 *
	 *     # As JSON, for a script (exit status 2 when something differs)
	 *     wp perflocale stock-drift --format=json
	 *
	 *     # The plan to set every copy to the German copy's stock (writes nothing)
	 *     wp perflocale stock-drift --fix --from=de
	 *
	 *     # Write it, for two products only
	 *     wp perflocale stock-drift --fix --from=de --yes --product=123,456
	 *
	 * @subcommand stock-drift
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function stock_drift( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$langs  = $this->plugin->get( 'lang_repo' );
		$fix    = ! empty( $assoc_args['fix'] );

		if ( ! in_array( $format, [ 'table', 'csv', 'json' ], true ) ) {
			\WP_CLI::error( 'Unknown --format. Use table, csv or json.' );
		}

		if ( ! $fix && ( isset( $assoc_args['yes'] ) || isset( $assoc_args['from'] ) ) ) {
			\WP_CLI::error( '--yes and --from need --fix.' );
			return;
		}

		$product_ids = [];

		if ( isset( $assoc_args['product'] ) ) {
			$product_ids = \PerfLocale\WooCommerce\StockAlignArgs::product_ids( array_map( 'trim', explode( ',', (string) $assoc_args['product'] ) ) );

			if ( $product_ids instanceof \WP_Error || [] === $product_ids ) {
				\WP_CLI::error( '--product must be a comma-separated list of 1 to 500 product ids.' );
				return;
			}
		}

		if ( ! $langs instanceof LanguageRepository ) {
			\WP_CLI::error( 'The language repository is not available.' );
			return;
		}

		$sync = class_exists( 'WooCommerce' ) ? \PerfLocale\WooCommerce\InventorySyncHooks::instance() : null;

		if ( null === $sync || ! $sync->sync_enabled() ) {
			\WP_CLI::error( 'Inventory Sync is not active on this site (WooCommerce, the WooCommerce add-on and its stock sync setting).' );
			return;
		}

		$no_locks = $fix ? \PerfLocale\WooCommerce\Api::lock_unavailable() : null;

		if ( null !== $no_locks ) {
			\WP_CLI::error( $no_locks->get_error_message() );
			return;
		}

		$batch     = is_numeric( $assoc_args['batch-size'] ?? 200 ) ? (int) ( $assoc_args['batch-size'] ?? 200 ) : 0;
		$group_ids = null;

		if ( [] !== $product_ids || $fix ) {
			try {
				$site = new \PerfLocale\WooCommerce\StockAlignSite( $sync );

				if ( [] !== $product_ids ) {
					$group_ids = $site->group_ids( $product_ids );
				}
			} catch ( \RuntimeException $e ) {
				\WP_CLI::error( 'The scan stopped because a database read failed. Run the command again.' );
				return;
			}

			if ( $group_ids instanceof \WP_Error ) {
				$data      = $group_ids->get_error_data();
				$variation = is_array( $data ) && is_int( $data['variation'] ?? null ) ? $data['variation'] : 0;

				\WP_CLI::error( '--product must be a comma-separated list of 1 to 500 product ids.' . ( $variation > 0 ? sprintf( ' #%d is a variation: pass its product ID.', $variation ) : '' ) );
				return;
			}

			if ( $fix ) {
				$this->stock_drift_fix( $site, $assoc_args, $format, $batch, $group_ids );
				return;
			}
		}

		$default = $langs->get_default();
		$default = null !== $default ? get_object_vars( $default ) : [];
		$default = isset( $default['id'] ) && is_numeric( $default['id'] ) ? (int) $default['id'] : 0;
		$groups  = 0;
		$started = time();

		// Page by page; every language, inactive too, read from the table (the repository's all-languages list is a
		// transient, a write without a persistent cache).
		$rules = new \PerfLocale\WooCommerce\StockMirrorRules( $sync );
		$rows  = ( static function () use ( $rules, $default, $batch, $group_ids, &$groups ): \Generator {
			$languages = \PerfLocale\WooCommerce\StockDriftScan::languages();
			$cursor    = 0;

			do {
				$page    = \PerfLocale\WooCommerce\StockDriftScan::page( $rules, $languages, $default, $cursor, $batch, $group_ids );
				$groups += $page['groups'];
				$cursor  = $page['next'];

				foreach ( $page['rows'] as $row ) {
					yield $row;
				}

				// What the page read leaves the runtime cache (no query).
				\PerfLocale\Cache\CacheManager::flush_runtime();
			} while ( null !== $cursor );
		} )();

		try {
			$listed = $this->print_rows( $format, $rows, [ 'group', 'product_id', 'parent_id', 'language', 'stock' ], 'No copy group has stock that differs.' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		if ( 0 === $listed ) {
			// A whole-site check without drift: a Site Health flag of copies that gave up is stale.
			if ( null === $group_ids ) {
				require_once dirname( __DIR__ ) . '/WooCommerce/StockDriftFlag.php';
				\PerfLocale\WooCommerce\StockDriftFlag::clear( null, [], $started );
			}

			return;
		}

		\WP_CLI::warning( 1 === $groups ? '1 copy group has stock that differs.' : sprintf( '%d copy groups have stock that differs.', $groups ) );
		\WP_CLI::halt( 2 );
	}

	/**
	 * `stock-drift --fix`: the plan (no --yes) or the alignment (--yes), a row per copy planned or changed and per group
	 * left or failed, printed at the end; after writes the rows so far print before an error, so no write goes unreported.
	 *
	 * @param \PerfLocale\WooCommerce\StockAlignSite $site       The site.
	 * @param array<string, string>                   $assoc_args Named args.
	 * @param string                                  $format     table, csv or json.
	 * @param int                                     $batch      Groups per page.
	 * @param list<int>|null                          $group_ids  Only these translation groups (null: all).
	 * @return void
	 */
	private function stock_drift_fix( \PerfLocale\WooCommerce\StockAlignSite $site, array $assoc_args, string $format, int $batch, ?array $group_ids ): void {
		$from = (string) ( $assoc_args['from'] ?? 'default' );
		$yes  = ! empty( $assoc_args['yes'] );

		if ( 'default' !== $from && ! in_array( $from, $site->active_slugs(), true ) ) {
			\WP_CLI::error( sprintf( '"%s" is not an active language. Use default or an active language slug.', $from ) );
			return;
		}

		if ( $batch < 1 || $batch > \PerfLocale\WooCommerce\StockDriftScan::MAX_BATCH ) {
			\WP_CLI::error( sprintf( '--batch-size must be between 1 and %d.', \PerfLocale\WooCommerce\StockDriftScan::MAX_BATCH ) );
			return;
		}

		$engine = $site->engine();
		$state  = [
			'copies' => 0,
			'groups' => [],
			'left'   => [],
			'failed' => false,
		];
		$run    = [
			'from'      => $site->reference( $from ),
			'dry_run'   => ! $yes,
			'batch'     => $batch,
			'group_ids' => $group_ids,
		];

		// One page of groups at a time: its rows are kept until printed.
		$rows = ( static function () use ( $engine, $run, $yes, &$state ): \Generator {
			$after = 0;

			do {
				$page = [];

				try {
					$out = $engine->run(
						$run + [ 'after' => $after ],
						static function ( array $row ) use ( &$page ): void {
							$page[] = self::stock_fix_row( $row );
						},
						static fn(): bool => true
					);
				} catch ( \RuntimeException $e ) {
					// A failing dry run prints nothing; after writes, the rows so far print first.
					if ( ! $yes ) {
						throw $e;
					}

					$state['failed'] = true;
					$out             = [ 'next' => null ];
				}

				foreach ( $page as $row ) {
					if ( 'planned' === $row['status'] || 'changed' === $row['status'] ) {
						++$state['copies'];
						$state['groups'][ $row['group'] ] = true;
					} else {
						$state['left'][ $row['group'] ] = true;
					}

					yield $row;
				}

				$after = $out['next'];
			} while ( null !== $after );
		} )();

		try {
			$this->print_rows( $format, $rows, [ 'group', 'product_id', 'parent_id', 'language', 'old', 'new', 'status', 'reason' ], 'No copy group has stock that differs.' );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		$copies = $state['copies'];
		$groups = count( $state['groups'] );
		$left   = count( $state['left'] );

		if ( $state['failed'] ) {
			\WP_CLI::error( sprintf( 'The alignment stopped because a database read failed, after %s aligned (listed above). Run the command again to finish.', 1 === $copies ? '1 copy was' : $copies . ' copies were' ) );
			return;
		}

		if ( ! $yes && $copies > 0 ) {
			\WP_CLI::warning( sprintf( 'Dry run: %s in %s would change. Run again with --yes to write them.', self::count_of( $copies, 'copy', 'copies' ), self::count_of( $groups, 'group', 'groups' ) ) );
		}

		if ( $yes && $copies > 0 && 'table' === $format ) {
			\WP_CLI::success( sprintf( '%s aligned in %s.', self::count_of( $copies, 'copy', 'copies' ), self::count_of( $groups, 'group', 'groups' ) ) );
		}

		if ( $left > 0 ) {
			\WP_CLI::warning( 1 === $left ? '1 group was left as it was (see the reason column). Run the command again to retry.' : sprintf( '%d groups were left as they were (see the reason column). Run the command again to retry.', $left ) );
		}

		if ( $left > 0 || ( ! $yes && $copies > 0 ) ) {
			\WP_CLI::halt( 2 );
		}
	}

	/**
	 * One `stock-drift --fix` row: old and new stock of a planned or changed copy; anchor and reason of a group left or
	 * failed.
	 *
	 * @param array{status: string, group: int, product_id: int, parent_id: int, language: string, old?: float, new?: float, reference?: int, code?: string, reason?: string} $row An engine row.
	 * @return array{group: int, product_id: int, parent_id: int, language: string, old: string, new: string, status: string, reason: string}
	 */
	private static function stock_fix_row( array $row ): array {
		$copy = 'planned' === $row['status'] || 'changed' === $row['status'];

		return [
			'group'      => $row['group'],
			'product_id' => $row['product_id'],
			'parent_id'  => $row['parent_id'],
			'language'   => $copy ? $row['language'] : '',
			'old'        => $copy ? (string) ( $row['old'] ?? 0.0 ) : '',
			'new'        => $copy ? (string) ( $row['new'] ?? 0.0 ) : '',
			'status'     => $row['status'],
			'reason'     => $copy ? '' : ( $row['reason'] ?? '' ),
		];
	}

	/**
	 * "1 copy" or "3 copies".
	 *
	 * @param int    $n    Count.
	 * @param string $one  Singular noun.
	 * @param string $many Plural noun.
	 * @return string
	 */
	private static function count_of( int $n, string $one, string $many ): string {
		return 1 === $n ? '1 ' . $one : $n . ' ' . $many;
	}

	/**
	 * Print a paged scan's rows as format_items() would, one page in memory: spooled (1 MB, then a temp file) and printed
	 * after the scan, so a failing scan prints nothing. Docs: docs-ai/11-code-rationale.md, "PerfLocaleCommand: printing
	 * paged scans".
	 *
	 * @param string                                      $format table, csv or json.
	 * @param \Generator<int, array<string, int|string>>  $rows   The rows, each holding $fields in that order.
	 * @param list<string>                                $fields Columns.
	 * @param string                                      $none   Success message a table with no row prints instead.
	 * @return int Rows printed.
	 */
	private function print_rows( string $format, \Generator $rows, array $fields, string $none ): int {
		$count = 0;

		// The scan runs to its first row; one that ended without a row cannot be traversed again.
		$rows->current();

		$rows = $rows->valid() ? $rows : [];

		$spool_failed = 'The rows could not be written to a temporary file; the temporary directory may be full. Free space there and run the command again.';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A memory stream that spills to a temporary file; WP_Filesystem has no streams.
		$spool = fopen( 'php://temp/maxmemory:' . MB_IN_BYTES, 'w+b' );

		if ( false === $spool ) {
			throw new \RuntimeException( esc_html( $spool_failed ) );
		}

		// Every spool step is checked: a lost row would print as a complete list without it.
		$put = static function ( $written ) use ( $spool_failed ): void {
			if ( false === $written ) {
				throw new \RuntimeException( esc_html( $spool_failed ) );
			}
		};

		// Each record written whole: a short write or an unmade temp file ends the command instead of cutting it.
		$write = static function ( string $bytes ) use ( $spool, $spool_failed ): void {
			while ( '' !== $bytes ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The stream opened above.
				$written = fwrite( $spool, $bytes );

				if ( false === $written || 0 === $written ) {
					throw new \RuntimeException( esc_html( $spool_failed ) );
				}

				$bytes = (string) substr( $bytes, $written );
			}
		};

		// A csv record encoded in memory as fputcsv() writes it, then written whole.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A memory stream; WP_Filesystem has no streams.
		$line = fopen( 'php://memory', 'w+b' );

		if ( false === $line ) {
			fclose( $spool ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The stream opened above.

			throw new \RuntimeException( esc_html( $spool_failed ) );
		}

		$csv = static function ( array $values, string $escape ) use ( $line, $write, $spool_failed ): void {
			/** @var array<int|string, bool|float|int|string|null> $values */
			if ( ! rewind( $line ) || ! ftruncate( $line, 0 ) || false === fputcsv( $line, $values, ',', '"', $escape ) || ! rewind( $line ) ) {
				throw new \RuntimeException( esc_html( $spool_failed ) );
			}

			$record = stream_get_contents( $line );

			if ( false === $record ) {
				throw new \RuntimeException( esc_html( $spool_failed ) );
			}

			$write( $record );
		};

		if ( 'csv' === $format || 'json' === $format ) {
			try {
				if ( 'csv' === $format ) {
					// As format_items() writes csv (WP_CLI\Utils\write_csv()), to the spool.
					$csv( self::csv_line( array_combine( $fields, $fields ), $fields ), '\\' );

					foreach ( $rows as $row ) {
						++$count;
						$csv( self::csv_line( $row, $fields ), '\\' );
					}
				} else {
					// As format_items() prints json: one array, no white space.
					$write( '[' );

					foreach ( $rows as $row ) {
						$write( ( $count++ > 0 ? ',' : '' ) . wp_json_encode( $row, JSON_PARTIAL_OUTPUT_ON_ERROR ) );
					}

					$write( ']' );
				}

				$size = ftell( $spool );
				$put( rewind( $spool ) ? $size : false );

				// csv goes to STDOUT and json through PHP's output, as format_items() sends them.
				$copied = 'csv' === $format ? stream_copy_to_stream( $spool, STDOUT ) : fpassthru( $spool );
				$put( $copied === $size ? $copied : false );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The streams opened above.
				fclose( $line );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The streams opened above.
				fclose( $spool );
			}

			return $count;
		}

		// As format_items() draws a table: colors off while it measures and prints.
		$runner = \WP_CLI::get_runner();
		$color  = is_object( $runner ) && method_exists( $runner, 'in_color' ) && true === $runner->in_color();
		$print  = static function ( $lines ): void {
			foreach ( is_array( $lines ) ? $lines : [] as $line ) {
				\WP_CLI::line( is_string( $line ) ? $line : '' );
			}
		};

		if ( $color ) {
			\cli\Colors::disable( true );
		}

		try {
			$table = new \cli\Table();
			$table->setHeaders( $fields );

			foreach ( $rows as $row ) {
				$values = array_values( $row );

				$table->addRow( $values );
				$csv( $values, '' );

				if ( 0 === ++$count % self::PRINT_PAGE ) {
					$table->setRows( [] );
				}
			}

			if ( 0 === $count ) {
				\WP_CLI::success( $none );

				return 0;
			}

			// The table without rows: its head (borders and headers), then its foot.
			$table->setRows( [] );
			$frame = $table->getDisplayLines();
			$frame = is_array( $frame ) ? array_values( $frame ) : [];
			$head  = 1 === count( $frame ) ? 1 : 3;

			$put( rewind( $spool ) );
			$print( array_slice( $frame, 0, $head ) );

			$read = 0;

			do {
				$page = [];

				while ( count( $page ) < self::PRINT_PAGE ) {
					$values = fgetcsv( $spool, null, ',', '"', '' );

					if ( ! is_array( $values ) ) {
						break;
					}

					$page[] = $values;
				}

				if ( [] === $page ) {
					break;
				}

				$read += count( $page );

				$table->setRows( $page );
				$all = $table->getDisplayLines();
				$all = is_array( $all ) ? array_values( $all ) : [];

				$print( array_slice( $all, $head, count( $all ) - count( $frame ) ) );
			} while ( count( $page ) === self::PRINT_PAGE );

			// Every row spooled was read back: a failed read is not the end.
			$put( $read === $count );
			$print( array_slice( $frame, $head ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The streams opened above.
			fclose( $line );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The streams opened above.
			fclose( $spool );

			if ( $color ) {
				\cli\Colors::enable( true );
			}
		}

		return $count;
	}

	/**
	 * One csv line of $fields as WP-CLI's write_csv() writes it: each value
	 * as a string, escaped by escape_csv_value() in the WP-CLI versions that
	 * have it.
	 *
	 * @param array<string, mixed> $row    Row.
	 * @param list<string>         $fields Columns.
	 * @return list<string>
	 */
	private static function csv_line( array $row, array $fields ): array {
		$line = [];

		foreach ( $fields as $field ) {
			$value  = $row[ $field ] ?? null;
			$value  = is_scalar( $value ) ? (string) $value : '';
			$escaped = function_exists( '\WP_CLI\Utils\escape_csv_value' ) ? \WP_CLI\Utils\escape_csv_value( $value ) : $value;
			$line[]  = is_string( $escaped ) ? $escaped : $value;
		}

		return $line;
	}

	// =========================================================================
	// Status
	// =========================================================================

	/**
	 * Show translation completeness overview: one row per language and content kind (posts, terms, strings).
	 *
	 * Published counts every live translation, outdated ones too; Needs Update counts every outdated one; Published But
	 * Outdated counts the live ones that need an update (in both). Translations whose original is not published are
	 * counted too; the Dashboard leaves them out.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Only this kind. Default: post and term rows (strings on request).
	 * ---
	 * options:
	 *   - post
	 *   - term
	 *   - string
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array<int, string>    $args Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$cache     = $this->plugin->get( 'cache' );
		$lang_repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$link_repo = new TranslationLinkRepository( $cache );
		$languages = $lang_repo->get_active();

		$items = [];
		$types = isset( $assoc_args['type'] ) ? [ (string) $assoc_args['type'] ] : [ 'post', 'term' ];

		foreach ( $languages as $lang ) {
			// One kind per row: string and term links never add to the post counts.
			foreach ( $types as $type ) {
				$counts = $link_repo->count_by_status( (int) $lang->id, '', $type );
				$both   = $counts['published_outdated'] ?? 0;

				unset( $counts['published_outdated'] );

				// A column for every status count_by_status() can return (string links carry 'translated'); a live outdated
				// translation is in Published and Needs Update, so Total counts it once. The overlap column goes last.
				$items[] = [
					'Language'               => $lang->name . ' (' . \PerfLocale\Helper::format_locale_as_bcp47( $lang->slug ) . ')',
					'Type'                   => $type,
					'Published'              => $counts['published'] ?? 0,
					'Translated'             => $counts['translated'] ?? 0,
					'Draft'                  => $counts['draft'] ?? 0,
					'Pending'                => $counts['pending'] ?? 0,
					'Needs Update'           => $counts['needs_update'] ?? 0,
					'Empty'                  => $counts['empty'] ?? 0,
					'Total'                  => array_sum( $counts ) - $both,
					'Published But Outdated' => $both,
				];
			}
		}

		$format = $assoc_args['format'] ?? 'table';

		\WP_CLI\Utils\format_items( $format, $items, [ 'Language', 'Type', 'Published', 'Translated', 'Draft', 'Pending', 'Needs Update', 'Empty', 'Total', 'Published But Outdated' ] );
	}

	/**
	 * Run any pending PerfLocale database schema migrations.
	 *
	 * Idempotent - safe to run multiple times. Useful for CI/CD pipelines
	 * or headless environments where wp-admin is never visited.
	 *
	 * Also runs the string identity update of the site to the end and prints one line per site: site id,
	 * phase, rows checked of the last string id, unverified and held rows. With unverified rows and --user set to an
	 * administrator, it also queues a full string scan.
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : On multisite, run the string identity update of each site in turn (the schema steps run for the current site).
	 *
	 * ## EXAMPLES
	 *
	 * wp perflocale db-migrate
	 * wp perflocale db-migrate --network
	 *
	 * @subcommand db-migrate
	 * @when after_wp_load
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 */
	public function db_migrate( array $args = [], array $assoc_args = [] ): void {
		try {
			// Every pending step at once, ignoring the retry backoff, and a re-check of the tables.
			$result = \PerfLocale\Database\UpgradeRunner::retry();
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Migration failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		if ( 'busy' === $result ) {
			\WP_CLI::error( 'Another request is running the PerfLocale upgrade. Run this command again in a few minutes.' );
			return;
		}

		if ( 'failed' === $result ) {
			foreach ( \PerfLocale\Database\UpgradeRunner::failures() as $failure ) {
				\WP_CLI::warning( (string) ( $failure['step'] ?? '' ) . ': ' . (string) ( $failure['error'] ?? '' ) );
			}

			if ( '' !== \PerfLocale\Database\UpgradeRunner::repair_error() ) {
				\WP_CLI::warning( 'Database tables check: ' . \PerfLocale\Database\UpgradeRunner::repair_error() );
			}

			\WP_CLI::error( 'The PerfLocale upgrade did not finish. Fix the cause above, then run this command again.' );
			return;
		}

		try {
			// SQLite only, the engine read before the repair class is named (nothing loaded on MySQL or MariaDB).
			$note = defined( 'DB_ENGINE' ) && 'sqlite' === constant( 'DB_ENGINE' ) ? $this->sqlite_group_repair() : '';
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Migration failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			return;
		}

		// Retry replaces any other key of another shape; a PRIMARY key with other columns needs a hand fix.
		foreach ( \PerfLocale\Database\UpgradeRunner::schema_report()['differ'] ?? [] as $name => [ $got, $expected ] ) {
			\WP_CLI::warning( sprintf( '%1$s has %2$s, expected %3$s. Change it in the database to the expected columns, for example drop it and run this command again to create it.', $name, $got, $expected ) );
		}

		// --network drives each site in turn; else the current site (--url). A failure exits non-zero.
		$failed = $this->str_ident_sites( isset( $assoc_args['network'] ) && is_multisite() ? array_map( 'intval', (array) get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) ) : [ get_current_blog_id() ] );

		if ( [] !== $failed ) {
			\WP_CLI::error( sprintf( 'The string identity update did not finish on site(s) %s (see the warnings above). Run this command again.', implode( ', ', $failed ) ) );
			return;
		}

		\WP_CLI::success( 'PerfLocale database migrations completed successfully.' . $note );
	}

	/**
	 * Run the identity switch-over of each site in turn and print its line; a site without PerfLocale's strings table
	 * is skipped with no state written there, and a failed site does not stop the others.
	 *
	 * @param array<int> $sites Blog ids.
	 * @return list<int> The sites where it did not finish.
	 */
	private function str_ident_sites( array $sites ): array {
		global $wpdb;

		$failed = [];

		if ( ! $wpdb instanceof \wpdb ) {
			return array_values( $sites );
		}

		foreach ( $sites as $site ) {
			$switched = $site !== get_current_blog_id();

			if ( $switched ) {
				switch_to_blog( $site );
			}

			try {
				$table = \PerfLocale\Database\Schema::table( 'strings' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				// With lower_case_table_names=1 the server answers in lower case.
				$here  = is_string( $found ) && 0 === strcasecmp( $found, $table );
				$ident = $here ? $this->str_ident_migrate() : sprintf( 'String identities, site %d: skipped (PerfLocale is not set up on this site).', $site );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}

			if ( '' === $ident ) {
				$failed[] = $site;
				continue;
			}

			\WP_CLI::log( $ident );
		}

		return $failed;
	}

	/**
	 * Run this site's string identity switch-over to `done` in the foreground, under the lock the background chain
	 * takes (another holder: retry for up to 20 s, then an error).
	 *
	 * @return string The site's result line; '' after a warning was printed.
	 */
	private function str_ident_migrate(): string {
		$waited = 0;

		// First: a return from 1.0.7.5 sends the site back to P1 before this run.
		\PerfLocale\Strings\StrIdentMigration::daily_check();

		// Runs of 10 s, as the chain's: each holds the shared lock well inside its TTL.
		do {
			$outcome = \PerfLocale\Strings\StrIdentMigration::drive( 10 );

			if ( 'busy' !== $outcome ) {
				$waited = 0;
			} elseif ( ++$waited > 20 ) {
				break;
			} else {
				sleep( 1 );
			}
		} while ( in_array( $outcome, [ 'more', 'busy' ], true ) );

		if ( 'done' !== $outcome ) {
			\WP_CLI::warning( sprintf( 'Site %d: ', get_current_blog_id() ) . ( 'busy' === $outcome ? 'the string identity update is running in another process (the background runner or another WP-CLI run).' : 'the string identity update stopped on a database error; nothing of the failed batch was kept.' ) );

			return '';
		}

		$status = \PerfLocale\Strings\StrIdentMigration::status();

		return sprintf( 'String identities, site %d: phase %s, rows %d of %d, unverified %d, held %d.', get_current_blog_id(), $status['phase'], $status['checked_id'], $status['last_id'], $status['unverified_n'], $status['held_n'] )
			. ( $status['unverified_n'] > 0 ? ' ' . $this->unverified_scan() : '' )
			. ( $status['held_n'] > 0 ? ' Held rows have a twin with its own translations: review them on the Strings screen.' : '' );
	}

	/**
	 * Queue the full string scan for the unverified rows; a job needs a manage_options user (--user).
	 *
	 * @return string The sentence for the site line.
	 */
	private function unverified_scan(): string {
		$job = \PerfLocale\Strings\StrIdentMigration::queue_scan_for_unverified();

		return 'In database mode unverified rows are not translated until they are stored again, for example by a string scan or an import. '
			. ( '' !== $job
				? sprintf( 'A full string scan was queued (job %s): wp perflocale jobs list.', $job )
				: ( current_user_can( 'manage_options' ) ? 'The string scan could not be queued: ' : 'No string scan was queued: run this command with --user=<administrator login>, or ' ) . 'use Scan for Strings on the Strings screen.' );
	}

	/**
	 * Run the SQLite string-group repair to the end, slice by slice; while another process holds it (the background job
	 * between slices) retry for up to 20 s, then stop with an error, never reporting an unfinished repair.
	 *
	 * @return string What the repair changed, for the success line ('' when
	 *                it had nothing to do).
	 *
	 * @throws \RuntimeException When a slice failed (it was rolled back), the
	 *                           check after the last slice failed, or another
	 *                           process holds the repair.
	 */
	private function sqlite_group_repair(): string {
		if ( ! \PerfLocale\Strings\SqliteGroupRepair::applies() ) {
			return '';
		}

		$shown  = -1;
		$waited = 0;

		do {
			$outcome = \PerfLocale\Strings\SqliteGroupRepair::run_slice( true );

			if ( 'busy' === $outcome['status'] ) {
				if ( $waited >= 20 ) {
					throw new \RuntimeException( 'The SQLite string-group repair is busy in another process (the background job, another WP-CLI run, or one that stopped less than 5 minutes ago). Nothing was repaired by this run; run this command again later.' );
				}

				sleep( 1 );
				++$waited;
				continue;
			}

			$waited = 0;

			// One line per 5 percent.
			if ( intdiv( $outcome['percent'], 5 ) > intdiv( max( 0, $shown ), 5 ) || -1 === $shown ) {
				\WP_CLI::log( sprintf( 'Repairing SQLite string groups: %d%%', $outcome['percent'] ) );
				$shown = $outcome['percent'];
			}
		} while ( in_array( $outcome['status'], [ 'more', 'busy' ], true ) );

		if ( 'complete' !== $outcome['status'] ) {
			return '';
		}

		return sprintf( ' SQLite string groups repaired: %d groups created, %d links moved, %d links written, %d empty groups deleted, %d links left where they were, %d translated pairs skipped.', $outcome['groups_created'], $outcome['links_moved'], $outcome['links_written'], $outcome['groups_deleted'], $outcome['links_left'], $outcome['pairs_skipped'] );
	}

	// =========================================================================
	// Background Jobs
	// =========================================================================

	/**
	 * Inspect and control background jobs.
	 *
	 * `run` runs one job in this WP-CLI process, without web time limits: a failed or canceled job is retried first.
	 * While it runs, other workers (WP-Cron, Action Scheduler) leave the job to it, so no DISABLE_WP_CRON is needed;
	 * should the process stop, the job goes back to them within 5 minutes.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand (list, get, run, cancel, retry, delete, pause, unpause, gc, resume).
	 *
	 * [<id>]
	 * : Job ID (required for get, run, cancel, retry, delete).
	 *
	 * [--status=<status>]
	 * : Filter list by status (queued, running, complete, failed, canceled).
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, yaml). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     # List all active jobs (queued or running)
	 *     wp perflocale jobs list
	 *
	 *     # List only failed jobs as JSON
	 *     wp perflocale jobs list --status=failed --format=json
	 *
	 *     # Show full state of one job
	 *     wp perflocale jobs get 5fc94964-29f6-4697-8c4e-64a8ffb5c72d
	 *
	 *     # Run (or retry and run) one job here until it ends
	 *     wp perflocale jobs run 5fc94964-29f6-4697-8c4e-64a8ffb5c72d
	 *
	 *     # Cancel / retry / delete
	 *     wp perflocale jobs cancel 5fc94964-29f6-4697-8c4e-64a8ffb5c72d
	 *     wp perflocale jobs retry  5fc94964-29f6-4697-8c4e-64a8ffb5c72d
	 *     wp perflocale jobs delete 5fc94964-29f6-4697-8c4e-64a8ffb5c72d
	 *
	 *     # Operator brake - stop the worker fleet without deactivating the plugin
	 *     wp perflocale jobs pause
	 *     wp perflocale jobs unpause
	 *
	 *     # Manual maintenance
	 *     wp perflocale jobs gc        # Run garbage collection now
	 *     wp perflocale jobs resume    # Re-enqueue queued/running jobs (post-reactivation recovery; skips running jobs whose worker lock is still held)
	 *
	 * @param array<int, string>    $args
	 * @param array<string, string> $assoc_args
	 * @return void
	 */
	public function jobs( array $args, array $assoc_args ): void {
		// CLI fires no admin_init: seed the recurring schedules here (idempotent), or jobs on a never-visited blog lack GC
		// and watchdog.
		if ( class_exists( '\\PerfLocale\\Bootstrap' )
			&& method_exists( '\\PerfLocale\\Bootstrap', 'ensure_recurring_schedules' )
		) {
			try {
				\PerfLocale\Bootstrap::ensure_recurring_schedules();
			} catch ( \Throwable $e ) {
				// Seeding failed: warn and go on, so jobs can still be inspected and canceled.
				\WP_CLI::warning( 'ensure_recurring_schedules failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			}
		}

		$subcommand = $args[0] ?? 'list';

		switch ( $subcommand ) {
			case 'list':
				$this->jobs_list( $assoc_args );
				break;
			case 'get':
				$this->jobs_get( $args[1] ?? '', $assoc_args );
				break;
			case 'cancel':
				$this->jobs_cancel( $args[1] ?? '' );
				break;
			case 'retry':
				$this->jobs_retry( $args[1] ?? '' );
				break;
			case 'run':
				$this->jobs_run( $args[1] ?? '' );
				break;
			case 'delete':
				$this->jobs_delete( $args[1] ?? '' );
				break;
			case 'pause':
				$this->jobs_pause( true );
				break;
			case 'unpause':
				$this->jobs_pause( false );
				break;
			case 'gc':
				$this->jobs_gc();
				break;
			case 'resume':
				$this->jobs_resume();
				break;
			default:
				\WP_CLI::error( "Unknown subcommand: {$subcommand}. Available: list, get, run, cancel, retry, delete, pause, unpause, gc, resume" );
		}
	}

	/**
	 * Print the active jobs as a table, JSON or CSV.
	 *
	 * @param array<string, string> $assoc_args
	 * @return void
	 */
	private function jobs_list( array $assoc_args ): void {
		$status_filter = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : '';
		$format        = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		// The status filter in SQL, so a status beyond the active-index cap is still found.
		$idx = \PerfLocale\Background\JobState::list_active( $status_filter );

		// Human values ("0%", "3 hours ago") in the table only; machine formats get an int and an ISO 8601 time.
		$is_table = ( 'table' === $format );

		$rows = [];
		foreach ( $idx as $job_id => $row ) {
			$status = (string) ( $row['status'] ?? 'unknown' );
			if ( $status_filter !== '' && $status !== $status_filter ) {
				continue;
			}
			$progress_raw = (int) ( $row['progress'] ?? 0 );
			$updated_raw  = (int) ( $row['updated_at'] ?? 0 );
			$rows[]       = [
				'id'         => (string) $job_id,
				'type'       => (string) ( $row['type'] ?? '' ),
				'status'     => $status,
				'progress'   => $is_table ? $progress_raw . '%' : $progress_raw,
				'updated_at' => $is_table
					? $this->format_time( $updated_raw )
					: ( $updated_raw > 0 ? gmdate( 'c', $updated_raw ) : '' ),
			];
		}

		if ( empty( $rows ) && in_array( $format, [ 'table' ], true ) ) {
			\WP_CLI::log( 'No jobs match.' );
			return;
		}

		if ( 'ids' === $format ) {
			// format_items() cannot render 'ids' from associative rows: emit the id column.
			\WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, [ 'id', 'type', 'status', 'progress', 'updated_at' ] );
	}

	/**
	 * Print one job's full state.
	 *
	 * @param string                $job_id
	 * @param array<string, string> $assoc_args
	 * @return void
	 */
	private function jobs_get( string $job_id, array $assoc_args ): void {
		if ( $job_id === '' ) {
			\WP_CLI::error( 'Job ID required. Usage: wp perflocale jobs get <id>' );
		}

		$state = \PerfLocale\Background\JobState::get( $job_id );

		if ( ! $state ) {
			\WP_CLI::error( "Job not found: {$job_id}" );
		}

		if ( is_array( $state['result'] ?? null ) ) {
			$state['result'] = \PerfLocale\Api\JobsController::shown_result( is_string( $state['type'] ?? null ) ? $state['type'] : '', $state['result'] );
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'yaml';

		if ( $format === 'json' ) {
			\WP_CLI::log( (string) wp_json_encode( $state, JSON_PRETTY_PRINT ) );
			return;
		}

		// A flat key: value list; args, log and result as one-line JSON.
		foreach ( $state as $k => $v ) {
			if ( is_array( $v ) ) {
				\WP_CLI::log( sprintf( '%-12s : %s', $k, wp_json_encode( $v ) ) );
			} else {
				\WP_CLI::log( sprintf( '%-12s : %s', $k, (string) $v ) );
			}
		}
	}

	/**
	 * Cancel a queued or running job and unschedule its worker event.
	 *
	 * @param string $job_id
	 * @return void
	 */
	private function jobs_cancel( string $job_id ): void {
		if ( $job_id === '' ) {
			\WP_CLI::error( 'Job ID required.' );
		}

		// As the REST cancel: a Retry cannot land between the status write and the cleanup.
		if ( ! \PerfLocale\Background\JobState::get( $job_id ) ) {
			\WP_CLI::error( "Job not found: {$job_id}" );
		}

		self::jobs_said( $job_id, \PerfLocale\Background\JobState::control( $job_id, static fn(): array => self::jobs_cancel_held( $job_id ) ) );
	}

	/**
	 * Cancel under the job's control lock.
	 *
	 * @param string $job_id
	 * @return array{0: string, 1: string} [ success|warning|error, message ]
	 */
	private static function jobs_cancel_held( string $job_id ): array {
		$state = \PerfLocale\Background\JobState::get( $job_id );

		if ( ! $state ) {
			return [ 'error', "Job not found: {$job_id}" ];
		}

		if ( ! in_array( (string) $state['status'], [ 'queued', 'running' ], true ) ) {
			return [ 'warning', "Job is in status '{$state['status']}' - only queued/running jobs can be canceled." ];
		}

		// The cancel is recorded before the event and locks go, as the REST cancel.
		if ( ! \PerfLocale\Background\JobState::cancel( $job_id ) ) {
			$latest = \PerfLocale\Background\JobState::get( $job_id );
			$status = $latest ? (string) $latest['status'] : '';

			if ( 'canceled' !== $status ) {
				if ( \PerfLocale\Background\JobState::is_terminal( $status ) ) {
					return [ 'warning', "Job is in status '{$status}' - only queued/running jobs can be canceled." ];
				}

				return [ 'error', "Could not cancel job {$job_id}: the database refused the status change. Nothing was changed." ];
			}
		}

		// A one-time job's dispatch state records the cancel.
		\PerfLocale\Background\OneTimeDispatch::job_ended( $job_id, is_string( $state['type'] ?? null ) ? $state['type'] : '', 'canceled' );

		\PerfLocale\Background\JobRunnerFactory::for_engine( (string) ( $state['engine'] ?? '' ) )->cancel( $job_id );

		if ( 'xliff_import' === ( $state['type'] ?? null ) ) {
			\PerfLocale\Background\Jobs\XliffImportJob::canceled( (array) ( $state['args'] ?? [] ) );
		}

		// Release both locks now, as the REST cancel: the type lock (30 min TTL) would hold every same-type dispatch in
		// backoff.
		\PerfLocale\Background\JobLock::release( $job_id );
		\PerfLocale\Background\JobLock::release_type( (string) $state['type'] );

		return [ 'success', "Canceled job {$job_id}" ];
	}

	/**
	 * Re-enqueue a failed or canceled job (reset, new worker event); a job still in flight is refused.
	 *
	 * @param string $job_id
	 * @return void
	 */
	private function jobs_retry( string $job_id ): void {
		if ( $job_id === '' ) {
			\WP_CLI::error( 'Job ID required.' );
		}

		// Reset and enqueue as one step against a Cancel.
		if ( ! \PerfLocale\Background\JobState::get( $job_id ) ) {
			\WP_CLI::error( "Job not found: {$job_id}" );
		}

		self::jobs_said( $job_id, \PerfLocale\Background\JobState::control( $job_id, static fn(): array => self::jobs_retry_held( $job_id ) ) );
	}

	/**
	 * Retry under the job's control lock.
	 *
	 * @param string $job_id
	 * @return array{0: string, 1: string} [ success|warning|error, message ]
	 */
	private static function jobs_retry_held( string $job_id ): array {
		$state = \PerfLocale\Background\JobState::get( $job_id );

		if ( ! $state ) {
			return [ 'error', "Job not found: {$job_id}" ];
		}

		if ( ! in_array( (string) $state['status'], [ 'failed', 'canceled' ], true ) ) {
			return [ 'warning', "Job is in status '{$state['status']}' - only failed/canceled jobs can be retried." ];
		}

		// The blog-id sentinel, so the worker reads the right blog's row (as the REST retry).
		$blog_id     = (int) ( $state['blog_id'] ?? 0 );
		$worker_args = \PerfLocale\Background\WorkerRegistry::with_blog_sentinel(
			(array) ( $state['args'] ?? [] ),
			$blog_id
		);

		$refused = \PerfLocale\Background\Dispatcher::retry_admission( $state );

		if ( null !== $refused ) {
			return [ 'error', wp_specialchars_decode( $refused->get_error_message(), ENT_QUOTES ) ];
		}

		// Only the row version checked above is reset, as the REST retry does.
		$version = $state['version'] ?? null;
		if ( ! is_int( $version ) || ! \PerfLocale\Background\JobState::reset_for_retry( $job_id, true, -1, -1, $version ) ) {
			$why = \PerfLocale\Background\JobState::retry_refused();
			return [ 'error', '' !== $why ? $why : "Could not reset job {$job_id} for retry (its state changed concurrently)." ];
		}

		/** @var non-empty-array<string, mixed>&array{type: string, hook: mixed, args?: array<string, mixed>} $state As JobState::hydrate() builds it. */
		\PerfLocale\Background\Dispatcher::before_retry( (string) $state['type'], (array) ( $state['args'] ?? [] ) );

		// Record the engine that re-queued (as WorkerRunner::schedule_recording_engine()), so cancel and is_scheduled probe
		// the right store.
		$runner = \PerfLocale\Background\JobRunnerFactory::pick();
		try {
			$runner->enqueue(
				(string) $state['hook'],
				$worker_args,
				$job_id
			);
		} catch ( \Throwable $e ) {
			// Same compensation as the REST retry.
			$message = sprintf(
				/* translators: %s is the runner's error message. */
				__( 'Failed to enqueue background job: %s', 'perflocale' ),
				\PerfLocale\Util\PathRedactor::redact( $e->getMessage() )
			);
			if ( \PerfLocale\Background\JobState::fail_queued( $job_id, $message ) ) {
				\PerfLocale\Background\JobState::fire_failed( $job_id, $message );
			}
			return [ 'error', wp_specialchars_decode( "Could not retry job {$job_id}. {$message}", ENT_QUOTES ) ];
		}
		\PerfLocale\Background\JobState::set_engine( $job_id, $runner->get_engine_name() );

		return [ 'success', "Retried job {$job_id}" ];
	}

	/**
	 * Print a held cancel's or retry's answer; null: another request holds the job's control lock.
	 *
	 * @param string                           $job_id
	 * @param array{0: string, 1: string}|null $said   [ success|warning|error, message ].
	 * @return void
	 */
	private static function jobs_said( string $job_id, ?array $said ): void {
		[ $kind, $message ] = $said ?? [ 'error', "Job {$job_id} is being changed by another request. Try again in a moment." ];

		if ( 'success' === $kind ) {
			\WP_CLI::success( $message );
		} elseif ( 'warning' === $kind ) {
			\WP_CLI::warning( $message );
		} else {
			\WP_CLI::error( $message );
		}
	}

	/**
	 * Run one job in this process until it ends (Background\CliLane); other workers leave it alone meanwhile.
	 *
	 * @param string $job_id Job ID.
	 * @return void
	 */
	private function jobs_run( string $job_id ): void {
		if ( $job_id === '' ) {
			\WP_CLI::error( 'Job ID required.' );
		}

		[ $completed, $message ] = \PerfLocale\Background\CliLane::run(
			$job_id,
			static function ( string $line ): void {
				\WP_CLI::log( $line );
			}
		);

		if ( ! $completed ) {
			\WP_CLI::error( wp_specialchars_decode( $message, ENT_QUOTES ) );
		}

		\WP_CLI::success( $message );
	}

	/**
	 * Whether the current user may delete a job, as the REST endpoint asks.
	 *
	 * @param array<string, mixed> $row Job row.
	 * @return bool
	 */
	private static function may_delete_job( array $row ): bool {
		return \PerfLocale\Background\JobAccess::may_handle( $row ) && \PerfLocale\Background\JobAccess::may_delete( $row );
	}

	/**
	 * Delete a finished job's row, as the REST endpoint: a queued or running job is refused (cancel it first, so its event
	 * is unscheduled).
	 *
	 * @param string $job_id
	 * @return void
	 */
	private function jobs_delete( string $job_id ): void {
		if ( $job_id === '' ) {
			\WP_CLI::error( 'Job ID required.' );
		}

		$state = \PerfLocale\Background\JobState::read( $job_id );

		if ( ! is_array( $state ) || [] === $state ) {
			\WP_CLI::error( false === $state ? __( 'Could not read or delete the job. Try again.', 'perflocale' ) : "Job not found: {$job_id}" );
			return;
		}

		// A named user (--user) follows the REST rule; without one the shell operator is trusted, as core.
		$may = get_current_user_id() > 0 ? self::may_delete_job( ... ) : null;

		$deleted = \PerfLocale\Background\JobState::delete_finished( $job_id, $may );
		/** @var array<string, mixed>|false|null $latest Refused: the reason comes from the row as it is now. */
		$latest = false === $deleted ? \PerfLocale\Background\JobState::read( $job_id ) : null;

		if ( null === $deleted || false === $latest ) {
			\WP_CLI::error( __( 'Could not read or delete the job. Try again.', 'perflocale' ) );
			return;
		}

		if ( ! $deleted ) {
			$state = $latest ?? $state;

			if ( null !== $may && ! $may( $state ) ) {
				\WP_CLI::error( 'Insufficient permissions.' );
				return;
			}

			\WP_CLI::warning(
				"Job is in status '{$state['status']}' - cancel it first ('wp perflocale jobs cancel {$job_id}') before deleting."
			);
			return;
		}

		\WP_CLI::success( "Deleted job {$job_id}" );
	}

	/**
	 * Set or clear background_paused.
	 *
	 * @param bool $paused True = pause, false = unpause.
	 * @return void
	 */
	private function jobs_pause( bool $paused ): void {
		if ( ! $this->plugin->get( 'settings' )->update( [ 'background_paused' => $paused ] ) && ! \PerfLocale\Settings::last_update_was_noop() ) {
			\WP_CLI::error( AddonSettingsCommand::refusal( 'background_paused' ) );
		}

		\WP_CLI::success(
			$paused
			? 'Queue paused. Workers will re-queue jobs every 5 minutes instead of running them.'
			: 'Queue unpaused. Workers will resume processing.'
		);
	}

	/**
	 * Run the daily GC sweep now.
	 *
	 * @return void
	 */
	private function jobs_gc(): void {
		$removed = \PerfLocale\Background\JobState::gc();
		\WP_CLI::success( sprintf( 'GC complete: %d job(s) pruned.', $removed ) );
	}

	/**
	 * Run the resume sweep by hand (when `perflocale_resume_jobs` was lost). A running job with a held lock is skipped and
	 * a follow-up sweep scheduled; after the lock's expiry (30 min default, 2 h exports and scans, 4 h imports and
	 * migrations) run it again, or cancel and retry. A data import that had started and lost its worker is marked failed
	 * instead (`jobs retry` runs it again).
	 *
	 * @return void
	 */
	private function jobs_resume(): void {
		$resumed = \PerfLocale\Background\Resumer::resume();
		\WP_CLI::success( sprintf( 'Resume complete: %d job(s) re-enqueued.', $resumed ) );
	}

	/**
	 * A unix time as "5 mins ago" for the table; "-" for 0.
	 *
	 * @param int $ts
	 * @return string
	 */
	private function format_time( int $ts ): string {
		if ( $ts <= 0 ) {
			return '-';
		}
		// max( 1, ... ) makes $diff at least 1, so " ago" always applies.
		return human_time_diff( $ts, time() ) . ' ago';
	}

	// =========================================================================
	// Circuit breakers
	// =========================================================================

	/**
	 * Inspect and manage PerfLocale circuit breakers.
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand to run.
	 * ---
	 * options:
	 *   - list
	 *   - status
	 *   - reset
	 * ---
	 *
	 * [<key>]
	 * : Breaker key (required for `status`; required for `reset` unless `--all`).
	 *   Examples: `mt_deepl`, `mt_wp_ai_client_openai`, `webhook_<uuid>`, `fx_sync`,
	 *   `geo_<provider>`. Use `wp perflocale breakers list`
	 *   to discover live keys.
	 *
	 * [--all]
	 * : With `reset`: close every currently-tracked breaker.
	 *
	 * [--format=<fmt>]
	 * : Output format for `list` / `status` (table, json, csv, yaml). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     # Show every tracked breaker + its state
	 *     wp perflocale breakers list
	 *
	 *     # Detailed status of one breaker
	 *     wp perflocale breakers status mt_deepl
	 *
	 *     # Force-close one breaker (after verifying the upstream is healthy)
	 *     wp perflocale breakers reset mt_deepl
	 *
	 *     # Force-close ALL breakers
	 *     wp perflocale breakers reset --all
	 *
	 *     # JSON output for dashboards / monitoring
	 *     wp perflocale breakers list --format=json
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Named args.
	 * @return void
	 */
	public function breakers( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\\PerfLocale\\Concurrency\\Breaker' ) ) {
			\WP_CLI::error( 'Breaker subsystem not loaded.' );
		}

		$subcommand = $args[0] ?? '';
		$key        = $args[1] ?? '';
		$format     = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$all_flag   = isset( $assoc_args['all'] );

		switch ( $subcommand ) {
			case 'list':
				$this->breakers_list( $format );
				return;

			case 'status':
				if ( $key === '' ) {
					\WP_CLI::error( 'Missing <key>. Example: wp perflocale breakers status mt_deepl' );
				}
				$this->breakers_status( $key, $format );
				return;

			case 'reset':
				if ( $all_flag ) {
					$this->breakers_reset_all();
					return;
				}
				if ( $key === '' ) {
					\WP_CLI::error( 'Missing <key>. Example: wp perflocale breakers reset mt_deepl  (or use --all)' );
				}
				$this->breakers_reset_one( $key );
				return;

			default:
				\WP_CLI::error( "Unknown subcommand: '{$subcommand}'. Available: list, status, reset" );
		}
	}

	/**
	 * `wp perflocale breakers list` body.
	 *
	 * @param string $format
	 * @return void
	 */
	private function breakers_list( string $format ): void {
		$all = \PerfLocale\Concurrency\Breaker::list_all();

		$rows = [];
		foreach ( $all as $key => $status ) {
			$rows[] = [
				'key'                => $key,
				'state'              => (string) ( $status['state'] ?? 'closed' ),
				'failures'           => (int) ( $status['failures'] ?? 0 ),
				'reason'             => (string) ( $status['reason'] ?? '' ),
				'opened_at'          => (int) ( $status['opened_at'] ?? 0 ) > 0
					? gmdate( 'Y-m-d H:i:s', (int) $status['opened_at'] )
					: '',
				'cooldown_remaining' => (int) ( $status['cooldown_remaining'] ?? 0 ),
			];
		}

		// Machine formats always emit something parseable, also when empty; the friendly line is for the table only.
		if ( $rows === [] && in_array( $format, [ 'table' ], true ) ) {
			\WP_CLI::success( 'No active breakers - system healthy.' );
			return;
		}

		\WP_CLI\Utils\format_items(
			$format,
			$rows,
			[ 'key', 'state', 'failures', 'reason', 'opened_at', 'cooldown_remaining' ]
		);
	}

	/**
	 * `wp perflocale breakers status <key>` body.
	 *
	 * @param string $key
	 * @param string $format
	 * @return void
	 */
	private function breakers_status( string $key, string $format ): void {
		$status = \PerfLocale\Concurrency\Breaker::status( $key );

		// An absent time: "-" in the table, empty in machine formats.
		$none = 'table' === $format ? '-' : '';

		$rows = [
			[
				'field' => 'key',
				'value' => $key,
			],
			[
				'field' => 'state',
				'value' => (string) ( $status['state'] ?? 'closed' ),
			],
			[
				'field' => 'failures',
				'value' => (string) ( (int) ( $status['failures'] ?? 0 ) ),
			],
			[
				'field' => 'reason',
				'value' => \PerfLocale\Util\Scalar::str( $status['reason'] ?? '' ),
			],
			[
				'field' => 'first_failure',
				'value' => (int) ( $status['first_failure'] ?? 0 ) > 0 ? gmdate( 'Y-m-d H:i:s', (int) $status['first_failure'] ) : $none,
			],
			[
				'field' => 'last_failure',
				'value' => (int) ( $status['last_failure'] ?? 0 ) > 0 ? gmdate( 'Y-m-d H:i:s', (int) $status['last_failure'] ) : $none,
			],
			[
				'field' => 'opened_at',
				'value' => (int) ( $status['opened_at'] ?? 0 ) > 0 ? gmdate( 'Y-m-d H:i:s', (int) $status['opened_at'] ) : $none,
			],
			[
				'field' => 'cooldown_remaining',
				'value' => (string) ( (int) ( $status['cooldown_remaining'] ?? 0 ) ) . 's',
			],
		];

		\WP_CLI\Utils\format_items( $format, $rows, [ 'field', 'value' ] );
	}

	/**
	 * `wp perflocale breakers reset <key>` body.
	 *
	 * @param string $key
	 * @return void
	 */
	private function breakers_reset_one( string $key ): void {
		$was_open = \PerfLocale\Concurrency\Breaker::is_open( $key );
		\PerfLocale\Concurrency\Breaker::reset( $key );

		if ( $was_open ) {
			\WP_CLI::success( "Breaker '{$key}' was OPEN and is now closed." );
		} else {
			\WP_CLI::success( "Breaker '{$key}' was already closed (no-op)." );
		}
	}

	/**
	 * `wp perflocale breakers reset --all` body.
	 *
	 * @return void
	 */
	private function breakers_reset_all(): void {
		$all   = \PerfLocale\Concurrency\Breaker::list_all();
		$count = count( $all );

		if ( $count === 0 ) {
			\WP_CLI::success( 'No active breakers to reset.' );
			return;
		}

		foreach ( array_keys( $all ) as $key ) {
			\PerfLocale\Concurrency\Breaker::reset( (string) $key );
		}

		\WP_CLI::success( "Reset {$count} breaker(s)." );
	}

	/**
	 * Manage translated URL bases (for example /de/produkte/ for /de/product/).
	 *
	 * ## OPTIONS
	 *
	 * <subcommand>
	 * : Subcommand to run.
	 * ---
	 * options:
	 *   - list
	 *   - set
	 *   - compile
	 *   - forget
	 * ---
	 *
	 * [<args>...]
	 * : set: <key> <language> <value> (an empty value clears it), or <target> with --enabled. forget: an optional key.
	 *
	 * [--enabled=<state>]
	 * : set: on or off for <target>: global, redirect, group:<id> or a key.
	 *
	 * [--format=<format>]
	 * : Output format for list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation of forget.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale url-bases list
	 *     wp perflocale url-bases set pt:product de produkte
	 *     wp perflocale url-bases set group:woocommerce --enabled=off
	 *     wp perflocale url-bases compile
	 *     wp perflocale url-bases forget --yes
	 *
	 * @subcommand url-bases
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function url_bases( array $args, array $assoc_args ): void {
		( new UrlBasesCommand() )->run( $args, $assoc_args );
	}

	/**
	 * Update translations from their sources with Content ReSync: the estimate the screens show, then the run.
	 *
	 * With post ids it runs as "Update translations" on the Translations page for those sources; without, it selects
	 * translations as the "Update translations" dialog does. Updates to published translations are held for review
	 * (see `wp perflocale review`). Runs as the --user, with that user's rights; Content ReSync must be on.
	 *
	 * ## OPTIONS
	 *
	 * [<post_id>...]
	 * : Source posts (in the default language). A translation's id is refused with the id of its source.
	 *
	 * [--langs=<slugs>]
	 * : Target languages, comma-separated. Default: every active language except the default.
	 *
	 * [--post-types=<types>]
	 * : Without post ids: the content types, comma-separated. Default: every type Content ReSync covers.
	 *
	 * [--outdated]
	 * : With post ids: only translations marked Outdated. Without: select the Outdated translations.
	 *
	 * [--missing]
	 * : Also create missing translations and fill empty ones, as --fill says.
	 *
	 * [--fill=<fill>]
	 * : With --missing: empty drafts, or machine translated drafts. Default: machine when you may use machine
	 * translation, else empty.
	 * ---
	 * options:
	 *   - empty
	 *   - machine
	 * ---
	 *
	 * [--record-in-sync]
	 * : Without post ids: record translations that are already up to date as in sync with their source.
	 *
	 * [--dry-run]
	 * : Print the estimate only; nothing is written or sent.
	 *
	 * [--format=<format>]
	 * : With --dry-run only: json prints one JSON object instead of text, also when the run is refused (exit code 1).
	 * ---
	 * options:
	 *   - json
	 * ---
	 *
	 * [--async]
	 * : Queue the run as a background job (see `wp perflocale jobs`) instead of running it here.
	 *
	 * [--yes]
	 * : Start the run without asking after the estimate.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale resync --outdated --dry-run --user=1
	 *     wp perflocale resync --outdated --dry-run --format=json --user=1
	 *     wp perflocale resync --outdated --post-types=page --langs=de,fr --user=1
	 *     wp perflocale resync 42 57 --langs=de --yes --user=1
	 *     wp perflocale resync --missing --fill=empty --async --yes --user=1
	 *
	 * ## JSON FIELDS
	 *
	 * Every field is always there; null means not known (a refusal before the estimate) or, where noted, not counted.
	 *
	 * - can_start: whether a real run with these options would start.
	 * - refusal_code, refusal_text: why not; both "" when it would. Codes: no_user, not_ready, resync_off, no_permission,
	 *   invalid_id, unknown_language, no_target_language, fill_needs_missing, fill_not_allowed, option_not_with_ids,
	 *   nothing_selected, type_not_covered, post_not_found, not_a_source, read_failed, import_running, estimate_stopped,
	 *   estimate_not_available, monthly_limit, machine_translation_off, machine_translation_not_allowed,
	 *   machine_translation_no_provider.
	 * - languages: the target languages, as slugs.
	 * - translations: translations in the run.
	 * - to_update, already_up_to_date, still_outdated (not changed, waits for a person), to_create_or_fill,
	 *   missing_or_empty_left, needing_machine_translation: numbers of translations.
	 * - create_as: empty, machine, or "" when nothing is created.
	 * - skipped_no_permission, skipped_busy, skipped_not_supported: translations the run leaves out.
	 * - skipped_other (original not published, or this update rejected before), waiting_for_review (the same update waits
	 *   already), parts_reused, parts_left_in_source_language, parts_machine_translated: null for a run too large to count.
	 * - characters: characters sent to machine translation; characters_accuracy says how to read it: exact, at_most,
	 *   at_least, or approximate (source characters counted; more or fewer may be sent).
	 * - monthly_limit, monthly_used, monthly_remaining: characters; null without a limit or when the usage is not known.
	 * - reads_every_source_again: true when Content ReSync was off before, so the run reads every source.
	 * - warnings: a list of code and text. Code: import_not_finished.
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function resync( array $args, array $assoc_args ): void {
		( new ResyncCommand( $this->print_rows( ... ) ) )->resync( $args, $assoc_args );
	}

	/**
	 * Decide on updates Content ReSync holds for review: list, approve, reject or keep.
	 *
	 * Approve writes the update; Reject drops it (the translation stays marked Outdated); Keep leaves the translation
	 * as it is and marks it as up to date with its source (post updates only). keep --all takes updates held because
	 * the translation was changed outside ReSync; a held update is kept for review when it cannot be shown that a person
	 * saved the translation after it, or when custom fields of the original may have changed too, and listed. Runs as the --user, with the review screen's rights. While Content
	 * ReSync is off, approve, reject and keep are refused (exit code 1); list still works.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - list
	 *   - approve
	 *   - reject
	 *   - keep
	 * ---
	 *
	 * [<change_id>...]
	 * : Waiting updates to decide (ids from `review list`).
	 *
	 * [--all]
	 * : Decide every waiting update you may decide, narrowed by --lang and --type; asks first unless --yes.
	 *
	 * [--lang=<slugs>]
	 * : Only these languages, comma-separated.
	 *
	 * [--type=<type>]
	 * : Only post or string updates.
	 * ---
	 * options:
	 *   - post
	 *   - string
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. list: table, csv, json or count; decisions: table or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - count
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation of --all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp perflocale review list --lang=de --user=1
	 *     wp perflocale review approve 12 13 --user=1
	 *     wp perflocale review keep 15 --user=1
	 *     wp perflocale review keep --all --lang=de --yes --user=1
	 *     wp perflocale review reject 14 --format=json --user=1
	 *
	 * @param array<int, string>    $args       Action, then change ids.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function review( array $args, array $assoc_args ): void {
		( new ResyncCommand( $this->print_rows( ... ) ) )->review( $args, $assoc_args );
	}

	/**
	 * The blogs row of one site, read past every cache: [] when absent, null when the read did not run as sent.
	 *
	 * @param int $blog_id Site id.
	 * @return list<array<string, mixed>>|null
	 */
	private static function blog_row( int $blog_id ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$sql = $wpdb->prepare( 'SELECT blog_id FROM %i WHERE blog_id = %d', $wpdb->blogs, $blog_id );

		return \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );
	}
}
