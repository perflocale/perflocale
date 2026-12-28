<?php
/**
 * WP-CLI `wp perflocale damaged-blocks --fix`.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Cli;

use PerfLocale\Automation\ChangeService;
use PerfLocale\Concurrency\Lock;
use PerfLocale\Automation\PostTarget;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Database\Repository\PendingChangeRepository;
use PerfLocale\Database\Schema;
use PerfLocale\MachineTranslation\CostEstimator;
use PerfLocale\MachineTranslation\DamagedBlockScan;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Resync\HumanEdit;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Repairs the translations `damaged-blocks` lists: each is translated again from its source's block tree and written in
 * place (same post, same slug), as `translate <source> --to=<lang>` does. A translation with an update waiting for review,
 * a password-protected source, or a person's edit since the last automatic write is skipped and named (--include-edited
 * takes the last).
 * Loaded only by `damaged-blocks --fix`.
 *
 * @internal
 */
final class DamagedBlocksFix {

	/** Plan: written again. */
	private const FIX = 'fix';

	/** Marker of the guard's refusal after the provider call, followed by the row's plan now. */
	private const GUARD = 'perflocale-damaged-blocks-guard:';

	/**
	 * Run.
	 *
	 * @param LanguageRepository    $langs      Languages.
	 * @param array<string, string> $assoc_args Named args.
	 * @return void
	 */
	public function run( LanguageRepository $langs, array $assoc_args ): void {
		$plugin   = \PerfLocale\Plugin::get_instance();
		$settings = $plugin->settings();
		$dry      = isset( $assoc_args['dry-run'] );

		if ( ! $settings->mt_enabled() ) {
			\WP_CLI::error( 'Machine translation is not enabled: --fix translates each listed translation again from its source. Enable it in Settings, or repair the translations by hand.' );
		}

		[ $lang, $type ] = self::selectors( $assoc_args );

		if ( get_current_user_id() <= 0 || ! current_user_can( 'perflocale_use_mt' ) || ! current_user_can( 'perflocale_translate' ) ) {
			\WP_CLI::error( '--fix translates as a user: run it with --user=<login> of a user who may use machine translation and translate.' );
		}

		$rows = $this->listed( $langs, $lang, $type, Scalar::int( $assoc_args['batch-size'] ?? 200 ) );
		$plan = $this->plan( $rows, isset( $assoc_args['include-edited'] ) );

		if ( null === $plan ) {
			\WP_CLI::error( 'The review state of the listed translations could not be read, so nothing was changed. Try again.' );
			return;
		}

		if ( [] === $plan ) {
			\WP_CLI::success( 'No translation has damaged block markup.' );
			return;
		}

		$estimator = new CostEstimator( $settings, sanitize_key( (string) ( $assoc_args['provider'] ?? '' ) ) );
		$chars     = $estimator->chars_by_post( array_values( array_unique( array_column( $plan, 'source_id' ) ) ) );

		if ( null === $chars ) {
			\WP_CLI::error( 'The size of the listed sources could not be read, so nothing was changed. Try again.' );
			return;
		}

		$todo = array_values( array_filter( $plan, static fn ( array $p ): bool => self::FIX === $p['plan'] ) );
		$sent = 0;

		foreach ( $plan as $p ) {
			\WP_CLI::log( sprintf( 'Translation %d (%s) of post %d, %s: %s', $p['post_id'], $p['language'], $p['source_id'], $p['issue'], self::plan_text( $p['plan'], $p['edited'] ) ) );
			$sent += self::FIX === $p['plan'] ? ( $chars[ $p['source_id'] ] ?? 0 ) : 0;
		}

		\WP_CLI::log( sprintf( 'To translate again from the source: %d. Skipped: %d. Characters sent to machine translation: %s%d.', count( $todo ), count( $plan ) - count( $todo ), $sent > 0 && $estimator->counts_calls() ? 'at least ' : '', $sent ) );

		$warning = self::whole_text_warning( $todo, isset( $assoc_args['include-edited'] ) );

		if ( '' !== $warning ) {
			\WP_CLI::warning( $warning );
		}

		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing was changed or sent.' );
			return;
		}

		if ( [] === $todo ) {
			\WP_CLI::success( 'Nothing to repair: every listed translation was skipped.' );
			return;
		}

