<?php
/**
 * Machine translation of post meta fields.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Settings;
use PerfLocale\Translation\ContentSync;
use PerfLocale\Translation\PlaceholderMasker;
use PerfLocale\Translation\PostTranslationManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Machine-translates a curated set of meta fields (SEO, ACF / Meta Box / Pods text, add-on keys) from a source post
 * onto its translation, only where the translation still holds the source's value or nothing.
 * Contracts: docs-ai/11-code-rationale.md, "MetaTranslator: design contracts".
 */
final class MetaTranslator {

	/**
	 * Meta key of a post's meta machine-translation failures (as _perflocale_meta_copy_errors on the copy path).
	 */
	public const ERRORS_META_KEY = '_perflocale_meta_mt_errors';

	/** The meta_key_format of a field that stores code: copied from the source, never sent. */
	public const FORMAT_COPY = 'copy';

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private readonly Settings $settings;

	/**
	 * Translation service.
	 *
	 * @var TranslationService
	 */
	private readonly TranslationService $service;

	/**
	 * Constructor.
	 *
	 * @param Settings           $settings Plugin settings.
	 * @param TranslationService $service  Translation service (provider choice, monthly cap and usage shared with posts).
	 */
	public function __construct( Settings $settings, TranslationService $service ) {
		$this->settings = $settings;
		$this->service  = $service;
	}

	/**
	 * Resolve the MT-able meta keys for a post via the curated registry.
	 *
	 * @param string $post_type      Post type.
	 * @param int    $post_id        Source post ID (0 = type-level resolution,
	 *                               used by the cost estimator; addons may
	 *                               expand per-post keys like repeater rows
	 *                               when > 0).
	 * @param int    $translation_id Translation post ID the values are written
	 *                               to (0 when unknown).
	 * @return list<string>
	 */
	public function get_mt_meta_keys( string $post_type, int $post_id = 0, int $translation_id = 0 ): array {
		return self::keys_of( $this->settings, $post_type, $post_id, $translation_id );
	}

	/**
	 * The MT-able meta keys without an instance (the creation copy records them).
	 *
	 * @param Settings $settings       Plugin settings.
	 * @param string   $post_type      Post type.
	 * @param int      $post_id        Source post ID (0 = type-level).
	 * @param int      $translation_id Translation post ID (0 when unknown).
	 * @return list<string>
	 */
	public static function keys_of( Settings $settings, string $post_type, int $post_id = 0, int $translation_id = 0 ): array {
		// Switched to another blog, no meta key is known to be text there (the job reports the skip).
		if ( \PerfLocale\Translation\Fields\FieldMap::definitions_unavailable() ) {
			return [];
		}

		/**
		 * The machine-translatable meta keys: leaf text a translator would rewrite (text, textarea, rich text). Never
		 * structural keys, URLs, emails or serialized values (those go on perflocale/translatable_meta_keys).
		 *
		 * @hook perflocale/mt/translatable_meta_keys
		 *
		 * @param string[] $keys           Meta keys to machine-translate.
		 * @param string   $post_type      Post type being translated.
		 * @param int      $post_id        Source post ID (0 for type-level queries).
		 * @param int      $translation_id Translation post ID the values are
		 *                                 written to (0 when unknown).
		 */
		// The field addons' map builds under this filter share one answer of the copy patterns.
		$window = \PerfLocale\Translation\PostTranslationWrites::open_patterns_window();

		try {
			$keys = (array) apply_filters( 'perflocale/mt/translatable_meta_keys', [], $post_type, $post_id, $translation_id );
		} finally {
			if ( $window ) {
				\PerfLocale\Translation\PostTranslationWrites::close_patterns_window();
			}
		}

		// Non-empty strings only: a sloppy filter's ints or bools would become junk keys, an array a warning.
		$keys = array_values( array_unique( array_filter( $keys, static fn( $k ): bool => is_string( $k ) && trim( $k ) !== '' ) ) );

		if ( $keys !== [] ) {
			// A credential-named key or WooCommerce product data is never sent to a provider or overwritten.
			$patterns = PostTranslationManager::mt_sensitive_meta_patterns();
			$keys     = array_values( array_filter( $keys, static fn( string $k ): bool => ! PostTranslationManager::is_sensitive_meta_key( $k, $patterns ) && ! \PerfLocale\Translation\Fields\HardExclusions::is_product_data_key( $k, $post_type ) ) );
		}

		if ( $keys === [] ) {
			return [];
		}

		// Mirror keys are source-owned (re-copied on every sync) and can hold builder JSON: never translated.
		$sync_fields = (array) $settings->get( 'sync_fields', [] );
		/** This filter is documented in src/Translation/ContentSync.php */
		$mirror = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', $sync_fields, $post_type );

		return array_values( array_diff( $keys, array_map( 'strval', $mirror ) ) );
	}

