<?php
/**
 * The "Needs attention" items the WP Dashboard widget and the PerfLocale Dashboard both show.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One collector for both views: held updates, outdated translations and stopped jobs, in that order; untranslatable parts are a tip.
 *
 * @phpstan-type Counts array{outdated: int, draft: int, published: int, live_outdated: int}
 */
final class NeedsItems {

	/** CacheManager key of the numbers the WordPress Dashboard widget and the PerfLocale Dashboard share. */
	public const CACHE_KEY = 'dashboard_snapshot';

	/** Held updates and stopped jobs read at most; more are said as "50+". */
	private const LIST_MAX = 50;

	/**
	 * The numbers of both views, one stored value: published sources per type, the targets' status matrix, held updates,
	 * failed jobs and content types that are not translatable. A user who may not read private posts of others gets counts without them.
	 *
	 * @param int                $default_id Default language id (0 = none).
	 * @param array<int, int>    $target_ids Target language ids.
	 * @param array<int, string> $post_types Translatable post types.
	 * @param bool               $fresh      The Dashboard: read again what changed. The widget shows the stored value (up to 15 minutes).
	 * @return array{source: array<string, int>, matrix: array<int, array<string, array<string, int>>>, held: array<int, array<string, mixed>>|null, stopped: array<string, array<string, mixed>>|null, parts: array<string, int>, failed: bool}
	 */
	public static function snapshot( int $default_id, array $target_ids, array $post_types, bool $fresh ): array {
		$data  = self::stored( $default_id, $target_ids, $post_types, $fresh );
		$rules = \PerfLocale\Admin\Pages\DashboardPage::private_rules( $post_types );

		if ( [] === $rules['hide'] || $data['failed'] || [] === $data['matrix'] ) {
			return $data;
		}

		// Someone who may not read private posts of others: numbers of their own, never stored.
		$data['matrix'] = ( new \PerfLocale\Database\Repository\TranslationLinkRepository( \PerfLocale\Plugin::get_instance()->cache() ) )->count_status_matrix( $target_ids, $post_types, $default_id, $rules );
		global $wpdb;
		$data['failed'] = ! $wpdb instanceof \wpdb || '' !== $wpdb->last_error;

		return $data;
	}

	/**
	 * The stored value of snapshot(), the same for every user.
	 *
	 * @param int                $default_id Default language id (0 = none).
	 * @param array<int, int>    $target_ids Target language ids.
	 * @param array<int, string> $post_types Translatable post types.
	 * @param bool               $fresh      As in snapshot().
	 * @return array{source: array<string, int>, matrix: array<int, array<string, array<string, int>>>, held: array<int, array<string, mixed>>|null, stopped: array<string, array<string, mixed>>|null, parts: array<string, int>, failed: bool}
	 */
	private static function stored( int $default_id, array $target_ids, array $post_types, bool $fresh ): array {
		$cache = \PerfLocale\Plugin::get_instance()->cache();
		$kept  = $cache->get_cached( self::CACHE_KEY );
		$for   = md5( (string) wp_json_encode( [ $default_id, array_values( $target_ids ), array_values( $post_types ), \PerfLocale\Util\ResyncSwitch::on() ] ) );
		$kept  = is_array( $kept ) && $for === ( $kept['for'] ?? null ) && is_array( $kept['data'] ?? null ) ? $kept : null;

		/**
		 * The stored numbers.
		 *
		 * @var array{for: string, stamp: string, data: array{source: array<string, int>, matrix: array<int, array<string, array<string, int>>>, held: array<int, array<string, mixed>>|null, stopped: array<string, array<string, mixed>>|null, parts: array<string, int>, failed: bool}}|null $kept
		 */
		if ( null !== $kept && ! $fresh ) {
			return $kept['data'];
		}

		// The link generation moves with every link or status write, the found_rows one with publishing, deletes, languages, settings.
		$links = ( new \PerfLocale\Database\Repository\TranslationGroupWrites( $cache ) )->link_generation();
		$stamp = null === $links ? '' : $links . ':' . \PerfLocale\Cache\CacheManager::l2_generation( 'perflocale_found_rows' );
		$read  = null !== $kept && '' !== $stamp && $stamp === $kept['stamp']
			? [
				'counts' => [
					'source' => $kept['data']['source'],
					'matrix' => $kept['data']['matrix'],
				],
				'failed' => false,
			]
			: self::read_coverage( $cache, $default_id, $target_ids, $post_types );
		$data  = [
			'source'  => $read['counts']['source'],
			'matrix'  => $read['counts']['matrix'],
			'held'    => self::held_updates( $default_id, self::LIST_MAX + 1 ),
			'stopped' => self::stopped_jobs(),
			'parts'   => self::untranslatable_counts( $post_types ),
			'failed'  => $read['failed'],
		];

		// A failed read is shown, never kept.
		if ( '' !== $stamp && ! $data['failed'] && null !== $data['held'] && null !== $data['stopped'] && ( null === $kept || $stamp !== $kept['stamp'] || $data !== $kept['data'] ) ) {
			$cache->set(
				self::CACHE_KEY,
				[
					'for'   => $for,
					'stamp' => $stamp,
					'data'  => $data,
				],
				15 * MINUTE_IN_SECONDS
			);
		}

		return $data;
	}

