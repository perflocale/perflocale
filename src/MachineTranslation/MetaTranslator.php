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
	 * @return string[]
	 */
	public function get_mt_meta_keys( string $post_type, int $post_id = 0, int $translation_id = 0 ): array {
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
		$sync_fields = (array) $this->settings->get( 'sync_fields', [] );
		/** This filter is documented in src/Translation/ContentSync.php */
		$mirror = (array) apply_filters( 'perflocale/sync/mirror_meta_keys', $sync_fields, $post_type );

		return array_values( array_diff( $keys, array_map( 'strval', $mirror ) ) );
	}

	/**
	 * Machine-translate the registered meta keys from a source post onto its translation.
	 *
	 * @param int    $source_id      Source post ID.
	 * @param int    $translation_id Translation post ID (the write target).
	 * @param string $source_lang    Source language slug.
	 * @param string $target_lang    Target language slug.
	 * @param string $provider_id    Provider override ('' = configured default).
	 * @param bool   $equal_only     Back-fill: only keys whose one row on the translation is the source's value byte for byte.
	 * @return array{translated:int, skipped:int, failed:int, errors:array<int,string>, withheld?:string} withheld: why the
	 *   caller's send rule withheld fields ('' for none given); they count as skipped.
	 * @throws DeadlineReachedException When a call does not fit the slice's deadline (nothing written).
	 */
	public function translate_post_meta( int $source_id, int $translation_id, string $source_lang, string $target_lang, string $provider_id = '', bool $equal_only = false ): array {
		$result = [
			'translated' => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'errors'     => [],
		];

		$post_type = (string) get_post_type( $source_id );

		if ( $post_type === '' || $translation_id <= 0 || $source_id === $translation_id ) {
			return $result;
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

		// Keys a person emptied on this translation (its seed-cleared marker), read past the cache: unread, nothing is sent.
		$marker = self::read_rows( $translation_id, [ \PerfLocale\Translation\SyncMeta::SEED_CLEARED_META ] );

		if ( null === $marker ) {
			foreach ( $keys as $key ) {
				++$result['failed'];
				$result['errors'][] = sprintf( 'Meta key "%s" was not translated: the fields a person cleared on this translation could not be read.', (string) $key );
			}

			$this->record_errors( $translation_id, $result['errors'], true, $start );

			return $result;
		}

		$cleared = array_fill_keys( array_filter( $marker[ \PerfLocale\Translation\SyncMeta::SEED_CLEARED_META ] ?? [], static fn( ?string $key ): bool => null !== $key && '' !== $key ), true );

		// The (key, source value) pairs the ownership rule allows; single string values only.
		$to_translate = [];
		$target_rows  = [];
		$blank        = [];

		foreach ( $keys as $key ) {
			if ( isset( $cleared[ $key ] ) ) {
				// Emptied by a person on this translation: stays empty.
				++$result['skipped'];
				continue;
			}

			$source_val = get_post_meta( $source_id, $key, true );

			if ( ! is_string( $source_val ) || trim( $source_val ) === '' ) {
				// A failed meta load reads as no value: such a key is proven blank below from its rows.
				if ( is_string( $source_val ) || false === $source_val ) {
					$blank[] = (string) $key;
				}

				++$result['skipped'];
				continue;
			}

			$target_val = get_post_meta( $translation_id, $key, true );

			// A password hash on either side is never sent or written back (the 108x line's FieldValuePolicy floor).
			if ( \PerfLocale\Translation\Fields\HardExclusions::is_password_hash( $source_val ) || \PerfLocale\Translation\Fields\HardExclusions::is_password_hash( $target_val ) ) {
				++$result['skipped'];
				continue;
			}

			// The key's rows on the target from the primed cache: the snapshot the write may replace ([] when absent).
			$rows = array_values( (array) get_metadata_raw( 'post', $translation_id, $key, false ) );

			if ( count( $rows ) > 1 || ( is_string( $target_val ) && $target_val !== '' && $target_val !== $source_val ) || ( $equal_only && $target_val !== $source_val ) ) {
				// Translator-owned, or several rows: never overwritten. A person's single value settles the key.
				$open = $open || count( $rows ) > 1;
				++$result['skipped'];
				continue;
			}

			$to_translate[ $key ] = $source_val;
			$target_rows[ $key ]  = $rows;
		}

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

		if ( ! $raw ) {
			$to_translate = array_map( [ \PerfLocale\Translation\SourceTrust::class, 'mt_source' ], $to_translate );
		}

		// Mask placeholders (SEO tags, printf tokens, {vars}); a value with no letter outside them (and, in html, outside
		// the shortcode tags the service holds back) is copied, never sent, unless perflocale/mt/translate_letterless sends
		// it (TranslationService::sends_item()). A 'copy' key is copied as the acting user saves it.
		$masked_by_key = [];
		$verbatim      = [];
		$formats       = [];
		$copy          = [];
		foreach ( $to_translate as $key => $val ) {
			// mask() returns [masked_text, placeholders].
			$masked_by_key[ $key ] = PlaceholderMasker::mask( $val );
			$formats[ $key ]       = $this->meta_format( (string) $key, $post_type, $source_id );

			if ( self::FORMAT_COPY === $formats[ $key ] ) {
				$copy[ $key ]     = true;
				$verbatim[ $key ] = true;
				continue;
			}

			$masked = $masked_by_key[ $key ][0];

			if ( 'html' === $formats[ $key ] && str_contains( $masked, '[' ) && self::has_translatable_letter( $masked, count( $masked_by_key[ $key ][1] ) ) ) {
				$masked = ShortcodeMask::bare( $masked );
			}

			$count = count( $masked_by_key[ $key ][1] );

			if ( ! self::has_translatable_letter( $masked, $count ) && ! TranslationService::sends_item( self::without_placeholders( $masked, $count ), 'meta', $target_lang, false, $val ) ) {
				$verbatim[ $key ] = true;
			}
		}

		// Monthly cap for the meta values (translate_post() checks title, content and excerpt only); over it: record and skip.
		$estimated = 0;
		foreach ( $to_translate as $key => $v ) {
			if ( ! isset( $verbatim[ $key ] ) ) {
				$estimated += \PerfLocale\Util\Utf8::length( $v );
			}
		}

		$usage_unread = false;
		if ( $estimated > 0 && $this->service->would_exceed_limit( $estimated, $provider_id, $usage_unread ) ) {
			$result['failed']   = count( $to_translate ) - count( $verbatim );
			$result['skipped'] += count( $verbatim );
			$msg                = $usage_unread
				? __( 'Meta fields skipped because monthly usage could not be read. Try again.', 'perflocale' )
				: __( 'Meta fields skipped: monthly machine-translation character limit reached.', 'perflocale' );
			$result['errors'][] = $msg;
			$this->record_errors( $translation_id, [ $msg ], $open, $start );

			/** This action is documented below. */
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, array_keys( $to_translate ), $msg );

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

		// One provider call per format; results go back by index into $ordered_keys.
		$translated = array_fill( 0, count( $ordered_keys ), '' );
		$key_index  = array_flip( $ordered_keys );
		$done       = [];
		$withheld   = null;

		try {
			foreach ( $keys_by_format as $fmt => $group_keys ) {
				$group_batch = [];
				$labels      = [];
				foreach ( $group_keys as $key ) {
					/* translators: %s: meta key */
					$label = sprintf( __( 'meta key %s', 'perflocale' ), (string) $key );
					foreach ( $pieces[ $key ] ?? [ $masked_by_key[ $key ][0] ] as $text ) {
						$group_batch[] = $text;
						$labels[]      = $label;
					}
				}

				// The send gate, read again before each group: a post protected or withdrawn meanwhile sends no more.
				$withheld = $this->service->withheld();

				if ( null !== $withheld ) {
					break;
				}

				// Brings the monthly cap, the count-mismatch failure and the format's sanitising.
				$group_out = $this->service->translate_batch_texts( $group_batch, $source_lang, $target_lang, $provider_id, false, $fmt, $labels );
				$at        = 0;

				foreach ( $group_keys as $key ) {
					if ( isset( $pieces[ $key ] ) ) {
						// An unusable keyword leaves '' here: the failure below keeps the whole existing value.
						$n                                = count( $pieces[ $key ] );
						$translated[ $key_index[ $key ] ] = (string) KeywordList::join( array_slice( $group_out, $at, $n ), $n );
						$at                              += $n;
						continue;
					}

					$translated[ $key_index[ $key ] ] = $group_out[ $at ] ?? '';
					++$at;
				}

				$done += array_fill_keys( $group_keys, true );
			}
		} catch ( \Throwable $e ) {
			// The send gate withheld a request of this group: its fields are withheld, the groups before it are kept.
			$withheld = $this->service->take_withheld();

			if ( null === $withheld ) {
				// In a job slice a stop redoes the post, still marked pending, in its next run; elsewhere it is a meta failure.
				if ( $e instanceof DeadlineReachedException && $this->service->in_job() ) {
					throw $e;
				}

				$result['failed']   = count( $to_translate ) - count( $verbatim );
				$result['skipped'] += count( $verbatim );
				$result['errors'][] = $e->getMessage();
				$this->record_errors( $translation_id, [ $e->getMessage() ], $open, $start );

				/** This action is documented below (fires per failed batch too). */
				do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, array_keys( $to_translate ), $e->getMessage() );

				return $result;
			}
		}

		if ( null !== $withheld ) {
			$result['withheld'] = $withheld;
			$open               = true;
		}

		$errors  = [];
		$written = [];

		// The provider wait can take minutes and another request may have saved a field meanwhile: re-read the rows past
		// the cache, once for the batch.
		$current = self::read_rows( $translation_id, $ordered_keys );

		foreach ( $ordered_keys as $i => $ordered_key ) {
			// A numeric key such as "2024" is an int array key here.
			$key = (string) $ordered_key;

			// Withheld by the send rule before it was sent: skipped, not a failure.
			if ( null !== $withheld && ! isset( $verbatim[ $ordered_key ] ) && ! isset( $done[ $ordered_key ] ) ) {
				++$result['skipped'];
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
				$copied = \PerfLocale\Resync\SaveProbe::as_user( $to_translate[ $ordered_key ] );
				$state  = $this->write( $translation_id, $key, $copied, $target_rows[ $ordered_key ], $snapshot );

				if ( 'failed' === $state ) {
					++$result['failed'];
					$errors[] = sprintf( 'Meta key "%s" could not be saved; existing value kept.', $key );
					continue;
				}

				if ( 'written' === $state ) {
					$written[] = $key;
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
			$kept     = false;
			$restored = TranslationService::sanitize_mt_value_kept( PlaceholderMasker::restore( $out, $masked_by_key[ $key ][1] ), $to_translate[ $key ], $kept );

			// A result that dropped a placeholder would break an SEO template or format string: keep the source.
			if ( ! PlaceholderMasker::preserves_placeholders( $to_translate[ $key ], $restored ) ) {
				++$result['failed'];
				$errors[] = sprintf( 'Placeholder lost in meta key "%s"; source value kept.', $key );
				continue;
			}

			// Kept source markup under the acting user's rules (KSES without unfiltered_html), as 'copy' saves it.
			$state = $this->write( $translation_id, $key, $kept ? \PerfLocale\Resync\SaveProbe::as_user( $restored ) : $restored, $target_rows[ $key ], $snapshot );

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

			++$result['translated'];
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
			do_action( 'perflocale/mt/meta_translate_failed', $source_id, $translation_id, $ordered_keys, implode( ' | ', $errors ) );
		}

		return $result;
	}

	/**
	 * A meta key's machine-translation format.
	 *
	 * @param string $key       Meta key.
	 * @param string $post_type Source post type.
	 * @param int    $source_id Source post ID.
	 * @return string 'html', 'text', 'copy' or 'keywords'.
	 */
	private function meta_format( string $key, string $post_type, int $source_id ): string {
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
				$done = add_post_meta( $post_id, self::ERRORS_META_KEY, wp_slash( $lines ), true );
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

		// wp_slash: the meta API unslashes.
		if ( $rows === [] ) {
			// Absent at the snapshot: add only while it is still absent.
			$done = false !== add_post_meta( $post_id, $key, wp_slash( $value ), true );
		} elseif ( $rows[0] === $value ) {
			return 'unchanged';
		} else {
			$stored = $snapshot[0] ?? null;

			if ( null !== $stored && ! is_string( $stored ) ) {
				return 'failed';
			}

			// On a charset ExpectedWrite cannot read, or a meta_value stored in another one, core's UPDATE is sent as is:
			// conditional on a non-empty $prev_value only.
			$hold = null === ExpectedWrite::unbound_charset() && ! ExpectedWrite::converts( $wpdb->postmeta, [ 'meta_value' ] ) ? self::hold( $post_id, $key, $rows[0], $stored ) : null;

			if ( null !== $hold ) {
				add_filter( 'query', $hold, PHP_INT_MAX, 1 );
			}

			try {
				// The raw snapshot value: core never unslashes $prev_value.
				$done = false !== update_post_meta( $post_id, $key, wp_slash( $value ), empty( $rows[0] ) ? '' : $rows[0] );
			} finally {
				if ( null !== $hold ) {
					remove_filter( 'query', $hold, PHP_INT_MAX );
				}
			}
		}

		return $done ? 'written' : $this->settle_refused( $post_id, $key, $value, $snapshot );
	}

	/**
	 * `query` filter for write()'s update_post_meta(): its UPDATE matches the row only while it holds $stored (also '' or
	 * NULL, which core's $prev_value ignores); another write at this level is refused.
	 *
	 * @param int         $post_id Translation post ID.
	 * @param string      $key     Meta key.
	 * @param mixed       $prev    The row's value at the snapshot, as read.
	 * @param string|null $stored  The same value as stored.
	 * @return \Closure(mixed): mixed
	 */
	private static function hold( int $post_id, string $key, mixed $prev, ?string $stored ): \Closure {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$level = ExpectedWrite::level();
		$where = ' AND `meta_key` = ' . ExpectedWrite::literal( wp_unslash( $key ) ) . ( empty( $prev ) ? '' : ' AND `meta_value` = ' . ExpectedWrite::literal( (string) $stored ) );
		$tails = [ ' WHERE `post_id` = ' . $post_id . $where, " WHERE `post_id` = '" . $post_id . "'" . $where ];
		$head  = 'UPDATE `' . $wpdb->postmeta . '` SET `meta_value` = ';
		$add   = 'INSERT INTO `' . $wpdb->postmeta . '`';
		$seen  = false;

		return static function ( $query ) use ( $post_id, $key, $stored, $level, $head, $tails, $add, &$seen ) {
			if ( ! is_string( $query ) || '' === $query || ! ExpectedWrite::at( $level ) || ! ExpectedWrite::writes( $query ) ) {
				return $query;
			}

			$bound = $seen ? null : ExpectedWrite::bind( $query, $head, $tails, ExpectedWrite::holds( 'meta_value', $stored ) );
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
	 * The keys' current rows on a post, read from the table, never the cache.
	 *
	 * @param int                $post_id Post ID.
	 * @param array<int, string> $keys    Meta keys (non-empty; int entries are numeric keys).
	 * @return array<string, array<int, string|null>>|null Raw meta_value rows per key in
	 *                                                      meta_id order; null when the read failed.
	 */
	private static function read_rows( int $post_id, array $keys ): ?array {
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