	/**
	 * Machine-translate the registered meta keys from a source post onto its translation.
	 *
	 * @param int                $source_id      Source post ID.
	 * @param int                $translation_id Translation post ID (the write target).
	 * @param string             $source_lang    Source language slug.
	 * @param string             $target_lang    Target language slug.
	 * @param string             $provider_id    Provider override ('' = configured default).
	 * @param bool               $equal_only     Back-fill: an empty field is left; others as the record rule decides (pick()).
	 * @param array<int, string> $refresh        Fields with no record that are translated even though they differ from the source.
	 * @return array{translated:int, skipped:int, failed:int, errors:array<int,string>, no_record:int, edited:int, withheld?:string}
	 *   no_record: fields kept because they differ from the source and have no record; edited: kept, changed since their record; withheld: why the caller's send
	 *   rule withheld fields ('' for none given); they count as skipped.
	 * @throws DeadlineReachedException When a call does not fit the slice's deadline (nothing written).
	 * @throws \RuntimeException When the source is a variation (nothing sent).
	 */
	public function translate_post_meta( int $source_id, int $translation_id, string $source_lang, string $target_lang, string $provider_id = '', bool $equal_only = false, array $refresh = [] ): array {
		$result = [
			'translated' => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'errors'     => [],
			'no_record'  => 0,
			'edited'     => 0,
		];

		$post_type = (string) get_post_type( $source_id );

		if ( $post_type === '' || $translation_id <= 0 || $source_id === $translation_id ) {
			return $result;
		}

		// A variation is never a source: its texts are sent with its product's translation (translate_post() refuses too).
		if ( \PerfLocale\BootstrapWrites::inherits_parent_language( $post_type ) ) {
			/* translators: %d: a variation id. */
			throw new \RuntimeException( esc_html( sprintf( __( '#%d is a variation: pass its product.', 'perflocale' ), $source_id ) ) );
		}

		$keys = $this->get_mt_meta_keys( $post_type, $source_id, $translation_id );

		// The ReSync capture of a started machine translation takes these keys; without a capture the class is not loaded.
		if ( class_exists( \PerfLocale\Resync\SyncRecorder::class, false ) ) {
			\PerfLocale\Resync\SyncRecorder::note_mt_keys( $source_id, $translation_id, $keys );
		}

		// A key listed for the source but not for this translation counts as skipped.
		$unlisted           = count( array_diff( $this->get_mt_meta_keys( $post_type, $source_id ), $keys ) );
		$result['skipped'] += $unlisted;

		// Open: a key this run did not settle (not tried, withheld, owned by a concurrent edit), so the failure record
		// may still describe it and is only added to; settled keys are translated, proven blank or owned by a person.
		$open = $equal_only || $unlisted > 0;

		if ( $keys === [] ) {
			return $result;
		}

		// The breadcrumb's lines before the provider wait: only these may be replaced or cleared (unread: none).
		$start = self::crumb( $translation_id )[0] ?? [];

		// Keys a person emptied on this translation (its seed-cleared marker), the record of PerfLocale's writes and the fields
		// as stored, in one read past the cache: unread, nothing is sent.
		require_once __DIR__ . '/MetaWritten.php';

		$marker = self::read_rows( $translation_id, [ \PerfLocale\Translation\SyncMeta::SEED_CLEARED_META, MetaWritten::KEY, ...$keys ] );

		$picked = null === $marker ? null : self::pick( $source_id, $translation_id, $keys, $marker, $equal_only, $refresh );

		if ( null === $marker || null === $picked ) {
			$this->busy_with_answers();

			foreach ( $keys as $key ) {
				++$result['failed'];
				$result['errors'][] = sprintf( null === $marker ? 'Meta key "%s" was not translated: the fields a person cleared on this translation could not be read.' : 'Meta key "%s" was not translated: the fields a person changed on this translation could not be read.', (string) $key );
			}

			$this->record_errors( $translation_id, $result['errors'], true, $start );

			return $result;
		}

		$to_translate        = $picked['send'];
		$target_rows         = $picked['rows'];
		$blank               = $picked['blank'];
		$result['skipped']  += $picked['skipped'];
		$result['no_record'] = count( $picked['no_record'] );
		$result['edited']    = count( $picked['edited'] );
		$open                = $open || $picked['open'];

		// A blank source counts as settled only when its rows, read past the cache, hold no text.
		if ( [] !== $blank ) {
			$source_rows = self::read_rows( $source_id, $blank );

			foreach ( $blank as $key ) {
				$open = $open || null === $source_rows || [] !== array_filter( $source_rows[ $key ] ?? [], static fn( ?string $v ): bool => null === $v || '' !== trim( $v ) );
			}
		}

		if ( $to_translate === [] ) {
			// Nothing to do and nothing failed: an old failure breadcrumb is cleared once every key is settled.
			if ( ! $open ) {
				self::store_errors( $translation_id, [], $start );
			}

			return $result;
		}

		// Least trust: a source an author or last editor without unfiltered_html wrote keeps only what such a user may
		// save (core never filters meta), before anything is sent, copied or kept.
		require_once __DIR__ . '/../Translation/SourceTrust.php';

		$raw = SendGate::raw() && $this->service->source_trusted( $source_id );

		// The source values as read: the record names what each field was translated from.
		$sources = $to_translate;

		// A key kses cannot clean (it failed) fails alone, unsent, its existing value kept.
		$refused = [];

		foreach ( $raw ? [] : $to_translate as $key => $val ) {
			try {
				$to_translate[ $key ] = \PerfLocale\Translation\SourceTrust::mt_source( $val );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$refused[] = (string) $key;
				unset( $to_translate[ $key ] );
			}
		}

		// Masked values to send; the $verbatim ones are copied, as the acting user saves them.
		$masked_by_key = [];
		$verbatim      = [];
		$formats       = [];
		foreach ( $to_translate as $key => $val ) {
			// Masking runs kses too.
			try {
				[ $formats[ $key ], $masked_by_key[ $key ], $copied ] = $this->outgoing( (string) $key, $val, $post_type, $source_id, $target_lang );
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				$refused[] = (string) $key;
				unset( $to_translate[ $key ] );
				continue;
			}

			if ( $copied ) {
				$verbatim[ $key ] = true;
			}
		}

		$cleaned = array_map( static fn( string $key ): string => sprintf( 'Meta key "%s" could not be cleaned; existing value kept.', $key ), $refused );

		// Every key refused: nothing to send or read back (an empty `IN ()` is a MySQL syntax error).
		if ( $to_translate === [] ) {
			$result['failed'] += count( $refused );
			$result['errors']  = $cleaned;
			$this->record_errors( $translation_id, $cleaned, $open, $start );

			/** This action is documented below. */
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, $refused, implode( ' | ', $cleaned ) );

			return $result;
		}

		// Monthly cap for the meta values (translate_post() checks title, content and excerpt only); over it: record and skip.
		// A bulk slice or a run with paid answers skips it: kept_batch() asks for the unanswered requests before each send.
		$estimated = 0;
		foreach ( $to_translate as $key => $v ) {
			if ( ! isset( $verbatim[ $key ] ) ) {
				$estimated += \PerfLocale\Util\Utf8::length( $v );
			}
		}