	/**
	 * The two count reads of snapshot(); failed = a read reported a database error.
	 *
	 * @param \PerfLocale\Cache\CacheManager $cache      Cache manager.
	 * @param int                            $default_id Default language id.
	 * @param array<int, int>                $target_ids Target language ids.
	 * @param array<int, string>             $post_types Translatable post types.
	 * @return array{counts: array{source: array<string, int>, matrix: array<int, array<string, array<string, int>>>}, failed: bool}
	 */
	private static function read_coverage( \PerfLocale\Cache\CacheManager $cache, int $default_id, array $target_ids, array $post_types ): array {
		global $wpdb;
		/**
		 * WordPress database access object.
		 *
		 * @var \wpdb $wpdb
		 */

		$repo   = new \PerfLocale\Database\Repository\TranslationLinkRepository( $cache );
		$source = [];
		$failed = false;

		foreach ( $post_types as $pt ) {
			$source[ $pt ] = $default_id > 0 ? $repo->count_source_published( $default_id, $pt ) : 0;
			$failed        = $failed || ( $default_id > 0 && '' !== $wpdb->last_error );
		}

		$matrix = [];

		if ( $default_id > 0 && [] !== $target_ids && [] !== $post_types ) {
			$matrix = $repo->count_status_matrix( $target_ids, $post_types, $default_id );
			$failed = $failed || '' !== $wpdb->last_error;
		}

		return [
			'counts' => [
				'source' => $source,
				'matrix' => $matrix,
			],
			'failed' => $failed,
		];
	}

