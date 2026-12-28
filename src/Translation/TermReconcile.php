<?php
/**
 * Engine of `wp perflocale terms reconcile`: create the missing siblings of terms added after a translation run.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Cache\CacheManager;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Database\Schema;
use PerfLocale\Enum\SourceType;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Settings;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plans from the database, creates through TermTranslationManager::create_translation() (its pair lock re-checks).
 *
 * @internal
 *
 * @phpstan-type LinkRow array{term_id: int, parent: int, group_id: int, lang: string}
 * @phpstan-type Action array{term_id: int, lang: string, source_lang: string, depth: int}
 */
final class TermReconcile {

	/**
	 * Parent levels followed when ordering; a deeper term sorts as this depth.
	 */
	public const MAX_DEPTH = 16;

	/**
	 * Lock of the taxonomy bulk tool: the two never run at once.
	 */
	public const LOCK = 'create_term_translations';

	private const LOCK_TTL = 120;

	private const MT_FLUSH = 50;

	/**
	 * Constructor.
	 *
	 * @param CacheManager $cache    Cache.
	 * @param Settings     $settings Settings.
	 */
	public function __construct( private readonly CacheManager $cache, private readonly Settings $settings ) {}

	/**
	 * Ordered creations for one taxonomy: per group, every target language it lacks, from its default-language
	 * member (else its lowest term id); parents before children. Terms without a language are counted, not planned.
	 *
	 * @param list<LinkRow>   $rows         One row per term link (group_id 0 and lang '' for a term with none).
	 * @param array<int, int> $parents      Term id => parent id.
	 * @param string          $default_slug Default language slug.
	 * @param list<string>    $targets      Target language slugs.
	 * @return array{actions: list<Action>, unassigned: int}
	 */
	public static function plan( array $rows, array $parents, string $default_slug, array $targets ): array {
		$groups     = [];
		$unassigned = 0;

		foreach ( $rows as $row ) {
			if ( $row['group_id'] <= 0 || '' === $row['lang'] ) {
				++$unassigned;
				continue;
			}

			$groups[ $row['group_id'] ][ $row['lang'] ] ??= $row['term_id'];
		}

		$actions = [];

		foreach ( $groups as $members ) {
			$source_lang = isset( $members[ $default_slug ] ) ? $default_slug : (string) array_search( min( $members ), $members, true );
			$source_id   = $members[ $source_lang ];
			$depth       = self::depth( $source_id, $parents );

			foreach ( $targets as $lang ) {
				if ( ! isset( $members[ $lang ] ) ) {
					$actions[] = [
						'term_id'     => $source_id,
						'lang'        => $lang,
						'source_lang' => $source_lang,
						'depth'       => $depth,
					];
				}
			}
		}

		// A child's sibling needs its parent's sibling: create_translation() reads the parent's link when it inserts.
		usort( $actions, static fn( array $a, array $b ): int => [ $a['depth'], $a['term_id'] ] <=> [ $b['depth'], $b['term_id'] ] );

		return [
			'actions'    => $actions,
			'unassigned' => $unassigned,
		];
	}

	/**
	 * Parent levels above a term, at most MAX_DEPTH; a cycle stops the walk.
	 *
	 * @param int             $term_id Term id.
	 * @param array<int, int> $parents Term id => parent id.
	 * @return int
	 */
	public static function depth( int $term_id, array $parents ): int {
		$depth = 0;
		$seen  = [ $term_id => true ];

		while ( $depth < self::MAX_DEPTH ) {
			$parent = $parents[ $term_id ] ?? 0;

			if ( $parent <= 0 || isset( $seen[ $parent ] ) || ! isset( $parents[ $parent ] ) ) {
				break;
			}

			$seen[ $parent ] = true;
			$term_id         = $parent;
			++$depth;
		}

		return $depth;
	}

