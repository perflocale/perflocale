<?php
/**
 * Machine translation of the units of one pair.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\MachineTranslation\AbstractProvider;
use PerfLocale\MachineTranslation\MtAdmission;
use PerfLocale\MachineTranslation\NotSavedException;
use PerfLocale\MachineTranslation\ProviderInterface;
use PerfLocale\MachineTranslation\ShortcodeMask;
use PerfLocale\MachineTranslation\TranslationService;
use PerfLocale\Settings;
use PerfLocale\Translation\BlockAttributeSource;
use PerfLocale\Translation\PlaceholderMasker;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Machine translates a pair's units and fields (masked, in per-format/per-context sub-batches) before anything is
 * written. Finished requests' outputs are kept as chunked transients, so a stopped pair never pays a request twice;
 * each kept key is indexed in an option row first so uninstall can remove it by name. Design: docs-ai (UnitTranslator).
 *
 * @phpstan-type Request array{index: int|string, text: string, format: string, context?: string}
 * @phpstan-type StoredEntry array{h: string, o: string|null}
 * @phpstan-type Kept array{key: string, chunks: int, hold?: bool}
 * @phpstan-type Reuse array{texts: array<int|string, string>, rejected: list<int|string>, pending: list<Request>, kept: Kept, next: int, expires: int, unread: bool, version?: string}
 */
final class UnitTranslator {

	/** Providers whose batch API takes several texts per request. */
	public const BATCH_NATIVE = [ 'deepl', 'google', 'microsoft' ];

	/** Units per request for a batch-native provider. */
	public const BATCH_UNITS = 25;

	/** The index prefix of a custom field's request. */
	public const FIELD_PREFIX = 'field:';

	/** The version of the masking, sanitizing and output-check rules: outputs kept under other rules are not reused. */
	private const MASK_RULES = 5;

	/** Units after which unkept outputs are kept before the next request. */
	public const KEEP_EVERY_UNITS = 25;

	/** Seconds of requests after which unkept outputs are kept before the next request. */
	public const KEEP_EVERY_SECONDS = 1.0;

	/** Lifetime of a kept set from its first write; a second under a day so chunk 0 (a second longer) ends within a day. */
	public const KEEP_SECONDS = 86399;

	/** Most bytes of kept outputs in one write (entries counted with KEEP_ENTRY_BYTES); a larger write is not made. */
	public const KEEP_BYTES = 2097152;

	/** Bytes after which a checkpoint starts a new chunk instead of rewriting the current one. */
	public const KEEP_CHUNK_BYTES = 65536;

	/**
	 * Characters and requests of translate()'s calls that reached the provider, also when it throws.
	 *
	 * @var array{chars: int, requests: int}
	 */
	public array $sent = [
		'chars'    => 0,
		'requests' => 0,
	];

	/** Whether translate() threw with paid answers its checkpoint could not keep ({@see self::not_kept()}). */
	private bool $unkept = false;

	/** Bytes one kept entry counts besides its output (hash, index, framing). */
	public const KEEP_ENTRY_BYTES = 128;

	/** Prefix of the per-key index option rows (`<expiry>|<chunks>|<key>`, not autoloaded); SiteCleanup reads them. */
	public const KEEP_INDEX = 'perflocale_resync_kept_';

	/** Outcome reason of a kept set read only in part (an evicted chunk): nothing is sent until it reads whole or expires. */
	public const KEPT_UNREAD = 'kept_unread';

	/**
	 * Outcomes after which a pair runs again on the same inputs, so its kept outputs stay; settle() also keeps them after
	 * any hold. `switch_unread` is ContentResyncJob::UNREAD (a run's charge read failed after paid requests).
	 */
	public const KEEP_OUTCOMES = [ 'deferred', 'failed', 'busy', 'unavailable', 'limit', 'needs_estimate', 'switch_unread', 'skipped_permission' ];

	/**
	 * Units per request for a provider (filterable).
	 *
	 * @param string $provider_id Provider id.
	 * @return int
	 */
	public static function batch_size( string $provider_id ): int {
		$units = in_array( $provider_id, self::BATCH_NATIVE, true ) ? self::BATCH_UNITS : 1;

		/**
		 * Filters how many units a resync sends per provider request.
		 *
		 * @hook perflocale/resync/provider_batch_units
		 * @since 1.0.8
		 *
		 * @param int    $units       Units per request: 25 for DeepL, Google and Microsoft, else 1.
		 * @param string $provider_id The provider.
		 */
		return max( 1, Scalar::int( apply_filters( 'perflocale/resync/provider_batch_units', $units, $provider_id ) ) );
	}

	/**
	 * Mask a unit's text: a text unit as MetaTranslator masks meta values; an html unit is sent as it is (the service
	 * holds its shortcode tags back with ShortcodeMask).
	 *
	 * @param string $text   The text.
	 * @param string $format `html` or `text`.
	 * @return array{0: string, 1: array<int, string>} The masked text and the placeholders, in token order.
	 */
	public static function mask( string $text, string $format ): array {
		return BlockAttributeSource::FORMAT_TEXT === $format ? PlaceholderMasker::mask( $text ) : [ $text, [] ];
	}