	/**
	 * The rows for Ui::needs_list(), as this user may see them.
	 *
	 * @param array{matrix: array<int, array<string, array<string, int>>>, held: array<int, array<string, mixed>>|null, stopped: array<string, array<string, mixed>>|null, parts: array<string, int>, failed: bool} $snapshot snapshot().
	 * @param array<int, object> $languages  Active languages.
	 * @param array<int, string> $post_types Translatable post types.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $snapshot, array $languages, array $post_types ): array {
		$held    = null === $snapshot['held'] ? null : self::visible_held( array_slice( $snapshot['held'], 0, self::LIST_MAX ), array_map( static fn( $l ): int => Ui::int_of( $l, 'id' ), $languages ), $post_types );
		$stopped = $snapshot['stopped'];
		$more    = count( $stopped ?? [] ) > self::LIST_MAX;

		// The shared list is full: this user's own jobs may stand behind it.
		if ( $more && ! current_user_can( \PerfLocale\Background\JobAccess::SUPERVISOR_CAPABILITY ) ) {
			$stopped = \PerfLocale\Background\JobHistory::newest( [ 'failed' ], self::LIST_MAX + 1 );
			$more    = count( $stopped ?? [] ) > self::LIST_MAX;
		}

		$stopped = null === $stopped ? null : array_values( \PerfLocale\Background\JobAccess::visible( array_slice( $stopped, 0, self::LIST_MAX, true ) ) );
		$counts  = $snapshot['failed'] ? null : self::counts( $snapshot['matrix'], Ui::status_gate() );

		$behind  = Ui::str_of( $snapshot['held'][ self::LIST_MAX ] ?? [], 'object_type' );
		$lists   = [
			'outdated' => $snapshot['failed'] ? [] : self::outdated_links( $snapshot['matrix'], $languages ),
			'post'     => self::held_links( $held ?? [], $languages, '' !== $behind ? '+' : '' ),
		];

		return self::build( $counts, null === $held ? null : array_count_values( array_column( $held, 'type' ) ), $stopped, $behind, $more, $lists );
	}

	/**
	 * The tip under the list: patterns and menus the site does not translate, for who can switch them on; '' otherwise.
	 *
	 * @param array{parts: array<string, int>} $snapshot snapshot().
	 * @return string Escaped markup.
	 */
	public static function tip( array $snapshot ): string {
		$url = Ui::open_url( 'perflocale-settings', [ 'tab' => 'translation' ] );

		return [] === $snapshot['parts'] || '' === $url ? '' : Ui::needs_row(
			[
				'tone' => 'missing',
				'pill' => __( 'Tip', 'perflocale' ),
				/* translators: %s: a list such as "1 navigation menu and 4 patterns". */
				'text' => sprintf( __( 'Not translatable yet: %s.', 'perflocale' ), wp_sprintf( '%l', self::part_names( $snapshot['parts'] ) ) ),
				'url'  => $url,
				'link' => __( 'Switch them on in Site parts', 'perflocale' ),
			]
		);
	}

	/**
	 * Outdated, draft, published and published-but-outdated totals over all target languages and types (Ui::sums()).
	 *
	 * @param array<mixed>           $matrix  lang_id => post_type => status counts.
	 * @param callable(string): bool $may_see Ui::status_gate().
	 * @return array{outdated: int, draft: int, published: int, live_outdated: int}
	 */
	public static function counts( array $matrix, callable $may_see ): array {
		$out = [
			'outdated'      => 0,
			'draft'         => 0,
			'published'     => 0,
			'live_outdated' => 0,
		];

		foreach ( $matrix as $types ) {
			$sum                   = Ui::sums( (array) $types, $may_see );
			$out['outdated']      += $sum['needs_update'];
			$out['draft']         += $sum['draft'];
			$out['published']     += $sum['published'];
			$out['live_outdated'] += $sum['published_outdated'];
		}

		return $out;
	}

