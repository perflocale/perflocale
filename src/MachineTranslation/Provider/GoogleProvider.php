<?php
/**
 * Google Cloud Translation provider.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation\Provider;

use PerfLocale\MachineTranslation\AbstractProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Machine translation via Google Cloud Translation API v2.
 */
final class GoogleProvider extends AbstractProvider {

	private const API_URL = 'https://translation.googleapis.com/language/translate/v2';

	/**
	 * Most `q` values Google accepts in one request.
	 */
	private const BATCH_MAX_ITEMS = 128;

	/**
	 * Most bytes of a request's texts: Google refuses a body over 204,800 bytes.
	 */
	private const BATCH_MAX_BYTES = 190000;

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'Google Translate';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'google';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured(): bool {
		return $this->get_api_key() !== '';
	}

	/**
	 * The API key: env var or constant PERFLOCALE_GOOGLE_API_KEY first, then the database (Settings::get()).
	 *
	 * @return string
	 */
	private function get_api_key(): string {
		return (string) $this->settings->get( 'mt_google_api_key' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $format Destination format hint ('html'|'text'); 'text' sends format=text, as html returns entities (&#39;).
	 *
	 * @throws \RuntimeException When Google Translate returns an unexpected response or all retries fail.
	 */
	public function translate( string $text, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): string {
		$text = $this->before_send( $text, 'google', $target_lang );

		$chars = \PerfLocale\Util\Utf8::length( \PerfLocale\Util\Scalar::str( $text ) );
		$this->guard_send( $chars );

		$response = $this->sized_request(
			self::API_URL,
			[
				'method'  => 'POST',
				// The key is a header: in the body Google ignores it (403 "unregistered callers"), and ?key= lands in
				// proxy and access logs.
				'headers' => [
					'Content-Type'   => 'application/json',
					'X-goog-api-key' => $this->get_api_key(),
				],
				'body'    => wp_json_encode(
					[
						'q'      => $text,
						// Source as a base code; the target keeps its variant ('zh-cn') in dash form.
						'source' => $this->base_language_code( $source_lang ),
						'target' => $this->normalize_language_code( $target_lang ),
						'format' => 'text' === $format ? 'text' : 'html',
					]
				),
				'timeout' => 30,
			],
			3,
			$fast_fail,
			$chars,
			'q'
		);

		$data = $this->decode_json_response( is_string( $response['body'] ) ? $response['body'] : '' );

		$translated = self::text_at( $data, 'data', 'translations', 0, 'translatedText' );

		if ( null === $translated ) {
			$this->refuse_response( esc_html__( 'Google Translate returned an unexpected response.', 'perflocale' ) );
		}

		$this->accept_response();

		$this->track_usage( $text );

		return apply_filters( 'perflocale/machine_translation/result', $translated, $text, 'google' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * One request per group of request_groups() (`q` as an array).
	 *
	 * @param string $format Destination format hint ('html'|'text'), as in translate().
	 *
	 * @throws \RuntimeException When Google Translate batch returns an unexpected response or all retries fail.
	 */
	public function translate_batch( array $texts, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): array {
		return $this->without_blank( $texts, fn( array $sent ): array => $this->send_batch( $sent, $source_lang, $target_lang, $fast_fail, $format ), $format );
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
	 * @param array<int, string> $texts       Texts.
	 * @param string             $source_lang Source language.
	 * @param string             $target_lang Target language.
	 * @param bool               $fast_fail   Fewer retries, shorter timeout.
	 * @param string             $format      'html' or 'text'.
	 * @return array<int, string>
	 * @throws \RuntimeException When the request or its answer fails.
	 */
	private function send_batch( array $texts, string $source_lang, string $target_lang, bool $fast_fail, string $format ): array {
		if ( empty( $texts ) ) {
			return [];
		}

		$values = array_values( $texts );

		$filtered = [];

		foreach ( $values as $text ) {
			$filtered[] = (string) $this->before_send( (string) $text, 'google', $target_lang );
		}

		$this->guard_send( (int) array_sum( array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], $filtered ) ) );

		$results = [];

		// Grouped before text_before_send, as TranslationService groups them: one of its groups is one request here.
		foreach ( $this->request_groups( $values ) as $size ) {
			$from = count( $results );

			array_push( $results, ...$this->send_group( array_slice( $filtered, $from, $size ), array_slice( $values, $from, $size ), $source_lang, $target_lang, $fast_fail, $format ) );
		}

		return $results;
	}

	/**
	 * One request, its usage counted.
	 *
	 * @param list<string>       $filtered    Texts as sent.
	 * @param array<int, string> $values      The same texts before text_before_send.
	 * @param string             $source_lang Source language.
	 * @param string             $target_lang Target language.
	 * @param bool               $fast_fail   Fewer retries, shorter timeout.
	 * @param string             $format      'html' or 'text'.
	 * @return list<string>
	 * @throws \RuntimeException When the request or its answer fails.
	 */
	private function send_group( array $filtered, array $values, string $source_lang, string $target_lang, bool $fast_fail, string $format ): array {
		$chars    = (int) array_sum( array_map( [ \PerfLocale\Util\Utf8::class, 'length' ], $filtered ) );
		$response = $this->sized_request(
			self::API_URL,
			[
				'method'  => 'POST',
				// See translate(): the key is a header, never a body field.
				'headers' => [
					'Content-Type'   => 'application/json',
					'X-goog-api-key' => $this->get_api_key(),
				],
				'body'    => wp_json_encode(
					[
						'q'      => $filtered,
						'source' => $this->base_language_code( $source_lang ),
						'target' => $this->normalize_language_code( $target_lang ),
						'format' => 'text' === $format ? 'text' : 'html',
					]
				),
				'timeout' => 60,
			],
			3,
			$fast_fail,
			$chars,
			'q'
		);

		$data = $this->decode_json_response( is_string( $response['body'] ) ? $response['body'] : '' );

		if ( ! isset( $data['data']['translations'] ) || ! is_array( $data['data']['translations'] ) || ! self::all_text( $data['data']['translations'], 'translatedText' ) ) {
			$this->refuse_response( esc_html__( 'Google Translate returned an unexpected batch response.', 'perflocale' ) );
		}

		// One translation per text, in order: mapped by index, a count mismatch shifts every later translation.
		// Checked here too because a third party may call this public class directly.
		if ( count( $data['data']['translations'] ) !== count( $filtered ) ) {
			$this->refuse_response(
				esc_html(
					sprintf(
						/* translators: 1: number of translations returned, 2: number of texts sent */
						__( 'Google Translate returned %1$d translations for %2$d texts; refusing to map them by position.', 'perflocale' ),
						count( $data['data']['translations'] ),
						count( $filtered )
					)
				)
			);
		}

		$this->accept_response();

		$results = [];

		foreach ( $data['data']['translations'] as $i => $translation ) {
			$text = (string) ( $translation['translatedText'] ?? '' );
			// The result filter receives the original source text, as in translate(); answers are in request order.
			$original  = (string) ( $values[ $i ] ?? '' );
			$results[] = (string) apply_filters( 'perflocale/machine_translation/result', $text, $original, 'google' );
		}

		// Usage per completed request: Google charged for it even when a later one fails.
		$this->track_usage_chars( $chars );

		return $results;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When the probe translate() call fails (auth, network, or unexpected response).
	 */
	public function test_connection(): bool {
		try {
			\PerfLocale\MachineTranslation\SendGate::within( \PerfLocale\MachineTranslation\SendOrigin::site( 'connection' ), fn() => $this->translate( 'test', 'en', 'es' ) );
			return true;
		} catch ( \RuntimeException $e ) {
			throw $e;
		}
	}
}