	/**
	 * Mask a custom field's value in either format as MetaTranslator does; in html the service holds shortcodes back.
	 *
	 * @param string $text The value.
	 * @return array{0: string, 1: array<int, string>} The masked text and the placeholders, in token order.
	 */
	public static function mask_field( string $text ): array {
		return PlaceholderMasker::mask( $text );
	}

	/**
	 * Mask a request: a custom field with mask_field(), any other unit with mask().
	 *
	 * @param array<string, mixed> $request The request.
	 * @return array{0: string, 1: array<int, string>}
	 * @phpstan-param Request $request
	 */
	public static function mask_request( array $request ): array {
		return self::is_field( $request ) ? self::mask_field( $request['text'] ) : self::mask( $request['text'], $request['format'] );
	}

	/**
	 * Whether a request is a custom field's (masked with mask_field()); mask_request() and request_hash() share it.
	 *
	 * @param array<string, mixed> $request The request.
	 * @phpstan-param Request $request
	 * @return bool
	 */
	private static function is_field( array $request ): bool {
		return is_string( $request['index'] ) && str_starts_with( $request['index'], self::FIELD_PREFIX );
	}

	/**
	 * A masked text as the provider receives it: in html with the shortcode tags held back as the service holds them.
	 *
	 * @param string $masked   The masked text.
	 * @param string $format   `html` or `text`.
	 * @param bool   $elements Placeholders as elements ({@see self::elements()}).
	 * @return string
	 */
	public static function held( string $masked, string $format, bool $elements = false ): string {
		$held = BlockAttributeSource::FORMAT_TEXT === $format ? null : ShortcodeMask::mask( $masked, $elements );

		return null === $held ? $masked : $held->text();
	}

	/**
	 * Whether a provider receives shortcode placeholders as elements.
	 *
	 * @param ProviderInterface $provider The provider.
	 * @return bool
	 */
	public static function elements( ProviderInterface $provider ): bool {
		return $provider instanceof AbstractProvider && $provider->placeholders_as_elements();
	}

	/**
	 * Whether a field value has no letter outside its placeholders and, in html, its held shortcode tags (copied
	 * unsent, as MetaTranslator does).
	 *
	 * @param string $text   The value.
	 * @param string $format `html` or `text`.
	 * @return bool
	 */
	public static function verbatim( string $text, string $format = 'html' ): bool {
		$masked = self::mask_field( $text )[0];
		$bare   = preg_replace( '/\[\[PFL_PH_\d+\]\]/', '', BlockAttributeSource::FORMAT_TEXT === $format ? $masked : ShortcodeMask::bare( $masked ) );

		// Text that is not valid UTF-8 (preg_match() false) is sent, as MetaTranslator sends it.
		return null !== $bare && 0 === preg_match( '/\p{L}/u', $bare );
	}

	/**
	 * Put the placeholders back into an output.
	 *
	 * @param string             $text         The output.
	 * @param array<int, string> $placeholders The placeholders of mask().
	 * @return string
	 */
	public static function unmask( string $text, array $placeholders ): string {
		return PlaceholderMasker::restore( $text, $placeholders );
	}

	/**
	 * The run's stop text for a kept set read only in part.
	 *
	 * @return string
	 */
	public static function kept_unread_text(): string {
		return __( 'Machine translations kept from an earlier try of this run could not all be read, so nothing more was sent. Run it again later: kept translations expire within a day.', 'perflocale' );
	}

	/**
	 * The characters the requests send (masked texts as held(), plus contexts when billed).
	 *
	 * @param array<int, array<string, mixed>> $requests       Requests.
	 * @param bool                             $context_billed Whether the context counts.
	 * @param bool                             $elements       Shortcode placeholders as elements ({@see self::elements()}).
	 * @phpstan-param list<Request> $requests
	 * @return int
	 */
	public static function chars( array $requests, bool $context_billed = false, bool $elements = false ): int {
		$total = 0;

		foreach ( $requests as $request ) {
			$total += \PerfLocale\Util\Utf8::length( self::held( self::mask_request( $request )[0], $request['format'], $elements ) );

			if ( $context_billed ) {
				$total += \PerfLocale\Util\Utf8::length( $request['context'] ?? '' );
			}
		}

		return $total;
	}

	/**
	 * The characters the requests count when $provider sends them ({@see TranslationService::send_size()}).
	 *
	 * @param \PerfLocale\MachineTranslation\ProviderInterface $provider       Provider.
	 * @param array<int, array<string, mixed>>                     $requests       Requests.
	 * @param string                                               $source         Source language slug.
	 * @param string                                               $target         Target language slug.
	 * @param bool                                                 $context_billed Whether the context is sent and counts.
	 * @phpstan-param list<Request> $requests
	 * @return int
	 */
	public static function send_chars( \PerfLocale\MachineTranslation\ProviderInterface $provider, array $requests, string $source, string $target, bool $context_billed = false ): int {
		$elements = self::elements( $provider );
		$total    = 0;

		foreach ( $requests as $request ) {
			$total += TranslationService::send_size( $provider, [ self::held( self::mask_request( $request )[0], $request['format'], $elements ) ], $source, $target, $request['format'], $context_billed ? [ $request['context'] ?? '' ] : [] );
		}

		return $total;
	}