	/**
	 * The rows from the reads; a failed read (null) gives a "could not be checked" row, so the card never says All clear.
	 *
	 * @param array{outdated: int, draft: int, published: int, live_outdated: int}|null $counts  counts().
	 * @param array<string, int>|null                                                   $pending Updates to review by type.
	 * @param array<int, array<string, mixed>>|null                                     $stopped stopped_jobs().
	 * @param string                                                                    $behind  Type of the first held update that was not looked at; '' when all were.
	 * @param bool                                                                      $many    More jobs stopped than were read.
	 * @param array<string, array<string, string>>                                      $lists   Links by language: `outdated` (outdated_links()) and `post` (held_links()).
	 * @return array<int, array<string, mixed>>
	 */
	public static function build( ?array $counts, ?array $pending, ?array $stopped, string $behind = '', bool $many = false, array $lists = [] ): array {
		$rows = null === $counts ? [ self::unchecked( __( 'Translations could not be counted. Reload the page to try again.', 'perflocale' ) ) ] : [];

		if ( null === $pending ) {
			$rows[] = self::unchecked( __( 'Updates held for review could not be checked. Reload the page to try again.', 'perflocale' ) );
		}

		// None of the updates looked at is this user's, but one behind them may be.
		if ( '' !== $behind && [] === $pending ) {
			$rows[] = self::review_link( $behind ) + self::unchecked( __( 'Too many updates are held to check them all here.', 'perflocale' ) );
		}

		foreach ( $pending ?? [] as $type => $n ) {
			$shown = number_format_i18n( $n ) . ( '' !== $behind ? '+' : '' );

			if ( 'string' === $type ) {
				/* translators: %s: number of string updates */
				$text = _n( '%s string update to review: the source changed and the new text is held until you decide.', '%s string updates to review: the source changed and the new texts are held until you decide.', $n, 'perflocale' );
			} elseif ( \PerfLocale\Automation\Approver::current() ) {
				/* translators: %s: number of content updates */
				$text = _n( '%s update to review: the source changed and the new version is held until you decide.', '%s updates to review: the source changed and the new versions are held until you decide.', $n, 'perflocale' );
			} else {
				/* translators: %s: number of content updates */
				$text = _n( '%s update held for review: the source changed and an editor or administrator decides on the new version.', '%s updates held for review: the source changed and an editor or administrator decides on the new versions.', $n, 'perflocale' );
			}

			$rows[] = [
				'tone'  => 'review',
				'pill'  => $shown,
				'text'  => sprintf( $text, $shown ),
			] + ( $lists[ $type ] ?? [] ) + self::review_link( $type );
		}

		if ( null !== $counts && $counts['outdated'] > 0 ) {
			$rows[] = [
				'tone'  => 'outdated',
				'count' => $counts['outdated'],
				/* translators: %s: number of outdated translations */
				'text'  => sprintf( _n( '%s outdated translation: the source changed since it was written.', '%s outdated translations: the source changed since they were written.', $counts['outdated'], 'perflocale' ), number_format_i18n( $counts['outdated'] ) ),
				// All of them published: the same list, named once.
				/* translators: %s: number of published translations marked Outdated */
				'extra' => $counts['live_outdated'] > 0 && $counts['live_outdated'] !== $counts['outdated'] ? sprintf( _n( '%s published but outdated.', '%s published but outdated.', $counts['live_outdated'], 'perflocale' ), number_format_i18n( $counts['live_outdated'] ) ) : '',
				'link'  => __( 'Show them', 'perflocale' ),
			] + ( $lists['outdated'] ?? [] ) + [ 'url' => Ui::open_url( 'perflocale-translations', [ 'status_filter' => 'needs_update' ] ) ];
		}

		if ( null === $stopped ) {
			$rows[] = self::unchecked( __( 'Stopped jobs could not be checked. Reload the page to try again.', 'perflocale' ) );
		} elseif ( [] !== $stopped ) {
			$first = $stopped[0];
			$shown = number_format_i18n( count( $stopped ) ) . ( $many ? '+' : '' );
			$text  = sprintf(
				/* translators: 1: number of jobs, 2: job name */
				_n( '%1$s background job stopped: %2$s.', '%1$s background jobs stopped, the latest: %2$s.', count( $stopped ), 'perflocale' ),
				$shown,
				JobNames::label( Ui::str_of( $first, 'type' ) )
			);
			$cause = trim( Ui::str_of( $first, 'error' ) );

			if ( '' !== $cause ) {
				$text .= ' ' . ( mb_strlen( $cause ) > 140 ? mb_substr( $cause, 0, 137 ) . '…' : $cause );
			}

			$rows[] = [
				'tone'  => 'stopped',
				'pill'  => $shown,
				'text'  => $text,
				'url'   => Ui::open_url( 'perflocale-jobs' ),
				'link'  => __( 'Open Jobs', 'perflocale' ),
			];
		}

		return $rows;
	}