		\WP_CLI::confirm( sprintf( 'Translate %d translation(s) again from their source and overwrite them in place?', count( $todo ) ), $assoc_args );

		$this->fix( $todo, isset( $assoc_args['include-edited'] ), (string) ( $assoc_args['provider'] ?? '' ) );
	}

	/**
	 * Write the planned translations, each checked again just before its write.
	 *
	 * @param list<array{post_id: int, language: string, language_id: int, source_id: int, issue: string, plan: string, edited: string, hash: string}> $todo     Planned rows.
	 * @param bool                                                                                                                                     $edited   --include-edited.
	 * @param string                                                                                                                                   $provider Provider id ('' = the setting).
	 * @return void
	 */
	private function fix( array $todo, bool $edited, string $provider ): void {
		$plugin  = \PerfLocale\Plugin::get_instance();
		$service = new TranslationService( $plugin->settings(), $plugin->cache() );
		$fixed   = 0;
		$failed  = 0;
		$skipped = 0;

		foreach ( $todo as $row ) {
			$name = ChangeService::lock_name( 'post', $row['post_id'], $row['language_id'] );
			$ttl  = ChangeService::target_lock_ttl();
			$done = Lock::with( $name, $ttl, fn (): array => $this->fix_one( $service, $row, $edited, $provider, $name, $ttl ) );
			$done = is_array( $done ) && isset( $done[0], $done[1] ) && is_string( $done[0] ) && is_string( $done[1] ) ? [ $done[0], $done[1] ] : [ 'failed', 'another write to it was running, so it was not changed; run the command again.' ];

			if ( '' !== $done[1] ) {
				\WP_CLI::warning( sprintf( 'Translation %d: %s', $row['post_id'], $done[1] ) );
			}

			$fixed   += 'fixed' === $done[0] ? 1 : 0;
			$skipped += 'skipped' === $done[0] ? 1 : 0;
			$failed  += 'failed' === $done[0] ? 1 : 0;
		}

		$summary = sprintf( 'Translated again in place: %d. Skipped: %d. Failed: %d. Run `wp perflocale damaged-blocks` to check.', $fixed, $skipped, $failed );

		if ( $failed > 0 ) {
			\WP_CLI::warning( $summary );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( $summary );
	}

	/**
	 * One row under its target lock: planned again, then written only while the guard after the provider call still
	 * finds it as planned (Check again after the last read, and under the lock).
	 *
	 * @param TranslationService                                                                                                                 $service  Service.
	 * @param array{post_id: int, language: string, language_id: int, source_id: int, issue: string, plan: string, edited: string, hash: string} $row      Planned row.
	 * @param bool                                                                                                                               $edited   --include-edited.
	 * @param string                                                                                                                             $provider Provider id.
	 * @param string                                                                                                                             $name     Target lock.
	 * @param int                                                                                                                                $ttl      Its TTL.
	 * @return array{0: string, 1: string} fixed, skipped or failed; the warning ('' for none).
	 */
	private function fix_one( TranslationService $service, array $row, bool $edited, string $provider, string $name, int $ttl ): array {
		$now = $this->now( $row, $edited );

		if ( self::FIX !== $now ) {
			return self::not_fixed( $now );
		}

		$guard = function ( $translated ) use ( $row, $edited, $name, $ttl ) {
			$now = $this->now( $row, $edited );

			if ( self::FIX !== $now || ! Lock::renew( $name, $ttl ) ) {
				throw new \RuntimeException( self::GUARD . ( self::FIX !== $now ? $now : 'lock' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed marker, caught below.
			}

			return $translated;
		};

		add_filter( 'perflocale/mt/post_translate', $guard, PHP_INT_MAX );

		try {
			// The send scope of `translate <source> --to=<lang>`.
			$result = \PerfLocale\MachineTranslation\SendGate::within(
				\PerfLocale\MachineTranslation\SendOrigin::post( $row['source_id'], 'cli_ids' ),
				fn() => $service->translate_post( $row['source_id'], $row['language'], $provider, false, TranslationService::include_meta( false, 'cli', $row['source_id'], $row['language'] ), target_id: $row['post_id'], include_edited: $edited )
			);
		} catch ( \Throwable $e ) {
			// Kept by translate_post(): edits since its last machine write, or no record of one.
			if ( $e instanceof \PerfLocale\MachineTranslation\NotSavedException && TranslationService::KEPT_EDITED === $e->getCode() ) {
				return self::not_fixed( 'edited' );
			}

			$why = $e->getMessage();

			return str_starts_with( $why, self::GUARD ) ? self::not_fixed( substr( $why, strlen( self::GUARD ) ) ) : [ 'failed', wp_specialchars_decode( $why, ENT_QUOTES ) ];
		} finally {
			remove_filter( 'perflocale/mt/post_translate', $guard, PHP_INT_MAX );
		}

		$notes = implode( ' ', array_map( static fn ( $w ): string => Scalar::str( $w ), (array) ( $result['warnings'] ?? [] ) ) );

		if ( Scalar::int( $result['post_id'] ?? 0 ) !== $row['post_id'] ) {
			return [ 'failed', trim( sprintf( 'the source\'s %s translation is now post %d; check both. %s', $row['language'], Scalar::int( $result['post_id'] ?? 0 ), $notes ) ) ];
		}

		// Counted only when the content was written: a kept content still holds the damage.
		if ( ! self::wrote( $result ) ) {
			return [ 'failed', trim( 'its content was kept, so the damage is still there. ' . $notes ) ];
		}

		return [ 'fixed', $notes ];
	}

	/**
	 * A planned row as it is now: its plan, `unread` (a read failed) or `changed` (another hash than planned).
	 *
	 * @param array{post_id: int, language: string, source_id: int, issue: string, hash: string} $row    Planned row.
	 * @param bool                                                                               $edited --include-edited.
	 * @return string
	 */
	private function now( array $row, bool $edited ): string {
		$again = $this->plan( [ $row ], $edited );
		$now   = null === $again ? 'unread' : ( $again[0]['plan'] ?? 'gone' );

		return self::FIX === $now && ( $again[0]['hash'] ?? '' ) !== $row['hash'] ? 'changed' : $now;
	}

	/**
	 * The outcome of a row not written: failed when a read failed or the lock was lost, else skipped.
	 *
	 * @param string $now Plan now.
	 * @return array{0: string, 1: string}
	 */
	private static function not_fixed( string $now ): array {
		return match ( $now ) {
			'unread' => [ 'failed', 'its review state could not be read, so it was not changed.' ],
			'lock'   => [ 'failed', 'its lock was lost during the provider call, so it was not changed; run the command again.' ],
			default  => [ 'skipped', self::plan_text( $now, '' ) ],
		};
	}

	/**
	 * Whether translate_post() wrote the content (a kept content holds the damage still).
	 *
	 * @param array<string, mixed> $result translate_post() result.
	 * @return bool
	 */
	private static function wrote( array $result ): bool {
		return empty( $result['content_kept_source'] ) && ! in_array( 'content', array_map( static fn ( $k ): string => Scalar::str( $k ), (array) ( $result['kept'] ?? [] ) ), true );
	}

	/**
	 * --lang and --post-type as the scan reads them; a value that does not sanitize to itself is refused (an empty one
	 * would scan everything).
	 *
	 * @param array<string, string> $assoc_args Named args.
	 * @return array{0: string, 1: string}
	 */
	private static function selectors( array $assoc_args ): array {
		$out   = [];
		$names = [
			'lang'      => 'language slug',
			'post-type' => 'post type',
		];

		foreach ( $names as $key => $what ) {
			$raw   = isset( $assoc_args[ $key ] ) ? strtolower( trim( Scalar::str( $assoc_args[ $key ] ) ) ) : null;
			$value = null === $raw ? '' : sanitize_key( $raw );

			if ( null !== $raw && ( '' === $value || $value !== $raw ) ) {
				\WP_CLI::error( sprintf( '--%s=%s is not a %s, so nothing was changed. Name one, or leave the option out for all.', $key, Scalar::str( $assoc_args[ $key ] ), $what ) );
			}

			$out[] = $value;
		}

		return [ $out[0], $out[1] ];
	}

	/**
	 * The scan's rows, one per translation (its issues joined).
	 *
	 * @param LanguageRepository $langs Languages.
	 * @param string             $lang  Language slug ('' for all).
	 * @param string             $type  Post type ('' for all).
	 * @param int                $batch Links read per page.
	 * @return list<array{post_id: int, language: string, source_id: int, issue: string}>
	 */
	private function listed( LanguageRepository $langs, string $lang, string $type, int $batch ): array {
		$cursor = 0;
		$out    = [];

		try {
			do {
				$page   = DamagedBlockScan::page( $langs, $cursor, $batch, $lang, $type );
				$cursor = $page['next'];

				foreach ( $page['rows'] as $row ) {
					$id = $row['post_id'];

					$out[ $id ] ??= [
						'post_id'   => $id,
						'language'  => $row['language'],
						'source_id' => $row['source_id'],
						'issue'     => $row['issue'],
					];

					if ( ! str_contains( $out[ $id ]['issue'], $row['issue'] ) ) {
						$out[ $id ]['issue'] .= '; ' . $row['issue'];
					}
				}

				\PerfLocale\Cache\CacheManager::flush_runtime();
			} while ( null !== $cursor );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			\WP_CLI::error( wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}

		return array_values( $out );
	}

	/**
	 * Each row's plan: fix, `waiting` (an update waits for review), `protected` (password-protected source) or `edited`
	 * (without --include-edited: a person's edit, or what translate_post() keeps), whether a person edited it (yes, no, unknown) and its hash. Null when a
	 * read failed.
	 *
	 * @param array<int, array{post_id: int, language: string, source_id: int, issue: string}> $rows   Rows (more keys are ignored).
	 * @param bool                                                                             $edited --include-edited.
	 * @return list<array{post_id: int, language: string, language_id: int, source_id: int, issue: string, plan: string, edited: string, hash: string}>|null
	 */
	private function plan( array $rows, bool $edited ): ?array {
		$langs = \PerfLocale\Plugin::get_instance()->lang_repo();
		$v2    = self::review_records();
		$wait  = true === $v2 ? self::waiting( array_column( $rows, 'post_id' ) ) : [];
		$repo  = true === $v2 ? new PendingChangeRepository() : null;
		$out   = [];

		if ( null === $v2 || null === $wait ) {
			return null;
		}

		foreach ( $rows as $row ) {
			global $wpdb;

			$language_id = Scalar::int( Scalar::prop( $langs->find_by_slug( $row['language'] ), 'id' ) );
			$live        = PostTarget::read_checked( $row['post_id'], [] );
			$person      = 'unknown';

			if ( $language_id <= 0 || false === $live ) {
				return null;
			}

			if ( null === $live ) {
				continue;
			}

			if ( null !== $repo ) {
				$newest = $repo->newest_applied_narrow( 'post', $row['post_id'], $language_id );

				// Checked at once: a failed read answers null, as "no record" does, and the next query clears last_error.
				if ( ! $wpdb instanceof \wpdb || '' !== $wpdb->last_error ) {
					return null;
				}

				$person = null === $newest ? 'unknown' : ( HumanEdit::since( $newest, $live ) ? 'yes' : 'no' );
			}

			// Read past this process's cache: an editor may have protected or unpublished it since the first plan.
			wp_cache_delete( $row['source_id'], 'posts' );
			$source = get_post( $row['source_id'] );

			if ( ! $source instanceof \WP_Post && $wpdb instanceof \wpdb && '' !== $wpdb->last_error ) {
				return null;
			}

			$linked = TranslationService::linked_now( $row['source_id'], $language_id );

			if ( null === $linked ) {
				return null;
			}

			// A protected source is never sent here, whatever perflocale/mt/send_password_protected answers.
			$plan = match ( true ) {
				! $source instanceof \WP_Post => 'source_gone',
				$linked !== $row['post_id'] => 'relinked',
				! self::may_repair( $source->ID, $row['post_id'] ) => 'no_rights',
				isset( $wait[ $row['post_id'] ] ) => 'waiting',
				'' !== $source->post_password => 'protected',
				'publish' !== $source->post_status => 'unpublished',
				'yes' === $person && ! $edited => 'edited',
				default => self::FIX,
			};

			// A plain run keeps what translate_post() keeps: edits since its last machine write, or no record of one.
			if ( self::FIX === $plan && ! $edited ) {
				$kept = TranslationService::kept_for_edits( $row['source_id'], $row['post_id'] );

				if ( null === $kept ) {
					return null;
				}

				$plan = '' === $kept ? $plan : 'edited';
				// The record answers who changed it last: '' proves no edit.
				$person = match ( $kept ) {
					'edited'  => 'yes',
					'unknown' => 'unknown',
					default   => 'no',
				};
			}

			$out[] = [
				'post_id'     => $row['post_id'],
				'language'    => $row['language'],
				'language_id' => $language_id,
				'source_id'   => $row['source_id'],
				'issue'       => $row['issue'],
				'plan'        => $plan,
				'edited'      => $person,
				'hash'        => Scalar::str( $live['hash'] ),
			];
		}

		return $out;
	}

	/**
	 * Whether review records exist (database version 2+), read past the option cache; null when the read failed.
	 *
	 * @return bool|null
	 */
	private static function review_records(): ?bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A failed read must not look like version 0.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, 'perflocale_db_version' ) );

		return '' !== $wpdb->last_error ? null : Scalar::int( $raw ) >= 2;
	}

	/**
	 * The acting user's rights for this repair: edit and read the source, edit the translation it overwrites; the host
	 * filter can refuse each but not grant it.
	 *
	 * @param int $source_id      Source post.
	 * @param int $translation_id Translation post.
	 * @return bool
	 */
	private static function may_repair( int $source_id, int $translation_id ): bool {
		return \PerfLocale\Util\ObjectPermission::edit_narrowed( $source_id )
			&& \PerfLocale\Util\ObjectPermission::read_narrowed( $source_id )
			&& \PerfLocale\Util\ObjectPermission::edit_narrowed( $translation_id );
	}

	/**
	 * Translations with an update waiting for review, as id => true; null when the read failed.
	 *
	 * @param array<int, int> $ids Translation ids.
	 * @return array<int, true>|null
	 */
	private static function waiting( array $ids ): ?array {
		global $wpdb;

		$out = [];

		if ( [] === $ids ) {
			return $out;
		}

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		foreach ( array_chunk( array_values( $ids ), 500 ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN list is placeholders only.
			$found = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT object_id FROM %i WHERE object_type = %s AND status = %s AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( [ Schema::table( 'pending_changes' ), 'post', PendingChangeRepository::STATUS_PENDING ], $chunk )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

			if ( '' !== $wpdb->last_error ) {
				return null;
			}

			foreach ( $found as $id ) {
				$out[ Scalar::int( $id ) ] = true;
			}
		}

		return $out;
	}

	/**
	 * The warning for planned rows whose edits cannot be told apart, '' for none. Only --include-edited replaces them.
	 *
	 * @param list<array{edited: string}> $todo   Planned rows.
	 * @param bool                        $edited --include-edited.
	 * @return string
	 */
	private static function whole_text_warning( array $todo, bool $edited ): string {
		$unknown = $edited ? count( array_filter( $todo, static fn ( array $p ): bool => 'unknown' === $p['edited'] ) ) : 0;

		return $unknown > 0 ? sprintf( '%d of them have no record of their last automatic write, so a change a person made in them cannot be told apart: their whole text is replaced.', $unknown ) : '';
	}

	/**
	 * What happens to a row, as a sentence end.
	 *
	 * @param string $plan   fix, waiting, protected, unpublished, source_gone, relinked, no_rights, edited, changed or gone.
	 * @param string $edited yes, no or unknown.
	 * @return string
	 */
	private static function plan_text( string $plan, string $edited ): string {
		return match ( $plan ) {
			'waiting'   => 'skipped: an update waits for review (wp perflocale review list).',
			'edited'    => 'unknown' === $edited ? 'skipped: it has no record of its last automatic write, so a person\'s edit cannot be ruled out; --include-edited replaces it too.' : 'skipped: a person edited it since the last automatic write; --include-edited replaces it too.',
			'gone'      => 'skipped: it no longer exists.',
			'changed'   => 'skipped: it changed after the plan was printed; run the command again.',
			'protected' => 'skipped: its source is password-protected; repair it with wp perflocale translate <source> --to=<lang>.',
			'unpublished' => 'skipped: its source is not published.',
			'source_gone' => 'skipped: its source no longer exists.',
			'relinked'  => 'skipped: the source\'s translation in its language is another post now; run the command again.',
			'no_rights' => 'skipped: this user may not edit it or its source.',
			default     => 'yes' === $edited ? 'translated again from the source, replacing a person\'s edit (--include-edited).' : ( 'unknown' === $edited ? 'translated again from the source (not known whether a person edited it).' : 'translated again from the source.' ),
		};
	}
}