	/**
	 * How many provider requests the requests need.
	 *
	 * @param array<int, array<string, mixed>> $requests Requests.
	 * @param int                              $size     Units per request.
	 * @phpstan-param list<Request> $requests
	 * @return int
	 */
	public static function request_count( array $requests, int $size ): int {
		return count( self::batches( $requests, $size ) );
	}

	/**
	 * The sub-batches per format, then per context (a provider takes one context per request), of up to `$size`.
	 *
	 * @param array<int, array<string, mixed>> $requests Requests by position.
	 * @param int                              $size     Units per request.
	 * @phpstan-param array<int, Request> $requests
	 * @return list<array{0: string, 1: list<int>, 2: string}> Format, request positions and context.
	 */
	public static function batches( array $requests, int $size ): array {
		$by_format = [];

		foreach ( $requests as $position => $request ) {
			$format  = BlockAttributeSource::FORMAT_TEXT === $request['format'] ? BlockAttributeSource::FORMAT_TEXT : BlockAttributeSource::FORMAT_HTML;
			$context = "\0" . ( $request['context'] ?? '' );

			$by_format[ $format ][ $context ][] = $position;
		}

		$out = [];

		foreach ( $by_format as $format => $by_context ) {
			foreach ( $by_context as $context => $positions ) {
				foreach ( array_chunk( $positions, max( 1, $size ) ) as $chunk ) {
					$out[] = [ (string) $format, $chunk, substr( (string) $context, 1 ) ];
				}
			}
		}

		return $out;
	}

	/**
	 * $batches cut where the provider starts a new request, so each call is one paid request and is kept on its own.
	 *
	 * @param TranslationService                              $service     The service.
	 * @param string                                          $provider_id Provider id.
	 * @param list<array{0: string, 1: list<int>, 2: string}> $batches     batches().
	 * @param array<int, array{0: string, 1: mixed}>          $masked      mask_request() by position.
	 * @return list<array{0: string, 1: list<int>, 2: string}>
	 */
	private static function per_request( TranslationService $service, string $provider_id, array $batches, array $masked ): array {
		$out = [];

		foreach ( $batches as [ $format, $positions, $context ] ) {
			$from = 0;

			foreach ( $service->request_sizes( array_map( static fn( int $p ): string => $masked[ $p ][0], $positions ), $format, $provider_id ) as $size ) {
				$out[] = [ $format, array_slice( $positions, $from, $size ), $context ];
				$from += $size;
			}
		}

		return $out;
	}

	/**
	 * The stored form of finished requests: by request hash, the hash and output (null: rejected). Keys are never read.
	 *
	 * @param array<int, array<string, mixed>> $requests The requests that were sent.
	 * @param array<int|string, string>        $texts    Accepted outputs by index.
	 * @param array<int, int|string>           $rejected Indexes whose output was rejected.
	 * @phpstan-param list<Request> $requests
	 * @return array<string, array{h: string, o: string|null}>
	 */
	public static function store_entries( array $requests, array $texts, array $rejected ): array {
		$out = [];

		foreach ( $requests as $request ) {
			$index = $request['index'];

			if ( isset( $texts[ $index ] ) ) {
				$hash         = self::request_hash( $request );
				$out[ $hash ] = [
					'h' => $hash,
					'o' => $texts[ $index ],
				];
			} elseif ( in_array( $index, $rejected, true ) ) {
				$hash = self::request_hash( $request );
				// A rejected copy never replaces an accepted answer to the same request.
				$out[ $hash ] ??= [
					'h' => $hash,
					'o' => null,
				];
			}
		}

		return $out;
	}

	/**
	 * Split requests into those a stored output answers and those still to send. An entry answers the request whose
	 * hash it holds, wherever that request now is; later entries win.
	 *
	 * @param array<int, array<string, mixed>> $requests The requests.
	 * @param array<mixed>                     $stored   Stored entries ({@see store_entries()}).
	 * @phpstan-param list<Request> $requests
	 * @return array{texts: array<int|string, string>, rejected: list<int|string>, pending: list<Request>}
	 */
	public static function reuse( array $requests, array $stored ): array {
		$texts    = [];
		$rejected = [];
		$pending  = [];
		$by_hash  = self::by_hash( $stored );

		foreach ( $requests as $request ) {
			// 1.0.8.2 hashed a field as a unit; by_hash() marks such an entry.
			$old   = self::is_field( $request ) ? self::FIELD_PREFIX . StateHash::stored( $request['format'], $request['text'], $request['context'] ?? '' ) : '';
			$entry = $by_hash[ self::request_hash( $request ) ] ?? $by_hash[ $old ] ?? null;

			if ( null === $entry ) {
				$pending[] = $request;
				continue;
			}

			if ( null !== $entry['o'] ) {
				$texts[ $request['index'] ] = $entry['o'];
			} else {
				$rejected[] = $request['index'];
			}
		}

		return [
			'texts'    => $texts,
			'rejected' => $rejected,
			'pending'  => $pending,
		];
	}

	/**
	 * The hash a stored output is matched by: format, text, context and, for a field, its masking kind (a unit's hash
	 * keeps the released form, so its kept sets still match).
	 *
	 * @param array<string, mixed> $request A request.
	 * @phpstan-param Request $request
	 * @return string
	 */
	private static function request_hash( array $request ): string {
		$context = $request['context'] ?? '';

		return self::is_field( $request ) ? StateHash::stored( 'field', $request['format'], $request['text'], $context ) : StateHash::stored( $request['format'], $request['text'], $context );
	}