	/**
	 * The lists behind the outdated row's two numbers. A list has one row per original, so with outdated translations in
	 * several languages each language has its own number and link.
	 *
	 * @param array<mixed>       $matrix    lang_id => post_type => status counts.
	 * @param array<int, object> $languages Active languages.
	 * @return array<string, string> Keys of Ui::needs_row(); [] without outdated ones.
	 */
	private static function outdated_links( array $matrix, array $languages ): array {
		$all = [];

		foreach ( $languages as $lang ) {
			$sum = Ui::sums( (array) ( $matrix[ Ui::int_of( $lang, 'id' ) ] ?? [] ), Ui::status_gate() );

			if ( $sum['needs_update'] > 0 ) {
				$all[] = [ $lang, $sum['needs_update'], $sum['published_outdated'] ];
			}
		}

		if ( [] === $all ) {
			return [];
		}

		// Every outdated one published: the published list is the same list, so only the outdated one is named.
		$same = array_column( $all, 1 ) === array_column( $all, 2 );
		$live = $same ? 0 : array_sum( array_column( $all, 2 ) );
		/* translators: %s: number of published translations marked Outdated */
		$text = esc_html( sprintf( _n( '%s published but outdated.', '%s published but outdated.', $live, 'perflocale' ), number_format_i18n( $live ) ) );

		if ( 1 === count( $all ) ) {
			$slug = Ui::str_of( $all[0][0], 'slug' );

			return [
				'url'        => Ui::counted_url( $slug, 'needs_update' ),
				'extra_html' => $live > 0 ? Ui::link( Ui::counted_url( $slug, 'published_outdated' ), $text ) : '',
			];
		}

		$links = static fn( bool $published, string $status ): string => self::by_language( array_map( static fn( array $row ): array => [ $row[0], $published ? $row[2] : $row[1], Ui::counted_url( Ui::str_of( $row[0], 'slug' ), $status ) ], $all ) );

		return [
			'url'        => '',
			'extra_html' => $live > 0 ? $text . ' ' . $links( true, 'published_outdated' ) : '',
			'html'       => '<span>' . $links( false, 'needs_update' ) . '</span>',
		];
	}

	/**
	 * "German (3) · French (2)", each linked to its list.
	 *
	 * @param array<int, array{0: object, 1: int, 2: string}> $rows Language, number, URL; a zero is left out.
	 * @param string                                          $more '+' when more were not looked at.
	 * @return string Escaped markup.
	 */
	private static function by_language( array $rows, string $more = '' ): string {
		$rows = array_filter( $rows, static fn( array $row ): bool => $row[1] > 0 );

		return implode( ' · ', array_map( static fn( array $row ): string => Ui::link( $row[2], \PerfLocale\Admin\LanguageLabel::name_html( $row[0] ) . ' (' . number_format_i18n( $row[1] ) . $more . ')' ), $rows ) );
	}

	/**
	 * The lists behind "updates to review", one per language as outdated_links().
	 *
	 * @param list<array{type: string, lang: int, row: int}> $held      visible_held().
	 * @param array<int, object>                             $languages Active languages.
	 * @param string                                         $more      '+' when more were not looked at.
	 * @return array<string, string> Keys of Ui::needs_row(); [] without held content updates.
	 */
	private static function held_links( array $held, array $languages, string $more ): array {
		$count = array_count_values( array_column( array_filter( $held, static fn( array $row ): bool => 'post' === $row['type'] ), 'lang' ) );
		$rows  = [];

		foreach ( $languages as $lang ) {
			$n = $count[ Ui::int_of( $lang, 'id' ) ] ?? 0;

			if ( $n > 0 ) {
				$rows[] = [
					$lang,
					$n,
					Ui::open_url(
						'perflocale-translations',
						[
							'perflocale_lang' => Ui::str_of( $lang, 'slug' ),
							'status_filter'   => \PerfLocale\Admin\Pages\TranslationsPage::UPDATE_WAITING,
						]
					),
				];
			}
		}

		if ( count( $rows ) < 2 ) {
			return [] === $rows ? [] : [ 'url' => $rows[0][2] ];
		}

		return [
			'url'  => '',
			'html' => '<span>' . self::by_language( $rows, $more ) . '</span>',
		];
	}

	/**
	 * A row for a read that failed.
	 *
	 * @param string $text Sentence.
	 * @return array<string, mixed>
	 */
	private static function unchecked( string $text ): array {
		return [
			'tone' => 'missing',
			'pill' => __( 'Not checked', 'perflocale' ),
			'text' => $text,
		];
	}