	/**
	 * Every term of a taxonomy with its parent and link, read uncached from the database.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array{rows: list<LinkRow>, parents: array<int, int>}|false False when the database gave no answer.
	 */
	public static function read( string $taxonomy ): array|false {
		$wpdb = $GLOBALS['wpdb'] ?? null;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A plan must see other processes' links.
		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, tt.parent, COALESCE(l.group_id, 0) AS group_id, COALESCE(lang.slug, '') AS lang
				FROM %i tt
				LEFT JOIN %i l ON l.type = 'term' AND l.object_id = tt.term_id
				LEFT JOIN %i lang ON lang.id = l.language_id
				WHERE tt.taxonomy = %s
				ORDER BY tt.term_id, l.group_id",
				$wpdb->term_taxonomy,
				Schema::table( 'translation_links' ),
				Schema::table( 'languages' ),
				$taxonomy
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $result ) || '' !== $wpdb->last_error ) {
			return false;
		}

		$rows    = [];
		$parents = [];

		foreach ( $result as $r ) {
			$id             = Scalar::int( $r['term_id'] ?? 0 );
			$parents[ $id ] = Scalar::int( $r['parent'] ?? 0 );
			$rows[]         = [
				'term_id'  => $id,
				'parent'   => $parents[ $id ],
				'group_id' => Scalar::int( $r['group_id'] ?? 0 ),
				'lang'     => Scalar::str( $r['lang'] ?? '' ),
			];
		}

		return [
			'rows'    => $rows,
			'parents' => $parents,
		];
	}

	/**
	 * Create the planned siblings under the bulk tool's lock, names as that tool sets them.
	 *
	 * @param array<string, list<Action>> $plans         Taxonomy => ordered actions.
	 * @param string                      $default_slug  Default language slug.
	 * @param array<string, string>       $locales       Language slug => locale.
	 * @return array{busy: bool, stopped: bool, kept: int, lost: int, results: array<string, array<string, int>>}
	 */
	public function apply( array $plans, string $default_slug, array $locales ): array {
		$results = [];

		foreach ( $plans as $taxonomy => $actions ) {
			$results[ $taxonomy ] = [
				'created' => 0,
				'existed' => 0,
				'failed'  => 0,
			];
		}

		if ( ! Lock::acquire( self::LOCK, self::LOCK_TTL ) ) {
			return [
				'busy'    => true,
				'stopped' => false,
				'kept'    => 0,
				'lost'    => 0,
				'results' => $results,
			];
		}

		$stopped = false;
		$kept    = 0;
		$lost    = 0;

		try {
			// As the bulk tool: a stale cached group would answer "exists" for a sibling the database lacks.
			$this->cache->flush_all();

			$mt = $this->mt_service();
			// MT-tagged when a provider was resolved, as the bulk tool.
			$source  = null !== $mt ? SourceType::MachineTranslation : SourceType::Manual;
			$manager = new TermTranslationManager( $this->cache );
			$pending = [];
			$seen    = [];
			$queued  = 0;
			$renewed = microtime( true );
			$local   = [];

			foreach ( $plans as $taxonomy => $actions ) {
				foreach ( $actions as $action ) {
					if ( microtime( true ) - $renewed > 20 ) {
						if ( ! Lock::renew( self::LOCK, self::LOCK_TTL ) && ! Lock::regain( self::LOCK, self::LOCK_TTL ) ) {
							$stopped = true;
							break 2;
						}

						$renewed = microtime( true );
					}

					$inserted = false;
					$new_id   = $manager->create_translation( $action['term_id'], $taxonomy, $action['lang'], true, $source, $inserted );

					if ( ! $new_id ) {
						++$results[ $taxonomy ]['failed'];
						continue;
					}

					// Not inserted here: another process's sibling, never renamed.
					if ( ! $inserted ) {
						++$results[ $taxonomy ]['existed'];
						continue;
					}

					++$results[ $taxonomy ]['created'];

					$term = get_term( $action['term_id'], $taxonomy );
					$name = $term instanceof \WP_Term ? $term->name : '';
					$row  = TermWrite::read( $new_id, $taxonomy );

					// Unread: it keeps its source name.
					if ( '' === $name || null === $row ) {
						continue;
					}

					// Local translations first (no network); their originals are default-language names.
					if ( $action['source_lang'] === $default_slug ) {
						$locale                      = $locales[ $action['lang'] ] ?? '';
						$local[ $locale ][ $name ] ??= TermNames::local( $name, $locale );

						if ( '' !== $local[ $locale ][ $name ] ) {
							TermWrite::apply( $new_id, $taxonomy, [ 'name' => $local[ $locale ][ $name ] ], $row );
							continue;
						}
					}

					if ( null !== $mt ) {
						$pending[ $action['source_lang'] ][ $action['lang'] ][ $taxonomy ][ $new_id ] = $name;
						$seen[ $new_id ] = $row;

						if ( ++$queued >= self::MT_FLUSH ) {
							self::rename( $pending, $mt, $seen, $kept, $lost );
							$pending = [];
							$seen    = [];
							$queued  = 0;
						}
					}
				}
			}

			if ( null !== $mt && [] !== $pending ) {
				self::rename( $pending, $mt, $seen, $kept, $lost );
			}
		} finally {
			Lock::release( self::LOCK );
		}

		return [
			'busy'    => false,
			'stopped' => $stopped,
			'kept'    => $kept,
			'lost'    => $lost,
			'results' => $results,
		];
	}

	/**
	 * MT rename of the queued names, per source language.
	 *
	 * @param array<string, array<string, array<string, array<int, string>>>> $pending Source => target => taxonomy => id => name.
	 * @param TranslationService                                              $mt      MT service.
	 * @param array<int, array<string, string>>                               $seen    New term id => TermWrite::read() when it was made.
	 * @param int                                                             $kept    Raised by the names someone saved since.
	 * @param int                                                             $lost    Raised by the names that could not be stored.
	 * @return void
	 */
	private static function rename( array $pending, TranslationService $mt, array $seen, int &$kept, int &$lost ): void {
		foreach ( $pending as $source_lang => $by_target ) {
			TermNames::machine( $by_target, $mt, (string) $source_lang, null, $seen, $kept, $lost );
		}
	}

	/**
	 * The MT service when MT is on and a provider resolves, as the bulk tool; else null.
	 *
	 * @return TranslationService|null
	 */
	private function mt_service(): ?TranslationService {
		if ( ! $this->settings->mt_enabled() ) {
			return null;
		}

		try {
			$service = new TranslationService( $this->settings, $this->cache );
			$service->get_provider();

			return $service;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