		$usage_unread = false;
		if ( $estimated > 0 && ! $this->service->counts_unanswered() && $this->service->would_exceed_limit( $estimated, $provider_id, $usage_unread ) ) {
			$result['failed']   = count( $to_translate ) - count( $verbatim ) + count( $refused );
			$result['skipped'] += count( $verbatim );
			$msg                = $usage_unread
				? __( 'Meta fields skipped because monthly usage could not be read. Try again.', 'perflocale' )
				: __( 'Meta fields skipped: monthly machine-translation character limit reached.', 'perflocale' );
			$result['errors'][] = $msg;
			$this->record_errors( $translation_id, [ $msg ], $open, $start );

			/** This action is documented below. */
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, array_merge( array_keys( $to_translate ), $refused ), $msg );

			return $result;
		}

		$ordered_keys = array_keys( $masked_by_key );

		// Batch per destination format: a key an add-on declares 'text' uses the provider's text mode and text
		// sanitising; every other key stays 'html' with the allowlist sanitiser.
		$keys_by_format = [];
		$pieces         = [];
		foreach ( $ordered_keys as $key ) {
			if ( isset( $verbatim[ $key ] ) ) {
				continue;
			}

			if ( KeywordList::FORMAT === $formats[ $key ] ) {
				// Masked first, so a placeholder's own comma never splits a keyword.
				$pieces[ $key ]           = KeywordList::split( $masked_by_key[ $key ][0] );
				$keys_by_format['text'][] = $key;
				continue;
			}

			$keys_by_format[ $formats[ $key ] ][] = $key;
		}

		// Provider calls per format; results go back by index into $ordered_keys.
		$translated = array_fill( 0, count( $ordered_keys ), '' );
		$key_index  = array_flip( $ordered_keys );
		$done       = [];
		$withheld   = null;
		$stopped    = null;

		try {
			foreach ( $keys_by_format as $fmt => $group_keys ) {
				$group_batch = [];
				$labels      = [];
				$lists       = [];
				foreach ( $group_keys as $key ) {
					/* translators: %s: meta key */
					$label = sprintf( __( 'meta key %s', 'perflocale' ), (string) $key );

					if ( isset( $pieces[ $key ] ) ) {
						$lists[ count( $group_batch ) ] = count( $pieces[ $key ] );
					}

					foreach ( $pieces[ $key ] ?? [ $masked_by_key[ $key ][0] ] as $text ) {
						$group_batch[] = $text;
						$labels[]      = $label;
					}
				}

				$group_out = [];
				$at        = 0;
				$next      = 0;

				// One call per provider request, so what a request paid for is written when a later one stops. A bulk slice asks
				// the cap for the whole group first and stops with its answers kept.
				$sizes = $this->service->refusal_stops() ? [ count( $group_batch ) ] : $this->service->request_sizes( $group_batch, $fmt, $provider_id );

				foreach ( $sizes as $request => $size ) {
					// The send gate, read again before each request: a post protected or withdrawn meanwhile sends no more.
					$withheld = $this->service->withheld();

					if ( null !== $withheld ) {
						break 2;
					}

					$from = count( $group_out );

					// A keyword list is saved whole: its requests are admitted together before the first, or a part is paid and dropped.
					$whole = self::list_texts( $lists, $from, array_slice( $sizes, $request ) );

					if ( $whole > $size ) {
						$this->service->admit_unanswered( array_slice( $group_batch, $from, $whole ), $source_lang, $target_lang, $provider_id, $fmt );
					}

					// Brings the monthly cap, the count-mismatch failure and the format's sanitising.
					array_push( $group_out, ...array_values( $this->service->translate_batch_texts( array_slice( $group_batch, $from, $size ), $source_lang, $target_lang, $provider_id, false, $fmt, array_slice( $labels, $from, $size ) ) ) );

					// Every key whose texts are all answered.
					for ( $key = $group_keys[ $next ] ?? null; null !== $key; $key = $group_keys[ ++$next ] ?? null ) {
						$n = isset( $pieces[ $key ] ) ? count( $pieces[ $key ] ) : 1;

						if ( $at + $n > count( $group_out ) ) {
							break;
						}

						// An unusable keyword leaves '' here: the failure below keeps the whole existing value.
						$translated[ $key_index[ $key ] ] = isset( $pieces[ $key ] ) ? (string) KeywordList::join( array_slice( $group_out, $at, $n ), $n ) : $group_out[ $at ];
						$at                              += $n;
						$done[ $key ]                     = true;
					}
				}
			}
		} catch ( \Throwable $e ) {
			// The send gate withheld a request of this group: its fields are withheld, the groups before it are kept.
			$withheld = $this->service->take_withheld();

			if ( null === $withheld ) {
				// In a job slice a stop redoes the post, still marked pending, in its next run; elsewhere it is a meta failure.
				if ( $e instanceof DeadlineReachedException && $this->service->in_job() ) {
					throw $e;
				}

				// A cap refusal in a bulk slice, or an unread counter in any job: the job stops with the answers it paid for.
				if ( $e instanceof NotSentException && ( $this->service->refusal_stops() || ( NotSentException::UNREAD === $e->getCode() && $this->holds_answers() ) ) ) {
					throw $e;
				}

				// No credit or a refused key in a bulk slice: as a cap refusal, no later text can be sent either.
				if ( $this->service->refusal_stops() && '' !== AbstractProvider::stop_reason( $e ) ) {
					throw $e;
				}

				// A ReSync run's count that could not be read stops the run as its sends do (never "meta skipped").
				if ( $e instanceof NotSentException && NotSentException::RUN_UNREAD === $e->getCode() ) {
					throw $e;
				}

				$msg = $e instanceof NotSentException && NotSentException::RUN_OVER === $e->getCode()
					/* translators: %s: the number of characters approved for the run. */
					? sprintf( __( 'Meta fields skipped: this run reached the %s characters you approved. Translate these fields by hand.', 'perflocale' ), number_format_i18n( $e->approved ) )
					: $e->getMessage();

				// The groups answered before it are paid: they are saved below, and only the rest fails.
				if ( [] !== $done ) {
					$stopped = $msg;
				} else {
					$result['failed']   = count( $to_translate ) - count( $verbatim ) + count( $refused );
					$result['skipped'] += count( $verbatim );
					$result['errors'][] = $msg;
					$this->record_errors( $translation_id, [ $msg ], $open, $start );

					/** This action is documented below (fires per failed batch too). */
					do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, array_merge( array_keys( $to_translate ), $refused ), $msg );

					return $result;
				}
			}
		}

		if ( null !== $withheld ) {
			$result['withheld'] = $withheld;
			$open               = true;
		}

		$errors            = null === $stopped ? $cleaned : [ $stopped, ...$cleaned ];
		$result['failed'] += count( $refused );
		$written           = [];
		$noted             = [];

		// The provider wait can take minutes and another request may have saved a field meanwhile: re-read the rows past
		// the cache, once for the batch.
		$current = self::read_rows( $translation_id, $ordered_keys );

		if ( null === $current ) {
			$this->busy_with_answers();
		}

		foreach ( $ordered_keys as $i => $ordered_key ) {
			// A numeric key such as "2024" is an int array key here.
			$key = (string) $ordered_key;

			// Withheld by the send rule before it was sent: skipped, not a failure.
			if ( null !== $withheld && ! isset( $verbatim[ $ordered_key ] ) && ! isset( $done[ $ordered_key ] ) ) {
				++$result['skipped'];
				continue;
			}

			// Its call failed after another was answered: named once, above.
			if ( null !== $stopped && ! isset( $verbatim[ $ordered_key ] ) && ! isset( $done[ $ordered_key ] ) ) {
				++$result['failed'];
				continue;
			}

			if ( null === $current ) {
				++$result['failed'];
				$errors[] = sprintf( 'Meta key "%s" could not be re-checked before saving; existing value kept.', $key );
				continue;
			}

			$snapshot = array_map( 'maybe_serialize', $target_rows[ $key ] );

			if ( ( $current[ $key ] ?? [] ) !== $snapshot ) {
				// Changed during the provider wait: that edit owns the field.
				$open = true;
				++$result['skipped'];
				continue;
			}

			if ( isset( $verbatim[ $ordered_key ] ) ) {
				// Placeholders only, or a 'copy' key: the source value as the acting user would save it.
				try {
					$copied = \PerfLocale\Resync\SaveProbe::as_user( $to_translate[ $ordered_key ] );
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					++$result['failed'];
					$errors[] = sprintf( 'Meta key "%s" could not be cleaned; existing value kept.', $key );
					continue;
				}

				$state = $this->write( $translation_id, $key, $copied, $target_rows[ $ordered_key ], $snapshot );

				if ( 'failed' === $state ) {
					++$result['failed'];
					$errors[] = sprintf( 'Meta key "%s" could not be saved; existing value kept.', $key );
					continue;
				}

				if ( 'written' === $state ) {
					$written[] = $key;
				}

				if ( 'written' === $state || 'unchanged' === $state ) {
					$noted[ $key ] = [ MetaWritten::COPIED, $sources[ $ordered_key ], MetaWritten::as_stored( $translation_id, $key, $copied ) ];
				}

				++$result['skipped'];
				continue;
			}

			$out = isset( $translated[ $i ] ) ? (string) $translated[ $i ] : '';

			if ( trim( $out ) === '' ) {
				++$result['failed'];
				$errors[] = sprintf( 'Empty translation for meta key "%s"; source value kept.', $key );
				continue;
			}

			// The MT allowlist with the placeholders back; the source's own held elements kept where they are text.
			$kept = false;

			try {
				$restored = TranslationService::sanitize_mt_value_kept( PlaceholderMasker::restore( $out, $masked_by_key[ $key ][1] ), $to_translate[ $key ], $kept );
				$lost     = ! PlaceholderMasker::preserves_placeholders( $to_translate[ $key ], $restored );
				// Kept source markup under the acting user's rules (KSES without unfiltered_html), as 'copy' saves it.
				$value = $kept && ! $lost ? \PerfLocale\Resync\SaveProbe::as_user( $restored ) : $restored;
			} catch ( \PerfLocale\Translation\KsesFailed $e ) {
				++$result['failed'];
				$errors[] = sprintf( 'Meta key "%s" could not be cleaned; existing value kept.', $key );
				continue;
			}

			// A result that dropped a placeholder would break an SEO template or format string: keep the source.
			if ( $lost ) {
				++$result['failed'];
				$errors[] = sprintf( 'Placeholder lost in meta key "%s"; source value kept.', $key );
				continue;
			}

			$state = $this->write( $translation_id, $key, $value, $target_rows[ $key ], $snapshot );

			if ( 'conflict' === $state ) {
				$open = true;
				++$result['skipped'];
				continue;
			}

			if ( 'failed' === $state ) {
				++$result['failed'];
				$errors[] = sprintf( 'Meta key "%s" could not be saved; existing value kept.', $key );
				continue;
			}

			if ( 'written' === $state ) {
				$written[] = $key;
			}

			$noted[ $key ] = [ MetaWritten::SENT, $sources[ $key ], MetaWritten::as_stored( $translation_id, $key, $value ) ];

			++$result['translated'];
		}

		// Read back past the cache once: a field recorded only while it holds what this run wrote.
		MetaWritten::note( $translation_id, $noted );

		// The same values for ReSync's state: a hash its field no longer matches is a person's (SyncRecorder::mt_capture()).
		if ( [] !== $noted && class_exists( \PerfLocale\Resync\SyncRecorder::class, false ) ) {
			\PerfLocale\Resync\SyncRecorder::note_mt_values( $source_id, $translation_id, array_map( static fn( array $write ): string => $write[2], $noted ) );
		}

		if ( $written !== [] ) {
			/**
			 * Fires after machine translation changed meta values on a translation, before any failure of the same run is
			 * reported; keys that already held the translation are not listed.
			 *
			 * @hook perflocale/mt/meta_translated
			 *
			 * @param int      $translation_id Translation post ID (the post written to).
			 * @param string[] $written_keys   Meta keys whose value was written.
			 * @param int      $source_id      Source post ID.
			 */
			do_action( 'perflocale/mt/meta_translated', $translation_id, $written, $source_id );
		}

		if ( $errors === [] && $result['failed'] === 0 && ! $open ) {
			// A clean run that settled every key clears an old failure breadcrumb.
			self::store_errors( $translation_id, [], $start );
		}

		if ( $errors !== [] ) {
			$result['errors'] = $errors;
			$this->record_errors( $translation_id, $errors, $open, $start );

			/**
			 * Fires when meta values failed to machine-translate; the post translation is unaffected.
			 *
			 * @hook perflocale/mt/meta_translate_failed
			 *
			 * @param int      $source_id      Source post ID.
			 * @param int      $translation_id Translation post ID.
			 * @param string[] $keys           Keys involved in the failure.
			 * @param string   $message        Human-readable summary.
			 */
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, array_merge( $ordered_keys, $refused ), implode( ' | ', $errors ) );
		}

		return $result;
	}

	/**
	 * How many texts from $from the next requests carry until every keyword list they begin is complete: the request that
	 * ends one list may begin the next.
	 *
	 * @param array<int, int> $lists Keyword lists, in order: position of the first text => number of texts.
	 * @param int             $from  First text of the next request.
	 * @param array<int, int> $sizes Texts per request, from the next one on.
	 * @return int
	 */
	private static function list_texts( array $lists, int $from, array $sizes ): int {
		$count = (int) array_shift( $sizes );

		foreach ( $lists as $first => $texts ) {
			if ( $first < $from || $first >= $from + $count ) {
				continue;
			}

			while ( [] !== $sizes && $from + $count < $first + $texts ) {
				$count += array_shift( $sizes );
			}
		}

		return $count;
	}

	/**
	 * Whether a job holds paid answers of this post, which its next run reads.
	 *
	 * @return bool
	 */
	private function holds_answers(): bool {
		return $this->service->counts_unanswered() && $this->service->in_job();
	}

	/**
	 * A read that failed while a job holds paid answers: the job waits with them, as a finished run would drop them.
	 *
	 * @return void
	 * @throws NotSentException UNREAD.
	 */
	private function busy_with_answers(): void {
		if ( $this->holds_answers() ) {
			throw new NotSentException( esc_html__( 'The translation could not be read. Try again in a minute.', 'perflocale' ), NotSentException::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here.
		}
	}

	/**
	 * The fields a meta run would send (not those it copies), nothing sent or written (the CLI dry run); null when the
	 * reads failed.
	 *
	 * @param int                $source_id      Source post ID.
	 * @param int                $translation_id Translation post ID.
	 * @param string             $target_lang    Target language slug.
	 * @param bool               $equal_only     As translate_post_meta().
	 * @param array<int, string> $refresh        As translate_post_meta().
	 * @return array{send: array<string, int>, no_record: list<string>, edited: list<string>}|null Field => source characters (an upper bound).
	 */
	public function plan_post_meta( int $source_id, int $translation_id, string $target_lang, bool $equal_only, array $refresh = [] ): ?array {
		$post_type = (string) get_post_type( $source_id );

		// A variation is never a source: the run refuses it before it sends anything.
		$none = $post_type === '' || $translation_id <= 0 || $source_id === $translation_id || \PerfLocale\BootstrapWrites::inherits_parent_language( $post_type );
		$keys = $none ? [] : $this->get_mt_meta_keys( $post_type, $source_id, $translation_id );

		if ( [] === $keys ) {
			return [
				'send'      => [],
				'no_record' => [],
				'edited'    => [],
			];
		}

		require_once __DIR__ . '/MetaWritten.php';

		$marker = self::read_rows( $translation_id, [ \PerfLocale\Translation\SyncMeta::SEED_CLEARED_META, MetaWritten::KEY, ...$keys ] );

		if ( null === $marker ) {
			return null;
		}

		$picked = self::pick( $source_id, $translation_id, $keys, $marker, $equal_only, $refresh );

		if ( null === $picked ) {
			return null;
		}

		$sends = function ( string $val, string|int $key ) use ( $post_type, $source_id, $target_lang ): bool {
			try {
				return ! $this->outgoing( (string) $key, $val, $post_type, $source_id, $target_lang )[2];
			} catch ( \PerfLocale\Translation\KsesFailed ) {
				// The run refuses this field alone, unsent.
				return false;
			}
		};
		$send  = array_filter( $picked['send'], $sends, ARRAY_FILTER_USE_BOTH );

		return [
			'send'      => array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], $send ),
			'no_record' => $picked['no_record'],
			'edited'    => $picked['edited'],
		];
	}

	/**
	 * The one ownership rule of every meta run: which fields are translated. Empty: translated (not with $equal_only).
	 * With a record (MetaWritten): PerfLocale's value whose source changed, or its copy of the source; a field changed
	 * since the record is a person's. No record: only the source's exact value, unless ReSync's state proves a person set
	 * it, or a field listed in $refresh.
	 *
	 * @param int                                    $source_id      Source post ID.
	 * @param int                                    $translation_id Translation post ID.
	 * @param array<int, string>                     $keys           MT-able keys.
	 * @param array<string, array<int, string|null>> $marker         The translation's seed-cleared, record and field rows, read past the cache.
	 * @param bool                                   $equal_only     An empty field is left.
	 * @param array<int, string>                     $refresh        Fields with no record translated anyway.
	 * @return array{send: array<string, string>, rows: array<string, array<int, mixed>>, blank: list<string>, skipped: int, open: bool, no_record: list<string>, edited: list<string>}|null Null when ReSync's state, asked for a field with no record, could not be read.
	 */
	private static function pick( int $source_id, int $translation_id, array $keys, array $marker, bool $equal_only, array $refresh ): ?array {
		$cleared = array_fill_keys( array_filter( $marker[ \PerfLocale\Translation\SyncMeta::SEED_CLEARED_META ] ?? [], static fn( ?string $key ): bool => null !== $key && '' !== $key ), true );
		$records = MetaWritten::parse( $marker[ MetaWritten::KEY ] ?? [] );
		$refresh = array_fill_keys( $refresh, true );
		$person  = null;
		$out     = [
			'send'      => [],
			'rows'      => [],
			'blank'     => [],
			'skipped'   => 0,
			'open'      => false,
			'no_record' => [],
			'edited'    => [],
		];

		foreach ( $keys as $key ) {
			$key = (string) $key;

			if ( isset( $cleared[ $key ] ) ) {
				// Emptied by a person on this translation: stays empty.
				++$out['skipped'];
				continue;
			}

			$source_val = get_post_meta( $source_id, $key, true );

			if ( ! is_string( $source_val ) || trim( $source_val ) === '' ) {
				// A failed meta load reads as no value: such a key is proven blank below from its rows.
				if ( is_string( $source_val ) || false === $source_val ) {
					$out['blank'][] = $key;
				}

				++$out['skipped'];
				continue;
			}

			// As stored, not as a cache holds it: a person's value is neither sent for an older one nor hidden by it.
			$rows       = array_map( static fn( ?string $row ): mixed => null === $row ? null : maybe_unserialize( $row ), $marker[ $key ] ?? [] );
			$target_val = $rows[0] ?? '';

			// A password hash on either side is never sent or written back (the 108x line's FieldValuePolicy floor).
			if ( \PerfLocale\Translation\Fields\HardExclusions::is_password_hash( $source_val ) || \PerfLocale\Translation\Fields\HardExclusions::is_password_hash( $target_val ) ) {
				++$out['skipped'];
				continue;
			}

			if ( count( $rows ) > 1 ) {
				// Several rows: never overwritten.
				$out['open'] = true;
				++$out['skipped'];
				continue;
			}

			$filled = is_string( $target_val ) && '' !== $target_val;
			$send   = ! $equal_only;

			if ( $filled ) {
				$verdict = MetaWritten::verdict( $records[ $key ] ?? [], $source_val, $target_val );

				// Only without a record: PerfLocale's own later copy has one, and ReSync's older hash would call it a person's.
				if ( MetaWritten::NONE === $verdict && ! isset( $refresh[ $key ] ) ) {
					$person ??= self::person_fields( $translation_id );

					if ( null === $person ) {
						return null;
					}

					$verdict = isset( $person[ $key ] ) ? MetaWritten::EDITED : $verdict;
				}

				$send    = MetaWritten::STALE === $verdict || MetaWritten::COPY === $verdict
					|| ( MetaWritten::NONE === $verdict && ( $target_val === $source_val || isset( $refresh[ $key ] ) ) );

				if ( MetaWritten::NONE === $verdict && ! $send ) {
					$out['no_record'][] = $key;
				} elseif ( MetaWritten::EDITED === $verdict ) {
					$out['edited'][] = $key;
				}
			} elseif ( $equal_only ) {
				$send = false;
			}

			if ( ! $send ) {
				// A person's value, PerfLocale's settled translation, or an older value with no record: kept.
				++$out['skipped'];
				continue;
			}

			$out['send'][ $key ] = $source_val;
			$out['rows'][ $key ] = $rows;
		}

		return $out;
	}

	/**
	 * A field as it goes out: placeholders masked (SEO tags, printf tokens, {vars}), and whether it is copied, never sent: a
	 * 'copy' key, or a value with no letter outside them (in html also outside the shortcode tags the service holds back)
	 * that perflocale/mt/translate_letterless does not send (TranslationService::sends_item()).
	 *
	 * @param string $key         Meta key.
	 * @param string $val         Source value.
	 * @param string $post_type   Source post type.
	 * @param int    $source_id   Source post ID.
	 * @param string $target_lang Target language slug.
	 * @return array{0: string, 1: array{0: string, 1: array<int, string>}, 2: bool} Format, mask() result, copied.
	 */
	private function outgoing( string $key, string $val, string $post_type, int $source_id, string $target_lang ): array {
		$format = $this->meta_format( $key, $post_type, $source_id );
		$mask   = PlaceholderMasker::mask( $val );

		if ( self::FORMAT_COPY === $format ) {
			return [ $format, $mask, true ];
		}

		$masked = $mask[0];
		$count  = count( $mask[1] );

		if ( 'html' === $format && str_contains( $masked, '[' ) && self::has_translatable_letter( $masked, $count ) ) {
			$masked = ShortcodeMask::bare( $masked );
		}

		$copied = ! self::has_translatable_letter( $masked, $count ) && ! TranslationService::sends_item( self::without_placeholders( $masked, $count ), 'meta', $target_lang, false, $val );

		return [ $format, $mask, $copied ];
	}

	/**
	 * A meta key's machine-translation format.
	 *
	 * @internal CostEstimator (source 0: the type's).
	 * @param string $key       Meta key.
	 * @param string $post_type Source post type.
	 * @param int    $source_id Source post ID.
	 * @return string 'html', 'text', 'copy' or 'keywords'.
	 */
	public function meta_format( string $key, string $post_type, int $source_id ): string {
		/**
		 * Filter a meta key's machine-translation format: 'text' for plain-text meta (provider text mode, no entity
		 * escaping), 'html' (default) for markup, 'copy' for a field that stores code: the source value, never sent,
		 * saved under the acting user's HTML rules.
		 *
		 * @hook perflocale/mt/meta_key_format
		 * @param string $format    'html' (default), 'text', 'copy' or 'keywords' (a "kw1,kw2" list, each keyword sent alone).
		 * @param string $key       Meta key.
		 * @param string $post_type Source post type.
		 * @param int    $source_id Source post ID.
		 */
		$fmt = apply_filters( 'perflocale/mt/meta_key_format', 'html', $key, $post_type, $source_id );

		return match ( $fmt ) {
			'text', self::FORMAT_COPY, KeywordList::FORMAT => $fmt,
			default                   => 'html',
		};
	}

	/**
	 * Whether masked text keeps a letter without its placeholder sentinels (anything to translate).
	 *
	 * @param string $masked Text returned by PlaceholderMasker::mask().
	 * @param int    $count  Number of placeholders mask() replaced.
	 * @return bool
	 */
	private static function has_translatable_letter( string $masked, int $count ): bool {
		// Invalid UTF-8 (preg_match() false) is sent.
		return 0 !== preg_match( '/\p{L}/u', self::without_placeholders( $masked, $count ) );
	}

	/**
	 * Masked text without its placeholder sentinels.
	 *
	 * @param string $masked Text returned by PlaceholderMasker::mask().
	 * @param int    $count  Number of placeholders mask() replaced.
	 * @return string
	 */
	private static function without_placeholders( string $masked, int $count ): string {
		for ( $n = 0; $n < $count; $n++ ) {
			$masked = str_replace( '[[PFL_PH_' . $n . ']]', '', $masked );
		}

		return $masked;
	}

	/**
	 * Append lines to a translation's failure breadcrumb (for writers outside this class, such as WooCommerce variation
	 * texts).
	 *
	 * @param int      $post_id Translation post ID.
	 * @param string[] $errors  Error strings.
	 * @return void
	 */
	public static function record_meta_errors( int $post_id, array $errors ): void {
		if ( $post_id > 0 && $errors !== [] ) {
			self::store_errors( $post_id, $errors, [] );
		}
	}

	/**
	 * Store the failure breadcrumb on the translation: the lines this run started with are replaced when it settled every
	 * other key, else added to. Lines another run wrote meanwhile always stay.
	 *
	 * @param int                $translation_id Translation post ID.
	 * @param string[]           $errors         Error strings.
	 * @param bool               $open           A key the run did not settle (its old lines stay).
	 * @param array<int, string> $start          The lines at the run's start (crumb_lines()); none when that read failed.
	 * @return void
	 */
	private function record_errors( int $translation_id, array $errors, bool $open, array $start ): void {
		self::store_errors( $translation_id, $errors, $open ? [] : $start );
	}

	/**
	 * A breadcrumb's lines read past the cache, or null when the read failed.
	 *
	 * @param int $post_id Translation post ID.
	 * @return array{0: list<string>, 1: ?string}|null Lines and the row as stored (null: no row).
	 */
	private static function crumb( int $post_id ): ?array {
		$now = self::read_rows( $post_id, [ self::ERRORS_META_KEY ] );

		if ( null === $now ) {
			return null;
		}

		$stored = $now[ self::ERRORS_META_KEY ][0] ?? null;
		$lines  = null === $stored ? [] : maybe_unserialize( $stored );

		return [ array_values( array_filter( is_array( $lines ) ? $lines : [ $lines ], static fn( mixed $line ): bool => is_string( $line ) && '' !== $line ) ), $stored ];
	}

	/**
	 * Write the breadcrumb bound to its row as read now: drop $drop, add $errors; a row changed since is read again. A
	 * failed read writes nothing, so old lines are never taken for none.
	 *
	 * @param int                $post_id Translation post ID.
	 * @param string[]           $errors  Error strings to add.
	 * @param array<int, string> $drop    Lines to remove (the run's start lines it settled).
	 * @return void
	 */
	private static function store_errors( int $post_id, array $errors, array $drop ): void {
		global $wpdb;

		$errors = array_map( 'sanitize_text_field', array_map( 'strval', $errors ) );

		for ( $try = 0; $try < 3; ++$try ) {
			$crumb = self::crumb( $post_id );

			if ( null === $crumb || ! $wpdb instanceof \wpdb ) {
				return;
			}

			[ $old, $stored ] = $crumb;

			$lines = array_values( array_unique( array_merge( array_values( array_diff( $old, $drop ) ), $errors ) ) );

			if ( $lines === $old ) {
				return;
			}

			// wp_slash: the meta API unslashes $value, never $prev_value.
			if ( null === $stored ) {
				$done = \PerfLocale\Database\MetaRows::add( $post_id, self::ERRORS_META_KEY, wp_slash( $lines ) );
			} elseif ( [] === $lines ) {
				$sql = $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d AND meta_key = %s AND meta_value = %s', $wpdb->postmeta, $post_id, self::ERRORS_META_KEY, $stored );

				if ( ! is_string( $sql ) ) {
					return;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is the prepare() result: one DELETE bound to the value read; the cache is dropped below.
				$done = $wpdb->query( $sql );
				$done = is_int( $done ) && $done > 0;
			} else {
				$done = update_post_meta( $post_id, self::ERRORS_META_KEY, wp_slash( $lines ), maybe_unserialize( $stored ) );
			}

			wp_cache_delete( $post_id, 'post_meta' );

			// A changed row (or a lost reply that already wrote it) is read again.
			if ( false !== $done ) {
				return;
			}
		}
	}

	/**
	 * SyncRecorder::person_fields() while ReSync records this site's translations, also for a plan; [] else.
	 *
	 * @param int $translation_id Translation post ID.
	 * @return array<string, true>|null Null when it could not be read.
	 */
	private static function person_fields( int $translation_id ): ?array {
		return class_exists( \PerfLocale\Resync\SyncRecorder::class, false ) || \PerfLocale\Util\ResyncSwitch::on() ? \PerfLocale\Resync\SyncRecorder::person_fields( $translation_id ) : [];
	}

	/**
	 * Write one translated value over exactly the rows the snapshot saw.
	 *
	 * @param int               $post_id  Translation post ID.
	 * @param string            $key      Meta key.
	 * @param string            $value    Translated value (unslashed).
	 * @param array<int, mixed> $rows     The key's rows at the snapshot ([] = absent).
	 * @param array<int, mixed> $snapshot The same rows in stored (serialized) form.
	 * @return string 'written', 'unchanged' (the key already holds the value),
	 *                'conflict' (someone else wrote the key first) or 'failed'.
	 */
	private function write( int $post_id, string $key, string $value, array $rows, array $snapshot ): string {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		// wp_slash: the meta API unslashes key and value.
		if ( $rows === [] ) {
			// Absent at the snapshot: add only while it is still absent.
			$done = false !== \PerfLocale\Database\MetaRows::add( $post_id, $key, wp_slash( $value ) );
		} elseif ( $rows[0] === $value ) {
			return 'unchanged';
		} else {
			$stored = $snapshot[0] ?? null;

			if ( null !== $stored && ! is_string( $stored ) ) {
				return 'failed';
			}

			$holds = [];

			// On a charset ExpectedWrite cannot read core's UPDATE is sent as is; in a column stored in another one PHP's
			// bytes are not the stored ones (ASCII keys are): that column is then compared by core's `=` only.
			if ( null === ExpectedWrite::unbound_charset() ) {
				$holds = array_filter(
					[
						1 !== preg_match( '/[^\x00-\x7F]/', $key ) || ! ExpectedWrite::converts( $wpdb->postmeta, [ 'meta_key' ] ) ? ExpectedWrite::holds( 'meta_key', $key ) : '',
						! ExpectedWrite::converts( $wpdb->postmeta, [ 'meta_value' ] ) ? ExpectedWrite::holds( 'meta_value', $stored ) : '',
					]
				);
			}

			$hold = [] !== $holds ? self::hold( $post_id, $key, $rows[0], $stored, implode( ' AND ', $holds ) ) : null;

			if ( null !== $hold ) {
				add_filter( 'query', $hold, PHP_INT_MAX, 1 );
			}

			try {
				// The raw snapshot value: core never unslashes $prev_value.
				$done = false !== update_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ), empty( $rows[0] ) ? '' : $rows[0] );
			} finally {
				if ( null !== $hold ) {
					remove_filter( 'query', $hold, PHP_INT_MAX );
				}
			}
		}

		return $done ? 'written' : $this->settle_refused( $post_id, $key, $value, $snapshot );
	}

	/**
	 * `query` filter for write()'s update_post_meta(): its UPDATE matches only rows of exactly $key, and only while they
	 * hold $stored (also '' or NULL, which core's $prev_value ignores); another write at this level is refused.
	 *
	 * @param int         $post_id Translation post ID.
	 * @param string      $key     Meta key.
	 * @param mixed       $prev    The row's value at the snapshot, as read.
	 * @param string|null $stored  The same value as stored.
	 * @param string      $holds   SQL condition the row must meet (ExpectedWrite::holds()).
	 * @return \Closure(mixed): mixed
	 */
	private static function hold( int $post_id, string $key, mixed $prev, ?string $stored, string $holds ): \Closure {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$level = ExpectedWrite::level();
		$where = ' AND `meta_key` = ' . ExpectedWrite::literal( $key ) . ( empty( $prev ) ? '' : ' AND `meta_value` = ' . ExpectedWrite::literal( (string) $stored ) );
		$tails = [ ' WHERE `post_id` = ' . $post_id . $where, " WHERE `post_id` = '" . $post_id . "'" . $where ];
		$head  = 'UPDATE `' . $wpdb->postmeta . '` SET `meta_value` = ';
		$add   = 'INSERT INTO `' . $wpdb->postmeta . '`';
		$seen  = false;

		return static function ( $query ) use ( $post_id, $key, $holds, $level, $head, $tails, $add, &$seen ) {
			if ( ! is_string( $query ) || '' === $query || ! ExpectedWrite::at( $level ) || ! ExpectedWrite::writes( $query ) ) {
				return $query;
			}

			$bound = $seen ? null : ExpectedWrite::bind( $query, $head, $tails, $holds );
			$seen  = true;

			// Any other write at this level is refused; core's add_metadata() INSERT means the person deleted the key.
			if ( null === $bound && ! str_starts_with( ltrim( $query ), $add ) ) {
				ExpectedWrite::refused( sprintf( 'meta key "%s" of post %d', $key, $post_id ) );
			}

			return $bound ?? '';
		};
	}

	/**
	 * Why a write did not land (core's false is also "already holds the value"): decided from the cached rows, the table
	 * read only when the cache disagrees. Docs: docs-ai/11-code-rationale.md, "MetaTranslator: a write that did not land".
	 *
	 * @param int               $post_id  Translation post ID.
	 * @param string            $key      Meta key.
	 * @param string            $value    Translated value (unslashed).
	 * @param array<int, mixed> $snapshot The key's rows at the snapshot, stored form.
	 * @return string 'written', 'unchanged', 'conflict' or 'failed'.
	 */
	private function settle_refused( int $post_id, string $key, string $value, array $snapshot ): string {
		// The value core compared against and would have stored.
		$expected = maybe_serialize( sanitize_meta( $key, $value, 'post', (string) get_object_subtype( 'post', $post_id ) ) );
		$cached   = array_map( 'maybe_serialize', array_values( (array) get_metadata_raw( 'post', $post_id, $key, false ) ) );

		if ( $cached === [ $expected ] ) {
			return 'unchanged';
		}

		$now = self::read_rows( $post_id, [ $key ] );

		if ( null === $now ) {
			return 'failed';
		}

		$now = $now[ $key ] ?? [];

		if ( $now === [ $expected ] ) {
			// The row holds the value, the cache does not: the invalidation core does after an UPDATE that changed a row.
			wp_cache_delete( $post_id, 'post_meta' );

			return 'written';
		}

		if ( $now === $snapshot ) {
			return 'failed';
		}

		// Core returns before its cache delete when the UPDATE matched no row.
		wp_cache_delete( $post_id, 'post_meta' );

		return 'conflict';
	}

	/**
	 * The keys' current rows on a post, read from the table, never the cache (MetaWritten reads with it too).
	 *
	 * @param int                $post_id Post ID.
	 * @param array<int, string> $keys    Meta keys (non-empty; int entries are numeric keys).
	 * @return array<string, array<int, string|null>>|null Raw meta_value rows per key in
	 *                                                      meta_id order; null when the read failed.
	 */
	public static function read_rows( int $post_id, array $keys ): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$keys = array_map( 'strval', array_values( $keys ) );
		$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

		require_once __DIR__ . '/../Translation/SourceTrust.php';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is one %s per key.
		$rows = \PerfLocale\Translation\SourceTrust::stored_rows( $wpdb->prepare( "SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ({$in}) ORDER BY meta_id ASC", array_merge( [ $wpdb->postmeta, $post_id ], $keys ) ) );

		if ( null === $rows ) {
			return null;
		}

		$out = [];
		foreach ( $rows as $row ) {
			if ( is_string( $row['meta_key'] ?? null ) ) {
				$out[ $row['meta_key'] ][] = is_string( $row['meta_value'] ?? null ) ? $row['meta_value'] : null;
			}
		}

		return $out;
	}
}