	/**
	 * The link to the screen that lists held updates of a type.
	 *
	 * @param string $type Object type.
	 * @return array{url: string, link: string}
	 */
	private static function review_link( string $type ): array {
		return [
			'url'  => 'string' === $type ? Ui::open_url( 'perflocale-strings' ) : Ui::open_url( 'perflocale-translations', [ 'status_filter' => \PerfLocale\Admin\Pages\TranslationsPage::UPDATE_WAITING ] ),
			'link' => 'string' === $type ? __( 'Open Strings', 'perflocale' ) : __( 'Open Translations', 'perflocale' ),
		];
	}

	/**
	 * The first held updates, whoever may see them (an index range on `status_decided`), each with the original of its
	 * group (`row_id`, null without one).
	 *
	 * @param int $default_id Default language id.
	 * @param int $max        Rows at most.
	 * @return array<int, array<string, mixed>>|null Null when the read failed.
	 */
	private static function held_updates( int $default_id, int $max ): ?array {
		global $wpdb;

		if ( ! \PerfLocale\Util\ResyncSwitch::on() || ! \PerfLocale\Database\Repository\PendingChangeReads::available() || ! $wpdb instanceof \wpdb ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.object_type, c.object_id, c.source_id, c.language_id, (
					SELECT s.object_id FROM %i t
					INNER JOIN %i g ON g.id = t.group_id AND g.type = 'post'
					INNER JOIN %i s ON s.group_id = t.group_id AND s.language_id = %d
					WHERE c.object_type = 'post' AND t.object_id = CASE WHEN c.object_id > 0 THEN c.object_id ELSE c.source_id END
					LIMIT 1
				) AS row_id
				FROM %i c WHERE c.status = %s AND c.decided_at IS NULL LIMIT %d",
				\PerfLocale\Database\Schema::table( 'translation_links' ),
				\PerfLocale\Database\Schema::table( 'translation_groups' ),
				\PerfLocale\Database\Schema::table( 'translation_links' ),
				$default_id,
				\PerfLocale\Database\Schema::table( 'pending_changes' ),
				'pending',
				$max
			),
			ARRAY_A
		);

		if ( self::failed( $wpdb, $rows ) ) {
			return null;
		}

		$out = [];

		foreach ( $rows as $row ) {
			$out[] = [
				'object_type' => Ui::str_of( $row, 'object_type' ),
				'object_id'   => Ui::int_of( $row, 'object_id' ),
				'source_id'   => Ui::int_of( $row, 'source_id' ),
				'language_id' => Ui::int_of( $row, 'language_id' ),
				'row_id'      => Ui::int_of( $row, 'row_id' ),
			];
		}