	/**
	 * Entries by their own hash, later ones winning; one without a string hash is skipped, one without a text is a refusal.
	 * A released field entry (keyed `field:`) keeps that mark, so it never answers a unit.
	 *
	 * @param array<mixed> $entries Entries ({@see store_entries()}; a released set keys them by index).
	 * @return array<string, array{h: string, o: string|null}>
	 */
	private static function by_hash( array $entries ): array {
		$out = [];

		foreach ( $entries as $index => $entry ) {
			if ( is_array( $entry ) && is_string( $entry['h'] ?? null ) ) {
				$out[ ( str_starts_with( (string) $index, self::FIELD_PREFIX ) ? self::FIELD_PREFIX : '' ) . $entry['h'] ] = [
					'h' => $entry['h'],
					'o' => is_string( $entry['o'] ?? null ) ? $entry['o'] : null,
				];
			}
		}

		return $out;
	}

	/**
	 * The version of a pair's kept outputs: everything besides each request that shapes a reply (provider,
	 * languages, reply-changing settings, masking rules, the caller's state). Another version answers nothing.
	 *
	 * @param TranslationService $service     The service.
	 * @param Settings           $settings    The settings.
	 * @param string             $source_lang Source language slug.
	 * @param string             $target_lang Target language slug.
	 * @param array<int, string> $state       The caller's state of the pair.
	 * @return string
	 */
	public static function version( TranslationService $service, Settings $settings, string $source_lang, string $target_lang, array $state ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				[
					$service->get_provider()->get_id(),
					$source_lang,
					$target_lang,
					Scalar::str( $settings->get( 'mt_deepl_formality', 'default' ) ),
					Scalar::str( $settings->get( 'mt_libre_url', '' ) ),
					Scalar::str( $settings->get( 'mt_agency_url', '' ) ),
					self::MASK_RULES,
					array_values( $state ),
				]
			)
		);
	}

	/**
	 * What the outputs kept under a key answer, from a whole, current set only. Chunks proven stale are removed now,
	 * except on a read-only call (the estimate); a failed read, or a current chunk with a gap, makes the set `unread` (nothing
	 * removed, the caller sends nothing). The read goes on past one missing chunk; chunks after two missing in a row expire.
	 *
	 * @param string                           $key       The key.
	 * @param string                           $version   {@see version()}.
	 * @param array<int, array<string, mixed>> $requests  The requests.
	 * @param bool                             $read_only Whether nothing is removed.
	 * @param string                           $released  The version 1.0.8.2 gave this pair; its set is used and finished under it.
	 * @phpstan-param list<Request> $requests
	 * @return array<string, mixed>
	 * @phpstan-return Reuse
	 */
	public static function kept( string $key, string $version, array $requests, bool $read_only = false, string $released = '' ): array {
		$stored = [];
		$unread = false;

		// Until two in a row are missing, so a chunk after a single missing one is found too.
		for ( $chunk = 0, $missing = 0; $missing < 2; $chunk++ ) {
			$value = self::chunk( self::chunk_key( $key, $chunk ) );

			if ( null === $value ) {
				$unread = true;
				break;
			}

			if ( false === $value ) {
				++$missing;
				continue;
			}

			$missing          = 0;
			$stored[ $chunk ] = $value;
		}

		if ( '' !== $released && in_array( $released, array_column( $stored, 'v' ), true ) ) {
			$version = $released;
		}

		$set = $unread ? null : self::whole_set( $stored, $version );

		if ( null === $set ) {
			// Paid output is deleted only when proven stale; a current chunk beside a gap may be a read that missed.
			$stale  = array_filter( $stored, static fn ( $value ): bool => self::stale( $value, $version ) );
			$unread = $unread || count( $stale ) < count( $stored );

			foreach ( $read_only || $unread ? [] : array_keys( $stale ) as $found ) {
				delete_transient( self::chunk_key( $key, $found ) );
			}

			return self::reuse( $requests, [] ) + [
				'kept'    => [
					'key'    => '',
					'chunks' => 0,
				],
				'next'    => 0,
				'expires' => 0,
				'unread'  => $unread,
			];
		}

		return self::reuse( $requests, $set['entries'] ) + [
			'kept'    => [
				'key'    => $key,
				'chunks' => count( $stored ),
			],
			'next'    => count( $stored ),
			'expires' => $set['expires'],
			'unread'  => false,
			'version' => $version,
		];
	}

	/**
	 * A stored chunk: false for none, null when that could not be read. Core answers a failed option read as "none" (and
	 * caches it for the request), so "none" counts only once the row itself is absent; an object cache's miss is a miss.
	 *
	 * @internal Filler::owns_mark().
	 * @param string $name The chunk's transient.
	 * @return mixed
	 */
	public static function chunk( string $name ): mixed {
		$value = get_transient( $name );

		return false !== $value || wp_using_ext_object_cache() ? $value : self::stored( $name );
	}

	/**
	 * A chunk as stored now, past this process's own copy: false for none, null when it could not be read.
	 *
	 * @param string $name The chunk's transient.
	 * @return mixed
	 */
	public static function stored( string $name ): mixed {
		// Read there: a machine translated save asks without loading this class.
		require_once dirname( __DIR__ ) . '/MachineTranslation/PiecesHandOff.php';

		return \PerfLocale\MachineTranslation\PiecesHandOff::stored( $name );
	}

	/**
	 * Whether a chunk can never answer $version: not a chunk, another version, or expired.
	 *
	 * @param mixed  $value   The chunk.
	 * @param string $version {@see version()}.
	 * @return bool
	 */
	private static function stale( mixed $value, string $version ): bool {
		return ! is_array( $value ) || $version !== ( $value['v'] ?? null ) || ! is_int( $value['x'] ?? null ) || $value['x'] <= time();
	}

	/**
	 * The entries and expiry of the chunks read when they form one gapless, current, unexpired set; else null.
	 *
	 * @param array<int, mixed> $stored  The chunks read, by chunk number.
	 * @param string            $version {@see version()}.
	 * @return array{entries: array<mixed>, expires: int}|null
	 */
	private static function whole_set( array $stored, string $version ): ?array {
		$head    = $stored[0] ?? null;
		$expires = is_array( $head ) ? ( $head['x'] ?? null ) : null;

		if ( ! is_int( $expires ) || $expires <= time() || array_key_last( $stored ) !== count( $stored ) - 1 ) {
			return null;
		}

		$entries = [];

		foreach ( $stored as $value ) {
			if ( ! is_array( $value ) || $version !== ( $value['v'] ?? null ) || $expires !== ( $value['x'] ?? null ) || ! is_array( $value['e'] ?? null ) ) {
				return null;
			}

			$entries = array_replace( $entries, self::by_hash( $value['e'] ) );
		}

		return [
			'entries' => $entries,
			'expires' => $expires,
		];
	}

	/**
	 * The transient of a chunk: the key for chunk 0, `<key>_<n>` for the others.
	 *
	 * @param string $key   The key.
	 * @param int    $chunk The chunk, from 0.
	 * @return string
	 */
	private static function chunk_key( string $key, int $chunk ): string {
		return 0 === $chunk ? $key : $key . '_' . $chunk;
	}

	/**
	 * The bytes kept entries count: each its output and KEEP_ENTRY_BYTES.
	 *
	 * @param array<string, array{h: string, o: string|null}> $entries Entries ({@see store_entries()}).
	 * @return int
	 */
	private static function bytes( array $entries ): int {
		$bytes = 0;

		foreach ( $entries as $entry ) {
			$bytes += self::KEEP_ENTRY_BYTES + strlen( (string) $entry['o'] );
		}

		return $bytes;
	}

	/**
	 * Keep entries as one chunk of a set, when they fit KEEP_BYTES and the set has not expired. Chunk 0 lives a
	 * second longer so no chunk outlives it by the clock tick between two writes.
	 *
	 * @param string                                          $key     The key.
	 * @param int                                             $chunk   The chunk, from 0.
	 * @param string                                          $version {@see version()}.
	 * @param array<string, array{h: string, o: string|null}> $entries Entries ({@see store_entries()}).
	 * @param int                                             $expires The set's expiry (a Unix time).
	 * @return bool Whether they are stored.
	 */
	public static function keep( string $key, int $chunk, string $version, array $entries, int $expires ): bool {
		$seconds = $expires - time() + ( 0 === $chunk ? 1 : 0 );
		$name    = self::chunk_key( $key, $chunk );
		$set     = [
			'v' => $version,
			'x' => $expires,
			'e' => $entries,
		];

		if ( $seconds < 1 || self::bytes( $entries ) > self::KEEP_BYTES ) {
			return false;
		}

		// In the options table core answers false for an unchanged value too; an object cache's false is a failure.
		return set_transient( $name, $set, $seconds ) || ( ! wp_using_ext_object_cache() && get_transient( $name ) === $set );
	}

	/**
	 * The checkpoint translate() calls: keeps outputs not yet kept in the current chunk, or a new one past
	 * KEEP_CHUNK_BYTES, so no write grows with the pair. Returns whether every output so far is kept.
	 *
	 * @param string                           $key      The key.
	 * @param string                           $version  {@see version()}.
	 * @param array<int, array<string, mixed>> $requests All requests of the pair.
	 * @param array<string, mixed>             $reuse    {@see kept()} for the requests.
	 * @param array<string, mixed>             $kept     What is kept under the key ({@see kept()}).
	 * @phpstan-param list<Request> $requests
	 * @phpstan-param array{kept: Kept, next: int, expires: int, version?: string} $reuse
	 * @phpstan-param Kept $kept
	 * @return \Closure(array<int|string, string>, list<int|string>): bool
	 */
	public static function checkpoint( string $key, string $version, array $requests, array $reuse, array &$kept ): \Closure {
		$version = $reuse['version'] ?? $version; // One set, one version.
		$chunk   = $reuse['next'];
		$expires = $reuse['expires'];
		$current = [];
		$done    = [];
		$listed  = [ 0, 0 ];

		return static function ( array $texts, array $rejected ) use ( $key, $version, $requests, &$chunk, &$expires, &$current, &$done, &$kept, &$listed ): bool {
			/**
			 * The outputs so far, as translate() passes them.
			 *
			 * @var array<int|string, string> $texts
			 * @var list<int|string>          $rejected
			 */
			// Not yet kept, or an accepted answer to a request kept only as rejected so far: a rejection never wins.
			$new = array_filter(
				self::store_entries( $requests, $texts, $rejected ),
				static fn ( array $entry ): bool => ! isset( $done[ $entry['h'] ] ) || ( null === $done[ $entry['h'] ]['o'] && null !== $entry['o'] )
			);

			if ( [] === $new ) {
				return true;
			}

			$next = [] !== $current && self::bytes( $current ) + self::bytes( $new ) > self::KEEP_CHUNK_BYTES ? $chunk + 1 : $chunk;
			$keep = $next === $chunk ? array_replace( $current, $new ) : $new;
			$at   = $expires > 0 ? $expires : time() + self::KEEP_SECONDS;

			// Index first, so no chunk exists that the index does not name.
			if ( $listed[0] !== $at || $listed[1] <= $next ) {
				if ( ! self::index( $key, $at, $next + 1 ) ) {
					return false;
				}

				$listed = [ $at, $next + 1 ];
			}

			if ( ! self::keep( $key, $next, $version, $keep, $at ) ) {
				return false;
			}

			$expires = $at;
			$chunk   = $next;
			$current = $keep;
			$done    = array_replace( $done, $new );
			$kept    = [
				'key'    => $key,
				'chunks' => max( $kept['chunks'], $chunk + 1 ),
			];

			return true;
		};
	}

	/**
	 * Remove a key's kept outputs and index row once the outcome no longer needs them (not KEEP_OUTCOMES). A hold, a stale
	 * run or a no-op that kept the old base (`hold`) keeps them: the next run reuses the answers to unchanged requests,
	 * rejected answers included. A fill whose translation was saved meanwhile (stale `changed`) removes them.
	 *
	 * @param array<string, mixed> $kept   What is kept ({@see kept()}, {@see checkpoint()}).
	 * @param string               $status The pair's outcome.
	 * @param string               $reason The outcome's reason.
	 * @phpstan-param Kept $kept
	 * @return void
	 */
	public static function settle( array $kept, string $status, string $reason = '' ): void {
		if ( '' === $kept['key'] ) {
			return;
		}

		// Each answer serves only its own request, so after an edit the next run buys only what changed; they expire.
		$keep = 'held' === $status || in_array( $status, self::KEEP_OUTCOMES, true ) || ( 'stale' === $status && 'changed' !== $reason ) || ( ! empty( $kept['hold'] ) && 'no_op' === $reason );

		foreach ( $keep ? self::leftover( $kept ) : range( 0, max( 1, $kept['chunks'], self::listed( $kept['key'] )[1] ) - 1 ) as $chunk ) {
			delete_transient( self::chunk_key( $kept['key'], $chunk ) );
		}

		if ( ! $keep ) {
			delete_option( self::index_name( $kept['key'] ) );
		}
	}

	/**
	 * The later chunks of a kept set whose first chunk another run removed (or replaced by its own set) meanwhile: they
	 * answer nothing and would leave the pair unread until they expire. None when the first chunk could not be read.
	 *
	 * @param array<string, mixed> $kept What is kept ({@see kept()}, {@see checkpoint()}).
	 * @phpstan-param Kept $kept
	 * @return list<int>
	 */
	private static function leftover( array $kept ): array {
		$first = $kept['chunks'] < 2 ? null : self::stored( $kept['key'] );
		$out   = [];

		if ( null === $first ) {
			return $out;
		}

		$expires = is_array( $first ) ? ( $first['x'] ?? null ) : null;

		for ( $chunk = 1; $chunk < $kept['chunks']; $chunk++ ) {
			$value = get_transient( self::chunk_key( $kept['key'], $chunk ) );

			if ( is_array( $value ) && $expires !== ( $value['x'] ?? null ) ) {
				$out[] = $chunk;
			}
		}

		return $out;
	}

	/**
	 * The option row that lists a key.
	 *
	 * @param string $key The key.
	 * @return string
	 */
	private static function index_name( string $key ): string {
		return self::KEEP_INDEX . md5( $key );
	}

	/**
	 * A key's index row as [ expiry, chunks ]; [ 0, 0 ] for no row or another key's.
	 *
	 * @param string $key The key.
	 * @return array{0: int, 1: int}
	 */
	private static function listed( string $key ): array {
		$parts = explode( '|', Scalar::str( get_option( self::index_name( $key ), '' ) ), 3 );

		return 3 === count( $parts ) && $key === $parts[2] ? [ max( 0, (int) $parts[0] ), max( 0, (int) $parts[1] ) ] : [ 0, 0 ];
	}

	/**
	 * Every key with an index row, as key => true; one query, so an estimate asks only for the pairs that have a kept set.
	 *
	 * @since 1.0.8.3
	 * @internal CostEstimator.
	 * @return array<string, true>|null Null when the read failed.
	 */
	public static function listed_keys(): ?array {
		global $wpdb;

		$rows = $wpdb instanceof \wpdb ? \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::KEEP_INDEX ) . '%' ) ) : null;

		return null === $rows ? null : array_fill_keys( array_map( static fn( array $row ): string => explode( '|', Scalar::str( $row['option_value'] ?? '' ), 3 )[2] ?? '', $rows ), true );
	}

	/**
	 * List a key in its index row, keeping the later expiry and most chunks so an unremoved older set stays listed.
	 *
	 * @param string $key     The key.
	 * @param int    $expires The set's expiry.
	 * @param int    $chunks  The chunks written, counting the one about to be.
	 * @return bool Whether the row lists them.
	 */
	private static function index( string $key, int $expires, int $chunks ): bool {
		$name   = self::index_name( $key );
		$stored = get_option( $name, '' );
		$listed = self::listed( $key );
		$value  = max( $expires, $listed[0] ) . '|' . max( $chunks, $listed[1] ) . '|' . $key;

		return $value === $stored || update_option( $name, $value, false );
	}

	/**
	 * Remove up to `$batch` index rows of sets expired over a minute ago, each only while it holds the value read.
	 * INSTR/SUBSTR instead of SUBSTRING_INDEX: SQLite runs them too.
	 *
	 * @param int $batch Rows per call.
	 * @return int Rows read.
	 */
	public static function reap_index( int $batch ): int {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND CAST(CASE WHEN INSTR(option_value, '|') > 0 THEN SUBSTR(option_value, 1, INSTR(option_value, '|') - 1) ELSE option_value END AS UNSIGNED) < %d LIMIT %d",
				$wpdb->options,
				$wpdb->esc_like( self::KEEP_INDEX ) . '%',
				time() - 60,
				max( 1, $batch )
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : [];

		foreach ( $rows as $row ) {
			$name = Scalar::str( $row['option_name'] ?? '' );

			if ( $wpdb->delete(
				$wpdb->options,
				[
					'option_name'  => $name,
					'option_value' => Scalar::str( $row['option_value'] ?? '' ),
				]
			) ) {
				wp_cache_delete( $name, 'options' );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return count( $rows );
	}

	/**
	 * The requests of a pair's units that need a text; an untrusted source's texts as such a user may store them.
	 *
	 * @param Prepared $prepared The prepared pair.
	 * @param bool     $trusted  Whether the source's markup may be sent as written (SourceTrust::trusted()).
	 * @return array<int, array<string, mixed>>
	 * @phpstan-return list<Request>
	 */
	public static function unit_requests( Prepared $prepared, bool $trusted ): array {
		$out = [];

		foreach ( $prepared->units_needing_text() as $unit ) {
			$out[] = [
				'index'  => $unit['index'],
				'text'   => $trusted ? $unit['text'] : Scalar::str( TranslationService::least_text( $unit['text'] ) ),
				'format' => $unit['format'],
			];
		}

		return $out;
	}

	/**
	 * The `not_kept` failure of a pair whose translate() threw what a job retries (a provider or pacing wait, an unread
	 * run total) after paid answers that could not be kept: every retry would pay them again. Null: the caller's own outcome.
	 *
	 * @since 1.0.8.3
	 * @param \Throwable $e              What translate() threw.
	 * @param int        $translation_id Translation (0 for a fill).
	 * @return Outcome|null
	 */
	public function not_kept( \Throwable $e, int $translation_id ): ?Outcome {
		if ( ! $this->unkept ) {
			return null;
		}

		$unread = RunBudget::refused( $e ) && \PerfLocale\MachineTranslation\NotSentException::RUN_UNREAD === $e->getCode();

		if ( ! $unread && null === Outcome::provider_wait( $e, $translation_id ) ) {
			return null;
		}

		return new Outcome( 'failed', 'not_kept', $translation_id );
	}

	/**
	 * Translate the requests; a rejected one, and every request of a call whose shortcode markers came back damaged, is
	 * named in `rejected` (its unit keeps the source text). The checkpoint runs every KEEP_EVERY_UNITS /
	 * KEEP_EVERY_SECONDS, before a stop and after the last request; `unkept` says the outputs were not all kept.
	 *
	 * @param TranslationService               $service     The service.
	 * @param array<int, array<string, mixed>> $requests    Requests: `index` (the unit index, or the field key), `text`, `format`.
	 * @param string                           $source_lang Source language slug.
	 * @param string                           $target_lang Target language slug.
	 * @param \Closure|null                    $clock       The job's clock, asked before each request (false stops); null for none.
	 * @param \Closure|null                    $checkpoint  Called with the outputs so far before the next request, null for none.
	 * @param RunBudget|null                   $budget      Opened for the call; every open limit is asked whether each request still fits (the transport charges it); a no stops as the clock does.
	 * @phpstan-param list<Request> $requests
	 * @phpstan-param (\Closure(int): bool)|null $clock
	 * @phpstan-param (\Closure(array<int|string, string>, list<int|string>): bool)|null $checkpoint
	 * @return array{texts: array<int|string, string>, rejected: list<int|string>, requests: int, chars: int, stopped: bool, unkept: bool, budget: string}
	 *         `budget`: 'over' (the ceiling refused) or 'unread' (the charge is unknown) when it stopped the requests, else ''.
	 * @throws \Exception On a provider failure, a \RuntimeException (nothing of the pair is written; what a checkpoint kept stays).
	 */
	public function translate( TranslationService $service, array $requests, string $source_lang, string $target_lang, ?\Closure $clock = null, ?\Closure $checkpoint = null, ?RunBudget $budget = null ): array {
		// A budget handed in is held at the transport too, whoever calls (Astra H1).
		if ( null !== $budget && ! \PerfLocale\MachineTranslation\AbstractProvider::charge_open( $budget ) ) {
			return \PerfLocale\MachineTranslation\AbstractProvider::with_send_charge( $budget, fn (): array => $this->translate( $service, $requests, $source_lang, $target_lang, $clock, $checkpoint, $budget ) );
		}

		$provider = $service->get_provider();
		$size     = self::batch_size( $provider->get_id() );
		$masked   = [];
		$billed   = false;

		foreach ( $requests as $request ) {
			if ( '' !== ( $request['context'] ?? '' ) ) {
				$billed = $service->context_billed( $provider );
				break;
			}
		}

		$texts    = [];
		$rejected = [];
		$elements = self::elements( $provider );

		foreach ( $requests as $position => $request ) {
			$masked[ $position ] = self::mask_request( $request );
		}

		$count   = 0;
		$chars   = 0;
		$stopped = false;
		$unkept  = false;
		$refused = '';

		$batches  = self::per_request( $service, $provider->get_id(), self::batches( $requests, $size ), $masked );
		$last     = count( $batches ) - 1;
		$unsaved  = 0;
		$saved_at = microtime( true );

		foreach ( $batches as $number => [ $format, $positions, $context ] ) {
			if ( null !== $clock && ! $clock( $count ) ) {
				$unkept = null !== $checkpoint && $unsaved > 0 && ! $checkpoint( $texts, $rejected );

				$stopped = true;
				break;
			}

			$batch = [];
			$cost  = 0;

			foreach ( $positions as $position ) {
				$batch[] = $masked[ $position ][0];
				$cost   += self::send_chars( $provider, [ $requests[ $position ] ], $source_lang, $target_lang, $billed );
			}

			$took = \PerfLocale\MachineTranslation\AbstractProvider::charges_admit( $cost );

			if ( true !== $took ) {
				$unkept  = null !== $checkpoint && $unsaved > 0 && ! $checkpoint( $texts, $rejected );
				$refused = false === $took ? 'over' : 'unread';
				$stopped = true;
				break;
			}

			$chars += $cost;
			$calls  = MtAdmission::calls();

			try {
				$outputs = '' === $context
					? $service->translate_batch_texts( $batch, $source_lang, $target_lang, $provider->get_id(), true, $format )
					: $service->translate_batch_texts_with_context( $batch, array_fill( 0, count( $batch ), $context ), $source_lang, $target_lang, $provider->get_id(), true, $format );
			} catch ( NotSavedException | \PerfLocale\Translation\KsesFailed $e ) {
				$outputs = null;
			} catch ( \Throwable $e ) {
				// Only an Exception checkpoints; an Error still records the spend below.
				if ( $e instanceof \Exception && null !== $checkpoint && $unsaved > 0 ) {
					$this->unkept = ! $checkpoint( $texts, $rejected );
				}

				// A failed call the provider received is spent; a refusal before it is not.
				if ( MtAdmission::calls() > $calls ) {
					$this->sent = [
						'chars'    => $chars,
						'requests' => $count + 1,
					];
				}

				throw $e;
			}

			$count     += null !== $outputs || MtAdmission::calls() > $calls ? 1 : 0;
			$this->sent = [
				'chars'    => $chars,
				'requests' => $count,
			];

			foreach ( $positions as $i => $position ) {
				$request = $requests[ $position ];

				if ( null === $outputs ) {
					$rejected[] = $request['index'];
					continue;
				}

				$answer   = Scalar::str( $outputs[ $i ] ?? '' );
				$restored = self::unmask( $answer, $masked[ $position ][1] );

				// The MT allowlist with the placeholders back, the source's own held elements kept (SaveProbe applies the
				// user's rules). An answer kses cannot clean is rejected: the batch's other paid outputs are kept.
				try {
					$output = TranslationService::sanitize_mt_value_kept( $restored, $request['text'] );
				} catch ( \PerfLocale\Translation\KsesFailed ) {
					$rejected[] = $request['index'];
					continue;
				}

				$why = MtQuality::reject_reason( $request['text'], $restored, $format, $answer, count( $masked[ $position ][1] ) );

				if ( '' === $why && $output !== $restored ) {
					$why = MtQuality::reject_reason( $request['text'], $output, $format, $restored );
				}

				if ( '' === $why ) {
					$texts[ $request['index'] ] = $output;
				} else {
					$rejected[] = $request['index'];
				}
			}

			$unsaved += count( $positions );

			if ( null !== $checkpoint && $number < $last && ( $unsaved >= self::KEEP_EVERY_UNITS || microtime( true ) - $saved_at >= self::KEEP_EVERY_SECONDS ) && $checkpoint( $texts, $rejected ) ) {
				$unsaved  = 0;
				$saved_at = microtime( true );
			}
		}

		// Paid outputs are kept before the caller's write, which may end busy or never finish; settle() removes them.
		if ( ! $stopped && null !== $checkpoint && $unsaved > 0 ) {
			$unkept = ! $checkpoint( $texts, $rejected );
		}

		return [
			'texts'    => $texts,
			'rejected' => $rejected,
			'requests' => $count,
			'chars'    => $chars,
			'stopped'  => $stopped,
			'unkept'   => $unkept,
			'budget'   => $refused,
		];
	}
}
