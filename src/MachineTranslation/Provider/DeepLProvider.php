<?php
/**
 * DeepL translation provider.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation\Provider;

use PerfLocale\MachineTranslation\AbstractProvider;
use PerfLocale\MachineTranslation\ContextAwareProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Machine translation via the DeepL API.
 *
 * Context travels in DeepL's `context` parameter: one per request, not billed.
 */
final class DeepLProvider extends AbstractProvider implements ContextAwareProviderInterface {

	/**
	 * DeepL API base URL.
	 */
	private const API_URL_PRO  = 'https://api.deepl.com/v2';
	private const API_URL_FREE = 'https://api-free.deepl.com/v2';

	/**
	 * Most texts DeepL accepts in one request.
	 */
	private const BATCH_MAX_ITEMS = 50;

	/**
	 * Most bytes of a request's texts: DeepL refuses a body over 128 KiB.
	 */
	private const BATCH_MAX_BYTES = 120000;

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'DeepL';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'deepl';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured(): bool {
		return $this->get_api_key() !== '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $format Destination format hint ('html'|'text'); 'text' omits tag_handling, so the answer is unescaped.
	 *
	 * @throws \RuntimeException When DeepL returns an unexpected response format or all retries fail.
	 */
	public function translate( string $text, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): string {
		$text = \PerfLocale\Util\Scalar::str( $this->before_send( $text, 'deepl', $target_lang ) );

		$chars = \PerfLocale\Util\Utf8::length( \PerfLocale\Util\Scalar::str( $text ) );
		$this->guard_send( $chars );

		$is_html = 'text' !== $format;

		// DeepL's tag-handling parser rejects text without a parent tag (a plain title): wrap it, unwrap the answer.
		// The text path sends no tag_handling, so it needs no wrap.
		$body = [
			'text'        => [ $is_html ? self::wrap_for_tag_handling( $text ) : $text ],
			'source_lang' => $this->map_language_code( $source_lang, false ),
			'target_lang' => $this->map_language_code( $target_lang, true ),
		];

		if ( $is_html ) {
			$body['tag_handling'] = 'html';
		}

		$formality = $this->formality_param();

		if ( $formality !== '' ) {
			$body['formality'] = $formality;
		}

		$response = $this->sized_request(
			$this->get_api_url() . '/translate',
			[
				'method'  => 'POST',
				'headers' => [
					'Authorization' => 'DeepL-Auth-Key ' . $this->get_api_key(),
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 30,
			],
			3,
			$fast_fail,
			$chars,
			'text'
		);

		// Success is settled only once the answer is usable (as in every provider's translate path).
		$data = $this->decode_json_response( is_string( $response['body'] ) ? $response['body'] : '' );

		$answer = self::text_at( $data, 'translations', 0, 'text' );

		if ( null === $answer ) {
			$this->refuse_response( esc_html__( 'DeepL returned an unexpected response format.', 'perflocale' ) );
		}

		$this->accept_response();

		$translated = $is_html ? self::unwrap_from_tag_handling( $answer ) : $answer;

		$this->track_usage( $text );

		/**
		 * Filter machine translation result.
		 *
		 * @param string $translated Translated text.
		 * @param string $text Original text.
		 * @param string $provider Provider ID.
		 */
		return apply_filters( 'perflocale/machine_translation/result', $translated, $text, 'deepl' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $format Destination format hint ('html'|'text'), as in translate().
	 *
	 * @throws \RuntimeException When DeepL batch returns an unexpected response or all retries fail.
	 */
	public function translate_batch( array $texts, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): array {
		return $this->without_blank( $texts, fn( array $sent ): array => $this->send_batch( $sent, $source_lang, $target_lang, $fast_fail, $format, '' ), $format );
	}

	/**
	 * Translate texts, each with its context: one request per distinct context, in order of first appearance; the
	 * context passes `perflocale/machine_translation/text_before_send` as the texts do.
	 *
	 * @since 1.0.8
	 *
	 * @param array<int, string> $texts       Texts to translate.
	 * @param array<int, string> $contexts    Context per text, parallel to `$texts`; '' for none.
	 * @param string             $source_lang Source language code.
	 * @param string             $target_lang Target language code.
	 * @param bool               $fast_fail   Cap retries and timeout.
	 * @param string             $format      'html' or 'text'.
	 * @return array<int, string> Translated texts, in the order of `$texts`.
	 *
	 * @throws \RuntimeException When DeepL returns an unexpected response or all retries fail.
	 */
	public function translate_batch_with_context( array $texts, array $contexts, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): array {
		$texts    = array_values( $texts );
		$contexts = array_values( $contexts );
		$groups   = [];

		foreach ( $texts as $i => $text ) {
			$groups[ $contexts[ $i ] ?? '' ][] = $i;
		}

		$results = [];

		foreach ( $groups as $context => $positions ) {
			$batch = [];

			foreach ( $positions as $i ) {
				$batch[] = $texts[ $i ];
			}

			$context = (string) $context;

			if ( '' !== $context ) {
				/** This filter is documented in DeepLProvider::translate() above. */
				$context = \PerfLocale\Util\Scalar::str( $this->before_send( $context, 'deepl', $target_lang ) );
			}

			$replies = $this->without_blank( $batch, fn( array $sent ): array => $this->send_batch( $sent, $source_lang, $target_lang, $fast_fail, $format, $context ), $format );

			foreach ( $positions as $k => $i ) {
				$results[ $i ] = (string) ( $replies[ $k ] ?? '' );
			}
		}

		ksort( $results );

		return array_values( $results );
	}

	/**
	 * Whether the context is billed: DeepL does not bill its context parameter.
	 *
	 * @since 1.0.8
	 *
	 * @return bool
	 */
	public function context_billed(): bool {
		return false;
	}

	/**
	 * The request body of a batch: texts, language codes, tag handling, formality and the context when there is one.
	 *
	 * @param array<int, string> $request_texts Texts as sent.
	 * @param string             $source_lang   Source language code.
	 * @param string             $target_lang   Target language code.
	 * @param bool               $is_html       HTML mode.
	 * @param string             $context       Context, '' for none.
	 * @return array<string, mixed>
	 */
	private function batch_body( array $request_texts, string $source_lang, string $target_lang, bool $is_html, string $context ): array {
		$body = [
			'text'        => $request_texts,
			'source_lang' => $this->map_language_code( $source_lang, false ),
			'target_lang' => $this->map_language_code( $target_lang, true ),
		];

		if ( $is_html ) {
			$body['tag_handling'] = 'html';
		}

		$formality = $this->formality_param();

		if ( $formality !== '' ) {
			$body['formality'] = $formality;
		}

		if ( '' !== $context ) {
			$body['context'] = $context;
		}

		return $body;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @internal TranslationService::send().
	 */
	public function request_groups( array $texts ): array {
		return self::chunk_sizes( $texts, self::BATCH_MAX_ITEMS, self::BATCH_MAX_BYTES, true );
	}

	/**
	 * One request per group of texts that are not whitespace.
	 *
	 * @param array<int, string> $texts       Texts to translate.
	 * @param string             $source_lang Source language code.
	 * @param string             $target_lang Target language code.
	 * @param bool               $fast_fail   Cap retries and timeout.
	 * @param string             $format      'html' or 'text'.
	 * @param string             $context     Context already filtered, '' for none.
	 * @return array<int, string>
	 *
	 * @throws \RuntimeException When DeepL batch returns an unexpected response or all retries fail.
	 */
	private function send_batch( array $texts, string $source_lang, string $target_lang, bool $fast_fail, string $format, string $context ): array {
		if ( empty( $texts ) ) {
			return [];
		}

		$values   = array_values( $texts );
		$filtered = [];

		foreach ( $values as $text ) {
			/** This filter is documented in DeepLProvider::translate() above. */
			$filtered[] = (string) $this->before_send( (string) $text, 'deepl', $target_lang );
		}

		$this->guard_send( (int) array_sum( array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], $filtered ) ) );

		$results = [];

		// Grouped before text_before_send, as TranslationService groups them: one of its groups is one request here.
		foreach ( $this->request_groups( $values ) as $size ) {
			$from = count( $results );

			array_push( $results, ...$this->send_group( array_slice( $filtered, $from, $size ), array_slice( $values, $from, $size ), $source_lang, $target_lang, $fast_fail, $format, $context ) );
		}

		return $results;
	}

	/**
	 * One request, its usage counted.
	 *
	 * @param list<string>       $filtered    Texts as sent.
	 * @param array<int, string> $originals   The same texts before text_before_send.
	 * @param string             $source_lang Source language code.
	 * @param string             $target_lang Target language code.
	 * @param bool               $fast_fail   Cap retries and timeout.
	 * @param string             $format      'html' or 'text'.
	 * @param string             $context     Context already filtered, '' for none.
	 * @return list<string>
	 *
	 * @throws \RuntimeException When DeepL returns an unexpected response or all retries fail.
	 */
	private function send_group( array $filtered, array $originals, string $source_lang, string $target_lang, bool $fast_fail, string $format, string $context ): array {
		$chars   = (int) array_sum( array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], $filtered ) );
		$is_html = 'text' !== $format;

		// The parent-tag wrap of translate(), only for the tag-handling path.
		$request_texts = $is_html
			? array_map( [ self::class, 'wrap_for_tag_handling' ], $filtered )
			: $filtered;

		$body = $this->batch_body( $request_texts, $source_lang, $target_lang, $is_html, $context );

		$response = $this->sized_request(
			$this->get_api_url() . '/translate',
			[
				'method'  => 'POST',
				'headers' => [
					'Authorization' => 'DeepL-Auth-Key ' . $this->get_api_key(),
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
				'timeout' => 60,
			],
			3,
			$fast_fail,
			$chars,
			'text'
		);

		$data = $this->decode_json_response( is_string( $response['body'] ) ? $response['body'] : '' );

		if ( ! isset( $data['translations'] ) || ! is_array( $data['translations'] ) || ! self::all_text( $data['translations'], 'text' ) ) {
			$this->refuse_response( esc_html__( 'DeepL batch translation returned an unexpected response.', 'perflocale' ) );
		}

		// One translation per text, in order: mapped by index, a count mismatch shifts every later translation.
		// Checked here too because a third party may call this public class directly.
		if ( count( $data['translations'] ) !== count( $filtered ) ) {
			$this->refuse_response(
				esc_html(
					sprintf(
						/* translators: 1: number of translations returned, 2: number of texts sent */
						__( 'DeepL returned %1$d translations for %2$d texts; refusing to map them by position.', 'perflocale' ),
						count( $data['translations'] ),
						count( $filtered )
					)
				)
			);
		}

		$this->accept_response();

		$results = [];

		foreach ( $data['translations'] as $i => $translation ) {
			$translated = $is_html
				? self::unwrap_from_tag_handling( $translation['text'] ?? '' )
				: (string) ( $translation['text'] ?? '' );
			// The result filter receives the raw pre-filter source, as in translate().
			$results[] = (string) apply_filters(
				'perflocale/machine_translation/result',
				$translated,
				(string) ( $originals[ $i ] ?? '' ),
				'deepl'
			);
		}

		// Usage per completed request: DeepL charged for it even when a later one fails.
		$this->track_usage_chars( $chars );

		return $results;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When the /usage probe fails (auth, network, or invalid response).
	 */
	public function test_connection(): bool {
		try {
			$response = $this->poll_request(
				$this->get_api_url() . '/usage',
				[
					'method'  => 'GET',
					'headers' => [
						'Authorization' => 'DeepL-Auth-Key ' . $this->get_api_key(),
					],
					'timeout' => 10,
				],
				1,
				false
			);

			$data = $this->parse_json_response( $response['body'] );

			return isset( $data['character_count'] );
		} catch ( \RuntimeException $e ) {
			throw $e;
		}
	}

	/**
	 * The API key: env var or constant PERFLOCALE_DEEPL_API_KEY first, then the database (Settings::get()).
	 *
	 * @return string
	 */
	private function get_api_key(): string {
		return (string) $this->settings->get( 'mt_deepl_api_key' );
	}

	/**
	 * Resolve the configured formality into a DeepL `formality` parameter.
	 *
	 * Always `prefer_`: plain formality makes DeepL refuse a target without it (HTTP 400), and a list of targets would drift.
	 *
	 * @return string DeepL formality value, or '' when unset/default.
	 */
	private function formality_param(): string {
		$formality = (string) $this->settings->get( 'mt_deepl_formality', 'default' );

		if ( $formality === '' || $formality === 'default' ) {
			return '';
		}

		// Already a prefer_ value (filtered in by a site): pass through.
		if ( str_starts_with( $formality, 'prefer_' ) ) {
			return $formality;
		}

		return in_array( $formality, [ 'more', 'less' ], true ) ? 'prefer_' . $formality : '';
	}

	/**
	 * Get the API URL based on whether the key is a free or pro key.
	 *
	 * DeepL free API keys end with ':fx'.
	 *
	 * @return string
	 */
	private function get_api_url(): string {
		$key = $this->get_api_key();

		if ( str_ends_with( $key, ':fx' ) ) {
			return self::API_URL_FREE;
		}

		return self::API_URL_PRO;
	}

	/**
	 * Normalize a language code to DeepL's expected format.
	 *
	 * Source codes are base only (EN, not EN-US); a target needs a variant for EN and PT (EN-US, PT-PT by default).
	 *
	 * @param string $code Language code (base, locale-underscore, or dash-variant).
	 * @param bool   $is_target true for target_lang (keep or default the variant), false for source_lang (strip it).
	 * @return string DeepL-compatible language code.
	 */
	private function map_language_code( string $code, bool $is_target = true ): string {
		// Normalize: lowercase + underscore-to-dash (accepts en_US, en-us, EN-US).
		$normalized = strtolower( str_replace( '_', '-', $code ) );

		// Target-side variant defaults for languages DeepL requires a variant on.
		$target_defaults = [
			'en' => 'EN-US', // EN requires variant (EN-US or EN-GB) as target.
			'pt' => 'PT-PT', // PT requires variant (PT-PT or PT-BR) as target.
		];

		// DeepL only allows / requires variants on specific target languages.
		// All other target codes must be base (DE not DE-DE, FR not FR-FR, etc.).
		$variant_ok_for_target = [
			'en' => true,
			'pt' => true,
		];

		$base = strpos( $normalized, '-' ) !== false
			? explode( '-', $normalized, 2 )[0]
			: $normalized;

		if ( $is_target ) {
			// Base code has no variant → return uppercase base.
			if ( ! isset( $variant_ok_for_target[ $base ] ) ) {
				return strtoupper( $base );
			}

			// Variant allowed. If caller passed one explicitly, keep it.
			if ( strpos( $normalized, '-' ) !== false ) {
				return strtoupper( $normalized );
			}

			// Caller passed base code for a variant-required language → apply default.
			return $target_defaults[ $base ];
		}

		// Source side: DeepL accepts only base codes. Strip variant suffix if any.
		return strtoupper( $base );
	}

	/**
	 * Parent element DeepL's tag-handling parser needs; an unusual name, so it does not collide with authored markup.
	 *
	 * DeepL only: the other providers accept text without a parent, and a decoder that escapes the tag would leak it.
	 */
	private const WRAP_TAG = 'perflocale-mt-root';

	/**
	 * Wrap a text in the parent element DeepL's `tag_handling=html` parser requires ("text without parent").
	 *
	 * @param string $text Source text.
	 * @return string Wrapped text.
	 */
	private static function wrap_for_tag_handling( string $text ): string {
		return '<' . self::WRAP_TAG . '>' . $text . '</' . self::WRAP_TAG . '>';
	}

	/**
	 * Strip the wrap from a translation, only when both tags are at the ends: an unwrapped answer passes untouched.
	 *
	 * @param string $text Translated text from DeepL.
	 * @return string Unwrapped text.
	 */
	private static function unwrap_from_tag_handling( string $text ): string {
		$open  = '<' . self::WRAP_TAG . '>';
		$close = '</' . self::WRAP_TAG . '>';

		if ( str_starts_with( $text, $open ) && str_ends_with( $text, $close ) ) {
			return substr( $text, strlen( $open ), -strlen( $close ) );
		}

		return $text;
	}
}