		return $out;
	}

	/**
	 * The held updates this user may decide and the Translations list can show (post there and not trashed, type
	 * translated, language active): the "updates to review" number and the list it opens. Posts are read in one statement.
	 *
	 * @param array<int, array<string, mixed>> $held       held_updates().
	 * @param array<int, int>                  $lang_ids   Active language ids.
	 * @param array<int, string>               $post_types Translatable post types.
	 * @return list<array{type: string, lang: int, row: int}> `row`: the post whose list row shows it (0 for a string).
	 */
	private static function visible_held( array $held, array $lang_ids, array $post_types ): array {
		$ids = [];

		foreach ( $held as $row ) {
			if ( 'post' === $row['object_type'] ) {
				array_push( $ids, Ui::int_of( $row, 'object_id' ), Ui::int_of( $row, 'source_id' ), Ui::int_of( $row, 'row_id' ) );
			}
		}

		if ( [] !== $ids ) {
			_prime_post_caches( array_values( array_unique( array_filter( $ids ) ) ), false, false );
		}

		$shown = static fn( int $id ): bool => $id > 0 && in_array( get_post_type( $id ), $post_types, true ) && ! in_array( get_post_status( $id ), [ 'trash', 'auto-draft', false ], true );
		$out   = [];

		foreach ( $held as $row ) {
			$type = Ui::str_of( $row, 'object_type' );
			$lang = Ui::int_of( $row, 'language_id' );
			$show = 0;

			if ( 'post' === $type ) {
				// Object 0: a translation still to be created. The row is the group's original, else the post itself.
				$object = Ui::int_of( $row, 'object_id' );
				$object = $object > 0 ? $object : Ui::int_of( $row, 'source_id' );
				$source = Ui::int_of( $row, 'row_id' );
				$show   = $source !== $object && $shown( $source ) && \PerfLocale\Helper::user_can_view_object( $source ) ? $source : $object;

				if ( ! $shown( $object ) || ! in_array( $lang, $lang_ids, true ) ) {
					continue;
				}
			}

			if ( \PerfLocale\Automation\ChangeService::reviewable( $row ) ) {
				$out[] = [
					'type' => $type,
					'lang' => $lang,
					'row'  => $show,
				];
			}
		}

		return $out;
	}

	/**
	 * The posts the Translations list shows for "Update waiting": the same rule as the number.
	 *
	 * @param array<int, object> $languages  Active languages.
	 * @param array<int, string> $post_types Translatable post types.
	 * @param int                $default_id Default language id.
	 * @param int                $lang_id    Only updates of this language; 0 = any.
	 * @param int                $max        Held updates read at most.
	 * @return array<int, int>|null Null when the read failed.
	 */
	public static function held_rows( array $languages, array $post_types, int $default_id, int $lang_id, int $max ): ?array {
		$held = self::held_updates( $default_id, $max );

		if ( null === $held ) {
			return null;
		}

		$held = self::visible_held( $held, array_map( static fn( $l ): int => Ui::int_of( $l, 'id' ), $languages ), $post_types );
		$held = array_filter( $held, static fn( array $row ): bool => $row['row'] > 0 && ( 0 === $lang_id || $lang_id === $row['lang'] ) );

		return array_values( array_unique( array_column( $held, 'row' ) ) );
	}

	/**
	 * Whether a wpdb read failed: an error, or no list of rows.
	 *
	 * @param \wpdb $wpdb   The connection.
	 * @param mixed $result get_results() answer.
	 * @return bool
	 * @phpstan-assert-if-false array<mixed> $result
	 */
	private static function failed( \wpdb $wpdb, mixed $result ): bool {
		return '' !== $wpdb->last_error || ! is_array( $result );
	}

	/**
	 * The newest failed jobs, at most LIST_MAX and one more, whoever may see them.
	 *
	 * @return array<string, array<string, mixed>>|null Null when the read failed.
	 */
	private static function stopped_jobs(): ?array {
		return \PerfLocale\Background\JobHistory::newest( [ 'failed' ], self::LIST_MAX + 1, false );
	}

	/**
	 * Published patterns and navigation menus of a site that does not translate them.
	 *
	 * @param array<int, string> $post_types Translatable post types.
	 * @return array<string, int> Count by post type.
	 */
	private static function untranslatable_counts( array $post_types ): array {
		$out = [];

		foreach ( [ 'wp_block', 'wp_navigation' ] as $type ) {
			if ( ! in_array( $type, $post_types, true ) && post_type_exists( $type ) ) {
				$out[ $type ] = Ui::int_of( wp_count_posts( $type ), 'publish' );
			}
		}

		return array_filter( $out );
	}

	/**
	 * "4 patterns" and "1 navigation menu" of untranslatable_counts().
	 *
	 * @param array<string, int> $counts Counts.
	 * @return array<int, string>
	 */
	public static function part_names( array $counts ): array {
		$parts = [];

		foreach ( $counts as $type => $n ) {
			$parts[] = 'wp_block' === $type
				/* translators: %s: number of patterns */
				? sprintf( _n( '%s pattern', '%s patterns', $n, 'perflocale' ), number_format_i18n( $n ) )
				/* translators: %s: number of navigation menus */
				: sprintf( _n( '%s navigation menu', '%s navigation menus', $n, 'perflocale' ), number_format_i18n( $n ) );
		}

		return $parts;
	}
}
